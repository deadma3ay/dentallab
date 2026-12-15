<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
require_once 'server/photos.php';
foreach (['core','staff','operation-billing','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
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
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Приём оплат',true) RETURNING id")->fetchColumn();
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
    $policy=fn($basis,$revision,$confirmed=true,$who=null)=>applyChange($db,$who??$owner,'journal-accrual',[
        'clinic'=>$clinic,'basis'=>$basis,'revision'=>$revision,'confirmed'=>$confirmed]);
    saveJournalPolicy($db,$owner,['clinic'=>$clinic,'allow_partial_handoff'=>true]);
    $read=fn($order)=>visibleOrder($db,$owner,$order);
    $card=fn($id)=>journalRows($db,$owner,['id'=>$id]);
    $report=fn()=>reconciliation($db,$owner,['clinic'=>$clinic,'from'=>$day,'to'=>$day]);
    $tasks=fn($id)=>productionTasks($db,$owner,$id);
    $source=fn($id)=>productionWrite($db,$owner,'production-source',['order_id'=>$id,'reference'=>'QA']);
    $finish=fn($id,$task)=>productionWrite($db,$owner,'production-finish',['order_id'=>$id,'id'=>$task['id'],'minutes'=>'10']);
    $qc=fn($id,$task=null)=>productionWrite($db,$owner,'production-quality',['order_id'=>$id,'checked'=>true]+
        ($task?['item_id'=>(string)$task['item_id']]:[]));
    $deliver=fn($id,$parts)=>journalHandoff($db,$owner,['id'=>$id,'recipient'=>'QA','item_ids'=>$parts,'handed_on'=>$day]);
    $finishAll=function($id) use ($tasks,$source,$finish,$qc) {
        $source($id);
        foreach ($tasks($id) as $t) $finish($id,$t);
        $qc($id);
    };
    $admin=['role'=>'administrator','id'=>$newUser('administrator')]+$owner;
    $line=fn($tooth)=>['catalog_id'=>$item,'version'=>$quote()['version'],'teeth'=>[$tooth],'kind'=>'single','shade'=>'A2','source'=>'digital'];
    $new=fn($works,$who=null)=>applyChange($db,$who??$owner,'journal-create',[
        'clinic'=>$clinic,'doctor_id'=>$doctor,'works'=>$works,'handover_mode'=>'self','due_on'=>$day])['id'];
    $access=fn($enabled,$revision,$member=null,$who=null)=>applyChange($db,$who??$owner,'staff-receipt-access',
        ['id'=>$member??$admin['id'],'enabled'=>$enabled,'revision'=>$revision]);
    $view=fn($id)=>journalRows($db,$admin,['id'=>$id]);
    $order=$new([$line('11'),$line('12')]);
    $finishAll($order);
    [$first,$second]=array_column($card($order)['items'],'id');
    $deliver($order,[$first]);
    $input=['clinic'=>$clinic,'order'=>$order,'amount'=>'1500','method'=>'cash','reference'=>'R1','auto'=>true,
        'received_on'=>$day,'receipt_revision'=>1];
    $plan=fn($req)=>applyChange($db,$admin,'receipt-plan',$req);
    $pay=fn($req)=>applyChange($db,$admin,'receipt-confirm',$req);
    $ordinary=function($who,$id,$status='all') use ($db) {
        $list=readWorkspace($db,$who,'orders',['status'=>$status]);
        if ($who['role']==='administrator') checked(!isset($list['debt']),'No office debt total');
        return array_column($list['rows'],null,'id')[$id];
    };
    $details=fn($who,$id)=>readWorkspace($db,$who,'order',['id'=>$id]);
    $limited=function($id,$expected,$balance,$basis='handoff') use ($admin,$ordinary,$details) {
        $bill=$ordinary($admin,$id)['settlement']??null;
        checked($bill&&$bill['amount']===$expected&&$bill['balance']===$balance,'Granted admin must see charged amount and balance in ordinary register');
        checked($bill['by_work']&&$bill['journal_enabled']&&$bill['basis']===$basis
            &&count($bill)===5,'No invoice details, versions or global balances');
        checked($details($admin,$id)['settlement']===$bill,'Order and register agree');
    };
    checked(!isset($ordinary($admin,$order)['settlement'])&&!isset($details($admin,$order)['settlement']),'No ordinary receipt rights by default');
    checked(!isset($view($order)['balance'])&&!journalReceiptRevision($db,$admin),'No payment rights by default');
    blocked(fn()=>$plan($input),403);
    blocked(fn()=>$access(true,0,null,$admin),403);
    blocked(fn()=>$access(true,0,$tech),409);
    $foreign=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Другая лаборатория',true) RETURNING id")->fetchColumn();
    $elsewhere=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','administrator') RETURNING id",[$foreign])->fetchColumn();
    blocked(fn()=>$access(true,0,$elsewhere),409);
    $access(true,0);
    $limited($order,450000,450000);
    blocked(fn()=>$ordinary($admin,$order,'debt'),403);
    foreach ([$admin,$owner] as $who) {
        $row=$ordinary($who,$order,'active');
        checked($row['total']===900000&&$row['work']['handed']===1&&$row['work']['others']===1
            &&$row['settlement']['amount']===450000&&$row['office_action']==='handoff','Only one crown handed over, the next remains available');
    }
    $members=array_column(officeStaff($db,$owner)['accounts'],null,'id');
    checked($members[$admin['id']]['receipt_enabled']&&$members[$admin['id']]['receipt_revision']===1,'Staff grant');
    blocked(fn()=>$access(false,0),409);
    $shown=$view($order);
    checked($shown['receipt_revision']===1&&$shown['balance']===450000&&$shown['items'][0]['outstanding']===450000
        &&!isset($shown['items'][1]['outstanding']),'Partial handoff');
    checked(!isset(journalRows($db,$admin,[])['debt']),'No global totals');
    blocked(fn()=>journalRows($db,$admin,['filter'=>'debt']),403);
    blocked(fn()=>receiptTargets($db,$admin,['clinic'=>$clinic]),403);
    blocked(fn()=>$plan(array_diff_key($input,['order'=>true])),403);
    blocked(fn()=>$plan(['advance'=>$clinic]+$input),403);
    blocked(fn()=>$plan(['amount'=>'4500.01']+$input),409);
    blocked(fn()=>$plan(['auto'=>false,'lines'=>[['item_id'=>$first,'amount'=>'500']]]+$input),409);
    blocked(fn()=>$plan(['lines'=>[['item_id'=>$second,'amount'=>'500']]]+$input),409);
    blocked(fn()=>$plan(['received_on'=>'2024-01-01']+$input),409);
    blocked(fn()=>journalPayment($db,$admin,['id'=>$order]),403);
    blocked(fn()=>officeRoute($admin,'POST','payment-refund'),403);
    blocked(fn()=>officeRoute($admin,'POST','order-price-override'),403);
    blocked(fn()=>officeRoute($admin,'GET','reconciliation'),403);
    $due=receiptTargets($db,$admin,$input);
    checked($due['count']===1&&$due['rows'][0]['item_id']===$first,'Exact scope');
    $stale=$input+['version'=>$plan($input)['version']];
    $access(false,1);
    checked(!isset($ordinary($admin,$order)['settlement'])&&!isset($details($admin,$order)['settlement']),'Revoked grant removes ordinary payment data');
    blocked(fn()=>$pay($stale),403);
    blocked(fn()=>receiptTargets($db,$admin,$input),403);
    checked(!isset($view($order)['balance'])&&$card($order)['balance']===450000,'Revoked');
    $access(true,2);
    blocked(fn()=>$pay($stale),409);
    $input['receipt_revision']=3;
    blocked(fn()=>$pay($input+['version'=>$stale['version']]),409);
    $request=$input+['version'=>$plan($input)['version']];
    $receipt=$pay($request);
    $limited($order,450000,300000);
    checked($ordinary($owner,$order,'debt')['settlement']['balance']===300000,'Same owner balance');
    checked($pay($request)===$receipt&&$view($order)['balance']===300000,'Replay must not duplicate money');
    query($db,"UPDATE clinics SET billing_mode='monthly' WHERE lab_id=? AND id=?",[$lab,$clinic]);
    $contains=fn($user,$filter)=>in_array($order,array_column(journalRows($db,$user,['filter'=>$filter])['rows'],'id'),true);
    checked($contains($owner,'active')&&!isset($card($order)['invoice_month']),'Partly issued work remains active');
    checked(query($db,'SELECT author_id FROM clinic_advances WHERE lab_id=? AND id=?',[$lab,$receipt['id']])->fetchColumn()===$admin['id'],'Receiver');
    $deliver($order,[$second]);
    $limited($order,900000,750000);
    checked($ordinary($admin,$order,'attention')['work']['handed']===2,'Final handoff in ordinary list');
    echo "PASS ordinary register and card, limited grant, revocation, 4500 of 9000, 1500 received and 7500 due after final handoff.\n";
    checked($view($order)['command']==='payment'&&$view($order)['balance']===750000,'Second handoff');
    checked(!$contains($owner,'active')&&!$contains($admin,'active')&&$contains($owner,'debt')
        &&$contains($admin,'attention')&&$contains($owner,'attention'),'Delivered debt remains actionable outside production');
    checked($card($order)['invoice_month']===substr($day,0,7)&&!isset($view($order)['invoice_month']),'Eligible month only for owner');
    echo "PASS active until final handoff, actionable debt, monthly documents by last charge and role.\n";
    $split=['reference'=>'R-split','auto'=>false,'amount'=>'7500','lines'=>[
        ['item_id'=>$first,'amount'=>'3000'],['item_id'=>$second,'amount'=>'4500']]]+$input;
    $preview=$plan($split);
    checked($preview['free']===0&&count($preview['rows'])===2,'Exact allocation across both crowns');
    foreach (['4500','7499.99'] as $amount) {
        $wrong=['amount'=>$amount]+$split;
        blocked(fn()=>$plan($wrong),409);
        blocked(fn()=>$pay($wrong+['version'=>$preview['version']]),409);
    }
    checked($view($order)['balance']===750000&&!query($db,'SELECT 1 FROM clinic_advances WHERE lab_id=? AND reference=?',
        [$lab,'R-split'])->fetchColumn(),'Rejected receipt left the ledger unchanged');
    $policy('ready',0);
    $ready=$new([$line('13')]);
    $finishAll($ready);
    $limited($ready,450000,450000,'ready');
    checked(empty($ordinary($admin,$ready)['work']['handed']),'Readiness charge before pickup');
    $other=['order'=>$ready,'amount'=>'4500','reference'=>'R2']+$input;
    blocked(fn()=>$plan(['lines'=>[['item_id'=>$first,'amount'=>'50']]]+$other),409);
    $pay($other+['version'=>$plan($other)['version']]);
    $limited($ready,450000,0,'ready');
    checked($view($ready)['balance']===0&&$view($ready)['command']==='handoff'&&$card($order)['balance']===750000,'Ready contract');
    $deliver($ready,[$card($ready)['items'][0]['id']]);
    $needs=fn($who)=>in_array($ready,array_column(journalRows($db,$who,['filter'=>'attention'])['rows'],'id'),true);
    checked($needs($owner)&&$needs($admin)&&$view($ready)['next_action']==='Оформить акт','Paid order still needs act');
    issueDocument($db,$read($ready),['kind'=>'act']);
    checked(!$needs($admin)&&$needs($owner)&&isset($card($ready)['invoice_month']),'Only owner prepares monthly bill');
    saveBillingMode($db,$owner,['id'=>$clinic,'mode'=>'per_order']);
    checked($needs($owner)&&!isset($card($ready)['invoice_month']),'Per-order preparation');
    $preview=readWorkspace($db,$owner,'document-preview',['id'=>$ready,'kind'=>'invoice']);
    $issued=issueDocument($db,$read($ready),['kind'=>'invoice','preview_hash'=>$preview['preview_hash']]);
    checked(!$needs($owner)&&$card($ready)['invoice_id']===$issued['id']&&$card($ready)['balance']===0,'No double charge after issuing');
    echo "PASS paid before handoff, missing act by role, monthly and per-order preparation, cleared after invoicing.\n";
    $pause=fn($member,$enabled)=>officeAccessWrite($db,$owner,'staff-access',['id'=>$member,'enabled'=>$enabled]);
    $pause($admin['id'],false);
    $pause($admin['id'],true);
    checked(!journalReceiptRevision($db,$admin),'Re-enabling staff cannot resurrect receipt rights');
    $linked=officeAccessWrite($db,$owner,'staff-role-add',['id'=>$tech,'role'=>'administrator'])['id'];
    $access(true,0,$linked);
    $alternate=['id'=>$linked]+$admin;
    checked(journalReceiptRevision($db,$alternate)===1&&!journalReceiptRevision($db,$worker),'Additional role only');
    $pause($tech,false);
    $pause($tech,true);
    checked(!journalReceiptRevision($db,$alternate),'Root login suspended');
    checked((int)$report()['charged']===1350000&&$card($order)['balance']===750000,'Ledger');
    // A grant also must not permit indirect discounts through an older invoice.
    $access(true,3);
    $old=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total)
        VALUES (?,?,100,'Старый заказ','','Врач','digital','normal','delivered',current_date,450000) RETURNING *",[$lab,$clinic])->fetch();
    query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price)
        VALUES (?,?,?,'Коронка','11','','A2',1,450000)",[$lab,$old['id'],$item]);
    $before=readWorkspace($db,$owner,'document-preview',['id'=>$old['id'],'kind'=>'invoice']);
    $doc=issueDocument($db,$old,['kind'=>'invoice','with_act'=>true,'preview_hash'=>$before['preview_hash']])['id'];
    checked(!isset($ordinary($admin,$old['id'])['settlement'])&&!isset($details($admin,$old['id'])['settlement']),'Old invoice outside delegated scope');
    $sibling=query($db,"SELECT id FROM documents WHERE lab_id=? AND order_id=? AND kind='act'",[$lab,$old['id']])->fetchColumn();
    blocked(fn()=>reviseDocument($db,$owner,['id'=>$sibling,'revision'=>1,'items'=>[['original_index'=>0,'quantity'=>1]],
        'seller'=>['bank_account'=>'']]),409);
    checked(query($db,'SELECT count(*) FROM document_revisions WHERE lab_id=? AND document_id IN (?,?)',
        [$lab,$doc,$sibling])->fetchColumn()===0,'Failed edit created no revision');
    $edit=fn($changes)=>reviseDocument($db,$admin,$changes+['id'=>$doc,'revision'=>2,'conditions'=>'Новые условия']);
    $rows=[['original_index'=>0,'quantity'=>1]];
    reviseDocument($db,$owner,['id'=>$doc,'revision'=>1,'items'=>$rows,'discount'=>'10','delivery'=>'100']);
    blocked(fn()=>$edit(['discount'=>'0']),403);
    blocked(fn()=>$edit(['delivery'=>'0']),403);
    blocked(fn()=>$edit(['items'=>[['quantity'=>2]+$rows[0]]]),403);
    blocked(fn()=>$edit(['items'=>[['price'=>'4000']+$rows[0]]]),403);
    $edit(['items'=>$rows]);
    $edit(['revision'=>3]);
    checked((int)query($db,"SELECT count(*) FROM documents WHERE lab_id=? AND order_id=? AND revision=4 AND total=415000
        AND snapshot->'billing'->>'discount_rate'='1000' AND snapshot->'billing'->>'delivery'='10000'
        AND snapshot->>'conditions'='Новые условия'",[$lab,$old['id']])->fetchColumn()===2,'Discount preserved on invoice and act');
    echo "Receipt grant OK. Roles, tenant scope, partial and ready, 1500 + 4500 received, 7500 due. Split overpayment rejected at plan and confirm. Stale, replay, revocation and suspension checked.\n";
} finally { $db->rollBack(); }
