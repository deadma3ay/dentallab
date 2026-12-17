<?php
declare(strict_types=1);
require_once __DIR__.'/work-fields.php';

// A personal login is permanently scoped to its doctor. A shared clinic
// account may choose one of the doctors available in its own clinic.
function portalDoctor(PDO $db,array $user,string $clinic,array $params): ?string {
    $assigned=$user['clinic_doctor_id']??null;
    $requested=$params['doctor_id']??'';
    requireValue(!$assigned||$requested===''||$requested===$assigned,'Недоступен прайс другого врача.',403);
    $doctor=$assigned?:$requested;
    if (!$doctor) return null;
    return orderDoctor($db,$user['lab_id'],$clinic,['doctor_id'=>$doctor])[0];
}

// Keep personal prices separate from the public projection of the catalogue.
// A contract or an active doctor tariff never receives the general discount.
function portalRates(PDO $db,string $lab,string $clinic,?string $doctor,array $ids): array {
    $ids=array_values(array_unique($ids));
    if (!$ids) return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $day=journalToday();
    $sql=catalogPriceQuery(true,true,true)." LEFT JOIN doctor_rates d ON d.lab_id=i.lab_id
        AND d.clinic_id=c.id AND d.doctor_id=? AND d.catalog_item_id=i.id
        AND d.valid_from<=? AND (d.valid_to IS NULL OR d.valid_to>=?)
        WHERE i.lab_id=? AND i.active AND i.id IN ($in)";
    $rates=[];
    foreach (query($db,$sql,[$clinic,$doctor,$day,$day,$lab,...$ids]) as $c) {
        $id=$c['id'];
        requireValue(!isset($rates[$id]),'Несколько действующих цен одного приоритета. Проверьте прайс.',409);
        $source=$c['doctor_price']!==null?'doctor':($c['clinic_price']!==null?'contract':'catalog');
        $price=(int)($c['doctor_price']??$c['clinic_price']??$c['list_price']);
        $bp=$source==='catalog'?(int)$c['clinic_bp']:0;
        $amount=$price+($bp<=>0)*intdiv($price*abs($bp)+5000,10000);
        $rate=['portal'=>true,'catalog_id'=>$id,'clinic'=>$clinic,'doctor_id'=>$doctor,'as_of'=>$day,
            'currency'=>'RUB','source'=>$source,'revision'=>(int)($c['doctor_revision']??0),
            'pricing_revision'=>(int)$c['pricing_revision'],'price'=>$price,'clinic_bp'=>$bp,
            'tariff_revision'=>$c['tariff_revision'],'contract_revision'=>$c['contract_revision'],
            'tooth_revision'=>$c['tooth_revision'],
            'kind'=>$c['journal_kind']]+array_intersect_key($c,array_flip(['name','sku','unit','material','implant_required','implant_hidden','shade_rule','material_rule']));
        $rates[$id]=['rate'=>$rate,'display'=>$amount,'item'=>$c];
    }
    requireValue(count($rates)===count($ids),'Одна из позиций больше недоступна. Проверьте каталог.',409);
    return $rates;
}

// Project only the applicable price onto a row already scoped to the reader.
// Never expose the private plan or another doctor's tariff to a clinic.
function officeQuote(array $row,array $quote): array {
    $rate=$quote['rate'];
    $row['price']=$quote['display'];
    $row['rate_base']=$rate['price'];
    $row['rate_bp']=$rate['clinic_bp'];
    $row['rate_doctor']=$rate['doctor_id'];
    $row['clinic_adjusted']=$rate['clinic_bp']!==0;
    if ($rate['source']==='doctor') $row['pricing_source']='doctor';
    if (isset($row['entry_revision'])) {
        $row['entry_revision']=hash('sha256',json_encode([$row['entry_revision'],$rate['source'],
            $rate['price'],$rate['clinic_bp'],$rate['pricing_revision'],$rate['contract_revision'],
            $rate['revision'],$rate['source']==='doctor'?$rate['doctor_id']:null],JSON_THROW_ON_ERROR));
        // A private decision is tied to this doctor even when both doctors
        // happen to use the same general tariff.
        $row['decision_version']=hash('sha256',json_encode([$row['entry_revision'],$rate['catalog_id'],
            $rate['clinic'],$rate['doctor_id'],$rate['as_of'],$rate['tooth_revision']],JSON_THROW_ON_ERROR));
    }
    return $row;
}

// A pending order may grow before intake. Redistribute only the rounding
// remainder among lines sharing their original rule. Manual prices are final.
function portalAllocate(array &$lines): int {
    $groups=[];
    foreach ($lines as $index=>$line) {
        $rate=$line['rate'];
        if (!empty($rate['portal'])&&$rate['source']==='catalog') $groups[$rate['applied_bp']??$rate['clinic_bp']][]=$index;
    }
    foreach ($groups as $bp=>$keys) {
        $units=$items=[];
        foreach ($keys as $index) {
            $units[]=['rate'=>['source'=>'catalog','price'=>$lines[$index]['unit_price']]];
            $items[]=['quantity'=>$lines[$index]['quantity']];
        }
        journalAllocate($units,$items,['applied_bp'=>(int)$bp]);
        foreach ($keys as $i=>$index) {
            $change=$units[$i]['rate']['adjustment']??0;
            $lines[$index]['price_adjustment']=$change;
            $lines[$index]['rate']['applied_bp']=(int)$bp;
            $lines[$index]['rate']['adjustment']=$change;
            $lines[$index]['rate']['unit_number']=$index+1;
        }
    }
    $total=0;
    foreach ($lines as $line) $total+=$line['unit_price']*$line['quantity']+$line['price_adjustment'];
    requireValue($total<=10000000000,'Сумма заказа превышает допустимый предел.');
    return $total;
}

function portalExisting(PDO $db,array $scope): array {
    $rows=query($db,'SELECT id::text AS id,quantity,unit_price,price_adjustment,price_snapshot,teeth,no_charge,catalog_item_id
        FROM order_items WHERE lab_id=? AND order_id=? AND canceled_at IS NULL ORDER BY order_items.id',$scope)->fetchAll();
    foreach ($rows as &$row) {
        $row['rate']=json_decode($row['price_snapshot']??'null',true,32,JSON_THROW_ON_ERROR);
        $row['previous']=$row['price_adjustment'];
    }
    return $rows;
}

function portalSaveAdjustments(PDO $db,array $scope,array $rows): void {
    foreach ($rows as $row) {
        if (!isset($row['id'])||$row['previous']===$row['price_adjustment']) continue;
        query($db,'UPDATE order_items SET price_adjustment=?,price_snapshot=? WHERE lab_id=? AND order_id=? AND id=?',
            [$row['price_adjustment'],json_encode($row['rate'],JSON_THROW_ON_ERROR),...$scope,$row['id']]);
    }
}

function portalTeeth(string $value): array {
    if ($value==='') return [];
    requireValue(preg_match('/^[1-4][1-8](?:[ ,]+[1-4][1-8])*$/D',$value)===1,'Проверьте номера FDI.');
    $numbers=preg_split('/[ ,]+/',$value);
    requireValue(count(array_unique($numbers))===count($numbers),'Номер зуба повторяется в одной работе.');
    return $numbers;
}

// Preview uses ids and counts only. Writes repeat the calculation under
// the laboratory lock and derive the actual counts from the FDI selection.
function portalBasket(PDO $db,array $user,string $clinic,?string $doctor,array $items,?string $order=null,bool $preview=false): array {
    $lab=$user['lab_id'];
    $ids=[];
    foreach ($items as $item) {
        requireValue(is_array($item),'Проверьте позиции заказа.');
        if (isset($item['catalog_id'])) $ids[]=id($item['catalog_id']);
    }
    $rates=portalRates($db,$lab,$clinic,$doctor,$ids);
    $lines=$order?portalExisting($db,[$lab,$order]):[];
    $old=count($lines);
    $versions=$summary=[];
    $prior=0;
    foreach ($lines as $line) {
        $prior+=$line['unit_price']*$line['quantity']+$line['price_adjustment'];
    }
    $existing=array_map(static fn($v)=>[$v['id'],$v['quantity'],$v['unit_price'],$v['price_adjustment'],$v['no_charge']],$lines);
    foreach ($items as $i=>$item) {
        if (!isset($item['catalog_id'])) {
            requireValue(!$order&&!$preview,'Выберите позицию из каталога.');
            $raw=orderLine($db,$user,$clinic,$item);
            $lines[]=['raw'=>$raw,'rate'=>null,'quantity'=>$raw[4],'unit_price'=>$raw[5],'price_adjustment'=>0,
                'implant_system'=>text($item,'implant_system','Система импланта',100)];
            continue;
        }
        ['rate'=>$rate,'display'=>$display,'item'=>$catalog]=$rates[$item['catalog_id']];
        $kind=$rate['kind'];
        $count=countValue($item['quantity']??null,100);
        $teeth=[];
        if (!$preview) {
            $item=workFieldValues($rate,$kind,$item,false,$i+1)+$item;
            if (in_array($kind,['single','bridge'],true)) {
                $teeth=portalTeeth(text($item,'teeth','Зубы FDI',100));
                if ($teeth) {
                    requireValue($count===1||$count===count($teeth),'Количество не совпадает с выбранными зубами.');
                    $count=count($teeth);
                }
            }
            if ($kind==='model') requireValue(text($item,'teeth','Зубы FDI',100)==='','Для модели зубы не указывают.');
            if (in_array($kind,['repair','kit'],true))
                $item['teeth']=implode(' ',portalTeeth(text($item,'teeth','Зубы FDI',100)));
        }
        requireValue($kind!=='bridge'||$count>=2,'Укажите минимум два звена моста.');
        $size=$kind==='single'?$count:1;
        requireValue(count($lines)+$size<=20,'В наряде может быть до 20 выдаваемых изделий.');
        $versions[]=[$rate,$count];
        $summary[]=['catalog_id'=>$rate['catalog_id'],'source'=>$rate['source'],'price'=>$display,
            'base'=>$rate['price'],'applied_bp'=>$rate['clinic_bp'],
            'fields'=>workFieldRules($rate,$kind),'material'=>$rate['material'],
            'kind'=>$kind,'quantity'=>$count,'units'=>$size,'amount'=>0,'adjustment'=>0,'unpriced'=>$rate['price']===0];
        $position=count($summary)-1;
        $rate['work_number']=$old+$i+1;
        $catalog['price']=$display;
        $catalog['pricing_source']=$rate['source']==='doctor'?'contract':$catalog['pricing_source'];
        for ($j=0;$j<$size;$j++) {
            $quantity=$kind==='single'?1:$count;
            $entry=['rate'=>$rate,'quantity'=>$quantity,'unit_price'=>$rate['price'],'price_adjustment'=>0,'position'=>$position];
            if (!$preview) {
                $item['quantity']=$quantity;
                if ($kind==='single') $item['teeth']=$teeth[$j]??'';
                if ($kind==='bridge') $item['teeth']=implode(' ',$teeth);
                $line=orderLine($db,$user,$clinic,$item,$catalog);
                $line[5]=$rate['price'];
                $entry['raw']=$line;
                $entry['implant_system']=text($item,'implant_system','Система импланта',100);
                $entry['work_content']=in_array($kind,['repair','kit'],true)?text($item,'work_content','Состав работы',300):'';
            }
            $lines[]=$entry;
        }
    }
    requireValue(count($lines)<=20,'В наряде может быть до 20 выдаваемых изделий.');
    if (!$preview) {
        $positions=array_map(static fn($v)=>isset($v['raw'])?
            ['teeth'=>$v['raw'][1],'catalog_item_id'=>$v['raw'][6]]:$v,$lines);
        $conflict=toothConflict($db,$lab,$positions);
        requireValue(!$conflict,$conflict??'');
    }
    $total=portalAllocate($lines);
    foreach ($lines as $line) if (isset($line['position'])) {
        $summary[$line['position']]['amount']+=$line['unit_price']*$line['quantity']+$line['price_adjustment'];
        $summary[$line['position']]['adjustment']+=$line['price_adjustment'];
    }
    $version=hash('sha256',json_encode([$lab,$clinic,$doctor,$order,$existing,$versions],JSON_THROW_ON_ERROR));
    $quote=['rows'=>$summary,'total'=>$total,'change'=>$total-$prior,'version'=>$version,
        'unpriced'=>(bool)array_filter($lines,fn($r)=>!$r['unit_price']&&empty($r['no_charge']))];
    if ($preview) {
        $pairs=toothPairs($db,$lab,[...$ids,...array_column($lines,'catalog_item_id')]);
        if ($pairs) $quote['together']=$pairs;
        return $quote;
    }
    return ['lines'=>$lines,'total'=>$total,'version'=>$version];
}

function portalPreview(PDO $db,array $user,string $clinic,?string $doctor,array $params): array {
    $order=null;
    if (!empty($params['extend'])) {
        $current=visibleOrder($db,$user,$params['extend']);
        requireValue($current['clinic_id']===$clinic&&$current['doctor_id']===$doctor
            &&in_array($current['status'],['new','waiting'],true)&&!$current['warranty']&&!$current['handover_mode'],
            'Заявка изменилась. Откройте её заново.',409);
        $order=$current['id'];
    }
    $parts=explode(',',text($params,'basket','Позиции',860,true));
    requireValue(count($parts)<=20,'Добавьте до 20 работ.');
    $items=[];
    foreach ($parts as $part) {
        $pair=explode(':',$part);
        requireValue(count($pair)===2,'Проверьте состав работ.');
        $items[]=['catalog_id'=>id($pair[0]),'quantity'=>countValue($pair[1],100)];
    }
    return portalBasket($db,$user,$clinic,$doctor,$items,$order,true);
}

function checkPortalBasket(array $data,array $basket): void {
    // Older clients submit catalog_price only. Their prices are still computed
    // by the server, never taken from the body.
    if (array_key_exists('basket_version',$data)) requireValue($data['basket_version']===$basket['version'],
        'Изменились состав или тариф. Обновите расчёт и сравните суммы.',409);
}

function insertPortalItems(PDO $db,string $lab,string $order,array $lines,array $places=[]): void {
    portalSaveAdjustments($db,[$lab,$order],$lines);
    foreach ($lines as $entry) if (!isset($entry['id'])) {
        $id=insertOrderLine($db,$lab,$order,$entry['raw'],$entry['rate']?['rate'=>$entry['rate']]:null,$entry['implant_system'],$entry['work_content']??'');
        if ($places) attachAddedSamples($db,$lab,$order,$id,$places);
    }
}
