<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/production-calendar.php';
require __DIR__.'/../server/readiness-timeline.php';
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
