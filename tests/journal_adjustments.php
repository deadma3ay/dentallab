<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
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
    $set=fn($revision,$direction,$percent)=>applyChange($db,$owner,'clinic-discount',['clinic'=>$clinic]+compact('revision','direction','percent'));
    $set(0,'discount','10');
    blocked(fn()=>$set(0,'none','0'),409);
    $limit=fn($revision,$limit,$user=null)=>applyChange($db,$user??$owner,'staff-discount-access',
        ['id'=>$admin['id'],'revision'=>$revision,'limit'=>$limit]);
    $create=fn($works,$extras=[],$who=null)=>applyChange($db,$who??$owner,'journal-create',$extras+[
        'clinic'=>$clinic,'doctor_id'=>$doctor,'works'=>$works,'handover_mode'=>'self','due_on'=>$day])['id'];
    $price=fn($p)=>query($db,'UPDATE catalog_items SET price=? WHERE lab_id=? AND id=?',[$p,$lab,$item]);
    $price(10005);
    $work=fn($teeth,$kind='single')=>['catalog_id'=>$item,'version'=>$quote()['version'],'teeth'=>$teeth,
        'kind'=>$kind,'shade'=>'A2','source'=>'digital'];
    $pair=$work(['11','12']);
    $bridge=$work(['14','15','16'],'bridge');
    $cut=['direction'=>'discount','percent'=>'15','reason'=>'Индивидуальные условия','revision'=>1];
    $manual=fn($data,$who=null)=>$create([$pair],['adjustment'=>$data+$cut],$who??$admin);
    blocked(fn()=>$manual([]),403);
    blocked(fn()=>$limit(0,'15',$admin),403);
    blocked(fn()=>$limit(0,'100'),422);
    $limit(0,'15');
    checked(!journalReceiptRevision($db,$admin),'No payment access');
    blocked(fn()=>$limit(0,'20'),409);
    blocked(fn()=>$manual(['percent'=>'15.01']),403);
    blocked(fn()=>$manual(['direction'=>'markup']),403);
    blocked(fn()=>$manual(['reason'=>'']),422);
    $one=$manual([]);
    $limit(1,0);
    blocked(fn()=>$manual([]),403);
    $limit(2,'15');
    blocked(fn()=>$manual([]),409);
    $view=journalRows($db,$admin,['id'=>$one]);
    checked($card($one)['total']===17008&&$card($one)['items'][0]['adjustment_reason']===$cut['reason']
        &&!isset($view['items'][0]['adjustment_reason']),'15% instead of 10%, reason restricted');
    // The clinic has a 10% discount, the administrator can only adjust its percentage.
    $db->exec('SAVEPOINT one_time');
    $entry=['target'=>'single:12','price'=>'77,12','version'=>$pair['version'],'reason'=>'Согласовано для образца'];
    $local=fn($changes=[])=>['one_time'=>[$changes+$entry]]+$pair;
    $once=fn($changes=[])=>$create([$local($changes)]);
    checked($quote()['can_override']&&!journalRate($db,$admin,$scope)['can_override'],'owner only');
    blocked(fn()=>$create([$local()],[],$admin),403);
    blocked(fn()=>$once(['reason'=>' 123 ']),422);
    blocked(fn()=>$once(['price'=>'0,00']),422);
    blocked(fn()=>$once(['price'=>'-1']),422);
    blocked(fn()=>$once(['price'=>'12.345']),422);
    blocked(fn()=>$once(['price'=>'10000000.01']),422);
    blocked(fn()=>$once(['target'=>'single:21']),409);
    blocked(fn()=>$once(['version'=>str_repeat('f',64)]),409);
    blocked(fn()=>$create([['one_time'=>[$entry,$entry]]+$pair]),422);
    blocked(fn()=>$create([['no_charge_reason'=>'Гарантия']+$local()]),422);
    blocked(fn()=>$create([$local()],['expected_totals'=>[9004,7713]]),409);
    blocked(fn()=>journalComposition($db,$owner,['works'=>[$local()]]+$scope,'self',[[]]),422);
    $body=['clinic'=>$clinic,'doctor'=>$doctor,'works'=>[['key'=>query($db,'SELECT gen_random_uuid()')->fetchColumn(),
        'item'=>['id'=>$item]]+$local()]];
    $draft=saveJournalDraft($db,$owner,['body'=>$body]);
    $lock=['draft_id'=>$draft['draft_id'],'draft_revision'=>$draft['revision']];
    blocked(fn()=>$create([$pair],$lock),409);
    blocked(fn()=>$create([$local(['price'=>'1'])],$lock),409);
    checked(readJournalDraft($db,$owner)['body']->works[0]->one_time[0]->price==='77.12','draft preserved');
    $fixed=$create([$local()],$lock+['expected_totals'=>[9004,7712],'expected_changes'=>[-1001,0]]);
    $detail=$card($fixed);
    $changed=$detail['items'][1];
    $event=$changed['price_decision'];
    checked($detail['total']===16716&&$changed['teeth']==='12'&&$changed['price_source']==='override'
        &&$changed['unit_price']===7712&&$changed['price_adjustment']===0&&!$changed['no_charge']
        &&!isset($detail['items'][0]['price_decision']),'one item and remainder');
    checked($event['author']==='QA'&&$event['created_at']&&$event['reason']===$entry['reason']
        &&$event['previous_price']===10005&&$event['new_price']===7712,'event records tariff and replacement');
    checked(!str_contains(json_encode(journalRows($db,$admin,['id'=>$fixed]),JSON_UNESCAPED_UNICODE),$entry['reason']),
        'admin privacy');
    $snap=json_decode(query($db,'SELECT price_snapshot FROM order_items WHERE id=?',[$changed['id']])->fetchColumn(),true);
    checked($snap['one_time']&&$snap['quoted_source']==='catalog'&&$snap['version']===$pair['version']&&$snap['currency']==='RUB'
        &&$snap['quoted_price']===10005&&$snap['price']===7712&&!in_array($entry['reason'],$snap,true),'snapshot without private note');
    checked($card($create([$local()],['adjustment'=>$cut]))['total']===16216,'order discount excludes replacement');
    $span=['one_time'=>[['target'=>'bridge:14,15,16:3']+$entry]]+$bridge;
    $spanCard=$card($create([$span]));
    checked($spanCard['total']===23136&&count($spanCard['items'])===1,'3 links, one item');
    checked($card($create([$pair]))['total']===18009,'next order price unchanged');
    $finishAll($fixed);
    checked($deliver($fixed,[$changed['id']])['charged']===7712,'charge selected crown first');
    checked($deliver($fixed,[$detail['items'][0]['id']])['charged']===9004,'charge other crown');
    $before=readWorkspace($db,$owner,'document-preview',['id'=>$fixed,'kind'=>'invoice']);
    $invoice=issueDocument($db,$read($fixed),['kind'=>'invoice','with_detail'=>true,'preview_hash'=>$before['preview_hash']]);
    $issued=query($db,'SELECT * FROM documents WHERE lab_id=? AND id=?',[$lab,$invoice['id']])->fetch();
    $issued['snapshot']=json_decode($issued['snapshot'],true,16,JSON_THROW_ON_ERROR);
    [$print]=documentPdfSource($issued);
    checked($issued['total']===16716&&str_contains($print,'167,16')&&!str_contains($print,$entry['reason']),'invoice and privacy');
    $price(0);
    $empty=$work(['11','12']);
    $fill=['version'=>$empty['version']]+$entry;
    blocked(fn()=>$create([['one_time'=>[$fill]]+$empty]),409);
    checked($card($create([['one_time'=>[$fill,['target'=>'single:11']+$fill]]+$empty]))['total']===15424,'all unpriced items priced');
    $db->exec('ROLLBACK TO SAVEPOINT one_time');
    echo "PASS one-time prices, permissions, stale versions, private drafts, 2 crowns, bridge, invoice and partial handover.\n";
    $two=$create([$pair]);
    $three=$create([$bridge]);
    checked(array_column($card($two)['items'],'price_adjustment')===[-1001,-1000]&&$card($two)['total']===18009,'tie break');
    checked(count($card($three)['items'])===1&&$card($three)['total']===27013,'indivisible 3-link bridge');
    $set(1,'markup','10');
    blocked(fn()=>$create([$pair]),409);
    $plus=$create([$work(['11','12'])]);
    checked(array_column($card($plus)['items'],'price_adjustment')===[1001,1000]&&$card($plus)['total']===22011,'markup');
    blocked(fn()=>$create([$work(['11'])],['adjustment'=>['revision'=>3]+$cut],$admin),403);
    $none=$create([$work(['11'])],['adjustment'=>['direction'=>'none']+$cut]);
    checked($card($none)['total']===10005,'explicit removal');
    $price(990000);
    $finishAll($two);
    [$a,$b]=array_column($card($two)['items'],'id');
    $yesterday=(new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
    query($db,"UPDATE order_items SET quality_checked_at=now()-interval '2 days' WHERE order_id=?",[$two]);
    $first=journalHandoff($db,$owner,['id'=>$two,'recipient'=>'QA','item_ids'=>[$b],'handed_on'=>$yesterday]);
    checked($first['charged']===9005,'second unit first');
    $act=issueDocument($db,$read($two),['kind'=>'act','handoff_id'=>$first['handoff_id']]);
    checked($deliver($two,[$a])['charged']===9004&&$card($two)['balance']===18009,'next day');
    $before=readWorkspace($db,$owner,'document-preview',['id'=>$two,'kind'=>'invoice']);
    $invoice=issueDocument($db,$read($two),['kind'=>'invoice','with_detail'=>true,'preview_hash'=>$before['preview_hash']]);
    $inspect=function($id) use($db,$lab) {
        $doc=query($db,'SELECT * FROM documents WHERE lab_id=? AND id=?',[$lab,$id])->fetch();
        $doc['snapshot']=json_decode($doc['snapshot'],true,16,JSON_THROW_ON_ERROR);
        [$html]=documentPdfSource($doc);
        checked(str_contains($html,'Скидка')&&!str_contains($html,'Индивидуальные условия'),'PDF adjustment');
        return [$html,$doc];
    };
    [$html,$doc]=$inspect($act['id']);
    checked($doc['total']===9005&&str_contains($html,'90,05'),'partial act');
    [$html,$doc]=$inspect($invoice['id']);
    checked($doc['total']===18009&&str_contains($html,'20,01')&&str_contains($html,'180,09'),'full invoice');
    foreach ([$one,$three,$plus] as $id) {
        $finishAll($id);
        $deliver($id,array_column($card($id)['items'],'id'));
    }
    $group=periodBillingDraft($db,$owner,['clinic'=>$clinic,'mode'=>'handoff','period'=>substr($day,0,7),
        'orders'=>implode(',',[$one,$three,$plus])]);
    checked($group['total']===66032&&!str_contains(json_encode($group,JSON_UNESCAPED_UNICODE),$cut['reason']),'period total and privacy');
    checked((int)$report()['charged']===75036,'today only');
    $policy('ready',0);
    $price(10005);
    $ready=$create([$work(['11','12'])]);
    $finishAll($ready);
    checked($card($ready)['balance']===22011,'on QC');
    checked(!$deliver($ready,array_column($card($ready)['items'],'id'))['charged'],'no double billing');
    $free=$create([['no_charge_reason'=>'Образец']+$work(['11']),$work(['12'])]);
    checked($card($free)['total']===11006,'free excluded');
    clinicPricing($db,$owner,'clinic-catalog-price',['clinic'=>$clinic,'item'=>$item,'price'=>'80']);
    checked($card($create([$work(['11'])]))['total']===8000,'clinic contract');
    saveDoctorRate($db,$owner,$scope+['price'=>'70','revision'=>0,'valid_from'=>$day]);
    $special=$work(['11','12']);
    $exception=['version'=>$special['version']]+$entry;
    $byDoctor=$card($create([['one_time'=>[$exception]]+$special]));
    checked($byDoctor['total']===14712&&$byDoctor['items'][1]['price_decision']['previous_price']===7000,'doctor price once');
    checked($card($create([$work(['11'])]))['total']===7000,'doctor contract');
    blocked(fn()=>$create([$work(['11'])],['adjustment'=>$cut]),422);
    officeAccessWrite($db,$owner,'staff-access',['id'=>$admin['id'],'enabled'=>false]);
    officeAccessWrite($db,$owner,'staff-access',['id'=>$admin['id'],'enabled'=>true]);
    checked(journalRate($db,$admin,$scope)['max_discount']===0,'suspended');
    echo "Pricing OK. Two dates, 90.05 + 90.04, bridge 270.13, monthly 660.32, markup on QC, grants and fixed rates.\n";
} finally { $db->rollBack(); }
