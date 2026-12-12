<?php
declare(strict_types=1);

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
    owner($user);
    $lab=$user['lab_id'];
    if ($action==='routing-depot') {
        $point=routeCoordinatePair($data,'',true);
        $minutes=countValue($data['minutes']??null,120);
        query($db,'INSERT INTO lab_routing_inputs(lab_id,latitude,longitude,service_minutes,author_id)
            VALUES (?,?,?,?,?) ON CONFLICT(lab_id) DO UPDATE SET latitude=excluded.latitude,longitude=excluded.longitude,
            service_minutes=excluded.service_minutes,author_id=excluded.author_id,updated_at=now()',
            [$lab,$point['lat'],$point['lon'],$minutes,$user['id']]);
    } elseif ($action==='routing-shift') {
        $courier=courierAccount($db,$lab,$data['courier']??null);
        [$day,$from,$to]=visitWindow(['visit_date'=>$data['date']??'','window_from'=>$data['from']??'','window_to'=>$data['to']??'']);
        $start=routeCoordinatePair($data,'start_');
        $finish=routeCoordinatePair($data,'finish_');
        query($db,'INSERT INTO courier_shift_inputs(lab_id,courier_id,route_date,window_from,window_to,
            start_latitude,start_longitude,finish_latitude,finish_longitude,author_id) VALUES (?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(lab_id,courier_id,route_date) DO UPDATE SET window_from=excluded.window_from,window_to=excluded.window_to,
            start_latitude=excluded.start_latitude,start_longitude=excluded.start_longitude,
            finish_latitude=excluded.finish_latitude,finish_longitude=excluded.finish_longitude,
            author_id=excluded.author_id,updated_at=now()',
            [$lab,$courier['id'],$day,$from,$to,$start['lat']??null,$start['lon']??null,
                $finish['lat']??null,$finish['lon']??null,$user['id']]);
        queueRouteReplan($db,$lab,$day,'shift_changed');
    } else {
        $visit=logisticsRecord($db,$user,id($data['id']??null));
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

function routeWindowIssues(array $pending,array $vehicles): array {
    $stops=[];
    foreach($pending as $visit) $stops[$visit['stop_id']??$visit['id']][]=$visit;
    $issues=[];
    foreach($stops as $items) {
        $head=$items[0];
        $points=array_filter(array_column($items,'point'));
        if (count(array_unique(array_map(static fn(array $point): string=>implode(',',$point),$points)))>1)
            $issues[]=['code'=>'stop_coordinates_disagree','visit_id'=>$head['id'],'address'=>$head['address']];
        [$start,$end]=array_map('routeSeconds',count($items)>1?$head['stop_window']:$head['window']);
        $needed=60*array_sum(array_column($items,'service_minutes'));
        $eligible=array_values(array_filter($vehicles,static fn(array $vehicle): bool=>
            !$head['courier_id']||$head['courier_id']===$vehicle['id']));
        if ($eligible===[]) continue;
        $fits=false;
        foreach($eligible as $vehicle) {
            [$from,$to]=array_map('routeSeconds',$vehicle['window']);
            if (min($to,$end)-max($from,$start)>=$needed) {
                $fits=true;
                break;
            }
        }
        if (!$fits) $issues[]=['code'=>'outside_shift','visit_id'=>$head['id'],'address'=>$head['address']];
    }
    return $issues;
}

function routingInputSnapshot(PDO $db,array $user,array $params): array {
    owner($user);
    $lab=$user['lab_id'];
    $day=optionalDate($params,'date','Дата маршрута')
        ??(new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
    $courierId=empty($params['courier'])?null:courierAccount($db,$lab,$params['courier'])['id'];
    $profile=query($db,'SELECT latitude,longitude,service_minutes FROM lab_routing_inputs WHERE lab_id=?',[$lab])->fetch()?:null;
    $depot=$profile?storedRoutePoint($profile['latitude'],$profile['longitude']):null;
    $visits=query($db,"SELECT r.id,r.kind,r.status,r.courier_id,r.address,r.window_from,r.window_to,r.route_position,r.route_stop_id,
        r.route_stop_from,r.route_stop_to,r.arrived_at,r.route_latitude,r.route_longitude,r.route_service_minutes,r.route_delay_until,
        (r.route_urgent OR COALESCE(o.priority='urgent',false)) AS urgent,
        r.branch_snapshot->>'latitude' AS snapshot_lat,r.branch_snapshot->>'longitude' AS snapshot_lon,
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
        $item=['id'=>$visit['id'],'kind'=>$visit['kind'],'status'=>$visit['status'],'courier_id'=>$visit['courier_id'],
            'position'=>$visit['route_position']===null?null:(int)$visit['route_position'],
            'address'=>$visit['address'],'window'=>[$visit['window_from'],$visit['window_to']],
            'stop_id'=>$visit['route_stop_id'],'stop_window'=>[$visit['route_stop_from'],$visit['route_stop_to']],
            'service_minutes'=>(int)($visit['route_service_minutes']??$profile['service_minutes']??10),'urgent'=>$visit['urgent']]
            +resolveRoutingPoint($visit);
        if (in_array($visit['status'],['new','scheduled'],true)&&!isset($frozen[$visit['route_stop_id']??''])) {
            $pending[]=$item;
            if (!$item['point']) $issues[]=['code'=>'coordinates_missing','visit_id'=>$item['id'],'address'=>$item['address']];
        } else {
            $fixed[]=$item;
            $courier=$visit['courier_id'];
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
            'last_confirmed'=>$last,'delay_until'=>$delayUntil[$identity]??null];
    }
    if ($vehicles===[]) $issues[]=['code'=>'no_active_shift'];
    if ($pending===[]) $issues[]=['code'=>'no_pending_visits'];
    foreach($pending as $visit) if ($visit['courier_id']&&!in_array($visit['courier_id'],$known,true))
        $issues[]=['code'=>'courier_unavailable','visit_id'=>$visit['id'],'address'=>$visit['address']];
    $issues=[...$issues,...routeWindowIssues($pending,$vehicles)];
    $revisions=query($db,'SELECT courier_id,max(revision) AS revision FROM courier_route_versions
        WHERE lab_id=? AND visit_date=? AND (?::uuid IS NULL OR courier_id=?::uuid) GROUP BY courier_id ORDER BY courier_id',
        [$lab,$day,$courierId,$courierId])->fetchAll();
    $snapshot=['date'=>$day,'time_zone'=>'Asia/Yekaterinburg','mode'=>$courierId?'svrp':'mvrp','depot'=>$depot,'revisions'=>$revisions,
        'service_minutes'=>(int)($profile['service_minutes']??10),'vehicles'=>$vehicles,'pending'=>$pending,'fixed'=>$fixed,
        'issues'=>$issues,'ready'=>$issues===[]];
    return $snapshot+['fingerprint'=>hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR))];
}
