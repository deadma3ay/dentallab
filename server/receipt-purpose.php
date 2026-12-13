<?php
declare(strict_types=1);

// Parse the entire designation. Never guess from bare numbers, sums, dates or payer details.
function receiptPurposeRefs(string $raw): array {
    $value=mb_strtolower(str_replace(['Ё','ё'],['Е','е'],$raw));
    $value=trim(preg_replace('/[\p{Z}\s]+/u',' ',$value));
    $value=preg_replace('/^оплата +/u','',$value);
    $value=preg_replace('/(?:[,;.]? +без ндс)?\.?$/uD','',$value);
    $parts=preg_split('/ *(?:,|;| и ) */u',$value);
    requireValue(count($parts)<=100,'В одном назначении можно указать до 100 номеров.');
    $kind=null;
    $refs=[];
    foreach ($parts as $part) {
        $ok=preg_match('/^(?:(?:по|за) +)?(?:(счет(?:а|у|ам|ов)?|(?:наряд|заказ)(?:а|у|ы|ам|ов)?|долг(?:и|у|ам)?) *(?:\: *)?)?(?:№|#|n)? *([0-9]{1,18})(?: +от +([0-9]{2}\.[0-9]{2}\.[0-9]{4}))?$/uD',$part,$m);
        requireValue((bool)$ok,'Не удалось разобрать назначение целиком. Укажите, например, «Счёт № 12, наряды № 31 и 32» или выберите работы вручную.');
        if ($m[1]!=='') {
            $kind=match(true) {
                str_starts_with($m[1],'счет')=>'invoice',
                str_starts_with($m[1],'долг')=>'opening',
                default=>'order',
            };
        }
        requireValue($kind!==null,'Уточните тип номера. Начните со слова «Счёт», «Наряд» или «Долг».');
        $number=$kind==='invoice'?ltrim($m[2],'0'):$m[2];
        requireValue($number!==''&&trim($number,'0')!=='','Проверьте номер в назначении платежа.');
        $key=$kind.'-'.$number;
        $label=['invoice'=>'Счёт','opening'=>'Начальный долг','order'=>'Наряд'][$kind].' № '.$number;
        requireValue(!isset($refs[$key]),$label.' указан дважды.');
        $date=$m[3]??null;
        requireValue(!$date||$kind==='invoice','Дата после номера допускается только для счёта. Уточните назначение.');
        $refs[$key]=compact('number','kind','label','date');
    }
    return $refs;
}

// Only the selected payer's payable items are eligible. Bind *all* references to the
// preview, including those after the money runs out. A receipt can pay an item once.
function receiptPurposePlan(PDO $db,array $scope,string $purpose,array $targets,int $amount): array {
    $refs=receiptPurposeRefs($purpose);
    $opening=[];
    $dates=[];
    if (array_filter($refs,fn($r)=>$r['kind']==='opening')) {
        $opening=query($db,'SELECT legacy_number,count(*) FROM clinic_opening_lines
            WHERE lab_id=? AND clinic_id=? AND legacy_number IS NOT NULL GROUP BY legacy_number',$scope)->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $dated=array_column(array_filter($refs,fn($r)=>$r['date']!==null),'number');
    if ($dated) {
        $dates=query($db,"SELECT d.number,to_char(COALESCE(d.issued_on,(d.created_at AT TIME ZONE dental_zone(d.lab_id))::date),'DD.MM.YYYY')
            FROM documents d JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
            WHERE d.lab_id=? AND o.clinic_id=? AND d.kind='invoice' AND d.number::text=ANY(?::text[])",
            [...$scope,'{'.implode(',',$dated).'}'])->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $index=[];
    foreach ($targets as $row) {
        $key=(empty($row['opening'])?'order-':'opening-').$row['number'];
        if (isset($refs[$key])) $index[$key][]=$row;
        if ($row['invoice_number']!==null&&isset($refs['invoice-'.$row['invoice_number']]))
            $index['invoice-'.$row['invoice_number']][]=$row;
    }
    $seen=$groups=$chosen=$allOrders=[];
    $free=$amount;
    foreach ($refs as $key=>$ref) {
        $label=$ref['label'];
        $match=$index[$key]??[];
        requireValue($match!==[],$label.' не найден среди открытых долгов выбранной клиники. Проверьте номер, плательщика и остаток.',409);
        if ($ref['kind']==='opening') requireValue(($opening[$ref['number']]??0)===1,
            $label.' встречается несколько раз. Выберите строку вручную.',409);
        if ($ref['date']) requireValue(($dates[$ref['number']]??null)===$ref['date'],
            $label.' имеет другую дату. Сверьте документ.',409);
        $balance=$applied=0;
        $orders=[];
        foreach ($match as $row) {
            $item=$row['item_id'];
            requireValue(!isset($seen[$item]),$label.' пересекается с другим назначением. Оставьте один вариант для каждой работы.',409);
            $seen[$item]=true;
            $allOrders[$row['order_id']??$item]=true;
            $orders[$row['order_id']??$item]=(string)$row['number'];
            $due=(int)$row['outstanding'];
            $value=min($free,$due);
            $balance+=$due;
            if ($value>0) $chosen[]=$row+['amount'=>$value,'explicit'=>true,'purpose_label'=>$label];
            $applied+=$value;
            $free-=$value;
        }
        $groups[]=$ref+['orders'=>array_values($orders),'balance'=>$balance,'applied'=>$applied];
    }
    $snapshot=['text'=>$purpose,'matches'=>$groups,'assigned'=>$amount-$free,'count'=>count($allOrders)];
    return [$chosen,$free,$seen,$snapshot];
}
