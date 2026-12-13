<?php
declare(strict_types=1);

// Positive percentages add to a list price, negative ones reduce it. A basis point
// is 0.01 percent. An administrator's personal limit never changes a clinic rule.
function journalAdjustmentPolicy(PDO $db,array $scope,array $user): array {
    $policy=query($db,'SELECT c.catalog_markup-c.catalog_discount AS clinic_bp,c.pricing_revision,
        COALESCE(a.max_discount,0) AS max_discount,COALESCE(a.revision,0) AS discount_revision
        FROM clinics c LEFT JOIN dental_journal_discounts a ON a.lab_id=c.lab_id AND a.member_id=?
        WHERE c.lab_id=? AND c.id=?',[$user['id'],$scope[0],$scope[1]])->fetch();
    requireValue((bool)$policy,'Клиника недоступна.',404);
    return $policy;
}

function orderAdjustmentRule(array $user,array $data,array $rate): array {
    $bp=$rate['clinic_bp'];
    $manual=$data['adjustment']??null;
    if ($manual===null) return ['applied_bp'=>$bp];
    requireValue(is_array($manual)&&in_array($manual['direction']??null,['discount','markup','none'],true),
        'Проверьте вид корректировки.');
    $amount=$manual['direction']==='none'?0:journalPercent($manual['percent']??null);
    $actual=$manual['direction']==='discount'?-$amount:$amount;
    if ($user['role']!=='owner') {
        requireValue($user['role']==='administrator'&&$rate['max_discount']>0
            &&$bp<=0&&$manual['direction']==='discount'&&$actual<$bp&&-$actual<=$rate['max_discount'],
            'Скидка недоступна или превышает ваш лимит. Сверьте правило с владельцем.',403);
        requireValue(($manual['revision']??null)===$rate['discount_revision'],
            'Лимит изменился. Обновите расчёт.',409);
    }
    requireValue($actual>-10000,'Для бесплатных работ согласуйте основание по каждой позиции.');
    requireValue($actual!==$bp,'Процент совпадает с правилом клиники. Выберите «По прайсу».');
    $reason=text($manual,'reason','Основание корректировки',300,true);
    requireValue((bool)preg_match('/\p{L}/u',$reason),'Укажите основание корректировки словами.');
    return ['applied_bp'=>$actual,'adjustment_reason'=>$reason,'adjusted_by'=>$user['id'],
        'grant_revision'=>$user['role']==='owner'?null:$rate['discount_revision']];
}

// Only a hint for the author. The write path reads the current grant again.
function officeDiscountGrant(PDO $db,array $user): array {
    if ($user['role']!=='administrator') return [];
    return query($db,'SELECT max_discount,revision AS discount_revision FROM dental_journal_discounts
        WHERE lab_id=? AND member_id=?',[$user['lab_id'],$user['id']])->fetch()?:[];
}

// Keep the author's confirmation in the draft even if a tariff or permission
// changes. Restoring a draft never entitles the author to use the old rule.
function officeAdjustment(mixed $raw): array {
    requireValue(is_array($raw)&&in_array($raw['direction']??null,['discount','markup','none'],true),
        'Укажите скидку или надбавку.');
    $direction=$raw['direction'];
    requireValue($direction==='none'||journalPercent($raw['percent']??null)>0,'Укажите процент больше нуля.');
    $percent=$direction==='none'?'0':trim((string)$raw['percent']);
    $revision=$raw['revision']??null;
    requireValue($revision===null||is_int($revision),'Проверьте лимит скидки.');
    $reason=text($raw,'reason','Причина изменения',300,true);
    $scope=$raw['scope']??null;
    requireValue(is_array($scope)&&array_is_list($scope)&&count($scope)>0&&count($scope)<=20,'Проверьте состав наряда.',409);
    foreach ($scope as $unit) requireValue(is_string($unit)&&strlen($unit)<=200&&
        preg_match('/^[a-f0-9]{64}:[a-z]+:[0-9]+:[0-9,]*:[0-9]+$/D',$unit),'Проверьте состав наряда.',409);
    return compact('direction','percent','reason','revision','scope');
}

function officeApplyAdjustment(array &$priced,array &$lines,array $items,array $rates,array $manual,array $rule): void {
    $scope=[];
    foreach ($priced as $i=>$line) {
        $rate=$line['rate'];
        if (($rate['source']??null)!=='catalog'||$line['unit_price']<=0) continue;
        $quote=$rates[$rate['catalog_id']];
        $version=officeQuote($quote['item'],$quote)['decision_version'];
        $scope[]=implode(':',[$version,$items[$i]['unit_mode'],$line['quantity'],
            implode(',',portalTeeth($lines[$i][1])),$i+1]);
        $priced[$i]['rate']+=$rule+['office_bp'=>$rule['applied_bp']];
        $lines[$i][9]=$rule['applied_bp']<0?'discount':'catalog';
    }
    requireValue($scope&&$scope===$manual['scope'],'Врач, тариф или состав наряда изменились. Проверьте сумму ещё раз.',409);
}

// A price belongs to one deliverable item. Keep the selected FDI number
// instead of the array offset, and bind indivisible items to their composition.
function journalOneTimePrices(array $user,array $work,bool $office=false): array {
    if (!array_key_exists('one_time',$work)) return [];
    owner($user);
    $entries=$work['one_time'];
    requireValue(is_array($entries)&&array_is_list($entries)&&count($entries)>0&&count($entries)<=20,
        'Проверьте список разовых цен.');
    $prices=[];
    foreach ($entries as $entry) {
        requireValue(is_array($entry),'Проверьте разовую цену.');
        $target=text($entry,'target','Изделие',128,true);
        requireValue(!isset($prices[$target])&&preg_match('/^[a-z]+:[0-9,:]*$/D',$target),
            'Укажите разовую цену один раз для каждого изделия.');
        $version=text($entry,'version','Версия тарифа',64,true);
        requireValue(preg_match('/^[a-f0-9]{64}$/D',$version)===1,'Обновите тариф работы.',409);
        $price=$entry['price']??null;
        $amount=money($price);
        // A missing quote or a typed zero is never a waiver. The journal
        // already has a separate, whole-work approval path.
        $free=array_key_exists('no_charge',$entry);
        if ($free) {
            requireValue($office&&$entry['no_charge']===true&&$amount===0,
                'Для работы без оплаты подтвердите нулевую цену и основание.');
        } else requireValue($amount>0,'Для нулевой цены укажите основание бесплатной работы.');
        $price=intdiv($amount,100).'.'.str_pad((string)($amount%100),2,'0',STR_PAD_LEFT);
        $reason=$free?noChargeReason($user,$entry,'reason'):text($entry,'reason','Причина разовой цены',300,true);
        requireValue((bool)preg_match('/\p{L}/u',$reason),'Укажите причину разовой цены словами.');
        $prices[$target]=compact('target','version','price','reason');
        if ($free) $prices[$target]['no_charge']=true;
    }
    return $prices;
}

// Allocate the rounded change once per order. A bridge contributes all links
// to one remainder. Ties follow the original order of deliverable units.
function journalAllocate(array &$units,array $items,array $rule): void {
    $bp=$rule['applied_bp'];
    $whole=$fraction=$total=0;
    $eligible=[];
    foreach ($units as $i=>$unit) {
        $r=$unit['rate'];
        $base=$r['price']*$items[$i]['quantity'];
        $total+=$base;
        if ($r['source']!=='catalog'||$base===0) continue;
        requireValue($r['price']*(10000+$bp)<=10000000000000,'Цена с надбавкой превышает 10 000 000 ₽ за единицу.');
        $numerator=$base*abs($bp);
        $eligible[$i]=[$numerator%10000,$i,intdiv($numerator,10000),$base];
        $fraction+=$numerator%10000;
        $whole+=intdiv($numerator,10000);
    }
    requireValue($eligible||!isset($rule['adjusted_by']),'В наряде нет платных работ по общему прайсу.');
    $extra=intdiv($fraction+5000,10000);
    $sign=$bp<0?-1:1;
    requireValue($total+$sign*($whole+$extra)<=10000000000,'Сумма наряда превышает допустимый предел.');
    usort($eligible,static fn($a,$b)=>($b[0]<=>$a[0])?:($a[1]<=>$b[1]));
    foreach ($eligible as $rank=>[, $i,$amount,$base]) {
        $change=$sign*($amount+(int)($rank<$extra));
        requireValue($base+$change>0,'Скидка обнуляет изделие. Уменьшите процент или укажите основание бесплатной работы.');
        $units[$i]['rate']+=$rule+['adjustment'=>$change,'unit_number'=>$i+1];
    }
}
