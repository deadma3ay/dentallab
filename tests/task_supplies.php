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
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Несколько материалов',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $worker=['role'=>'technician','id'=>$tech]+$owner;
    $material=fn($sku,$unit)=>stockWrite($db,$owner,'material',
        ['name'=>$sku,'sku'=>$sku,'unit'=>$unit,'minimum'=>0,'target'=>0])['id'];
    $a=$material('Zr','г');
    $b=$material('Primer','мл');
    $c=$material('Pin','шт.');
    $receipt=fn($id,$lot,$qty,$cost)=>stockWrite($db,$owner,'stock-receipt',
        ['material'=>$id,'quantity'=>$qty,'unit_cost'=>$cost,'lot'=>$lot,'note'=>'QA']);
    $receipt($a,'A','2','10');
    $receipt($b,'B1','0.25','20');
    $item=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Коронка','QA','шт.',450000) RETURNING id",[$lab])->fetchColumn();
    $step=['name'=>'Каркас','minutes'=>10,'technician_id'=>$tech,'material_id'=>$a,'quantity'=>'2',
        'labor_cost_hour'=>'60','equipment_cost_hour'=>'0',
        'extra_materials'=>[['material_id'=>$b,'quantity'=>'1'],['material_id'=>$c,'quantity'=>'1']]];
    $save=fn($s)=>saveProductionTemplate($db,$owner,['id'=>$item,'steps'=>[$s]]);
    blocked(fn()=>$save(['extra_materials'=>[['material_id'=>$a,'quantity'=>'1']]]+$step),422);
    blocked(fn()=>$save(['extra_materials'=>array_fill(0,2,$step['extra_materials'][0])]+$step),422);
    $foreign=query($db,"INSERT INTO labs(name) VALUES ('Other') RETURNING id")->fetchColumn();
    $foreignId=query($db,"INSERT INTO materials(lab_id,sku,name,unit,minimum,target) VALUES (?,'Other','Other','г',0,0) RETURNING id",[$foreign])->fetchColumn();
    blocked(fn()=>$save(['extra_materials'=>[['material_id'=>$foreignId,'quantity'=>'1']]]+$step),404);
    $save($step);
    $o=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,digital_source_ref) VALUES (?,?,1,'QA','DL-1234567890AB','Тест','digital','normal','accepted',current_date,450000,'self','QA')
        RETURNING *",[$lab,$clinic])->fetch();
    $order=$o['id'];
    $scope=[$lab,$order];
    $itemId=query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price,input_kind)
        VALUES (?,?,?,'Коронка','11','','A2',1,450000,'digital') RETURNING id::text",[...$scope,$item])->fetchColumn();
    buildProductionPlan($db,$owner,$o,true);
    $tasks=fn()=>productionTasks($db,$owner,$order);
    $task=fn()=>$tasks()[0];
    $row=$task();
    $tid=$row['id'];
    $base=['order_id'=>$order,'id'=>$tid];
    $command=fn($action,$args=[])=>productionWrite($db,$owner,'production-'.$action,$args+$base);
    $stocks=fn()=>query($db,"SELECT sku,stock,reserved FROM materials WHERE lab_id=? ORDER BY sku",[$lab])->fetchAll();
    $queue=fn()=>readWorkspace($db,$worker,'production-queue',['order'=>$order]);
    checked(count($queue())===1&&count($row['extra_materials'])===2,'Extra materials split task');
    checked(!str_contains(json_encode($queue()),'cost_unit'),'Worker sees price');
    checked($row['reserved_quantity']===2000&&array_column($row['extra_materials'],'reserved_quantity')===[250,0],'Partial reservation');
    checked((int)productionMaterialQueue($db,$lab,$b)[0]['missing']===750,'Short demand not visible');
    $gaps=fn()=>orderSupplyGaps($db,$owner,[$order])[$tid]??[];
    checked(array_column($gaps(),'missing')===[750,1000],'Independent shortage of both extra supplies');
    checked((int)query($db,"SELECT count(*) FROM purchase_orders WHERE lab_id=? AND status='draft'",[$lab])->fetchColumn()===2,'Expected two purchase drafts');
    blocked(fn()=>$command('start'),409);
    $receipt($b,'B2','1.25','20');
    checked(array_column($gaps(),'material_id')===[$c],'Only the remaining shortage stays in the order');
    $notices=fn()=>(int)query($db,"SELECT count(*) FROM notifications WHERE lab_id=? AND type='task_material_reserved'",[$lab])->fetchColumn();
    checked($notices()===0,'Premature task notice');
    $receipt($c,'C','2','5');
    checked(!$gaps(),'The last receipt clears the warning');
    checked($notices()===1&&array_column($task()['extra_materials'],'reserved_quantity')===[1000,1000],'All components covered');
    $change=['material_revision'=>0,'previous_material_id'=>$b,'material_id'=>$b,'quantity'=>'0.8','reason'=>'QA'];
    blocked(fn()=>$command('material-change',['material_id'=>$a]+$change),422);
    $command('material-change',$change);
    blocked(fn()=>$command('material-change',$change),409);
    checked($task()['reserved_quantity']===2000&&array_column($task()['extra_materials'],'reserved_quantity')===[800,1000],'Only revised material affected');
    $lot=$task()['extra_materials'][0]['available_lots'][1]['id'];
    $hold=['material'=>$b,'lot_id'=>$lot,'reason'=>'QA','revision'=>0,'quarantined'=>true];
    stockLotQuarantine($db,$owner,$hold);
    checked($task()['extra_materials'][0]['reserved_quantity']===250,'Quarantine must release extra material');
    blocked(fn()=>$command('start',['material_revision'=>1]),409);
    stockLotQuarantine($db,$owner,['revision'=>1,'quarantined'=>false]+$hold);
    $command('start',['material_revision'=>1]);
    $request=fn($mid,$qty)=>productionWrite($db,$worker,'production-reserve-request',$base+
        ['material_id'=>$mid,'quantity'=>$qty,'reason'=>'More','material_revision'=>1]);
    $bAsk=$request($b,'0.2');
    $cAsk=$request($c,'1');
    $command('reserve-review',['material_id'=>$b,'request_id'=>$bAsk['id'],'material_revision'=>1,'decision'=>'approved']);
    $command('reserve-review',['material_id'=>$c,'request_id'=>$cAsk['id'],'material_revision'=>2,'decision'=>'rejected','note'=>'QA']);
    checked(array_column($task()['extra_materials'],'required_quantity')===[1000,1000],'Wrong additional reserve');
    $before=$stocks();
    $finish=['material_revision'=>2,'minutes'=>'10','quantity'=>'1.5'];
    blocked(fn()=>$command('finish',$finish),409);
    $lots=array_column($task()['extra_materials'][0]['available_lots'],'id','label');
    $bReport=['material_id'=>$b,'quantity'=>'1','lot_usage'=>[['lot_id'=>$lots['B1'],'quantity'=>'0.25'],['lot_id'=>$lots['B2'],'quantity'=>'0.75']]];
    $cReport=['material_id'=>$c,'quantity'=>'0'];
    $bad=$bReport;
    $bad['lot_usage'][1]['lot_id']=$row['available_lots'][0]['id'];
    blocked(fn()=>$command('finish',$finish+['extra_materials'=>[$bad,$cReport]]),409);
    blocked(fn()=>$command('finish',$finish+['extra_materials'=>[$bReport,$bReport]]),422);
    checked($before===$stocks()&&!$task()['finished_at']&&$task()['started_at'],'Partial consumption on error');
    blocked(fn()=>$command('finish',$finish+['extra_materials'=>[$cReport,$bReport+['usage_origin'=>'norm']]]),422);
    blocked(fn()=>$command('finish',$finish+['extra_materials'=>[$cReport+['usage_origin'=>'runs'],$bReport]]),422);
    checked($before===$stocks()&&!$task()['finished_at'],'Incorrect origin partially applied');
    $finish['extra_materials']=[$cReport,$bReport+['usage_origin'=>'measured']];
    $command('finish',$finish);
    blocked(fn()=>$command('finish',$finish),409);
    $ops=query($db,'SELECT * FROM operations WHERE lab_id=? AND order_id=?',$scope)->fetchAll();
    checked(count($ops)===1&&$ops[0]['minutes']===10&&count($task()['used_lots'])===3,'A single labor operation with 3 lots');
    checked(array_column($task()['extra_materials'],'actual_quantity')===[1000,0]&&array_sum(array_column($stocks(),'reserved'))===0,'Actual per material');
    checked($task()['usage_origin']==='declared'&&array_column($task()['extra_materials'],'usage_origin')===['measured','declared'],
        'Source must follow the material even when lines are reordered');
    $costs=fn()=>orderCosts($db,$lab,visibleOrder($db,$owner,$order)+['invoice_total'=>false,
        'material_costs'=>orderStockCost($db,$lab,$order),'tasks'=>$tasks()]);
    checked($costs()['actual_total']===4500&&(int)$costs()['categories']['labor']['planned']===1000
        &&$costs()['gaps']['material_planned']===1&&(int)$costs()['material_extra_planned']===400,'Cost split');
    $opt=['order_id'=>$order,'task_id'=>$tid,'material_id'=>$b];
    $state=usageOptions($db,$owner,$opt);
    correctUsage($db,$owner,$opt+['version'=>$state['version'],'quantity'=>'0.5','reason'=>'Verified',
        'lot_usage'=>[['lot_id'=>$lots['B2'],'quantity'=>'0.5']]]);
    $movements=stockRead($db,$owner,'material',['id'=>$b])['movements'];
    $manual=array_values(array_filter($movements,fn($m)=>$m['kind']==='consume'&&!$m['correction_revision']));
    checked(count($manual)===1&&$manual[0]['manual_origin']==='measured','Original measurement missing');
    checked(!array_filter($movements,fn($m)=>$m['correction_revision']&&$m['manual_origin']),'Correction marked as measured');
    checked(usageHistory($db,$scope)[0]['material_id']===$b,'Wrong corrected material');
    checked($costs()['actual_total']===3500&&$task()['actual_quantity']===1500&&$task()['extra_materials'][0]['actual_quantity']===500,'Extra correction cost');
    $repeat=['item_id'=>$itemId,'review_task'=>$tid,'step_id'=>$tid,'minutes'=>5,'reason'=>'QC','quantity'=>'0.2'];
    blocked(fn()=>$command('rework',$repeat),422);
    $command('rework',$repeat+['repeat_'.$b=>'0.25','repeat_'.$c=>'0']);
    checked(count($tasks())===2&&$tasks()[1]['reserved_quantity']===200&&$tasks()[1]['extra_materials'][0]['reserved_quantity']===250,'Rework quantities');
    checked(visibleOrder($db,$owner,$order)['total']===450000,'Clinical total changed');
    $rework=$tasks()[1];
    $adjust=fn($changes)=>productionWrite($db,$owner,'production-material-change',
        $changes+['id'=>$rework['id'],'order_id'=>$order,'reason'=>'Rework']);
    $adjust(['material_id'=>$c,'add_supply'=>true,'material_revision'=>0,'quantity'=>'1']);
    checked(array_column($tasks()[1]['extra_materials'],'reserved_quantity')===[250,1000],'Add supply after planning');
    $adjust(['previous_material_id'=>$c,'material_id'=>'','material_revision'=>1]);
    checked(array_column($tasks()[1]['extra_materials'],'reserved_quantity')===[250],'Remove one supply');
    query($db,"UPDATE orders SET status='canceled' WHERE lab_id=? AND id=?",$scope);
    releaseOrderStock($db,$owner,$order);
    clearTaskReserves($db,$scope);
    checked(!array_sum(array_column($stocks(),'reserved'))&&$tasks()[1]['extra_materials'][0]['reserved_quantity']===0
        &&$tasks()[0]['extra_materials'][0]['actual_quantity']===500,'Cancellation modified consumption');
    // Outside the fixed-price journal, only the primary material is billed.
    $save(['quantity'=>'0.25','extra_materials'=>[['material_id'=>$b,'quantity'=>'0.25']],
        'billing_unit'=>'gram','billing_rate'=>'100','billing_included'=>false]+$step);
    $weighted=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,doctor,source,priority,status,due_on,total,
        digital_source_ref) VALUES (?,?,2,'QA','Тест','digital','normal','accepted',current_date,0,'QA') RETURNING *",[$lab,$clinic])->fetch();
    query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price)
        VALUES (?,?,?,'Коронка','11','','A2',2,0)",[$lab,$weighted['id'],$item]);
    buildProductionPlan($db,$owner,$weighted,true);
    $wt=productionTasks($db,$owner,$weighted['id'])[0];
    checked($wt['required_quantity']===500&&$wt['extra_materials'][0]['required_quantity']===500,'Quantity scaling');
    productionWrite($db,$owner,'production-finish',['order_id'=>$weighted['id'],'id'=>$wt['id'],'minutes'=>20,
        'quantity'=>'0.3','extra_materials'=>[['material_id'=>$b,'quantity'=>'0.5',
            'lot_usage'=>[['lot_id'=>$lots['B2'],'quantity'=>'0.5']]]]]);
    checked((int)visibleOrder($db,$owner,$weighted['id'])['total']===3000,'Commercial charge used additional volume');
    $scope=['order_id'=>$weighted['id'],'task_id'=>$wt['id']];
    checked(usageOptions($db,$owner,$scope)['billed']===300&&usageOptions($db,$owner,$scope+['material_id'=>$b])['billed']===null,
        'Incorrect commercial scope during correction');
    checked($tasks()[0]['extra_materials'][0]['usage_origin']==='measured','Usage source lost');
    checked(productionTasks($db,$owner,$weighted['id'])[0]['extra_materials'][0]['usage_origin']==='norm','Missing norm on extra material');
    echo "Multi OK. 3 SKUs, 1 task, shortage, holds, approvals, split lots, atomic finish, 45 to 35 RUB, rework.\n";
} finally { $db->rollBack(); }
