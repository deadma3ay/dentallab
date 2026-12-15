<?php
declare(strict_types=1);
require_once __DIR__.'/courier-marks.php';
require_once __DIR__.'/route-load.php';

function courierAccount(PDO $db,string $lab,mixed $courier,bool $active=false): array {
    $account=query($db,"SELECT id,name FROM users WHERE lab_id=? AND id=? AND role='courier'".
        ($active?' AND disabled_at IS NULL':''),[$lab,id($courier)])->fetch();
    requireValue((bool)$account,'Курьер не найден.',404);
    return $account;
}

function courierActions(array $point): array {
    if (!empty($point['branch_check'])) return $point['status']==='on_way'?['problem']:[];
    $transitions=logisticsNext($point);
    if ($point['status']==='scheduled'&&in_array('on_way',$transitions,true)) return ['depart'];
    if ($point['status']!=='on_way'||!in_array('failed',$transitions,true)) return [];
    if (!$point['arrived_at']) return ['arrive','delay','problem'];
    return [$point['kind']==='pickup'?'collect':'deliver','delay','problem'];
}

function courierRoute(PDO $db,array $user,array $params,?array $proposalIds=null): array {
    $lab=$user['lab_id'];
    $driver=$user['role']==='courier';
    if (!$driver) routePlanner($user);
    $courier=$driver?['id'=>$user['id'],'name'=>$user['name']]:courierAccount($db,$lab,$params['courier']??null);
    $date=optionalDate($params,'date','Дата маршрута')??(new DateTimeImmutable('today',LabClock::zone()))->format('Y-m-d');
    $key=[$lab,$courier['id'],$date];
    $visible=$driver?' AND r.route_position IS NOT NULL':'';
    $queryKey=$key;
    if ($proposalIds!==null) {
        $visible=' AND (r.route_position IS NOT NULL OR r.id=ANY(?::uuid[]))';
        $queryKey[]='{'.implode(',',array_map('id',$proposalIds)).'}';
    }
    $points=query($db,"SELECT r.id,r.kind,r.status,r.address,r.contact,r.comment,r.window_from,r.window_to,r.route_position,
        EXISTS(SELECT 1 FROM dental_branch_visit_checks v WHERE v.lab_id=r.lab_id AND v.request_id=r.id) AS branch_check,
        r.route_stop_id,r.route_stop_from,r.route_stop_to,r.branch_snapshot->>'id' AS branch_id,
        r.strict_handoff,r.clinic_id,r.route_latitude,r.route_longitude,
        r.fitting_id,COALESCE(r.kind='delivery' AND (r.fitting_id IS NOT NULL OR o.handover_mode='delivery'),false) AS receipt_required,
        CASE WHEN r.address=r.branch_snapshot->>'address' THEN r.branch_snapshot->>'latitude' END AS snapshot_lat,
        CASE WHEN r.address=r.branch_snapshot->>'address' THEN r.branch_snapshot->>'longitude' END AS snapshot_lon,
        b.latitude AS branch_lat,b.longitude AS branch_lon,
        COALESCE(r.route_service_minutes,profile.service_minutes,10) AS service_minutes,
        r.arrived_at,o.status AS order_status,o.number AS order_number,c.name AS clinic,
        actual.last_event_at,actual.departed_at,actual.handed_at,shipment.items AS shipments
        FROM logistics_requests r JOIN clinics c ON c.lab_id=r.lab_id AND c.id=r.clinic_id
        LEFT JOIN clinic_branches b ON b.lab_id=r.lab_id AND b.clinic_id=r.clinic_id AND b.id::text=r.branch_snapshot->>'id'
            AND b.address=r.address AND b.active
        LEFT JOIN lab_routing_inputs profile ON profile.lab_id=r.lab_id
        LEFT JOIN orders o ON o.lab_id=r.lab_id AND o.id=r.order_id
        CROSS JOIN LATERAL (SELECT COALESCE(max(id),0) AS id FROM logistics_events
            WHERE lab_id=r.lab_id AND request_id=r.id AND status IN ('new','scheduled','rescheduled')) dispatch
        CROSS JOIN LATERAL (SELECT max(e.created_at) AS last_event_at,
            max(e.created_at) FILTER (WHERE e.id>dispatch.id AND e.status='on_way') AS departed_at,
            max(e.created_at) FILTER (WHERE e.id>dispatch.id AND
                e.status=CASE WHEN r.kind='pickup' THEN 'picked_up' ELSE 'completed' END) AS handed_at
            FROM logistics_events e WHERE e.lab_id=r.lab_id AND e.request_id=r.id) actual
        CROSS JOIN LATERAL (SELECT COALESCE(jsonb_agg(jsonb_build_object('id',s.id,'number',s.number,
            'contents',s.contents,'state',s.state,'holder_name',s.holder_name,
            'in_custody',COALESCE(s.holder_id=r.courier_id AND s.state='courier',false),
            'custody_revision',s.custody_revision,
            'incident',(SELECT i.kind FROM shipment_incidents i WHERE i.lab_id=s.lab_id AND i.request_id=s.request_id
                AND i.shipment_id=s.id AND i.closed_at IS NULL)) ORDER BY s.number),'[]'::jsonb) AS items
            FROM logistics_shipments s WHERE s.lab_id=r.lab_id AND s.request_id=r.id
                AND NOT EXISTS(SELECT 1 FROM sample_assignments a WHERE a.lab_id=s.lab_id AND a.shipment_id=s.id
                    AND a.withdrawn_at IS NOT NULL)) shipment
        WHERE r.lab_id=? AND r.courier_id=? AND r.visit_date=? AND r.status<>'canceled' $visible
        ORDER BY r.route_position NULLS LAST,r.window_from,r.created_at,r.id LIMIT 101",$queryKey)->fetchAll();
    $latest=query($db,'SELECT revision,created_at,points FROM courier_route_versions WHERE lab_id=? AND courier_id=? AND visit_date=?
        ORDER BY revision DESC LIMIT 1',$key)->fetch()?:null;
    $etas=$latest?array_column(json_decode($latest['points'],true,16,JSON_THROW_ON_ERROR),'eta_seconds','id'):[];
    unset($latest['points']);
    $policy=$driver?null:query($db,'SELECT l.journal_enabled,s.window_from,s.window_to FROM labs l
        LEFT JOIN courier_shift_inputs s ON s.lab_id=l.id AND s.courier_id=? AND s.route_date=?
        WHERE l.id=?',[$courier['id'],$date,$lab])->fetch();
    $load=courierLoad($db,$lab,$courier['id'],$date);
    $validator=hash('sha256',json_encode([$key,$latest,$points,$policy,$load],JSON_THROW_ON_ERROR));
    foreach($points as &$point) {
        $point['actions']=courierActions($point);
        $point['shipments']=json_decode($point['shipments'],true,8,JSON_THROW_ON_ERROR);
        if (!$driver) $point['cargo']=routeCargo($point['kind'],$point['shipments']);
        $point['eta_seconds']=$point['route_position']===null?null:($etas[$point['id']]??null);
        unset($point['order_status']);
        $point['point']=resolveRoutingPoint($point)['point'];
        if ($policy&&$policy['journal_enabled']) {
            $point['check_stop']=true;
            if ($policy['window_from']) $point['stop_shift']=[$policy['window_from'],$policy['window_to']];
        }
        unset($point['route_latitude'],$point['route_longitude'],$point['snapshot_lat'],$point['snapshot_lon'],
            $point['branch_lat'],$point['branch_lon']);
        if ($driver && !$point['branch_check'] && $point['point']) $point['navigation_point']=$point['point'];
        if ($driver) unset($point['branch_id'],$point['clinic_id'],$point['point'],$point['service_minutes']);
    }
    $result=['courier'=>$courier,'date'=>$date,'points'=>$points,'published'=>$latest,'validator'=>$validator];
    $result['load']=['capacity'=>$load['capacity'],'carrying'=>$load['carrying']];
    if ($driver) $result['synced_at']=(int)floor(microtime(true)*1000);
    if (!$driver) {
        $result['versions']=query($db,'SELECT revision,created_at FROM courier_route_versions
            WHERE lab_id=? AND courier_id=? AND visit_date=? ORDER BY revision DESC',$key)->fetchAll();
        $result['stop_suggestions']=courierStopSuggestions($points);
    }
    return $result;
}

function publishCourierRoute(PDO $db,array $user,array $data): array {
    routePlanner($user);
    $plan=courierRoute($db,$user,$data);
    requireValue(hash_equals($plan['validator'],text($data,'validator','Версия маршрута',64,true)),
        'Визиты изменились. Обновите маршрут перед публикацией.',409);
    $assigned=$plan['points'];
    $ids=$data['points']??null;
    requireValue(is_array($ids)&&array_is_list($ids)&&count($ids)>0&&count($ids)<=100&&count($ids)===count($assigned),
        'Маршрут должен включать все точки дня, до 100 точек.');
    $order=array_map('id',$ids);
    $etas=[];
    if (isset($data['suggestion'])) {
        $current=localRouteSuggestion($db,$user,$plan);
        foreach ($current['forecast']['stops'] as $stop)
            foreach ($stop['visit_ids'] as $id) $etas[$id]=$stop['arrival_seconds'];
        requireValue($current['fingerprint']===$data['suggestion']&&$current['points']===$order&&
            $current['groups']===($data['groups']??[]),'Предложение изменилось. Обновите маршрут.',409);
    }
    $byId=array_column($assigned,null,'id');
    requireValue(count(array_unique($order))===count($assigned)&&!array_diff($order,array_keys($byId)),
        'В маршруте есть повторяющиеся или недоступные точки.');
    foreach($assigned as $index=>$point) {
        requireValue(!$point['branch_check'],'Есть изменения филиалов. Сверьте адреса визитов перед публикацией.',409);
        requireValue($point['status']==='scheduled'||$point['id']===$order[$index],
            'Текущие, завершённые и проблемные визиты нельзя переставлять.',409);
    }
    $stops=assignCourierStops($db,$assigned,$order,$data['groups']??null);
    $points=array_map(static fn(string $id): array=>$byId[$id],$order);
    if ($user['role']==='dispatcher') validateDispatchSequence($db,$plan,$user['lab_id'],$points,$stops);
    return ['revision'=>saveCourierRouteVersion($db,$user,$plan,$points,
        array_combine($order,range(1,count($order))),$stops,$etas,$current['forecast']??null)];
}

function saveCourierRouteVersion(PDO $db,array $user,array $plan,array $points,array $positions,array $stops,array $etas,?array $forecast=null): int {
    $lab=$user['lab_id'];
    $courier=$plan['courier']['id'];
    courierAccount($db,$lab,$courier,true);
    $date=$plan['date'];
    $profile=routeLoadProfile($plan['load'],routeLoadGroups($points,$stops));
    checkProposalLoads([$profile]);
    $snapshot=[];
    foreach($points as $row) {
        $point=$row['id'];
        $row['route_position']=$positions[$point];
        $row['eta_seconds']=$etas[$point]??($row['status']!=='scheduled'?$row['eta_seconds']??null:null);
        [$row['route_stop_id'],$row['route_stop_from'],$row['route_stop_to']]=$stops[$point]??[null,null,null];
        query($db,'UPDATE logistics_requests SET route_position=?,route_stop_id=?,route_stop_from=?,route_stop_to=?
            WHERE lab_id=? AND id=?',[$row['route_position'],$row['route_stop_id'],$row['route_stop_from'],$row['route_stop_to'],$lab,$point]);
        unset($row['actions'],$row['branch_id'],$row['clinic_id'],$row['point'],$row['service_minutes']);
        $snapshot[]=$row;
    }
    $revision=($plan['published']['revision']??0)+1;
    query($db,'INSERT INTO courier_route_versions(lab_id,courier_id,visit_date,revision,points,author_id,courier_name,forecast,load_plan)
        VALUES (?,?,?,?,?,?,?,?::jsonb,?::jsonb)',[$lab,$courier,$date,$revision,json_encode($snapshot,JSON_THROW_ON_ERROR),$user['id'],
            $plan['courier']['name'],$forecast===null?null:json_encode($forecast,JSON_THROW_ON_ERROR),
            json_encode($profile,JSON_THROW_ON_ERROR)]);
    notify($db,$lab,'route','route:'.$date.':'.$revision,'route',$courier,'account',$courier,null,$date);
    return $revision;
}

function courierAction(PDO $db,array $user,array $data): array {
    requireValue($user['role']==='courier','Действие доступно назначенному курьеру.',403);
    $visit=logisticsRecord($db,$user,id($data['id']??null));
    requireValue($visit['route_position']!==null,'Дождитесь публикации маршрута.',409);
    $action=text($data,'step','Действие',16,true);
    requireValue(($data['route_stop_id']??null)===$visit['route_stop_id'],'Состав визита изменился. Обновите маршрут.',409);
    if ($action==='incident') return reportShipmentIncident($db,$user,$visit,$data);
    if ($visit['branch_confirmation']!==null&&$action!=='problem') {
        $revision=query($db,'SELECT max(revision) FROM courier_route_versions WHERE lab_id=? AND courier_id=? AND visit_date=?',
            [$user['lab_id'],$user['id'],$visit['visit_date']])->fetchColumn();
        requireValue(($data['offline']['revision']??$data['route_revision']??null)===$revision,
            'После сверки филиала откройте текущую версию маршрута.',409);
    }
    requireValue(!$visit['branch_check']||$action==='problem','Данные филиала изменились. Свяжитесь с лабораторией.',409);
    requireValue(in_array($action,courierActions($visit),true),'Действие недоступно для этого визита.',409);
    if ($action==='delay') {
        $minutes=countValue($data['minutes']??null,240);
        query($db,"UPDATE logistics_requests SET route_delay_until=now()+make_interval(mins=>?::int) WHERE lab_id=? AND id=?",
            [$minutes,$user['lab_id'],$visit['id']]);
        recordLogisticsEvent($db,$user,$visit['id'],'routing_delay','Ожидаемая задержка '.$minutes.' мин.');
        return ['id'=>$visit['id'],'status'=>'on_way'];
    }
    $requests=courierActionRequests($db,$user,$visit,$action);
    if ($action==='arrive') {
        foreach($requests as $request) {
            query($db,'UPDATE logistics_requests SET arrived_at=now() WHERE lab_id=? AND id=?',
                [$user['lab_id'],$request['id']]);
            recordLogisticsEvent($db,$user,$request['id'],'arrived','');
        }
        return ['id'=>$visit['id'],'status'=>'on_way'];
    }
    $status=match($action) { 'depart'=>'on_way','collect'=>'picked_up','deliver'=>'completed','problem'=>'failed' };
    $note=text($data,'note','Причина',500,$status==='failed');
    $currentStatus=$status;
    foreach($requests as $request) {
        $updated=advanceLogistics($db,$user,$request,$status,$note,$data['shipment_ids']??null,$data);
        if ($request['id']===$visit['id']) $currentStatus=$updated;
    }
    return ['id'=>$visit['id'],'status'=>$currentStatus];
}
