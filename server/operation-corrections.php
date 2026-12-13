<?php
declare(strict_types=1);

function readOperationTimeCorrections(PDO $db,array $scope): array {
    return query($db,'SELECT e.id,e.previous_minutes,e.new_minutes,e.previous_amount,e.new_amount,e.reason,e.created_at,
        o.name,u.name AS author,i.name AS item_name,i.teeth
        FROM operation_time_corrections e JOIN operations o ON o.lab_id=e.lab_id AND o.id=e.operation_id
        JOIN users u ON u.id=e.author_id
        LEFT JOIN production_tasks t ON t.id=o.production_task_id LEFT JOIN order_items i ON i.id=t.item_id
        WHERE e.lab_id=? AND e.order_id=? ORDER BY e.id DESC',$scope)->fetchAll();
}

function taskOperationForCorrection(PDO $db,array $order,string $taskId): array {
    $scope=[$order['lab_id'],$order['id']];
    $task=query($db,'SELECT t.*,i.quantity AS item_quantity FROM production_tasks t JOIN order_items i ON i.id=t.item_id
        WHERE t.lab_id=? AND t.order_id=? AND t.id=? AND t.finished_at IS NOT NULL AND NOT t.outsourced',[...$scope,$taskId])->fetch();
    requireValue((bool)$task,'Завершённое задание не найдено.',404);
    $linked=query($db,'SELECT * FROM operations WHERE lab_id=? AND order_id=? AND production_task_id=?',[...$scope,$taskId])->fetch();
    if ($linked) return $linked;

    $quantity=match($task['billing_unit']) {
        'piece'=>(int)$task['item_quantity']*1000,
        'gram','ml'=>(int)$task['actual_quantity'],
        default=>0,
    };
    $included=$order['warranty']||$task['billing_included'];
    // Older builds stored identical commercial rows independently. Use a matching unlinked row.
    $row=query($db,'SELECT * FROM operations WHERE lab_id=? AND order_id=? AND production_task_id IS NULL
        AND name=? AND minutes=? AND rate=? AND included=? AND billing_unit=? AND billing_quantity=?
        ORDER BY id LIMIT 1',[...$scope,$task['name'],$task['actual_minutes'],$task['billing_rate'],$included?'true':'false',
            $task['billing_unit'],$quantity])->fetch();
    requireValue((bool)$row,'Для этого задания не найдено соответствующее начисление.',409);
    return $row;
}

function correctOperationTime(PDO $db,array $user,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    $scope=[$order['lab_id'],$order['id']];
    $taskId=null;
    if ($order['planned_production']) {
        $taskId=id($data['task_id']??null);
        $operation=taskOperationForCorrection($db,$order,$taskId);
    } else {
        $operationId=text($data,'operation_id','Операция',19,true);
        requireValue(preg_match('/^[1-9][0-9]{0,18}$/D',$operationId)===1,'Выберите операцию.');
        $operation=query($db,'SELECT * FROM operations WHERE lab_id=? AND order_id=? AND id::text=?',
            [...$scope,$operationId])->fetch();
        requireValue((bool)$operation,'Операция не найдена.',404);
    }
    $previous=countValue($data['previous_minutes']??null,1440);
    $minutes=countValue($data['minutes']??null,1440);
    requireValue($previous===(int)$operation['minutes'],'Время уже изменилось. Обновите карточку заказа.',409);
    requireValue($previous!==$minutes,'Укажите новое фактическое время.');
    $reason=text($data,'reason','Причина изменения времени',300,true);
    $oldAmount=operationAmount($operation);
    $newAmount=operationBillingAmount($operation['billing_unit'],$minutes,(int)$operation['billing_quantity'],
        (int)$operation['rate'],$operation['included']);
    $total=(int)$order['total']+$newAmount-$oldAmount;
    requireValue($total>=0&&$total<=10000000000,'Сумма заказа выходит за допустимые пределы.',409);
    query($db,'UPDATE operations SET minutes=?,billing_amount=?,production_task_id=? WHERE lab_id=? AND order_id=? AND id=?',
        [$minutes,$newAmount,$taskId,...$scope,$operation['id']]);
    if ($taskId!==null) query($db,'UPDATE production_tasks SET actual_minutes=? WHERE lab_id=? AND order_id=? AND id=?',
        [$minutes,...$scope,$taskId]);
    query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$total,...$scope]);
    query($db,'INSERT INTO operation_time_corrections(lab_id,order_id,operation_id,previous_minutes,new_minutes,
        previous_amount,new_amount,reason,author_id) VALUES (?,?,?,?,?,?,?,?,?)',
        [...$scope,$operation['id'],$previous,$minutes,$oldAmount,$newAmount,$reason,$user['id']]);
    return ['id'=>$order['id']];
}
