<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli'||getenv('DENTAL_TEST_ORIGIN')!=='https://dental.invalid'
    ||!str_starts_with((string)getenv('PGHOST'),'/tmp/dental-check-')||getcwd()!==dirname(getenv('PGHOST'))) exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots','stock-audit',
    'catalog','procurement','production','production-pause','billing','production-reserve','position-delivery','cad','support','parties','work-order','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    try { $fn(); } catch (RequestError $e) { checked($e->getCode()===$status,$e->getMessage()); return; }
    throw new RuntimeException('Request accepted');
}
// The disposable lab never invokes the worker or any transport.
$config='server/private/procurement-mail.ini';
$handle=fopen($config,'x');
checked((bool)$handle,'A sender already exists');
fwrite($handle,"enabled=true\nfrom=qa@example.test\n");
fclose($handle);
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест переноса',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $purchaser=['role'=>'purchaser','id'=>$newUser('purchaser')]+$owner;
    $store=['role'=>'storekeeper','id'=>$newUser('storekeeper')]+$owner;
    query($db,"UPDATE labs SET legal_name='Лаборатория пример',inn='1234567890',kpp='123456789',
        address='Тестовая, 12',delivery_address='Учебная, 1',email='lab@example.test' WHERE id=?",[$lab]);
    $supplier=procurementWrite($db,$owner,'supplier',['name'=>'QA','email'=>'supplier@example.test'])['id'];
    $policy=fn($enabled=true,$budget='400')=>procurementWrite($db,$owner,'supplier-auto',
        ['id'=>$supplier,'auto_email'=>$enabled,'auto_budget'=>$budget]);
    $policy();
    $mid=stockWrite($db,$owner,'material',['name'=>'Диски','sku'=>'LAB','unit'=>'шт.','minimum'=>'2','target'=>'4'])['id'];
    $link=fn($data=[])=>procurementWrite($db,$owner,'supplier-material',$data+['supplier_id'=>$supplier,'material_id'=>$mid,
        'preferred'=>true,'supplier_sku'=>'SUP-12','unit_price'=>'100','auto_limit'=>'4']);
    $link();
    $auto=fn()=>preparePurchase($db,$lab,$supplier,true);
    $batch=$auto();
    checked($batch&&$auto()===null,'Expected one automatic batch');
    $get=fn()=>procurementRead($db,$purchaser,'purchase-batch',['id'=>$batch]);
    $view=fn($actor)=>procurementRead($db,$actor,'purchase-workspace',[]);
    $mail=fn()=>query($db,'SELECT * FROM purchase_mail WHERE lab_id=? AND batch_id=?',[$lab,$batch])->fetch();
    $claim=fn()=>claimPurchaseMail($db,$mail());
    $queue=fn($attempt)=>procurementWrite($db,$purchaser,'purchase-mail-queue',['id'=>$batch,'mail_attempt'=>$attempt]);
    $check=fn($attempt,$sent)=>procurementWrite($db,$owner,'purchase-mail-reconcile',
        ['id'=>$batch,'mail_attempt'=>$attempt,'sent'=>$sent]);
    $notices=fn($actor,$type)=>count(array_filter(readNotifications($db,$actor,[])['rows'],fn($n)=>$n['type']===$type));
    $aging=function() use($db,$batch) {
        query($db,"UPDATE purchase_mail SET handled_at=now()-interval '16 minutes' WHERE batch_id=?",[$batch]);
        query($db,"UPDATE notifications SET deliver_at=now()-interval '1 minute' WHERE reference_id=? AND type='purchase_mail_unknown'",[$batch]);
    };
    $original=$mail();
    $row=$get();
    checked($row['mail_state']==='queued'&&$row['mail_attempt']===1&&$original['body']===$row['message'],'Queue and preview');
    foreach (['Лаборатория пример','1234567890','123456789','Тестовая, 12','Учебная, 1','lab@example.test','SUP-12'] as $field)
        checked(str_contains($original['body'],$field),'Missing buyer detail or SKU');
    blocked(fn()=>$queue(1),409);
    blocked(fn()=>procurementWrite($db,$store,'purchase-mail-queue',['id'=>$batch,'mail_attempt'=>1]),403);
    blocked(fn()=>procurementRead($db,$store,'purchase-batch',['id'=>$batch]),404);
    $other=query($db,"INSERT INTO labs(name) VALUES ('Вторая') RETURNING id")->fetchColumn();
    $foreign=['lab_id'=>$other]+$owner;
    blocked(fn()=>procurementRead($db,$foreign,'purchase-batch',['id'=>$batch]),404);
    checked(!$view($foreign)['mail_issues'],'Foreign lab');
    $policy(false);
    checked(!$claim()&&str_contains($get()['mail_error'],'отключил')&&$mail()['state']==='failed','Stopped by owner');
    checked(count($view($owner)['mail_issues'])===1&&!$view($store)['mail_issues'],'Issue roles');
    checked($notices($purchaser,'purchase_mail_failed')===1&&$notices($owner,'purchase_mail_failed')===1,'Failure audience');
    blocked(fn()=>$queue(1),409);
    $policy();
    $queue(1);
    checked(!$notices($purchaser,'purchase_mail_failed'),'No obsolete alert');
    $policy(true,'399.99');
    checked(!$claim()&&str_contains($get()['mail_error'],'дневной'),'Daily budget');
    $policy();
    $queue(2);
    $link(['auto_limit'=>'3']);
    checked(!$claim()&&str_contains($get()['mail_error'],'количества'),'Quantity limit');
    $link();
    $queue(3);
    $link(['unit_price'=>'99']);
    checked(!$claim()&&str_contains($get()['mail_error'],'цена'),'Repriced');
    $link();
    $queue(4);
    query($db,"UPDATE suppliers SET email='other@example.test' WHERE lab_id=?",[$lab]);
    checked(!$claim()&&str_contains($get()['mail_error'],'получателя'),'Recipient changed');
    query($db,"UPDATE suppliers SET email='supplier@example.test' WHERE lab_id=?",[$lab]);
    $queue(5);
    query($db,"UPDATE labs SET address='Другая, 1' WHERE id=?",[$lab]);
    checked(!$claim()&&str_contains($get()['mail_error'],'Реквизиты')&&$get()['message']===$original['body'],'Buyer change');
    query($db,"UPDATE labs SET address='Тестовая, 12' WHERE id=?",[$lab]);
    $queue(6);
    $link(['pack_quantity'=>'2']);
    checked(!$claim()&&str_contains($get()['mail_error'],'фасовка'),'Pack changed');
    $link(['pack_quantity'=>'']);
    $queue(7);
    echo "PASS snapshot and supplier SKU, roles, owner permission, amount, quantity, price, recipient, buyer and packaging\n";
    $first=$claim();
    checked($first&&$first['attempt']===8&&!$claim(),'Only one claim');
    checked(!$notices($owner,'purchase_mail_unknown'),'Early alert');
    blocked(fn()=>$check(8,true),409);
    blocked(fn()=>$queue(8),409);
    blocked(fn()=>procurementWrite($db,$owner,'purchase-cancel',['id'=>$batch]),409);
    blocked(fn()=>procurementWrite($db,$owner,'purchase-sent',['id'=>$batch,'mail_attempt'=>8]),409);
    $aging();
    checked($notices($purchaser,'purchase_mail_unknown')===1&&$get()['mail_reconcile_ready'],'Unknown result');
    checked($view($owner)['mail_issues'][0]['state']==='sending','Visible issue');
    $check(8,false);
    checked(!$notices($purchaser,'purchase_mail_unknown'),'Resolved');
    $queue(8);
    $next=$claim();
    checked($next&&!finishPurchaseMail($db,$first,true)&&$mail()['state']==='sending','Old callback');
    checked(finishPurchaseMail($db,$next,false)&&$mail()['state']==='failed','Rejected by transport');
    blocked(fn()=>$queue(8),409);
    $queue(9);
    $last=$claim();
    $aging();
    blocked(fn()=>$check(8,true),409);
    $check(10,true);
    checked(!finishPurchaseMail($db,$last,false)&&!$claim()&&$get()['status']==='sent','Never requeue a confirmed handoff');
    checked(!$view($purchaser)['mail_issues']&&$get()['mail_history'][0]['kind']==='confirmed','Resolution history');
    checked($get()['mail_history'][0]['actor']==='QA'&&$mail()['body']===$original['body'],'Stable request and actor');
    query($db,"UPDATE purchase_batches SET created_at=now()-interval '1 day' WHERE id=?",[$batch]);
    checked(purchaseDailyCommitted($db,$lab,$supplier)===40000,'Delayed dispatch uses current daily budget');
    echo "PASS unknown delivery, reconciliation, old attempt, delayed completion, retry, immutable letter and midnight budget\n";
    $policy(true,'800');
    $otherMaterial=stockWrite($db,$owner,'material',['name'=>'Порошок','sku'=>'P','unit'=>'г','minimum'=>'2','target'=>'4'])['id'];
    $link(['material_id'=>$otherMaterial,'supplier_sku'=>'POWDER']);
    $second=$auto();
    checked((bool)$second,'New sheet');
    stockWrite($db,$owner,'stock-receipt',['material'=>$otherMaterial,'quantity'=>'1','unit_cost'=>'100','note'=>'Допоставка']);
    $candidate=query($db,'SELECT * FROM purchase_mail WHERE batch_id=?',[$second])->fetch();
    checked(!claimPurchaseMail($db,$candidate),'Demand shrink');
    $blocked=procurementBatch($db,$lab,$second);
    checked(str_contains($blocked['mail_error'],'снизилась'),'Explain stale request');
    $cancel=['id'=>$second,'mail_attempt'=>1,'return_to_drafts'=>true,'mail_state'=>'failed'];
    blocked(fn()=>procurementWrite($db,$purchaser,'purchase-cancel',['mail_state'=>'queued']+$cancel),409);
    procurementWrite($db,$purchaser,'purchase-cancel',$cancel);
    checked(procurementBatch($db,$lab,$second)['status']==='canceled','Canceled safely');
    checked((int)query($db,"SELECT quantity FROM purchase_orders WHERE material_id=? AND status='draft'",[$otherMaterial])->fetchColumn()===3000,'Recalculated');
    $manual=preparePurchase($db,$lab,$supplier);
    $policy(false);
    procurementWrite($db,$purchaser,'purchase-mail-queue',['id'=>$manual]);
    $m=query($db,'SELECT * FROM purchase_mail WHERE batch_id=?',[$manual])->fetch();
    $ok=claimPurchaseMail($db,$m);
    checked($ok&&finishPurchaseMail($db,$ok,true)&&!finishPurchaseMail($db,$ok,true),'Manual separate from automatic');
    checked(procurementBatch($db,$lab,$manual)['status']==='sent','One confirmed manual request');
    echo "PASS arrival before dispatch, held 4 g, new draft 3 g, manual approval and no duplicate. No mail sent.\n";
} finally {
    $db->rollBack();
    unlink($config);
}
