<?php
declare(strict_types=1);

function prepareBilling(PDO $db,array $order): void {
    if ($order['warranty']||!empty($order['handover_mode'])) return;
    query($db,"INSERT INTO billing_preparations(lab_id,order_id,mode)
        SELECT lab_id,?,billing_mode FROM clinics WHERE lab_id=? AND id=? AND billing_mode<>'manual'
        ON CONFLICT(lab_id,order_id) DO NOTHING",[$order['id'],$order['lab_id'],$order['clinic_id']]);
}

function billingPreparations(PDO $db,array $user): array {
    manageClinic($user);
    return query($db,"SELECT p.order_id,p.mode,p.ready_on,to_char(p.ready_on,'YYYY-MM') AS period,
        o.number,o.title,o.total,o.doctor_id,o.doctor,c.id AS clinic_id,c.name AS clinic,
        (SELECT count(*) FROM documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind<>'work_order') AS issued_count
        FROM billing_preparations p JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        WHERE p.lab_id=? AND o.status IN ('ready','transferred','delivered','closed')
        AND NOT EXISTS(SELECT 1 FROM period_invoice_orders b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)
        AND (SELECT count(*) FROM documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind<>'work_order')
            < CASE WHEN p.mode='monthly' THEN 1 ELSE 3 END
        ORDER BY p.ready_on DESC,o.number DESC LIMIT 200",[$user['lab_id']])->fetchAll();
}

function periodBillingDraft(PDO $db,array $user,array $params): array {
    manageClinic($user);
    $lab=$user['lab_id'];
    $clinic=id($params['clinic']??null);
    $period=text($params,'period','Период',7,true);
    requireValue(preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$period)===1,'Укажите календарный месяц.');
    $first=$period.'-01';
    $ids=array_map('id',explode(',',text($params,'orders','Заказы',1850,true)));
    requireValue(count($ids)<=50&&count($ids)===count(array_unique($ids)),'Выберите до 50 разных заказов.');
    $in=implode(',',array_fill(0,count($ids),'?'));
    $orders=query($db,"SELECT o.id,o.number,o.title,o.total,o.doctor,p.ready_on FROM orders o
        JOIN billing_preparations p ON p.lab_id=o.lab_id AND p.order_id=o.id
        WHERE o.lab_id=? AND o.clinic_id=? AND p.mode='monthly' AND p.ready_on>=?::date
        AND p.ready_on<?::date+interval '1 month' AND o.status IN ('ready','transferred','delivered','closed')
        AND (o.status<>'ready' OR o.source<>'digital' OR NOT EXISTS(
            SELECT 1 FROM cad_series s WHERE s.lab_id=o.lab_id AND s.order_id=o.id
        ) OR dental_source_ready(o.lab_id,o.id,o.digital_source_ref))
        AND o.id IN ($in) AND NOT EXISTS(SELECT 1 FROM documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind<>'work_order')
        AND NOT EXISTS(SELECT 1 FROM period_invoice_orders b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)
        ORDER BY o.number",[$lab,$clinic,$first,$first,...$ids])->fetchAll();
    requireValue(count($orders)===count($ids),'Заказы должны быть готовы, относиться к одной клинике и месяцу и не иметь выпущенных документов.',409);
    $items=query($db,"SELECT i.name,i.quantity,i.unit_price,i.sku,i.unit,o.number AS order_number
        FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
        WHERE i.lab_id=? AND i.order_id IN ($in) ORDER BY o.number,i.id",[$lab,...$ids])->fetchAll();
    $operations=query($db,"SELECT w.name,w.minutes,w.rate,w.included,w.billing_unit,w.billing_quantity,w.billing_amount,o.number AS order_number
        FROM operations w JOIN orders o ON o.lab_id=w.lab_id AND o.id=w.order_id
        WHERE w.lab_id=? AND w.order_id IN ($in) ORDER BY o.number,w.id",[$lab,...$ids])->fetchAll();
    requireValue(count($items)+count($operations)<=500,'Выберите меньшую группу: в комплекте может быть до 500 строк.');
    $total=array_sum(array_column($orders,'total'));
    requireValue($total<=10000000000,'Итог превышает допустимую сумму комплекта.');
    $snapshot=['order_number'=>$orders[0]['number'],'title'=>'Работы за '.$period,'period'=>$period,'orders'=>$orders,
        'seller'=>query($db,'SELECT '.partyColumns('lab').' FROM labs WHERE id=?',[$lab])->fetch(),
        'client'=>query($db,'SELECT '.partyColumns('clinic').' FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetch(),
        'items'=>$items,'operations'=>$operations];
    return ['snapshot'=>$snapshot,'total'=>$total,'preview_hash'=>documentVersion($snapshot,$total)];
}

function issuePeriodDocuments(PDO $db,array $user,array $data): array {
    $draft=periodBillingDraft($db,$user,$data);
    requireValue(hash_equals($draft['preview_hash'],text($data,'preview_hash','Версия предпросмотра',64,true)),
        'Данные изменились. Обновите предпросмотр перед выпуском.',409);
    $lab=$user['lab_id'];
    $snapshot=$draft['snapshot'];
    $anchor=$snapshot['orders'][0]['id'];
    foreach($snapshot['orders'] as $order) {
        query($db,'INSERT INTO period_invoice_orders(lab_id,order_id,anchor_order_id,amount) VALUES (?,?,?,?)',
            [$lab,$order['id'],$anchor,$order['total']]);
    }
    $due=optionalDate($data,'pay_due_on','Оплатить до');
    $issued=[];
    foreach(['invoice','act','detail'] as $kind)
        $issued[$kind]=insertIssuedDocument($db,$lab,$anchor,$kind,$snapshot,$draft['total'],$kind==='invoice'?$due:null);
    return ['id'=>$issued['invoice'],'documents'=>$issued];
}

function saveBillingMode(PDO $db,array $user,array $data): array {
    owner($user);
    $mode=text($data,'mode','Правило подготовки',20,true);
    requireValue(in_array($mode,['manual','per_order','monthly'],true),'Выберите правило подготовки документов.');
    $clinic=query($db,'UPDATE clinics SET billing_mode=? WHERE lab_id=? AND id=? RETURNING id',
        [$mode,$user['lab_id'],id($data['id']??null)])->fetchColumn();
    requireValue(is_string($clinic),'Клиника не найдена.',404);
    return ['id'=>$clinic];
}
