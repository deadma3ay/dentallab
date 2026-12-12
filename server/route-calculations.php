<?php
declare(strict_types=1);

const ROUTE_CALCULATION_IN_PROGRESS=['queued','running','ready','provider_waiting','submission_unknown'];

function routeCalculationScope(array $snapshot,array $params): array {
    return [$snapshot['date'],$snapshot['mode']==='svrp'?id($params['courier']):null];
}

function routeCalculationState(array $row,string $fingerprint): string {
    if ($row['published_revisions']!==null) return 'published';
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

function supersedeRouteCalculation(PDO $db,string $lab,string $day,?string $courier): void {
    query($db,"UPDATE route_calculations SET state='stale',lease_until=NULL
        WHERE lab_id=? AND route_date=? AND courier_id IS NOT DISTINCT FROM ?::uuid
        AND state IN ('queued','running','ready') AND published_revisions IS NULL",[$lab,$day,$courier]);
}

function queueRouteReplan(PDO $db,string $lab,string $day,string $reason): void {
    if ($day<(new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d')) return;
    $owner=query($db,"SELECT u.id,u.lab_id,u.role FROM users u WHERE u.lab_id=? AND u.role='owner'
        AND u.disabled_at IS NULL AND EXISTS (SELECT 1 FROM courier_route_versions v WHERE v.lab_id=u.lab_id AND v.visit_date=?)
        ORDER BY u.id LIMIT 1",[$lab,$day])->fetch();
    if (!$owner) return;
    $snapshot=routingInputSnapshot($db,$owner,['date'=>$day]);
    $last=latestRouteCalculation($db,$lab,$day,null);
    if ($last&&$last['fingerprint']===$snapshot['fingerprint']) return;
    supersedeRouteCalculation($db,$lab,$day,null);
    if ($snapshot['pending']===[]) return;
    $reasons=$last&&$last['state']==='queued'?json_decode($last['replan_reasons'],true,16,JSON_THROW_ON_ERROR):[];
    $reasons=array_values(array_unique([...$reasons,$reason]));
    query($db,"INSERT INTO route_calculations(lab_id,route_date,author_id,fingerprint,replan_reasons,available_at,input_ready)
        VALUES (?,?,?,?,?::jsonb,clock_timestamp()+interval '30 seconds',?)",
        [$lab,$day,$owner['id'],$snapshot['fingerprint'],json_encode($reasons,JSON_THROW_ON_ERROR),$snapshot['ready']?'true':'false']);
}

function routeCalculationSummary(array $row,string $fingerprint,bool $inputReady): array {
    $state=routeCalculationState($row,$fingerprint);
    $reasons=json_decode($row['replan_reasons'],true,16,JSON_THROW_ON_ERROR);
    if ($state==='queued'&&$reasons!==[]&&!$inputReady) $state='needs_input';
    return ['id'=>$row['id'],'state'=>$state,'at'=>$row['created_at'],'replan_reasons'=>$reasons];
}

function describeRoutingStop(array $stop,array $visits): array {
    $members=array_map(static fn(string $id): array=>array_intersect_key($visits[$id],array_flip(['id','kind','order_number'])),
        $stop['visit_ids']);
    return $stop+['address'=>$visits[$stop['visit_ids'][0]]['address'],'visits'=>$members];
}

function readRouteCalculation(PDO $db,array $user,array $params): array {
    $snapshot=routingInputSnapshot($db,$user,$params);
    [$day,$courier]=routeCalculationScope($snapshot,$params);
    $lab=$user['lab_id'];
    $row=latestRouteCalculation($db,$user['lab_id'],$day,$courier);
    $dayReplan=false;
    if ($courier!==null) {
        $dayJob=latestRouteCalculation($db,$lab,$day,null);
        $dayReplan=$dayJob&&$dayJob['published_revisions']===null&&$dayJob['state']!=='stale'&&$dayJob['replan_reasons']!=='[]';
    }
    if (!$row) return ['calculation'=>null,'day_replan'=>$dayReplan];
    $calculation=routeCalculationSummary($row,$snapshot['fingerprint'],$snapshot['ready']);
    $result=$calculation['state']==='ready'?json_decode($row['result'],true,512,JSON_THROW_ON_ERROR):null;
    if ($result) {
        $visits=array_column($snapshot['pending'],null,'id');
        $positions=array_column($snapshot['pending'],'position','id');
        $couriers=array_column($snapshot['vehicles'],'name','id');
        foreach($result['routes'] as &$route) {
            $route['courier']=$couriers[$route['courier_id']];
            $route['stops']=array_map(static fn(array $stop): array=>describeRoutingStop($stop,$visits),$route['stops']);
        }
        unset($route);
        $result['excluded']=array_map(static fn(array $stop): array=>describeRoutingStop($stop,$visits),$result['excluded']);
        $result['published_exclusions']=array_values(array_filter($result['excluded'],
            static fn(array $stop): bool=>array_filter(array_map(static fn(string $id): ?int=>$positions[$id],$stop['visit_ids']))!==[]));
    }
    return ['calculation'=>$calculation+['result'=>$result],'day_replan'=>$dayReplan];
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
    if ($last&&in_array(routeCalculationState($last,$snapshot['fingerprint']),ROUTE_CALCULATION_IN_PROGRESS,true))
        return ['ok'=>true,'id'=>$last['id']];
    supersedeRouteCalculation($db,$lab,$day,$courier);
    $id=query($db,"INSERT INTO route_calculations(lab_id,courier_id,route_date,author_id,fingerprint)
        VALUES (?,?,?,?,?) RETURNING id",[$lab,$courier,$day,$user['id'],$snapshot['fingerprint']])->fetchColumn();
    return ['ok'=>true,'id'=>$id];
}

function publishRouteCalculation(PDO $db,array $user,array $data): array {
    owner($user);
    $jobId=id($data['id']??null);
    $lab=$user['lab_id'];
    $row=query($db,'SELECT * FROM route_calculations WHERE id=? AND lab_id=? FOR UPDATE',[$jobId,$lab])->fetch();
    requireValue((bool)$row,'Предложение не найдено.',404);
    if ($row['published_revisions']!==null)
        return ['revisions'=>json_decode($row['published_revisions'],true,16,JSON_THROW_ON_ERROR)];
    $day=$row['route_date'];
    $scope=['date'=>$day,'courier'=>$row['courier_id']];
    $snapshot=routingInputSnapshot($db,$user,$scope);
    $latest=latestRouteCalculation($db,$lab,$day,$row['courier_id']);
    requireValue($latest['id']===$jobId&&$snapshot['ready']&&routeCalculationState($latest,$snapshot['fingerprint'])==='ready',
        'Визиты или маршрут изменились. Запросите новый расчёт перед публикацией.',409);
    $proposal=json_decode($row['result'],true,16,JSON_THROW_ON_ERROR);
    $positions=array_column($snapshot['pending'],'position','id');
    foreach($proposal['excluded'] as $stop) foreach($stop['visit_ids'] as $visit)
        requireValue($positions[$visit]===null,'Вне предложения остались опубликованные визиты. Уточните их в действующем маршруте.',409);
    $fixed=array_column($snapshot['fixed'],null,'id');
    $names=array_column($snapshot['vehicles'],'name','id');
    $revisions=[];
    foreach($proposal['routes'] as $route) {
        if ($route['stops']===[]) continue;
        $courier=$route['courier_id'];
        $planned=[];
        $groups=[];
        $etas=[];
        foreach($route['stops'] as $stop) {
            $ids=$stop['visit_ids'];
            if (count($ids)>1) $groups[]=$ids;
            foreach($ids as $id) {
                $planned[]=$id;
                $etas[$id]=$stop['arrival_seconds'];
                $visit=logisticsRecord($db,$user,$id);
                requireValue(($visit['courier_id']===null||$visit['courier_id']===$courier)
                    &&in_array($visit['status'],['new','scheduled'],true)
                    &&($visit['order_status']!=='canceled'||$visit['kind']==='return'),'Заявка больше недоступна для планирования.',409);
                if ($visit['status']==='new') {
                    logisticsWrite($db,$user,'logistics-status',['id'=>$id,'status'=>'scheduled','courier_id'=>$courier,
                        'note'=>'Назначено из предложения маршрута'],false);
                } elseif ($visit['courier_id']===null) {
                    assignLogisticsCourier($db,$user,$visit,$courier,$names[$courier]);
                    recordLogisticsEvent($db,$user,$id,'scheduled','Назначено из предложения маршрута');
                }
            }
        }
        $plan=courierRoute($db,$user,['date'=>$day,'courier'=>$courier],$planned);
        $byId=array_column($plan['points'],null,'id');
        $keep=array_values(array_filter($plan['points'],static fn(array $point): bool=>
            isset($fixed[$point['id']])&&$point['route_position']!==null));
        $points=$keep;
        $slots=array_column($keep,'route_position','id');
        $last=$slots?max($slots):0;
        requireValue(count($keep)+count($planned)<=100&&!array_diff($planned,array_keys($byId)),
            'Для публикации маршрута доступно до 100 точек.',409);
        foreach($planned as $id) {
            $points[]=$byId[$id];
            $slots[$id]=++$last;
        }
        $stops=assignCourierStops($db,$points,array_column($points,'id'),$groups);
        foreach($keep as $point) if ($point['eta_seconds']!==null) $etas[$point['id']]=$point['eta_seconds'];
        $version=saveCourierRouteVersion($db,$user,$plan,$points,$slots,$stops,$etas);
        $revisions[]=['courier_id'=>$courier,'revision'=>$version];
    }
    requireValue($revisions!==[],'В предложении нет точек для публикации.',409);
    query($db,'UPDATE route_calculations SET published_revisions=?::jsonb WHERE id=?',
        [json_encode($revisions,JSON_THROW_ON_ERROR),$jobId]);
    return ['revisions'=>$revisions];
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
        SELECT id FROM route_calculations WHERE ($eligible) AND input_ready AND available_at<=clock_timestamp()
            AND (?::uuid IS NULL OR id=?::uuid)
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
    $visits=array_column($snapshot['pending'],null,'id');
    $stops=[];
    foreach($snapshot['stops'] as $stop) {
        foreach($stop['visit_ids'] as $id)
            $stops[$stop['id']][]=array_replace($visits[$id],['stop_window'=>$stop['window']]);
    }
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
