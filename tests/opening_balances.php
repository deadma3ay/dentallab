<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots',
    'catalog','procurement','production','production-pause','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    try { $fn(); } catch (RequestError $e) { checked($e->getCode()===$status,$e->getMessage()); return; }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест переноса',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $doctor=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Врач') RETURNING id",[$lab,$clinic])->fetchColumn();
    $second=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Вторая клиника') RETURNING id",[$lab])->fetchColumn();
    $accountant=array_replace($owner,['role'=>'accountant','id'=>$newUser('accountant')]);
    $run=fn($action,$input)=>trialAction($db,$owner,'trial-'.$action,$input);
    $input=['file'=>base64_encode(trialTemplate('csv',true)),'format'=>'csv','source'=>'ztl12','organization'=>'QA',
        'as_of'=>'2025-04-30','mapping'=>TRIAL_COLUMNS+TRIAL_EXTRA,'links'=>['clinic:K-01'=>$clinic]];
    $load=function($input) use($run) {
        $plan=$run('preview',$input);
        checked($plan['can_save']&&$plan['balance']===449975,'Unbalanced input');
        return $run('confirm',$input+['version'=>$plan['version']])['number'];
    };
    $today=journalToday();
    $period=fn($c,$from='2025-04-01',$to=null)=>reconciliation($db,$accountant,['clinic'=>$c,'from'=>$from,'to'=>$to??$today]);
    $free=fn($c)=>(int)clinicAdvances($db,$accountant,['clinic'=>$c])['available'];
    $due=fn()=>unpaidReceiptItems($db,[$lab,$clinic]);
    $batch=$load($input);
    $cmd=['batch'=>$batch,'key'=>'K-01','clinic'=>$clinic];
    $other=['batch'=>$batch,'key'=>'K-02','clinic'=>$second];
    blocked(fn()=>balanceInfo($db,$accountant,$cmd),403);
    blocked(fn()=>trialAction($db,$accountant,'trial-balance-preview',$cmd),403);
    blocked(fn()=>$run('balance-preview',array_replace($cmd,['clinic'=>$second])),409);
    blocked(fn()=>$run('balance-preview',array_replace($other,['clinic'=>$clinic])),409);
    blocked(fn()=>$run('balance-preview',array_replace($other,['clinic'=>query($db,'SELECT gen_random_uuid()')->fetchColumn()])),404);
    $preview=$run('balance-preview',$cmd);
    checked(!$preview['errors']&&$preview['debt']===600000&&$preview['credit']===50000&&$preview['balance']===550000,'Wrong split');
    checked(!$free($clinic)&&!$due()&&!(int)$period($clinic)['closing'],'Preview posted money');
    $confirm=$cmd+['version'=>$preview['version'],'reason'=>'Акт QA','verified'=>true];
    blocked(fn()=>$run('balance-confirm',array_replace($confirm,['version'=>'stale'])),409);
    blocked(fn()=>$run('balance-confirm',array_replace($confirm,['verified'=>false])),422);
    $run('balance-confirm',$confirm);
    blocked(fn()=>$run('balance-confirm',$confirm),409);
    blocked(fn()=>requireNewClinicWork($db,[$lab,$clinic],'0017'),409);
    blocked(fn()=>requireNewClinicWork($db,[$lab,$clinic],'', $preview['payer']['billed'][0]['case']),409);
    requireNewClinicWork($db,[$lab,$clinic],'0018');
    $report=$period($clinic);
    checked((int)$report['closing']===550000&&!(int)$report['opening']&&!(int)$report['charged']&&!(int)$report['paid']&&!$report['rows'],'Duplicate turnover');
    checked((int)$period($clinic,'2025-05-01')['opening']===550000,'Incorrect opening');
    checked(!(int)$period($clinic,'2025-04-01','2025-04-29')['closing'],'Included too early');
    checked(!$period($clinic,'2025-04-01','2025-04-30')['period']['can_close'],'Closed before cutover');
    $target=$due()[0];
    checked(count($due())===1&&$target['number']==='0017'&&(int)$target['outstanding']===600000&&$free($clinic)===50000,'Wrong legacy target');
    checked(receiptTargets($db,$owner,['clinic'=>$clinic,'q'=>'№ 0017'])['count']===1,'Number search');
    $credit=clinicAdvances($db,$owner,$cmd)['rows'][0];
    checked($credit['opening']===true,'Credit origin missing');
    $apply=['clinic'=>$clinic,'advance'=>$credit['id'],'lines'=>[['item_id'=>$target['item_id'],'amount'=>'500']]];
    $plan=planReceipt($db,$accountant,$apply,false);
    planReceipt($db,$accountant,$apply+['version'=>$plan['version']],true);
    checked(!$free($clinic)&&(int)$due()[0]['outstanding']===550000,'Credit not applied');
    $move=advanceMoves($db,$owner,['clinic'=>$clinic,'id'=>$credit['id']])[0];
    checked($move['kind']==='opening'&&str_contains($move['item'],'0017'),'Allocation history');
    $rev=['advance'=>$credit['id'],'clinic'=>$clinic,'allocation'=>$move['id'],'reason'=>'Перераспределение'];
    blocked(fn()=>reverseReceipt($db,$accountant,$rev,'allocation-reverse'),403);
    reverseReceipt($db,$owner,$rev,'allocation-reverse');
    reverseReceipt($db,$owner,$rev,'allocation-reverse');
    blocked(fn()=>reverseReceipt($db,$owner,$rev,'receipt-void'),409);
    checked($free($clinic)===50000&&(int)$due()[0]['outstanding']===600000,'Reverse');
    $cash=['clinic'=>$clinic,'amount'=>'6100','auto'=>true,'method'=>'bank','reference'=>'QA-01','received_on'=>$today];
    blocked(fn()=>planReceipt($db,$owner,array_replace($cash,['received_on'=>'2025-04-30']),false),409);
    $plan=planReceipt($db,$owner,$cash,false);
    checked($plan['free']===10000&&$plan['rows'][0]['amount']===600000,'Split into legacy debt and free credit');
    planReceipt($db,$owner,$cash+['version'=>$plan['version']],true);
    $report=$period($clinic);
    checked(!$due()&&$free($clinic)===60000&&(int)$report['closing']===-60000&&(int)$report['paid']===610000,'Real money');
    $remaining=fn($r)=>(int)array_values(array_filter($r['seed']['lines'],fn($l)=>$l['legacy_number']==='0017'))[0]['outstanding'];
    checked($remaining($report)===0,'Report line reconciliation');
    checked($remaining($period($clinic,'2025-05-01','2025-05-31'))===600000,'Historical debt');
    checked(in_array('opening_reverse',array_column($report['rows'],'kind'),true),'Missing reversal');
    moveClinicAdvance($db,$owner,'advance-refund',$rev+['amount'=>'500','reference'=>'QA-02']);
    checked($free($clinic)===10000&&(int)$period($clinic)['closing']===-10000,'Refund');
    $p2=$run('balance-preview',$other);
    $approve=['verified'=>true,'reason'=>'Акт QA'];
    $db->exec('SAVEPOINT overlap');
    $pre=planReceipt($db,$owner,array_replace($cash,['clinic'=>$second,'auto'=>false,'received_on'=>'2025-04-01']),false);
    planReceipt($db,$owner,array_replace($cash,['clinic'=>$second,'auto'=>false,'received_on'=>'2025-04-01','version'=>$pre['version']]),true);
    checked((bool)$run('balance-preview',$other)['errors'],'Overlap accepted');
    blocked(fn()=>$run('balance-confirm',$other+$approve+['version'=>$p2['version']]),409);
    $db->exec('ROLLBACK TO SAVEPOINT overlap');
    $db->exec('SAVEPOINT later');
    $later=array_replace($cash,['clinic'=>$second,'auto'=>false]);
    $laterPlan=planReceipt($db,$owner,$later,false);
    planReceipt($db,$owner,$later+['version'=>$laterPlan['version']],true);
    $updated=$run('balance-preview',$other);
    checked(!$updated['errors']&&$updated['after']===-710025,'Later posting should stay separate');
    blocked(fn()=>$run('balance-confirm',$other+$approve+['version'=>$p2['version']]),409);
    $db->exec('ROLLBACK TO SAVEPOINT later');
    $closed=reconciliation($db,$owner,['clinic'=>$second,'from'=>'2025-05-01','to'=>'2025-05-31']);
    changeFinancePeriod($db,$owner,['clinic'=>$second,'from'=>'2025-05-01','to'=>'2025-05-31',
        'version'=>$closed['period']['version'],'reason'=>'QA'],false);
    checked((bool)$run('balance-preview',$other)['errors'],'Closed period allowed');
    $db->exec('ROLLBACK TO SAVEPOINT later');
    $run('balance-confirm',$other+$approve+['version'=>$p2['version']]);
    checked($free($second)===100025&&(int)$period($second)['closing']===-100025,'Cents');
    $run('rollback',['number'=>$batch]);
    checked($free($second)===100025,'Archive withdrawal removed credit');
    $batch2=$load($input);
    $repeat=array_replace($other,['batch'=>$batch2]);
    blocked(fn()=>$run('balance-preview',$repeat),409);
    checked((bool)array_column(balanceInfo($db,$owner,$repeat)['payers'],null,'key')['K-02']['posted'],'Missing earlier approval');
    echo "Opening balances OK: 6000.00 debt, 500.00 and 1000.25 credit, no duplicate turnover, reversal, refund, historical statement, scope, cutover and replay\n";
} finally {
    $db->rollBack();
}
