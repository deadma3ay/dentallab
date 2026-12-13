<?php
declare(strict_types=1);

function orderPositionDelivery(PDO $db,array $order): array {
    return query($db,"SELECT i.id::text AS id,i.name,i.quantity,i.unit,i.teeth,i.quality_checked_at,
        COALESCE(i.input_kind,'digital') IN ('digital','both') AND o.source='digital' AND dental_cad_blocked(i.lab_id,i.order_id,i.id) AS cad_blocked,
        r.id AS delivery_request_id,c.handoff_id,CASE WHEN c.handoff_id IS NOT NULL THEN 'completed' ELSE r.status END AS delivery_status
        FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
        LEFT JOIN order_handoff_items c ON c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id
        LEFT JOIN delivery_items d ON d.lab_id=i.lab_id AND d.order_id=i.order_id AND d.item_id=i.id
            AND d.released_at IS NULL
        LEFT JOIN logistics_requests r ON r.lab_id=d.lab_id AND r.id=d.request_id
        WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",[$order['lab_id'],$order['id']])->fetchAll();
}

function availableDeliveryPositions(array $positions): array {
    return array_values(array_filter($positions,static fn(array $item): bool=>$item['quality_checked_at']!==null&&$item['delivery_status']===null));
}

function orderDeliveryChoices(array $order,array $positions): array {
    if (($order['handover_mode']??null)==='self') return [];
    $available=array_values(array_filter(availableDeliveryPositions($positions),static fn(array $i): bool=>empty($i['cad_blocked'])));
    if (($order['handover_mode']??null)==='delivery'&&!$order['allow_partial_handoff']&&count($available)!==count($positions)) return [];
    return $available;
}

function deliverySelection(PDO $db,array $order,array $data): array {
    requireValue(($order['handover_mode']??null)!=='self','Для наряда выбран самовывоз.',409);
    if ($order['source']==='digital') requireReviewedCadForItems($db,$order,$data['item_ids']??null);
    $available=array_column(orderDeliveryChoices($order,orderPositionDelivery($db,$order)),'id');
    if (($order['handover_mode']??null)==='delivery') requireActiveProduction($order);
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
    if (($order['handover_mode']??null)==='delivery'&&!$order['allow_partial_handoff'])
        requireValue(count($ids)===count($available),'Клиника принимает только полный комплект.',409);
    return $ids;
}

function syncPositionDeliveryDraft(PDO $db,array $order,?array $reopened=null): void {
    if (($order['handover_mode']??null)==='self') return;
    $scope=[$order['lab_id'],$order['id']];
    if ($order['status']==='canceled'||orderDeliveryChoices($order,orderPositionDelivery($db,$order))===[]) {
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

// A partially successful visit cannot be canceled wholesale. Retain the
// confirmed handoffs and release only returned packages still at the lab.
function closeReturnedDeliveryRemainders(PDO $db,array $user,array $order): void {
    $scope=[$user['lab_id'],$order['id']];
    $requests=query($db,"SELECT r.id FROM logistics_requests r JOIN delivery_items d
        ON d.lab_id=r.lab_id AND d.request_id=r.id AND d.order_id=r.order_id AND d.released_at IS NULL
        JOIN logistics_shipments s ON s.lab_id=d.lab_id AND s.request_id=d.request_id AND s.id=d.shipment_id
        LEFT JOIN order_handoff_items c ON c.lab_id=d.lab_id AND c.order_id=d.order_id AND c.item_id=d.item_id
        WHERE r.lab_id=? AND r.order_id=? AND r.kind='delivery' AND r.status IN ('failed','scheduled')
        GROUP BY r.id HAVING bool_or(s.state='received') AND bool_or(s.state='origin')
        AND bool_and((s.state='origin' AND c.item_id IS NULL) OR (s.state='received' AND c.item_id IS NOT NULL))",
        $scope)->fetchAll(PDO::FETCH_COLUMN);
    foreach ($requests as $request) {
        query($db,"UPDATE delivery_items d SET released_at=now() FROM logistics_shipments s
            WHERE d.lab_id=? AND d.order_id=? AND d.request_id=? AND d.released_at IS NULL
            AND s.lab_id=d.lab_id AND s.request_id=d.request_id AND s.id=d.shipment_id AND s.state='origin'",
            [...$scope,$request]);
        query($db,"UPDATE logistics_requests SET status='completed' WHERE lab_id=? AND order_id=? AND id=?",
            [...$scope,$request]);
        recordLogisticsEvent($db,$user,$request,'completed','Частичная сдача. Невручённые места возвращены, остаток наряда отменён.');
    }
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
