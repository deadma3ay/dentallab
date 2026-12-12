<?php
declare(strict_types=1);
// Run from the application root. The fixture and all movements are rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','notifications'] as $name) require_once 'server/'.$name.'.php';
foreach (['payment-transfers','workspace','reconciliation'] as $name) require_once __DIR__.'/../server/'.$name.'.php';
function verifyMovement(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectMovement(callable $fn,int $code): void {
    try { $fn(); } catch (RequestError $e) { verifyMovement($e->getCode()===$code,$e->getMessage()); return; }
    throw new RuntimeException('Unexpected acceptance');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name) VALUES ('QA сторно') RETURNING id",[])->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA клиника') RETURNING id",[$lab])->fetchColumn();
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $user=['lab_id'=>$lab,'id'=>$uid,'clinic_id'=>null,'role'=>'owner'];
    query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,clinic_reference,doctor,source,priority,status,due_on,total)
        SELECT ?::uuid,?::uuid,n,'QA','QA-'||n,'Бланк-'||n,'Тест','physical','normal','delivered','2026-02-01',10000
        FROM generate_series(1,3) n",[$lab,$clinic]);
    query($db,"INSERT INTO documents(lab_id,order_id,number,kind,snapshot,total)
        SELECT lab_id,id,number,'invoice','{}',total FROM orders WHERE lab_id=?",[$lab]);
    [$a,$b,$c]=query($db,"SELECT id FROM documents WHERE lab_id=? ORDER BY number",[$lab])->fetchAll(PDO::FETCH_COLUMN);
    query($db,"INSERT INTO payments(lab_id,document_id,amount,reference,author_id) VALUES (?,?,16000,'QA',?)",[$lab,$a,$uid]);
    $day=(new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
    $report=fn()=>reconciliation($db,$user,['clinic'=>$clinic,'from'=>$day,'to'=>$day]);
    $balances=fn()=>array_map(fn($id)=>(int)transferableInvoice($db,$user,$id)['balance'],[$a,$b,$c]);
    $initial=$balances();
    $start=$report();
    verifyMovement($initial===[-6000,10000,10000]&&(int)$start['closing']===14000,'initial balances');
    $first=transferInvoicePayment($db,$user,['id'=>$a,'target_id'=>$b,'amount'=>'60','reason'=>'QA']);
    verifyMovement($balances()===[0,4000,10000],'transfer');
    $reverse=['id'=>$b,'transfer'=>$first['id'],'reason'=>'Ошибочный счёт'];
    rejectMovement(fn()=>reverseInvoiceTransfer($db,['role'=>'accountant']+$user,$reverse),403);
    rejectMovement(fn()=>reverseInvoiceTransfer($db,$user,['id'=>$c]+$reverse),404);
    rejectMovement(fn()=>reverseInvoiceTransfer($db,['lab_id'=>$clinic]+$user,$reverse),404);
    // A later decrease allowed part of the transfer to move again.
    query($db,'UPDATE documents SET total=4000 WHERE id=?',[$b]);
    $next=transferInvoicePayment($db,$user,['id'=>$b,'target_id'=>$c,'amount'=>'20','reason'=>'QA 2']);
    rejectMovement(fn()=>reverseInvoiceTransfer($db,$user,$reverse),409);
    reverseInvoiceTransfer($db,$user,['transfer'=>$next['id']]+$reverse);
    query($db,'UPDATE documents SET total=10000 WHERE id=?',[$b]);
    $back=reverseInvoiceTransfer($db,$user,$reverse);
    verifyMovement($back===reverseInvoiceTransfer($db,$user,['id'=>$a]+$reverse),'repeat from opposite side');
    rejectMovement(fn()=>reverseInvoiceTransfer($db,$user,['reason'=>'Другое']+$reverse),409);
    rejectMovement(fn()=>reverseInvoiceTransfer($db,$user,['transfer'=>$back['id']]+$reverse),409);
    $history=invoicePaymentTransfers($db,$lab,$a);
    verifyMovement(count($history)===2&&$history[0]['reversal_of']===$first['id']&&$history[1]['reversed_by']===$back['id'],'link');
    $end=$report();
    verifyMovement($balances()===$initial&&$end['closing']===$start['closing']&&$end['paid']===$start['paid'],'restored');
    verifyMovement(count(array_filter($end['rows'],fn($r)=>$r['kind']==='transfer_reversal'))===2,'audit trail');
    echo "FN02 OK. Both invoices restored, reversal chain and duplicate checks passed, closing unchanged.\n";
} finally {
    $db->rollBack();
}
