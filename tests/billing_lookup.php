<?php
declare(strict_types=1);
// Run with PHP CLI from the application root. All test rows are rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','parties','work-order','operation-billing','notifications','journal','receipt-allocation','clinic-advances'] as $module) require_once 'server/'.$module.'.php';
require_once __DIR__.'/../server/billing.php';
require_once __DIR__.'/../server/workspace.php';
require_once __DIR__.'/../server/subscription.php';

function checkLookup(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}

$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name) VALUES ('QA поиск начислений') RETURNING id",[])->fetchColumn();
    require_once __DIR__.'/invoice_fixture.php';
    fixtureInvoiceBank($db,$lab);
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA архив') RETURNING id",[$lab])->fetchColumn();
    $user=['lab_id'=>$lab,'clinic_id'=>null,'role'=>'owner'];
    $author=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$lab])->fetchColumn();
    query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,clinic_reference,doctor,source,priority,status,due_on,total,handover_mode)
        SELECT ?::uuid,?::uuid,n,'Коронка '||n,'DL-TEST-'||n,'Бланк-'||n,CASE WHEN n%2=0 THEN 'Ким' ELSE 'Никитин' END,
            'physical','normal','delivered','2026-02-01',450000,CASE WHEN n<=206 THEN 'self' END FROM generate_series(1,412) n",[$lab,$clinic]);
    query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at)
        SELECT lab_id,id,title,'11','','A2',1,total,now() FROM orders WHERE lab_id=?",[$lab]);
    query($db,"INSERT INTO order_handoffs(lab_id,order_id,recipient,handed_on,author_id)
        SELECT lab_id,id,'QA',CASE WHEN number=1 THEN '2026-01-01'::date ELSE '2026-02-01'::date END,?::uuid
        FROM orders WHERE lab_id=? AND handover_mode='self'",[$author,$lab]);
    query($db,"INSERT INTO order_charges(lab_id,order_id,item_id,handoff_id,amount)
        SELECT i.lab_id,i.order_id,i.id,h.id,i.unit_price FROM order_items i JOIN order_handoffs h USING(lab_id,order_id) WHERE i.lab_id=?",[$lab]);
    query($db,"INSERT INTO billing_preparations(lab_id,order_id,mode,ready_on)
        SELECT lab_id,id,'monthly',CASE WHEN number=207 THEN '2026-01-01'::date ELSE '2026-02-01'::date END
        FROM orders WHERE lab_id=? AND handover_mode IS NULL",[$lab]);
    $prep=fn(array $p)=>readWorkspace($db,$user,'billing-preparations',$p+['mode'=>'handoff','page'=>1]);
    query($db,'UPDATE labs SET journal_enabled=true WHERE id=?',[$lab]);
    $start=microtime(true);
    $month=monthlyDocumentPreview($db,$user,['clinic'=>$clinic,'period'=>'2026-02','use_credit'=>'1']);
    $seconds=microtime(true)-$start;
    checkLookup(count($month['rows'])===205&&$month['invoices']===5&&$month['acts']===205,'automatic grouping');
    checkLookup($month['total']===92250000&&$month['balance']===92250000,'no duplicate handoff totals');
    $numbers=[];
    foreach ($month['papers'] as $paper) {
        if ($paper['kind']==='invoice') {
            $part=array_column($paper['snapshot']['orders'],'number');
            checkLookup(count($part)<=50,'split common invoices');
            array_push($numbers,...$part);
        }
    }
    checkLookup($numbers===range(2,206),'complete month without duplicates or January');
    printf("Monthly preview 205 orders, 205 acts, 5 invoices, 922500 RUB, %.0f ms\n",1000*$seconds);
    $deferred=array_column(array_slice($month['rows'],0,154),'id');
    $selected=monthlyDocumentPreview($db,$user,['clinic'=>$clinic,'period'=>'2026-02','with_details'=>'1','exclude'=>$deferred]);
    checkLookup($selected['invoices']===2&&$selected['acts']===51&&$selected['details']===51,'new split with exclusions');
    checkLookup($selected['total']===51*450000&&$selected['balance']===$selected['total'],'selected value');
    $kept=array_column(array_slice($month['rows'],154),'id');
    $docs=array_filter($selected['papers'],fn($paper)=>$paper['kind']==='detail');
    checkLookup(array_column($docs,'order_id')===$kept,'one breakdown per retained order across both invoices');
    checkLookup(array_sum(array_column($docs,'total'))===$selected['total'],'details and invoice totals');
    unset($selected,$docs);
    echo "PASS exclusions 154 of 205, two invoices, 51 acts, 51 matching details.\n";
    if (getenv('DENTAL_CHECK_PDF_LOAD')==='1'&&getenv('DENTAL_TEST_ORIGIN')==='https://dental.invalid'
        &&str_starts_with((string)getenv('PGHOST'),'/tmp/dental-check-')) {
        $db->exec('SAVEPOINT large_month');
        $started=microtime(true);
        $args=['clinic'=>$clinic,'period'=>'2026-02','use_credit'=>'1','preview_hash'=>$month['preview_hash'],'offset'=>0];
        $max=0;
        while ($args['offset']<count($month['papers'])) {
            $tick=microtime(true);
            $args=prepareMonthlyPdfs($db,$user+['id'=>$author],$args)+$args;
            $max=max($max,microtime(true)-$tick);
        }
        $commit=microtime(true);
        $bundle=issueMonthlySet($db,$user+['id'=>$author],$args);
        printf("Longest PDF step %.1f s. Final issue %.1f s\n",$max,microtime(true)-$commit);
        checkLookup(count($bundle['files'])===210,'complete issue across five invoices');
        printf("PASS large monthly set, 210 PDFs, %.1f s, peak PHP %.1f MiB\n",microtime(true)-$started,memory_get_peak_usage(true)/1048576);
        $db->exec('ROLLBACK TO SAVEPOINT large_month');
    }
    unset($month);
    query($db,'UPDATE labs SET journal_enabled=false WHERE id=?',[$lab]);
    $pick=fn(array $p)=>readWorkspace($db,$user,'document-orders',$p+['page'=>1]);
    $first=$prep([]);
    checkLookup((int)$first['count']===206&&count($first['rows'])===30&&$first['rows'][0]['number']===206,'handoff page 1');
    $old=$prep(['page'=>7])['rows'][25];
    checkLookup($old['number']===1&&$old['ready_on']==='2026-01-01','handoff last page');
    $id=$old['order_id'];
    checkLookup($prep(['q'=>'№ 1'])['rows'][0]['order_id']===$id,'order number');
    checkLookup($prep(['q'=>'бланк-1'])['rows'][0]['order_id']===$id,'exact reference first');
    checkLookup($pick(['target'=>$id])['rows'][0]['id']===$id,'direct preselection');
    checkLookup($pick(['q'=>'DL-test-1'])['rows'][0]['id']===$id,'case code');
    checkLookup($pick(['q'=>'%_'])['rows']===[],'literal search');
    $order=visibleOrder($db,$user,$id);
    query($db,"INSERT INTO documents(lab_id,order_id,kind,number,snapshot,total,handoff_id)
        SELECT lab_id,order_id,'act',1,'{}',450000,id FROM order_handoffs WHERE lab_id=? AND order_id=?",[$lab,$id]);
    checkLookup((int)$prep([])['count']===206,'act alone must not hide a charge');
    $preview=readWorkspace($db,$user,'document-preview',['id'=>$id,'kind'=>'invoice']);
    checkLookup($preview['total']===450000&&$preview['snapshot']['order_number']===1,'old invoice preview');
    $request=['kind'=>'invoice','preview_hash'=>$preview['preview_hash']];
    query($db,"INSERT INTO payments(lab_id,order_id,amount,reference,received_on,author_id)
        VALUES (?,?,150000,'FIRST',current_date,?)",[$lab,$id,$author]);
    try {
        issueDocument($db,$order,$request);
        throw new RuntimeException('stale preview accepted');
    } catch (RequestError $error) {
        checkLookup(str_contains($error->getMessage(),'предпросмотр'),'stale preview rejection');
    }
    $fresh=readWorkspace($db,$user,'document-preview',['id'=>$id,'kind'=>'invoice']);
    checkLookup($fresh['snapshot']['paid_before_issue']===150000&&$fresh['total']===450000,'separate payment and total');
    $request['preview_hash']=$fresh['preview_hash'];
    $invoice=issueDocument($db,$order,$request)['id'];
    query($db,"INSERT INTO payments(lab_id,document_id,amount,reference,author_id) VALUES (?,?,100000,'LATE',?)",[$lab,$invoice,$author]);
    $again=readWorkspace($db,$user,'document-preview',['id'=>$id,'kind'=>'invoice']);
    checkLookup($again['preview_hash']===$fresh['preview_hash']&&$again['snapshot']['paid_before_issue']===150000,'later payment changed original');
    checkLookup(!isset(readWorkspace($db,$user,'document-preview',['id'=>$id,'kind'=>'detail'])['snapshot']['paid_before_issue']),'detail leaked payment');
    checkLookup(issueDocument($db,$order,$request)['id']===$invoice&&$prep(['q'=>'№ 1'])['rows']===[],'invoice repeat and exclusion');
    $monthly=$prep(['mode'=>'monthly','period'=>'2026-01','doctor'=>'name:Никитин']);
    checkLookup((int)$monthly['count']===1&&count($monthly['periods'])===2&&count($monthly['doctors'])===1,'facets');
    $params=['period'=>'2026-01','clinic'=>$clinic,'orders'=>$monthly['rows'][0]['order_id']];
    $draft=periodBillingDraft($db,$user,$params);
    checkLookup($draft['snapshot']['orders'][0]['number']===207&&$draft['total']===450000,'old monthly order');
    $batch=issuePeriodDocuments($db,$user,$params+['preview_hash'=>$draft['preview_hash']]);
    checkLookup(count($batch['documents'])===3&&!$prep(['mode'=>'monthly','q'=>'№207'])['rows'],'monthly issue');
    $other=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA соседняя') RETURNING id",[$lab])->fetchColumn();
    checkLookup(!$pick(['clinic'=>$other,'target'=>$id])['rows'],'link cannot override clinic');
    query($db,"UPDATE labs SET journal_enabled=true WHERE id=?",[$lab]);
    $charges=fn($p=[])=>receivables($db,$user,$p+['clinic'=>$clinic,'from'=>'2026-01-01','to'=>'2026-02-28']);
    $last=$charges(['page'=>9]);
    checkLookup($last['count']===206&&count($last['rows'])===6&&$last['rows'][5]['number']===1&&$last['settled']===250000
        &&$last['outstanding']===206*450000-250000&&count($last['doctors'])===2,'current item statuses on page nine, totals for all');
    $nikitin=$charges(['doctor'=>'name-'.md5('Никитин')]);
    $searched=$charges(['q'=>'№ 1']);
    $details=chargeHistory($db,$user,['clinic'=>$clinic,'order'=>$id,'item_id'=>$searched['rows'][0]['item_id']]);
    checkLookup($searched['count']===1&&$details['direct'][0]['reference']==='FIRST'&&$details['direct'][0]['amount']===150000
        &&$details['share']===250000,'old order number and original payment across invoice issue');
    checkLookup($nikitin['count']===103&&$nikitin['settled']===250000&&$charges(['clinic'=>$other])['count']===0
        &&$charges(['q'=>'%_'])['count']===0,'doctor, clinic and literal search isolation');
    echo "206 charges, 9 pages, 103 works per doctor, no legacy invoice double count.\n";
    echo "OK FN11 · 206 handoffs + 206 monthly orders, page 7, exact number, literal query, scoped link, act, invoice, repeat, monthly preview and issue\n";
} finally {
    $db->rollBack();
}
checkLookup(!query($db,'SELECT 1 FROM labs WHERE id=?',[$lab])->fetchColumn(),'rollback');
echo "Rollback verified\n";
