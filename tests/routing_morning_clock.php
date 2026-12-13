<?php
declare(strict_types=1);
// Only the test process and the throwaway cluster. No external transport.
if (PHP_SAPI!=='cli'||getenv('DENTAL_TEST_ORIGIN')!=='https://dental.invalid'||
    !str_starts_with((string)getenv('PGHOST'),'/tmp/dental-check-')) exit(2);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/courier.php';
require __DIR__.'/../server/courier-stops.php';
require __DIR__.'/../server/logistics.php';
require __DIR__.'/../server/route-inputs.php';
require __DIR__.'/../server/route-calculations.php';
require __DIR__.'/../server/route-yandex.php';
require __DIR__.'/../server/route-yandex-worker.php';
require __DIR__.'/../server/notifications.php';
$db=db();
$lab=id($argv[1]);
$now=new DateTimeImmutable('now',new DateTimeZone(PRODUCTION_ZONE));
$today=$now->format('Y-m-d');
$base=['weekly'=>[
    ['tech'=>'','days'=>[1,2,3,4,5],'start'=>'14:00','end'=>'18:00'],
    ['tech'=>'','days'=>[1,2,3,4,5],'start'=>'09:00','end'=>'13:00'],
    ['tech'=>'technician','days'=>[1,6],'start'=>'07:00','end'=>'23:00']],
    'closures'=>[['tech'=>'technician','from'=>'2038-11-29','until'=>'2038-11-29'],
                 ['tech'=>'','from'=>'2038-11-30','until'=>'2038-11-30']],'revision'=>4];
foreach (['2038-11-29T03:59Z'=>'early','2038-11-29T04:00Z'=>'open','2038-11-29T08:30Z'=>'open',
    '2038-11-29T12:59Z'=>'open','2038-11-29T13:00Z'=>'ended','2038-11-30T06:00Z'=>'closed','2038-12-04T06:00Z'=>'closed'] as $date=>$expected)
    if (routingDayWindow($base,new DateTimeImmutable($date))['state']!==$expected) throw new RuntimeException($date);
$job=latestRouteCalculation($db,$lab,$today,null);
if (!$job||!$job['morning']||!$job['input_ready']) throw new RuntimeException('Automatic job expected.');
$id=$job['id'];
$permit=['automatic'=>true,'scheduled'=>true,'job_id'=>$id,'request_limit'=>2,'worst_request_kopecks'=>500,
    'max_cost_kopecks'=>1000,'expires_at'=>time()+60];
if (scheduledRoutePermitted($db,$id,['automatic'=>false]+$permit,$now)
    ||scheduledRoutePermitted($db,$id,['job_id'=>$lab]+$permit,$now)
    ||scheduledRoutePermitted($db,$id,$permit,$now->modify('+1 day'))
    ||!scheduledRoutePermitted($db,$id,$permit,$now)) throw new RuntimeException('Task-specific gate');
if (checkRoutingDay($db,$lab,false,$now)!==null) throw new RuntimeException('Should coalesce refreshes.');
$future=$now->modify('+31 seconds');
if (checkRoutingDay($db,$lab,false,$future)['id']!==$id) throw new RuntimeException('Duplicate after retry.');
query($db,"UPDATE labs SET route_day_result=NULL WHERE id=?",[$lab]);
if (!in_array($lab,dueRoutingLabs($db),true)||checkRoutingDay($db,$lab,false)['id']!==$id)
    throw new RuntimeException('Missing due laboratory.');
query($db,"UPDATE route_calculations SET available_at=now() WHERE id=?",[$id]);
$count=0;
$reply=processYandexRouting($db,$id,$permit,static function($path,$body) use (&$count,$db,$lab) {
    $count++;
    if ($count!==1||$path!=='/add/mvrp'||!isset($body['locations'][0]['shipment_size']['units']))
        throw new RuntimeException('Unexpected transport');
    // Simulate an owner opting out between an accepted submission and the next poll.
    query($db,'UPDATE labs SET route_day_enabled=false WHERE id=?',[$lab]);
    return [202,['id'=>'FAKE-RECEIPT-001']];
},static function($seconds) use ($db,$id) {
    query($db,'UPDATE route_calculations SET provider_next_poll_at=clock_timestamp() WHERE id=?',[$id]);
});
if ($reply!==['outcome'=>'waiting','requests'=>1]||$count!==1||scheduledRoutePermitted($db,$id,$permit,$now))
    throw new RuntimeException('Poll after deactivation');
query($db,'UPDATE labs SET route_day_enabled=true WHERE id=?',[$lab]);
$checked=latestRouteCalculation($db,$lab,$today,null);
if ($checked['provider_id']!=='FAKE-RECEIPT-001'||$checked['provider_dispatches']!==1)
    throw new RuntimeException('Receipt lost');
echo "PASS opening in UTC+5, split hours, holiday, technician, one job, explicit permit, fake acceptance, stopped before poll.\n";
