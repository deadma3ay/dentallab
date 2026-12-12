<?php
declare(strict_types=1);

function routeCalculationScope(array $snapshot,array $params): array {
    return [$snapshot['date'],$snapshot['mode']==='svrp'?id($params['courier']):null];
}

function routeCalculationState(array $row,string $fingerprint): string {
    if ($row['fingerprint']!==$fingerprint) return 'stale';
    if ($row['state']==='running'&&$row['expired']) {
        if ($row['provider_id']) return 'provider_waiting';
        return (int)$row['provider_dispatches']>0?'submission_unknown':'interrupted';
    }
    return $row['state'];
}

function latestRouteCalculation(PDO $db,string $lab,string $day,?string $courier): ?array {
    return query($db,"SELECT *,COALESCE(lease_until<=now(),true) AS expired FROM route_calculations
        WHERE lab_id=? AND route_date=? AND courier_id IS NOT DISTINCT FROM ?::uuid
        ORDER BY sequence DESC LIMIT 1",[$lab,$day,$courier])->fetch()?:null;
}

function readRouteCalculation(PDO $db,array $user,array $params): array {
    $snapshot=routingInputSnapshot($db,$user,$params);
    [$day,$courier]=routeCalculationScope($snapshot,$params);
    $row=latestRouteCalculation($db,$user['lab_id'],$day,$courier);
    if (!$row) return ['calculation'=>null];
    $state=routeCalculationState($row,$snapshot['fingerprint']);
    $result=$state==='ready'?json_decode($row['result'],true,512,JSON_THROW_ON_ERROR):null;
    if ($result) {
        $addresses=array_column($snapshot['pending'],'address','id');
        $couriers=array_column($snapshot['vehicles'],'name','id');
        foreach($result['routes'] as &$route) {
            $route['courier']=$couriers[$route['courier_id']];
            foreach($route['stops'] as &$stop) $stop['address']=$addresses[$stop['visit_ids'][0]];
            unset($stop);
        }
        unset($route);
        foreach($result['excluded'] as &$stop) $stop['address']=$addresses[$stop['visit_ids'][0]];
        unset($stop);
    }
    return ['calculation'=>['id'=>$row['id'],'state'=>$state,'at'=>$row['created_at'],'result'=>$result]];
}

function queueRouteCalculation(PDO $db,array $user,array $data): array {
    owner($user);
    $day=optionalDate($data,'date','Дата маршрута');
    requireValue($day!==null,'Укажите дату маршрута.');
    $courier=empty($data['courier'])?null:id($data['courier']);
    $lab=$user['lab_id'];
    // writeWorkspace serializes mutations for this laboratory.
    $snapshot=routingInputSnapshot($db,$user,$data);
    requireValue($snapshot['ready'],'Уточните данные для расчёта.',409);
    $last=latestRouteCalculation($db,$lab,$day,$courier);
    if ($last&&in_array(routeCalculationState($last,$snapshot['fingerprint']),
        ['queued','running','ready','provider_waiting','submission_unknown'],true))
        return ['ok'=>true,'id'=>$last['id']];
    query($db,"UPDATE route_calculations SET state='stale',lease_until=NULL
        WHERE lab_id=? AND route_date=? AND courier_id IS NOT DISTINCT FROM ?::uuid
        AND state IN ('queued','running','ready')",[$lab,$day,$courier]);
    $id=query($db,"INSERT INTO route_calculations(lab_id,courier_id,route_date,author_id,fingerprint)
        VALUES (?,?,?,?,?) RETURNING id",[$lab,$courier,$day,$user['id'],$snapshot['fingerprint']])->fetchColumn();
    return ['ok'=>true,'id'=>$id];
}

function routeCalculationSnapshot(PDO $db,array $job): ?array {
    $actor=query($db,"SELECT id,role,lab_id FROM users WHERE id=? AND lab_id=? AND role='owner' AND disabled_at IS NULL",
        [$job['author_id'],$job['lab_id']])->fetch();
    if (!$actor) return null;
    try {
        $snapshot=routingInputSnapshot($db,$actor,['date'=>$job['route_date'],'courier'=>$job['courier_id']]);
    } catch (RequestError $e) {
        if ($e->getCode()===404) return null;
        throw $e;
    }
    return $snapshot['ready']&&$snapshot['fingerprint']===$job['fingerprint']?$snapshot:null;
}

function claimRouteCalculation(PDO $db,?string $only=null,bool $resume=false): ?array {
    $eligible=$resume&&$only!==null
        ?"state='queued' OR (state='running' AND provider_id IS NOT NULL AND COALESCE(lease_until<=now(),true))"
        :"state='queued'";
    $job=query($db,"WITH next AS (
        SELECT id FROM route_calculations WHERE ($eligible) AND (?::uuid IS NULL OR id=?::uuid)
        ORDER BY sequence FOR UPDATE SKIP LOCKED LIMIT 1
    ) UPDATE route_calculations j SET state='running',lease_until=now()+interval '10 minutes'
      FROM next WHERE j.id=next.id RETURNING j.*",[$only,$only])->fetch();
    if (!$job) return null;
    $snapshot=routeCalculationSnapshot($db,$job);
    if ($snapshot) return ['job'=>$job,'snapshot'=>$snapshot];
    query($db,"UPDATE route_calculations SET state='stale',lease_until=NULL
        WHERE id=? AND state='running' AND lease_until=? AND lease_until>now()",[$job['id'],$job['lease_until']]);
    return null;
}

function routeCalculationStops(array $snapshot): array {
    $stops=[];
    foreach($snapshot['pending'] as $visit) $stops[$visit['stop_id']??$visit['id']][]=$visit;
    return $stops;
}

function normalizeRouteCalculation(array $snapshot,array $solution): array {
    $stops=routeCalculationStops($snapshot);
    $vehicles=array_column($snapshot['vehicles'],null,'id');
    $routes=[];
    $excluded=[];
    requireValue(is_array($solution['routes']??null)&&is_array($solution['excluded']??null),'Неполный ответ расчёта.');
    foreach($solution['routes'] as $route) {
        $driver=$route['courier_id']??null;
        requireValue(is_string($driver)&&isset($vehicles[$driver])&&!isset($routes[$driver])&&is_array($route['stops']??null),
            'Неизвестный или повторный курьер в расчёте.');
        $rows=[];
        $last=-1;
        foreach($route['stops'] as $point) {
            $key=$point['stop']??null;
            $eta=$point['arrival_seconds']??null;
            requireValue(is_string($key)&&isset($stops[$key])&&is_int($eta)&&$eta>=$last&&$eta>=0&&$eta<86400,
                'Повторная точка, неизвестная точка или неверное время прибытия.');
            foreach($stops[$key] as $visit)
                requireValue(!$visit['courier_id']||$driver===$visit['courier_id'],'Расчёт сменил назначенного курьера.');
            $rows[]=['visit_ids'=>array_column($stops[$key],'id'),'arrival_seconds'=>$eta];
            $last=$eta;
            unset($stops[$key]);
        }
        $routes[$driver]=['courier_id'=>$driver,'stops'=>$rows];
    }
    foreach($solution['excluded'] as $point) {
        $key=$point['stop']??null;
        requireValue(is_string($key)&&isset($stops[$key]),'Повторная или неизвестная исключённая точка.');
        $reason=$point['reason']??'unassigned';
        if (!in_array($reason,['time_window','vehicle','capacity','unassigned'],true)) $reason='unassigned';
        $excluded[]=['visit_ids'=>array_column($stops[$key],'id'),'reason'=>$reason];
        unset($stops[$key]);
    }
    requireValue($stops===[],'В расчёте отсутствуют точки.');
    return ['routes'=>array_values($routes),'excluded'=>$excluded];
}

function finishRouteCalculation(PDO $db,array $job,?array $solution): bool {
    $snapshot=routeCalculationSnapshot($db,$job);
    $result=null;
    $state=$snapshot?'failed':'stale';
    if ($snapshot&&$solution!==null) {
        try {
            $result=normalizeRouteCalculation($snapshot,$solution);
            $state='ready';
        } catch (RequestError) {
            // A malformed result cannot be displayed as a proposal.
        }
    }
    return query($db,"UPDATE route_calculations SET state=?,result=?::jsonb,lease_until=NULL
        WHERE id=? AND state='running' AND lease_until=? AND lease_until>now()",
        [$state,$result?json_encode($result,JSON_THROW_ON_ERROR):null,$job['id'],$job['lease_until']])->rowCount()===1;
}
