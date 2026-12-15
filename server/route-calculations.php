<?php
declare(strict_types=1);
require_once __DIR__.'/route-scope.php';
require_once __DIR__.'/route-reconciliation.php';
require_once __DIR__.'/route-day.php';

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
    query($db,"UPDATE route_calculations SET state='stale',
        lease_until=CASE WHEN provider_dispatches>0 AND provider_id IS NULL THEN lease_until END
        WHERE lab_id=? AND route_date=? AND courier_id IS NOT DISTINCT FROM ?::uuid
        AND state IN ('queued','running','ready') AND published_revisions IS NULL",[$lab,$day,$courier]);
}

function queueRouteReplan(PDO $db,string $lab,string $day,string $reason): void {
    if ($day<(new DateTimeImmutable('today',LabClock::forLab($db,$lab)))->format('Y-m-d')) return;
    $owner=query($db,"SELECT u.id,u.lab_id,u.role FROM users u WHERE u.lab_id=? AND u.role='owner'
        AND u.disabled_at IS NULL AND dental_subscription_state(u.lab_id)<>'expired'
        AND EXISTS (SELECT 1 FROM courier_route_versions v WHERE v.lab_id=u.lab_id AND v.visit_date=?)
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
    $count=count(json_decode($row['input_exclusions'],true,16,JSON_THROW_ON_ERROR));
    if ($state==='queued'&&$reasons!==[]&&((!$inputReady&&!$count)||!$row['input_ready'])) $state='needs_input';
    return ['id'=>$row['id'],'state'=>$state,'at'=>$row['created_at'],'replan_reasons'=>$reasons,'held_count'=>$count];
}

function describeRoutingStop(array $stop,array $visits): array {
    $members=array_map(static fn(string $id): array=>array_intersect_key($visits[$id],
        array_flip(['id','kind','order_number','window','service_minutes'])),
        $stop['visit_ids']);
    return $stop+['address'=>$visits[$stop['visit_ids'][0]]['address'],'visits'=>$members];
}

function routingSecondsOrNull(mixed $seconds): ?int {
    return (is_int($seconds)||is_float($seconds))&&is_finite((float)$seconds)&&$seconds>=0&&$seconds<=172800
        ?(int)round($seconds):null;
}

function measureRoutingWindows(array $groups,array $visits,array $starts): array {
    $known=0;
    $violations=0;
    foreach($groups as $ids) {
        $times=array_values(array_unique(array_filter(array_map(static fn(string $id): ?int=>$starts[$id]??null,$ids),
            static fn(?int $time): bool=>$time!==null)));
        if (count($times)!==1||array_diff($ids,array_keys($starts))) continue;
        $members=array_map(static fn(string $id): array=>$visits[$id],$ids);
        $opening=max(array_map(static fn(array $visit): int=>routeSeconds($visit['window'][0]),$members));
        $closing=min(array_map(static fn(array $visit): int=>routeSeconds($visit['window'][1]),$members));
        $work=60*array_sum(array_column($members,'service_minutes'));
        $known++;
        if ($times[0]<$opening||$times[0]+$work>$closing) $violations++;
    }
    return ['stops'=>count($groups),'covered_windows'=>$known,'window_violations'=>$violations];
}

function routeForecastStarts(?array $forecast): array {
    $starts=[];
    foreach($forecast['stops']??[] as $stop) {
        $start=$stop['service_start_seconds']??null;
        if ($start===null) continue;
        foreach($stop['visit_ids'] as $id) $starts[$id]=$start;
    }
    return $starts;
}

function routeForecastTravel(?array $forecast,array $remaining,?string $actualAnchor): ?int {
    $tail=$forecast['tail_travel_seconds']??null;
    if ($tail===null||$remaining===[]) return null;
    $lastIds=[$forecast['anchor_id']??null];
    $included=false;
    foreach($forecast['stops'] as $stop) {
        $ids=array_intersect($stop['visit_ids'],$remaining);
        if ($ids===[]) {
            if ($included) return null;
            $lastIds=$stop['visit_ids'];
            continue;
        }
        if (!$included&&!in_array($actualAnchor,$lastIds,true)) return null;
        if (($stop['travel_seconds']??null)===null) return null;
        $included=true;
        $tail+=$stop['travel_seconds'];
        $remaining=array_diff($remaining,$ids);
    }
    return $included&&$remaining===[]?$tail:null;
}

function compareCourierForecasts(PDO $db,string $lab,array $snapshot,array $routes): array {
    $versions=query($db,'SELECT v.courier_id,v.revision,v.forecast FROM courier_route_versions v
        JOIN jsonb_to_recordset(?::jsonb) AS current_version(courier_id uuid,revision integer)
        ON current_version.courier_id=v.courier_id AND current_version.revision=v.revision
        WHERE v.lab_id=? AND v.visit_date=?',
        [json_encode($snapshot['revisions'],JSON_THROW_ON_ERROR),$lab,$snapshot['date']])->fetchAll();
    $versions=array_column($versions,null,'courier_id');
    $visits=array_column($snapshot['pending'],null,'id');
    $baseline=[];
    foreach($visits as $visit) if ($visit['position']!==null&&$visit['courier_id'])
        $baseline[$visit['courier_id']][$visit['stop_id']??$visit['id']][]=$visit['id'];
    $routes=array_column($routes,null,'courier_id');
    $comparison=[];
    foreach($snapshot['vehicles'] as $vehicle) {
        $courier=$vehicle['id'];
        $existing=$baseline[$courier]??[];
        $route=$routes[$courier]??null;
        $proposed=array_column($route['stops']??[],'visit_ids');
        if ($existing===[]&&$proposed===[]) continue;
        $revision=$versions[$courier]??null;
        $before=$revision&&$revision['forecast']?json_decode($revision['forecast'],true,16,JSON_THROW_ON_ERROR):null;
        $anchor=$vehicle['last_confirmed']['visit_id']??null;
        $beforeStats=$revision?measureRoutingWindows($existing,$visits,routeForecastStarts($before))+
            ['revision'=>(int)$revision['revision'],'travel_seconds'=>routeForecastTravel($before,array_merge(...array_values($existing)),$anchor)]
            :null;
        $afterStats=measureRoutingWindows($proposed,$visits,routeForecastStarts($route))+
            ['travel_seconds'=>routeForecastTravel($route,array_merge(...$proposed),$anchor)];
        $comparison[]=['courier'=>$vehicle['name'],'courier_id'=>$courier,'published'=>$beforeStats,'proposed'=>$afterStats];
    }
    return $comparison;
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
    $info=['day_replan'=>$dayReplan,'fingerprint'=>$snapshot['fingerprint'],
        'submissions'=>$user['role']==='owner'?routingSubmissions($db,$lab,$day,$courier):null];
    if ($user['role']==='dispatcher') $info['review_required']=routingSubmissionHeld($db,$lab,$day,$courier);
    if (!$row) return ['calculation'=>null]+$info;
    $calculation=routeCalculationSummary($row,$snapshot['fingerprint'],$snapshot['ready']);
    $result=$calculation['state']==='ready'?json_decode($row['result'],true,512,JSON_THROW_ON_ERROR):null;
    if ($result) {
        $loads=proposalLoads($snapshot,$result);
        try {
            validateShiftWindows($snapshot,$result);
            checkProposalLoads($loads);
        } catch (RequestError $error) {
            $result['publication_issue']=$error->getMessage();
        }
        $result['comparison']=compareCourierForecasts($db,$lab,$snapshot,$result['routes']);
        $visits=array_column($snapshot['pending'],null,'id');
        $positions=array_column($snapshot['pending'],'position','id');
        $couriers=array_column($snapshot['vehicles'],'name','id');
        foreach($result['routes'] as &$route) {
            $route['courier']=$couriers[$route['courier_id']];
            if (isset($loads[$route['courier_id']])) $route['load']=$loads[$route['courier_id']];
            $route['stops']=array_map(static fn(array $stop): array=>describeRoutingStop($stop,$visits),$route['stops']);
        }
        unset($route);
        $result['excluded']=array_map(static fn(array $stop): array=>describeRoutingStop($stop,$visits),$result['excluded']);
        $result['published_exclusions']=array_values(array_filter($result['excluded'],
            static fn(array $stop): bool=>array_filter(array_map(static fn(string $id): ?int=>$positions[$id],$stop['visit_ids']))!==[]));
    }
    return ['calculation'=>$calculation+['result'=>$result,'usage'=>$user['role']==='owner'?routingUsage($row):null]]+$info;
}

function queueRouteCalculation(PDO $db,array $user,array $data): array {
    routePlanner($user);
    $day=optionalDate($data,'date','Дата маршрута');
    requireValue($day!==null,'Укажите дату маршрута.');
    $courier=empty($data['courier'])?null:id($data['courier']);
    $lab=$user['lab_id'];
    // writeWorkspace serializes mutations for this laboratory.
    $snapshot=routingInputSnapshot($db,$user,$data);
    $partial=$data['partial']??false;
    requireValue(is_bool($partial),'Проверьте режим расчёта.');
    if ($partial||isset($data['fingerprint']))
        requireValue(($data['fingerprint']??null)===$snapshot['fingerprint'],
            'Состав заявок или смены изменились. Обновите данные для расчёта.',409);
    $scope=$partial?splitRouteInputs($snapshot):($snapshot['ready']?$snapshot:null);
    requireValue((bool)$scope,'Уточните данные для расчёта.',409);
    $last=latestRouteCalculation($db,$lab,$day,$courier);
    if ($last&&$last['input_ready']&&in_array(routeCalculationState($last,$snapshot['fingerprint']),ROUTE_CALCULATION_IN_PROGRESS,true))
        return ['ok'=>true,'id'=>$last['id']];
    requireValue(!routingSubmissionHeld($db,$lab,$day,$courier),
        'Сначала сверьте предыдущую отправку с сервисом маршрутизации.',409);
    supersedeRouteCalculation($db,$lab,$day,$courier);
    $reasons=$last&&!$last['input_ready']&&$last['fingerprint']===$snapshot['fingerprint']?$last['replan_reasons']:'[]';
    $id=query($db,"INSERT INTO route_calculations(lab_id,courier_id,route_date,author_id,fingerprint,input_exclusions,replan_reasons)
        VALUES (?,?,?,?,?,?::jsonb,?::jsonb) RETURNING id",[$lab,$courier,$day,$user['id'],$snapshot['fingerprint'],
            json_encode($scope['input_exclusions']??[],JSON_THROW_ON_ERROR),$reasons])->fetchColumn();
    return ['ok'=>true,'id'=>$id];
}

function validateShiftWindows(array $snapshot,array $proposal): void {
    if (!empty($proposal['local'])) requireValue(time()-$proposal['calculated_at']<=300,
        'С расчёта прошло больше пяти минут. Пересчитайте рейс перед публикацией.',409);
    $visits=array_column($snapshot['pending'],null,'id');
    $vehicles=array_column($snapshot['vehicles'],null,'id');
    foreach ($proposal['routes'] as $route) {
        $shift=$vehicles[$route['courier_id']]['window']??null;
        $finish=0;
        foreach ($route['stops'] as $stop) {
            $members=[];
            foreach ($stop['visit_ids'] as $id) {
                requireValue(isset($visits[$id]),'Состав маршрута изменился.',409);
                $members[]=$visits[$id];
            }
            requireValue($shift!==null,'Для курьера не задана смена.',409);
            $start=$stop['service_start_seconds']??null;
            $arrive=$stop['arrival_seconds']??null;
            $from=routeSeconds($shift[0]);
            $to=routeSeconds($shift[1]);
            foreach ($members as $member) {
                $from=max($from,routeSeconds($member['window'][0]));
                $to=min($to,routeSeconds($member['window'][1]));
            }
            $duration=60*array_sum(array_column($members,'service_minutes'));
            requireValue(is_int($start)&&is_int($arrive)&&$arrive>=$finish&&$start>=max($from,$arrive)&&$start+$duration<=$to,
                'Обслуживание не помещается в общее окно или смену. Проверьте предложение.',409);
            $finish=$start+$duration;
        }
    }
}

function publishRouteCalculation(PDO $db,array $user,array $data): array {
    routePlanner($user);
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
    requireValue($latest['id']===$jobId&&routeScopeForJob($snapshot,$latest)&&routeCalculationState($latest,$snapshot['fingerprint'])==='ready',
        'Визиты или маршрут изменились. Запросите новый расчёт перед публикацией.',409);
    $proposal=json_decode($row['result'],true,16,JSON_THROW_ON_ERROR);
    validateShiftWindows($snapshot,$proposal);
    checkProposalLoads(proposalLoads($snapshot,$proposal));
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
        $version=saveCourierRouteVersion($db,$user,$plan,$points,$slots,$stops,$etas,$route);
        $revisions[]=['courier_id'=>$courier,'revision'=>$version];
    }
    requireValue($revisions!==[],'В предложении нет точек для публикации.',409);
    query($db,'UPDATE route_calculations SET published_revisions=?::jsonb WHERE id=?',
        [json_encode($revisions,JSON_THROW_ON_ERROR),$jobId]);
    return ['revisions'=>$revisions];
}

function routeCalculationSnapshot(PDO $db,array $job): ?array {
    $actor=query($db,"SELECT id,role,lab_id FROM users WHERE id=? AND lab_id=? AND role IN ('owner','dispatcher') AND disabled_at IS NULL",
        [$job['author_id'],$job['lab_id']])->fetch();
    if (!$actor) return null;
    try {
        $snapshot=routingInputSnapshot($db,$actor,['date'=>$job['route_date'],'courier'=>$job['courier_id']]);
    } catch (RequestError $e) {
        if ($e->getCode()===404) return null;
        throw $e;
    }
    return routeScopeForJob($snapshot,$job);
}

function claimRouteCalculation(PDO $db,?string $only=null,bool $resume=false): ?array {
    $eligible=$resume&&$only!==null
        ?"state='queued' OR (state='running' AND provider_id IS NOT NULL AND COALESCE(lease_until<=now(),true))"
        :"state='queued'";
    $job=query($db,"WITH next AS (
        SELECT id FROM route_calculations WHERE ($eligible) AND input_ready AND available_at<=clock_timestamp()
            AND dental_subscription_state(lab_id)<>'expired'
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
    $excluded=$snapshot['input_exclusions']??[];
    requireValue(is_array($solution['routes']??null)&&is_array($solution['excluded']??null),'Неполный ответ расчёта.');
    foreach($solution['routes'] as $route) {
        $driver=$route['courier_id']??null;
        requireValue(is_string($driver)&&isset($vehicles[$driver])&&!isset($routes[$driver])&&is_array($route['stops']??null),
            'Неизвестный или повторный курьер в расчёте.');
        $rows=[];
        $last=-1;
        foreach($route['stops'] as $point) {
            $key=$point['stop']??null;
            $eta=routingSecondsOrNull($point['arrival_seconds']??null);
            requireValue(is_string($key)&&isset($stops[$key])&&$eta!==null&&$eta>=$last&&$eta<86400,
                'Повторная точка, неизвестная точка или неверное время прибытия.');
            foreach($stops[$key] as $visit)
                requireValue(!$visit['courier_id']||$driver===$visit['courier_id'],'Расчёт сменил назначенного курьера.');
            $window=$stops[$key][0]['stop_window'];
            $service=max($eta+(routingSecondsOrNull($point['waiting_seconds']??null)??0),routeSeconds($window[0]));
            $rows[]=['visit_ids'=>array_column($stops[$key],'id'),'arrival_seconds'=>$eta,
                'service_start_seconds'=>$service,'travel_seconds'=>routingSecondsOrNull($point['travel_seconds']??null)];
            $last=$eta;
            unset($stops[$key]);
        }
        $routes[$driver]=['courier_id'=>$driver,'stops'=>$rows,
            'anchor_id'=>$vehicles[$driver]['last_confirmed']['visit_id']??null,
            'tail_travel_seconds'=>routingSecondsOrNull($route['tail_travel_seconds']??null)];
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
