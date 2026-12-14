<?php
declare(strict_types=1);

function normalizeTaskSupplies(PDO $db,string $lab,array $step,?string $primary): array {
    $extras=$step['extra_materials']??[];
    requireValue(is_array($extras)&&array_is_list($extras),'Проверьте список материалов.');
    requireValue(!$extras||$primary,'Сначала выберите основной материал операции.');
    $rows=[];
    foreach ($extras as $extra) {
        requireValue(is_array($extra),'Проверьте материал и норму.');
        $id=id($extra['material_id']??null);
        requireValue($id!==$primary&&!isset($rows[$id]),'Материал уже в операции. Укажите общую норму в одной строке.');
        $material=stockMaterial($db,$lab,$id);
        $rows[$id]=['material_id'=>$id,'quantity'=>milliQuantity($extra['quantity']??null)]
            +replacementRule($db,$lab,$extra,$material);
    }
    return array_values($rows);
}

function addTaskSupply(PDO $db,array $scope,string $task,string $mid,int $ordinal,int $quantity,?int $cost,?string $options=null): void {
    query($db,'INSERT INTO production_task_supplies(lab_id,order_id,task_id,material_id,ordinal,required_quantity,material_cost_unit,material_options)
        VALUES (?,?,?,?,?,?,?,?)',[...$scope,$task,$mid,$ordinal,$quantity,$cost,$options]);
}

function adjustTaskHold(PDO $db,string $lab,string $task,string $material,int $delta): void {
    $args=[$delta,$lab,$task,$material];
    $changed=query($db,'UPDATE production_tasks SET reserved_quantity=reserved_quantity+?
        WHERE lab_id=? AND id=? AND material_id=? AND finished_at IS NULL',$args)->rowCount();
    if (!$changed) $changed=query($db,'UPDATE production_task_supplies s SET reserved_quantity=s.reserved_quantity+?
        FROM production_tasks t WHERE s.lab_id=? AND s.task_id=? AND s.material_id=?
        AND t.lab_id=s.lab_id AND t.id=s.task_id AND t.finished_at IS NULL',$args)->rowCount();
    requireValue($changed===1,'Состав задания изменился. Обновите остатки.',409);
}

function clearTaskReserves(PDO $db,array $scope): array {
    $materials=query($db,'UPDATE production_tasks SET reserved_quantity=0 WHERE lab_id=? AND order_id=?
        AND finished_at IS NULL AND material_id IS NOT NULL RETURNING material_id',$scope)->fetchAll(PDO::FETCH_COLUMN);
    $extra=query($db,'UPDATE production_task_supplies SET reserved_quantity=0 WHERE lab_id=? AND order_id=?
        AND actual_quantity IS NULL RETURNING material_id',$scope)->fetchAll(PDO::FETCH_COLUMN);
    return array_unique([...$materials,...$extra]);
}

// Only project supplies for tasks returned by the role-filtered query.
function attachTaskSupplies(PDO $db,array $user,array &$tasks): void {
    if (!$tasks) return;
    $cost=$user['role']==='owner'?',s.material_cost_unit':'';
    $rows=query($db,"SELECT s.task_id,s.material_id,s.ordinal,s.required_quantity,s.reserved_quantity,s.material_options,
        s.base_material_quantity,s.actual_quantity,s.usage_origin,m.name AS material,m.sku AS material_sku,m.unit,
        m.stock-".STOCK_UNAVAILABLE_QUANTITY."<s.required_quantity AS expired_short,
        (SELECT jsonb_build_object('id',r.id,'quantity',r.quantity,'reason',r.reason,'status',r.status,'decision_note',r.decision_note,
            'allowance_at_request',r.allowance_at_request,'norm_at_request',r.norm_at_request,'required_at_request',r.required_at_request)
            FROM production_reserve_requests r WHERE r.lab_id=s.lab_id AND r.task_id=s.task_id AND r.material_id=s.material_id
            ORDER BY (r.status='pending') DESC,r.requested_at DESC,r.id LIMIT 1) AS reserve_request $cost
        FROM production_task_supplies s JOIN materials m ON m.lab_id=s.lab_id AND m.id=s.material_id
        WHERE s.lab_id=? AND s.task_id=ANY(?::uuid[]) ORDER BY s.task_id,s.ordinal",
        [$user['lab_id'],'{'.implode(',',array_column($tasks,'id')).'}']);
    $byTask=[];
    foreach ($rows as $row) {
        if ($row['reserve_request']!==null) $row['reserve_request']=json_decode($row['reserve_request'],true,8,JSON_THROW_ON_ERROR);
        $byTask[$row['task_id']][]=$row;
    }
    foreach ($tasks as &$task) {
        $task['extra_materials']=$byTask[$task['id']]??[];
        if ($user['role']==='owner') $task['primary_expired_short']=$task['expired_short'];
        foreach ($task['extra_materials'] as $s) if ($s['expired_short']) $task['expired_short']=true;
    }
}

function taskSupply(array $task,string $material): array {
    if ($task['material_id']===$material) return $task;
    foreach ($task['extra_materials'] as $line) if ($line['material_id']===$material) return $line+['material_options'=>null]+$task;
    throw new RequestError('Такого материала нет в задании. Обновите состав.',409);
}

function materialUsageOrigin(array $line,array $report,int $actual): string {
    $norm=(int)($line['base_material_quantity']??$line['required_quantity']);
    $origin=$report['usage_origin']??($actual===$norm?'norm':'declared');
    requireValue(in_array($origin,['measured','declared'],true)||($origin==='norm'&&$actual===$norm),
        'Проверьте основание расхода · '.$line['material']);
    return $origin;
}

function extraTaskUsage(array $task,array $data): array {
    $given=$data['extra_materials']??[];
    requireValue(is_array($given)&&array_is_list($given)&&count($given)===count($task['extra_materials']),
        'Сверьте фактический расход каждого материала операции.',409);
    $lines=[];
    foreach ($given as $report) {
        requireValue(is_array($report),'Проверьте списание по материалу.');
        $mid=id($report['material_id']??null);
        requireValue(!isset($lines[$mid])&&$mid!==$task['material_id'],'Один материал указан дважды.');
        $line=taskSupply($task,$mid);
        $actual=milliQuantity($report['quantity']??null,true);
        $reserved=(int)$line['reserved_quantity'];
        requireValue($actual<=$reserved,'Расход превышает резерв · '.$line['material'],409);
        $lines[$mid]=[$actual,$reserved,productionLotUsage($line,$report,$actual),materialUsageOrigin($line,$report,$actual)];
    }
    return $lines;
}

function applyExtraTaskUsage(PDO $db,array $user,array $task,array $lines): void {
    $lab=$user['lab_id'];
    $order=$task['order_id'];
    foreach ($lines as $mid=>[$actual,$reserved,$usage,$origin]) {
        query($db,'UPDATE production_task_supplies SET actual_quantity=?,usage_origin=?,reserved_quantity=0
            WHERE lab_id=? AND order_id=? AND task_id=? AND material_id=?',[$actual,$origin,$lab,$order,$task['id'],$mid]);
        if ($actual>0) stockMovement($db,$user,$mid,$order,'consume',$actual,$task['name'],['usage'=>$usage],$task['id']);
        if ($reserved>$actual) stockMovement($db,$user,$mid,$order,'release',$reserved-$actual,'Возврат остатка задания',null,$task['id']);
        allocateProductionMaterial($db,$user,$mid);
    }
}
