<?php
declare(strict_types=1);

// Send the logistics contact and window only. The order and its files, prices,
// medical details and events remain in the clinical workspace.
function dispatchVisit(PDO $db,array $user,array $params): array {
    routePlanner($user);
    $visit=logisticsRecord($db,$user,id($params['id']??null));
    requireValue(!$visit['local_intake'],'Это приёмка в лаборатории.',404);
    $cargo=logisticsShipments($db,$user['lab_id'],$visit['id']);
    $row=array_intersect_key($visit,array_flip(['id','kind','status','visit_date','window_from','window_to',
        'clinic','address','contact','comment','courier','courier_id','route_latitude','route_longitude',
        'route_urgent','route_service_minutes','route_stop_id','branch_check','route_position']));
    $row['places']=count($cargo);
    $row['branch']=!empty($visit['branch']);
    $row['fitting_id']=!empty($visit['fitting_id']);
    if ($visit['branch_check']) {
        $row['branch_change']=visitBranchChange($db,$visit);
        unset($row['branch_change']['current']['confirmation']);
    }
    $open=in_array($visit['status'],['new','scheduled','failed'],true)
        &&($visit['order_status']!=='canceled'||$visit['kind']==='return');
    $row['can_edit']=$open&&!$visit['branch_check'];
    $row['can_move']=$open&&(!$visit['fitting_id']||$visit['kind']==='pickup');
    $row['can_assign']=$row['can_edit']&&$visit['route_position']===null&&!in_array('courier',array_column($cargo,'state'),true);
    $row['dispatch_version']=hash('sha256',json_encode([$visit,$cargo],JSON_THROW_ON_ERROR));
    return $row;
}

// Labels are separate from the provider input and must not affect its fingerprint.
function dispatchLabels(PDO $db,array $user,array $snapshot): array {
    $ids=array_column([...$snapshot['pending'],...$snapshot['fixed']],'id');
    if (!$ids) return [];
    $rows=query($db,"SELECT r.id,c.name AS clinic,r.branch_snapshot->>'name' AS branch,r.route_delay_until AS delay_until
        FROM logistics_requests r JOIN clinics c ON c.lab_id=r.lab_id AND c.id=r.clinic_id
        WHERE r.lab_id=? AND r.visit_date=? AND r.id=ANY(?::uuid[]) AND NOT r.local_intake",
        [$user['lab_id'],$snapshot['date'],'{'.implode(',',$ids).'}'])->fetchAll();
    return array_column($rows,null,'id');
}

// A manual sequence has no road estimates. Even with zero travel time, all the
// remaining stops must fit in the driver's shift, in the chosen order.
function validateDispatchSequence(PDO $db,array $plan,string $lab,array $points,array $stops): void {
    $shift=query($db,'SELECT window_from,window_to FROM courier_shift_inputs
        WHERE lab_id=? AND route_date=? AND courier_id=?',[$lab,$plan['date'],$plan['courier']['id']])->fetch();
    requireValue((bool)$shift,'Перед публикацией укажите смену курьера.',409);
    $cursor=routeSeconds($shift['window_from']);
    $end=routeSeconds($shift['window_to']);
    $frozen=courierFrozenStops($points);
    foreach ($points as $row) {
        if ($row['status']!=='scheduled'||isset($frozen[$row['route_stop_id']??''])) continue;
        $stop=$stops[$row['id']]??null;
        $cursor=max($cursor,routeSeconds($stop[1]??$row['window_from']))+60*$row['service_minutes'];
        requireValue($cursor<=min($end,routeSeconds($stop[2]??$row['window_to'])),
            'Визит не помещается в окно или смену. Проверьте порядок точек и время обслуживания.',409);
    }
}

// Check the version after locking the lab and resolving idempotent replays.
function checkDispatchVisit(PDO $db,array $user,array $data): array {
    $row=dispatchVisit($db,$user,$data);
    requireValue($row['dispatch_version']===($data['dispatch_version']??null),
        'Заявка или груз изменились. Обновите визит.',409);
    return $row;
}

function dispatchAssign(PDO $db,array $user,array $data): array {
    $row=checkDispatchVisit($db,$user,$data);
    requireValue($row['can_assign'],'Для назначения нужен неопубликованный визит с проверенным адресом.',409);
    $driver=courierAccount($db,$user['lab_id'],$data['courier_id']??null,true);
    if ($row['status']!=='scheduled') {
        return logisticsWrite($db,$user,'logistics-status',['id'=>$row['id'],'status'=>'scheduled','courier_id'=>$driver['id']]);
    }
    requireValue($driver['id']!==$row['courier_id'],'Этот курьер уже назначен.',409);
    assignLogisticsCourier($db,$user,$row,$driver['id'],$driver['name']);
    recordLogisticsEvent($db,$user,$row['id'],'scheduled','Назначен курьер · '.$driver['name']);
    queueRouteReplan($db,$user['lab_id'],$row['visit_date'],'scheduled');
    return ['id'=>$row['id'],'status'=>'scheduled'];
}
