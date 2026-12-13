<?php
declare(strict_types=1);

// Outputs identify the result of design, never the incoming patient scan.
// The local CAD file stays with the lab. Only its fingerprint, format and
// size accompany the version in the pilot. Cost is visible only to owners.
function attachManufacturing(PDO $db,array $user,array &$tasks): void {
    $index=[];
    foreach ($tasks as $i=>$task) {
        if (!$task['material_id']||!$task['started_at']) continue;
        $index[$task['id']]=$i;
        $tasks[$i]['outputs']=[];
        $tasks[$i]['runs']=[];
    }
    if (!$index) return;
    $scope=[$user['lab_id'],'{'.implode(',',array_keys($index)).'}'];
    $outputs=query($db,'SELECT v.id,v.task_id,v.revision,v.format,v.sha256,v.bytes,v.estimate,
        v.estimate_basis,v.estimate_program,v.created_at,u.name AS author
        FROM manufacturing_outputs v JOIN users u ON u.lab_id=v.lab_id AND u.id=v.author_id
        WHERE v.lab_id=? AND v.task_id=ANY(?::uuid[]) ORDER BY v.revision DESC',$scope);
    foreach ($outputs as $row) $tasks[$index[$row['task_id']]]['outputs'][]=$row;
    $costs=$user['role']==='owner'?',a.cost,l.unit_cost,l.remaining_cost,l.quantity AS lot_total':'';
    $runs=query($db,"SELECT r.id,r.task_id,r.job,r.run,r.method,r.basis,r.outcome,r.reason,r.reference,r.quantity,r.loss,
        r.product_ml,r.supports_ml,r.output_id,r.recorded_at,r.lot_id,l.label,l.remaining,b.code AS blank,u.name AS author,
        v.revision AS output_revision $costs
        FROM manufacturing_runs r
        JOIN manufacturing_outputs v ON v.lab_id=r.lab_id AND v.id=r.output_id
        JOIN stock_movement_lots a ON a.lab_id=r.lab_id AND a.movement_id=r.movement_id AND a.lot_id=r.lot_id
        JOIN stock_lots l ON l.lab_id=r.lab_id AND l.material_id=r.material_id AND l.id=r.lot_id
        LEFT JOIN manufacturing_blanks b ON b.lab_id=r.lab_id AND b.material_id=r.material_id AND b.lot_id=r.lot_id
        JOIN users u ON u.id=r.author_id
        WHERE r.lab_id=? AND r.task_id=ANY(?::uuid[]) ORDER BY r.recorded_at DESC,r.id DESC",$scope);
    foreach ($runs as $row) {
        if ($user['role']==='owner') $row['remaining_cost']=lotBalanceCost($row);
        unset($row['unit_cost'],$row['lot_total']);
        $tasks[$index[$row['task_id']]]['runs'][]=$row;
    }
}

function manufacturingOutput(PDO $db,array $user,array $task,array $data): array {
    $scope=[$user['lab_id'],$task['order_id'],$task['id']];
    $digest=text($data,'sha256','Контрольная сумма',64,true);
    $format=text($data,'format','Формат',3,true);
    $size=$data['bytes']??null;
    requireValue(preg_match('/^[a-f0-9]{64}$/D',$digest)&&in_array($format,['stl','ply','obj'],true)
        &&is_int($size)&&$size>0&&$size<=104857600,'Проверьте результат моделирования.');
    $estimate=($data['estimate']??'')!==''?milliQuantity($data['estimate'],true):null;
    $basis=$data['estimate_basis']??null;
    $program=text($data,'estimate_program','Программа расчёта',100);
    requireValue($estimate===null?$basis===null:in_array($basis,['software','manual'],true),
        'Укажите источник оценки расхода или оставьте оценку пустой.');
    requireValue(($basis==='software')===($program!==''),'Название программы нужно только для программной оценки.');
    $program=$program===''?null:$program;
    foreach ($task['outputs'] as $output) if ($output['sha256']===$digest) {
        requireValue((int)$output['bytes']===$size&&$output['format']===$format,
            'Сведения об экспорте расходятся. Сверьте версию.',409);
        // Re-export never edits the earlier estimate or creates a new physical run.
        $different=$estimate!==null&&($estimate!==$output['estimate']||$basis!==$output['estimate_basis']
            ||$program!==$output['estimate_program']);
        return ['id'=>$output['id'],'revision'=>$output['revision'],'duplicate'=>true,'estimate_conflict'=>$different];
    }
    $revision=count($task['outputs']);
    requireValue($revision===($data['previous_revision']??null),'Результат моделирования изменился. Обновите задание.',409);
    requireValue($revision<100,'Для задания сохранено 100 версий.',409);
    $snapshot=$task['source_snapshot']===null?null:json_encode($task['source_snapshot'],JSON_THROW_ON_ERROR);
    $row=query($db,'INSERT INTO manufacturing_outputs(lab_id,order_id,task_id,revision,sha256,format,bytes,
        source_snapshot,estimate,estimate_basis,estimate_program,author_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id,revision',
        [...$scope,$revision+1,$digest,$format,$size,$snapshot,$estimate,$basis,$program,$user['id']])->fetch();
    return $row+['duplicate'=>false];
}

function runCode(array $data,string $key,string $label): string {
    $code=mb_strtoupper(text($data,$key,$label,64,true),'UTF-8');
    requireValue(preg_match('~^[\p{L}\p{N}][\p{L}\p{N}._/+\-]*$~uD',$code)===1,
        "Проверьте поле «$label». Используйте буквы, цифры и знаки + . - _ / без пробелов.");
    return $code;
}

function manufacturingReport(array $data): array {
    $job=runCode($data,'job','Задание участка');
    $run=runCode($data,'run','Номер запуска');
    $method=$data['method']??null;
    $basis=$data['basis']??null;
    $outcome=$data['outcome']??null;
    requireValue(in_array($method,['mill','print'],true)&&in_array($basis,['measured','report'],true)
        &&in_array($outcome,['done','failed'],true),'Проверьте технологию, основание расхода и результат.');
    requireValue(($data['confirmed']??false)===true,'Подтвердите фактическую партию и расход.');
    $reference=text($data,'reference','Номер отчёта',120,$basis==='report');
    $reason=text($data,'reason','Причина потерь или повтора',300,$outcome==='failed');
    $quantity=milliQuantity($data['quantity']??null);
    $loss=$outcome==='failed'?$quantity:milliQuantity($data['loss']??'0',true);
    requireValue($outcome==='failed'||$loss<$quantity,'Потери не могут быть больше или равны расходу успешного запуска.');
    requireValue(!$loss||$reason!=='','Укажите причину потерь.');
    $blank=$method==='mill'?runCode($data,'blank','Заготовка'):null;
    $product=$method==='print'?milliQuantity($data['product_ml']??null,true):null;
    $supports=$method==='print'?milliQuantity($data['supports_ml']??null,true):null;
    $lot=stockAuditNumber($data['lot_id']??null,1);
    $output=id($data['output_id']??null);
    return compact('job','run','method','basis','outcome','reference','reason','quantity','loss','blank','product','supports','lot','output');
}

// The lab lock also covers two sessions sending the same report with
// different HTTP request IDs. Changing a version or a quantity under the
// same physical run cannot become another withdrawal.
function priorManufacturingRun(PDO $db,array $user,array $task,array $report): ?array {
    $existing=query($db,'SELECT id,input_hash,task_id FROM manufacturing_runs
        WHERE lab_id=? AND job=? AND run=? AND item_id=?',
        [$user['lab_id'],$report['job'],$report['run'],$task['item_id']])->fetch();
    if (!$existing) return null;
    requireValue($existing['task_id']===$task['id']&&hash_equals($existing['input_hash'],hash('sha256',json_encode($report,JSON_THROW_ON_ERROR))),
        'Этот запуск для изделия уже учтён с другими данными. Сверьте историю.',409);
    return ['id'=>$existing['id'],'duplicate'=>true];
}

function confirmManufacturingRun(PDO $db,array $user,array $task,array $report): array {
    $lab=$user['lab_id'];
    $material=$task['material_id'];
    $scope=[$lab,$task['order_id'],$task['id']];
    $lot=$report['lot'];
    $quantity=$report['quantity'];
    requireValue(($task['outputs'][0]['id']??null)===$report['output'],'Выберите актуальную версию модели.',409);
    requireValue(!$task['runs']||$report['reason']!=='','Укажите причину повторного изготовления.');
    requireValue($quantity<=(int)$task['reserved_quantity'],'Недостаточно резерва. Запросите дополнительный материал.',409);
    requireValue(empty($task['equipment'])||$task['equipment']['held'],'Сначала займите оборудование.',409);
    $group=query($db,'SELECT method,material_id,lot_id,outcome FROM manufacturing_runs WHERE lab_id=? AND job=? AND run=? LIMIT 1',
        [$lab,$report['job'],$report['run']])->fetch();
    requireValue(!$group||($group['method']===$report['method']&&$group['material_id']===$material&&(int)$group['lot_id']===$lot),
        'Этот запуск привязан к другой технологии, партии или материалу.',409);
    $batch=query($db,'SELECT quantity,remaining FROM stock_lots WHERE lab_id=? AND material_id=? AND id=? FOR UPDATE',
        [$lab,$material,$lot])->fetch();
    requireValue($batch&&$quantity<=(int)$batch['remaining'],'Проверьте партию и её остаток.',409);
    $blank=query($db,'SELECT code FROM manufacturing_blanks WHERE lab_id=? AND material_id=? AND lot_id=?',
        [$lab,$material,$lot])->fetchColumn();
    if ($report['method']==='mill') {
        requireValue(!in_array($task['unit'],['диск','блок'],true)||(int)$batch['quantity']<=1000,
            'Оприходуйте каждую заготовку отдельной партией.');
        if ($blank===false) {
            requireValue((int)$batch['quantity']===(int)$batch['remaining'],
                'Для новой заготовки выберите отдельную неиспользованную партию.',409);
            requireValue(query($db,'INSERT INTO manufacturing_blanks(lab_id,material_id,lot_id,code)
                VALUES (?,?,?,?) ON CONFLICT DO NOTHING',[$lab,$material,$lot,$report['blank']])->rowCount()===1,
                'Заготовка уже связана с другой партией.',409);
        } else requireValue($blank===$report['blank'],'Партия принадлежит другой заготовке.',409);
    } else requireValue($blank===false,'Эта партия закреплена за фрезерной заготовкой.',409);
    // Decrease the live hold and outstanding demand together. Already
    // consumed units must never reappear in the queue for replenishment.
    $changed=query($db,'UPDATE production_tasks SET reserved_quantity=reserved_quantity-?,run_quantity=run_quantity+?,
        material_revision=material_revision+1 WHERE lab_id=? AND order_id=? AND id=? AND finished_at IS NULL
        AND material_id=? AND reserved_quantity>=?',[$quantity,$quantity,...$scope,$material,$quantity]);
    requireValue($changed->rowCount()===1,'Остаток резерва изменился.',409);
    $label=($report['method']==='mill'?'Фрезеровка':'Печать').' · '.$report['job'].' · запуск '.$report['run']
        .' · '.($report['outcome']==='failed'?'брак':'готово');
    $movement=stockMovement($db,$user,$material,$task['order_id'],'consume',$quantity,$label,
        ['usage'=>[$lot=>$quantity],'return_movement'=>true],$task['id'])['movement'];
    $id=query($db,'INSERT INTO manufacturing_runs(lab_id,order_id,task_id,item_id,output_id,material_id,lot_id,movement_id,
        job,run,method,basis,outcome,reason,reference,quantity,loss,product_ml,supports_ml,author_id,input_hash)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',
        [...$scope,$task['item_id'],$report['output'],$material,$lot,$movement,$report['job'],$report['run'],$report['method'],
        $report['basis'],$report['outcome'],$report['reason'],$report['reference'],$quantity,$report['loss'],$report['product'],
        $report['supports'],$user['id'],hash('sha256',json_encode($report,JSON_THROW_ON_ERROR))])->fetchColumn();
    return ['id'=>$id,'duplicate'=>false];
}
