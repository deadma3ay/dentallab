<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/production-calendar.php';
require __DIR__.'/../server/readiness-timeline.php';
require_once __DIR__.'/../server/readiness.php';
function slotCheck(bool $valid): void {
    if (!$valid) throw new RuntimeException('Slot mismatch');
}
$at=fn($s)=>(new DateTimeImmutable($s,new DateTimeZone(PRODUCTION_ZONE)))->getTimestamp();
$now=$at('2027-01-04 08:45');
$shift=fn($tech,$start,$end)=>['tech'=>$tech,'days'=>[1,2,3,4,5],'start'=>$start,'end'=>$end];
$calendar=['weekly'=>[$shift('','09:00','12:00'),$shift('','13:00','17:00'),$shift('a','07:00','14:00')],
    'closures'=>[['tech'=>'a','from'=>'2027-01-05','until'=>'2027-01-05'],['tech'=>'','from'=>'2027-01-06','until'=>'2027-01-06']]];
$permit=fn($staff,$date,$ok)=>['work_code_id'=>'mill','technician_id'=>$staff,'valid_from'=>$date,'allowed'=>$ok];
$line=new ReadinessTimeline($now,$calendar,['a','b'],[
    $permit('b','2027-01-05',false),$permit('a','2027-01-04',true),$permit('b','2027-01-04',true)]);
slotCheck(array_slice($line->place('a',null,120,$now),0,2)===[$at('2027-01-04 09:00'),$at('2027-01-04 11:00')]);
slotCheck($line->place(null,'mill',30,$now)[1]===$at('2027-01-04 09:30'));
slotCheck($line->place('b',null,90,$at('2027-01-04 11:00'))[0]===$at('2027-01-04 13:00'));
slotCheck($line->place('b',null,60,$now)[0]===$at('2027-01-04 09:30'));
slotCheck($line->place(null,'mill',90,$at('2027-01-04 16:00'))[0]===$at('2027-01-07 09:00'));
slotCheck($line->delivery($at('2027-01-08 16:55'),['opens_at'=>'10:00','closes_at'=>'17:00'],20)===$at('2027-01-11 10:00'));
foreach ([['a',null,241],['b','other',10],['disabled',null,10]] as [$tech,$code,$duration]) {
    try { $line->place($tech,$code,$duration,$now); slotCheck(false); }
    catch (ReadinessPending) {}
}
$calendar['rules']=[['code'=>'mill','station'=>'Стол 1'],['code'=>'trim','station'=>'стол 1']];
$equipment=new ReadinessTimeline($now,$calendar,['a','b'],[
    $permit('a','2027-01-04',true),$permit('b','2027-01-04',true),
    array_replace($permit('b','2027-01-04',true),['work_code_id'=>'trim'])]);
$equipment->place('a','mill',45,$now);
$other=$equipment->place('b','trim',30,$now);
slotCheck($other[0]===$at('2027-01-04 09:45')&&$other[4]);
slotCheck($equipment->place('b',null,20,$now)[0]===$at('2027-01-04 09:00'));
// Renaming the calendar entry affects the next start. The running task
// still occupies its original machine. A manual release stops occupying it.
$calendar['rules'][0]['station']='Стол 2';
$pinned=new ReadinessTimeline($now,$calendar,['a','b'],[
    $permit('a','2027-01-04',true),$permit('b','2027-01-04',true),
    array_replace($permit('b','2027-01-04',true),['work_code_id'=>'trim'])]);
$manual=clone $pinned;
$pinned->place('a','mill',45,$now,true,'Стол 1');
slotCheck($pinned->place('b','trim',30,$now)[0]===$at('2027-01-04 09:45'));
$manual->place('a','mill',45,$now,true,'');
slotCheck($manual->place('b','mill',30,$now)[0]===$at('2027-01-04 09:00'));
echo "OK intersections, lunch, free gaps, parallel staff, weekend, closures, eligibility by date, arrival, no continuous slot, shared station\n";

// The common preparation belongs to item 20. Both items depend on it.
// Exercise all SQL input orders, also when a later step arrives first.
$step=static fn($id,$item,$position,$batch,$person,$minutes)=>[
    'id'=>$id,'item_id'=>$item,'position'=>$position,'batch_task_id'=>$batch,
    'work_code_id'=>null,'technician_id'=>$person,'minutes'=>$minutes,'number'=>7];
$jobs=[
    $step('prep',20,0,null,'a',20),
    $step('finish',20,1,'prep','a',15),
    $step('first',10,1,'prep','b',10),
    $step('second',10,2,'prep','b',30),
];
$count=0;
foreach ($jobs as $i=>$a) foreach ($jobs as $j=>$b) foreach ($jobs as $k=>$c) foreach ($jobs as $l=>$d) {
    if (count(array_unique([$i,$j,$k,$l]))!==4) continue;
    $plan=projectWorkload(new ReadinessTimeline($now,$calendar,['a','b'],[]),$now,5,[$a,$b,$c,$d],0);
    $placed=$plan['placements'];
    slotCheck(count($placed)===4&&$placed['prep'][1]===$at('2027-01-04 09:20'));
    slotCheck($placed['finish'][0]===$placed['prep'][1]&&$placed['first'][0]===$placed['prep'][1]);
    slotCheck($placed['second'][0]===$placed['first'][1]&&$plan['checks'][10]===$at('2027-01-04 10:05'));
    $count++;
}
slotCheck($count===24);
slotCheck(count(orderedWorkload(array_slice($jobs,1)))===3);
$jobs[0]['batch_task_id']='first';
try { orderedWorkload($jobs); slotCheck(false); }
catch (ReadinessPending) {}
echo "OK 24 input permutations, two items, shared preparation, sequence, QC, closed predecessor and cycle detection\n";
