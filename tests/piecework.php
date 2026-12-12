<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots',
    'catalog','procurement','production','production-pause','billing','production-reserve','position-delivery','cad','support','parties','work-order','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    try { $fn(); } catch (RequestError $e) { checked($e->getCode()===$status,$e->getMessage()); return; }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест переноса',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $doctor=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Врач') RETURNING id",[$lab,$clinic])->fetchColumn();
    $a=['id'=>$tech,'role'=>'technician']+$owner;
    $b=['id'=>$newUser('technician'),'role'=>'technician']+$owner;
    $c=['id'=>$newUser('technician'),'role'=>'technician']+$owner;
    $write=fn($action,$input)=>pieceworkWrite($db,$owner,'piecework-'.$action,$input);
    $code=fn($name,$basis,$dispatch)=>$write('code',['code'=>$name,'title'=>$name,'basis'=>$basis,'dispatch'=>$dispatch])['id'];
    $prep=$code('PREP','order','scan');
    $cad=$code('CAD','item','assign');
    $finish=$code('FIN','item','assign');
    $rate=fn($code,$user,$amount,$revision=0,$allowed=true)=>$write('rate',['work_code_id'=>$code,'technician_id'=>$user['id'],
        'category'=>'A','allowed'=>$allowed,'amount'=>$amount,'revision'=>$revision,'valid_from'=>pieceworkDay()])['id'];
    $rate($prep,$a,150);
    $rate($prep,$b,150);
    $initial=$rate($cad,$a,350);
    $rate($cad,$c,350);
    $rate($finish,$b,500);
    blocked(fn()=>$rate($cad,$a,360),409);
    blocked(fn()=>pieceworkSettings($db,$a),403);
    blocked(fn()=>pieceworkReport($db,['role'=>'administrator']+$owner,[]),403);
    blocked(fn()=>productionRate($db,$lab,$finish,$tech,pieceworkDay()),409);
    $item=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Коронка','QA','шт.',450000) RETURNING id",[$lab])->fetchColumn();
    $steps=[['name'=>'Подготовка','minutes'=>2,'work_code_id'=>$prep],
        ['name'=>'Моделирование','minutes'=>10,'work_code_id'=>$cad,'technician_id'=>$a['id']],
        ['name'=>'Обработка','minutes'=>5,'work_code_id'=>$finish,'technician_id'=>$b['id']]];
    saveProductionTemplate($db,$owner,['id'=>$item,'steps'=>$steps]);
    $o=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,digital_source_ref) VALUES (?,?,1,'QA','DL-1234567890AB','Тест','digital','normal','accepted',current_date,900000,'self','QA')
        RETURNING *",[$lab,$clinic])->fetch();
    $ids=query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price,input_kind)
        SELECT ?::uuid,?::uuid,?::uuid,'Коронка',n::text,'','A2',1,450000,'digital'
        FROM generate_series(11,12) n RETURNING id::text",[$lab,$o['id'],$item])->fetchAll(PDO::FETCH_COLUMN);
    buildProductionPlan($db,$owner,$o,true);
    $coordinator=['id'=>$newUser('technician'),'role'=>'technician']+$owner;
    journalWrite($db,$owner,'journal-lead',['id'=>$o['id'],'lead_id'=>$coordinator['id'],'revision'=>0]);
    $q=fn($u,$tag='')=>productionTasks($db,$u,$o['id'],true,$tag);
    checked(!$q($coordinator)&&orderLeadBoard($db,$coordinator,[])['count']===1,'Coordination changed assignment');
    $tag=$o['case_code'].'-I'.$ids[1];
    checked(count($q($owner))===5&&count($q($a))===2,'Once per order or unclaimed queue');
    checked(!$q($c,$tag)&&!$q($a,'DL-777777777777'),'Scope');
    $find=function($u,$kind,$tag='') use($q) {
        foreach ($q($u,$tag) as $t) if ($t['work_code']===$kind) return $t;
        throw new RuntimeException('Missing task '.$kind);
    };
    $take=fn($u,$task,$tag='')=>productionWrite($db,$u,'production-start',['order_id'=>$o['id'],'id'=>$task['id'],'tag'=>$tag,
        'start_version'=>$task['start_version']]);
    $done=fn($u,$task,$data=[])=>productionWrite($db,$u,'production-finish',['order_id'=>$o['id'],'id'=>$task['id']]+$data);
    $batch=$find($a,'PREP',$tag);
    checked(!$batch['started_at']&&!$batch['technician_id']&&$find($a,'CAD',$tag)['prior_open'],'Read changed task or shared dependency lost');
    blocked(fn()=>$take($a,$find($a,'CAD',$tag)),409);
    blocked(fn()=>$take($a,$batch),404);
    query($db,"UPDATE orders SET digital_source_ref='QA-NEW' WHERE lab_id=? AND id=?",[$lab,$o['id']]);
    blocked(fn()=>$take($a,$batch,$tag),409);
    $batch=$find($a,'PREP',$tag);
    $take($a,$batch,$tag);
    blocked(fn()=>$take($b,$batch,$tag),404);
    checked($done($a,$batch)['work']['amount']===15000,'Prep amount');
    blocked(fn()=>$done($a,$batch),409);
    $db->exec('SAVEPOINT split');
    $job=$find($a,'CAD');
    $take($a,$job);
    blocked(fn()=>$done($a,$job,['contributors'=>[['technician_id'=>$b['id'],'percent'=>50]]]),409);
    blocked(fn()=>$done($a,$job,['contributors'=>[['technician_id'=>$c['id'],'percent'=>100]]]),422);
    $half=$done($a,$job,['contributors'=>[['technician_id'=>$c['id'],'percent'=>50]]]);
    $report=fn($u,$basis='completed')=>pieceworkReport($db,$u,['basis'=>$basis]);
    $total=fn($u)=>array_sum(array_column($report($u)['rows'],'amount'));
    checked($half['work']['amount']===17500&&$total($c)===17500&&$total($owner)===50000,'Split multiplied pay');
    $decision=['task_id'=>$job['id'],'accepted'=>true,'reason'=>'Проверено'];
    $write('review',$decision);
    blocked(fn()=>$write('review',$decision),409);
    checked(!$report($a)['sheets'],'Approved before QC');
    $db->exec('ROLLBACK TO SAVEPOINT split');
    for ($i=0;$i<2;$i++) {
        $job=$find($a,'CAD');
        $take($a,$job);
        $done($a,$job);
        $last=$find($b,'FIN');
        $take($b,$last);
        $done($b,$last);
    }
    $new=$rate($cad,$a,420,$initial);
    checked($total($a)===85000&&$total($b)===100000&&$total($owner)===185000&&!$total($c),'Rate history and isolation');
    checked(!$total($coordinator)&&!$report($coordinator)['rows'],'Coordination created extra pay');
    $team=orderLeadBoard($db,$coordinator,[])['rows'][0]['items'];
    checked(count($team)===2&&count(array_filter(array_merge(...array_column($team,'operations')),
        fn($step)=>$step['finished']))===5,'Lead cannot follow both operators');
    echo "Lead OK. Five tasks, 850 + 1000 for the two operators, zero coordinator pay.\n";
    checked(!$report($a,'closed')['rows']&&!$report($owner)['sheets'],'Premature sheet');
    query($db,'UPDATE production_tasks SET equipment_cost_hour=0,labor_cost_hour=99999 WHERE lab_id=?',[$lab]);
    $costs=fn()=>orderCosts($db,$lab,visibleOrder($db,$owner,$o['id'])+['invoice_total'=>false,
        'material_costs'=>[],'operations'=>[],'tasks'=>productionTasks($db,$owner,$o['id'])]);
    checked($costs()['profit']===null&&$costs()['awaiting_piecework']===5,'Preliminary fees shown as actual');
    $quality=fn($data)=>productionWrite($db,$owner,'production-quality',['order_id'=>$o['id'],'checked'=>true]+$data);
    $quality(['item_id'=>$ids[0]]);
    checked(!$report($owner)['sheets'],'Partial approval created sheet');
    $quality(['item_id'=>$ids[1]]);
    includePiecework($db,[$lab,$o['id']]);
    checked(count($report($owner)['sheets'])===2&&count($report($a,'closed')['rows'])===3,'QC inclusion');
    checked((int)$costs()['piecework_actual']===185000&&(int)$costs()['profit']===715000,'Hourly cost double counted');
    $personal=$report($a,'included')['sheets'][0];
    checked(!isset($personal['version'])&&!isset($personal['reference']),'Personal statement exposed payroll metadata');
    $sheet=array_column($report($owner,'included')['sheets'],null,'id')[$personal['id']];
    $paid=['id'=>(string)$sheet['id'],'version'=>$sheet['version'],'reference'=>'QA-01','verified'=>true];
    blocked(fn()=>$write('paid',['version'=>'outdated']+$paid),409);
    $write('paid',$paid);
    blocked(fn()=>$write('paid',$paid),409);
    checked((int)$report($a)['sheets'][0]['paid_amount']===85000&&count($report($b)['sheets'])===1,'Disbursement');
    $at=query($db,'SELECT quality_checked_at FROM order_items WHERE id=?',[$ids[1]])->fetchColumn();
    productionWrite($db,$owner,'production-rework',['order_id'=>$o['id'],'item_id'=>$ids[1],
        'reason'=>'Повторный контроль','step_id'=>$job['id'],'review_task'=>$last['id'],'checked_at'=>$at,'minutes'=>10]);
    $repeat=$find($a,'CAD');
    $take($a,$repeat);
    $earned=$done($a,$repeat);
    checked($earned['work']['amount']===42000&&$earned['work']['review'],'New rate for repeat');
    checked($costs()['profit']===null,'Pending rework omitted from gaps');
    $quality(['item_id'=>$ids[1],'review_tasks'=>[$ids[1]=>$repeat['id']]]);
    checked(count($report($owner)['sheets'])===2&&count($report($a,'included')['rows'])===3,'Rework auto-approved');
    $write('review',['task_id'=>$repeat['id'],'accepted'=>true,'reason'=>'Повтор согласован']);
    checked((int)$costs()['profit']===673000,'Approved rework missing in actual cost');
    query($db,"INSERT INTO documents(lab_id,order_id,number,kind,total,snapshot)
        VALUES (?,?,1,'invoice',900000,'{}')",[$lab,$o['id']]);
    $profit=profitability($db,$owner,['from'=>pieceworkDay(),'to'=>pieceworkDay(),'clinic'=>$clinic])['totals'];
    checked($profit['labor']===227000&&$profit['profit']===673000,'Clinic profit and task costs disagree');
    checked(count($report($a)['sheets'])===2&&count($report($a,'included')['rows'])===4&&
        (int)$report($a)['sheets'][0]['amount']===42000,'Separate payout after rework');
    $denied=$rate($cad,$a,0,$new,false);
    blocked(fn()=>productionRate($db,$lab,$cad,$tech,pieceworkDay()),409);
    $rate($cad,$a,'0.01',$denied);
    $rate($cad,$c,'0.01',query($db,'SELECT max(id) FROM piecework_rates WHERE work_code_id=? AND technician_id=?',[$cad,$c['id']])->fetchColumn());
    $parts=pieceworkShares($db,$owner,$o,$job,['contributors'=>[['technician_id'=>$c['id'],'percent'=>50]]]);
    checked(array_sum(array_column($parts['shares'],'amount'))===1,'Two half kopecks became two kopecks');
    checked((int)visibleOrder($db,$owner,$o['id'])['total']===900000&&!query($db,'SELECT 1 FROM payments WHERE lab_id=?',[$lab])->fetchColumn(),'Customer price or payment changed');
    echo "Piecework OK. 2 items, 5 tasks, scan claim race, 850 + 1000, split, versions, partial QC, 2 sheets, payout and 9000 clinic price.\n";
    $supervisor=['id'=>$newUser('technician'),'role'=>'technician']+$owner;
    query($db,"WITH incoming AS (
        INSERT INTO orders(lab_id,clinic_id,number,title,due_on,source,priority,status,total)
        SELECT ?::uuid,?::uuid,n,'QA',current_date+n,'digital',CASE WHEN n=43 THEN 'urgent' ELSE 'normal' END,
            CASE WHEN n=42 THEN 'canceled' ELSE 'accepted' END,0 FROM generate_series(2,43) n RETURNING lab_id,id
    ) INSERT INTO order_lead_history(lab_id,order_id,revision,technician_id,lead_name,changed_by)
        SELECT lab_id,id,1,?,'QA',? FROM incoming",[$lab,$clinic,$supervisor['id'],$owner['id']]);
    $page=fn($n)=>orderLeadBoard($db,$supervisor,['page'=>$n]);
    $numbers=fn($n)=>array_column($page($n)['rows'],'number');
    checked($page(1)['count']===41&&$numbers(1)===[43,...range(2,20)]&&$numbers(2)===range(21,40)
        &&$numbers(3)===[41]&&$page(400)['page']===3,'Scope, urgency or pagination');
    $lastId=query($db,'SELECT id FROM orders WHERE lab_id=? AND number=41',[$lab])->fetchColumn();
    assignOrderLead($db,$owner,['id'=>$lastId,'lead_id'=>null,'revision'=>1]);
    checked($page(3)['page']===2&&$numbers(3)===range(21,40),'Last page remained blank after reassignment');
    echo "Lead queue OK. 41 open, urgent first, canceled excluded, last page after removal.\n";
} finally {
    $db->rollBack();
}
