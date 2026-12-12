<?php
declare(strict_types=1);

function orderPositionDelivery(PDO $db,array $order): array {
    return query($db,'SELECT i.id::text AS id,i.name,i.quantity,i.unit,i.teeth,i.quality_checked_at,
        r.id AS delivery_request_id,r.status AS delivery_status
        FROM order_items i LEFT JOIN delivery_items d ON d.lab_id=i.lab_id AND d.order_id=i.order_id AND d.item_id=i.id
            AND d.released_at IS NULL
        LEFT JOIN logistics_requests r ON r.lab_id=d.lab_id AND r.id=d.request_id
        WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id',[$order['lab_id'],$order['id']])->fetchAll();
}

function availableDeliveryPositions(array $positions): array {
    return array_values(array_filter($positions,static fn(array $item): bool=>$item['quality_checked_at']!==null&&$item['delivery_status']===null));
}

function deliverySelection(PDO $db,array $order,array $data): array {
    requireValue(empty($order['handover_mode']),'Для наряда выбран самовывоз.',409);
    if ($order['source']==='digital') requireReviewedCad($db,$order);
    $available=array_column(availableDeliveryPositions(orderPositionDelivery($db,$order)),'id');
    requireValue(in_array($order['status'],['production','quality','ready','transferred'],true),
        'В заказе пока нет позиций, доступных к доставке.',409);
    requireValue($available!==[],'Все проверенные позиции уже распределены по доставкам.',409);
    if (!isset($data['item_ids'])) {
        requireValue(in_array($order['status'],['ready','transferred'],true),'Выберите готовые позиции для частичной доставки.',409);
        return $available;
    }
    $selected=$data['item_ids'];
    requireValue(is_array($selected)&&array_is_list($selected)&&count($selected)>0&&count($selected)<=20,
        'Выберите позиции для доставки.');
    foreach($selected as $item) {
        requireValue(is_string($item)||is_int($item),'Проверьте выбранные позиции.');
    }
    $ids=array_map('strval',$selected);
    requireValue(count(array_unique($ids))===count($ids)&&!array_diff($ids,$available),
        'Доступны только проверенные позиции без назначенной доставки.',409);
    return $ids;
}

function syncPositionDeliveryDraft(PDO $db,array $order,?array $reopened=null): void {
    if (!empty($order['handover_mode'])) return;
    $scope=[$order['lab_id'],$order['id']];
    if ($order['status']==='canceled'||availableDeliveryPositions(orderPositionDelivery($db,$order))===[]) {
        query($db,'UPDATE orders SET delivery_draft=NULL WHERE lab_id=? AND id=?',$scope);
    } elseif ($reopened) {
        restoreDeliveryDraft($db,$order,$reopened);
    } elseif (!$order['delivery_draft']) {
        prepareDeliveryDraft($db,$order);
    }
}

function restoreDeliveryDraft(PDO $db,array $order,array $visit): void {
    $draft=['address'=>$visit['address'],'contact'=>$visit['contact']];
    if ($visit['branch']) $draft['branch']=$visit['branch']['name'];
    query($db,'UPDATE orders SET delivery_draft=? WHERE lab_id=? AND id=?',
        [json_encode($draft,JSON_THROW_ON_ERROR),$order['lab_id'],$order['id']]);
}

function releaseDeliveryPositions(PDO $db,string $lab,string $request): void {
    query($db,'UPDATE delivery_items SET released_at=now() WHERE lab_id=? AND request_id=? AND released_at IS NULL',[$lab,$request]);
}

function advancePositionDelivery(PDO $db,array $user,array $order,array $visit,string $status): void {
    if ($status==='canceled') {
        releaseDeliveryPositions($db,$order['lab_id'],$visit['id']);
        syncPositionDeliveryDraft($db,$order,$visit);
        return;
    }
    if (!in_array($order['status'],['ready','transferred'],true)) return;
    $states=array_column(orderPositionDelivery($db,$order),'delivery_status');
    if ($states===[]) return;
    $current=$order['status'];
    if ($current==='ready'&&!array_diff($states,['on_way','completed'])) {
        productionStatus($db,$user,$order,'transferred');
        $current='transferred';
    }
    if ($current==='transferred'&&!array_diff($states,['completed'])) productionStatus($db,$user,$order,'delivered');
}
