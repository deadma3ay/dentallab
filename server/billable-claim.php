<?php
declare(strict_types=1);

function claimOrigin(PDO $db,array $scope): array|false {
    return query($db,'SELECT o.id,o.number,o.handover_mode IS NOT NULL AS journal,w.state AS decision
        FROM warranty_claims w JOIN orders o ON o.lab_id=w.lab_id AND o.id=w.original_order_id
        WHERE w.lab_id=? AND (w.child_order_id=? OR w.billable_order_id=?)',[...$scope,$scope[1]])->fetch();
}

function billableClaimQuote(PDO $db,array $user,array $params): array {
    owner($user);
    $claim=visibleWarranty($db,$user,$params['id']??null);
    requireValue($claim['state']==='reported','По рекламации уже принято решение.',409);
    return billableClaimPlan($db,$user,$claim)['quote'];
}

// Rebuild the same selection and rates from the delivered units inside the write lock.
// No case codes, old instructions, approvals, files, sample movements or settled prices are reused.
function billableClaimPlan(PDO $db,array $user,array $claim): array {
    $lab=$user['lab_id'];
    $order=visibleOrder($db,$user,$claim['original_order_id']);
    $clinic=$order['clinic_id'];
    $journal=journalEnabled($db,$user);
    requireValue(!$order['handover_mode']||$journal,'Для нового наряда нужен действующий журнал.',409);
    [$doctor,$doctorName]=orderDoctor($db,$lab,$clinic,$order);
    $terms=clinicAccrualRule($db,$lab,$clinic);
    requireValue(!$journal||$terms['accrual_basis']!=='review','Сначала проверьте договор клиники.',409);
    $branches=query($db,'SELECT id,name,address FROM clinic_branches
        WHERE lab_id=? AND clinic_id=? AND active ORDER BY name,id',[$lab,$clinic])->fetchAll();
    $previous=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    $branch=$previous['id']??null;
    $photos=query($db,'SELECT id FROM warranty_photos WHERE lab_id=? AND claim_id=? ORDER BY id',
        [$lab,$claim['id']])->fetchAll(PDO::FETCH_COLUMN);
    $eligible=array_column(warrantyEligibleLines($order,orderPositionDelivery($db,$order)),null,'id');
    $items=query($db,"SELECT i.id,i.name,i.quantity,i.teeth,i.unit,i.material,i.shade,i.implant_system,i.work_content,i.input_kind,
        i.catalog_item_id,i.price_snapshot->>'kind' AS kind,c.production_revision,c.production_template
        FROM order_items i LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id",[$lab,$order['id']])->fetchAll();
    $index=array_column($items,null,'id');
    $selected=json_decode($claim['items'],true,8,JSON_THROW_ON_ERROR);
    $originals=[];
    foreach ($selected as $s) {
        $key=$s['item_id'];
        $line=$eligible[$key]??null;
        $actual=$index[$key]??null;
        requireValue($line&&$actual&&$s['quantity']>0&&$s['quantity']<=$actual['quantity']
            &&($s['handoff_id']??null)===($line['handoff_id']??null)
            &&(!$order['handover_mode']||$s['quantity']===$actual['quantity']),
            'Проверьте состав рекламации и исходную выдачу.',409);
        $originals[]=$actual;
    }
    $rates=portalRates($db,$lab,$clinic,$doctor,array_filter(array_column($originals,'catalog_item_id')));
    $rows=$lines=$items=[];
    foreach ($originals as $n=>$i) {
        $quantity=(int)$selected[$n]['quantity'];
        $catalog=$i['catalog_item_id'];
        $rate=$rates[$catalog]['rate']??['source'=>'manual','price'=>0,'catalog_id'=>null,
            'name'=>$i['name'],'unit'=>$i['unit'],'material'=>$i['material'],'clinic'=>$clinic,
            'doctor_id'=>$doctor,'currency'=>'RUB','as_of'=>journalToday(),'kind'=>'ask'];
        $kind=$i['kind']?:'ask';
        requireValue($rate['unit']===$i['unit']&&($rate['kind']==='ask'||$kind==='ask'||$kind===$rate['kind']),
            'Изменились единица или вид работы. Сверьте позицию в каталоге.',409);
        if ($kind!=='ask') $rate['kind']=$kind;
        requireValue($rate['kind']!=='bridge'||$quantity===$i['quantity'],'Мост должен быть выбран целиком.',409);
        requireValue(empty($rate['implant_required'])||$i['implant_system']!=='','Уточните систему импланта в исходной работе.',409);
        $steps=json_decode($i['production_template']??'[]',true,8,JSON_THROW_ON_ERROR);
        requireValue(!$journal||!in_array(false,array_column($steps,'billing_included'),true),
            'Проверьте шаблон производства. Цена наряда должна включать все операции.',409);
        $rate+=['work_number'=>$n+1,'claim_id'=>$claim['id'],'original_order'=>$order['id'],
            'original_item'=>(string)$i['id'],'original_handoff'=>$selected[$n]['handoff_id']??null];
        $lines[]=['rate'=>$rate,'unit_price'=>$rate['price'],'quantity'=>$quantity,'price_adjustment'=>0];
        $material=$rate['material']?:$i['material'];
        $items[]=['name'=>$rate['name'],'teeth'=>$i['teeth'],'quantity'=>$quantity,'material'=>$material,
            'shade'=>$i['shade'],'work_content'=>$i['work_content'],'implant_system'=>$i['implant_system']]+($catalog?['catalog_id'=>$catalog]:[]);
        $rows[]=['id'=>(string)$i['id'],'unit'=>$i['unit'],'manual'=>$rate['price']===0,'needs_plan'=>!$steps,
            'source'=>$rate['source'],'price'=>$rate['price'],'input_kind'=>$i['input_kind']?:$order['source']]+$items[$n];
    }
    $subtotal=portalAllocate($lines);
    foreach ($lines as $n=>$line) {
        $amount=$line['unit_price']*$line['quantity']+$line['price_adjustment'];
        requireValue($rows[$n]['manual']||$amount>0,'Новая платная работа требует положительной цены.',409);
        $rows[$n]+=['amount'=>$amount,'adjustment'=>$line['price_adjustment']];
    }
    $quote=['rows'=>$rows,'subtotal'=>$subtotal,'journal'=>$journal,'clinic'=>$order['clinic'],'doctor'=>$doctorName,
        'branches'=>$branches,'branch'=>in_array($branch,array_column($branches,'id'),true)?$branch:null,
        'handover_mode'=>$order['handover_mode']?:'self','basis'=>$journal?$terms['accrual_basis']:null];
    $quote['version']=hash('sha256',json_encode([$lab,$user['id'],$claim,$photos,$originals,$lines,$terms,$quote],JSON_THROW_ON_ERROR));
    return compact('quote','order','items','lines','selected','terms');
}

function acceptBillableClaim(PDO $db,array $user,array $claim,array $data,string $responsibility,string $note): array {
    requireValue(($data['confirmed']??null)===true,'Подтвердите стоимость новой платной работы.');
    $plan=billableClaimPlan($db,$user,$claim);
    ['quote'=>$quote,'order'=>$order,'items'=>$items,'selected'=>$selected]=$plan;
    requireValue(hash_equals($quote['version'],text($data,'version','Версия расчёта',64,true)),
        'Изменились рекламация, условия или каталог. Обновите расчёт и проверьте сумму.',409);
    $journal=$quote['journal'];
    $mode=$journal?($data['handover_mode']??null):null;
    requireValue(!$journal||in_array($mode,['self','delivery'],true),'Выберите способ выдачи новой работы.');
    $branch=$data['branch']??null;
    requireValue($mode!=='delivery'||$branch,'Выберите филиал для доставки.');
    $due=optionalDate($data,'due_on','Срок новой работы');
    requireValue($due&&$due>=journalToday(),'Укажите срок новой работы не раньше сегодняшнего дня.');
    $inputs=journalInputKinds($data,count($items));
    if (!$journal) requireValue(count(array_unique($inputs))===1&&$inputs[0]!=='both','Выберите общий исходник заказа.');
    $manual=$data['manual_prices']??[];
    requireValue(is_array($manual),'Проверьте цены.');
    $total=$quote['subtotal'];
    $units=[];
    foreach ($plan['lines'] as $n=>$line) {
        $row=$quote['rows'][$n];
        $rate=$line['rate'];
        if ($row['manual']) {
            $price=money($manual[$row['id']]??null);
            requireValue($price>0,'Укажите цену каждой работы без тарифа.');
            $rate=['source'=>'override','quoted_price'=>0,'quoted_source'=>$rate['source'],'price'=>$price]+$rate;
            $total+=$price*$row['quantity'];
            unset($manual[$row['id']]);
        }
        $units[]=['rate'=>$rate,'note'=>'','implant_system'=>$items[$n]['implant_system']];
    }
    requireValue(!$manual,'Изменить можно только отсутствующую цену.');
    requireValue($total>0&&($data['confirmed_total']??null)===$total,'Стоимость изменилась. Сверьте расчёт.',409);
    $lab=$user['lab_id'];
    $created=createOrder($db,$user,['clinic'=>$order['clinic_id'],'doctor_id'=>$order['doctor_id'],'doctor'=>$order['doctor'],
        'title'=>'Платная переделка заказа № '.$order['number'],'priority'=>'normal','branch'=>$branch,'items'=>$items,
        'source'=>array_diff($inputs,['physical'])?'digital':'physical','case_code'=>'DL-'.strtoupper(bin2hex(random_bytes(6))),
        'due_on'=>$due],['units'=>$units,'handover_mode'=>$mode,'allow_partial_handoff'=>$plan['terms']['allow_partial_handoff']]);
    $child=$created['id'];
    requireValue($created['total']===$total,'Итог не совпадает с подтверждённым. Обновите расчёт.',409);
    $saved=query($db,'SELECT id,unit_price,quantity,price_adjustment FROM order_items
        WHERE lab_id=? AND order_id=? ORDER BY id',[$lab,$child])->fetchAll();
    foreach ($saved as $n=>$line) {
        if ($quote['rows'][$n]['manual']) priceDecision($db,$user,$child,(string)$line['id'],0,$line['unit_price'],false,$note);
        $selected[$n]+=['billable_item_id'=>(string)$line['id'],'amount'=>$line['unit_price']*$line['quantity']+$line['price_adjustment']];
    }
    if ($journal) configureJournalInputs($db,$user,$child,$inputs,['mode'=>'pending']);
    applyChange($db,$user,'status',['id'=>$child,'status'=>'accepted']);
    // A manually priced line still needs its own plan before it can be inspected.
    query($db,'UPDATE orders SET planned_production=true WHERE lab_id=? AND id=? AND NOT planned_production',[$lab,$child]);
    query($db,"UPDATE warranty_claims SET state='billable',responsibility=?,resolution_note=?,resolved_by=?,resolved_at=now(),
        billable_order_id=?,items=? WHERE lab_id=? AND id=?",
        [$responsibility,$note,$user['id'],$child,json_encode($selected,JSON_THROW_ON_ERROR),$lab,$claim['id']]);
    return ['id'=>$claim['id'],'order_id'=>$child,'total'=>$total];
}
