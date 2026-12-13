<?php
declare(strict_types=1);

function yandexRoutingPermit(array $config,string $job,int $now): int {
    if (($config['job_id']??null)!==$job||!is_int($config['expires_at']??null)||$config['expires_at']<=$now
        ||!is_int($config['request_limit']??null)||$config['request_limit']<1||$config['request_limit']>12
        ||!is_int($config['worst_request_kopecks']??null)||$config['worst_request_kopecks']<1
        ||!is_int($config['max_cost_kopecks']??null)
        ||intdiv($config['max_cost_kopecks'],$config['worst_request_kopecks'])<$config['request_limit']) {
        throw new RuntimeException('An active permit with both request and cost limits is required.');
    }
    return $config['request_limit'];
}

function yandexRoutingRelease(PDO $db,array $job): void {
    query($db,"UPDATE route_calculations SET lease_until=NULL WHERE id=? AND state IN ('running','stale') AND lease_until=?",
        [$job['id'],$job['lease_until']]);
}

function reserveRoutingAttempt(PDO $db,array $job,string $token,array $permit,bool $poll): string {
    $db->beginTransaction();
    try {
        // Serialize only the reservation with the laboratory's dispatcher. Never hold a lock during I/O.
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$job['lab_id']]);
        if (!empty($permit['scheduled'])&&!scheduledRoutePermitted($db,$job['id'],$permit,new DateTimeImmutable())) {
            $db->commit();
            return 'waiting';
        }
        if (!$poll&&routingSubmissionHeld($db,$job['lab_id'],$job['route_date'],$job['courier_id'])) {
            query($db,"UPDATE route_calculations SET state='queued',lease_until=NULL
                WHERE id=? AND state='running' AND lease_until=? AND provider_dispatches=0",[$job['id'],$job['lease_until']]);
            $db->commit();
            return 'review_required';
        }
        $attempt=['kind'=>$poll?'poll':'submit','reserve'=>$permit['worst_request_kopecks'],
            'limit'=>$permit['request_limit'],'budget'=>$permit['max_cost_kopecks']];
        $reserved=query($db,"UPDATE route_calculations SET provider_dispatches=provider_dispatches+1,
            provider_attempts=provider_attempts||jsonb_build_array(?::jsonb||jsonb_build_object('at',clock_timestamp())),
            provider_token=?,provider_next_poll_at=clock_timestamp()+interval '30 seconds'
            WHERE id=? AND state='running' AND lease_until=? AND lease_until>clock_timestamp() AND provider_dispatches<?
            AND dental_subscription_state(lab_id)<>'expired' AND extract(epoch FROM clock_timestamp())<?
            AND (provider_dispatches=0 OR provider_id IS NOT NULL)
            AND jsonb_array_length(provider_attempts)=provider_dispatches
            AND COALESCE((SELECT sum((a->>'reserve')::numeric) FROM jsonb_array_elements(provider_attempts) a),0)
                +?::numeric<=?::numeric
            AND (provider_next_poll_at IS NULL OR provider_next_poll_at<=clock_timestamp())",
            [json_encode($attempt,JSON_THROW_ON_ERROR),$token,$job['id'],$job['lease_until'],$permit['request_limit'],
             $permit['expires_at'],$permit['worst_request_kopecks'],$permit['max_cost_kopecks']])->rowCount();
        $db->commit();
        return $reserved===1?'reserved':'waiting';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function processYandexRouting(PDO $db,string $id,array $permit,callable $transport,callable $wait): array {
    $limit=yandexRoutingPermit($permit,$id,time());
    $claimed=claimRouteCalculation($db,$id,true);
    if (!$claimed) return ['outcome'=>'unavailable','requests'=>0];
    $job=$claimed['job'];
    $snapshot=$claimed['snapshot'];
    $requests=0;
    try {
        $token=$job['provider_token']??bin2hex(random_bytes(8));
        $plan=yandexRoutingPlan($snapshot,$token);
    } catch (RequestError) {
        finishRouteCalculation($db,$job,null);
        return ['outcome'=>'invalid_input','requests'=>0];
    }
    $mode=$snapshot['mode'];
    $providerId=$job['provider_id'];
    for ($index=(int)$job['provider_dispatches'];$index<$limit;$index++) {
        if ($providerId!==null) {
            $next=query($db,"SELECT GREATEST(0,ceil(extract(epoch FROM provider_next_poll_at-clock_timestamp())))::int
                FROM route_calculations WHERE id=? AND lease_until=?",[$id,$job['lease_until']])->fetchColumn();
            if ($next===false) break;
            if ((int)$next>0) $wait((int)$next);
        }
        if (!routeCalculationSnapshot($db,$job)) {
            finishRouteCalculation($db,$job,null);
            return ['outcome'=>'stale','requests'=>$requests];
        }
        if (time()>=$permit['expires_at']) break;
        // Reserve each request before transport. Crashes can consume a slot but cannot add a call.
        $reservation=reserveRoutingAttempt($db,$job,$token,$permit,$providerId!==null);
        if ($reservation==='review_required') return ['outcome'=>$reservation,'requests'=>$requests];
        if ($reservation!=='reserved') break;
        $requests++;
        [$status,$body]=$transport(yandexRoutingPath($mode,$providerId),$providerId===null?$plan['body']:null);
        if ($providerId===null) {
            $ref=$body['id']??null;
            if (in_array($status,[201,202],true)&&is_string($ref)&&preg_match('/^[A-Za-z0-9-]{8,100}$/D',$ref)===1) {
                $saved=query($db,"UPDATE route_calculations SET provider_id=?,
                    lease_until=CASE WHEN state='running' THEN lease_until END
                    WHERE id=? AND state IN ('running','stale') AND lease_until=? RETURNING state",
                    [$ref,$id,$job['lease_until']])->fetchColumn();
                if ($saved!=='running') return ['outcome'=>'superseded','requests'=>$requests];
                $providerId=$ref;
                continue;
            }
            if (in_array($status,[400,401,403,422,429],true)) {
                finishRouteCalculation($db,$job,null);
                return ['outcome'=>'rejected','requests'=>$requests];
            }
            yandexRoutingRelease($db,$job);
            return ['outcome'=>'submission_unknown','requests'=>$requests];
        }
        if ($status===202) continue;
        if ($status===200&&is_array($body)&&($body['id']??null)===$providerId) {
            try {
                $solution=yandexRoutingSolution($body,$plan);
                normalizeRouteCalculation($snapshot,$solution);
            } catch (RequestError) {
                finishRouteCalculation($db,$job,null);
                return ['outcome'=>'invalid_result','requests'=>$requests];
            }
            $saved=finishRouteCalculation($db,$job,$solution);
            return ['outcome'=>$saved&&routeCalculationSnapshot($db,$job)?'ready':'stale','requests'=>$requests];
        }
        if (in_array($status,[404,410],true)) {
            finishRouteCalculation($db,$job,null);
            return ['outcome'=>'result_missing','requests'=>$requests];
        }
        yandexRoutingRelease($db,$job);
        return ['outcome'=>'poll_unavailable','requests'=>$requests];
    }
    yandexRoutingRelease($db,$job);
    return ['outcome'=>'waiting','requests'=>$requests];
}
