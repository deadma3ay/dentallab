<?php
declare(strict_types=1);

function courierFrozenStops(array $points): array {
    $frozen=[];
    foreach($points as $point) if ($point['route_stop_id']&&$point['status']!=='scheduled') $frozen[$point['route_stop_id']]=true;
    return $frozen;
}

function courierStopWindow(array $members): ?array {
    $branch=$members[0]['branch_id'];
    if (!$branch||count(array_unique(array_column($members,'branch_id')))>1||
        count(array_unique(array_column($members,'address')))>1||count(array_unique(array_column($members,'kind')))<2) return null;
    $from=max(array_column($members,'window_from'));
    $to=min(array_column($members,'window_to'));
    if (in_array(true,array_column($members,'strict_handoff'),true)||in_array(true,array_column($members,'check_stop'),true)) {
        $first=$members[0];
        if (empty($first['point']) || empty($first['clinic_id'])) return null;
        foreach ($members as $member) {
            if (($member['clinic_id']??null)!==$first['clinic_id']||($member['point']??null)!==$first['point']) return null;
        }
        $shift=$first['stop_shift']??null;
        $start=$shift?max($from,$shift[0]):$from;
        $end=$shift?min($to,$shift[1]):$to;
        if (routeSeconds($end)-routeSeconds($start)<60*array_sum(array_column($members,'service_minutes'))) return null;
    }
    return $from<$to?[$from,$to]:null;
}

function courierStopSuggestions(array $points): array {
    $frozen=courierFrozenStops($points);
    $segments=[];
    $segment=0;
    foreach($points as $point) {
        if ($point['status']!=='scheduled'||!empty($point['branch_check'])||isset($frozen[$point['route_stop_id']??''])) {
            $segment++;
            continue;
        }
        if ($point['branch_id']) $segments[$segment][$point['branch_id']][$point['address']][]=$point;
    }
    $groups=[];
    foreach($segments as $branches) foreach($branches as $addresses) foreach($addresses as $remaining) {
        while (count($remaining)>1) {
            $first=array_shift($remaining);
            foreach($remaining as $index=>$candidate) {
                if (!courierStopWindow([$first,$candidate])) continue;
                $members=[$first,$candidate];
                unset($remaining[$index]);
                foreach($remaining as $extraIndex=>$extra) {
                    if (!courierStopWindow([...$members,$extra])) continue;
                    $members[]=$extra;
                    unset($remaining[$extraIndex]);
                }
                $groups[]=['ids'=>array_column($members,'id'),'window'=>courierStopWindow($members),'address'=>$first['address']];
                break;
            }
        }
    }
    return $groups;
}

function assignCourierStops(PDO $db,array $assigned,array $order,mixed $requested): array {
    $byId=array_column($assigned,null,'id');
    $positions=array_flip($order);
    $frozen=courierFrozenStops($assigned);
    $existing=[];
    $stops=[];
    foreach($assigned as $index=>$point) {
        $stop=$point['route_stop_id'];
        if ($stop&&isset($frozen[$stop])) {
            requireValue($point['id']===$order[$index],'Начатый совмещённый визит нельзя переставлять.',409);
            $stops[$point['id']]=[$stop,$point['route_stop_from'],$point['route_stop_to']];
        } elseif ($stop) $existing[$stop][]=$point['id'];
    }
    $groups=$requested??array_values(array_filter($existing,static fn(array $ids): bool=>count($ids)>1));
    requireValue(is_array($groups)&&array_is_list($groups)&&count($groups)<=50,'Проверьте совмещённые визиты.');
    foreach($groups as $group) {
        requireValue(is_array($group)&&array_is_list($group)&&count($group)>=2&&count($group)<=100,'В визите нужны минимум две заявки.');
        $members=[];
        $offsets=[];
        foreach(array_map('id',$group) as $pointId) {
            $point=$byId[$pointId]??null;
            requireValue($point&&$point['status']==='scheduled'&&!isset($stops[$pointId])&&!isset($members[$pointId]),
                'Совмещать можно только запланированные заявки одного маршрута.',409);
            $members[$pointId]=$point;
            $offsets[]=$positions[$pointId];
        }
        requireValue(max($offsets)-min($offsets)+1===count($offsets),'Заявки совмещённого визита должны идти подряд.',409);
        $window=courierStopWindow(array_values($members));
        requireValue($window!==null,'Проверьте филиал, адрес и координаты. В общем окне должно хватить времени на все действия.',409);
        $prior=reset($members)['route_stop_id'];
        $stop=$prior&&count($existing[$prior]??[])===count($members)&&!array_diff($existing[$prior],array_keys($members))
            ?$prior:query($db,'SELECT gen_random_uuid()')->fetchColumn();
        foreach($members as $id=>$point) $stops[$id]=[$stop,...$window];
    }
    return $stops;
}

function courierActionRequests(PDO $db,array $user,array $visit,string $action): array {
    if (!$visit['route_stop_id']||!in_array($action,['depart','arrive'],true)) return [$visit];
    $out=[];
    $matches=query($db,'SELECT id FROM logistics_requests WHERE lab_id=? AND courier_id=? AND visit_date=? AND route_stop_id=?
        AND route_position IS NOT NULL AND status=? ORDER BY route_position',[$user['lab_id'],$user['id'],
            $visit['visit_date'],$visit['route_stop_id'],$visit['status']])->fetchAll(PDO::FETCH_COLUMN);
    foreach($matches as $id) {
        $member=logisticsRecord($db,$user,$id);
        requireValue(!$member['branch_check'],'Нужно сверить адрес совмещённого визита.',409);
        if (in_array($action,courierActions($member),true)) $out[]=$member;
    }
    return $out;
}
