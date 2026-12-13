<?php
declare(strict_types=1);

// Places remain on board until their actual transfer, even after a refusal or a change of day.
function courierLoad(PDO $db,string $lab,string $courier,string $date): array {
    $row=query($db,"SELECT (SELECT capacity_units FROM courier_shift_inputs
        WHERE lab_id=? AND courier_id=? AND route_date=?) AS capacity,count(*) AS carrying,
        md5(COALESCE(string_agg(s.id::text||':'||s.custody_revision::text,',' ORDER BY s.id),'')) AS custody
        FROM logistics_shipments s WHERE s.lab_id=? AND s.holder_id=? AND s.state='courier'",
        [$lab,$courier,$date,$lab,$courier])->fetch();
    return ['capacity'=>$row['capacity']===null?null:(int)$row['capacity'],
        'carrying'=>(int)$row['carrying'],'custody'=>$row['custody']];
}

function checkCourierSpace(array $load,int $additional): void {
    if (!$additional||!$load['capacity']) return;
    $free=max(0,$load['capacity']-$load['carrying']);
    requireValue($additional<=$free,
        "Свободных мест у курьера — $free, нужно $additional. Сначала подтвердите передачу груза.",409);
}

function routeCargo(string $kind,array $shipments): array {
    $origin=$onboard=0;
    foreach ($shipments as $item) {
        if (in_array($item['state'],['origin','unknown'],true)) $origin++;
        elseif ($item['in_custody']) $onboard++;
    }
    return $kind==='pickup'?['load'=>0,'out'=>0,'in'=>$origin]:
        ['load'=>$origin,'out'=>$origin+$onboard,'in'=>0];
}

// One run leaves the lab with every outstanding delivery. A combined visit unloads
// before collecting. Refused cargo stays in the initial load until formally returned.
function routeLoadProfile(array $vehicle,array $groups): array {
    $start=$vehicle['carrying']??0;
    $capacity=$vehicle['capacity']??null;
    $rows=[];
    foreach ($groups as $group) {
        $in=$out=0;
        foreach ($group as $visit) {
            if (!in_array($visit['status'],['new','scheduled','on_way'],true)) continue;
            $cargo=$visit['cargo'];
            $start+=$cargo['load'];
            $out+=$cargo['out'];
            $in+=$cargo['in'];
        }
        $rows[]=['id'=>$group[0]['id'],'out'=>$out,'in'=>$in];
    }
    $used=$peak=$start;
    $problem=$capacity!==null&&$used>$capacity?"При выезде нужно $used мест при вместимости $capacity.":null;
    foreach ($rows as $i=>&$row) {
        $used-=$row['out'];
        if ($used<0) $problem??='Сверьте места, которые были переданы курьеру.';
        $used+=$row['in'];
        $peak=max($peak,$used);
        $row['after']=$used;
        if ($capacity!==null&&$used>$capacity) $problem??='После остановки № '.($i+1).
            " нужно $used мест при вместимости $capacity. Измените порядок или распределите заявки.";
    }
    unset($row);
    return ['capacity'=>$capacity,'start'=>$start,'peak'=>$peak,'finish'=>$used,'stops'=>$rows,'issue'=>$problem];
}

// Goods handed to the driver for a pending delivery are already included in
// the stop size. Only cargo retained beyond the fixed stops reduces the solver limit.
function availableRouteCapacity(array $vehicle,array $snapshot): ?int {
    if (!isset($vehicle['capacity'])) return null;
    $retained=$vehicle['carrying'];
    foreach ($snapshot['pending'] as $point) if ($point['courier_id']===$vehicle['id'])
        $retained-=$point['cargo']['out']-$point['cargo']['load'];
    foreach ($snapshot['fixed'] as $point) {
        if ($point['courier_id']===$vehicle['id']&&$point['position']!==null&&
            in_array($point['status'],['on_way','scheduled'],true))
            $retained+=$point['cargo']['load']-$point['cargo']['out']+$point['cargo']['in'];
    }
    return max(0,$vehicle['capacity']-max(0,$retained));
}

function routeLoadGroups(array $points,array $stops): array {
    $groups=[];
    foreach ($points as $point) $groups[$stops[$point['id']][0]??$point['id']][]=$point;
    return array_values($groups);
}

function proposalLoads(array $snapshot,array $proposal): array {
    $vehicles=array_column($snapshot['vehicles'],null,'id');
    $visits=array_column($snapshot['pending'],null,'id');
    $profiles=[];
    foreach ($proposal['routes'] as $route) {
        $id=$route['courier_id'];
        if (!$route['stops']||!isset($vehicles[$id]['capacity'])) continue;
        $fixed=[];
        foreach ($snapshot['fixed'] as $item) {
            if ($item['position']!==null&&$item['courier_id']===$id)
                $fixed[$item['stop_id']??$item['id']][]=$item;
        }
        $groups=array_values($fixed);
        foreach ($route['stops'] as $stop) $groups[]=array_map(static fn($v)=>$visits[$v],$stop['visit_ids']);
        $profiles[$id]=routeLoadProfile($vehicles[$id],$groups);
    }
    return $profiles;
}

function checkProposalLoads(array $profiles): void {
    foreach ($profiles as $profile) requireValue($profile['issue']===null,$profile['issue']??'',409);
}
