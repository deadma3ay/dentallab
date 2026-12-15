<?php
declare(strict_types=1);
require_once __DIR__.'/route-load.php';
require_once __DIR__.'/route-replan.php';

function routeCoordinatePair(array $data,string $prefix='',bool $required=false): ?array {
    $lat=str_replace(',','.',text($data,$prefix.'latitude','Широта',16));
    $lon=str_replace(',','.',text($data,$prefix.'longitude','Долгота',16));
    if (!$required&&$lat===''&&$lon==='') return null;
    $decimal='/^-?[0-9]{1,3}(?:\.[0-9]{1,7})?$/D';
    requireValue(preg_match($decimal,$lat)===1&&preg_match($decimal,$lon)===1&&abs((float)$lat)<=90&&abs((float)$lon)<=180,
        'Укажите широту от −90 до 90 и долготу от −180 до 180.');
    return ['lat'=>(float)$lat,'lon'=>(float)$lon];
}

function storedRoutePoint(mixed $lat,mixed $lon): ?array {
    return $lat===null||$lon===null?null:['lat'=>(float)$lat,'lon'=>(float)$lon];
}

function writeRouteInputs(PDO $db,array $user,string $action,array $data): array {
    routePlanner($user);
    $lab=$user['lab_id'];
    if ($action==='routing-depot') {
        owner($user);
        $point=routeCoordinatePair($data,'',true);
        $minutes=countValue($data['minutes']??null,120);
        query($db,'INSERT INTO lab_routing_inputs(lab_id,latitude,longitude,service_minutes,author_id)
            VALUES (?,?,?,?,?) ON CONFLICT(lab_id) DO UPDATE SET latitude=excluded.latitude,longitude=excluded.longitude,
            service_minutes=excluded.service_minutes,author_id=excluded.author_id,updated_at=now()',
            [$lab,$point['lat'],$point['lon'],$minutes,$user['id']]);
    } elseif ($action==='routing-shift') {
        $courier=courierAccount($db,$lab,$data['courier']??null,true);
        [$day,$from,$to]=visitWindow(['visit_date'=>$data['date']??'','window_from'=>$data['from']??'','window_to'=>$data['to']??'']);
        if ($user['role']==='dispatcher'||isset($data['fingerprint']))
            requireValue(($data['fingerprint']??null)===routingInputSnapshot($db,$user,['date'=>$day,'courier'=>$courier['id']])['fingerprint'],
                'Смена или заявки изменились. Обновите данные для расчёта.',409);
        $start=routeCoordinatePair($data,'start_');
        $finish=routeCoordinatePair($data,'finish_');
        $load=courierLoad($db,$lab,$courier['id'],$day);
        $capacity=$load['capacity'];
        if (array_key_exists('capacity',$data)) {
            $capacity=$data['capacity']===''||$data['capacity']===null?null:countValue($data['capacity'],999999);
            requireValue($capacity===null||$capacity>=$load['carrying'],
                'У курьера уже больше мест. Сначала подтвердите их передачу.',409);
        }
        query($db,'INSERT INTO courier_shift_inputs(lab_id,courier_id,route_date,window_from,window_to,
            start_latitude,start_longitude,finish_latitude,finish_longitude,author_id,capacity_units) VALUES (?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(lab_id,courier_id,route_date) DO UPDATE SET window_from=excluded.window_from,window_to=excluded.window_to,
            start_latitude=excluded.start_latitude,start_longitude=excluded.start_longitude,
            finish_latitude=excluded.finish_latitude,finish_longitude=excluded.finish_longitude,
            capacity_units=excluded.capacity_units,author_id=excluded.author_id,updated_at=now()',
            [$lab,$courier['id'],$day,$from,$to,$start['lat']??null,$start['lon']??null,
                $finish['lat']??null,$finish['lon']??null,$user['id'],$capacity]);
        queueRouteReplan($db,$lab,$day,'shift_changed');
    } else {
        $visit=logisticsRecord($db,$user,id($data['id']??null));
        requireValue(!$visit['branch_check'],'Сначала сверьте изменения филиала в заявке.',409);
        requireValue(in_array($visit['status'],['new','scheduled','failed'],true),'Точка уже обслуживается или завершена.',409);
        $point=routeCoordinatePair($data);
        $minutes=($data['minutes']??'')===''?null:countValue($data['minutes'],120);
        $urgent=$data['urgent']??false;
        requireValue(is_bool($urgent),'Проверьте приоритет заявки.');
        query($db,'UPDATE logistics_requests SET route_latitude=?,route_longitude=?,route_service_minutes=?,route_urgent=?,
            route_confirmed_at=now(),route_confirmed_by=? WHERE lab_id=? AND id=?',
            [$point['lat']??null,$point['lon']??null,$minutes,$urgent?'true':'false',$user['id'],$lab,$visit['id']]);
        queueRouteReplan($db,$lab,$visit['visit_date'],$urgent&&!$visit['route_urgent']?'urgent':'visit_changed');
    }
    return ['ok'=>true];
}

function resolveRoutingPoint(array $visit): array {
    $sources=[
        'request'=>[$visit['route_latitude'],$visit['route_longitude']],
        'snapshot'=>[$visit['snapshot_lat'],$visit['snapshot_lon']],
        'branch'=>[$visit['branch_lat'],$visit['branch_lon']],
    ];
    foreach($sources as $source=>[$lat,$lon]) {
        $point=storedRoutePoint($lat,$lon);
        if ($point) return ['point'=>$point,'point_source'=>$source];
    }
    return ['point'=>null,'point_source'=>null];
}

function routeSeconds(string $time): int {
    [$hour,$minute,$second]=array_map('intval',explode(':',$time));
    return $hour*3600+$minute*60+$second;
}

function routeVisitFitsShift(array $window,int $minutes,array $vehicles,?string $assigned): bool {
    [$start,$end]=array_map('routeSeconds',$window);
    foreach($vehicles as $vehicle) {
        if ($assigned!==null&&$assigned!==$vehicle['id']) continue;
        [$from,$to]=array_map('routeSeconds',$vehicle['window']);
        if (min($to,$end)-max($from,$start)>=$minutes*60) return true;
    }
    return false;
}

function routeGroupWindow(array $members,array $vehicles): ?array {
    $assigned=array_values(array_unique(array_filter(array_column($members,'courier_id'))));
    if (count($assigned)>1||count(array_filter(array_column($members,'position')))>1) return null;
    $rows=array_map(static fn(array $visit): array=>$visit+[
        'window_from'=>$visit['window'][0],'window_to'=>$visit['window'][1],
    ],$members);
    $window=courierStopWindow($rows);
    return $window&&routeVisitFitsShift($window,array_sum(array_column($members,'service_minutes')),$vehicles,$assigned[0]??null)
        ?$window:null;
}

function planRoutingStops(array $pending,array $vehicles): array {
    $buckets=[];
    $proposed=[];
    foreach($pending as $visit) {
        if (!$visit['branch_id']||!$visit['point']||$visit['stop_id']) continue;
        $bucket=json_encode([$visit['branch_id'],$visit['address'],$visit['point']],JSON_THROW_ON_ERROR);
        $buckets[$bucket][]=$visit;
    }
    foreach($buckets as $remaining) {
        while (count($remaining)>1) {
            $first=array_shift($remaining);
            foreach($remaining as $index=>$candidate) {
                $members=[$first,$candidate];
                $window=routeGroupWindow($members,$vehicles);
                if ($window===null) continue;
                unset($remaining[$index]);
                foreach($remaining as $extraIndex=>$extra) {
                    $extended=routeGroupWindow([...$members,$extra],$vehicles);
                    if ($extended===null) continue;
                    $members[]=$extra;
                    $window=$extended;
                    unset($remaining[$extraIndex]);
                }
                foreach($members as $member) $proposed[$member['id']]=[$first['id'],$window];
                break;
            }
        }
    }
    $stops=[];
    foreach($pending as $visit) {
        [$key,$window]=$proposed[$visit['id']]??[$visit['stop_id']??$visit['id'],
            $visit['stop_id']?$visit['stop_window']:$visit['window']];
        $stops[$key]??=['id'=>$key,'window'=>$window,'visit_ids'=>[]];
        $stops[$key]['visit_ids'][]=$visit['id'];
    }
    $byVisit=array_column($pending,null,'id');
    foreach($stops as &$stop) if (count($stop['visit_ids'])===1) $stop['window']=$byVisit[$stop['visit_ids'][0]]['window'];
    unset($stop);
    return array_values($stops);
}

function routeWindowIssues(array $snapshot): array {
    $vehicles=$snapshot['vehicles'];
    foreach ($vehicles as $index=>$vehicle) $vehicles[$index]['available']=availableRouteCapacity($vehicle,$snapshot);
    $issues=[];
    foreach(routeCalculationStops($snapshot) as $items) {
        $head=$items[0];
        $points=array_filter(array_column($items,'point'));
        if (count(array_unique(array_map(static fn(array $point): string=>implode(',',$point),$points)))>1)
            $issues[]=['code'=>'stop_coordinates_disagree','visit_id'=>$head['id'],'address'=>$head['address']];
        $assigned=array_values(array_filter(array_column($items,'courier_id')))[0]??null;
        if ($vehicles===[]||($assigned&&!in_array($assigned,array_column($vehicles,'id'),true))) continue;
        if (!routeVisitFitsShift($head['stop_window'],array_sum(array_column($items,'service_minutes')),$vehicles,$assigned))
            $issues[]=['code'=>'outside_shift','visit_id'=>$head['id'],'address'=>$head['address']];
        foreach ($items as $item) {
            if (!isset($item['cargo'])) continue;
            $units=max($item['cargo']['in'],$item['cargo']['out']);
            if (!array_filter($vehicles,static fn($v)=> (!$assigned||$v['id']===$assigned)
                &&(!isset($v['available'])||($v['available']>0&&$v['available']>=$units))))
                $issues[]=['code'=>'capacity','visit_id'=>$item['id'],'address'=>$item['address']];
        }
    }
    return $issues;
}

function routingInputSnapshot(PDO $db,array $user,array $params): array {
    routePlanner($user);
    $lab=$user['lab_id'];
    $zone=LabClock::forLab($db,$lab);
    $day=optionalDate($params,'date','Дата маршрута')
        ??(new DateTimeImmutable('today',$zone))->format('Y-m-d');
    $courierId=empty($params['courier'])?null:courierAccount($db,$lab,$params['courier'])['id'];
    $profile=query($db,'SELECT latitude,longitude,service_minutes FROM lab_routing_inputs WHERE lab_id=?',[$lab])->fetch()?:null;
    $depot=$profile?storedRoutePoint($profile['latitude'],$profile['longitude']):null;
    $visits=query($db,"SELECT r.id,r.kind,r.status,r.courier_id,r.address,r.window_from,r.window_to,r.route_position,r.route_stop_id,
        (SELECT journal_enabled FROM labs WHERE id=r.lab_id) AS pilot,
        EXISTS(SELECT 1 FROM dental_branch_visit_checks v WHERE v.lab_id=r.lab_id AND v.request_id=r.id) AS branch_check,
        r.strict_handoff,r.clinic_id,
        (SELECT COALESCE(jsonb_agg(jsonb_build_object('id',s.id,'state',s.state,'rev',s.custody_revision,
            'in_custody',COALESCE(s.state='courier' AND s.holder_id=r.courier_id,false)) ORDER BY s.number),'[]'::jsonb)
            FROM logistics_shipments s WHERE s.lab_id=r.lab_id AND s.request_id=r.id AND NOT EXISTS
            (SELECT 1 FROM sample_assignments a WHERE a.lab_id=s.lab_id AND a.shipment_id=s.id AND a.withdrawn_at IS NOT NULL)) AS cargo,
        CASE WHEN r.strict_handoff THEN (SELECT max(e.id) FROM logistics_shipment_events e
            WHERE e.lab_id=r.lab_id AND e.request_id=r.id) END AS shipment_revision,
        CASE WHEN r.status='on_way' THEN (SELECT max(e.created_at) FROM logistics_events e
            WHERE e.lab_id=r.lab_id AND e.request_id=r.id AND e.status='on_way') END AS departed,
        r.route_stop_from,r.route_stop_to,r.arrived_at,r.route_latitude,r.route_longitude,r.route_service_minutes,r.route_delay_until,
        r.branch_snapshot->>'id' AS branch_id,o.number AS order_number,
        (r.route_urgent OR COALESCE(o.priority='urgent',false)) AS urgent,
        CASE WHEN r.address=r.branch_snapshot->>'address' THEN r.branch_snapshot->>'latitude' END AS snapshot_lat,
        CASE WHEN r.address=r.branch_snapshot->>'address' THEN r.branch_snapshot->>'longitude' END AS snapshot_lon,
        b.latitude AS branch_lat,b.longitude AS branch_lon
        FROM logistics_requests r LEFT JOIN orders o ON o.lab_id=r.lab_id AND o.id=r.order_id
        LEFT JOIN clinic_branches b ON b.lab_id=r.lab_id AND b.clinic_id=r.clinic_id AND b.id::text=r.branch_snapshot->>'id'
            AND b.address=r.address AND b.active
        WHERE r.lab_id=? AND r.visit_date=? AND r.status<>'canceled' AND (?::uuid IS NULL OR r.courier_id=?::uuid)
        ORDER BY r.route_position NULLS LAST,r.window_from,r.created_at,r.id",[$lab,$day,$courierId,$courierId])->fetchAll();
    $shifts=query($db,"SELECT u.id,u.name,s.window_from,s.window_to,s.start_latitude,s.start_longitude,s.finish_latitude,s.finish_longitude
        FROM users u LEFT JOIN courier_shift_inputs s ON s.lab_id=u.lab_id AND s.courier_id=u.id AND s.route_date=?
        WHERE u.lab_id=? AND u.role='courier' AND u.disabled_at IS NULL AND (?::uuid IS NULL OR u.id=?::uuid)
        ORDER BY u.name,u.id",[$day,$lab,$courierId,$courierId])->fetchAll();
    $issues=$depot?[]:[['code'=>'depot_missing']];
    $pending=[];
    $fixed=[];
    $frozen=courierFrozenStops($visits);
    $lastConfirmed=[];
    $delayUntil=[];
    foreach($visits as $visit) {
        if ($visit['branch_check']) $issues[]=['code'=>'branch_check','visit_id'=>$visit['id'],'address'=>$visit['address']];
        $item=['id'=>$visit['id'],'kind'=>$visit['kind'],'status'=>$visit['status'],'courier_id'=>$visit['courier_id'],
            'branch_id'=>$visit['branch_id'],'order_number'=>$visit['order_number'],
            'position'=>$visit['route_position']===null?null:(int)$visit['route_position'],
            'address'=>$visit['address'],'window'=>[$visit['window_from'],$visit['window_to']],
            'stop_id'=>$visit['route_stop_id'],'stop_window'=>[$visit['route_stop_from'],$visit['route_stop_to']],
            'service_minutes'=>(int)($visit['route_service_minutes']??$profile['service_minutes']??10),'urgent'=>$visit['urgent']]
            +resolveRoutingPoint($visit);
        $item['cargo']=routeCargo($item['kind'],json_decode($visit['cargo'],true,16,JSON_THROW_ON_ERROR));
        $item['cargo_revision']=hash('sha256',$visit['cargo']);
        if ($visit['strict_handoff']) $item+=['strict_handoff'=>true,'clinic_id'=>$visit['clinic_id'],
            'shipment_revision'=>$visit['shipment_revision']];
        if ($visit['pilot']) $item+=['check_stop'=>true,'clinic_id'=>$visit['clinic_id']];
        if (in_array($visit['status'],['new','scheduled'],true)&&!isset($frozen[$visit['route_stop_id']??''])) {
            $pending[]=$item;
            if (!$item['point']) $issues[]=['code'=>'coordinates_missing','visit_id'=>$item['id'],'address'=>$item['address']];
        } else {
            $courier=$visit['courier_id'];
            if ($courier&&$visit['status']==='on_way') {
                $item['arrival']=$visit['arrived_at'];
                $item['departed']=$visit['departed'];
                if (!isset($etaByDriver[$courier])) {
                    $latest=query($db,'SELECT points FROM courier_route_versions WHERE lab_id=? AND courier_id=? AND visit_date=?
                        ORDER BY revision DESC LIMIT 1',[$lab,$courier,$day])->fetchColumn();
                    $etaByDriver[$courier]=$latest?array_column(json_decode($latest,true,16,JSON_THROW_ON_ERROR),'eta_seconds','id'):[];
                }
                $item['published_eta']=$etaByDriver[$courier][$item['id']]??null;
            }
            $fixed[]=$item;
            if ($courier&&$item['point']&&$visit['arrived_at']&&$visit['arrived_at']>($lastConfirmed[$courier]['at']??''))
                $lastConfirmed[$courier]=['point'=>$item['point'],'at'=>$visit['arrived_at'],'visit_id'=>$item['id']];
            if ($courier&&$visit['status']==='on_way'&&$visit['route_delay_until']&&$visit['route_delay_until']>($delayUntil[$courier]??''))
                $delayUntil[$courier]=$visit['route_delay_until'];
        }
    }
    $vehicles=[];
    $assigned=array_column($pending,'courier_id');
    $known=array_column($shifts,'id');
    foreach($shifts as $shift) {
        $identity=$shift['id'];
        if (!$shift['window_from']) {
            if ($courierId||in_array($identity,$assigned,true))
                $issues[]=['code'=>'shift_missing','courier_id'=>$identity,'courier'=>$shift['name']];
            continue;
        }
        $start=storedRoutePoint($shift['start_latitude'],$shift['start_longitude']);
        $finish=storedRoutePoint($shift['finish_latitude'],$shift['finish_longitude']);
        $last=$lastConfirmed[$identity]??null;
        $vehicles[]=['id'=>$identity,'name'=>$shift['name'],'window'=>[$shift['window_from'],$shift['window_to']],
            'shift_start'=>$start,'shift_finish'=>$finish,'start'=>$last['point']??$start??$depot,'finish'=>$finish??$depot,
            'last_confirmed'=>$last,'delay_until'=>$delayUntil[$identity]??null]+courierLoad($db,$lab,$identity,$day);
    }
    if ($vehicles===[]) $issues[]=['code'=>'no_active_shift'];
    if ($pending===[]) $issues[]=['code'=>'no_pending_visits'];
    foreach($pending as $visit) if ($visit['courier_id']&&!in_array($visit['courier_id'],$known,true))
        $issues[]=['code'=>'courier_unavailable','visit_id'=>$visit['id'],'address'=>$visit['address']];
    $revisions=query($db,'SELECT courier_id,max(revision) AS revision FROM courier_route_versions
        WHERE lab_id=? AND visit_date=? AND (?::uuid IS NULL OR courier_id=?::uuid) GROUP BY courier_id ORDER BY courier_id',
        [$lab,$day,$courierId,$courierId])->fetchAll();
    $snapshot=['date'=>$day,'time_zone'=>$zone->getName(),'mode'=>$courierId?'svrp':'mvrp','depot'=>$depot,'revisions'=>$revisions,
        'service_minutes'=>(int)($profile['service_minutes']??10),'vehicles'=>$vehicles,'pending'=>$pending,'fixed'=>$fixed,
        'stops'=>planRoutingStops($pending,$vehicles)];
    $issues=[...$issues,...routeWindowIssues($snapshot)];
    $snapshot+=['issues'=>$issues,'ready'=>$issues===[]];
    return $snapshot+['fingerprint'=>hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR))];
}
