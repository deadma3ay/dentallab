<?php
declare(strict_types=1);

// Time-dependent values are deliberately evaluated after the snapshot is signed.
function remainingRouteStart(array $snapshot,array $vehicle,?DateTimeImmutable $now=null,int $pace=180): array {
    $day=$snapshot['date'];
    $zone=new DateTimeZone($snapshot['time_zone']);
    $now=($now??new DateTimeImmutable())->setTimezone($zone);
    $seconds=static function(string $value) use($day,$zone): int {
        $at=(new DateTimeImmutable($value))->setTimezone($zone);
        return match($at->format('Y-m-d')<=>$day) {1=>86400,-1=>0,default=>routeSeconds($at->format('H:i:s'))};
    };
    $time=max(routeSeconds($vehicle['window'][0]),$seconds($now->format('c')));
    foreach ([$vehicle['last_confirmed']['at']??null,$vehicle['delay_until']??null] as $at)
        if ($at) $time=max($time,$seconds($at));
    $active=[];
    foreach ($snapshot['fixed']??[] as $visit) {
        if ($visit['courier_id']!==$vehicle['id']||$visit['status']!=='on_way') continue;
        $active[$visit['stop_id']??$visit['id']][]=$visit;
    }
    requireValue(count($active)<=1,'У курьера несколько начатых остановок. Уточните, куда он едет.',409);
    $origin=$vehicle['start'];
    $anchor=$vehicle['last_confirmed']['visit_id']??null;
    $inTransit=false;
    if ($active) {
        $group=reset($active);
        $head=$group[0];
        $origin=$head['point'];
        requireValue((bool)$origin,'У текущей остановки нет координат. Уточните местоположение курьера.',409);
        $anchor=$head['id'];
        $inTransit=empty($head['arrival']);
        $arrival=$inTransit?max($time,(int)($head['published_eta']??0)):$seconds($head['arrival']);
        if ($inTransit&&!empty($head['departed'])&&$vehicle['start']) {
            $depart=$seconds($head['departed']);
            if ($depart>0) $arrival=max($arrival,$depart+(int)ceil(routeDistanceKm($vehicle['start'],$origin)*$pace));
        }
        $open=max(array_map(static fn($v)=>routeSeconds($v['window'][0]),$group));
        $time=max($time,max($open,$arrival)+60*array_sum(array_column($group,'service_minutes')));
    }
    requireValue($time<routeSeconds($vehicle['window'][1]),'В смене не осталось времени. Проверьте дату и время работы курьера.',409);
    return ['at'=>$time,'point'=>$origin,'anchor'=>$anchor,'in_transit'=>$inTransit];
}

// Use the last known stop, one row per remaining stop, and the return leg.
function remainingRouteProblem(array $snapshot,?DateTimeImmutable $now=null,int $pace=180): array {
    requireValue(count($snapshot['vehicles'])===1,'Выберите одного курьера и укажите его смену.',409);
    requireValue(!empty($snapshot['depot']),'Укажите координаты лаборатории в данных для расчёта.',409);
    requireValue(!empty($snapshot['pending']),'Все визиты уже начаты или завершены.',409);
    requireValue(count($snapshot['pending'])<=100,'Для одного рейса доступны до 100 визитов.',409);
    if ($issue=$snapshot['issues'][0]??null) {
        throw new RequestError(match($issue['code']){
            'capacity'=>'Не хватает мест в машине. Проверьте загрузку курьера.',
            'coordinates_missing'=>'Нет координат для адреса «'.$issue['address'].'». Уточните точку в заявке.',
            'branch_check'=>'Сначала сверьте изменённый адрес филиала.',
            default=>'Проверьте окна визитов и данные смены.'
        },409);
    }
    $driver=$snapshot['vehicles'][0];
    $start=remainingRouteStart($snapshot,$driver,$now,$pace);
    $fixed=[];
    foreach ($snapshot['fixed'] as $v) {
        if ($v['courier_id']===$driver['id']&&$v['position']!==null) $fixed[$v['stop_id']??$v['id']][]=$v;
    }
    $visits=routeCalculationStops($snapshot);
    $profile=routeLoadProfile($driver,[...array_values($fixed),...array_values($visits)]);
    $capacity=$driver['capacity']??PHP_INT_MAX;
    $cargo=$profile['start'];
    requireValue($cargo<=$capacity,'На выезде не хватает мест. Перенесите часть визитов другому курьеру.',409);
    foreach(array_slice($profile['stops'],0,count($fixed)) as $row) {
        $cargo=$row['after'];
        requireValue($cargo>=0&&$cargo<=$capacity,'Сверьте загрузку на текущей остановке.',409);
    }
    $jobs=[];
    $coords=[];
    $return=$cargo>0;
    foreach($visits as $id=>$list) {
        $head=$list[0];
        requireValue((bool)$head['point'],'Укажите координаты визита.',409);
        $coords[]=$head['point'];
        $row=$profile['stops'][count($fixed)+count($jobs)];
        $return=$return||in_array('pickup',array_column($list,'kind'),true);
        $jobs[]=['id'=>$id,'open'=>routeSeconds($head['stop_window'][0]),'close'=>routeSeconds($head['stop_window'][1]),
            'service'=>60*array_sum(array_column($list,'service_minutes')),'in'=>$row['in'],'out'=>$row['out'],
            'urgent'=>in_array(true,array_column($list,'urgent'),true)];
    }
    $finish=$return?$snapshot['depot']:$driver['finish'];
    return ['start'=>$start,'end'=>routeSeconds($driver['window'][1]),'courier'=>$driver['id'],'jobs'=>$jobs,
        'finish'=>$driver['finish'],'capacity'=>$capacity,'load'=>$cargo,'origins'=>[$start['point'],...$coords],'destinations'=>[...$coords,$finish]];
}

function routeDistanceKm(array $a,array $b): float {
    $h=sin(deg2rad($b['lat']-$a['lat'])/2)**2+cos(deg2rad($a['lat']))*cos(deg2rad($b['lat']))*sin(deg2rad($b['lon']-$a['lon'])/2)**2;
    return 12742*asin(min(1,sqrt($h)));
}

// Bucket only the endpoints and preserve direction. A slow inbound trip
// is not evidence that the reverse leg will also take the same time.
function routeSectorKey(array $a,array $b): string {
    return implode('/',array_map(static fn($v)=>(int)round($v*100),[$a['lat'],$a['lon'],$b['lat'],$b['lon']]));
}

function routeLegTime(array $a,array $b,array $pace): int {
    $rate=$pace['directions'][routeSectorKey($a,$b)]??$pace['seconds_per_km'];
    return (int)ceil(routeDistanceKm($a,$b)*$rate);
}

function publicRoutePace(array $pace): array {
    return ['seconds_per_km'=>$pace['seconds_per_km'],'samples'=>$pace['samples']];
}

function approximateRouteMatrix(array $problem,array $pace): array {
    $matrix=[];
    foreach($problem['origins'] as $i=>$a) foreach($problem['destinations'] as $j=>$b) {
        $extra=$j===count($problem['jobs'])?routeLegTime($b,$problem['finish'],$pace):0;
        $matrix[$i][$j]=routeLegTime($a,$b,$pace)+$extra;
    }
    return $matrix;
}

// Earliest feasible finish for each (set of visited stops, last stop). Load
// depends only on the set. Waiting until a window opens does not cost mileage.
function solveRemainingRoute(array $problem,array $matrix): array {
    $jobs=$problem['jobs'];
    $n=count($jobs);
    if ($n>9) return solveLongRoute($problem,$matrix);
    $all=(1<<$n)-1;
    $states=[0=>[0=>['time'=>$problem['start']['at'],'load'=>$problem['load'],'drive'=>0,'urgency'=>0,'path'=>[]]]];
    for($mask=0;$mask<$all;$mask++) {
        foreach($states[$mask]??[] as $last=>$state) foreach($jobs as $i=>$job) {
            $bit=1<<$i;
            $road=$matrix[$last][$i]??null;
            if (($mask&$bit)||$road===null||$state['load']<$job['out']) continue;
            $cargo=$state['load']-$job['out']+$job['in'];
            if ($cargo>$problem['capacity']) continue;
            $arrival=$state['time']+$road;
            $service=max($arrival,$job['open']);
            $time=$service+$job['service'];
            if ($time>min($job['close'],$problem['end'])) continue;
            $drive=$state['drive']+$road;
            $urgency=$state['urgency']+($job['urgent']?$service:0);
            $best=$states[$mask|$bit][$i+1]??null;
            if ($best&&[$time,$urgency,$drive]>=[$best['time'],$best['urgency'],$best['drive']]) continue;
            $point=['stop'=>$job['id'],'arrival_seconds'=>$arrival,'travel_seconds'=>$road];
            $states[$mask|$bit][$i+1]=['time'=>$time,'drive'=>$drive,'load'=>$cargo,'urgency'=>$urgency,'path'=>[...$state['path'],$point]];
        }
        unset($states[$mask]);
    }
    $best=null;
    foreach($states[$all]??[] as $last=>$state) {
        $road=$matrix[$last][$n]??null;
        if ($road===null||$state['time']+$road>$problem['end']) continue;
        $score=[$state['time']+$road,$state['urgency'],$state['drive']+$road];
        if (!$best||$score<$best) {
            $best=$score;
            $route=['courier_id'=>$problem['courier'],'stops'=>$state['path'],'tail_travel_seconds'=>$road];
        }
    }
    requireValue($best!==null,'Не получается успеть во все окна и вернуться в смену. Проверьте загрузку, перенесите забор или выберите другого курьера.',409);
    return ['routes'=>[$route],'excluded'=>[],'finish'=>$best[0]];
}

// For larger runs retain a bounded set of promising partial paths rather than
// enumerating every permutation. Never present an incomplete route as feasible.
function solveLongRoute(array $problem,array $matrix): array {
    $jobs=$problem['jobs'];
    $n=count($jobs);
    $states=[['at'=>$problem['start']['at'],'path'=>[],'last'=>0,'left'=>$jobs,'load'=>$problem['load'],'drive'=>0]];
    for($depth=0;$depth<$n;$depth++) {
        $choices=[];
        foreach($states as $state) {
            foreach($state['left'] as $i=>$job) {
                $road=$matrix[$state['last']][$i];
                if ($road===null||$state['load']<$job['out']) continue;
                $load=$state['load']-$job['out']+$job['in'];
                $arrival=$state['at']+$road;
                $at=max($arrival,$job['open'])+$job['service'];
                if ($load>$problem['capacity']||$at>min($job['close'],$problem['end'])) continue;
                $tail=$matrix[$i+1][$n];
                if ($depth===$n-1&&($tail===null||$at+$tail>$problem['end'])) continue;
                $left=$state['left'];
                unset($left[$i]);
                $point=['stop'=>$job['id'],'arrival_seconds'=>$arrival,'travel_seconds'=>$road];
                $drive=$state['drive']+$road;
                $rank=$left?$at+0.25*($job['close']-$at)-($job['urgent']?900:0):$at+$tail;
                $choices[]=['at'=>$at,'drive'=>$drive,'rank'=>[$rank,$drive,$i],'last'=>$i+1,'left'=>$left,
                    'path'=>[...$state['path'],$point],'load'=>$load];
            }
        }
        requireValue((bool)$choices,'Не удалось вместить все точки в рейс. Проверьте интервалы и загрузку.',409);
        usort($choices,static fn($a,$b)=>$a['rank']<=>$b['rank']);
        $states=array_slice($choices,0,8);
    }
    $best=$states[0];
    $road=$matrix[$best['last']][$n];
    return ['routes'=>[['courier_id'=>$problem['courier'],'stops'=>$best['path'],'tail_travel_seconds'=>$road]],
        'excluded'=>[],'finish'=>$best['at']+$road];
}

// The pace is in seconds per straight-line kilometre, including local detours.
// Use actual departure/arrival pairs from this lab only. No raw tracks or names leave the server.
function routePaceSamples(array $visits): array {
    $previous=[];
    $samples=$legs=[];
    foreach($visits as $v) {
        $driver=$v['courier_id'];
        $prev=$previous[$driver]??null;
        $previous[$driver]=$v;
        if (!$prev||!$v['point']||!$prev['point']) continue;
        $elapsed=$v['arrival']-$v['departure'];
        $gap=$v['departure']-$prev['arrival'];
        if (!$v['departure']||$gap<0||$gap>1500||$elapsed<60||$elapsed>5400) continue;
        $km=routeDistanceKm($prev['point'],$v['point']);
        if ($km<0.7||$km>60) continue;
        $pace=$elapsed/$km;
        if ($pace<45||$pace>1200) continue;
        $samples[]=$pace;
        $legs[routeSectorKey($prev['point'],$v['point'])][]=$pace;
    }
    $median=static function(array $values): int {
        sort($values,SORT_NUMERIC);
        $n=count($values);
        return (int)round(($values[intdiv($n-1,2)]+$values[intdiv($n,2)])/2);
    };
    $count=count($samples);
    $pace=$count>=3?$median($samples):180;
    $directions=[];
    if ($count>=3) foreach ($legs as $key=>$values) {
        $directions[$key]=count($values)>1?$median($values):(int)round(($values[0]+$pace)/2);
    }
    return ['seconds_per_km'=>$pace,'samples'=>$count,'directions'=>$directions];
}

function routePace(PDO $db,string $lab,string $day): array {
    if ($day!==(new DateTimeImmutable('today',LabClock::forLab($db,$lab)))->format('Y-m-d')) return routePaceSamples([]);
    $rows=query($db,"SELECT r.courier_id,EXTRACT(EPOCH FROM r.arrived_at)::bigint AS arrival,
        EXTRACT(EPOCH FROM (SELECT max(e.created_at) FROM logistics_events e
            WHERE e.lab_id=r.lab_id AND e.request_id=r.id AND e.status='on_way' AND e.created_at<=r.arrived_at))::bigint AS departure,
        r.route_latitude,r.route_longitude,
        CASE WHEN r.address=r.branch_snapshot->>'address' THEN r.branch_snapshot->>'latitude' END AS snapshot_lat,
        CASE WHEN r.address=r.branch_snapshot->>'address' THEN r.branch_snapshot->>'longitude' END AS snapshot_lon,
        b.latitude AS branch_lat,b.longitude AS branch_lon
        FROM logistics_requests r LEFT JOIN clinic_branches b ON b.lab_id=r.lab_id AND b.clinic_id=r.clinic_id
            AND b.id::text=r.branch_snapshot->>'id' AND b.address=r.address AND b.active
        WHERE r.lab_id=? AND r.visit_date=? AND r.courier_id IS NOT NULL AND r.arrived_at BETWEEN now()-interval '90 minutes' AND now()
        ORDER BY r.arrived_at DESC LIMIT 300",[$lab,$day])->fetchAll();
    return routePaceSamples(array_map(static fn($v)=>$v+resolveRoutingPoint($v),array_reverse($rows)));
}

function solveCourierSubset(array $snapshot,array $driver,array $stops,array $pace,DateTimeImmutable $now): array {
    $day=array_replace($snapshot,['vehicles'=>[$driver],'pending'=>array_merge(...array_values($stops))]);
    // The global stops retain their visit ids and combined windows, including mixed pickup/delivery.
    $day['stops']=array_values(array_filter($snapshot['stops'],static fn($s)=>isset($stops[$s['id']])));
    $problem=remainingRouteProblem($day,$now,$pace['seconds_per_km']);
    $solved=solveRemainingRoute($problem,approximateRouteMatrix($problem,$pace));
    return $solved['routes'][0]+['finish'=>$solved['finish'],'start'=>$problem['start']];
}

function solveLocalDay(array $snapshot,array $pace,DateTimeImmutable $now): array {
    $vehicles=array_column($snapshot['vehicles'],null,'id');
    $assigned=$free=$routes=[];
    foreach (routeCalculationStops($snapshot) as $key=>$visits) {
        $driver=array_values(array_filter(array_column($visits,'courier_id')))[0]??null;
        if ($driver) $assigned[$driver][$key]=$visits;
        else $free[$key]=$visits;
    }
    foreach ($assigned as $id=>$list) {
        requireValue(isset($vehicles[$id]),'У назначенного курьера нет смены.',409);
        if (count($vehicles)>1||!$free) $routes[$id]=solveCourierSubset($snapshot,$vehicles[$id],$list,$pace,$now);
    }
    uasort($free,static fn($a,$b)=>[!in_array(true,array_column($a,'urgent'),true),$a[0]['stop_window'][1]]
        <=>[!in_array(true,array_column($b,'urgent'),true),$b[0]['stop_window'][1]]);
    // Assign the tightest windows first. Busy drivers keep all accepted stops.
    if (count($vehicles)===1&&$free) {
        $driver=reset($vehicles);
        $routes[$driver['id']]=solveCourierSubset($snapshot,$driver,($assigned[$driver['id']]??[])+$free,$pace,$now);
        $free=[];
    }
    foreach($free as $key=>$visits) {
        $best=null;
        foreach($vehicles as $id=>$driver) {
            $candidate=($assigned[$id]??[])+[$key=>$visits];
            try { $route=solveCourierSubset($snapshot,$driver,$candidate,$pace,$now); }
            catch(RequestError) { continue; }
            $travel=array_sum(array_column($route['stops'],'travel_seconds'))+$route['tail_travel_seconds'];
            $prior=isset($routes[$id])?array_sum(array_column($routes[$id]['stops'],'travel_seconds'))+$routes[$id]['tail_travel_seconds']:0;
            $score=[$travel-$prior,$route['finish'],count($candidate)];
            if (!$best||$score<$best) {
                $winner=$id;
                $choice=$route;
                $best=$score;
            }
        }
        requireValue($best!==null,'Для адреса «'.$visits[0]['address'].'» не найден подходящий рейс. Проверьте окно, смены и свободные места.',409);
        $assigned[$winner][$key]=$visits;
        $routes[$winner]=$choice;
    }
    $result=normalizeRouteCalculation($snapshot,['routes'=>array_values($routes),'excluded'=>[]]);
    foreach ($result['routes'] as &$row) {
        $route=$routes[$row['courier_id']];
        $row['anchor_id']=$route['start']['anchor'];
        $row['finish']=$route['finish'];
    }
    unset($row);
    return $result+['local'=>true,'pace'=>publicRoutePace($pace),'calculated_at'=>$now->getTimestamp()];
}

function calculateLocalDay(PDO $db,array $user,array $data): array {
    routePlanner($user);
    $lab=$user['lab_id'];
    $snapshot=routingInputSnapshot($db,$user,$data);
    [$day,$courier]=routeCalculationScope($snapshot,$data);
    requireValue(($data['fingerprint']??null)===$snapshot['fingerprint'],'Заявки изменились. Обновите данные.',409);
    $scope=($data['partial']??false)===true?splitRouteInputs($snapshot):($snapshot['ready']?$snapshot:null);
    requireValue((bool)$scope,'Уточните данные для расчёта.',409);
    $now=new DateTimeImmutable();
    $result=solveLocalDay($scope,routePace($db,$lab,$day),$now);
    validateShiftWindows($scope,$result);
    checkProposalLoads(proposalLoads($scope,$result));
    supersedeRouteCalculation($db,$lab,$day,$courier);
    $id=query($db,"INSERT INTO route_calculations(lab_id,courier_id,route_date,author_id,fingerprint,input_exclusions,state,result)
        VALUES (?,?,?,?,?,?::jsonb,'ready',?::jsonb) RETURNING id",[$lab,$courier,$day,$user['id'],$snapshot['fingerprint'],
            json_encode($scope['input_exclusions']??[],JSON_THROW_ON_ERROR),json_encode($result,JSON_THROW_ON_ERROR)])->fetchColumn();
    return ['ok'=>true,'id'=>$id];
}
