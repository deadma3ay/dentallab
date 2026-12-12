<?php
declare(strict_types=1);

// Observer-entered counts only. Never collect field values, names or screen activity.
function observationScope(PDO $db,array $user,array $params): array {
    owner($user);
    requireValue(journalPilot($db,$user),'Замеры доступны в пилотной лаборатории.',403);
    $scenario=$params['scenario']??null;
    $cohort=$params['cohort']??null;
    requireValue(in_array($scenario,['U01','U02','U03','U04','U05','U06','U07'],true)
        && in_array($cohort,['regular','exception'],true),'Выберите сценарий и тип работы.');
    return [$user['lab_id'],$scenario,$cohort];
}

function observationMedian(array $values): ?float {
    if (!$values) return null;
    sort($values,SORT_NUMERIC);
    $n=count($values);
    return ($values[intdiv($n-1,2)]+$values[intdiv($n,2)])/2;
}

function observationMeets(array $row): bool {
    return $row['outcome']==='ok' && match($row['scenario']) {
        'U01'=>$row['active_ms']<=60000 && !$row['assists'],
        'U02'=>$row['actions']<=1 && !$row['repeated'],
        'U03'=>$row['search_ms']<=10000 && !$row['switches'],
        'U04'=>$row['actions']===2,
        default=>true,
    };
}

function observationSummary(array $rows): array {
    $out=['count'=>count($rows),'met'=>0,'no_repeat'=>0,'corrected'=>0,'succeeded'=>0];
    foreach ($rows as $row) {
        $out['met']+=(int)observationMeets($row);
        $out['no_repeat']+=(int)($row['repeated']===0);
        $out['corrected']+=(int)($row['corrections']>0);
        $out['succeeded']+=(int)($row['outcome']==='ok');
    }
    foreach (['fields','repeated','switches','corrections','assists','actions'] as $key)
        $out[$key]=array_sum(array_column($rows,$key));
    foreach (['active_ms','human_ms','file_ms','search_ms'] as $key)
        $out[$key]=observationMedian(array_filter(array_column($rows,$key),'is_int'));
    return $out;
}

function observationReport(array $rows,string $scenario): array {
    $paired=['baseline'=>[],'dental'=>[]];
    $validPairs=[];
    $excluded=[];
    $badClinic=0;
    $dental=[];
    foreach ($rows as $row) {
        // An incorrect clinic blocks acceptance even after exclusion from timing.
        if ($row['system_code']==='dental' && $row['outcome']==='clinic') ++$badClinic;
        if ($row['exclusion']!==null) {
            $excluded[$row['pair_no']]=true;
            continue;
        }
        $validPairs[$row['pair_no']][$row['system_code']]=$row;
        if ($row['system_code']==='dental') $dental[]=$row;
    }
    foreach ($validPairs as $pair) if (count($pair)===2) {
        foreach ($pair as $system=>$row) $paired[$system][]=$row;
    }
    $a=observationSummary($paired['baseline']);
    $b=observationSummary($paired['dental']);
    $n=$b['count'];
    $all=observationSummary($dental);
    $first=$scenario==='U01';
    $enough=$first?$all['count']>=5:$n>=20;
    $met=$first?$all['met']*5 >= 4*$all['count']:
        ($scenario==='U03'?$b['met']*10 >= 9*$n:$b['met']===$n);
    $change=$n?100*($a['active_ms']-$b['active_ms'])/$a['active_ms']:null;
    $effect=$b['active_ms']*10<=$a['active_ms']*7 && $b['corrections']<=$a['corrections']
        && $b['corrected']<=$a['corrected'] && $b['succeeded']===$n;
    $status=static fn(bool $pass)=>$badClinic?'blocked':(!$enough?'collect':($pass?'met':'missed'));
    return ['baseline'=>$a,'dental'=>$b,'attempts'=>$all,'bad_clinic'=>$badClinic,
        'excluded'=>count($excluded),'change'=>$change,'goal'=>$status($met),
        'efficiency'=>$first?null:$status($effect)];
}

// The workspace write transaction locks the laboratory. A stale browser cannot
// silently start a new pair or overwrite an observation from another tab.
function observationNext(array $rows): array {
    $last=$rows[0]??null;
    $resume=$last && $last['exclusion']===null && $last['step_no']===1;
    $pair=($last['pair_no']??0)+($resume?0:1);
    $balance=0;
    foreach ($rows as $row) if (!$row['exclusion'] && $row['step_no']===1)
        $balance+=($row['system_code']==='baseline'?1:-1);
    $baseline=$resume?$last['system_code']==='dental':$balance<=0;
    return ['pair_no'=>$pair,'step_no'=>$resume?2:1,'participant'=>$resume?$last['participant']:null,
        'system_code'=>$baseline?'baseline':'dental'];
}

function observationRows(PDO $db,array $scope): array {
    return query($db,"SELECT id,scenario,pair_no,step_no,participant,system_code,active_ms,file_ms,human_ms,
        search_ms,fields,repeated,switches,assists,corrections,actions,outcome,recorded_at,exclusion
        FROM pilot_observations WHERE lab_id=? AND scenario=? AND cohort=?
        ORDER BY pair_no DESC,step_no DESC",$scope)->fetchAll();
}

function pilotObservations(PDO $db,array $user,array $params): array {
    $scope=observationScope($db,$user,$params);
    $rows=observationRows($db,$scope);
    $report=observationReport($rows,$scope[1]);
    $report['bad_clinic']=(int)query($db,"SELECT count(*) FROM pilot_observations
        WHERE lab_id=? AND system_code='dental' AND outcome='clinic'",[$scope[0]])->fetchColumn();
    $report['blocked']=$report['bad_clinic']>0;
    return ['next'=>observationNext($rows),'rows'=>$rows,'report'=>$report];
}

function observationNumber(array $input,string $name,int $max=999,int $min=0): int {
    $v=$input[$name]??null;
    requireValue(is_int($v) && $v>=$min && $v<=$max,'Проверьте время, номер участника и счётчики замера.');
    return $v;
}

function recordPilotObservation(PDO $db,array $user,string $action,array $input): array {
    $scope=observationScope($db,$user,$input);
    $rows=observationRows($db,$scope);
    if ($action==='pilot-exclude') {
        $reason=$input['reason']??null;
        requireValue(in_array($reason,['timing','input','interrupted'],true),'Укажите причину исключения пары.');
        $rowId=id($input['id']??null);
        $pair=observationNumber($input,'pair_no',1000000,1);
        $ids=array_column(array_filter($rows,fn($r)=>$r['pair_no']===$pair && !$r['exclusion']),'id');
        requireValue(($ids[0]??null)===$rowId,'Состав пары изменился. Обновите результаты.',409);
        query($db,"UPDATE pilot_observations SET excluded_at=now(),excluded_by=?,exclusion=?
            WHERE lab_id=? AND scenario=? AND cohort=? AND pair_no=? AND exclusion IS NULL",
            [$user['id'],$reason,...$scope,$pair]);
        return ['excluded'=>$pair];
    }
    $next=observationNext($rows);
    foreach (['pair_no','step_no','system_code'] as $field)
        requireValue(($input[$field]??null)===$next[$field],'Замер уже изменён. Обновите результаты.',409);
    $participant=observationNumber($input,'participant',9999,1);
    requireValue(!$next['participant'] || $participant===$next['participant'],'Пару проходит один участник.',409);
    if ($scope[1]==='U01' && !$next['participant']) {
        $used=query($db,"SELECT 1 FROM pilot_observations WHERE lab_id=? AND scenario='U01'
            AND participant=? AND (system_code='dental' OR excluded_at IS NULL)",[$scope[0],$participant])->fetchColumn();
        requireValue(!$used,'Для первой попытки нужен новый участник.',409);
    }
    $active=observationNumber($input,'active_ms',86400000,1);
    $search=$scope[1]==='U03'?observationNumber($input,'search_ms',$active,1):null;
    $fields=observationNumber($input,'fields');
    $repeated=observationNumber($input,'repeated');
    requireValue($repeated<=$fields,'Повторных вводов не может быть больше, чем заполненных полей.');
    $outcome=$input['outcome']??null;
    requireValue(in_array($outcome,['ok','incorrect','clinic'],true),'Отметьте результат попытки.');
    $id=query($db,"INSERT INTO pilot_observations(lab_id,scenario,cohort,observer_id,pair_no,step_no,participant,
        system_code,active_ms,file_ms,human_ms,search_ms,fields,repeated,switches,assists,corrections,actions,outcome)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id",
        [...$scope,$user['id'],$next['pair_no'],$next['step_no'],$participant,$next['system_code'],$active,
         observationNumber($input,'file_ms',86400000),observationNumber($input,'human_ms',86400000),$search,
         $fields,$repeated,observationNumber($input,'switches'),observationNumber($input,'assists'),
         observationNumber($input,'corrections'),observationNumber($input,'actions'),$outcome])->fetchColumn();
    return ['id'=>$id];
}
