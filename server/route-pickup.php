<?php
declare(strict_types=1);

function routePickupOptions(PDO $db,array $user): array {
    routePlanner($user);
    return query($db,"SELECT c.id AS clinic,c.name,b.id AS branch,b.name AS office,b.address,b.contact,b.phone,
        b.opens_at,b.closes_at,b.revision,b.courier_note,b.latitude IS NOT NULL AND b.longitude IS NOT NULL AS mapped
        FROM clinics c LEFT JOIN clinic_branches b ON b.lab_id=c.lab_id AND b.clinic_id=c.id AND b.active
        WHERE c.lab_id=? ORDER BY c.name,b.name,c.id,b.id",[$user['lab_id']])->fetchAll();
}

// The workspace transaction protects the creation, assignment and event log together.
function addRoutePickup(PDO $db,array $user,array $data): array {
    routePlanner($user);
    $plan=courierRoute($db,$user,$data);
    requireValue(($data['validator']??null)===$plan['validator'],'Рейс изменился. Обновите маршрут перед добавлением.',409);
    requireValue(count($plan['points'])<100,'В этом рейсе уже 100 точек. Выберите другого курьера.',409);
    $driver=$plan['courier']['id'];
    $date=$plan['date'];
    $count=countValue($data['count']??1,20);
    $description=text($data,'contents','Состав отправления',240,true);
    $point=routeCoordinatePair($data);
    $request=['kind'=>'pickup','clinic'=>id($data['clinic']??null),'branch'=>$data['branch']??null,'visit_date'=>$date,
        'address'=>$data['address']??null,'contact'=>$data['contact']??null,'comment'=>$data['comment']??'',
        'window_from'=>$data['from']??null,'window_to'=>$data['to']??null,
        'shipment_count'=>$count,'shipment_contents'=>array_fill(0,$count,$description),
        'pickup_review'=>['date'=>$date,'from'=>$data['from']??null,'to'=>$data['to']??null,'count'=>$count,
            'ready'=>$data['ready']??false,'branch'=>$data['branch']??null,'revision'=>$data['revision']??null]];
    $id=logisticsWrite($db,$user,'logistics-new',$request)['id'];
    if ($point) query($db,'UPDATE logistics_requests SET route_latitude=?,route_longitude=?,route_confirmed_at=now(),
        route_confirmed_by=? WHERE lab_id=? AND id=?',[$point['lat'],$point['lon'],$user['id'],$user['lab_id'],$id]);
    logisticsWrite($db,$user,'logistics-status',['id'=>$id,'status'=>'scheduled','courier_id'=>$driver]);
    return ['id'=>$id];
}

function localRouteSuggestion(PDO $db,array $user,array $plan): array {
    routePlanner($user);
    $snapshot=routingInputSnapshot($db,$user,['date'=>$plan['date'],'courier'=>$plan['courier']['id']]);
    $pace=routePace($db,$user['lab_id'],$plan['date']);
    $problem=remainingRouteProblem($snapshot,null,$pace['seconds_per_km']);
    $solution=solveRemainingRoute($problem,approximateRouteMatrix($problem,$pace));
    $result=normalizeRouteCalculation($snapshot,$solution);
    validateShiftWindows($snapshot,$result);
    checkProposalLoads(proposalLoads($snapshot,$result));
    $order=$groups=$times=[];
    $pending=false;
    $fixed=array_column($snapshot['fixed'],null,'id');
    foreach ($plan['points'] as $point) {
        if (!isset($fixed[$point['id']])) { $pending=true;continue; }
        requireValue(!$pending,'Перед начатым визитом есть незакрытые точки. Сначала сверьте их с курьером.',409);
        $order[]=$point['id'];
    }
    foreach ($result['routes'][0]['stops'] as $stop) {
        if (count($stop['visit_ids'])>1) $groups[]=$stop['visit_ids'];
        foreach ($stop['visit_ids'] as $id) {
            $order[]=$id;
            $times[$id]=$stop['service_start_seconds'];
        }
    }
    requireValue(count($order)===count($plan['points'])&&count($order)<=100,'Обновите состав рейса.',409);
    $forecast=$result['routes'][0];
    $forecast['anchor_id']=$problem['start']['anchor'];
    return ['fingerprint'=>hash('sha256',$snapshot['fingerprint'].json_encode($pace,JSON_THROW_ON_ERROR)),'points'=>$order,'forecast'=>$forecast,'groups'=>$groups,'times'=>$times,
        'finish'=>$solution['finish'],'start'=>$problem['start'],'pace'=>publicRoutePace($pace)];
}
