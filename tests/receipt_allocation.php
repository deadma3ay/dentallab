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
    $lab=query($db,"INSERT INTO labs(name) VALUES ('QA платёж') RETURNING id",[])->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA клиника') RETURNING id",[$lab])->fetchColumn();
    $other=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA другая') RETURNING id",[$lab])->fetchColumn();
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $user=['lab_id'=>$lab,'id'=>$uid,'clinic_id'=>null,'role'=>'owner'];
    $book=['role'=>'accountant']+$user;
    query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,clinic_reference,doctor,source,priority,status,due_on,total,handover_mode)
        SELECT ?::uuid,?::uuid,n,'QA','QA-'||n,'Бланк-'||n,'Тест','physical','normal','delivered','2026-02-01',10000,'self'
        FROM generate_series(1,5) n",[$lab,$clinic]);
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
    $before=$rows();
    checkReceipt(count($before)===10&&array_column($before,'number')===[3,3,4,4,5,5,2,2,1,1],'due / order / item');
    $line=['item_id'=>$before[9]['item_id'],'amount'=>'10'];
    $cmd=$q+['received_on'=>$day,'amount'=>'365.12','method'=>'bank','note'=>'QA','reference'=>'QA-101','auto'=>true,'lines'=>[$line]];
    $preview=fn($data)=>planReceipt($db,$book,$data,false);
    $save=fn($data)=>planReceipt($db,$book,$data,true);
    rejectReceipt(fn()=>planReceipt($db,['role'=>'administrator']+$user,$cmd,false),403);
    rejectReceipt(fn()=>$preview(['clinic'=>$other]+$cmd));
    rejectReceipt(fn()=>$preview(['amount'=>'9']+$cmd));
    rejectReceipt(fn()=>$preview(['lines'=>[['amount'=>'51']+$line]]+$cmd));
    rejectReceipt(fn()=>$preview(['lines'=>[$line,$line]]+$cmd),422);
    // A payment for a second item must invalidate a first-item partial plan,
    // even if its own outstanding amount and allocation are unchanged.
    $db->exec('SAVEPOINT one_order');
    $one=['order'=>$last['id'],'expected_balance'=>10000,'reference'=>'QA-inline','amount'=>'10.12','lines'=>[]]+$cmd;
    $small=$preview($one);
    checkReceipt(count($small['rows'])===1&&$small['free']===0&&$small['amount']===1012,'partial order preview');
    $otherWork=['reference'=>'QA-other','lines'=>[['item_id'=>$before[5]['item_id'],'amount'=>'10.12']]]+$one;
    $otherPost=['version'=>$preview($otherWork)['version']]+$otherWork;
    $otherSave=$save($otherPost);
    checkReceipt($save($otherPost)===$otherSave,'same reference replay after balance changed');
    rejectReceipt(fn()=>$preview($one));
    rejectReceipt(fn()=>$save(['version'=>$small['version']]+$one));
    $updated=$preview(['expected_balance'=>8988]+$one);
    rejectReceipt(fn()=>$save(['expected_balance'=>8988,'version'=>$small['version']]+$one));
    checkReceipt($updated['rows']===$small['rows']&&(int)$report()['paid']===1012,'unchanged first item, lower order balance');
    $db->exec('ROLLBACK TO SAVEPOINT one_order');
    echo "PASS another item paid, stale order rejected on preview and confirm, identical retry credited once.\n";
    $plan=$preview($cmd);
    checkReceipt($plan['rows'][0]['explicit']&&$plan['rows'][0]['number']===1&&$plan['free']===0,'explicit first');
    checkReceipt(count(array_unique(array_column($plan['rows'],'number')))===5&&$credit()===0&&(int)$report()['paid']===0,'preview only');
    $confirm=['version'=>$plan['version']]+$cmd;
    rejectReceipt(fn()=>$save(['amount'=>'364']+$confirm));
    $result=$save($confirm);
    $id=$result['id'];
    checkReceipt($save($confirm)===$result,'retry with new key');
    rejectReceipt(fn()=>$save(['amount'=>'364']+$confirm));
    rejectReceipt(fn()=>addPayment($db,$user,['id'=>$a,'amount'=>'1','reference'=>'qa-101']));
    rejectReceipt(fn()=>receiveClinicAdvance($db,$user,$cmd));
    rejectReceipt(fn()=>journalPayment($db,$user,['id'=>$last['id'],'amount'=>'1','reference'=>'other','received_on'=>$day]));
    checkReceipt((int)transferableInvoice($db,$user,$a)['balance']===9000&&(int)transferableInvoice($db,$user,$b)['balance']===4488,'posted credit');
    $snapshot=documentDraftSnapshot($db,$last,'invoice');
    checkReceipt($snapshot['paid_before_issue']===10000,'payment before issue');
    $after=$report();
    checkReceipt((int)$after['paid']===36512&&(int)$after['closing']===13488&&count($rows())===3,'single receipt and free balance');
    $history=advanceMoves($db,$user,$q+['id'=>$id]);
    $reverse=$q+['advance'=>$id,'reason'=>'QA ошибка'];
    rejectReceipt(fn()=>reverseReceipt($db,$user,$reverse,'receipt-void'));
    $movement=$reverse+['allocation'=>$history[0]['id']];
    rejectReceipt(fn()=>reverseReceipt($db,$book,$movement,'allocation-reverse'),403);
    foreach ($history as $m) {
        $move=$reverse+['allocation'=>$m['id']];
        reverseReceipt($db,$user,$move,'allocation-reverse');
        reverseReceipt($db,$user,$move,'allocation-reverse');
    }
    checkReceipt($credit()===36512&&$rows()===$before&&$report()['closing']===$after['closing'],'release all');
    $existing=$q+['advance'=>$id,'lines'=>[$line]];
    $again=$preview($existing);
    checkReceipt($again['free']===35512,'keep remainder');
    $save($existing+['version'=>$again['version']]);
    rejectReceipt(fn()=>$save($existing+['version'=>$again['version']]));
    $open=array_values(array_filter(advanceMoves($db,$user,$q+['id'=>$id]),fn($m)=>!$m['reversed_at']));
    reverseReceipt($db,$user,$reverse+['allocation'=>$open[0]['id']],'allocation-reverse');
    reverseReceipt($db,$user,$reverse,'receipt-void');
    checkReceipt($credit()===0&&(int)$report()['paid']===0&&(int)$report()['closing']===50000,'void once');
    $pay=['amount'=>'510.01','reference'=>'QA-102','lines'=>[]]+$cmd;
    $full=$preview($pay);
    checkReceipt($full['free']===1001&&count($full['rows'])===10,'excess credit');
    $fullId=$save($pay+['version'=>$full['version']])['id'];
    $refund=$q+['advance'=>$fullId,'reference'=>'return-101','amount'=>'10.01','reason'=>'QA возврат'];
    rejectReceipt(fn()=>moveClinicAdvance($db,$user,'advance-refund',['amount'=>'10.02']+$refund));
    moveClinicAdvance($db,$user,'advance-refund',$refund);
    checkReceipt(!$rows()&&$credit()===0&&(int)$report()['closing']===0,'refund only free');
    query($db,"INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id)
        SELECT ?::uuid,?::uuid,100,'Bulk-'||n,?::uuid FROM generate_series(1,501) n",[$lab,$clinic,$uid]);
    $period=$q+['from'=>'2026-01-01','to'=>$day];
    $page=reconciliation($db,$book,$period+['page'=>11]);
    $all=reconciliation($db,$book,$period,true);
    checkReceipt((int)$all['count']===count($all['rows'])&&$page['closing']===$all['closing']&&
        $page['rows']===array_slice($all['rows'],500,50)&&(int)$page['closing']===-50100,'pagination totals and PDF scope');
    echo "FN01 OK. 5 orders, 10 items, receipt retry, stale preview, overpayment, reversal, refund, full report.\n";
} finally {
    $db->rollBack();
}
