<?php
declare(strict_types=1);
// V3 scenario Г. All identifiers are generated here. The whole scenario rolls back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','cad','parties','document-edit','operation-billing','notifications','billing','workspace','journal','work-order',
    'invoice-cancellation','invoice-corrections','reconciliation','payment-transfers','clinic-advances','receipt-allocation',
    'fittings','samples','logistics','stock','stock-lots','catalog','procurement','production','production-pause','order-costs',
    'profitability','branches','doctors','pricing','statement','trial-import'] as $name) require_once 'server/'.$name.'.php';

function verifyCutover(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function rejectCutover(callable $fn): void {
    try { $fn(); } catch (RequestError $e) {
        if ($e->getCode()===409) return;
        throw $e;
    }
    throw new RuntimeException('Unexpected acceptance of a duplicate or backdated entry');
}

$db=db();
$db->beginTransaction();
try {
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('QA переезд',true) RETURNING id")->fetchColumn();
    require_once __DIR__.'/invoice_fixture.php';
    fixtureInvoiceBank($db,$lab);
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    $u=['lab_id'=>$lab,'id'=>$uid,'role'=>'owner','clinic_id'=>null];
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA тестовая клиника') RETURNING id",[$lab])->fetchColumn();
    $scope=['clinic'=>$clinic];
    $trial=fn($action,$input)=>trialAction($db,$u,'trial-'.$action,$input);
    $input=['file'=>base64_encode(trialTemplate('csv',true)),'format'=>'csv','source'=>'ztl12','organization'=>'QA',
        'as_of'=>'2025-04-30','mapping'=>TRIAL_COLUMNS+TRIAL_EXTRA,'links'=>['clinic:K-01'=>$clinic]];
    $load=function() use($trial,$input) {
        $p=$trial('preview',$input);
        verifyCutover($p['can_save']&&$p['counts']['create']===18&&$p['counts']['link']===1&&$p['balance']===449975,'Unbalanced import');
        return $trial('confirm',$input+['version'=>$p['version']])['number'];
    };
    $batch=$load();
    $repeat=$trial('preview',$input);
    verifyCutover(!$repeat['can_save']&&$repeat['counts']['skip']===19,'Replayed import');
    $archive=fn($key)=>journalRead($db,$u,'journal-archive',['batch'=>$batch,'key'=>$key]);
    $pdf=renderDentalPdf('<h1>Пробная копия С-041</h1>');
    $file=$trial('attach',['batch'=>$batch,'document_key'=>'D-01','order_key'=>'O-01','verified'=>true,
        'file'=>['name'=>'QA.pdf','base64'=>base64_encode($pdf)],'sha256'=>hash('sha256',$pdf)]);
    $old=$archive('O-01');
    $open=$archive('O-02');
    verifyCutover(count(searchTrialOrders($db,$u,'0017'))===1&&$old['order']['number']==='0017'&&$old['order']['price']===900000
        &&array_sum(array_column($old['staff'],'booked'))===185000&&$old['files'][0]['sha256']===$file['sha256']
        &&trialFileBytes($db,$u,$file)['bytes']===$pdf,'History, statement and signed-off PDF');
    verifyCutover($open['order']['price']===840000&&$open['order']['charged']===0
        &&array_column($open['rows'],'holder')===['Участок CAD']&&in_array('T-04',array_column($open['rows'],'key'),true),'Open order');
    $cmd=$scope+['batch'=>$batch,'key'=>'K-01'];
    $start=$trial('balance-preview',$cmd);
    verifyCutover(!$start['errors']&&$start['debt']===600000&&$start['credit']===50000,'Opening for selected clinic');
    $post=$cmd+['version'=>$start['version'],'reason'=>'Учебная сверка','verified'=>true];
    $trial('balance-confirm',$post);
    rejectCutover(fn()=>$trial('balance-confirm',$post));
    $read=fn($from='2025-05-01',$to=null)=>reconciliation($db,$u,$scope+['from'=>$from,'to'=>$to??journalToday()]);
    $balance=fn()=>(int)$read()['closing'];
    $free=fn()=>(int)clinicAdvances($db,$u,$scope)['available'];
    verifyCutover($balance()===550000&&$free()===50000&&!$read()['rows'],'Opening generated revenue or cash');
    echo "Г1 OK 19 imported, 19 skipped, 0017 and 0018, payroll 1850, archived PDF, opening 6000 - 500 = 5500\n";

    // A ready order from the September shift. The four dates belong to separate events.
    $order=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,quality_checked_at) VALUES (?,?,1,'QA','QA-1','Тест','physical','normal','ready','2025-10-01',900000,'self',
        '2025-09-30 10:00+05') RETURNING *",[$lab,$clinic])->fetch();
    $id=$order['id'];
    $items=query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at)
        SELECT ?::uuid,?::uuid,'Коронка',n::text,'','A2',1,450000,'2025-09-30 10:00+05'
        FROM generate_series(11,12) n RETURNING id::text",[$lab,$id])->fetchAll(PDO::FETCH_COLUMN);
    verifyCutover($balance()===550000,'QC created an extra debt');
    journalHandoff($db,$u,['id'=>$id,'recipient'=>'Стойка','item_ids'=>$items,'handed_on'=>'2025-10-01']);
    verifyCutover($balance()===1450000,'Two crowns must be charged once at handoff');
    $cash=$scope+['amount'=>'9000','auto'=>true,'method'=>'bank','reference'=>'QA-31','received_on'=>'2025-10-31'];
    $plan=planReceipt($db,$u,$cash,false);
    verifyCutover($plan['rows'][0]['number']==='0017'&&$plan['rows'][1]['order_id']===$id
        &&array_column($plan['rows'],'amount')===[600000,300000]&&!$plan['free'],'Receipt allocation across cutover');
    $confirm=fn()=>planReceipt($db,$u,$cash+['version'=>$plan['version']],true);
    $bank=$confirm();
    verifyCutover($bank===$confirm(),'Receipt replay');
    query($db,"UPDATE clinic_advances SET created_at='2025-11-02 10:45+05' WHERE lab_id=? AND id=?",[$lab,$bank['id']]);
    $oct=['from'=>'2025-10-01','to'=>'2025-10-31'];
    $report=$read(...array_values($oct));
    $record=array_values(array_filter($report['rows'],fn($r)=>$r['day']==='2025-10-31'&&$r['author']==='QA'
        &&strtotime($r['entered_at'])===strtotime('2025-11-02 10:45+05')));
    verifyCutover((int)$report['opening']===550000&&(int)$report['charged']===900000&&(int)$report['paid']===900000
        &&(int)$report['closing']===550000&&count($record)===1,'October closing and actual posting date');
    changeFinancePeriod($db,$u,$scope+$oct+['version'=>$report['period']['version'],'reason'=>'Сверено'],false);
    rejectCutover(fn()=>planReceipt($db,$u,['reference'=>'QA-32']+$cash,false));
    $job=visibleOrder($db,$u,$id);
    $preview=readWorkspace($db,$u,'document-preview',['id'=>$id,'kind'=>'invoice']);
    verifyCutover($preview['total']===900000&&$preview['snapshot']['paid_before_issue']===300000,'Original debt counted again');
    $invoice=issueDocument($db,$job,['kind'=>'invoice','preview_hash'=>$preview['preview_hash']])['id'];
    $paper=fn()=>readWorkspace($db,$u,'document',['id'=>$invoice]);
    $sealed=hash('sha256',issuedPdfBytes($db,$paper())[1]);
    verifyCutover($balance()===550000&&(int)$paper()['applied_paid']===300000,'Invoice recharged the order');
    echo "Г2 OK 9000 received once, 6000 against 0017 and 3000 against two crowns, 6000 due on invoice, net debt 5500\n";

    addPayment($db,$u,['id'=>$invoice,'amount'=>'6500','reference'=>'QA-33','overpayment_confirmed'=>true,'expected_balance'=>600000,'invoice_revision'=>1,'confirmed_excess'=>50000]);
    verifyCutover($balance()===-100000,'Expected 500 advance plus 500 overpayment');
    registerInvoiceRefund($db,$u,['id'=>$invoice,'amount'=>'200','reference'=>'QA-34','reason'=>'Учебный возврат']);
    $cancel=invoiceCancellationPreview($db,$u,['id'=>$invoice]);
    verifyCutover($cancel['free']===30000&&$balance()===-80000,'Partial refund');
    $void=['id'=>$invoice,'version'=>$cancel['version'],'reason'=>'Учебная отмена'];
    $cancelled=cancelInvoice($db,$u,$void);
    verifyCutover($cancelled===cancelInvoice($db,$u,$void)&&$free()===80000&&$balance()===-80000
        &&$sealed===hash('sha256',issuedPdfBytes($db,$paper())[1]),'Cancellation changed money or original PDF');
    $released=query($db,'SELECT id FROM clinic_advances WHERE lab_id=? AND origin_invoice=?',[$lab,$invoice])->fetchColumn();
    moveClinicAdvance($db,$u,'advance-refund',$scope+['advance'=>$released,'amount'=>'300','reference'=>'QA-35','reason'=>'Возврат']);
    verifyCutover($free()===50000&&$balance()===-50000&&!unpaidReceiptItems($db,[$lab,$clinic]),'Residual after refund');
    $trial('rollback',['number'=>$batch]);
    verifyCutover(!searchTrialOrders($db,$u,'0017')&&trialFileBytes($db,$u,$file)['bytes']===$pdf,'Withdrawn history');
    $again=$load();
    rejectCutover(fn()=>$trial('balance-preview',['batch'=>$again]+$cmd));
    verifyCutover($free()===50000&&$balance()===-50000&&(int)$read(...array_values($oct))['closing']===550000,
        'Reimport changed closing or recreated opening balance');
    echo "Г3 OK 6500 paid, 200 returned, invoice cancelled twice, 300 returned, 500 credit after archive withdrawal and reimport\n";
} finally {
    $db->rollBack();
}
