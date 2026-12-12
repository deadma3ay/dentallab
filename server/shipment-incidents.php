<?php
declare(strict_types=1);

function shipmentIncidentHistory(PDO $db,array $visit): array {
    return query($db,'SELECT i.id,i.shipment_id,i.kind,i.reason,i.holder_name,i.reported_at,i.closed_at,
        i.decision,i.resolution,s.number,u.name AS author,c.name AS reviewer
        FROM shipment_incidents i JOIN logistics_shipments s
            ON s.lab_id=i.lab_id AND s.request_id=i.request_id AND s.id=i.shipment_id
        JOIN users u ON u.lab_id=i.lab_id AND u.id=i.reported_by
        LEFT JOIN users c ON c.lab_id=i.lab_id AND c.id=i.closed_by
        WHERE i.lab_id=? AND i.request_id=? ORDER BY i.closed_at IS NULL DESC,i.reported_at DESC',
        [$visit['lab_id'],$visit['id']])->fetchAll();
}

// The workspace transaction holds the lab lock. An incident does not transfer custody.
function reportShipmentIncident(PDO $db,array $user,array $visit,array $data): array {
    $lab=$user['lab_id'];
    $courier=$user['role']==='courier';
    if (!$courier) manageClinic($user);
    $ids=$data['shipment_ids']??null;
    requireValue(is_array($ids)&&array_is_list($ids)&&count($ids)===1,'Выберите одно место.');
    $shipment=id($ids[0]);
    $kind=$data['incident_kind']??null;
    requireValue(in_array($kind,['lost','damaged'],true),'Укажите утрату или повреждение.');
    $reason=text($data,'note','Обстоятельства',500,true);
    $scope=[$lab,$visit['id'],$shipment];
    $item=query($db,'SELECT * FROM logistics_shipments WHERE lab_id=? AND request_id=? AND id=? FOR UPDATE',$scope)->fetch();
    requireValue($item&&$item['state']==='courier'&&(!$courier||$item['holder_id']===$user['id']),
        'Место не числится у этого курьера. Сверьте передачу.',409);
    requireValue(($data['custody_revision']??null)===(int)$item['custody_revision'],
        'Состояние места изменилось. Обновите заявку и сверьте держателя.',409);
    requireValue(!query($db,'SELECT 1 FROM shipment_incidents WHERE lab_id=? AND request_id=? AND shipment_id=?
        AND closed_at IS NULL',$scope)->fetchColumn(),'По этому месту уже открыт инцидент.',409);
    $incident=query($db,'INSERT INTO shipment_incidents(lab_id,request_id,shipment_id,custody_revision,
        kind,reason,holder_id,holder_name,reported_by) VALUES(?,?,?,?,?,?,?,?,?) RETURNING id',
        [...$scope,$item['custody_revision'],$kind,$reason,$item['holder_id'],$item['holder_name'],$user['id']])->fetchColumn();
    query($db,'UPDATE logistics_shipments SET custody_revision=custody_revision+1 WHERE lab_id=? AND request_id=? AND id=?',$scope);
    notify($db,$lab,'shipment_'.$kind,'shipment:'.$incident,'logistics',$visit['id'],'clinic_staff',null,$user['id']);
    return ['id'=>$visit['id'],'status'=>$visit['status'],'incident_id'=>$incident];
}

function closeShipmentIncident(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $visit=logisticsRecord($db,$user,id($data['id']??null));
    $decision=$data['decision']??null;
    requireValue(in_array($decision,['resume','return'],true)&&($data['confirmed']??false)===true,
        'Подтвердите фактическое местонахождение и результат проверки.');
    $reason=text($data,'resolution','Результат проверки',500,true);
    $incident=query($db,"SELECT i.* FROM shipment_incidents i JOIN logistics_shipments s
        ON s.lab_id=i.lab_id AND s.request_id=i.request_id AND s.id=i.shipment_id
        WHERE i.lab_id=? AND i.request_id=? AND i.id=? AND i.closed_at IS NULL
            AND s.state='courier' AND s.holder_id IS NOT DISTINCT FROM i.holder_id
            AND s.holder_name=i.holder_name AND s.custody_revision=i.custody_revision+1 FOR UPDATE",
        [$lab,$visit['id'],id($data['incident_id']??null)])->fetch();
    requireValue((bool)$incident,'Инцидент закрыт или держатель изменился. Обновите заявку.',409);
    $shipment=$incident['shipment_id'];
    query($db,'UPDATE shipment_incidents SET closed_at=clock_timestamp(),closed_by=?,decision=?,resolution=?
        WHERE lab_id=? AND request_id=? AND id=?',[$user['id'],$decision,$reason,$lab,$visit['id'],$incident['id']]);
    // Do the actual return through the normal guarded path. A rejected transfer
    // rolls back the resolution as well. A pickup still needs separate sample QC.
    if ($decision==='return') {
        $pickup=$visit['kind']==='pickup';
        requireValue(!$pickup||!$visit['fitting_id'],'Приёмку примерки нужно подтвердить отдельно.',409);
        logisticsWrite($db,$user,$pickup?'logistics-shipment-accept':'logistics-shipment-return',
            ['id'=>$visit['id'],'shipment_ids'=>[$shipment]]);
    } else {
        query($db,'UPDATE logistics_shipments SET custody_revision=custody_revision+1
            WHERE lab_id=? AND request_id=? AND id=?',[$lab,$visit['id'],$shipment]);
    }
    notify($db,$lab,'shipment_resolved','shipment-closed:'.$incident['id'],'logistics',$visit['id'],'clinic_staff',null,$user['id']);
    return ['id'=>$visit['id'],'incident_id'=>$incident['id']];
}
