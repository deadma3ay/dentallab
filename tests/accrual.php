<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
    'catalog','procurement','production','production-pause','billing','production-reserve','position-delivery','cad','support','parties','work-order','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import','journal-draft','invoice-cancellation','invoice-corrections','document-edit','payment-transfers'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    global $db;
    $db->exec('SAVEPOINT qa');
    try { $fn(); } catch (RequestError $e) {
        $db->exec('ROLLBACK TO SAVEPOINT qa');
        checked($e->getCode()===$status,$e->getMessage());
        return;
    }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Договор и ОТК',true) RETURNING id")->fetchColumn();
    require_once __DIR__.'/invoice_fixture.php';
    fixtureInvoiceBank($db,$lab);
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $worker=['role'=>'technician','id'=>$tech]+$owner;
    $doctor=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Врач') RETURNING id",[$lab,$clinic])->fetchColumn();
    $item=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Коронка','QA','шт.',450000) RETURNING id",[$lab])->fetchColumn();
    saveProductionTemplate($db,$owner,['id'=>$item,'steps'=>[['name'=>'Каркас','minutes'=>10,'technician_id'=>$tech]]]);
    $day=journalToday();
    $scope=['clinic'=>$clinic,'catalog_id'=>$item,'doctor_id'=>$doctor];
    $quote=fn()=>journalRate($db,$owner,$scope);
    $create=fn($q)=>applyChange($db,$owner,'journal-create',$scope+['version'=>$q['version'],'teeth'=>['11','12'],
        'shade'=>'A2','kind'=>'single','source'=>'digital','due_on'=>$day,'handover_mode'=>'self'])['id'];
    $policy=fn($basis,$revision,$confirmed=true,$who=null)=>applyChange($db,$who??$owner,'journal-accrual',[
        'clinic'=>$clinic,'basis'=>$basis,'revision'=>$revision,'confirmed'=>$confirmed]);
    saveJournalPolicy($db,$owner,['clinic'=>$clinic,'allow_partial_handoff'=>true]);
    $q0=$quote();
    checked($q0['accrual_basis']==='handoff' && $q0['accrual_revision']===0,'default');
    blocked(fn()=>$policy('ready',0,true,$worker),403);
    blocked(fn()=>$policy('ready',0,false),422);
    $policy('review',0,false);
    blocked(fn()=>$create($q0),409);
    checked((bool)$quote()['reason'],'review warning');
    blocked(fn()=>$create($quote()),409);
    $policy('ready',1);
    blocked(fn()=>$policy('handoff',1),409);
    $rule=$quote();
    $first=$create($rule);
    $second=$create($rule);
    $third=$create($rule);
    $policy('handoff',2);
    blocked(fn()=>$create($rule),409);
    $byReceipt=$create($quote());
    $read=fn($order)=>visibleOrder($db,$owner,$order);
    $card=fn($id)=>journalRows($db,$owner,['id'=>$id]);
    $report=fn()=>reconciliation($db,$owner,['clinic'=>$clinic,'from'=>$day,'to'=>$day]);
    $tasks=fn($id)=>productionTasks($db,$owner,$id);
    $source=fn($id)=>productionWrite($db,$owner,'production-source',['order_id'=>$id,'reference'=>'QA']);
    $finish=fn($id,$task)=>productionWrite($db,$owner,'production-finish',['order_id'=>$id,'id'=>$task['id'],'minutes'=>'10']);
    $qc=fn($id,$task=null)=>productionWrite($db,$owner,'production-quality',['order_id'=>$id,'checked'=>true]+
        ($task?['item_id'=>(string)$task['item_id']]:[]));
    $deliver=fn($id,$parts)=>journalHandoff($db,$owner,['id'=>$id,'recipient'=>'QA','item_ids'=>$parts,'handed_on'=>$day]);
    $preview=fn($id,$kind='invoice')=>readWorkspace($db,$owner,'document-preview',['id'=>$id,'kind'=>$kind]);
    $money=fn($id,$ref)=>journalPayment($db,$owner,['id'=>$id,'reference'=>$ref,'amount'=>'3000','received_on'=>$day]);
    $count=fn($id)=>(int)query($db,"SELECT count(*) FROM order_charges WHERE lab_id=? AND order_id=?",[$lab,$id])->fetchColumn();
    $finishAll=function($id) use ($tasks,$source,$finish,$qc) {
        $source($id);
        foreach ($tasks($id) as $t) $finish($id,$t);
        $qc($id);
    };
    checked($read($first)['accrual_basis']==='ready' && $read($first)['accrual_revision']===2 &&
        $read($byReceipt)['accrual_revision']===3,'frozen policy');
    $source($first);
    [$a,$b]=$tasks($first);
    $finish($first,$a);
    $qc($first,$a);
    $one=[(string)$a['item_id']];
    $two=[(string)$b['item_id']];
    checked(!$count($first) && !$card($first)['balance'],'no charge on partial QC');
    blocked(fn()=>$money($first,'before'),409);
    blocked(fn()=>$preview($first),409);
    $finish($first,$b);
    $close=function() use ($db,$lab,$clinic,$owner) {
        query($db,"INSERT INTO finance_period_events(lab_id,clinic_id,through_on,author_id,reason,snapshot)
            VALUES (?,?,(date_trunc('month',now() AT TIME ZONE 'Asia/Yekaterinburg')+interval '1 month - 1 day')::date,
                ?,'Контроль','{}')",[$lab,$clinic,$owner['id']]);
    };
    $db->exec('SAVEPOINT before_close');
    $close();
    blocked(fn()=>$qc($first),409);
    checked(!$count($first) && !$read($first)['quality_checked_at'],'closed month must roll back approval');
    $db->exec('ROLLBACK TO SAVEPOINT before_close');
    $qc($first);
    $posted=$card($first);
    checked($count($first)===2 && $posted['charged']===900000 && $posted['balance']===900000
        && !$posted['handed_count'] && !$posted['handed_on'] && !$posted['handoffs'] && !$posted['items'][0]['handoff_id']
        && $posted['items'][1]['outstanding']===450000,'full charge before handoff');
    $target=unpaidReceiptItems($db,[$lab,$clinic],$first)[0];
    checked(!$target['handed_on'] && $target['charged_on']===$day && $target['charge_kind']==='readiness','no false delivery date');
    blocked(fn()=>$qc($first),409);
    checked(postReadyAccrual($db,$owner,$read($first))===0,'duplicate check');
    $r=$report();
    checked((int)$r['charged']===900000 && array_column($r['rows'],'kind')===['readiness','readiness']
        && str_contains(reconciliationDescription($r['rows'][0]),'ОТК'),'ledger basis');
    blocked(fn()=>$preview($first,'act'),409);
    blocked(fn()=>issueDocument($db,$read($first),['kind'=>'invoice','with_act'=>true]),409);
    $old=$preview($first);
    checked(array_column($old['snapshot']['items'],'name')===['Коронка · 11','Коронка · 12']
        && count(array_unique(array_column($old['snapshot']['operations'],'name')))===2
        && str_contains($old['snapshot']['charge_label'],'ОТК'),'invoice positions and event label');
    $money($first,'R-1');
    $money($first,'R-1');
    blocked(fn()=>issueDocument($db,$read($first),['kind'=>'invoice','preview_hash'=>$old['preview_hash']]),409);
    $fresh=$preview($first);
    checked($fresh['snapshot']['paid_before_issue']===300000 && $fresh['snapshot']['accrual_revision']===2,'cash before billing');
    $invoice=issueDocument($db,$read($first),['kind'=>'invoice','preview_hash'=>$fresh['preview_hash']])['id'];
    $pdf=fn()=>query($db,'SELECT sha256 FROM document_pdf_files WHERE lab_id=? AND document_id=? AND revision=1',[$lab,$invoice])->fetchColumn();
    $hash=$pdf();
    checked($hash && $card($first)['balance']===600000,'invoice and amount');
    $db->exec('SAVEPOINT before_rework');
    $close();
    $stamp=$posted['items'][0]['quality_checked_at'];
    $repeat=productionWrite($db,$owner,'production-rework',['order_id'=>$first,'item_id'=>$one[0],
        'review_task'=>$a['id'],'step_id'=>$a['id'],'reason'=>'Повторная проверка','minutes'=>5,'checked_at'=>$stamp]);
    $finish($first,['id'=>$repeat['id']]);
    productionWrite($db,$owner,'production-quality',['order_id'=>$first,'checked'=>true,'review_tasks'=>[$one[0]=>$repeat['id']]]);
    checked($count($first)===2 && $card($first)['balance']===600000 && $pdf()===$hash,'repeat QC in closed period');
    checked($deliver($first,$one)['charged']===0,'physical handoff cannot reopen a closed period');
    $db->exec('ROLLBACK TO SAVEPOINT before_rework');
    $partial=$deliver($first,$one);
    checked(!$partial['complete'] && !$partial['charged'] && $preview($first,'act')['total']===450000,'partial act only');
    $partialTargets=unpaidReceiptItems($db,[$lab,$clinic],$first);
    checked(count(array_filter(array_column($partialTargets,'handed_on')))===1,'exactly one handed item');
    issueDocument($db,$read($first),['kind'=>'act','handoff_id'=>$partial['handoff_id']]);
    blocked(fn()=>cancelJournalRemainder($db,$owner,['id'=>$first,'item_ids'=>$two,'reason'=>'QA']),409);
    blocked(fn()=>$deliver($first,$one),409);
    checked($deliver($first,$two)['complete'] && $count($first)===2 && $card($first)['balance']===600000
        && $pdf()===$hash && (int)$report()['charged']===900000,'payments and PDF unaffected by delivery');
    $source($second);
    [$a,$b]=$tasks($second);
    $finish($second,$a);
    $qc($second,$a);
    $early=$deliver($second,[(string)$a['item_id']]);
    checked(!$early['charged']&&!$count($second)&&$preview($second,'act')['total']===450000,'custody before final QC');
    $finish($second,$b);
    $qc($second);
    checked($count($second)===2 && $card($second)['handed_count']===1,'QC with one already delivered');
    $finishAll($third);
    $finishAll($byReceipt);
    checked(!$count($byReceipt),'handoff policy after rule change');
    $deliver($byReceipt,array_map('strval',array_column($tasks($byReceipt),'item_id')));
    $month=['clinic'=>$clinic,'mode'=>'handoff','period'=>substr($day,0,7)];
    $offer=billingPreparations($db,$owner,$month+['suggest_clinic'=>$clinic,'basis'=>'ready']);
    checked($offer['count']===2,'compatible contracts');
    blocked(fn()=>periodBillingDraft($db,$owner,$month+['orders'=>$byReceipt.','.$third]),409);
    $f=$month+['orders'=>$second.','.$third];
    $group=periodBillingDraft($db,$owner,$f);
    checked($group['total']===1800000,'period before final delivery');
    issuePeriodDocuments($db,$owner,$f+['preview_hash'=>$group['preview_hash']]);
    $deliver($second,[(string)$b['item_id']]);
    $deliver($third,array_map('strval',array_column($tasks($third),'item_id')));
    $r=$report();
    checked((int)$r['charged']===3600000 && (int)$r['closing']===3300000 && (int)$r['paid']===300000,'closing balance');
    $policy('ready',3);
    $rest=$create($quote());
    $source($rest);
    [$a,$b]=$tasks($rest);
    $finish($rest,$a);
    $qc($rest,$a);
    $deliver($rest,[(string)$a['item_id']]);
    cancelJournalRemainder($db,$owner,['id'=>$rest,'item_ids'=>[(string)$b['item_id']],'reason'=>'Отмена второй коронки']);
    checked($count($rest)===1 && $card($rest)['balance']===450000 && $read($rest)['total']===450000,'reduced full set');
    $raw=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total)
        VALUES (?,?,100,'Входящая заявка','','Врач','digital','normal','new',current_date,450000) RETURNING id",[$lab,$clinic])->fetchColumn();
    query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price)
        VALUES (?,?,?,'Коронка','11','','A2',1,450000)",[$lab,$raw,$item]);
    $accept=fn($v,$mode)=>applyChange($db,$owner,'status',['id'=>$raw,'status'=>'accepted','intake_version'=>$v,'handover_mode'=>$mode]);
    $oldIntake=$card($raw)['intake']['version'];
    blocked(fn()=>$accept($oldIntake,''),422);
    $policy('review',4);
    blocked(fn()=>$accept($oldIntake,'self'),409);
    blocked(fn()=>$accept($card($raw)['intake']['version'],'self'),409);
    $policy('ready',5);
    $accept($card($raw)['intake']['version'],'self');
    $finishAll($raw);
    checked($count($raw)===1 && $read($raw)['accrual_revision']===6 && $card($raw)['balance']===450000,'portal policy');
    $prior=$report();
    $claim=warrantyReport($db,$owner,['order'=>$first,'reason'=>'QA','items'=>[['item_id'=>$one[0],'quantity'=>1]]]);
    $child=warrantyDecision($db,$owner,['id'=>$claim['id'],'decision'=>'approved','responsibility'=>'lab',
        'due_on'=>$day,'source'=>'digital','handover_mode'=>'self'])['order_id'];
    $finishAll($child);
    checked($card($child)['charged']===null && !$count($child),'no charge before warranty delivery');
    $deliver($child,[(string)$tasks($child)[0]['item_id']]);
    $free=$card($child);
    checked($free['status']==='delivered' && $free['handed_count']===1 && $free['charged']===0 && $free['balance']===0
        && $free['first_charged_on']===null && !$count($child),'warranty handoff shows zero without a financial event');
    checked($report()['charged']===$prior['charged'] && $report()['closing']===$prior['closing']
        && $card($first)['balance']===600000 && $pdf()===$hash,'warranty leaves original debt, PDF and totals intact');
    echo "Warranty OK: issued free replacement, no charge, unchanged balance and original invoice.\n";
    echo "Also OK: closed period, rework and delivery, reduced set and intake after contract review.\n";
    echo "Accrual OK: 4 orders, 3 on QC and 1 on receipt, 36000 charged, 3000 paid, two partial acts, one period bill, frozen rule and PDF.\n";
} finally { $db->rollBack(); }
