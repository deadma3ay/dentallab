<?php
declare(strict_types=1);
require_once __DIR__.'/production-calendar.php';

// Use the laboratory's own weekly shifts. A technician's schedule or absence
// must never open or close dispatch for the whole laboratory.
function routingDayWindow(array $calendar,DateTimeImmutable $now,?DateTimeZone $zone=null): array {
    $clock=$now->setTimezone($zone??LabClock::zone());
    $day=$clock->format('Y-m-d');
    $hours=[];
    $configured=false;
    foreach ($calendar['weekly'] as $shift) {
        if ($shift['tech']!=='') continue;
        $configured=true;
        if (in_array((int)$clock->format('N'),$shift['days'],true)) $hours[]=$shift;
    }
    $closed=false;
    foreach ($calendar['closures'] as $exception)
        if ($exception['tech']===''&&$day>=$exception['from']&&$day<=$exception['until']) $closed=true;
    $start=$hours&&!$closed?min(array_column($hours,'start')):null;
    $end=$start?max(array_column($hours,'end')):null;
    $state=!$configured?'unconfigured':(!$start?'closed':
        ($clock->format('H:i')<$start?'early':($clock->format('H:i')>=$end?'ended':'open')));
    return ['date'=>$day,'state'=>$state,'start'=>$start,'end'=>$end,'revision'=>$calendar['revision']];
}

function routingDaySettings(PDO $db,string $lab): array {
    return query($db,'SELECT route_day_enabled AS enabled,route_day_revision AS revision,
        route_day_result AS result,journal_enabled AS journal FROM labs WHERE id=?',[$lab])->fetch();
}

function routingDayInfo(PDO $db,string $lab,?DateTimeImmutable $now=null): array {
    $settings=routingDaySettings($db,$lab);
    $window=routingDayWindow(productionCalendar($db,$lab),$now??new DateTimeImmutable(),LabClock::forLab($db,$lab));
    $last=$settings['result']?json_decode($settings['result'],true,16,JSON_THROW_ON_ERROR):null;
    return ['enabled'=>$settings['enabled'],'revision'=>$settings['revision'],'window'=>$window,
        'last'=>($last['date']??null)===$window['date']?$last:null,'journal'=>$settings['journal']];
}

function retireMorningDrafts(PDO $db,string $lab,?string $keepDate=null): void {
    // Do not touch manual jobs, approved partial requests, in-flight operations or published versions.
    query($db,"UPDATE route_calculations SET state='stale' WHERE lab_id=? AND morning AND state='queued'
        AND provider_dispatches=0 AND published_revisions IS NULL AND route_date IS DISTINCT FROM ?::date",[$lab,$keepDate]);
}

function saveRoutingDay(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $enabled=$data['enabled']??null;
    requireValue(is_bool($enabled),'Выберите режим подготовки рейса.');
    $settings=routingDayInfo($db,$lab);
    requireValue($settings['revision']===($data['revision']??null)&&
        (!$enabled||$settings['window']['revision']===($data['calendar_revision']??null)),
        'Настройки смен изменились. Обновите данные для расчёта.',409);
    requireValue(!$enabled||($settings['journal']&&$settings['window']['state']!=='unconfigured'),
        'Сначала задайте рабочую неделю лаборатории в календаре производства.',409);
    if ($enabled!==$settings['enabled']) {
        query($db,"UPDATE labs SET route_day_enabled=?,route_day_revision=route_day_revision+1,
            route_day_result=NULL,route_day_changed_by=?,route_day_changed_at=now() WHERE id=?",
            [$enabled?'true':'false',$user['id'],$lab]);
        if (!$enabled) retireMorningDrafts($db,$lab);
    }
    if ($enabled) prepareRouteDay($db,$lab,new DateTimeImmutable());
    return ['ok'=>true,'schedule'=>routingDayInfo($db,$lab)];
}

// Call only while holding the laboratory row lock. No network, SMS or courier publication here.
function prepareRouteDay(PDO $db,string $lab,DateTimeImmutable $now): ?array {
    if (!$db->inTransaction()) throw new LogicException('Expected laboratory transaction');
    $actor=query($db,"SELECT u.id,u.lab_id,u.role FROM users u JOIN labs l ON l.id=u.lab_id
        WHERE l.id=? AND l.journal_enabled AND l.route_day_enabled AND u.role='owner'
        AND u.disabled_at IS NULL AND dental_subscription_state(l.id)<>'expired' ORDER BY u.id LIMIT 1",[$lab])->fetch();
    if (!$actor) return null;
    $window=routingDayWindow(productionCalendar($db,$lab),$now,LabClock::forLab($db,$lab));
    $day=$window['date'];
    $open=$window['state']==='open';
    retireMorningDrafts($db,$lab,$open?$day:null);
    $result=['date'=>$day,'checked'=>$now->format(DATE_ATOM),'state'=>$window['state']];
    if ($open) {
        $result=array_replace($result,assembleMorningRoute($db,$actor,$day));
    }
    query($db,'UPDATE labs SET route_day_result=?::jsonb WHERE id=?',[json_encode($result,JSON_THROW_ON_ERROR),$lab]);
    return $result;
}

function activeIndividualRoute(PDO $db,string $lab,string $day): bool {
    // A changed visit invalidates the courier snapshot even before its next read.
    // Do not let a superseded request prevent planning for the rest of the day.
    $jobs=query($db,"SELECT * FROM route_calculations WHERE lab_id=? AND route_date=? AND courier_id IS NOT NULL
        AND state IN ('queued','running','ready') AND published_revisions IS NULL ORDER BY sequence DESC",[$lab,$day]);
    while ($job=$jobs->fetch()) {
        if (routeCalculationSnapshot($db,$job)!==null) return true;
    }
    return false;
}

function assembleMorningRoute(PDO $db,array $actor,string $day): array {
    $lab=$actor['lab_id'];
    if (query($db,'SELECT 1 FROM courier_route_versions WHERE lab_id=? AND visit_date=? LIMIT 1',[$lab,$day])->fetchColumn()) {
        retireMorningDrafts($db,$lab);
        return ['state'=>'published'];
    }
    $snapshot=routingInputSnapshot($db,$actor,['date'=>$day]);
    $count=count($snapshot['pending']);
    if (!$count) {
        retireMorningDrafts($db,$lab);
        return ['state'=>'empty','pending'=>0];
    }
    $scope=splitRouteInputs($snapshot);
    $details=['pending'=>$count,'eligible'=>$snapshot['ready']?$count:count($scope['pending']??[]),
        'shifts'=>count($snapshot['vehicles']),'issues'=>count($snapshot['issues'])];
    if (routingSubmissionHeld($db,$lab,$day,null)) return ['state'=>'review']+$details;
    $previous=latestRouteCalculation($db,$lab,$day,null);
    if (activeIndividualRoute($db,$lab,$day)) {
        retireMorningDrafts($db,$lab);
        return ['state'=>'individual']+$details;
    }
    if ($previous&&$previous['fingerprint']===$snapshot['fingerprint']&&$previous['state']!=='stale') {
        $label=routeCalculationSummary($previous,$snapshot['fingerprint'],$snapshot['ready'])['state'];
        return ['state'=>$previous['morning']?$label:'manual','id'=>$previous['id']]+$details;
    }
    supersedeRouteCalculation($db,$lab,$day,null);
    $job=query($db,"INSERT INTO route_calculations(lab_id,route_date,author_id,fingerprint,replan_reasons,
        morning,input_ready,available_at) VALUES (?,?,?,?,?::jsonb,true,?,clock_timestamp()+interval '30 seconds') RETURNING id",
        [$lab,$day,$actor['id'],$snapshot['fingerprint'],'["morning"]',$snapshot['ready']?'true':'false'])->fetchColumn();
    notify($db,$lab,'route_morning','route-morning:'.$day,'route',$lab,'planners',null,null,$day);
    return ['state'=>$snapshot['ready']?'queued':'needs_input','id'=>$job]+$details;
}

// A scheduled CLI invocation and the existing dashboard refresh use this same
// transaction. Concurrent requests skip an active writer and try on the next refresh.
function checkRoutingDay(PDO $db,string $lab,bool $force=false,?DateTimeImmutable $at=null): ?array {
    $clock=$at??new DateTimeImmutable();
    $db->beginTransaction();
    try {
        $due=$force?'':"AND (route_day_result IS NULL OR (route_day_result->>'checked')::timestamptz<=?::timestamptz-interval '30 seconds')";
        $args=$force?[$lab]:[$lab,$clock->format(DATE_ATOM)];
        $locked=query($db,"SELECT id FROM labs WHERE id=? AND route_day_enabled AND journal_enabled $due
            FOR UPDATE SKIP LOCKED",$args)->fetchColumn();
        $result=$locked?prepareRouteDay($db,$lab,$clock):null;
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function dueRoutingLabs(PDO $db): array {
    return query($db,"SELECT l.id FROM labs l WHERE route_day_enabled AND journal_enabled
        AND dental_subscription_state(l.id)<>'expired'
        AND EXISTS(SELECT 1 FROM users u WHERE u.lab_id=l.id AND u.role='owner' AND u.disabled_at IS NULL)
        AND (route_day_result IS NULL OR (route_day_result->>'checked')::timestamptz<=now()-interval '30 seconds')
        ORDER BY (route_day_result->>'checked')::timestamptz NULLS FIRST,l.id LIMIT 100")->fetchAll(PDO::FETCH_COLUMN);
}

// --scheduled is a separate, explicit grant for one automatic job only.
// The provider adapter additionally reserves and verifies each request against both limits.
function scheduledRoutePermitted(PDO $db,string $id,array $permit,DateTimeImmutable $now): bool {
    if (($permit['automatic']??null)!==true||($permit['job_id']??null)!==$id) return false;
    $job=query($db,"SELECT j.lab_id,j.route_date FROM route_calculations j JOIN labs l ON l.id=j.lab_id
        WHERE j.id=? AND j.morning AND j.input_ready AND j.published_revisions IS NULL
        AND j.state IN ('queued','running') AND l.journal_enabled AND l.route_day_enabled
        AND j.provider_dispatches<? AND (j.provider_dispatches=0 OR j.provider_id IS NOT NULL)
        AND NOT EXISTS (SELECT 1 FROM courier_route_versions v WHERE v.lab_id=j.lab_id AND v.visit_date=j.route_date)",
        [$id,is_int($permit['request_limit']??null)?$permit['request_limit']:0])->fetch();
    if (!$job||activeIndividualRoute($db,$job['lab_id'],$job['route_date'])) return false;
    $window=routingDayWindow(productionCalendar($db,$job['lab_id']),$now,LabClock::forLab($db,$job['lab_id']));
    return $window['state']==='open'&&$window['date']===$job['route_date'];
}
