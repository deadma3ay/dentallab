<?php
declare(strict_types=1);
require_once __DIR__.'/reserve-review.php';

function setProductionReserveAllowance(PDO $db,array $user,array $data): array {
    owner($user);
    $allowance=$data['allowance']??null;
    requireValue((is_int($allowance)||is_string($allowance))&&preg_match('/^(?:[0-9]|[1-9][0-9]|100)$/D',(string)$allowance)===1,
        'Укажите допуск целым числом от 0 до 100%.');
    saveReserveRule($db,$user,$data,(int)$allowance);
    return ['ok'=>true]+reserveRuleSettings($db,$user['lab_id']);
}

function changeProductionReserve(PDO $db,array $user,array $order,array $task,string $action,array $data): array {
    requireActiveProduction($order);
    if (isset($data['material_id'])) $task=taskSupply($task,id($data['material_id']));
    requireValue($task['material_id']&&$task['started_at'],'Дополнительный материал доступен для начатой операции.',409);
    requireValue(($data['material_revision']??null)===(int)$task['material_revision'],
        'Резерв изменился. Обновите задание.',409);
    $lab=$user['lab_id'];
    $scope=[$lab,$order['id'],$task['id'],$task['material_id']];
    $request=query($db,"SELECT id,quantity FROM production_reserve_requests
        WHERE lab_id=? AND order_id=? AND task_id=? AND material_id=? AND status='pending'",$scope)->fetch();
    $base=(int)($task['base_material_quantity']??$task['required_quantity']);
    $current=(int)$task['required_quantity'];
    $automatic=false;
    $note='';
    if ($action==='production-reserve-request') {
        requireValue(!$request,'Для этой операции уже есть запрос на согласовании.',409);
        $quantity=milliQuantity($data['quantity']??null);
        requireValue($quantity<=PHP_INT_MAX-$current,'Общий объём материала превышает допустимый предел.');
        $reason=text($data,'reason','Причина запроса',300,true);
        $allowance=(int)query($db,'SELECT production_reserve_allowance FROM labs WHERE id=?',[$lab])->fetchColumn();
        $id=query($db,'INSERT INTO production_reserve_requests(lab_id,order_id,task_id,material_id,quantity,reason,requested_by,
            norm_at_request,required_at_request,allowance_at_request) VALUES (?,?,?,?,?,?,?,?,?,?) RETURNING id',
            [...$scope,$quantity,$reason,$user['id'],$base,$current,$allowance])->fetchColumn();
        $allowed=intdiv($base,100)*$allowance+intdiv(($base%100)*$allowance,100);
        $automatic=$current+$quantity-$base<=$allowed;
        if (!$automatic) {
            notify($db,$lab,'task_reserve_requested','task-reserve-requested:'.$id,'order',$order['id']);
            routeExtraReserve($db,$lab,$id);
            return ['id'=>$id,'status'=>'pending'];
        }
    } else {
        if ($action==='production-reserve-senior') checkReserveAuthority($db,$user,$data);
        else owner($user);
        requireValue($request&&$request['id']===id($data['request_id']??null),'Запрос уже рассмотрен или недоступен.',409);
        $id=$request['id'];
        $quantity=(int)$request['quantity'];
        $decision=text($data,'decision','Решение',16,true);
        requireValue(in_array($decision,['approved','rejected'],true),'Выберите решение.');
        $note=text($data,'note','Комментарий к решению',300,$decision==='rejected');
        if ($action==='production-reserve-senior') query($db,'UPDATE production_reserve_requests SET reviewed_under=?
            WHERE lab_id=? AND id=?',[$data['rule_revision'],$lab,$id]);
        if ($decision==='rejected') {
            decideProductionReserve($db,$user,$task,$id,'rejected',$note,false);
            return ['id'=>$id,'status'=>'rejected'];
        }
    }

    if (!empty($task['ordinal'])) {
        query($db,'UPDATE production_task_supplies SET base_material_quantity=?,required_quantity=?
            WHERE lab_id=? AND order_id=? AND task_id=? AND material_id=?',[$base,$current+$quantity,...$scope]);
        query($db,'UPDATE production_tasks SET material_revision=material_revision+1 WHERE lab_id=? AND id=?',[$lab,$task['id']]);
    } else query($db,'UPDATE production_tasks SET base_material_quantity=?,required_quantity=?,material_revision=material_revision+1
        WHERE lab_id=? AND id=?',[$base,$current+$quantity,$lab,$task['id']]);
    decideProductionReserve($db,$user,$task,$id,'approved',$note,$automatic);
    allocateProductionMaterial($db,$user,$task['material_id']);
    return ['id'=>$id,'status'=>'approved'];
}

function decideProductionReserve(PDO $db,array $user,array $task,string $id,string $status,string $note,bool $automatic): void {
    query($db,"UPDATE production_reserve_requests SET status=?,automatic=?,decided_by=?,decided_at=now(),decision_note=?
        WHERE lab_id=? AND id=?",[$status,$automatic?'true':'false',$automatic?null:$user['id'],$note,$user['lab_id'],$id]);
    if (!$automatic&&$task['technician_id'])
        notify($db,$user['lab_id'],'task_reserve_'.$status,'task-reserve-'.$status.':'.$id,'production',$task['order_id'],
            'account',$task['technician_id']);
}

function cancelPendingProductionReserve(PDO $db,array $user,string $order,?string $task,string $reason): void {
    query($db,"UPDATE production_reserve_requests SET status='canceled',decided_by=?,decided_at=now(),decision_note=?
        WHERE lab_id=? AND order_id=? AND status='pending' AND (?::uuid IS NULL OR task_id=?::uuid)",
        [$user['id'],$reason,$user['lab_id'],$order,$task,$task]);
}

function productionReserveHistory(PDO $db,array $scope): array {
    return query($db,'SELECT r.id,r.status,r.quantity,r.reason,r.automatic,r.requested_at,r.decided_at,r.decision_note,
        r.norm_at_request,r.required_at_request,r.allowance_at_request,r.reviewed_under,
        t.name AS operation,i.name AS item_name,m.unit,m.name AS material,u.name AS requester,v.name AS reviewer
        FROM production_reserve_requests r JOIN production_tasks t ON r.lab_id=t.lab_id AND r.task_id=t.id
        JOIN order_items i ON i.id=t.item_id JOIN materials m ON m.lab_id=t.lab_id AND m.id=r.material_id
        JOIN users u ON u.id=r.requested_by LEFT JOIN users v ON v.id=r.decided_by
        WHERE r.lab_id=? AND r.order_id=? ORDER BY r.requested_at DESC,r.id LIMIT 100',$scope)->fetchAll();
}
