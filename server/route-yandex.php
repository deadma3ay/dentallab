<?php
declare(strict_types=1);

function yandexRoutingPlan(array $snapshot,?string $token=null): array {
    $couriers=[];
    $stops=[];
    $locations=[];
    $vehicles=[];
    $garages=[];
    $returnToLab=[];
    $bounded=(bool)array_filter(array_column($snapshot['vehicles'],'capacity'));
    if ($bounded) {
        $usable=[];
        foreach ($snapshot['vehicles'] as $vehicle) {
            $available=availableRouteCapacity($vehicle,$snapshot);
            if ($available!==0) $usable[]=$vehicle+['available'=>$available];
        }
        requireValue((bool)$usable,'Нет свободных мест. Сверьте фактическую загрузку курьеров.',409);
        $snapshot['vehicles']=$usable;
    }
    $totalUnits=0;
    foreach($snapshot['vehicles'] as $vehicle) {
        $code='courier-'.(count($couriers)+1);
        $couriers[$vehicle['id']]=$code;
        $returnToLab[$vehicle['id']]=false;
    }
    foreach(routeCalculationStops($snapshot) as $key=>$visits) {
        $first=$visits[0];
        // A task number copied from a different dispatch cannot supply this plan's stops.
        $code='visit-'.(count($stops)+1).($token===null?'':'-'.$token);
        $kinds=array_column($visits,'kind');
        $pickup=in_array('pickup',$kinds,true);
        $onlyPickup=count(array_unique($kinds))===1&&$pickup;
        $assigned=array_values(array_filter(array_column($visits,'courier_id')))[0]??null;
        $location=['id'=>$code,'point'=>$first['point'],'type'=>$onlyPickup?'pickup':'delivery',
            'time_window'=>implode('-',$first['stop_window']),'hard_window'=>true,'can_be_merged'=>false,
            'service_duration_s'=>60*array_sum(array_column($visits,'service_minutes'))];
        if ($assigned) $location['required_tags']=[$couriers[$assigned]];
        if ($bounded) {
            $cargo=array_column($visits,'cargo');
            // A mixed location is one delivery in the external model. Dental checks
            // the collection after unloading and every downstream stop independently.
            $units=array_sum(array_column($cargo,$onlyPickup?'in':'out'));
            if ($units>0) $location['shipment_size']=['units'=>$units];
            $totalUnits+=$units;
        }
        if (in_array(true,array_column($visits,'urgent'),true)) $location['penalty']=['drop'=>2000000];
        if ($onlyPickup) $location['pickup_must_reach_depot']=true;
        else $location['depot_id']='lab';
        // A mixed stop stays atomic and must allow physical pickups to reach the lab.
        if ($pickup) {
            foreach(array_keys($returnToLab) as $id)
                if (!$assigned||$assigned===$id) $returnToLab[$id]=true;
        }
        $stops[$code]=$key;
        $locations[]=$location;
    }
    foreach($snapshot['vehicles'] as $vehicle) {
        $code=$couriers[$vehicle['id']];
        $start=$vehicle['window'][0];
        foreach(array_filter([$vehicle['last_confirmed']['at']??null,$vehicle['delay_until']??null]) as $time) {
            $at=(new DateTimeImmutable($time))->setTimezone(new DateTimeZone($snapshot['time_zone']));
            if ($at->format('Y-m-d')===$snapshot['date']) $start=max($start,$at->format('H:i:s'));
        }
        requireValue($start<$vehicle['window'][1],'Смена курьера уже закончилась.');
        $entry=['id'=>$code,'tags'=>[$code],'shifts'=>[['time_window'=>$start.'-'.$vehicle['window'][1],'hard_window'=>true]],
            'visit_depot_at_start'=>$vehicle['start']===$snapshot['depot'],
            'return_to_depot'=>$vehicle['finish']===$snapshot['depot']||$returnToLab[$vehicle['id']]];
        foreach(['start','finish'] as $edge) {
            if ($vehicle[$edge]===$snapshot['depot']) continue;
            $id=$code.'-'.$edge;
            $locations[]=['id'=>$id,'point'=>$vehicle[$edge],'type'=>'garage'];
            $garages[$id]=true;
            $entry[$edge.'_at']=$id;
        }
        if (!$entry['visit_depot_at_start']) $entry['can_visit_depot_at_start']=true;
        if ($bounded) $entry['capacity']=['units'=>$vehicle['available']??max(1,$totalUnits)];
        $vehicles[]=$entry;
    }
    $body=['depot'=>['id'=>'lab','point'=>$snapshot['depot'],'time_window'=>'00:00:00-23:59:59'],
        'locations'=>$locations,'options'=>['date'=>$snapshot['date'],'time_zone'=>$snapshot['time_zone'],'detailed_drop_reasons'=>true]];
    $body+=$snapshot['mode']==='svrp'?['vehicle'=>$vehicles[0]]:['vehicles'=>$vehicles];
    return ['body'=>$body,'couriers'=>array_flip($couriers),'stops'=>$stops,'garages'=>$garages];
}

function yandexRoutingDropReason(array $item): string {
    $reasons=[];
    foreach($item['detailed_drop_reason']??[] as $detail) {
        $reason=strtolower((string)($detail['reason']??''));
        if (str_contains($reason,'hard_time_window')) $reasons[]='time_window';
        elseif (str_contains($reason,'incompatible')&&str_contains($reason,'tag')) $reasons[]='vehicle';
        elseif (str_contains($reason,'capacity')) $reasons[]='capacity';
        else $reasons[]='unassigned';
    }
    return count(array_unique($reasons))===1?$reasons[0]:'unassigned';
}

function yandexRoutingSolution(array $body,array $plan): array {
    $solution=$body['result']??null;
    requireValue(is_array($solution['routes']??null)&&is_array($solution['dropped_locations']??[]),'Неполный ответ Яндекса.');
    $routes=[];
    foreach($solution['routes'] as $route) {
        $courier=$route['vehicle_id']??null;
        requireValue(is_string($courier)&&isset($plan['couriers'][$courier])&&is_array($route['route']??null),'Неизвестный курьер в ответе.');
        $stops=[];
        $leg=0;
        foreach($route['route'] as $index=>$point) {
            $id=$point['node']['value']['id']??null;
            $utility=$id==='lab'||(is_string($id)&&isset($plan['garages'][$id]));
            $segment=routingSecondsOrNull($point['transit_duration_s']??null);
            if ($index===0&&$utility) $segment??=0;
            $leg=$leg!==null&&$segment!==null?$leg+$segment:null;
            if ($utility) continue;
            requireValue(is_string($id)&&isset($plan['stops'][$id]),'Неизвестная точка в ответе.');
            $stops[]=['stop'=>$plan['stops'][$id],'arrival_seconds'=>$point['arrival_time_s']??null,
                'waiting_seconds'=>routingSecondsOrNull($point['waiting_duration_s']??null),'travel_seconds'=>$leg];
            $leg=0;
        }
        $routes[]=['courier_id'=>$plan['couriers'][$courier],'stops'=>$stops,'tail_travel_seconds'=>$leg];
    }
    $excluded=[];
    foreach($solution['dropped_locations']??[] as $item) {
        $id=$item['id']??($item['location']['id']??null);
        requireValue(is_string($id)&&isset($plan['stops'][$id]),'Неизвестная исключённая точка в ответе.');
        $excluded[]=['stop'=>$plan['stops'][$id],'reason'=>yandexRoutingDropReason($item)];
    }
    return ['routes'=>$routes,'excluded'=>$excluded];
}

function yandexRoutingPath(string $mode,?string $providerId): string {
    if (!in_array($mode,['svrp','mvrp'],true)) throw new InvalidArgumentException('Invalid routing mode.');
    if ($providerId===null) return '/add/'.$mode;
    if (preg_match('/^[A-Za-z0-9-]{8,100}$/D',$providerId)!==1) throw new InvalidArgumentException('Invalid solver task ID.');
    return '/result/'.$mode.'/'.$providerId;
}

function yandexRoutingHttp(string $key,string $path,?array $body): array {
    $url='https://courier.yandex.ru/vrs/api/v1'.$path.'?'.http_build_query(['apikey'=>$key,'lang'=>'en'],'','&',PHP_QUERY_RFC3986);
    $curl=curl_init($url);
    $raw='';
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],
        CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$raw): int {
            if (strlen($raw)+strlen($chunk)>4000000) return 0;
            $raw.=$chunk;
            return strlen($chunk);
        }]);
    if ($body!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
    if (curl_exec($curl)!==true) return [0,null];
    return [(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),json_decode($raw,true)];
}
