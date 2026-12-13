<?php
declare(strict_types=1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/courier-stops.php';
require __DIR__.'/../server/route-inputs.php';
require __DIR__.'/../server/route-calculations.php';

$base=['strict_handoff'=>true,'clinic_id'=>'clinic','branch_id'=>'branch','address'=>'Тестовая, 1',
    'point'=>['lat'=>56.8,'lon'=>60.6],'service_minutes'=>10,'courier_id'=>'driver','position'=>null];
$pickup=$base+['id'=>'a','kind'=>'pickup','window'=>['14:00:00','16:00:00']];
$delivery=$base+['id'=>'b','kind'=>'delivery','window'=>['15:00:00','17:00:00']];
$vehicles=[['id'=>'driver','window'=>['08:00:00','19:00:00']]];
if (routeGroupWindow([$pickup,$delivery],$vehicles)!==['15:00:00','16:00:00']) throw new RuntimeException('Общее окно');
foreach ([['point'=>null],['point'=>['lat'=>56.9,'lon'=>60.6]],['clinic_id'=>'other'],
    ['branch_id'=>'other'],['service_minutes'=>51]] as $diff) {
    if (routeGroupWindow([$pickup,$diff+$delivery],$vehicles)!==null) throw new RuntimeException('Лишнее объединение');
}
foreach (['15:20:00'=>true,'15:40:00'=>true,'15:50:00'=>false] as $at=>$allowed) {
    $time=routeSeconds($at);
    $proposal=['routes'=>[['courier_id'=>'driver','stops'=>[['visit_ids'=>['a','b'],
        'arrival_seconds'=>$time,'service_start_seconds'=>$time]]]]];
    foreach ([true,false] as $strict) {
        try {
            $items=[['strict_handoff'=>$strict]+$pickup,['strict_handoff'=>$strict]+$delivery];
            validateShiftWindows(['vehicles'=>$vehicles,'pending'=>$items],$proposal);
            if (!$allowed) throw new RuntimeException('Пропущено опоздание');
        } catch (RequestError $error) {
            if ($allowed||$error->getCode()!==409) throw $error;
        }
    }
}
echo "OK grouped visits · shared window, 20 minutes, coordinates, branch and clinic\n";
