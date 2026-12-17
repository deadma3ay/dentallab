<?php
declare(strict_types=1);

// Use the original task snapshots, including any substitutions made in the
// workshop. A later change to the catalog template must not reassign the job.
function orderEditTasks(PDO $db,array $order,?string $item=null): array {
    $args=[$order['lab_id'],$order['id']];
    $filter='';
    if ($item!==null) {
        $filter=' AND t.item_id=?';
        $args[]=$item;
    }
    $rows=query($db,"SELECT t.item_id,t.id,t.name,t.position,t.technician_id,t.assignee,t.assignment_revision,
        t.started_at,t.finished_at,t.run_quantity,t.rework_of,t.batch_task_id,w.basis,t.outsourced,t.contract_revision,
        t.planned_minutes,t.material_revision,t.material_id,t.required_quantity,t.reserved_quantity,
        s.material_id AS extra_id,s.required_quantity AS extra_required,s.reserved_quantity AS extra_reserved
        FROM production_tasks t
        LEFT JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id
        LEFT JOIN production_task_supplies s ON s.lab_id=t.lab_id AND s.order_id=t.order_id AND s.task_id=t.id
        WHERE t.lab_id=? AND t.order_id=? $filter ORDER BY t.item_id,t.position,s.ordinal",$args);
    $items=[];
    foreach ($rows as $row) {
        $task=$row['id'];
        $id=$row['item_id'];
        if (!isset($items[$id][$task])) {
            $base=$row;
            unset($base['extra_id'],$base['extra_required'],$base['extra_reserved']);
            $items[$id][$task]=$base+['supplies'=>[]];
        }
        if ($row['extra_id']) $items[$id][$task]['supplies'][]=['material_id'=>$row['extra_id'],
            'required_quantity'=>$row['extra_required'],'reserved_quantity'=>$row['extra_reserved']];
    }
    return $items;
}

function orderEditItemTaskRules(array $item,array $tasks): array {
    $count=(int)$item['quantity'];
    $fields=$blocked=$uneven=$material='';
    if (!empty($item['quality_checked_at'])) $blocked='Изделие уже прошло контроль качества.';
    foreach ($tasks as $task) {
        if ($task['material_id']||$task['supplies'])
            $material='Складской материал меняется в задании во вкладке «Работы».';
        if ($task['outsourced']) {
            $blocked='В плане есть работа у подрядчика.';
            if ($task['contract_revision']&&!$task['finished_at']) $fields='Изделие передано подрядчику.';
        } elseif ($task['started_at']||$task['finished_at']||$task['run_quantity']||$task['rework_of']) {
            $blocked='По этой позиции уже начата работа. Количество и состав заданий зафиксированы.';
        } elseif ($task['batch_task_id']||$task['basis']==='order') {
            $blocked='Позиция связана с общей подготовкой наряда.';
        }
        // A manually changed norm may describe the entire batch. Do not lose
        // precision on repeated edits or silently round a low quantity to zero.
        if ($task['planned_minutes']%$count) $uneven='Время операции не делится поровну между изделиями.';
        foreach ([$task,...$task['supplies']] as $line)
            if ($line['required_quantity']%$count) $uneven='Уточните норму материала на одно изделие в задании.';
    }
    return ['quantity_reason'=>$blocked?:$uneven,'remove_reason'=>$blocked,'fields_reason'=>$fields,'material_reason'=>$material,
        'version'=>hash('sha256',json_encode($tasks,JSON_THROW_ON_ERROR))];
}

function orderEditTaskRules(PDO $db,array $order,array $items): array {
    $tasks=orderEditTasks($db,$order);
    $rules=[];
    foreach ($items as $item) $rules[$item['id']]=orderEditItemTaskRules($item,$tasks[$item['id']]??[]);
    return $rules;
}

// The caller holds the lab write lock. On removal the item is already marked
// canceled, so the demand view cannot allocate its released stock back to it.
function orderEditResizeTasks(PDO $db,array $user,array $order,array $before,int $nextQuantity): array {
    $count=(int)$before['quantity'];
    if ($count===$nextQuantity) return [];
    $scope=[$user['lab_id'],$order['id']];
    $tasks=orderEditTasks($db,$order,(string)$before['id'])[$before['id']]??[];
    $rules=orderEditItemTaskRules($before,$tasks);
    $reason=$rules[$nextQuantity?'quantity_reason':'remove_reason'];
    requireValue($reason==='',$reason,409);
    $materials=[];
    foreach ($tasks as $id=>$task) {
        // Retired tasks keep their original plan and historical stock links.
        // Clear access to the order's scans and invalidate old assignment alerts.
        $minutes=$nextQuantity?intdiv((int)$task['planned_minutes'],$count)*$nextQuantity:$task['planned_minutes'];
        $retire=$nextQuantity?'':",technician_id=NULL,assignee='',assignment_revision=assignment_revision+1";
        $release=[];
        foreach ([$task,...$task['supplies']] as $i=>$line) {
            $material=$line['material_id'];
            $need=(int)$line['required_quantity'];
            if ($nextQuantity) $need=intdiv($need,$count)*$nextQuantity;
            $held=(int)$line['reserved_quantity'];
            $keep=$nextQuantity?min($held,$need):0;
            if (!$i) {
                $changed=query($db,"UPDATE production_tasks SET planned_minutes=?,required_quantity=?,reserved_quantity=?,
                    material_revision=material_revision+1 $retire WHERE lab_id=? AND order_id=? AND id=?
                    AND started_at IS NULL AND finished_at IS NULL",[$minutes,$need,$keep,...$scope,$id]);
            } else {
                $changed=query($db,'UPDATE production_task_supplies SET required_quantity=?,reserved_quantity=?
                    WHERE lab_id=? AND order_id=? AND task_id=? AND material_id=? AND actual_quantity IS NULL',
                    [$need,$keep,...$scope,$id,$material]);
            }
            requireValue($changed->rowCount()===1,'Задание изменилось. Обновите наряд.',409);
            if ($material) $materials[$material]=true;
            if ($held>$keep) $release[$material]=$held-$keep;
        }
        foreach ($release as $material=>$quantity)
            stockMovement($db,$user,$material,$order['id'],'release',$quantity,
                ($nextQuantity?'Изменено количество':'Убрана позиция').' · '.$task['name'],null,$id);
    }
    return array_keys($materials);
}
