<?php
declare(strict_types=1);
// Synthetic multi-order invoice and all related movements are rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','parties','document-edit','operation-billing','notifications','support','production-pause'] as $name)
    require_once 'server/'.$name.'.php';
foreach (['invoice-cancellation','invoice-corrections','reconciliation','payment-transfers'] as $name)
    require_once __DIR__.'/../server/'.$name.'.php';
foreach (['billing','workspace','journal','clinic-advances','receipt-allocation','work-order','doctors'] as $name)
    require_once __DIR__.'/../server/'.$name.'.php';
function checkGroup(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectGroup(callable $fn,int $code=409): void {
    try { $fn(); } catch (RequestError $e) { checkGroup($e->getCode()===$code,$e->getMessage()); return; }
    throw new RuntimeException('Unexpected acceptance');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('QA общий счёт',true) RETURNING id")->fetchColumn();
    require_once __DIR__.'/invoice_fixture.php';
    fixtureInvoiceBank($db,$lab);
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA клиника') RETURNING id",[$lab])->fetchColumn();
    $other=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Другая клиника') RETURNING id",[$lab])->fetchColumn();
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $u=['lab_id'=>$lab,'id'=>$uid,'clinic_id'=>null,'role'=>'owner'];
    $d1=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Ким') RETURNING id",[$lab,$clinic])->fetchColumn();
    $d2=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Иванова') RETURNING id",[$lab,$clinic])->fetchColumn();
    query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,clinic_reference,doctor,doctor_id,source,priority,status,due_on,total,handover_mode)
        SELECT ?::uuid,?::uuid,n,'QA','QA-'||n,'Бланк-'||n,CASE WHEN n=2 THEN 'Иванова' ELSE 'Ким' END,
            CASE WHEN n=2 THEN ?::uuid ELSE ?::uuid END,'physical','normal','delivered','2026-02-01',10000,'self'
        FROM generate_series(1,5) n",[$lab,$clinic,$d2,$d1]);
    query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at)
        SELECT lab_id,id,title,n::text,'','A2',1,5000,now() FROM orders CROSS JOIN generate_series(11,12) n WHERE lab_id=? ORDER BY number,n",[$lab]);
    query($db,"INSERT INTO order_handoffs(lab_id,order_id,recipient,handed_on,author_id)
        SELECT lab_id,id,'QA','2026-02-01',?::uuid FROM orders WHERE lab_id=?",[$uid,$lab]);
    query($db,"INSERT INTO order_charges(lab_id,order_id,item_id,handoff_id,amount)
        SELECT i.lab_id,i.order_id,i.id,h.id,i.unit_price FROM order_items i JOIN order_handoffs h USING(lab_id,order_id) WHERE i.lab_id=?",[$lab]);
    $orders=query($db,'SELECT * FROM orders WHERE lab_id=? ORDER BY number',[$lab])->fetchAll();
    $ids=array_column($orders,'id');
    $f=['clinic'=>$clinic,'period'=>'2026-02','mode'=>'handoff','orders'=>implode(',',array_reverse($ids))];
    $day=journalToday();
    $report=fn()=>reconciliation($db,$u,['clinic'=>$clinic,'from'=>'2026-01-01','to'=>$day]);
    $draft=fn($p)=>periodBillingDraft($db,$u,$p);
    $paper=fn($id)=>readWorkspace($db,$u,'document',['id'=>$id]);
    $act=issueDocument($db,$orders[1],['kind'=>'act'])['id'];
    $adminList=billingPreparations($db,$u,['mode'=>'handoff','doctor'=>$d2,'period'=>'2026-02','page'=>1]);
    checkGroup((int)$adminList['count']===1&&$adminList['rows'][0]['order_id']===$ids[1],'doctor filter with act');
    $old=$draft($f);
    rejectGroup(fn()=>$draft(['clinic'=>$other]+$f));
    rejectGroup(fn()=>$draft(['period'=>'2026-03']+$f));
    rejectGroup(fn()=>$draft(['orders'=>$ids[0].','.$ids[0]]+$f),422);
    journalPayment($db,$u,['id'=>$ids[3],'received_on'=>$day,'amount'=>'25','reference'=>'direct']);
    $items=unpaidReceiptItems($db,[$lab,$clinic],$ids[4]);
    $p=['clinic'=>$clinic,'received_on'=>$day,'method'=>'bank','amount'=>'100','reference'=>'advance','auto'=>true,
        'lines'=>[['item_id'=>$items[0]['item_id'],'amount'=>'20']]];
    $credit=planReceipt($db,$u,$p+['version'=>planReceipt($db,$u,$p,false)['version']],true);
    $offers=billingPreparations($db,$u,['mode'=>'handoff','suggest_clinic'=>$clinic,'period'=>'2026-02']);
    checkGroup((int)$offers['count']===5&&count($offers['rows'])===5,'automatic clinic/month proposal');
    $unassigned=receiveClinicAdvance($db,$u,['clinic'=>$clinic,'amount'=>'10','reference'=>'QA-advance'])['id'];
    $before=$report();
    rejectGroup(fn()=>issuePeriodDocuments($db,$u,$f+['preview_hash'=>$old['preview_hash']]));
    $fresh=$draft($f);
    checkGroup($fresh['total']===50000&&$fresh['snapshot']['paid_before_issue']===12500,'paid before issue');
    $f['use_credit']='1';
    $funded=$draft($f);
    checkGroup($funded['apply'][0]['id']===$unassigned&&$funded['snapshot']['paid_before_issue']===13500,'proposed advance');
    rejectGroup(fn()=>issuePeriodDocuments($db,$u,$f+['preview_hash'=>$fresh['preview_hash']]));
    $cmd=$f+['preview_hash'=>$funded['preview_hash'],'pay_due_on'=>'2027-01-02'];
    $issue=issuePeriodDocuments($db,$u,$cmd);
    $id=$issue['id'];
    $doc=$paper($id);
    $purposeCmd=['clinic'=>$clinic,'reference'=>'QA group reference','amount'=>'400','method'=>'bank',
        'received_on'=>$day,'purpose'=>'Оплата по счёту № '.$doc['number']];
    $purposePlan=planReceipt($db,$u,$purposeCmd,false);
    checkGroup($purposePlan['purpose']['count']===5&&$purposePlan['purpose']['assigned']===36500&&$purposePlan['free']===3500,
        'one reference covers five partially paid orders with previous advances counted only once');
    rejectGroup(fn()=>planReceipt($db,$u,['purpose'=>$purposeCmd['purpose'].', наряд № 5']+$purposeCmd,false));
    $sealed=query($db,'SELECT sha256 FROM document_pdf_files WHERE lab_id=? AND document_id=? AND revision=1',[$lab,$id])->fetchColumn();
    checkGroup($sealed&&$sealed===hash('sha256',issuedPdfBytes($db,$doc)[1]),'PDF sealed at issue before first download');
    checkGroup(array_keys($issue['documents'])===['invoice']&&count($doc['snapshot']['items'])===10&&
        count($doc['snapshot']['orders'])===5&&(int)$doc['applied_paid']===13500,'one invoice, five orders, no duplicate acts');
    checkGroup((int)clinicAdvances($db,$u,['clinic'=>$clinic])['available']===0&&count($doc['advance_moves'])===1,'advance applied once');
    checkGroup(!billingPreparations($db,$u,['mode'=>'handoff']),'exclude billed');
    checkGroup($before['charged']===$report()['charged']&&$before['closing']===$report()['closing'],'no additional charge');
    rejectGroup(fn()=>issuePeriodDocuments($db,$u,$cmd));
    rejectGroup(fn()=>issueDocument($db,$orders[2],['kind'=>'invoice']));
    $afterAct=issueDocument($db,$orders[0],['kind'=>'act'])['id'];
    $single=$paper($afterAct);
    checkGroup(!isset($single['snapshot']['period'])&&count($single['snapshot']['items'])===2,'individual act after grouping');
    checkGroup(in_array($id,array_column($paper($act)['related'],'id'),true)&&count($paper($id)['related'])===2,'related acts');
    $doctor=['role'=>'clinic','clinic_id'=>$clinic,'clinic_doctor_id'=>$d1]+$u;
    rejectGroup(fn()=>readWorkspace($db,$doctor,'document',['id'=>$id]),404);
    $visible=readWorkspace($db,$doctor,'order-documents',['id'=>$ids[0]]);
    checkGroup(array_column($visible,'id')===[$afterAct],'only individual act for doctor');
    $balances=function() use($db,$lab,$clinic) {
        $base=journalInvoiceShares(true);
        return array_map('intval',query($db,"SELECT s.due FROM ($base) s JOIN orders o ON o.id=s.order_id ORDER BY o.number",
            [$lab,$clinic])->fetchAll(PDO::FETCH_COLUMN));
    };
    checkGroup($balances()===[1000,10000,10000,7500,8000],'preserve both types of prepayments');
    $work=fn($params=[])=>readWorkspace($db,$u,'receivables',$params+['clinic'=>$clinic,'from'=>'2026-02-01','to'=>'2026-02-28']);
    $secondDoctor=$work(['doctor'=>$d2]);
    checkGroup($secondDoctor['count']===2&&$secondDoctor['settled']===0&&$secondDoctor['outstanding']===10000
        &&$secondDoctor['rows'][0]['invoice_id']===$id&&$secondDoctor['rows'][0]['pay_due_on']==='2027-01-02','filter after group shares');
    $follow=['clinic'=>$clinic,'order'=>$ids[1],'item_id'=>$secondDoctor['rows'][0]['item_id']];
    $history=fn()=>chargeHistory($db,$u,$follow);
    $plan=$follow+['version'=>$history()['version'],'expectation'=>'promised','expected_amount'=>'50',
        'expected_on'=>$day,'disputed'=>true,'note'=>'Ожидаем подтверждение'];
    rejectGroup(fn()=>chargeFollowup($db,$doctor,$plan),403);
    rejectGroup(fn()=>chargeFollowup($db,$u,['clinic'=>$other]+$plan),404);
    rejectGroup(fn()=>chargeFollowup($db,$u,['expected_amount'=>'50.01']+$plan),422);
    $untouched=$report();
    applyChange($db,['role'=>'accountant']+$u,'charge-followup',$plan);
    rejectGroup(fn()=>chargeFollowup($db,$u,$plan));
    checkGroup($work(['state'=>'disputed'])['promised']===5000&&$report()===$untouched,'promise is not cash');
    $next=['version'=>$history()['version'],'expectation'=>'transit','disputed'=>false,'note'=>'Уточнено']+$plan;
    chargeFollowup($db,$u,$next);
    $frozen=['version'=>$history()['version']]+$next;
    checkGroup($work(['state'=>'transit'])['transit']===5000&&count($history()['history'])===2,'annotated history');
    journalPayment($db,$u,['id'=>$ids[2],'received_on'=>$day,'amount'=>'10','reference'=>'after issue']);
    addPayment($db,$u,['id'=>$id,'amount'=>'40','reference'=>'untagged']);
    checkGroup($balances()===[0,7000,9000,7500,8000],'assigned and unassigned cash');
    // Narrowing the journal to one non-anchor order must not narrow the
    // allocation window of this invoice or count other positions as matching.
    $matched=journalRows($db,$u,['filter'=>'all','q'=>'бланк-2']);
    checkGroup($matched['count']===1&&$matched['rows'][0]['id']===$ids[1]&&$matched['debt']===7000
        &&$matched['rows'][0]['balance']===7000,'non-anchor search after group payment');
    $allDue=journalRows($db,$u,['filter'=>'debt']);
    checkGroup($allDue['count']===4&&$allDue['debt']===31500,'journal group debt');
    rejectGroup(fn()=>chargeFollowup($db,$u,$frozen));
    checkGroup($work(['state'=>'review'])['count']===1&&$work()['transit']===0&&$work(['doctor'=>$d2])['settled']===3000,
        'partial settlement supersedes old promise');
    chargeFollowup($db,$u,$follow+['version'=>$history()['version'],'expectation'=>'none','disputed'=>false,'note'=>'Получена часть суммы']);
    $changes=['id'=>$id,'order_id'=>$ids[2],'direction'=>'increase','amount'=>'5','reason'=>'QA'];
    $db->exec('SAVEPOINT discount_test');
    $discount=['order_id'=>$ids[4],'direction'=>'decrease','amount'=>'95']+$changes;
    rejectGroup(fn()=>issueInvoiceCorrection($db,$u,$discount));
    checkGroup($balances()===[0,7000,9000,7500,8000],'discount cannot move tagged money to a different doctor');
    $assigned=query($db,'SELECT id FROM dental_open_allocations WHERE lab_id=? AND advance_id=? AND order_id=?',
        [$lab,$credit['id'],$ids[4]])->fetchColumn();
    reverseReceipt($db,$u,['clinic'=>$clinic,'advance'=>$credit['id'],'allocation'=>$assigned,'reason'=>'QA'],'allocation-reverse');
    issueInvoiceCorrection($db,$u,$discount);
    $discounted=array_filter($work()['rows'],fn($line)=>$line['order_id']===$ids[4]);
    checkGroup(array_sum(array_column($discounted,'effective'))===500&&array_sum(array_column($discounted,'settled'))===0
        &&$work()['effective']===40500&&$work()['settled']===16500&&$work()['outstanding']===24000
        &&(int)$report()['closing']===22000&&$work(['doctor'=>$d2])['outstanding']===7000,
        'negative correction after release retains free credit, other doctor and clinic cash');
    $db->exec('ROLLBACK TO SAVEPOINT discount_test');
    issueInvoiceCorrection($db,$u,$changes);
    checkGroup($balances()===[0,7000,9500,7500,8000],'specific correction');
    $due=fn()=>array_sum(array_column(unpaidReceiptItems($db,[$lab,$clinic]),'outstanding'));
    checkGroup($due()===32000&&$due()===(int)$report()['closing']&&$due()===array_sum($balances()),'item, order, clinic agree');
    $free=['clinic'=>$clinic,'reference'=>'prepaid','amount'=>'320'];
    $adv=receiveClinicAdvance($db,$u,$free)['id'];
    $firstDoctor=$work(['doctor'=>$d1]);
    checkGroup($firstDoctor['correction']===500&&$firstDoctor['effective']===40500&&$firstDoctor['outstanding']===25000
        &&$work(['doctor'=>$d2])['outstanding']===7000&&$work()['outstanding']===32000&&(int)$report()['closing']===0,
        'unallocated clinic cash is not credited to either doctor');
    moveClinicAdvance($db,$u,'advance-allocate',['advance'=>$adv,'invoice'=>$id,'amount'=>'320']);
    checkGroup($due()===0&&array_sum($balances())===0&&(int)$report()['closing']===0,'settled');
    checkGroup($work(['state'=>'paid'])['count']===10&&$work()['settled']===50500,'fully paid once assigned');
    checkGroup($paper($id)['snapshot']['paid_before_issue']===13500,'immutable snapshot');
    $cancelPlan=fn($invoice)=>invoiceCancellationPreview($db,$u,['id'=>$invoice]);
    $command=fn($invoice)=>['id'=>$invoice,'reason'=>'QA ошибочный счёт','version'=>$cancelPlan($invoice)['version']];
    rejectGroup(fn()=>invoiceCancellationPreview($db,['role'=>'accountant']+$u,['id'=>$id]),403);
    rejectGroup(fn()=>invoiceCancellationPreview($db,['lab_id'=>$other]+$u,['id'=>$id]),404);
    $stale=$command($id);
    moveClinicAdvance($db,$u,'advance-release',['advance'=>$adv,'invoice'=>$id,'amount'=>'320','reason'=>'QA']);
    rejectGroup(fn()=>cancelInvoice($db,$u,$stale));
    $cancel=$command($id);
    rejectGroup(fn()=>cancelInvoice($db,['role'=>'administrator']+$u,$cancel),403);
    rejectGroup(fn()=>cancelInvoice($db,$u,['reason'=>' ']+$cancel),422);
    $cashBefore=$report();
    $itemsBefore=array_column(unpaidReceiptItems($db,[$lab,$clinic]),'outstanding','item_id');
    $cancelled=cancelInvoice($db,$u,$cancel);
    checkGroup($cancelled===cancelInvoice($db,$u,$cancel),'idempotent cancellation');
    rejectGroup(fn()=>cancelInvoice($db,$u,['reason'=>'Другая причина']+$cancel));
    checkGroup(count(billingPreparations($db,$u,['mode'=>'handoff']))===5&&$balances()===[],'five released');
    $after=$paper($id);
    checkGroup($after['snapshot']===$doc['snapshot']&&$after['cancelled_at']&&!$after['can_cancel']&&
        $after['cancellation']['paid']===18500&&$after['cancellation']['total']===50500,'preserve snapshot and state');
    $now=$report();
    checkGroup($cashBefore['closing']===$now['closing']&&$cashBefore['paid']===$now['paid']&&$cashBefore['charged']===$now['charged'],
        'no extra credit, revenue or debt');
    checkGroup($itemsBefore==array_column(unpaidReceiptItems($db,[$lab,$clinic]),'outstanding','item_id'),'preserved per item');
    checkGroup($work(['state'=>'unbilled'])['count']===10&&$work()['outstanding']===32000&&$work()['effective']===50500,
        'cancelled bill released with original current balances');
    checkGroup((int)clinicAdvances($db,$u,['clinic'=>$clinic])['available']===32000,'unchanged free credit');
    rejectGroup(fn()=>addPayment($db,$u,['id'=>$id,'amount'=>'1','reference'=>'void']),404);
    rejectGroup(fn()=>issueInvoiceCorrection($db,$u,$changes),404);
    rejectGroup(fn()=>registerInvoiceRefund($db,$u,['id'=>$id]),404);
    rejectGroup(fn()=>readWorkspace($db,$doctor,'document',['id'=>$id]),404);
    $register=readWorkspace($db,$u,'documents',['finance'=>'1','clinic'=>$clinic]);
    checkGroup(!$register['rows']&&(int)$register['totals']['due']===0,'inactive in finance');
    $archive=readWorkspace($db,$u,'documents',['payment'=>'cancelled']);
    checkGroup(count($archive['rows'])===1&&$archive['rows'][0]['id']===$id,'active cancellation filter');
    $f['use_credit']='0';
    $redraft=$draft($f);
    checkGroup($redraft['total']===50500&&$redraft['snapshot']['paid_before_issue']===18500,'carry adjustment and receipts');
    $second=issuePeriodDocuments($db,$u,$f+['preview_hash'=>$redraft['preview_hash']])['id'];
    checkGroup($sealed===hash('sha256',issuedPdfBytes($db,$paper($id))[1])
        &&$sealed!==hash('sha256',issuedPdfBytes($db,$paper($second))[1]),'PDF remains byte-identical after payment, cancellation and reissue');
    checkGroup($paper($second)['number']===2&&$balances()===[0,7000,9500,7500,8000],'new number and shares');
    rejectGroup(fn()=>readWorkspace($db,$doctor,'document',['id'=>$id]),404);
    cancelInvoice($db,$u,$command($second));
    checkGroup($due()===32000&&$report()['closing']===$now['closing'],'second cancel');
    $one=readWorkspace($db,$u,'document-preview',['id'=>$ids[2],'kind'=>'invoice']);
    checkGroup($one['total']===10500&&$one['snapshot']['paid_before_issue']===1000,'correction in individual reissue');
    $singleId=issueDocument($db,$orders[2],['kind'=>'invoice','preview_hash'=>$one['preview_hash']])['id'];
    addPayment($db,$u,['id'=>$singleId,'amount'=>'120','reference'=>'excess','overpayment_confirmed'=>true,'expected_balance'=>9500,'invoice_revision'=>1,'confirmed_excess'=>2500]);
    registerInvoiceRefund($db,$u,['id'=>$singleId,'amount'=>'5','reference'=>'ref','reason'=>'QA']);
    checkGroup($cancelPlan($singleId)['free']===2000,'exact overpayment after refund');
    $priorClosing=$report()['closing'];
    cancelInvoice($db,$u,$command($singleId));
    checkGroup((int)clinicAdvances($db,$u,['clinic'=>$clinic])['available']===34000&&$report()['closing']===$priorClosing,'free credit once');
    $converted=query($db,'SELECT id FROM clinic_advances WHERE lab_id=? AND origin_invoice=?',[$lab,$singleId])->fetchColumn();
    rejectGroup(fn()=>reverseReceipt($db,$u,['clinic'=>$clinic,'advance'=>$converted,'reason'=>'QA'],'receipt-void'));
    moveClinicAdvance($db,$u,'advance-refund',['clinic'=>$clinic,'advance'=>$converted,'amount'=>'20','reference'=>'return','reason'=>'QA']);
    checkGroup((int)$report()['closing']===(int)$priorClosing+2000,'actual refund from released credit');
    $job=$orders[0];
    $job['case_code']='DL-12345ABCDEF6';
    $draftJob=workOrderPreview($db,$job);
    $jobId=issueWorkOrder($db,$job,['preview_hash'=>$draftJob['preview_hash'],'instructions'=>'Версия А'])['id'];
    $first=$paper($jobId);
    $original=issuedPdfBytes($db,$first);
    $updated=$first['snapshot'];
    $updated['instructions']='Версия Б';
    saveDocumentRevision($db,$u,$first,$updated,0,null,null);
    $archived=readWorkspace($db,$u,'document',['id'=>$jobId,'version'=>'1']);
    $secondPdf=issuedPdfBytes($db,$paper($jobId));
    checkGroup($archived['archived']&&$original===issuedPdfBytes($db,$archived)
        &&str_starts_with($original[1],'%PDF-')&&$original[1]!==$secondPdf[1]&&str_contains($secondPdf[0],'-rev-2'),
        'work order revision, QR, and unchanged download of version one');
    query($db,"UPDATE document_pdf_files SET contents=decode('0000','hex') WHERE lab_id=? AND document_id=? AND revision=1",[$lab,$jobId]);
    rejectGroup(fn()=>issuedPdfBytes($db,$archived),500);
    echo "PDF OK. Invoice and work order bytes, version history and integrity check.\n";
    echo "Receivables OK. Two doctors, shared invoice, unassigned advance, dispute, expected payment, partial cash, cancellation.\n";
    echo "Cancellation OK. Stale previews rejected, five works released, mixed credits, repeated issue, history, correction and actual refund.\n";
    echo "Group OK. 5 orders, 10 charges, two doctors, prepayments, both acts, permissions, correction, advance, no second debt.\n";
} finally {
    $db->rollBack();
}
