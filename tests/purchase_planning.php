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
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест переноса',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $purchaser=['role'=>'purchaser','id'=>$newUser('purchaser')]+$owner;
    $today=journalToday();
    $soon=date('Y-m-d',strtotime($today.' +1 day'));
    $later=date('Y-m-d',strtotime($today.' +2 days'));
    $material=['available'=>3000,'minimum'=>2000,'target'=>12000,'pack_quantity'=>5000];
    $eta=['remaining'=>4000,'status'=>'invoiced','expected_on'=>$soon];
    $job=fn($day,$qty,$n=1)=>['number'=>$n,'urgent'=>false,'need_by'=>$day,'missing'=>$qty];
    $plan=fn($changes=[])=>purchaseCoverage($material,[$job($soon,9000)],[$changes+$eta],$today);
    $covered=$plan();
    checked($covered['shortage']===4000&&$covered['required']===5000&&$covered['additional']===5000,'9+2-3-4 rounded to 5');
    foreach ([['expected_on'=>null],['status'=>'prepared'],['expected_on'=>'2020-01-01'],['expected_on'=>$later]] as $change) {
        $risk=$plan($change);
        checked(!$risk['confirmed']&&$risk['required']===10000&&$risk['review']===3000&&$risk['additional']===5000,'Uncertain supply');
    }
    $two=purchaseCoverage($material,[$job($soon,5000),$job($later,4000,2)],[['expected_on'=>$later,'remaining'=>9000]+$eta],$today);
    checked($two['shortage']===4000&&$two['need_by']===$soon&&!$two['additional'],'Peak before later receipt');
    checked(roundSupplyQuantity(0,100)===0&&roundSupplyQuantity(375,125)===375&&roundSupplyQuantity(376,125)===500
        &&roundSupplyQuantity(-20,25)===0,'Integer rounding');
    $supplier=procurementWrite($db,$owner,'supplier',['name'=>'QA','email'=>'supplier@example.test'])['id'];
    $id=stockWrite($db,$owner,'material',['name'=>'QA','sku'=>'QA-1','unit'=>'г','minimum'=>'2','target'=>'4'])['id'];
    $save=fn($who,$data)=>procurementWrite($db,$who,'supplier-material',$data+['supplier_id'=>$supplier,'material_id'=>$id,
        'preferred'=>true,'supplier_sku'=>'QA','unit_price'=>'100']);
    $draft=fn()=>query($db,"SELECT quantity FROM purchase_orders WHERE lab_id=? AND material_id=? AND status='draft'",[$lab,$id])->fetchColumn();
    $alerts=fn()=>procurementRead($db,$purchaser,'purchase-workspace',[])['alerts'][0];
    $save($owner,[]);
    checked($draft()===4000,'Existing target');
    $first=preparePurchase($db,$lab,$supplier);
    $arrival=fn($who,$revision,$when)=>procurementWrite($db,$who,'purchase-arrival',
        ['id'=>$first,'expected_on'=>$when,'revision'=>$revision,'note'=>'Ответ поставщика']);
    blocked(fn()=>$arrival($owner,0,$today),409);
    checked(!$alerts()['confirmed']&&$alerts()['unconfirmed']===4000&&!$draft(),'Draft is not supply or a second order');
    $needs=[$id=>[$today=>3000]];
    $materialDate=fn($requirements)=>readinessMaterials($db,$lab,$requirements)['material_expected_on'];
    checked($materialDate($needs)===null,'Prepared list does not supply a new draft');
    procurementWrite($db,$purchaser,'purchase-sent',['id'=>$first]);
    blocked(fn()=>$arrival(['role'=>'storekeeper']+$owner,0,$today),403);
    blocked(fn()=>$arrival($owner,0,'2020-01-01'),422);
    $arrival($purchaser,0,$today);
    checked($materialDate($needs)===$today,'Only the confirmed date is shown for the draft');
    checked($materialDate([$id=>[$today=>5000]])===null,'Confirmed quantity must cover the whole draft');
    blocked(fn()=>$arrival($owner,0,$later),409);
    checked($alerts()['confirmed']===4000&&!$alerts()['shortage'],'Confirmed on time');
    $arrival($owner,1,'');
    checked($materialDate($needs)===null,'Withdrawal clears the date');
    checked($alerts()['unconfirmed']===4000,'Promise withdrawn');
    $arrival($purchaser,2,$today);
    $history=procurementRead($db,$owner,'purchase-batch',['id'=>$first])['arrival_history'];
    checked(array_column($history,'expected_on')===[$today,null,$today],'Audit dates');
    $db->exec('SAVEPOINT multi_material_forecast');
    $extra=stockWrite($db,$owner,'material',['name'=>'QA2','sku'=>'QA-2','unit'=>'г','minimum'=>'1','target'=>'3'])['id'];
    $save($owner,['material_id'=>$extra]);
    $second=preparePurchase($db,$lab,$supplier);
    procurementWrite($db,$purchaser,'purchase-sent',['id'=>$second]);
    $both=$needs+[$extra=>[$today=>2000]];
    checked($materialDate($both)===null,'A dated supply for only one material is insufficient');
    procurementWrite($db,$purchaser,'purchase-arrival',
        ['id'=>$second,'expected_on'=>$later,'revision'=>0,'note'=>'Остальные материалы']);
    checked($materialDate($both)===$later,'Both materials are covered only by the last delivery');
    $db->exec('ROLLBACK TO multi_material_forecast');
    $save($owner,['pack_quantity'=>'5','auto_limit'=>'5']);
    blocked(fn()=>$save($owner,['pack_quantity'=>'0']),422);
    $item=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Коронка','QA','шт.',450000) RETURNING id",[$lab])->fetchColumn();
    saveProductionTemplate($db,$owner,['id'=>$item,'steps'=>[['name'=>'Каркас','minutes'=>10,'technician_id'=>$tech,'material_id'=>$id,'quantity'=>'3']]]);
    $o=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,digital_source_ref) VALUES (?,?,1,'QA','DL-1234567890AB','Тест','digital','normal','accepted',current_date,900000,'self','QA')
        RETURNING *",[$lab,$clinic])->fetch();
    $ids=query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price,input_kind)
        SELECT ?::uuid,?::uuid,?::uuid,'Коронка',n::text,'','A2',1,450000,'digital'
        FROM generate_series(11,12) n RETURNING id::text",[$lab,$o['id'],$item])->fetchAll(PDO::FETCH_COLUMN);
    buildProductionPlan($db,$owner,$o,true);
    checked($materialDate($needs)===null,'The current queue has priority over the unaccepted draft');
    checked($alerts()['production_deficit']===6000&&$alerts()['required']===5000&&$draft()===5000,'Demand after confirmation');
    [$head,$tail]=array_column(productionMaterialQueue($db,$lab,$id),'id');
    $gaps=fn($user)=>orderSupplyGaps($db,$user,[$o['id']]);
    $front=['role'=>'administrator']+$owner;
    $status=$gaps($owner);
    checked($status[$head][0]['expected_on']===$today&&$status[$head][0]['deliveries'][0]['id']===$first
        &&$status[$head][0]['scheduled']===3000&&$status[$tail][0]['scheduled']===1000
        &&$status[$tail][0]['expected_on']===null,'The same four grams must not promise two three-gram crowns');
    checked(array_keys($gaps($front)[$head][0])===['need_by','expected_on']&&$gaps($front)[$head][0]['expected_on']===$today
        &&!$gaps(['role'=>'clinic']+$owner),'Only task-level timing at reception');
    $page=readWorkspace($db,$owner,'orders',['status'=>'attention']);
    checked(count($page['rows'])===1&&$page['rows'][0]['office_action']==='stock','Owner sees unresolved stock');
    checked(!readWorkspace($db,$front,'orders',['status'=>'attention'])['count'],'Administrator cannot resolve stock');
    $save($purchaser,['pack_quantity'=>'2.5']);
    $saved=stockRead($db,$purchaser,'material',['id'=>$id])['suppliers'][0];
    checked(!$saved['auto_limit']&&$saved['pack_quantity']===2500,'Pack change must clear owner limits');
    $second=preparePurchase($db,$lab,$supplier);
    checked($gaps($owner)[$tail][0]['expected_on']===null,'Prepared list does not cover the shortage');
    $db->exec('SAVEPOINT test_arrivals');
    procurementWrite($db,$purchaser,'purchase-sent',['id'=>$second]);
    procurementWrite($db,$purchaser,'purchase-arrival',['id'=>$second,'expected_on'=>$later,'revision'=>0,'note'=>'Остаток']);
    $last=$gaps($owner)[$tail][0];
    checked($last['expected_on']===$later&&$last['expected_on']>$last['need_by']
        &&array_column($last['deliveries'],'amount')===[1000,2000],'Two deliveries combine only on the later date');
    // The later urgent order gets 3 of today's 4 grams first. Only one gram
    // reaches the two earlier crowns. There is also a 2 gram safety minimum.
    $urgent=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,digital_source_ref) VALUES (?,?,2,'Private order','DL-1234567890AC','Private doctor','digital','urgent',
        'accepted',?,450000,'self','QA') RETURNING *",[$lab,$clinic,$later])->fetch();
    query($db,"INSERT INTO order_items(lab_id,order_id,catalog_item_id,name,teeth,material,shade,quantity,unit_price,input_kind)
        VALUES (?,?,?,'Коронка','21','','A2',1,450000,'digital')",[$lab,$urgent['id'],$item]);
    buildProductionPlan($db,$owner,$urgent,true);
    $risk=$alerts();
    checked($risk['shortage']===7000,'Urgent order consumes the first 3 g even when its deadline is later');
    checked($risk['need_by']===$today&&$risk['ahead']===3000&&$risk['demand']===9000
        &&$risk['additional']===2500&&$risk['required']===7500,'Deadline, pack and new order stay separate');
    $list=$risk['waiting_orders'];
    checked(array_column($list,'number')===[2,1]&&$list[0]['urgent']&&!$list[1]['urgent']
        &&array_column($list,'missing')===[3000,6000]&&array_column($list,'late')===[0,5000]
        &&array_column($list,'unconfirmed')===[0,0],'One row per order in reservation order');
    checked(!array_column($list,'id')&&!str_contains(json_encode($list),'Private'),'No order links or personal data for purchasing');
    $links=procurementRead($db,$owner,'purchase-workspace',[])['alerts'][0]['waiting_orders'];
    checked(array_column($links,'id')===[$urgent['id'],$o['id']],'Only owner links to waiting orders');
    checked(array_sum(array_map(static fn($task)=>array_sum(array_column(array_filter($task[0]['deliveries'],
        static fn($l)=>$l['expected_on']===$later),'amount')),$gaps($owner)))===5000,'Same late amount in order and purchasing');
    echo "PASS urgent queue, earlier deadline, two deliveries, no duplicate request, purchaser privacy\n";
    $db->exec('ROLLBACK TO test_arrivals');
    $save($owner,['pack_quantity'=>'7']);
    $batch=procurementRead($db,$owner,'purchase-batch',['id'=>$second]);
    checked((int)$batch['amount']===50000&&str_contains($batch['message'],'5 г (2 уп. по 2,5 г)'),'Frozen pack, amount and letter');
    checked(!preparePurchase($db,$lab,$supplier)&&!$draft(),'No duplicate order');
    procurementWrite($db,$purchaser,'purchase-cancel',['id'=>$second]);
    checked($draft()===7000,'Cancellation restores uncovered quantity in new packs');
    $itemId=purchaseLines($db,$lab,$first)[0]['id'];
    procurementWrite($db,$owner,'supplier-invoice',['id'=>$first,'invoice_number'=>'QA-1',
        'invoice_date'=>$today,'invoice_amount'=>'400','invoice_prices'=>[$itemId=>'100'],'invoice_extra'=>'0']);
    procurementWrite($db,$owner,'purchase-paid',['id'=>$first,'paid_on'=>$today,'payment_reference'=>'QA-test']);
    $receipt=['id'=>$first,'waybill_number'=>'QA-2','waybill_date'=>$today,'checked'=>true,
        'quantities'=>[$itemId=>'1.5'],'lots'=>[$itemId=>['lot'=>'QA','unit_cost'=>'100']]];
    procurementWrite($db,$owner,'purchase-check',$receipt);
    blocked(fn()=>procurementWrite($db,$owner,'purchase-check',$receipt),409);
    checked(!$alerts()['confirmed']&&$alerts()['unconfirmed']===2500&&$alerts()['production_deficit']===4500,
        'Partial receipt released tasks but remaining goods require a new date');
    checked($alerts()['waiting_orders'][0]['unconfirmed']===4500,'All remaining demand loses its date after a partial receipt');
    blocked(fn()=>$arrival($owner,3,$today),409);
    checked($gaps($owner)[$head][0]['missing']===1500&&$gaps($front)[$head][0]['expected_on']===null,
        'Receipt reduces gap and cancels the previous date');
    $arrival($owner,4,$today);
    checked($alerts()['confirmed']===2500&&$alerts()['shortage']===4000&&$draft()===7000,'Only outstanding supply counted');
    // One paid line, two physical lots. Only the usable part may reopen work.
    query($db,'UPDATE materials SET block_expired=true WHERE lab_id=? AND id=?',[$lab,$id]);
    $keeper=['role'=>'storekeeper','id'=>$newUser('storekeeper')]+$owner;
    $parts=[['quantity'=>'1.5','lot'=>'С-1','expires_on'=>$soon,'unit_cost'=>'100'],
        ['quantity'=>'0,5','lot'=>'С-2','expires_on'=>'2020-01-01','unit_cost'=>'101']];
    $split=fn($p)=>['lots'=>[$itemId=>['parts'=>$p]],'expected'=>[$itemId=>2500],'quantities'=>[$itemId=>'2'],
        'waybill_number'=>'QA-3']+$receipt;
    $post=fn($who,$data)=>procurementWrite($db,$who,'purchase-check',$data);
    $approved=['reviewed'=>true,'cost_review'=>'Сверка с поставщиком']+$split($parts);
    $reject=function($who,$data,$code) use($db,$post,$lab,$first) {
        $db->exec('SAVEPOINT before_check');
        blocked(fn()=>$post($who,$data),$code);
        $db->exec('ROLLBACK TO before_check');
        checked(purchaseLines($db,$lab,$first)[0]['received']===1500,'Rejected receipt');
    };
    $reject($keeper,$approved,409);
    $reject($owner,$split($parts),409);
    $reject($owner,['expected'=>[$itemId=>4000]]+$approved,409);
    $reject($owner,['quantities'=>[$itemId=>'1.999']]+$approved,422);
    $reject($owner,['quantities'=>[$itemId=>'0']]+$approved,422);
    foreach ([['lot'=>' с- 1 '],['lot'=>''],['quantity'=>'0'],['expires_on'=>'2030-02-29'],['parts'=>[]]] as $bad)
        $reject($owner,$split([$parts[0],$bad+$parts[1]]),422);
    $post($owner,$approved);
    blocked(fn()=>$post($owner,$approved),409);
    checked(!isset($gaps($owner)[$head])&&$gaps($owner)[$tail][0]['missing']===3000,
        'Usable part clears the first crown only');
    $summary=procurementRead($db,$owner,'purchase-batch',['id'=>$first]);
    $entry=array_column($summary['receipts'],null,'waybill_number')['QA-3']['lines'][0];
    checked($entry['actual']===2000&&$entry['missing']===500&&$entry['cost']===20050
        &&array_column($entry['parts'],'cost')===[15000,5050],'Line quantity and value');
    checked(count($entry['allocations'])===1&&$entry['allocations'][0]['id']===$o['id']
        &&$entry['allocations'][0]['quantity']===1500,'One allocation for unexpired quantity');
    $hidden=array_column(procurementRead($db,$keeper,'purchase-batch',['id'=>$first])['receipts'],null,'waybill_number')['QA-3'];
    checked(!isset($hidden['cost_review'])&&!isset($hidden['lines'][0]['allocations'][0]['id']),'Role projection');
    $stock=stockRead($db,$owner,'material',['id'=>$id]);
    $moves=array_values(array_filter($stock['movements'],fn($m)=>$m['kind']==='purchase'&&str_contains($m['note'],'QA-3')));
    checked(count($moves)===1&&count($moves[0]['lots'])===2&&$stock['stock']===3500&&$stock['reserved']===3000
        &&(int)$stock['blocked_quantity']===500&&$alerts()['production_deficit']===3000,'One movement, one hold and expired blocked');
    checked(str_contains($summary['discrepancy']['body'],'0,5 г на сумму 50,00'),'Discrepancy at agreed price');
    $post($keeper,['waybill_number'=>'QA-4','quantities'=>[$itemId=>'0.5'],'expected'=>[$itemId=>500]]+$receipt);
    $done=procurementRead($db,$owner,'purchase-batch',['id'=>$first]);
    checked($done['status']==='received'&&$done['discrepancy']===null&&count($done['receipts'])===3,'Remainder delivered');
    $tiny=purchaseLotDetails(['parts'=>[['quantity'=>'0.5','lot'=>'a'],['quantity'=>'0.5','lot'=>'b']]],1000,1,$first,true);
    checked(array_column($tiny['parts'],'cost')===[1,0],'One kopeck across two half units');
    echo "Lots OK. Split, price review, stale data, expiry, order reserve, short delivery, completion, rounding.\n";
    echo "Supply OK. On-time, late, unknown, withdrawn, two deadlines, partial units, role, stale edit, immutable letter, no duplicate and new pack.\n";
} finally {
    $db->rollBack();
}
