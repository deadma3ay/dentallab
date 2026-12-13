<?php
declare(strict_types=1);

// An expired lease says nothing about whether the provider accepted the POST.
// A newer revision may supersede a route but must never erase the missing receipt.
const ROUTE_UNCONFIRMED="j.state IN ('running','stale') AND j.provider_dispatches>0
    AND j.provider_id IS NULL AND j.provider_review IS NULL";

function routingSubmissionHeld(PDO $db,string $lab,string $day,?string $courier): bool {
    return (bool)query($db,"SELECT 1 FROM route_calculations j WHERE j.lab_id=? AND j.route_date=?
        AND (?::uuid IS NULL OR j.courier_id IS NULL OR j.courier_id=?) AND ".ROUTE_UNCONFIRMED." LIMIT 1",
        [$lab,$day,$courier,$courier])->fetchColumn();
}

function routingUsage(array $job): ?array {
    if (!$job['provider_dispatches']) return null;
    $attempts=json_decode($job['provider_attempts'],true,16,JSON_THROW_ON_ERROR);
    $last=$attempts?end($attempts):null;
    $complete=count($attempts)===(int)$job['provider_dispatches'];
    return ['requests'=>(int)$job['provider_dispatches'],'limit'=>$last['limit']??null,
        'reserved'=>$complete?array_sum(array_column($attempts,'reserve')):null,
        'budget'=>$last['budget']??null,'sent_at'=>$attempts[0]['at']??null];
}

function routingSubmissions(PDO $db,string $lab,string $day,?string $courier): array {
    $rows=query($db,"SELECT j.id,j.courier_id,u.name AS courier,j.provider_token,j.provider_dispatches,
        j.provider_attempts,j.provider_review,j.created_at,COALESCE(j.lease_until<=now(),true) AS expired
        FROM route_calculations j LEFT JOIN users u ON u.id=j.courier_id AND u.lab_id=j.lab_id
        WHERE j.lab_id=? AND j.route_date=? AND (?::uuid IS NULL OR j.courier_id IS NULL OR j.courier_id=?)
        AND ((".ROUTE_UNCONFIRMED.") OR j.provider_review IS NOT NULL)
        ORDER BY (j.provider_review IS NULL) DESC, j.provider_review->>'at' DESC,j.sequence DESC",
        [$lab,$day,$courier,$courier]);
    $pending=$history=[];
    while ($row=$rows->fetch()) {
        $entry=['id'=>$row['id'],'courier'=>$row['courier'],'code'=>$row['provider_token'],
            'created_at'=>$row['created_at'],'usage'=>routingUsage($row)];
        if ($row['provider_review']) {
            $review=json_decode($row['provider_review'],true,16,JSON_THROW_ON_ERROR);
            $history[]=$entry+['review'=>$review];
            if (count($history)>=5) break;
        } else {
            $pending[]=$entry+['active'=>!$row['expired']];
        }
    }
    return ['pending'=>$pending,'history'=>$history];
}

function reconcileRoutingSubmission(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $job=query($db,"SELECT j.*,COALESCE(j.lease_until<=now(),true) AS expired,(".ROUTE_UNCONFIRMED.") AS uncertain
        FROM route_calculations j WHERE j.lab_id=? AND j.id=? FOR UPDATE",[$lab,id($data['id']??null)])->fetch();
    requireValue((bool)$job,'Расчёт не найден.',404);
    $decision=$data['decision']??null;
    requireValue(in_array($decision,['accepted','absent'],true)&&($data['confirmed']??null)===true,
        'Подтвердите результат проверки у сервиса маршрутизации.');
    $ticket=text($data,'reference','Номер обращения',64,true);
    requireValue(preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_.\/-]{2,63}$/uD',$ticket)===1,
        'Укажите номер обращения без пробелов, от 3 до 64 знаков.');
    $ref=text($data,'provider_id','Номер задачи',100);
    requireValue($decision==='absent'?$ref==='':preg_match('/^[A-Za-z0-9-]{8,100}$/D',$ref)===1,
        'Сверьте номер задачи с ответом сервиса.');
    $confirmation=['decision'=>$decision,'reference'=>$ticket,'provider_id'=>$ref,'by'=>$user['id']];
    if ($job['provider_review']) {
        $existing=json_decode($job['provider_review'],true,16,JSON_THROW_ON_ERROR);
        foreach ($confirmation as $key=>$value)
            requireValue(($existing[$key]??null)===$value,'Результат сверки уже сохранён. Обновите статус.',409);
        return ['ok'=>true,'status'=>$existing['status']];
    }
    requireValue($job['uncertain']&&$job['expired'],'Статус отправки изменился. Обновите расчёт.',409);
    $current=$job['state']==='running'&&$job['published_revisions']===null
        &&latestRouteCalculation($db,$lab,$job['route_date'],$job['courier_id'])['id']===$job['id']
        &&routeCalculationSnapshot($db,$job)!==null;
    // Legacy requests have no per-dispatch stop codes or provable reservation.
    // Record the receipt, but never consume a response we cannot bind to this submission.
    $canPoll=$current&&$decision==='accepted'&&$job['provider_token']&&routingUsage($job)['reserved']!==null;
    $status=$canPoll?'provider_waiting':($current&&$decision==='absent'?'failed':'stale');
    $review=$confirmation+['status'=>$status];
    query($db,"UPDATE route_calculations SET state=?,provider_id=?,provider_review=?::jsonb||
        jsonb_build_object('at',clock_timestamp()),lease_until=NULL WHERE id=? AND lab_id=?",
        [$canPoll?'running':$status,$ref?:null,json_encode($review,JSON_THROW_ON_ERROR),$job['id'],$lab]);
    return ['ok'=>true,'status'=>$status];
}
