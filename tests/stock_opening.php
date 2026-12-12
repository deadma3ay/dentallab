<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots',
    'catalog','procurement','production','production-pause','order-costs','profitability','branches','doctors',
    'pricing','notifications','statement','trial-import'] as $name) require_once 'server/'.$name.'.php';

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
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест переноса',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $doctor=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Врач') RETURNING id",[$lab,$clinic])->fetchColumn();
    $run=fn($action,$input)=>trialAction($db,$owner,'trial-'.$action,$input);
    $history=['file'=>base64_encode(trialTemplate('csv',true)),'source'=>'ztl12','organization'=>'QA','as_of'=>'2025-04-30',
        'mapping'=>TRIAL_COLUMNS+TRIAL_EXTRA,'links'=>['clinic:K-01'=>$clinic],'format'=>'csv'];
    $load=fn()=>$run('confirm',$history+['version'=>$run('preview',$history)['version']])['number'];
    $batch=$load();
    $upload=['batch'=>$batch,'format'=>'csv','file'=>base64_encode(openingTemplate('csv')),'mapping'=>OPENING_COLUMNS];
    $rows=trialCsv(openingTemplate('csv'));
    $edit=static function(int $line,string $field,string $value) use($rows,$upload) {
        $rows[$line][array_search($field,array_keys(OPENING_COLUMNS),true)]=$value;
        return ['file'=>base64_encode(trialTableFile('csv',array_values($rows)))]+$upload;
    };
    $view=fn($input)=>$run('stock-preview',$input);
    $s=$view($upload);
    checked(!$s['errors']&&$s['groups'][0]['blocked']===750&&$s['groups'][0]['expected']===2250,'Snapshot '.json_encode($s['errors']));
    $xlsx=['file'=>base64_encode(openingTemplate('xlsx')),'format'=>'xlsx']+$upload;
    checked($s['groups']===$view($xlsx)['groups'],'CSV and XLSX differ');
    foreach ([[2,'free','3,001'],[2,'qty','5,249'],[2,'reserved','1'],[3,'qty','1.0001'],[3,'day','2025-05-01'],
        [3,'hold','?'],[3,'cost','-1'],[4,'lot','ZR-A'],[4,'unit','кг'],[4,'key','L-1'],[5,'operation','T-01'],
        [5,'order','O-01'],[5,'qty','-3'],[6,'received','4'],[6,'ref','']] as $p) {
        $bad=$view($edit(...$p));
        checked((bool)$bad['errors'],'Expected rejection '.json_encode($p));
        blocked(fn()=>$run('stock-save',$edit(...$p)+['version'=>$bad['version']]),409);
    }
    blocked(fn()=>openingInfo($db,['role'=>'administrator']+$owner,['batch'=>$batch]),403);
    $r=$run('stock-save',$upload+['version'=>$s['version']]);
    $state=['batch'=>$batch]+$r;
    $review=fn()=>$run('stock-review',$state);
    checked(count($review()['errors'])===1,'Missing task was accepted');
    $run('stock-discard',$state);
    blocked(fn()=>$review(),409);
    $r=$run('stock-save',$xlsx+['version'=>$view($xlsx)['version']]);
    $state=['batch'=>$batch]+$r;
    $review=fn()=>$run('stock-review',$state);
    checked($r['revision']===2&&!query($db,'SELECT 1 FROM materials WHERE lab_id=?',[$lab])->fetchColumn(),'Trial touched stock');
    $mid=stockWrite($db,$owner,'material',['name'=>'Цирконий','sku'=>'QA-ZR','unit'=>'г'])['id'];
    $makeRoute=fn($quantity)=>json_encode(normalizeProductionSteps($db,$owner,[
        ['name'=>'Моделирование','minutes'=>12,'material_id'=>$mid,'quantity'=>$quantity]]));
    $cat=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price,production_template)
        VALUES (?,'Мост','BR','шт.',840000,?) RETURNING id",[$lab,$makeRoute('1')])->fetchColumn();
    $day=fn($n)=>date('Y-m-d',strtotime(journalToday().' +'.$n.' days'));
    $cmd=['batch'=>$batch,'key'=>'O-02','clinic'=>$clinic,'doctor_id'=>$doctor,'due_on'=>$day(5),
        'handover_mode'=>'self','reason'=>'Проверен резерв','works'=>[
            ['key'=>'I-02','catalog_id'=>$cat,'kind'=>'bridge','teeth'=>['14','15','16'],'shade'=>'A2',
             'source'=>'digital','steps'=>[['key'=>'T-04','technician_id'=>$tech,'due_on'=>$day(1)]]]],
        'visits'=>[['key'=>'F-02','operation'=>'T-04','mode'=>'digital','contact'=>'Стойка',
            'visit_date'=>$day(2),'window_from'=>'10:00','window_to'=>'11:00']]];
    blocked(fn()=>$run('resume-preview',$cmd),409);
    query($db,'UPDATE catalog_items SET production_template=? WHERE id=?',[$makeRoute('1.5'),$cat]);
    // Same operation key, two independent reserves and units. Keep the original
    // single-material migration below as a separate regression case.
    $db->exec('SAVEPOINT multi_opening');
    $run('stock-discard',$state);
    $extraRows=array_values($rows);
    foreach ([2,3,5] as $n) {
        $extra=$rows[$n];
        $extra[1].='-EX';
        $extra[2]='QA-SP';
        $extra[3]='мл';
        $extra[5]='0,75';
        if ($n===2) {
            $extra[4]='Праймер';
            $extra[6]='0,75';
            $extra[7]='0';
        }
        $extraRows[]=$extra;
    }
    $two=['file'=>base64_encode(trialTableFile('csv',$extraRows))]+$upload;
    $check=$view($two);
    checked(!$check['errors']&&count($check['groups'])===2,'Two SKU upload '.json_encode($check['errors']));
    $duplicate=end($extraRows);
    $duplicate[1].='-DUP';
    $again=['file'=>base64_encode(trialTableFile('csv',[...$extraRows,$duplicate]))]+$upload;
    checked((bool)$view($again)['errors'],'Duplicate reserve accepted');
    $dualState=['batch'=>$batch]+$run('stock-save',$two+['version'=>$check['version']]);
    $secondMaterial=stockWrite($db,$owner,'material',['name'=>'Праймер','sku'=>'QA-SP','unit'=>'мл'])['id'];
    blocked(fn()=>$run('resume-preview',$cmd),409);
    $template=json_decode($makeRoute('1.5'),true);
    $template[0]['extra_materials']=[['material_id'=>$secondMaterial,'quantity'=>750]];
    query($db,'UPDATE catalog_items SET production_template=? WHERE id=?',[json_encode($template),$cat]);
    $dualCard=$run('resume-preview',$cmd);
    checked(count($dualCard['opening'])===2,'Opening plan lacks alternate supply');
    $dualId=$run('resume-confirm',$cmd+['version'=>$dualCard['version'],'verified'=>true])['id'];
    $reviewBoth=$run('stock-review',$dualState);
    checked(!$reviewBoth['errors'],'Two material review '.json_encode($reviewBoth['errors']));
    $run('stock-apply',$dualState+['verified'=>true,'reason'=>'Сверка обоих материалов','version'=>$reviewBoth['version']]);
    $opened=query($db,'SELECT material_id,reserved_quantity FROM dental_production_demands WHERE lab_id=? AND order_id=?',
        [$lab,$dualId])->fetchAll(PDO::FETCH_KEY_PAIR);
    checked(count($opened)===2&&$opened[$mid]===1500&&$opened[$secondMaterial]===750,'Balances by SKU on resumed task');
    $db->exec('ROLLBACK TO SAVEPOINT multi_opening');
    echo "Opening multi OK. T-04, 1500 and 750 reserved, duplicate and mismatch refused.\n";
    $card=$run('resume-preview',$cmd);
    checked($card['opening'][0]['qty']===1500,'Missing opening reserve notice');
    $id=$run('resume-confirm',$cmd+['version'=>$card['version'],'verified'=>true])['id'];
    $plan=$review();
    checked(!$plan['errors']&&$plan['items'][0]['free']===3000,'Wrong preview '.json_encode($plan['errors']));
    $decision=$state+['version'=>$plan['version'],'verified'=>true,'reason'=>'Сверка с кладовщиком'];
    blocked(fn()=>$run('stock-apply',['verified'=>false]+$decision),422);
    // A competing order arrives after preview. Its higher priority cannot steal a historical hold.
    $urgent=createOrder($db,$owner,['title'=>'Вне очереди','clinic'=>$clinic,'doctor_id'=>$doctor,'source'=>'digital',
        'priority'=>'urgent','items'=>[['catalog_id'=>$cat,'quantity'=>3]],'due_on'=>$day(1)])['id'];
    query($db,"UPDATE orders SET status='accepted' WHERE id=?",[$urgent]);
    buildProductionPlan($db,$owner,visibleOrder($db,$owner,$urgent),true);
    blocked(fn()=>$run('stock-apply',$decision),409);
    checked(stockMaterial($db,$lab,$mid)['stock']===0,'Stale preview wrote stock');
    $plan=$review();
    $p=$plan['items'][0];
    checked($p['reserved']===4500&&$p['free']===0&&$p['short']===1500,'Competing reservation preview');
    $decision['version']=$plan['version'];
    $run('stock-apply',$decision);
    blocked(fn()=>$run('stock-apply',$decision),409);
    blocked(fn()=>$run('stock-discard',$state),409);
    $balance=fn()=>stockMaterial($db,$lab,$mid);
    $m=$balance();
    checked($m['stock']===5250&&$m['reserved']===4500&&usableStock($m)===4500,'Imported stock');
    $tasks=query($db,'SELECT order_id,reserved_quantity FROM production_tasks WHERE lab_id=?',[$lab])->fetchAll(PDO::FETCH_KEY_PAIR);
    checked($tasks[$id]===1500&&$tasks[$urgent]===3000,'Wrong reserve priority');
    $purchase=query($db,"SELECT * FROM purchase_orders WHERE lab_id=? AND status='ordered'",[$lab])->fetch();
    checked($purchase['quantity']===3000&&$purchase['received']===750&&$purchase['legacy_reference']==='З-013','PO');
    checked(!query($db,"SELECT 1 FROM purchase_orders WHERE lab_id=? AND status='draft'",[$lab])->fetchColumn(),'Duplicated expected stock');
    $lots=query($db,"SELECT label,unit_cost,remaining,quarantined,(received_at AT TIME ZONE 'Asia/Yekaterinburg')::date AS day
        FROM stock_lots WHERE lab_id=? ORDER BY label",[$lab])->fetchAll();
    checked(count($lots)===2&&$lots[0]['unit_cost']===12050&&$lots[0]['day']==='2025-03-10'&&$lots[1]['quarantined'],'Lot metadata');
    $count=fn($table)=>(int)query($db,"SELECT count(*) FROM $table WHERE lab_id=?",[$lab])->fetchColumn();
    checked($count('stock_lot_reviews')===1&&$count('stock_movement_lots')===2&&!$count('order_charges')&&!$count('payments'),'Side effects');
    $run('rollback',['number'=>$batch]);
    $reloaded=['batch'=>$load()]+$upload;
    $r=$run('stock-save',$reloaded+['version'=>$view($reloaded)['version']]);
    $repeat=$run('stock-review',['batch'=>$reloaded['batch']]+$r);
    checked(count($repeat['errors'])===1&&str_contains($repeat['errors'][0]['reason'],'уже принят'),'Rollback allowed double opening');
    checked($m===$balance(),'Rollback changed production stock');
    // New SKU with no existing material, no cost, and a lot that expired since the cut-off.
    $rows=trialCsv(openingTemplate('csv'));
    $new=[$rows[1],$rows[2],$rows[3]];
    $new[1][1]='M-2';
    $new[1][2]=$new[2][2]='FRESH';
    $new[1][5]=$new[1][7]='4.5';
    $new[1][6]='0';
    $new[2][10]='2025-05-01';
    $new[2][11]='';
    $run('stock-discard',['batch'=>$reloaded['batch']]+$r);
    $newInput=['file'=>base64_encode(trialTableFile('csv',$new))]+$reloaded;
    $saved=$run('stock-save',$newInput+['version'=>$view($newInput)['version']]);
    $request=['batch'=>$reloaded['batch']]+$saved;
    $newPlan=$run('stock-review',$request);
    $i=$newPlan['items'][0];
    checked(!$newPlan['errors']&&$i['blocked']===4500&&$i['unknown']===1&&!$i['free']&&!$i['material'],'Aged lot');
    $run('stock-apply',$request+['version'=>$newPlan['version'],'verified'=>true,'reason'=>'Проверен срок']);
    $fresh=query($db,"SELECT m.stock,m.reserved,l.quarantined,l.unit_cost FROM materials m JOIN stock_lots l
        ON l.lab_id=m.lab_id AND l.material_id=m.id WHERE m.lab_id=? AND m.sku='FRESH'",[$lab])->fetch();
    checked($fresh['stock']===4500&&!$fresh['reserved']&&$fresh['quarantined']&&$fresh['unit_cost']===null,'Unknown price or expired lot');
    echo "Opening OK: CSV/XLSX, 15 rejections, stage, missing/stale/short, 5250 stock, 750 quarantine, 1500 protected + 3000 urgent, 2250 expected, rollback and replay.\n";
} finally {
    $db->rollBack();
}
