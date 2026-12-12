<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
foreach (['core','workspace','journal'] as $name) require_once 'server/'.$name.'.php';
function checkObs(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectObs(callable $fn,int $code): void {
    try { $fn(); } catch(RequestError $e) {
        checkObs($e->getCode()===$code,$e->getMessage());
        return;
    }
    throw new RuntimeException('Unexpected acceptance');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $newLab=function () use ($db) {
        $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест замеров',true) RETURNING id")->fetchColumn();
        $id=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
            VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
        return ['lab_id'=>$lab,'id'=>$id,'role'=>'owner'];
    };
    $user=$newLab();
    $other=$newLab();
    $params=['scenario'=>'U01','cohort'=>'regular'];
    $load=function ($u=null) use ($db,$user,&$params) {
        return readWorkspace($db,$u??$user,'pilot-observations',$params);
    };
    $save=fn($d)=>applyChange($db,$user,'pilot-observe',$d);
    $exclude=fn($d)=>applyChange($db,$user,'pilot-exclude',$d);
    $input=function (int $p,array $extra=[]) use ($load,&$params) {
        $next=$load()['next'];
        return $extra+['participant'=>$p]+$params+$next+['active_ms'=>$next['system_code']==='baseline'?100000:60000,
            'file_ms'=>200000,'human_ms'=>15000,'fields'=>4,'repeated'=>0,'switches'=>0,'assists'=>0,
            'actions'=>1,'corrections'=>0,'outcome'=>'ok'];
    };
    $pair=function (int $p,array $extra=[]) use ($input,$save) {
        for ($i=0;$i<2;$i++) {
            $in=$input($p);
            $save($in['system_code']==='baseline'?$in:$extra+$in);
        }
    };
    $admin=['role'=>'administrator']+$user;
    rejectObs(fn()=>$load($admin),403);
    rejectObs(fn()=>applyChange($db,$admin,'pilot-observe',$params),403);
    query($db,"UPDATE labs SET journal_enabled=false WHERE id=?",[$other['lab_id']]);
    rejectObs(fn()=>$load($other),403);
    query($db,"UPDATE labs SET journal_enabled=true WHERE id=?",[$other['lab_id']]);
    $empty=$load();
    checkObs($empty['report']['change']===null && $empty['report']['goal']==='collect','empty');
    foreach ([['fields'=>-1],['active_ms'=>0],['repeated'=>5],['assists'=>true],['outcome'=>'maybe']] as $bad)
        rejectObs(fn()=>$save($input(1,$bad)),422);
    $first=$input(1);
    $save($first);
    rejectObs(fn()=>$save($first),409);
    rejectObs(fn()=>$save($input(2)),409);
    checkObs($load()['report']['baseline']['count']===0,'unpaired result');
    $save($input(1,['assists'=>1]));
    checkObs($load()['next']['system_code']==='dental','alternate');
    rejectObs(fn()=>$save($input(1)),409);
    for ($i=2;$i<=4;$i++) $pair($i);
    checkObs($load()['report']['goal']==='collect','four people not enough');
    $pair(5);
    $r=$load()['report'];
    checkObs($r['goal']==='met' && $r['attempts']['met']===4 && $r['efficiency']===null,'4 of 5');
    checkObs(!$load($other)['rows'],'lab scope');
    $params['cohort']='exception';
    rejectObs(fn()=>$save($input(5)),409);
    $save($input(6));
    $stale=$params+$load()['rows'][0]+['reason'=>'input'];
    $save($input(6,['outcome'=>'clinic']));
    rejectObs(fn()=>$exclude($stale),409);
    $current=$params+$load()['rows'][0]+['reason'=>'timing'];
    rejectObs(fn()=>applyChange($db,$other,'pilot-exclude',$current),409);
    $exclude($current);
    rejectObs(fn()=>$exclude($current),409);
    rejectObs(fn()=>$save($input(6)),409);
    $r=$load()['report'];
    checkObs($r['goal']==='blocked' && $r['excluded']===1 && !$r['attempts']['count'],'block even if clock failed');
    $params=['scenario'=>'U03','cohort'=>'regular'];
    checkObs($load()['report']['blocked'] && !$load($other)['report']['blocked'],'scope of acceptance block');
    rejectObs(fn()=>$save($input(1)),422);
    rejectObs(fn()=>$save($input(1,['search_ms'=>100001])),422);
    for ($i=1;$i<=20;$i++) {
        checkObs($load()['next']['system_code']===($i%2?'baseline':'dental'),'order');
        for ($j=0;$j<2;$j++) {
            $dental=$load()['next']['system_code']==='dental';
            $save($input(1,['search_ms'=>$dental && $i<3?10001:10000,
                'active_ms'=>$dental?($i<=10?60000:80000):100000,'repeated'=>$dental?0:1]));
        }
        if ($i===19) checkObs($load()['report']['efficiency']==='collect','19 not enough');
    }
    $r=$load()['report'];
    checkObs($r['dental']['met']===18 && $r['goal']==='met' && $r['efficiency']==='met','18/20');
    checkObs($r['dental']['active_ms']==70000 && $r['change']==30 && $r['baseline']['repeated']===20
        && $r['dental']['file_ms']==200000 && $r['dental']['human_ms']==15000,'medians and counts');
    $save($input(1,['search_ms'=>8000]));
    $older=$load()['rows'][1];
    $exclude($params+$older+['reason'=>'interrupted']);
    checkObs($load()['next']['system_code']==='dental','exclusion does not change pending system');
    $save($input(1,['search_ms'=>8000,'corrections'=>1,'active_ms'=>40000]));
    checkObs($load()['report']['efficiency']==='missed','increased corrections');
    $params['scenario']='U02';
    $pair(1,['actions'=>2]);
    $pair(1,['repeated'=>1]);
    $pair(1);
    checkObs($load()['report']['dental']['met']===1,'re-entry or second confirmation');
    $params['scenario']='U04';
    $pair(1,['actions'=>2]);
    $pair(1,['actions'=>3]);
    checkObs($load()['report']['dental']['met']===1,'scan taps');
    foreach (['U05','U06','U07'] as $scenario) {
        $params['scenario']=$scenario;
        $pair(1);
        $pair(1,['outcome'=>'incorrect']);
        checkObs($load()['report']['dental']['met']===1,'manual check');
    }
    echo "U01–U08 OK. 4/5, 18/20, 100 to 70 s, waits excluded, corrections, clinic block, roles, duplicate, stale and exception cohorts.\n";
} finally {
    $db->rollBack();
}
