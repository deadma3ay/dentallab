<?php
declare(strict_types=1);

function normalizeQualityChecks(mixed $values,int $limit=24): array {
    requireValue(is_array($values)&&array_is_list($values)&&count($values)<=$limit,
        "Укажите до $limit пунктов контроля.");
    $checks=[];
    foreach ($values as $value) {
        $label=text(['label'=>$value],'label','Пункт контроля',180,true);
        $label=trim((string)preg_replace('/\s+/u',' ',$label));
        $key=mb_strtolower($label);
        requireValue($label!==''&&!preg_match('/[\x00-\x1f\x7f]/u',$label),'Проверьте текст пункта контроля.');
        requireValue(!isset($checks[$key]),'Удалите повторяющийся пункт контроля.');
        $checks[$key]=$label;
    }
    return array_values($checks);
}

function qualitySources(PDO $db,array $scope): array {
    $sources=[];
    $rows=query($db,"SELECT i.id,COALESCE(i.input_kind,o.source) AS input_kind,o.digital_source_ref,i.quality_checks,
        model.id AS model_set,model.basis_task AS model_task,
        i.name,i.teeth,i.material,i.shade,i.implant_system,i.technical_note,i.no_input_reason,i.work_content,i.quantity,i.unit,
        CASE WHEN COALESCE(i.input_kind,o.source) IN ('digital','both') THEN (SELECT jsonb_agg(v ORDER BY v.id)
            FROM dental_item_cad_versions(i.lab_id,i.order_id,i.id) v) END AS versions,
        CASE WHEN i.input_kind IN ('physical','both') THEN (SELECT jsonb_agg(b.shipment_id ORDER BY b.shipment_id)
            FROM sample_items b WHERE b.lab_id=i.lab_id AND b.order_id=i.order_id AND b.item_id=i.id AND b.replaced_at IS NULL) END AS samples
        FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
        LEFT JOIN LATERAL (SELECT q.id,q.basis_task FROM quality_model_sets q
            WHERE q.lab_id=i.lab_id AND q.order_id=i.order_id AND q.item_id=i.id AND q.published_at IS NOT NULL
            ORDER BY q.published_at DESC,q.id DESC LIMIT 1) model ON true
        WHERE i.lab_id=? AND i.order_id=?",$scope);
    foreach ($rows as $row) {
        $versions=json_decode($row['versions']??'[]',true,8,JSON_THROW_ON_ERROR);
        if ($row['no_input_reason']==='') unset($row['no_input_reason']);
        if ($row['work_content']==='') unset($row['work_content']); // Keep existing review versions stable.
        $sources[$row['id']]=['versions'=>$versions,'reference'=>!$versions&&in_array($row['input_kind'],['digital','both'],true)?$row['digital_source_ref']:null,
            'product'=>array_intersect_key($row,array_flip(['name','teeth','material','shade','implant_system','technical_note','no_input_reason','work_content','quantity','unit'])),
            'checks'=>json_decode($row['quality_checks'],true,4,JSON_THROW_ON_ERROR),
            'samples'=>json_decode($row['samples']??'[]',true,8,JSON_THROW_ON_ERROR)];
        if ($row['model_set']) $sources[$row['id']]['model']=['id'=>$row['model_set'],'basis_task'=>$row['model_task']];
    }
    return $sources;
}

function qualityVersion(string $task,array $source): string {
    return hash('sha256',json_encode([$task,$source],JSON_THROW_ON_ERROR));
}

function attachQualityReviews(PDO $db,array $scope,array &$items): void {
    $sources=qualitySources($db,$scope);
    $steps=[];
    $history=[];
    $supplies=[];
    foreach (query($db,'SELECT s.task_id,s.material_id,m.name AS material,m.unit,
        COALESCE(s.base_material_quantity,s.required_quantity) AS norm
        FROM production_task_supplies s JOIN materials m ON m.lab_id=s.lab_id AND m.id=s.material_id
        WHERE s.lab_id=? AND s.order_id=? ORDER BY s.ordinal',$scope) as $s)
        $supplies[$s['task_id']][]=$s;
    $rows=query($db,"SELECT t.item_id,t.id,t.name,t.position,t.finished_at,t.rework_of,t.assignee,
        t.outsourced,t.planned_minutes,t.material_id,COALESCE(t.base_material_quantity,t.required_quantity) AS norm,
        m.name AS material,m.unit,t.source_snapshot,t.untimed,
        EXISTS(SELECT 1 FROM delivery_items d WHERE d.lab_id=t.lab_id AND d.order_id=t.order_id
            AND d.item_id=t.item_id AND d.released_at IS NULL)
        OR EXISTS(SELECT 1 FROM order_handoff_items c WHERE c.lab_id=t.lab_id AND c.order_id=t.order_id AND c.item_id=t.item_id) AS locked
        FROM production_tasks t LEFT JOIN materials m ON m.lab_id=t.lab_id AND m.id=t.material_id
        WHERE t.lab_id=? AND t.order_id=? ORDER BY t.item_id,t.position",$scope);
    foreach ($rows as $row) {
        if ($row['source_snapshot']!==null) $row['source_snapshot']=json_decode($row['source_snapshot'],true,16,JSON_THROW_ON_ERROR);
        $row['extra_materials']=$supplies[$row['id']]??[];
        if ($row['outsourced']) {
            $row['material_id']=$row['material']=$row['unit']=null;
            $row['norm']=0;
            $row['extra_materials']=[];
        }
        $steps[$row['item_id']][]=$row;
    }
    $events=query($db,'SELECT e.id,e.item_id,e.created_at,e.author_id,u.name AS author,e.reason,e.checked_task,e.repeat_task,e.source_snapshot,
        t.name AS stage,e.prior_check,p.name AS prior_checker
        FROM production_quality_events e JOIN users u ON u.lab_id=e.lab_id AND u.id=e.author_id
        LEFT JOIN users p ON p.lab_id=e.lab_id AND p.id=e.prior_checker
        LEFT JOIN production_tasks t ON t.lab_id=e.lab_id AND t.order_id=e.order_id AND t.id=e.repeat_task
        WHERE e.lab_id=? AND e.order_id=? ORDER BY e.id DESC',$scope);
    foreach ($events as $event) {
        $event['source_snapshot']=json_decode($event['source_snapshot']??'null',true,16,JSON_THROW_ON_ERROR);
        $history[$event['item_id']][]=$event;
    }
    foreach ($items as &$item) {
        $all=$steps[$item['id']]??[];
        $item['quality_history']=$history[$item['id']]??[];
        if (!$all) continue;
        $last=end($all);
        $item['review_task']=$last['id'];
        $item['review_source']=$sources[$item['id']];
        $item['review_version']=qualityVersion($last['id'],$item['review_source']);
        $item['review_repeat']=$last['rework_of']!==null;
        if ($last['locked']||!empty($item['fitting_id'])||$item['canceled_at']||!$last['finished_at']) continue;
        $item['review_steps']=[];
        foreach ($all as $step) {
            if ($step['rework_of']!==null||!$step['finished_at']) continue;
            unset($step['source_snapshot'],$step['locked'],$step['item_id']);
            $item['review_steps'][]=$step;
        }
    }
    unset($item);
}

function recordQualityChecks(PDO $db,array $user,array $order,array $data,array $checked): void {
    $scope=[$user['lab_id'],$order['id']];
    $tasks=query($db,'SELECT DISTINCT ON(item_id) item_id,id,rework_of FROM production_tasks
        WHERE lab_id=? AND order_id=? AND item_id=ANY(?::bigint[]) ORDER BY item_id,position DESC',
        [...$scope,'{'.implode(',',$checked).'}'])->fetchAll();
    $sources=qualitySources($db,$scope);
    $answers=$data['quality_checks']??[];
    requireValue(is_array($answers),'Проверьте ответы по изделиям.');
    $required=[];
    foreach ($tasks as $task) {
        $expected=$data['review_tasks'][$task['item_id']]??null;
        if ($task['rework_of']!==null||$expected!==null) requireValue($expected===$task['id'],
            'Изделие вернулось с доработки. Обновите наряд и проверьте его повторно.',409);
        $source=$sources[$task['item_id']];
        if ($source['checks']||isset($source['model'])||isset($data['review_versions']))
            requireValue(($data['review_versions'][$task['item_id']]??null)===qualityVersion($task['id'],$source),
                'Изделие или исходники для контроля изменились. Обновите наряд и повторите проверку.',409);
        if (isset($source['model'])) requireValue($source['model']['basis_task']===$task['id']&&
            ($data['review_models'][$task['item_id']]??null)===$source['model']['id'],
            'Откройте актуальный комплект 3D и подтвердите проверку модели.',422);
        if (isset($source['model'])) {
            $ready=query($db,"SELECT bool_and(COALESCE(quality_layer->>'frame','')=?)
                AND bool_or(quality_layer->>'role'='restoration') FROM cad_series WHERE lab_id=? AND quality_set_id=?",
                [QUALITY_MODEL_FRAME,$scope[0],$source['model']['id']])->fetchColumn();
            requireValue((bool)$ready,'Для проверки совмещения заново загрузите исходный комплект exocad.',422);
        }
        if ($source['checks']) {
            $required[]=$task['item_id'];
            requireValue(($answers[$task['item_id']]??null)===$source['checks'],
                'Выполните каждый пункт контроля для каждого выбранного изделия.',422);
        }
    }
    requireValue(!array_diff(array_keys($answers),$required),'Состав изделий изменился. Обновите наряд.',409);
    foreach ($tasks as $task) {
        $source=$sources[$task['item_id']];
        query($db,'INSERT INTO production_quality_events(lab_id,order_id,item_id,checked_task,author_id,source_snapshot)
            VALUES (?,?,?,?,?,?)',[...$scope,$task['item_id'],$task['id'],$user['id'],json_encode($source,JSON_THROW_ON_ERROR)]);
    }
}

function returnForRework(PDO $db,array $user,array $order,array $data): array {
    requireActiveProduction($order);
    requireValue($order['planned_production']&&in_array($order['status'],['production','quality','ready'],true),
        'Вернуть на доработку можно изделие в цехе до передачи.',409);
    $scope=[$user['lab_id'],$order['id']];
    $reason=text($data,'reason','Причина доработки',500,true);
    $item=$data['item_id']??null;
    requireValue((is_string($item)||is_int($item))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$item)===1,'Выберите изделие.');
    noOpenFitting($db,$scope,(string)$item);
    requireReviewedCadForItems($db,$order,[$item]);
    $step=query($db,"SELECT t.*,i.quality_checked_at,i.quality_checked_by,
        (SELECT id FROM production_tasks last WHERE last.lab_id=t.lab_id AND last.order_id=t.order_id
            AND last.item_id=t.item_id ORDER BY last.position DESC LIMIT 1) AS latest,
        (SELECT max(position) FROM production_tasks x WHERE x.lab_id=t.lab_id AND x.item_id=t.item_id) AS last_position,
        u.id AS active_technician,u.name AS active_assignee
        FROM production_tasks t JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN users u ON u.lab_id=t.lab_id AND u.id=t.technician_id AND u.role='technician' AND u.disabled_at IS NULL
        WHERE t.lab_id=? AND t.order_id=? AND i.id::text=? AND t.id=? AND t.rework_of IS NULL AND i.canceled_at IS NULL
          AND NOT EXISTS(SELECT 1 FROM production_tasks x WHERE x.lab_id=t.lab_id AND x.item_id=t.item_id AND x.finished_at IS NULL)
          AND NOT EXISTS(SELECT 1 FROM delivery_items d WHERE d.lab_id=t.lab_id AND d.order_id=t.order_id
            AND d.item_id=t.item_id AND d.released_at IS NULL)
          AND NOT EXISTS(SELECT 1 FROM order_handoff_items c WHERE c.lab_id=t.lab_id AND c.order_id=t.order_id AND c.item_id=t.item_id)",
        [...$scope,(string)$item,id($data['step_id']??null)])->fetch();
    requireValue((bool)$step,'Проверьте этап и изделие. Завершите операции и убедитесь, что изделие ещё в цехе.',409);
    requireValue(($data['review_task']??null)===$step['latest']&&($data['checked_at']??null)===$step['quality_checked_at'],
        'Состояние контроля изменилось. Обновите наряд.',409);
    $source=qualitySources($db,$scope)[$item];
    if ($source['checks']||isset($source['model'])||isset($data['review_version'])) requireValue(($data['review_version']??null)===qualityVersion($step['latest'],$source),
        'Исходники для контроля изменились. Обновите наряд.',409);
    $material=$step['outsourced']?null:$step['material_id'];
    $required=$material?milliQuantity($data['quantity']??null,true):0;
    $options=$material!==null?[$material=>$step['material_options']]:[];
    $extra=[];
    if (!$step['outsourced']) foreach (query($db,'SELECT material_id,material_options FROM production_task_supplies WHERE lab_id=? AND task_id=? ORDER BY ordinal',
        [$scope[0],$step['id']]) as $s) {
        $mid=$s['material_id'];
        $options[$mid]=$s['material_options'];
        $qty=milliQuantity($data['repeat_'.$mid]??null,true);
        if ($qty) $extra[$mid]=$qty;
    }
    if (!$required&&$extra) {
        $material=array_key_first($extra);
        $required=$extra[$material];
        unset($extra[$material]);
    }
    $minutes=$step['outsourced']?$step['planned_minutes']:countValue($data['minutes']??null,1440);
    $new=query($db,"INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,assignee,technician_id,planned_minutes,
        material_id,required_quantity,billing_unit,billing_rate,billing_included,labor_cost_hour,equipment_cost_hour,
        material_cost_unit,rework_of,rework_reason,material_options,untimed)
        VALUES (?,?,?,?,?,?,?,?,?,?,'minute',0,true,?,?,?,?,?,?,?) RETURNING id",
        [...$scope,$item,(int)$step['last_position']+1,$step['name'],$step['active_assignee']??'',$step['active_technician'],
            $minutes,$required?$material:null,$required,$step['labor_cost_hour'],$step['equipment_cost_hour'],
            $required?plannedMaterialUnitCost($db,$scope[0],$material):null,$step['id'],$reason,
            $required?$options[$material]:null,$step['untimed']?'true':'false'])->fetchColumn();
    if ($step['outsourced']) query($db,"UPDATE production_tasks SET outsourced=true,billing_unit='fixed' WHERE lab_id=? AND id=?",
        [$scope[0],$new]);
    if ($step['work_code_id']) query($db,'UPDATE production_tasks SET work_code_id=? WHERE lab_id=? AND id=?',
        [$step['work_code_id'],$scope[0],$new]);
    query($db,'INSERT INTO production_quality_events(lab_id,order_id,item_id,checked_task,repeat_task,reason,
        prior_check,prior_checker,author_id,source_snapshot) VALUES (?,?,?,?,?,?,?,?,?,?)',
        [...$scope,$item,$step['latest'],$new,$reason,$step['quality_checked_at'],$step['quality_checked_by'],$user['id'],
            json_encode($source,JSON_THROW_ON_ERROR)]);
    query($db,'UPDATE order_items SET quality_checked_at=NULL,quality_checked_by=NULL WHERE lab_id=? AND order_id=? AND id=?',
        [...$scope,$item]);
    query($db,'UPDATE orders SET quality_checked_at=NULL,quality_checked_by=NULL WHERE lab_id=? AND id=?',$scope);
    if ($order['status']!=='production') productionStatus($db,$user,$order,'production');
    if ($required) allocateProductionMaterial($db,$user,$material,false);
    $ordinal=0;
    foreach ($extra as $mid=>$qty) {
        addTaskSupply($db,$scope,$new,$mid,++$ordinal,$qty,plannedMaterialUnitCost($db,$scope[0],$mid),$options[$mid]);
        allocateProductionMaterial($db,$user,$mid,false);
    }
    if ($step['active_technician'])
        notify($db,$scope[0],'task','task:'.$new,'production',$order['id'],'account',$step['active_technician']);
    syncPositionDeliveryDraft($db,$order);
    return ['id'=>$new];
}
