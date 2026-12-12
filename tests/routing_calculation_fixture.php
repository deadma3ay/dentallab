<?php
declare(strict_types=1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/courier.php';
require __DIR__.'/../server/courier-stops.php';
require __DIR__.'/../server/logistics.php';
require __DIR__.'/../server/route-inputs.php';
require __DIR__.'/../server/route-calculations.php';

$db=db();
$jobId=id($argv[1]??null);
$qa=query($db,"SELECT j.id FROM route_calculations j JOIN labs l ON l.id=j.lab_id
    WHERE j.id=? AND j.route_date='2038-12-01' AND l.name='QA маршрутизация'",[$jobId])->fetchColumn();
if (!$qa) throw new RuntimeException('Expected an isolated QA calculation.');
if (($argv[2]??'')==='claim') {
    if (!claimRouteCalculation($db,$jobId)||claimRouteCalculation($db,$jobId))
        throw new RuntimeException('Expected exactly one claim.');
    exit;
}
$job=query($db,'SELECT * FROM route_calculations WHERE id=?',[$jobId])->fetch();
$solution=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
if (!finishRouteCalculation($db,$job,$solution)||finishRouteCalculation($db,$job,$solution))
    throw new RuntimeException('Expected exactly one completion.');
