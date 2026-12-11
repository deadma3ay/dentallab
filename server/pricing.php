<?php
declare(strict_types=1);

function pricingClinic(PDO $db,array $user,array $params): ?array {
    $clinic=$user['clinic_id']??($params['clinic']??'');
    if ($clinic==='') return null;
    $row=query($db,'SELECT id,name,catalog_discount FROM clinics WHERE lab_id=? AND id=?',
        [$user['lab_id'],id($clinic)])->fetch();
    requireValue((bool)$row,'Клиника не найдена.',404);
    return $row;
}

function clinicPricing(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $clinic=pricingClinic($db,$user,$data);
    requireValue($clinic!==null,'Выберите клинику.');
    $lab=$user['lab_id'];
    if ($action==='clinic-pricing') return $clinic;
    if ($action==='clinic-discount') {
        $discount=money($data['discount']??null);
        requireValue($discount<=10000,'Скидка должна быть от 0 до 100%.');
        query($db,'UPDATE clinics SET catalog_discount=? WHERE lab_id=? AND id=?',[$discount,$lab,$clinic['id']]);
        return ['id'=>$clinic['id']];
    }
    $item=id($data['item']??null);
    requireValue((bool)query($db,'SELECT 1 FROM catalog_items WHERE lab_id=? AND id=?',[$lab,$item])->fetchColumn(),
        'Позиция каталога не найдена.',404);
    if (($data['remove']??false)===true) {
        query($db,'DELETE FROM clinic_catalog_prices WHERE lab_id=? AND clinic_id=? AND catalog_item_id=?',[$lab,$clinic['id'],$item]);
    } else {
        $price=money($data['price']??null);
        requireValue($price<=1000000000,'Цена превышает предел для позиции каталога.');
        query($db,'INSERT INTO clinic_catalog_prices(lab_id,clinic_id,catalog_item_id,price) VALUES (?,?,?,?)
            ON CONFLICT(lab_id,clinic_id,catalog_item_id) DO UPDATE SET price=excluded.price',[$lab,$clinic['id'],$item,$price]);
    }
    return ['id'=>$item];
}

function updateOrderPrices(PDO $db,array $user,array $order,array $data,bool $override): array {
    requireValue(in_array($order['status'],['new','waiting'],true),'Цены фиксируются при приёмке.',409);
    $scope=[$user['lab_id'],$order['id']];
    $lines=query($db,'SELECT id,quantity,unit_price,catalog_item_id FROM order_items WHERE lab_id=? AND order_id=? ORDER BY id',$scope)->fetchAll();
    $prices=$data['prices']??null;
    requireValue(is_array($prices)&&array_is_list($prices)&&count($lines)===count($prices),'Проверьте цены всех позиций.');
    $reason=text($data,'reason','Причина корректировки',300,$override);
    $total=0;
    foreach($lines as $index=>$line) {
        $prior=(int)$line['unit_price'];
        $price=(!$override&&$line['catalog_item_id'])?$prior:money($prices[$index]);
        $total+=$price*(int)$line['quantity'];
        if ($price===$prior) continue;
        requireValue($prior===0||$reason!=='','Укажите причину корректировки цены.');
        requireValue($price<=1000000000,'Цена превышает предел для позиции.');
        query($db,'UPDATE order_items SET unit_price=?,pricing_source=? WHERE lab_id=? AND order_id=? AND id=?',
            [$price,$override||$prior>0?'override':'manual',...$scope,$line['id']]);
        query($db,'INSERT INTO order_price_events(lab_id,order_id,item_id,author_id,previous_price,new_price,reason)
            VALUES (?,?,?,?,?,?,?)',[...$scope,$line['id'],$user['id'],$prior,$price,$reason?:'Первичная установка цены']);
    }
    requireValue($total<=10000000000,'Сумма заказа превышает допустимый предел.');
    query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$total,...$scope]);
    return ['ok'=>true];
}
