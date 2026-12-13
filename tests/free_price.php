<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','photos','operation-billing','operation-corrections','usage-corrections','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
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
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Бесплатные работы',true) RETURNING id")->fetchColumn();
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
    $preview=fn($id,$kind='invoice')=>readWorkspace($db,$owner,'document-preview',['id'=>$id,'kind'=>$kind]);
    $money=fn($id,$ref)=>journalPayment($db,$owner,['id'=>$id,'reference'=>$ref,'amount'=>'3000','received_on'=>$day]);
    $count=fn($id)=>(int)query($db,"SELECT count(*) FROM order_charges WHERE lab_id=? AND order_id=?",[$lab,$id])->fetchColumn();
    $finishAll=function($id) use ($tasks,$source,$finish,$qc) {
        $source($id);
        foreach ($tasks($id) as $t) $finish($id,$t);
        $qc($id);
    };
    $admin=['role'=>'administrator','id'=>$newUser('administrator')]+$owner;
    $reason='Согласовано по выставочному образцу';
    $line=fn($tooth)=>['catalog_id'=>$item,'version'=>$quote()['version'],'teeth'=>[$tooth],'kind'=>'single','shade'=>'A2','source'=>'digital'];
    $free=fn()=>['no_charge_reason'=>$reason]+$line('11');
    $new=fn($works,$who=null)=>applyChange($db,$who??$owner,'journal-create',[
        'clinic'=>$clinic,'doctor_id'=>$doctor,'works'=>$works,'handover_mode'=>'self','due_on'=>$day])['id'];
    $history=fn($id)=>query($db,'SELECT previous_price,new_price,reason,author_id FROM order_price_events
        WHERE lab_id=? AND order_id=? ORDER BY id',[$lab,$id])->fetchAll();
    blocked(fn()=>$new([$free()],$admin),403);
    blocked(fn()=>$new([['no_charge_reason'=>' ']+$line('11')]),422);
    $old=$free();
    query($db,'UPDATE catalog_items SET price=0 WHERE lab_id=? AND id=?',[$lab,$item]);
    blocked(fn()=>$new([$old]),409);
    blocked(fn()=>$new([$line('11')]),409);
    $missing=$new([$free()]);
    $who=['role'=>'clinic','clinic_id'=>$clinic]+$owner;
    $list=fn($user,$q='')=>readWorkspace($db,$user,'orders',['q'=>$q])['rows'];
    foreach ([$admin,$owner] as $operator) {
        $staffList=$list($operator,'QA');
        checked(count($staffList)===1&&$staffList[0]['id']===$missing,'assigned technician search');
        $team=$staffList[0]['team'];
        checked(count($team)===1&&$team[0]['assignee']==='QA'&&$team[0]['step']==='Каркас'
            &&$team[0]['state']==='assigned','assigned technician and step');
        checked(readWorkspace($db,$operator,'order',['id'=>$missing])['team']===$team,'team in card');
        checked(journalRows($db,$operator,['id'=>$missing])['team']===$team,'team in journal');
    }
    checked(!isset($list($who)[0]['team'])&&$list($who,'QA')===[],'clinic cannot search for assignee');
    checked(!isset(readWorkspace($db,$who,'order',['id'=>$missing])['team']),'clinic has no team');
    echo "Team OK. Owner and administrator see the technician and step, clinic cannot search or read them.\n";
    checked($history($missing)[0]['previous_price']===0&&$card($missing)['items'][0]['no_charge'],'explicit zero');
    query($db,'UPDATE catalog_items SET price=450000 WHERE lab_id=? AND id=?',[$lab,$item]);
    $orphan=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Без маршрута','TEMP','шт.',0) RETURNING id",[$lab])->fetchColumn();
    $noPlan=journalRate($db,$owner,['catalog_id'=>$orphan]+$scope);
    blocked(fn()=>$new([['catalog_id'=>$orphan,'version'=>$noPlan['version']]+$free()]),409);
    $policy('review',0,false);
    blocked(fn()=>$new([$free()]),409);
    $policy('ready',1);
    $allFree=$new([$free()]);
    $finishAll($allFree);
    checked($card($allFree)['team'][0]['state']==='done','completed assignment must not appear active');
    checked(!$count($allFree)&&$card($allFree)['status']==='ready','QC without a financial event');
    $result=$deliver($allFree,[(string)$tasks($allFree)[0]['item_id']]);
    checked($result['complete']&&$card($allFree)['charged']===0&&!$count($allFree)&&$preview($allFree,'act')['total']===0,'free receipt');
    blocked(fn()=>$preview($allFree),409);
    blocked(fn()=>issueDocument($db,$read($allFree),['kind'=>'invoice']),409);
    blocked(fn()=>$money($allFree,'R'),409);
    foreach (['ready','handoff'] as $basis) {
        if ($basis==='handoff') $policy('handoff',2);
        $id=$new([$free(),$line('12')]);
        checked($read($id)['total']===450000&&$quote()['price']===450000,'per-work waiver and original tariff');
        checked($history($id)===[['previous_price'=>450000,'new_price'=>0,'reason'=>$reason,'author_id'=>$owner['id']]],'owner decision');
        $finishAll($id);
        [$one,$two]=array_column($card($id)['items'],'id');
        checked($count($id)===($basis==='ready'?1:0),'correct charge date');
        checked(!$deliver($id,[$one])['charged']&&$card($id)['handed_count']===1,'first item free');
        blocked(fn()=>$deliver($id,[$one]),409);
        $draft=$preview($id,'act');
        checked($draft['total']===0&&count($draft['snapshot']['items'])===1&&!str_contains(json_encode($draft,JSON_UNESCAPED_UNICODE),$reason),'free receipt privacy');
        $act=issueDocument($db,$read($id),['kind'=>'act','handoff_id'=>$draft['handoff_id'],'preview_hash'=>$draft['preview_hash']]);
        checked((bool)$act['id'],'free act');
        checked($deliver($id,[$two])['complete'],'second receipt');
        checked($count($id)===1&&$card($id)['balance']===450000&&count(unpaidReceiptItems($db,[$lab,$clinic],$id))===1,'one charge only');
        checked($preview($id)['total']===450000,'invoice amount');
    }
    checked((int)$report()['charged']===900000,'only paid work accrued');
    $order=createOrder($db,$owner,['title'=>'Проверка','clinic'=>$clinic,'doctor_id'=>$doctor,'due_on'=>$day,'source'=>'digital',
        'priority'=>'normal','items'=>[['name'=>'Модель','quantity'=>1,'price'=>'0','no_charge'=>true]]])['id'];
    $intake=fn()=>portalIntake($db,$owner,$read($order));
    checked(!$intake()['priced']&&!$card($order)['items'][0]['no_charge'],'legacy display flag cannot authorize a waiver');
    $itemId=$card($order)['items'][0]['id'];
    $update=fn()=>['id'=>$order,'intake_version'=>$intake()['version'],'prices'=>['0'],'reason'=>$reason,'no_charge_items'=>[$itemId]];
    $correct=fn($data,$who=null)=>applyChange($db,$who??$owner,'order-price-override',$data);
    $approve=fn($ver)=>applyChange($db,$admin,'status',['id'=>$order,'intake_version'=>$ver,'status'=>'accepted','handover_mode'=>'self']);
    $rev=$intake()['version'];
    blocked(fn()=>$approve($rev),409);
    blocked(fn()=>$correct($update(),$admin),403);
    blocked(fn()=>$correct(['no_charge_items'=>['99999999']]+$update()),422);
    blocked(fn()=>$correct(['prices'=>['100']]+$update()),422);
    $correct($update());
    checked($intake()['priced']&&$card($order)['command']==='accept','free decision before intake');
    blocked(fn()=>$approve($rev),409);
    $peer=['id'=>$newUser('owner')]+$owner;
    $older=['prices'=>['150'],'no_charge_items'=>[]]+$update();
    $correct(['no_charge_items'=>[],'prices'=>['200']]+$update());
    blocked(fn()=>$correct($older,$peer),409);
    checked(!$card($order)['items'][0]['no_charge']&&$read($order)['total']===20000,'replace free with paid');
    $correct($update());
    blocked(fn()=>$correct($older,$peer),409);
    checked($card($order)['items'][0]['no_charge']&&count($history($order))===3,'price conflict after value restored');
    echo "OR13 OK. Two authorized identities, stale price rejected even after restoring the old amount.\n";
    $approve($intake()['version']);
    checked(count($history($order))===3&&$read($order)['handover_mode']==='self','portal free acceptance');
    query($db,'UPDATE labs SET journal_enabled=false WHERE id=?',[$lab]);
    $plain=createOrder($db,$owner,['title'=>'Вне журнала','clinic'=>$clinic,'due_on'=>$day,'source'=>'digital',
        'priority'=>'normal','items'=>[['name'=>'Модель','quantity'=>2,'price'=>'2500']]])['id'];
    $fetch=fn()=>readWorkspace($db,$owner,'order',['id'=>$plain]);
    $version=$fetch()['price_version'];
    $manual=['id'=>$plain,'prices'=>['2400'],'reason'=>'Договор'];
    $correct(['price_version'=>$version]+$manual);
    $last=$fetch()['price_version'];
    checked($last!==$version&&$fetch()['total']===480000,'ordinary price revision');
    blocked(fn()=>$correct(['prices'=>['2200'],'price_version'=>$version]+$manual,$peer),409);
    blocked(fn()=>$correct(['prices'=>['2200']]+$manual,$peer),409);
    blocked(fn()=>applyChange($db,$peer,'quote',['prices'=>['2200']]+$manual),409);
    $correct(['prices'=>['2500'],'price_version'=>$last]+$manual,$peer);
    blocked(fn()=>$correct(['price_version'=>$version]+$manual),409);
    checked($fetch()['total']===500000&&count($fetch()['price_history'])===2,'ordinary restored price protected');
    $initial=createOrder($db,$owner,['title'=>'Первичная оценка','clinic'=>$clinic,'due_on'=>$day,'source'=>'digital',
        'priority'=>'normal','items'=>[['name'=>'Первая работа','quantity'=>1,'price'=>'0']]])['id'];
    $correct(['id'=>$initial]+$manual);
    checked($read($initial)['total']===240000,'legacy first quote');
    foreach ([$owner,$admin] as $operator) {
        $auto=catalogRead($db,$operator,['plan'=>'auto']);
        $manualOnly=catalogRead($db,$operator,['plan'=>'manual','q'=>'TEMP']);
        checked($auto['count']===1&&$auto['rows'][0]['template_steps']===1,'template filter');
        checked($manualOnly['count']===1&&$manualOnly['rows'][0]['template_steps']===0,'no template filter');
        checked(readWorkspace($db,$operator,'order',['id'=>$plain])['items'][0]['template_steps']===0,'manual before acceptance');
    }
    checked(!isset(catalogRead($db,$who,[])['rows'][0]['template_steps']),'clinic catalog privacy');
    blocked(fn()=>catalogRead($db,$who,['plan'=>'auto']),403);
    blocked(fn()=>catalogRead($db,$admin,['plan'=>'bogus']),422);
    $job=createOrder($db,$owner,['title'=>'Пример','clinic'=>$clinic,'due_on'=>$day,'source'=>'digital',
        'priority'=>'normal','items'=>[['catalog_id'=>$item,'quantity'=>2,'teeth'=>'11 12','shade'=>'A2']]])['id'];
    $inspect=fn($user)=>readWorkspace($db,$user,'order',['id'=>$job]);
    checked(!isset($inspect($who)['items'][0]['template_steps']),'no template preview for clinic');
    checked($inspect($admin)['items'][0]['template_steps']===1&&!$inspect($admin)['team'],'before acceptance');
    applyChange($db,$admin,'status',['id'=>$job,'status'=>'accepted']);
    checked(!isset($inspect($admin)['items'][0]['template_steps'])&&$inspect($admin)['team'][0]['step']==='Каркас','task after acceptance');
    query($db,"UPDATE users SET name='Дежурный' WHERE lab_id=? AND id=?",[$lab,$owner['id']]);
    // Historical accepted order, before item plans were mandatory for new admissions.
    query($db,"UPDATE orders SET status='accepted' WHERE lab_id=? AND id=? AND NOT planned_production",[$lab,$plain]);
    applyChange($db,$owner,'timer-start',['id'=>$plain]);
    $found=$list($admin,'дежурный');
    checked(count($found)===1&&$found[0]['id']===$plain&&$found[0]['team'][0]['state']==='started','running manual timer');
    checked(!$list($who,'дежурный'),'no timer search for clinic');
    applyChange($db,$owner,'timer-cancel',['id'=>$plain]);
    checked(!$list($admin,'дежурный'),'no ended timer in search');
    echo "Plan OK. Filters, pending templates, assigned tasks, manual timers and clinic privacy.\n";
    echo "OR13 OK. Ordinary workspace, legacy first correction, lost updates and stale restoration rejected.\n";
    $entry=fn($line)=>readWorkspace($db,$owner,'order',['id'=>createOrder($db,$owner,['title'=>'Проверка количества',
        'clinic'=>$clinic,'due_on'=>$day,'source'=>'digital','priority'=>'normal','entry_units'=>true,'items'=>[$line]])['id']]);
    $one=['name'=>'Коронка','teeth'=>'11 12','unit_mode'=>'single','quantity'=>2,'price'=>'4500'];
    query($db,"UPDATE catalog_items SET journal_kind='single',price=450000 WHERE lab_id=? AND id=?",[$lab,$item]);
    foreach ([$one,['catalog_id'=>$item]+$one] as $input) {
        $two=$entry($input);
        checked($two['total']===900000&&array_column($two['items'],'teeth')===['11','12']&&
            array_column($two['items'],'quantity')===[1,1],'two independent crowns');
        blocked(fn()=>$entry(['quantity'=>1]+$input),422);
    }
    $bridge=$entry(['unit_mode'=>'bridge','name'=>'Мост','teeth'=>'11 12 13','quantity'=>3]+$one);
    checked($bridge['total']===1350000&&count($bridge['items'])===1&&$bridge['items'][0]['quantity']===3,'bridge delivered together');
    $set=$entry(['unit_mode'=>'set','quantity'=>1]+$one);
    checked($set['total']===450000&&count($set['items'])===1,'one set regardless of teeth');
    blocked(fn()=>$entry(['unit_mode'=>'']+$one),422);
    blocked(fn()=>$entry(['unit_mode'=>'set','catalog_id'=>$item]+$one),409);
    blocked(fn()=>$entry(['quantity'=>21,'teeth'=>'']+$one),422);
    echo "Units OK. Manual and catalogue 2 x 4500, bridge 3 links, one set, invalid count and stale kind.\n";
    echo "OR12 OK. Missing price, authority, reason, stale price, missing plan, review, intake, reprice, QC, two split handoffs, acts and 9000 RUB in charges.\n";
} finally { $db->rollBack(); }
