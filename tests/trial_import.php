<?php
declare(strict_types=1);
// Only synthetic input, with schema and all rows rolled back.
if (PHP_SAPI!=='cli') exit(1);
require_once 'server/core.php';
require_once 'server/journal.php';
require_once __DIR__.'/../server/trial-import.php';

function trialCheck(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectTrial(callable $fn,int $code): void {
    try { $fn(); } catch (RequestError $e) { trialCheck($e->getCode()===$code,$e->getMessage()); return; }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест импорта',true) RETURNING id")->fetchColumn();
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Белая линия') RETURNING id",[$lab])->fetchColumn();
    $u=['lab_id'=>$lab,'id'=>$uid,'role'=>'owner'];
    $run=fn($action,$input)=>trialAction($db,$u,'trial-'.$action,$input);
    $csv=trialTemplate('csv');
    $cmd=['source'=>'ztl12','organization'=>'Тест-01','as_of'=>'2025-04-30','format'=>'csv','file'=>base64_encode($csv),
        'mapping'=>TRIAL_COLUMNS];
    $custom=fn(string $body)=>['file'=>base64_encode($body)]+$cmd;
    $preview=fn($input)=>$run('preview',$input);
    $plain=$preview($cmd);
    trialCheck($plain['counts']['create']===4&&$plain['balance']===449975,'no automatic name matches or future debt');
    $xlsx=['file'=>base64_encode(trialTemplate('xlsx')),'format'=>'xlsx']+$cmd;
    trialCheck($plain['rows']===$preview($xlsx)['rows'],'XLSX vs CSV');
    $legacy=mb_convert_encoding(substr($csv,3),'Windows-1251','UTF-8');
    trialCheck($plain['rows']===$preview($custom($legacy))['rows'],'Windows-1251');
    $map=['number'=>'Номер из ЗТЛ']+TRIAL_COLUMNS;
    trialCheck($plain['rows']===$preview(['mapping'=>$map]+$custom(str_replace('Старый номер','Номер из ЗТЛ',$csv)))['rows'],'custom headers');
    foreach ([['K-01;0017','K-00;0017'],['0018','0017'],['O-02','O-01'],['5500','5499,99'],['2025-04-03',''],
        ['2025-03-20','2025-02-29'],['шт.','неизвестно'],['3000','3,000']] as [$a,$b]) {
        $invalid=$preview($custom(str_replace($a,$b,$csv)));
        trialCheck(!$invalid['can_save']&&$invalid['counts']['review']>0,'unresolved '.$a);
    }
    rejectTrial(fn()=>$preview(['mapping'=>['type'=>'Код']+TRIAL_COLUMNS]+$cmd),422);
    rejectTrial(fn()=>$preview(['format'=>'xlsx']+$cmd),422);
    rejectTrial(fn()=>trialInfo($db,['role'=>'administrator']+$u,[]),403);
    rejectTrial(fn()=>trialAction($db,['role'=>'clinic']+$u,'preview',$cmd),403);
    $links=['links'=>['clinic:K-01'=>$clinic]];
    $plan=$preview($links+$cmd);
    trialCheck($plan['can_save']&&$plan['counts']['link']===1&&$plan['counts']['create']===3,'explicit clinic link');
    rejectTrial(fn()=>$run('confirm',$links+$cmd+['version'=>$plain['version']]),409);
    $save=$links+$cmd+['version'=>$plan['version']];
    trialCheck($run('confirm',$save)['number']===1,'first copy');
    $repeat=$preview($xlsx);
    trialCheck(!$repeat['can_save']&&$repeat['counts']['skip']===4&&!$repeat['counts']['create'],'repeat across file formats');
    rejectTrial(fn()=>$run('confirm',$save),409);
    $different=$preview($links+$custom(str_replace('8400','8450',$csv)));
    trialCheck($different['counts']['review']===1&&$different['rows'][2]['diff']['price']===[840000,845000],'specific field diff');
    trialCheck($preview(['source'=>'expert']+$cmd)['counts']['review']===4,'second source');
    $history=trialInfo($db,$u,[]);
    trialCheck($history['report']['rows'][1]['values']['number']==='0017'&&$history['report']['balance']===449975,'legacy number and balance');
    $run('rollback',['number'=>1]);
    rejectTrial(fn()=>$run('confirm',$save),409);
    $next=$preview($links+$cmd);
    trialCheck($next['can_save']&&$next['number']===2&&trialInfo($db,$u,[])['history'][0]['reverted_at'],'rollback and audit');
    foreach (['orders','order_charges','payments','documents','clinic_advances','order_handoffs','notifications'] as $table)
        trialCheck(!query($db,"SELECT 1 FROM $table WHERE lab_id=? LIMIT 1",[$lab])->fetchColumn(),'live data '.$table);
    echo "Trial OK. CSV, Windows-1251, XLSX, mapping, errors, 449975 kopecks, link, repeat, diff, roles, rollback and no live rows.\n";
} finally { $db->rollBack(); }
