<?php
declare(strict_types=1);

// Project only the batches of materials already present on authorized tasks.
// Neither a purchase price nor the supplier is needed at the technician's station.
function taskLotDetails(PDO $db,array $user,array &$tasks,?string $order): void {
    $materialIds=[];
    $withHistory=false;
    foreach ($tasks as $task) {
        if (!$task['finished_at']) foreach ($task['extra_materials'] as $s) $materialIds[$s['material_id']]=true;
        if ($task['finished_at']&&$task['extra_materials']) $withHistory=true;
        if (!$task['material_id']) continue;
        if ($task['finished_at']) $withHistory=true;
        else $materialIds[$task['material_id']]=true;
    }
    $options=[];
    if ($materialIds) {
        $lots=query($db,"SELECT l.id::text AS id,l.material_id,l.label,l.opening_balance,l.expires_on,l.remaining,
            COALESCE(l.expires_on<(now() AT TIME ZONE dental_zone(l.lab_id))::date,false) AS expired
            FROM stock_lots l JOIN materials m ON m.lab_id=l.lab_id AND m.id=l.material_id
            WHERE l.lab_id=? AND l.material_id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))
                AND l.remaining>0 AND NOT l.quarantined
                AND (NOT m.block_expired OR l.expires_on IS NULL OR l.expires_on>=(now() AT TIME ZONE dental_zone(l.lab_id))::date)
            ORDER BY l.expires_on NULLS LAST,l.opening_balance DESC,l.received_at,l.id",
            [$user['lab_id'],json_encode(array_keys($materialIds),JSON_THROW_ON_ERROR)]);
        foreach ($lots as $lot) $options[$lot['material_id']][]=$lot;
    }
    $history=$order&&$withHistory&&$user['role']==='owner'
        ?productionLotHistory($db,[$user['lab_id'],$order],true,'task_id'):[];
    foreach ($tasks as &$task) {
        if (!$task['finished_at']) foreach ($task['extra_materials'] as $index=>$s)
            $task['extra_materials'][$index]['available_lots']=$options[$s['material_id']]??[];
        if ($task['finished_at']&&$task['extra_materials']) $task['used_lots']=$history[$task['id']]??[];
        if (!$task['material_id']) continue;
        if ($task['finished_at']) $task['used_lots']=$history[$task['id']]??[];
        else $task['available_lots']=$options[$task['material_id']]??[];
    }
    unset($task);
}

function productionLotHistory(PDO $db,array $scope,bool $costs,string $group): array {
    $cost=$costs?',a.cost':'';
    $rows=query($db,"SELECT t.item_id::text AS item_id,t.id AS task_id,t.name AS operation,t.rework_of IS NOT NULL AS rework,
            l.id::text AS id,l.label,l.opening_balance,l.expires_on,m.name AS material,m.unit,a.quantity $cost
        FROM dental_task_lots a JOIN production_tasks t
            ON t.lab_id=a.lab_id AND t.order_id=a.order_id AND t.id=a.task_id
        JOIN stock_lots l ON l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
        JOIN materials m ON m.lab_id=a.lab_id AND m.id=a.material_id
        WHERE a.lab_id=? AND a.order_id=? ORDER BY t.finished_at,t.id,l.id",$scope);
    $history=[];
    foreach ($rows as $row) $history[$row[$group]][]=$row;
    return $history;
}

function productionLotUsage(array $task,array $data,int $actual): ?array {
    if (!array_key_exists('lot_usage',$data)) {
        if (!$actual) return null;
        $options=$task['available_lots'];
        if (count($options)===1) return [$options[0]['id']=>$actual];
        requireValue(!$task['journal_order']&&!$task['can_pause_task'],
            $options?'Укажите фактически использованные партии.':'Нет доступных партий. Проверьте остаток и сроки годности.',409);
        // Existing clients without lot selection retain their automatic allocation outside the pilot.
        return null;
    }
    $parts=$data['lot_usage'];
    requireValue(is_array($parts)&&array_is_list($parts),'Укажите расход по партиям.');
    $usage=[];
    foreach ($parts as $part) {
        requireValue(is_array($part),'Укажите партию и количество.');
        $id=stockAuditNumber($part['lot_id']??null,1);
        requireValue(!isset($usage[$id]),'Укажите общий расход из одной партии в одной строке.');
        $usage[$id]=milliQuantity($part['quantity']??null);
    }
    requireValue(array_sum($usage)===$actual,'Сумма по партиям должна совпасть с фактическим расходом.');
    return $usage;
}
