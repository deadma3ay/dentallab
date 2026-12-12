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
    $plan=fn($changes=[])=>purchaseCoverage($material,[$soon=>9000],[$changes+$eta],$today);
    $covered=$plan();
    checked($covered['shortage']===4000&&$covered['required']===5000&&$covered['additional']===5000,'9+2-3-4 rounded to 5');
    foreach ([['expected_on'=>null],['status'=>'prepared'],['expected_on'=>'2020-01-01'],['expected_on'=>$later]] as $change) {
        $risk=$plan($change);
        checked(!$risk['confirmed']&&$risk['required']===10000&&$risk['review']===3000&&$risk['additional']===5000,'Uncertain supply');
    }
    $two=purchaseCoverage($material,[$later=>4000,$soon=>5000],[['expected_on'=>$later,'remaining'=>9000]+$eta],$today);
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
    procurementWrite($db,$purchaser,'purchase-sent',['id'=>$first]);
    blocked(fn()=>$arrival(['role'=>'storekeeper']+$owner,0,$today),403);
    blocked(fn()=>$arrival($owner,0,'2020-01-01'),422);
    $arrival($purchaser,0,$today);
    blocked(fn()=>$arrival($owner,0,$later),409);
    checked($alerts()['confirmed']===4000&&!$alerts()['shortage'],'Confirmed on time');
    $arrival($owner,1,'');
    checked($alerts()['unconfirmed']===4000,'Promise withdrawn');
    $arrival($purchaser,2,$today);
    $history=procurementRead($db,$owner,'purchase-batch',['id'=>$first])['arrival_history'];
    checked(array_column($history,'expected_on')===[$today,null,$today],'Audit dates');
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
    checked($alerts()['production_deficit']===6000&&$alerts()['required']===5000&&$draft()===5000,'Demand after confirmation');
    $save($purchaser,['pack_quantity'=>'2.5']);
    $saved=stockRead($db,$purchaser,'material',['id'=>$id])['suppliers'][0];
    checked(!$saved['auto_limit']&&$saved['pack_quantity']===2500,'Pack change must clear owner limits');
    $second=preparePurchase($db,$lab,$supplier);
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
    blocked(fn()=>$arrival($owner,3,$today),409);
    $arrival($owner,4,$today);
    checked($alerts()['confirmed']===2500&&$alerts()['shortage']===4000&&$draft()===7000,'Only outstanding supply counted');
    echo "Supply OK. On-time, late, unknown, withdrawn, two deadlines, partial units, role, stale edit, immutable letter, no duplicate and new pack.\n";
} finally {
    $db->rollBack();
}
