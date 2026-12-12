<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots','stock-audit',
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
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Партии и исправления',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $id=stockWrite($db,$owner,'material',['name'=>'QA','sku'=>'ZR-01','unit'=>'г'])['id'];
    $receipt=fn($label,$qty,$cost)=>stockWrite($db,$owner,'stock-receipt',['material'=>$id,'quantity'=>$qty,'unit_cost'=>$cost,'lot'=>$label,'note'=>'QA']);
    $receipt('A','3','10.01');
    $receipt('B','1','30');
    $stock=fn()=>stockRead($db,$owner,'material',['id'=>$id]);
    $lots=fn()=>array_column($stock()['lots'],null,'label');
    $a=$lots()['A']['id'];
    $b=$lots()['B']['id'];
    $item=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Коронка','QA','шт.',450000) RETURNING id",[$lab])->fetchColumn();
    saveProductionTemplate($db,$owner,['id'=>$item,'steps'=>[['name'=>'Каркас','minutes'=>10,'technician_id'=>$tech,'material_id'=>$id,'quantity'=>'3']]]);
    $o=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,digital_source_ref) VALUES (?,?,1,'QA','DL-1234567890AB','Тест','digital','normal','accepted',current_date,900000,'self','QA')
        RETURNING *",[$lab,$clinic])->fetch();
    $ids=query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price,input_kind)
        SELECT ?::uuid,?::uuid,?::uuid,'Коронка',n::text,'','A2',1,450000,'digital'
        FROM generate_series(11,12) n RETURNING id::text",[$lab,$o['id'],$item])->fetchAll(PDO::FETCH_COLUMN);
    buildProductionPlan($db,$owner,$o,true);
    $order=$o['id'];
    $tasks=fn()=>productionTasks($db,$owner,$order);
    [$first,$second]=$tasks();
    $finish=fn($task,$lot)=>productionWrite($db,$owner,'production-finish',['id'=>$task,'order_id'=>$order,
        'minutes'=>'10','quantity'=>'3','lot_usage'=>[['lot_id'=>$lot,'quantity'=>'3']]]);
    $base=['order_id'=>$order,'task_id'=>$first['id']];
    $details=fn()=>readWorkspace($db,$owner,'usage-options',$base);
    $make=function(array $amounts) use ($base,$details) {
        $parts=[];
        $sum=0;
        foreach ($amounts as $lot=>$qty) {
            $parts[]=['lot_id'=>$lot,'quantity'=>$qty];
            $sum+=milliQuantity($qty);
        }
        return $base+['version'=>$details()['version'],'lot_usage'=>$parts,'quantity'=>str_replace(',','.',purchaseQuantity($sum)),
            'reason'=>'Сверка с биркой'];
    };
    $save=fn($data)=>applyChange($db,$owner,'usage-correct',$data);
    blocked($details,404);
    $finish($first['id'],$a);
    $techUser=['id'=>$tech,'role'=>'technician']+$owner;
    blocked(fn()=>usageOptions($db,$techUser,$base),403);
    blocked(fn()=>correctUsage($db,['role'=>'storekeeper']+$owner,$base),403);
    $other=query($db,"INSERT INTO labs(name) VALUES ('Тест соседней лаборатории') RETURNING id")->fetchColumn();
    blocked(fn()=>usageOptions($db,['lab_id'=>$other]+$owner,$base),404);
    $original=$details();
    checked($original['before'][0]['cost']===3003&&$stock()['reserved']===1000,'Original cost and outstanding reservation');
    $cmd=$make([$a=>'1.5']);
    blocked(fn()=>$save(['reason'=>'  ']+$cmd),422);
    blocked(fn()=>$save($make([$a=>'3'])),422);
    blocked(fn()=>$save(['quantity'=>'2']+$cmd),422);
    blocked(fn()=>$save($make([999999999=>'1'])),409);
    $outcome=$save($cmd);
    checked($outcome['revision']===1&&$outcome['allocations'][0]['quantity']===1500,'Reallocate to other crown');
    blocked(fn()=>$save($cmd),409);
    checked($stock()['reserved']===2500&&$tasks()[1]['reserved_quantity']===2500,'Reserve not aligned');
    blocked(fn()=>$save($make([$a=>'2'])),409);
    $save($make([$a=>'0.5',$b=>'1']));
    $current=$details();
    checked(array_column($current['before'],'quantity','label')===['A'=>500,'B'=>1000],'Split per lot');
    $save($make([$b=>'1']));
    checked($tasks()[1]['reserved_quantity']===3000&&$lots()['A']['remaining']===3000,'Returned quantity not allocated');
    $finish($second['id'],$a);
    $costs=fn()=>orderStockCost($db,$lab,$order);
    checked((int)$costs()[0]['known_cost']===6003&&$stock()['stock']===0,'Cost drift after fractional correction');
    productionWrite($db,$owner,'production-quality',['order_id'=>$order,'checked'=>true]);
    journalHandoff($db,$owner,['id'=>$order,'recipient'=>'QA','item_ids'=>$ids,'handed_on'=>journalToday()]);
    query($db,"UPDATE production_tasks SET equipment_cost_hour=0,labor_cost_hour=0 WHERE lab_id=?",[$lab]);
    query($db,"INSERT INTO documents(lab_id,order_id,number,kind,total,snapshot) VALUES (?,?,1,'invoice',900000,'{}')",[$lab,$order]);
    $finance=fn()=>profitability($db,$owner,['from'=>journalToday(),'to'=>journalToday(),'clinic'=>$clinic])['totals'];
    checked($finance()['profit']===893997,'Profit before correction');
    $receipt('Нет цены','2','');
    $unknown=$lots()['Нет цены']['id'];
    $save($make([$unknown=>'1']));
    checked($finance()['profit']===null&&(int)$costs()[0]['unknown_quantity']===1000,'Missing price hidden');
    $save($make([]));
    checked($finance()['profit']===896997&&(int)$costs()[0]['known_cost']===3003&&!(int)$costs()[0]['unknown_quantity'],'Residual unknown after reversal');
    $stale=$make([$b=>'0.5']);
    $hold=['material'=>$id,'lot_id'=>$b,'quarantined'=>true,'reason'=>'QA','revision'=>0];
    stockLotQuarantine($db,$owner,$hold);
    blocked(fn()=>$save($stale),409);
    blocked(fn()=>$save($make([$b=>'0.5'])),409);
    stockLotQuarantine($db,$owner,['revision'=>1,'quarantined'=>false]+$hold);
    $save($make([$b=>'0.5']));
    $audit=stockLotAudit($db,$owner,['material'=>$id,'lot_id'=>$b,'expected_remaining'=>500,'kind'=>'waste','quantity'=>'0.25','reason'=>'QA']);
    stockLotAudit($db,$owner,['material'=>$id,'lot_id'=>$b,'expected_remaining'=>250,'kind'=>'reverse','audit_id'=>$audit['id'],'reason'=>'QA']);
    $save($make([$b=>'1']));
    checked($finance()['profit']===893997&&$lots()['B']['remaining']===0,'Cost after waste and reversal');
    $scope=[$lab,$order];
    $history=usageHistory($db,$scope);
    ksort($history[6]['before_usage'][0]);
    ksort($original['before'][0]);
    checked(count($history)===7&&$history[0]['revision']===7&&$history[6]['before_usage']===$original['before'],'Immutable correction history');
    $used=productionLotHistory($db,$scope,false,'item_id');
    checked(count($used[$ids[0]])===1&&$used[$ids[0]][0]['label']==='B'&&!array_key_exists('cost',$used[$ids[0]][0])
        &&$used[$ids[1]][0]['label']==='A','Final lots per item without financial disclosure');
    $doc=query($db,"SELECT total,snapshot FROM documents WHERE lab_id=? AND order_id=?",$scope)->fetch();
    $charged=query($db,"SELECT sum(amount) FROM order_charges WHERE lab_id=? AND order_id=?",$scope)->fetchColumn();
    checked((int)$doc['total']===900000&&$doc['snapshot']==='{}'&&(int)$charged===900000&&visibleOrder($db,$owner,$order)['status']==='delivered',
        'Handoff, invoice or clinical amount changed');
    // A weight-based commercial row must be left intact after internal stock repair.
    query($db,"UPDATE operations SET billing_unit='gram',billing_quantity=1000,included=false,billing_amount=5000,rate=5000
        WHERE lab_id=? AND production_task_id=?",[$lab,$first['id']]);
    $penultimate=$make([$b=>'0.8']);
    blocked(fn()=>$save($penultimate),422);
    $save($penultimate+['keep_billing'=>true]);
    $commercial=query($db,'SELECT billing_quantity,billing_amount FROM operations WHERE lab_id=? AND production_task_id=?',
        [$lab,$first['id']])->fetch();
    checked($commercial['billing_quantity']===1000&&$commercial['billing_amount']===5000&&$details()['actual_quantity']===800,'Billing changed');
    checked($finance()['profit']===900000-(3003+2400),'Expected cost adjustment after sale');
    // A one-kopeck lot split over two half-gram entries cannot mint another kopeck.
    $receipt('Дробная','1','0.01');
    $one=$lots()['Дробная']['id'];
    $save($make([$one=>'0.5'])+['keep_billing'=>true]);
    stockLotAudit($db,$owner,['material'=>$id,'lot_id'=>$one,'expected_remaining'=>500,'kind'=>'waste','quantity'=>'0.5','reason'=>'QA']);
    $save($make([])+['keep_billing'=>true]);
    checked($lots()['Дробная']['remaining']===500,'Wrong fractional return');
    $save($make([$one=>'0.5'])+['keep_billing'=>true]);
    checked((int)$costs()[0]['known_cost']===3004,'Zero-value half should not erase the first half kopeck');
    echo "Usage OK. Two crowns, split, zero, stale/duplicate edits, quarantine, unknown cost, reserve recovery, corrections after delivery, 60.03 costs, 9000 unchanged.\n";
} finally {
    $db->rollBack();
}
