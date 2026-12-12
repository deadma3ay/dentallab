<?php
declare(strict_types=1);

function journalPercent(mixed $value): int {
    requireValue((is_string($value)||is_int($value))&&
        preg_match('/^([0-9]{1,6})(?:[.,]([0-9]{1,2}))?$/D',trim((string)$value),$matches)===1,
        'Укажите процент с точностью до двух знаков.');
    return (int)$matches[1]*100+(int)str_pad($matches[2]??'',2,'0');
}

function pricingClinic(PDO $db,array $user,array $params): ?array {
    $clinic=$user['clinic_id']??($params['clinic']??'');
    if ($clinic==='') return null;
    $row=query($db,'SELECT id,name,catalog_discount,catalog_markup,pricing_revision FROM clinics WHERE lab_id=? AND id=?',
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
        $type=$data['direction']??'discount';
        requireValue(in_array($type,['discount','markup','none'],true),'Выберите правило прайса.');
        $percent=$type==='none'?0:journalPercent($data['percent']??$data['discount']??null);
        $discount=$type==='discount'?$percent:0;
        $markup=$type==='markup'?$percent:0;
        requireValue($discount<10000,'Скидка должна быть меньше 100%. Для бесплатных работ укажите основание в наряде.');
        // The first save also supports pre-revision clients.
        $revision=$data['revision']??0;
        requireValue(is_int($revision)&&$revision===$clinic['pricing_revision'],'Правило уже изменилось. Обновите прайс и сверьте процент.',409);
        if ($markup) requireValue(!query($db,'SELECT 1 FROM catalog_items WHERE lab_id=? AND active
            AND price*(10000+?::bigint)>10000000000000 LIMIT 1',[$lab,$markup])->fetchColumn(),
            'После надбавки цена в каталоге превысит 10 000 000 ₽ за единицу.');
        $next=query($db,'UPDATE clinics SET catalog_discount=?,catalog_markup=?,pricing_revision=pricing_revision+1
            WHERE lab_id=? AND id=? AND pricing_revision=? RETURNING pricing_revision',[$discount,$markup,$lab,$clinic['id'],$revision])->fetchColumn();
        requireValue($next!==false,'Правило изменилось. Обновите прайс и сверьте процент.',409);
        return ['id'=>$clinic['id'],'revision'=>$next];
    }
    $item=id($data['item']??null);
    $current=query($db,catalogPriceQuery(true).' WHERE i.lab_id=? AND i.id=? FOR UPDATE OF i',
        [$clinic['id'],$lab,$item])->fetch();
    requireValue((bool)$current,'Позиция каталога не найдена.',404);
    if (isset($data['contract_revision'])||journalPilot($db,$user)) {
        requireValue(($data['contract_revision']??0)===$current['contract_revision']
            &&($data['tariff_revision']??0)===$current['tariff_revision']
            &&(!isset($data['pricing_revision'])||$data['pricing_revision']===$current['pricing_revision']),
            'Цена уже изменилась. Сравните актуальный прайс с введённой суммой.',409);
    }
    $price=null;
    if (($data['remove']??false)===true) {
        query($db,'DELETE FROM clinic_catalog_prices WHERE lab_id=? AND clinic_id=? AND catalog_item_id=?',[$lab,$clinic['id'],$item]);
    } else {
        $price=money($data['price']??null);
        requireValue($price<=1000000000,'Цена превышает предел для позиции каталога.');
        query($db,'INSERT INTO clinic_catalog_prices(lab_id,clinic_id,catalog_item_id,price) VALUES (?,?,?,?)
            ON CONFLICT(lab_id,clinic_id,catalog_item_id) DO UPDATE SET price=excluded.price',[$lab,$clinic['id'],$item,$price]);
    }
    query($db,'INSERT INTO clinic_price_history(lab_id,clinic_id,catalog_item_id,revision,previous_price,new_price,changed_by)
        VALUES (?,?,?,?,?,?,?)',[$lab,$clinic['id'],$item,$current['contract_revision']+1,$current['clinic_price'],$price,$user['id']]);
    return ['id'=>$item,'revision'=>$current['contract_revision']+1];
}

function noChargeReason(array $user,array $data,string $key): string {
    owner($user);
    $reason=text($data,$key,'Основание бесплатной работы',300,true);
    requireValue((bool)preg_match('/\p{L}/u',$reason),'Укажите основание бесплатной работы словами.');
    return $reason;
}

function priceDecision(PDO $db,array $user,string $order,string $item,int $prior,int $price,bool $free,string $reason,string $source='override'): void {
    $scope=[$user['lab_id'],$order,$item];
    query($db,"UPDATE order_items SET unit_price=?,pricing_source=?,no_charge=?,price_adjustment=0,
        price_snapshot=CASE WHEN price_snapshot->>'portal'='true' THEN
            (price_snapshot-'applied_bp'-'adjustment')||jsonb_build_object('source',?::text,'price',?::bigint)
            ELSE price_snapshot END WHERE lab_id=? AND order_id=? AND id=?",
        [$price,$source,(int)$free,$source,$price,...$scope]);
    query($db,'INSERT INTO order_price_events(lab_id,order_id,item_id,author_id,previous_price,new_price,reason,no_charge)
        VALUES (?,?,?,?,?,?,?,?)',[...$scope,$user['id'],$prior,$price,$reason,(int)$free]);
}

function updateOrderPrices(PDO $db,array $user,array $order,array $data,bool $override): array {
    owner($user);
    requireValue(in_array($order['status'],['new','waiting'],true),'Цены фиксируются при приёмке.',409);
    $scope=[$user['lab_id'],$order['id']];
    $lines=query($db,'SELECT id::text,quantity,unit_price,catalog_item_id,no_charge FROM order_items WHERE lab_id=? AND order_id=? ORDER BY order_items.id',$scope)->fetchAll();
    $prices=$data['prices']??null;
    requireValue(is_array($prices)&&array_is_list($prices)&&count($lines)===count($prices),'Проверьте цены всех позиций.');
    $reason=text($data,'reason','Причина корректировки',300,$override);
    $freeItems=$data['no_charge_items']??[];
    requireValue(is_array($freeItems)&&array_is_list($freeItems)&&count($freeItems)<=count($lines),'Проверьте бесплатные позиции.');
    if ($freeItems) {
        requireValue($override&&journalEnabled($db,$user),'Бесплатные работы согласует владелец в журнале.',403);
        foreach ($freeItems as $item) requireValue(in_array($item,array_column($lines,'id'),true),'Проверьте состав бесплатных работ.');
        requireValue(count(array_unique($freeItems))===count($freeItems),'Бесплатная позиция повторяется.');
        $reason=noChargeReason($user,$data,'reason');
    }
    $total=0;
    foreach($lines as $index=>$line) {
        $prior=(int)$line['unit_price'];
        $price=(!$override&&$line['catalog_item_id'])?$prior:money($prices[$index]);
        $total+=$price*(int)$line['quantity'];
        $free=in_array($line['id'],$freeItems,true);
        requireValue(!$free||$price===0,'Для бесплатной работы нужна нулевая цена.');
        if ($line['no_charge']&&!$override) requireValue($price===$prior,'Измените бесплатную работу через корректировку цен.',409);
        if ($price===$prior&&($free===$line['no_charge']||!$override)) continue;
        requireValue(!$line['no_charge']||$price>0,'После отмены бесплатной работы назначьте положительную цену.');
        requireValue($prior===0||$reason!=='','Укажите причину корректировки цены.');
        requireValue($price<=1000000000,'Цена превышает предел для позиции.');
        priceDecision($db,$user,$order['id'],$line['id'],$prior,$price,$free,$reason?:'Первичная установка цены',
            $override||$prior>0?'override':'manual');
    }
    $current=portalExisting($db,$scope);
    $total=portalAllocate($current);
    portalSaveAdjustments($db,$scope,$current);
    query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$total,...$scope]);
    return ['ok'=>true];
}
