<?php
declare(strict_types=1);

// Rebuild the subset from the full day. No visit ids, assignments or reasons
// supplied by the browser or the provider can affect this decision.
function splitRouteInputs(array $day): ?array {
    if ($day['ready']||!$day['vehicles']||!$day['depot']||!$day['pending']) return null;
    $visits=array_column($day['pending'],null,'id');
    $held=[];
    foreach ($day['issues'] as $issue) {
        $code=$issue['code'];
        if ($code==='shift_missing') {
            foreach ($visits as $id=>$item)
                if ($item['courier_id']===$issue['courier_id']) $held[$id][]=$code;
            continue;
        }
        // A conflict on a fixed visit, or an unknown, global issue blocks the day.
        $id=$issue['visit_id']??null;
        if (!isset($visits[$id])||!in_array($code,['coordinates_missing','courier_unavailable',
            'branch_check','stop_coordinates_disagree','outside_shift','capacity'],true)) return null;
        $held[$id][]=$code;
    }
    if (!$held) return null;
    // Keep an already grouped visit atomic. Suggested groups, on the other
    // hand, must be rebuilt from the eligible actions only.
    $stops=[];
    foreach ($visits as $id=>$item) {
        if (isset($held[$id])&&$item['stop_id']) $stops[$item['stop_id']]=true;
    }
    $excluded=[];
    $included=[];
    foreach ($visits as $id=>$item) {
        $codes=$held[$id]??[];
        if (!$codes&&isset($stops[$item['stop_id']??''])) $codes=['combined_hold'];
        if (!$codes) {
            $included[]=$item;
            continue;
        }
        // Never allow a partial proposal to drop a stop promised to a driver.
        if ($item['position']!==null) return null;
        $excluded[]=['visit_ids'=>[$id],'reason'=>'input','issues'=>array_values(array_unique($codes))];
    }
    if (!$included||!$excluded) return null;
    $scope=array_replace($day,['pending'=>$included,'input_exclusions'=>$excluded,
        'stops'=>planRoutingStops($included,$day['vehicles']),'issues'=>[],'ready'=>true]);
    if (routeWindowIssues($scope)) return null;
    return $scope;
}

function readRoutingInputs(PDO $db,array $user,array $params): array {
    $day=routingInputSnapshot($db,$user,$params);
    $scope=splitRouteInputs($day);
    if (!$scope) return $day;
    $visits=array_column($day['pending'],null,'id');
    return $day+['partial'=>[
        'included'=>array_column($scope['pending'],'id'),
        'stops'=>$scope['stops'],
        'excluded'=>array_map(static fn(array $row): array=>describeRoutingStop($row,$visits),$scope['input_exclusions']),
    ]];
}

function routeScopeForJob(array $day,array $job): ?array {
    if (!$job['input_ready']||$day['fingerprint']!==$job['fingerprint']) return null;
    $excluded=json_decode($job['input_exclusions'],true,16,JSON_THROW_ON_ERROR);
    if (!$excluded) return $day['ready']?$day:null;
    $scope=splitRouteInputs($day);
    // jsonb normalises object keys. Compare the lists of ids and reasons in order.
    return $scope&&$scope['input_exclusions']==$excluded?$scope:null;
}
