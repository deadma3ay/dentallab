<?php
declare(strict_types=1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/courier.php';
require __DIR__.'/../server/courier-stops.php';
require __DIR__.'/../server/logistics.php';
require __DIR__.'/../server/route-inputs.php';
require __DIR__.'/../server/route-calculations.php';
require __DIR__.'/../server/route-yandex.php';
require __DIR__.'/../server/route-yandex-worker.php';

$db=db();
$jobId=id($argv[1]??null);
$qa=query($db,"SELECT j.id FROM route_calculations j JOIN labs l ON l.id=j.lab_id
    WHERE j.id=? AND j.route_date IN ('2038-12-01','2038-12-02') AND l.name='QA маршрутизация'",[$jobId])->fetchColumn();
if (!$qa) throw new RuntimeException('Expected an isolated QA calculation.');
if (($argv[2]??'')==='claim-replan') {
    $job=query($db,"SELECT *,available_at>=created_at+interval '30 seconds' AS debounced FROM route_calculations WHERE id=?",[$jobId])->fetch();
    $count=(int)query($db,"SELECT count(*) FROM route_calculations
        WHERE lab_id=? AND route_date=? AND courier_id IS NULL AND state='queued'",[$job['lab_id'],$job['route_date']])->fetchColumn();
    if (!$job['debounced']||$job['replan_reasons']==='[]'||$count!==1)
        throw new RuntimeException('Expected one coalesced, deferred replan.');
    query($db,"UPDATE route_calculations SET available_at=clock_timestamp() WHERE id=?",[$jobId]);
    if (!claimRouteCalculation($db,$jobId)||claimRouteCalculation($db,$jobId))
        throw new RuntimeException('Expected exactly one claim after the debounce.');
    exit;
}
if (($argv[2]??'')==='yandex') {
    $steps=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $permit=['job_id'=>$jobId,'expires_at'=>time()+60,'request_limit'=>$steps['cap'],
        'worst_request_kopecks'=>$steps['price']??500,'max_cost_kopecks'=>$steps['budget']??($steps['cap']*500)];
    $call=0;
    try {
        $result=processYandexRouting($db,$jobId,$permit,static function (string $path,?array $body) use (&$call,$steps,$db,$jobId): array {
            $step=$steps['responses'][$call++]??null;
            if (!$step||$step['path']!==$path) throw new RuntimeException('Unexpected transport call.');
            $token=query($db,'SELECT provider_token FROM route_calculations WHERE id=?',[$jobId])->fetchColumn();
            if (!preg_match('/^[a-f0-9]{16}$/D',$token)) throw new RuntimeException('Missing dispatch token.');
            // Echo the per-job stop suffix in fixture responses. Explicit foreign codes stay unchanged.
            array_walk_recursive($step,static function (&$value,$key) use ($token): void {
                if ($key==='id'&&is_string($value)&&preg_match('/^visit-[0-9]+$/D',$value)) $value.='-'.$token;
            });
            if (isset($step['payload'])&&$step['payload']) {
                $encoded=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                if (!isset($body['locations'][0]['hard_window'])||!isset($body['options']['time_zone'])
                    ||str_contains($encoded,'QA')||str_contains($encoded,'Проверочная')||preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-/', $encoded))
                    throw new RuntimeException('Unexpected payload or identifying data.');
                $mode=str_ends_with($path,'svrp')?'vehicle':'vehicles';
                if (!isset($body[$mode])) throw new RuntimeException('Wrong solve request type.');
                if (isset($step['expected_capacity'])&&($body['vehicle']['capacity']['units']??null)!==$step['expected_capacity'])
                    throw new RuntimeException('Missing or incorrect courier capacity.');
                if (isset($step['expected_units'])) {
                    $sent=[];
                    foreach ($body['locations'] as $location) if ($location['type']!=='garage')
                        $sent[]=$location['shipment_size']['units']??null;
                    if ($sent!==$step['expected_units']) throw new RuntimeException('Mismatch in shipment units.');
                }
                $locations=array_column($body['locations'],null,'id');
                foreach (array_keys($locations) as $code)
                    if (str_starts_with($code,'visit-')&&!str_ends_with($code,'-'.$token))
                        throw new RuntimeException('Unbound visit code.');
                if (isset($step['expected_visit_count'])&&count(array_filter(array_keys($locations),
                    static fn($key)=>str_starts_with($key,'visit-')))!==$step['expected_visit_count'])
                    throw new RuntimeException('Unexpected visit in simulation.');
                foreach($step['expected_locations']??[] as $expected) {
                    $actual=$locations[$expected['id']]??[];
                    if (array_diff_assoc(array_filter($expected,'is_scalar'),array_filter($actual,'is_scalar'))
                        ||($actual['required_tags']??null)!==($expected['required_tags']??null))
                        throw new RuntimeException('Wrong merged stop fields.');
                }
            } elseif ($body!==null) {
                throw new RuntimeException('Poll unexpectedly has a body.');
            }
            return $step['reply'];
        },static function (int $delay) use ($db,$jobId): void {
            if ($delay<1||$delay>30) throw new RuntimeException('Unexpected poll interval.');
            query($db,"UPDATE route_calculations SET provider_next_poll_at=clock_timestamp() WHERE id=?",[$jobId]);
        });
    } catch (RuntimeException $error) {
        if ($call!==0||!str_starts_with($error->getMessage(),'An active permit')) throw $error;
        $result=['outcome'=>'permit_refused','requests'=>0];
    }
    if ($result!==$steps['expect']||$call!==count($steps['responses'])) throw new RuntimeException('Unexpected worker result: '.json_encode($result));
    exit;
}
if (($argv[2]??'')==='claim') {
    if (!claimRouteCalculation($db,$jobId)||claimRouteCalculation($db,$jobId))
        throw new RuntimeException('Expected exactly one claim.');
    exit;
}
$job=query($db,'SELECT * FROM route_calculations WHERE id=?',[$jobId])->fetch();
$solution=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
if (!finishRouteCalculation($db,$job,$solution)||finishRouteCalculation($db,$job,$solution))
    throw new RuntimeException('Expected exactly one completion.');
