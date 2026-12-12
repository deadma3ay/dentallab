<?php
declare(strict_types=1);
// No external calls. Synthetic accounting month, all data rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','parties','work-order','operation-billing','notifications','billing','clinic-advances','support','production-pause'] as $name)
    require_once 'server/'.$name.'.php';
foreach (['workspace','reconciliation','journal','receipt-allocation'] as $name)
    require_once __DIR__.'/../server/'.$name.'.php';
function checkPeriod(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectPeriod(callable $fn,int $code=409,string $fragment=''): void {
    try { $fn(); } catch (RequestError $e) {
        checkPeriod($e->getCode()===$code&&str_contains($e->getMessage(),$fragment),$e->getMessage());
        return;
    }
    throw new RuntimeException('Unexpected acceptance');
}
$db=db();
$db->beginTransaction();
try {
    $lab=query($db,"INSERT INTO labs(name) VALUES ('QA месяц') RETURNING id")->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA А') RETURNING id",[$lab])->fetchColumn();
    $other=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA Б') RETURNING id",[$lab])->fetchColumn();
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $user=['lab_id'=>$lab,'id'=>$uid,'clinic_id'=>null,'role'=>'owner'];
    $book=['role'=>'accountant']+$user;
    $q=['clinic'=>$clinic];
    $month=fn(string $m)=>$q+['from'=>$m.'-01','to'=>(new DateTimeImmutable($m.'-01'))->format('Y-m-t')];
    $read=fn(string $m)=>reconciliation($db,$user,$month($m));
    $command=fn(string $m)=>$month($m)+['version'=>$read($m)['period']['version'],'reason'=>'Сверка подтверждена'];
    $close=fn($cmd)=>applyChange($db,$user,'finance-period-close',$cmd);
    $open=fn($cmd)=>applyChange($db,$user,'finance-period-reopen',$cmd);
    $sep='2025-09';
    $oct='2025-10';
    $nov='2025-11';
    $order=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,quality_checked_at) VALUES (?,?,1,'QA','QA-1','Тест','physical','normal','ready','2025-10-01',900000,'self',
        '2025-09-30 10:00+05') RETURNING *",[$lab,$clinic])->fetch();
    $ids=query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at)
        SELECT ?::uuid,?::uuid,'Коронка',n::text,'','A2',1,450000,'2025-09-30 10:00+05'
        FROM generate_series(11,12) n RETURNING id::text",[$lab,$order['id']])->fetchAll(PDO::FETCH_COLUMN);
    $hand=fn($day)=>recordHandoff($db,$user,$order,['recipient'=>'Стойка','item_ids'=>$ids,'handed_on'=>$day]);
    $first=$command($sep);
    rejectPeriod(fn()=>applyChange($db,$book,'finance-period-close',$first),403);
    rejectPeriod(fn()=>$close(['reason'=>'  ']+$first),422);
    checkPeriod($close($first)['through']==='2025-09-30','first boundary');
    rejectPeriod(fn()=>$close($first));
    rejectPeriod(fn()=>$hand('2025-09-30'),409,'30.09.2025');
    checkPeriod((int)$read($sep)['closing']===0,'quality is not delivery');
    $hand('2025-10-01');
    $outdated=$command($oct);
    $payment=['id'=>$order['id'],'amount'=>'3000','reference'=>'QA-31','received_on'=>'2025-10-31'];
    journalPayment($db,$user,$payment);
    query($db,"UPDATE payments SET created_at='2025-11-02 10:45+05' WHERE lab_id=? AND order_id=?",[$lab,$order['id']]);
    rejectPeriod(fn()=>$close($outdated),409,'изменилась');
    $report=$read($oct);
    checkPeriod((int)$report['closing']===600000&&(int)$report['charged']===900000&&(int)$report['paid']===300000,'three dates');
    $line=$report['rows'][2];
    checkPeriod($line['day']==='2025-10-31'&&$line['author']==='QA'&&$line['order_id']===$order['id']
        &&strtotime($line['entered_at'])===strtotime('2025-11-02 10:45+05'),'bank date and audit date');
    $receipt=$q+['amount'=>'100','reference'=>'Банк','method'=>'bank','received_on'=>'2025-10-30'];
    $preview=planReceipt($db,$book,$receipt,false);
    $close($command($oct));
    journalPayment($db,$user,$payment);
    rejectPeriod(fn()=>journalPayment($db,$user,['reference'=>'QA-32']+$payment),409,'31.10.2025');
    rejectPeriod(fn()=>planReceipt($db,$book,$receipt,false),409,'30.10.2025');
    rejectPeriod(fn()=>planReceipt($db,$book,['version'=>$preview['version']]+$receipt,true),409,'31.10.2025');
    planReceipt($db,$book,['clinic'=>$other]+$receipt,false);
    query($db,"INSERT INTO documents(lab_id,order_id,number,kind,snapshot,total,created_at)
        VALUES (?,?,1,'invoice','{}',900000,'2025-11-05 10:00+05')",[$lab,$order['id']]);
    $next=$read($nov);
    checkPeriod((int)$next['opening']===600000&&(int)$next['closing']===600000&&(int)$next['charged']===0,'invoice has no extra debt');
    $close($command($nov));
    rejectPeriod(fn()=>$open($command($oct)));
    $reopen=$command($nov);
    rejectPeriod(fn()=>applyChange($db,$book,'finance-period-reopen',$reopen),403);
    checkPeriod($open($reopen)['through']==='2025-10-31','previous boundary');
    rejectPeriod(fn()=>$open($reopen));
    $open(['reason'=>'Пришла выписка']+$command($oct));
    rejectPeriod(fn()=>planReceipt($db,$book,['received_on'=>'2025-09-30']+$receipt,false),409,'30.09.2025');
    $plan=planReceipt($db,$book,$receipt,false);
    planReceipt($db,$book,['version'=>$plan['version']]+$receipt,true);
    $close($command($oct));
    $fixed=$read($nov);
    checkPeriod((int)$fixed['opening']===590000&&count($fixed['period']['history'])===6,'correction carried into November');
    $history=$fixed['period']['history'];
    checkPeriod($history[1]['reason']==='Пришла выписка'&&(int)$history[4]['closing']===600000,'audit evidence');
    $today=journalToday();
    $current=$q+['from'=>substr($today,0,7).'-01','to'=>$today];
    rejectPeriod(fn()=>$close($current+['version'=>reconciliation($db,$user,$current)['period']['version'],'reason'=>'Рано']));
    echo "OK four dates, 9000 charged / 3000 paid / 6000 carried, stale report and three backdate paths blocked.\n";
    echo "OK owner, clinic isolation, latest month first, history and 5900 carried after explicit reopening.\n";
} finally {
    $db->rollBack();
}
