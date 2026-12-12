<?php
declare(strict_types=1);
// Run with PHP CLI and mbstring. No database or external services.
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/production-calendar.php';
require __DIR__.'/../server/readiness-timeline.php';

$start=(new DateTimeImmutable('2027-01-04 09:00',new DateTimeZone(PRODUCTION_ZONE)))->getTimestamp();
$calendar=['weekly'=>[],'closures'=>[
    ['tech'=>'','from'=>'2027-01-11','until'=>'2027-01-11'],
    ['tech'=>'A','from'=>'2027-01-12','until'=>'2027-01-15'],
]];
foreach ([['09:00','12:00'],['13:00','18:00']] as [$a,$b]) {
    $calendar['weekly'][]=['tech'=>'','days'=>[1,2,3,4,5],'start'=>$a,'end'=>$b];
}
$staff=range('A','H');
$rates=$work=[];
for ($k=0;$k<6;$k++) {
    $code='job'.$k;
    $work[$code]='machine'.($k%3);
    $calendar['rules'][]=['code'=>$code,'station'=>$k>=3?mb_strtoupper($work[$code]):$work[$code]];
    foreach ($staff as $i=>$person) {
        if (($k+$i)%3===0) continue;
        $pair=['work_code_id'=>$code,'technician_id'=>$person];
        if ($person==='D') $rates[]=$pair+['valid_from'=>'2027-01-19','allowed'=>false];
        $rates[]=$pair+['valid_from'=>'2027-01-04','allowed'=>true];
    }
}
$line=new ReadinessTimeline($start,$calendar,$staff,$rates);

// Verify capacity at the queue limit. Check each reserved minute on both
// resources. The elapsed time is diagnostic, not a pass/fail threshold.
$t=clone $line;
mt_srand(21419);
$waits=$mins=$max=$ns=0;
$load=$occupied=[];
for ($n=0;$n<1500;$n++) {
    $k=mt_rand(0,5);
    $code='job'.$k;
    $machine=$work[$code];
    $duration=mt_rand(5,35);
    $after=$start+mt_rand(0,25*1440)*60;
    $tic=hrtime(true);
    [$a,$b,$who,$already,$wait]=$t->place(null,$code,$duration,$after,true);
    $ns+=hrtime(true)-$tic;
    $time=readinessTime($a);
    $date=$time->format('Y-m-d');
    $m=60*(int)$time->format('H')+(int)$time->format('i');
    if ($already!==($load[$who]??0)||($k+array_search($who,$staff,true))%3===0||($who==='D'&&$date>='2027-01-19')) {
        throw new RuntimeException("Load or skill violation at operation $n");
    }
    $load[$who]=$already+$duration;
    $waits+=(int)$wait;
    if ($a<$after||$b-$a!==60*$duration||$time->format('N')>5||$date==='2027-01-11'||
        ($who==='A'&&$date>='2027-01-12'&&$date<='2027-01-15')||
        !(($m>=540&&$m+$duration<=720)||($m>=780&&$m+$duration<=1080))) {
        throw new RuntimeException("Calendar violation at operation $n");
    }
    for ($s=$a;$s<$b;$s+=60) {
        if (isset($occupied[$who][$s])||isset($occupied[$machine][$s])) throw new RuntimeException("Overlap at operation $n");
        $occupied[$who][$s]=1;
        $occupied[$machine][$s]=1;
        $mins++;
    }
    $max=max($max,$b);
}
echo "PASS 1500 synthetic operations / 8 technicians / 3 shared machines / 6 codes, $mins min, $waits waits for equipment, ".
    "no overlaps, load, eligible staff, breaks and closures verified. In-memory slot placement ".round($ns/1e6,2).
    " ms, last end ".readinessLocal($max)."\n";

// Independent oracle. One byte per minute, starting on Monday at 09:00.
// Bitwise AND gives the exact common free minutes. Select the first run
// long enough for each eligible person, then rank by finish, load and ID.
$t=clone $line;
$all=str_repeat('0',60*1440);
for ($day=0;$day<60;$day++) {
    if ($day%7>4||$day===7) continue;
    foreach ([[0,180],[240,300]] as [$i,$length]) {
        $all=substr_replace($all,str_repeat('1',$length),1440*$day+$i,$length);
    }
}
$crew=array_fill_keys($staff,$all);
$crew['A']=substr_replace($all,str_repeat('0',4*1440),8*1440,4*1440);
$crew['D']=substr_replace($all,str_repeat('0',45*1440),15*1440,45*1440);
$machines=array_fill_keys(array_values($work),$all);
mt_srand(7731);
$cnt=$same=$amount=0;
$load=[];
for ($n=0;$n<250;$n++) {
    $k=mt_rand(0,5);
    $code='job'.$k;
    $machine=$work[$code];
    $duration=mt_rand(10,95);
    $offset=mt_rand(0,14*1440);
    $after=$start+60*$offset;
    $candidates=[];
    foreach ($staff as $i=>$person) {
        if (($i+$k)%3===0) continue;
        $available=$crew[$person] & $machines[$machine];
        $minute=strpos($available,str_repeat('1',$duration),$offset);
        if ($minute!==false) $candidates[]=[$start+60*($minute+$duration),$load[$person]??0,$person,$start+60*$minute];
    }
    sort($candidates);
    if (count($candidates)>1&&$candidates[0][0]===$candidates[1][0]&&$candidates[0][1]!==$candidates[1][1]) $same++;
    $projected=array_map(fn($v)=>array_slice($v,0,4),$t->options(null,$code,$duration,$after));
    if ($projected!==$candidates) throw new RuntimeException("Wrong recommendations at operation $n");
    $cnt+=count($candidates);
    [$a,$b,$who,$already]=$t->place(null,$code,$duration,$after);
    if ([$b,$already,$who,$a]!==$candidates[0]) throw new RuntimeException("Unexpected first choice at operation $n");
    $first=intdiv($a-$start,60);
    $load[$who]=$already+$duration;
    $amount+=$duration;
    $crew[$who]=substr_replace($crew[$who],str_repeat('0',$duration),$first,$duration);
    $machines[$machine]=substr_replace($machines[$machine],str_repeat('0',$duration),$first,$duration);
}
if (!$same||!$waits) throw new RuntimeException('Expected load tie-breaks and station contention');
echo "PASS $cnt proposed time ranges on 250 operations, $amount minutes, $same equal-start decisions with different load, ".
    "no differences against minute-level calendar.\n";
