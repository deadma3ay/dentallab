<?php
declare(strict_types=1);
// No external calls. Run from the application root with PHP CLI.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','parties','work-order','operation-billing','notifications'] as $name) require_once 'server/'.$name.'.php';
foreach (['payment-transfers','workspace','reconciliation','journal','clinic-advances','receipt-allocation'] as $name)
    require_once __DIR__.'/../server/'.$name.'.php';
function checkReceipt(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectReceipt(callable $fn,int $code=409): void {
    try { $fn(); } catch (RequestError $e) { checkReceipt($e->getCode()===$code,$e->getMessage()); return; }
    throw new RuntimeException('Unexpected acceptance');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name) VALUES ('QA банковское назначение') RETURNING id",[])->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA плательщик') RETURNING id",[$lab])->fetchColumn();
    $other=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA другая') RETURNING id",[$lab])->fetchColumn();
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $user=['lab_id'=>$lab,'id'=>$uid,'clinic_id'=>null,'role'=>'owner'];
    $book=['role'=>'accountant']+$user;
    query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,clinic_reference,doctor,source,priority,status,due_on,total,handover_mode)
        SELECT ?::uuid,?::uuid,n,'QA','QA-'||n,'Бланк-'||n,'Тест','physical','normal','delivered','2026-02-01',10000,'self'
        FROM generate_series(1,26) n",[$lab,$clinic]);
    query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at)
        SELECT lab_id,id,title,n::text,'','A2',1,5000,now() FROM orders CROSS JOIN generate_series(11,12) n WHERE lab_id=? ORDER BY number,n",[$lab]);
    query($db,"INSERT INTO order_handoffs(lab_id,order_id,recipient,handed_on,author_id)
        SELECT lab_id,id,'QA','2026-02-01',?::uuid FROM orders WHERE lab_id=?",[$uid,$lab]);
    query($db,"INSERT INTO order_charges(lab_id,order_id,item_id,handoff_id,amount)
        SELECT i.lab_id,i.order_id,i.id,h.id,i.unit_price FROM order_items i JOIN order_handoffs h USING(lab_id,order_id) WHERE i.lab_id=?",[$lab]);
    query($db,"INSERT INTO documents(lab_id,order_id,number,kind,snapshot,total,pay_due_on)
        SELECT lab_id,id,number,'invoice','{}',total,CASE WHEN number=2 THEN '2026-02-02'::date ELSE '2026-02-05'::date END
        FROM orders WHERE lab_id=? AND number<3",[$lab]);
    [$a,$b]=query($db,"SELECT id FROM documents WHERE lab_id=? ORDER BY number",[$lab])->fetchAll(PDO::FETCH_COLUMN);
    $last=query($db,"SELECT * FROM orders WHERE lab_id=? AND number=5",[$lab])->fetch();
    $day=journalToday();
    $q=['clinic'=>$clinic];
    $report=fn()=>reconciliation($db,$user,$q+['from'=>'2026-01-01','to'=>$day]);
    $rows=fn()=>receiptTargets($db,$book,$q)['rows'];
    $credit=fn()=>(int)clinicAdvances($db,$user,$q)['available'];
    query($db,"UPDATE documents SET issued_on='2026-02-01' WHERE lab_id=?",[$lab]);
    $cmd=$q+['received_on'=>$day,'amount'=>'350.25','method'=>'bank','note'=>'QA','reference'=>'QA-201',
        'purpose'=>'Оплата по счетам № 01 от 01.02.2026, 2 и нарядам № 26, 4 и 3. Без НДС.'];
    $preview=fn($changes=[])=>planReceipt($db,$book,$changes+$cmd,false);
    $confirm=fn($changes)=>planReceipt($db,$book,$changes+$cmd,true);
    $plan=$preview();
    $groups=$plan['purpose']['matches'];
    checkReceipt($plan['purpose']['count']===5&&count($groups)===5&&$plan['free']===0,'five orders');
    checkReceipt(array_column($groups,'applied')===[10000,10000,10000,5025,0],'declared sequence');
    checkReceipt(array_column($plan['rows'],'number')===[1,1,2,2,26,26,4,4],'all explicit, no FIFO');
    checkReceipt(array_sum(array_column($plan['rows'],'amount'))===35025&&(int)$report()['paid']===0,'no writes');
    checkReceipt(!in_array(1,array_column($rows(),'number'),true),'matches beyond picker page one');
    foreach (['1, 2','счёт 1, 01','наряд 1 и заказ 1','заказ 2 или 3','договор 1',
        'счёт 1 / 2','счёт 2 от 1','заказ 4 от 01.02.2026','наряд № 1,','50 руб. за наряд 2','наряд № 2 и счёт № 1, сумма 150'] as $bad)
        rejectReceipt(fn()=>$preview(['purpose'=>$bad]),422);
    foreach (['счёт 2 от 31.01.2026','счёт 2, наряд 2','счёт 1 и счёт 3','наряды 5, 654','заказ 0026'] as $bad)
        rejectReceipt(fn()=>$preview(['purpose'=>$bad]));
    rejectReceipt(fn()=>$preview(['clinic'=>$other]));
    rejectReceipt(fn()=>$preview(['method'=>'cash']),422);
    rejectReceipt(fn()=>$preview(['lines'=>[['item_id'=>$plan['rows'][0]['item_id'],'amount'=>'1']]]),422);
    rejectReceipt(fn()=>planReceipt($db,['role'=>'technician']+$user,$cmd,false),403);
    rejectReceipt(fn()=>planReceipt($db,['role'=>'clinic']+$user,$cmd,false),403);
    rejectReceipt(fn()=>$confirm(['version'=>$plan['version'],'purpose'=>'счёт 2']));
    $byDate=$preview(['purpose'=>'Счёт №1','auto'=>true,'amount'=>'200.15']);
    checkReceipt($byDate['purpose']['assigned']===10000&&array_column($byDate['rows'],'number')===[1,1,3,3,4]
        &&$byDate['rows'][4]['amount']===15&&!$byDate['rows'][2]['explicit'],'FIFO only by consent');
    $unassigned=$preview(['purpose'=>'Счёт №1','amount'=>'200.15']);
    checkReceipt($unassigned['free']===10015&&count($unassigned['rows'])===2,'free by default');
    $stale=$preview(['purpose'=>'Наряд №5, счёт №1','amount'=>'20']);
    $commit=['version'=>$plan['version']];
    $result=$confirm($commit);
    checkReceipt($result===$confirm($commit),'exact retry');
    rejectReceipt(fn()=>$preview(['reference'=>'qa-201','purpose'=>'Наряд 5']));
    rejectReceipt(fn()=>$preview(['reference'=>'QA-202','purpose'=>'Счёт №1']));
    rejectReceipt(fn()=>$confirm(['version'=>$stale['version'],'amount'=>'20','reference'=>'QA-201','purpose'=>'Наряд №5, счёт №1']));
    $registered=clinicAdvances($db,$book,$q);
    $history=$registered['rows'][0]['payment_purpose'];
    checkReceipt((int)$registered['count']===1&&$history['text']===$cmd['purpose']
        &&array_column($history['matches'],'applied')===[10000,10000,10000,5025,0]&&(int)$report()['paid']===35025,'one posting with frozen evidence');
    $fresh=$preview(['purpose'=>'Наряд 4','reference'=>'QA-203','amount'=>'35']);
    $payment=['purpose'=>'Наряд 4','reference'=>'QA-204','amount'=>'15'];
    $confirm($payment+['version'=>$preview($payment)['version']]);
    rejectReceipt(fn()=>$confirm(['purpose'=>'Наряд 4','reference'=>'QA-203','amount'=>'35','version'=>$fresh['version']]));
    echo "PASS explicit purpose, dates, unresolved and overlapping references, payer scope, 5 orders, partial 350.25, stale and duplicate.\n";

    query($db,"INSERT INTO trial_import_batches(lab_id,number,source,organization,as_of,file_sha256,report,author_id)
        VALUES (?,1,'manual','QA','2026-01-01','qa','{}',?)",[$lab,$uid]);
    query($db,"INSERT INTO clinic_openings(lab_id,clinic_id,batch_number,source,organization,payer_key,as_of,balance,version,snapshot,author_id,reason)
        VALUES (?,?,1,'manual','QA','QA','2026-01-01',3000,'qa','{}',?,'QA')",[$lab,$clinic,$uid]);
    query($db,"INSERT INTO clinic_opening_lines(lab_id,clinic_id,external_key,legacy_number,title,balance)
        SELECT ?::uuid,?::uuid,'ref-'||n,CASE WHEN n=1 THEN '0017' ELSE '17' END,'Test',1000 FROM generate_series(1,3) n",[$lab,$clinic]);
    $prior=['reference'=>'QA-205','amount'=>'75','purpose'=>'Долг №0017, наряд №17'];
    $old=$preview($prior);
    checkReceipt($old['purpose']['count']===2&&$old['rows'][0]['opening']&&$old['rows'][0]['amount']===1000
        &&$old['rows'][1]['number']===17&&count($old['rows'])===3,'opening and live are distinct');
    rejectReceipt(fn()=>$preview(['purpose'=>'Долг №17']+$prior));
    $confirm($prior+['version'=>$old['version']]);
    checkReceipt((int)query($db,"SELECT sum(amount) FROM clinic_opening_allocations WHERE lab_id=?",[$lab])->fetchColumn()===1000,'opening once');
    echo "PASS opening 0017 preserved separately from live 17, ambiguous old debt refused, 10.00 applied to history.\n";
} finally {
    $db->rollBack();
}
