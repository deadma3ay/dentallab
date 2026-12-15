<?php
declare(strict_types=1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/route-inputs.php';

function checkRoute(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected local route result');
}

$samples=[];
foreach ([0,1,2,3] as $i) $samples[]=['courier_id'=>'courier','departure'=>600*$i,'arrival'=>600*$i+390,
    'point'=>['lat'=>56.8+$i*0.01,'lon'=>60.63]];
checkRoute(routePaceSamples(array_slice($samples,0,3))['seconds_per_km']===180);
$pace=routePaceSamples($samples);
checkRoute($pace['samples']===3&&$pace['seconds_per_km']===351);
$samples[3]['arrival']+=400;
$directional=routePaceSamples($samples);
$a=$samples[2]['point'];$b=$samples[3]['point'];
checkRoute(routeLegTime($a,$b,$directional)>routeLegTime($b,$a,$directional));
checkRoute(!isset(publicRoutePace($directional)['directions']));
$samples[1]['courier_id']='alternate';
checkRoute(routePaceSamples($samples)['samples']<3);
$driver=['id'=>'c','window'=>['08:00:00','18:00:00'],'delay_until'=>'2038-12-01T10:22:00+05:00','start'=>['lat'=>56.8,'lon'=>60.63]];
$active=['id'=>'current','courier_id'=>'c','status'=>'on_way','window'=>['09:30:00','12:00:00'],'service_minutes'=>10,
    'point'=>['lat'=>56.81,'lon'=>60.63],'departed'=>'2038-12-01T10:00:00+05:00'];
$day=['date'=>'2038-12-01','time_zone'=>'Asia/Yekaterinburg','fixed'=>[$active]];
$start=remainingRouteStart($day,$driver,new DateTimeImmutable('2038-12-01T10:03:00+05:00'));
checkRoute($start['at']===37920&&$start['anchor']==='current'&&$start['point']===$active['point']);
$job=['open'=>0,'close'=>64000,'service'=>60,'in'=>0,'out'=>0,'urgent'=>false];
$problem=['start'=>['at'=>36000],'end'=>65000,'courier'=>'c','capacity'=>1,'load'=>1,
    'jobs'=>[['id'=>'a','in'=>1]+$job,['id'=>'b','out'=>1]+$job]];
$matrix=[[60,240,0],[0,60,120],[120,0,60]];
$solve=static fn($p,$m)=>array_column(solveRemainingRoute($p,$m)['routes'][0]['stops'],'stop');
checkRoute($solve($problem,$matrix)===['b','a']);
$problem['capacity']=2;
checkRoute($solve($problem,$matrix)===['a','b']);
$matrix[0][0]=1800;
checkRoute($solve($problem,$matrix)===['b','a']);
$problem['jobs'][0]['close']=36120;
try { $solve($problem,$matrix);checkRoute(false); } catch(RequestError $e) {checkRoute($e->getCode()===409);}
$problem['jobs']=[];
for ($i=0;$i<100;$i++) $problem['jobs'][]=['id'=>'visit-'.$i]+$job;
$matrix=array_fill(0,101,array_fill(0,101,60));
checkRoute(count(array_unique($solve($problem,$matrix)))===100);
echo "PASS local pace, separate drivers, delay, service time, asymmetric traffic, capacity, impossible window, 100 stops.\n";
