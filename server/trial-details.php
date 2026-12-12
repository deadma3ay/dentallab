<?php
declare(strict_types=1);

// All keys belong to a single source, organization and snapshot. No live user,
// stock, payroll, invoice or order ID is inferred from the values in this file.
const TRIAL_TYPES=[
    'изделие'=>'item','операция'=>'operation','техник'=>'worker','ведомость'=>'statement',
    'документ'=>'document','место'=>'package','примерка'=>'fitting','передача'=>'handoff',
];

function trialSampleDetails(): array {
    $one=['order_key'=>'O-01'];
    $two=['order_key'=>'O-02'];
    $stock=['quantity'=>'2','unit'=>'шт.'];
    $done=['closed'=>'2025-03-31','statement'=>'S-A','worker'=>'T-A'];
    return [
        ['type'=>'Техник','key'=>'T-A','name'=>'Техник А'],
        ['type'=>'Техник','key'=>'T-B','name'=>'Техник Б'],
        ['type'=>'Изделие','key'=>'I-01','name'=>'Коронки 11, 12','code'=>'ZRO','price'=>'4500']+$one+$stock,
        ['type'=>'Изделие','key'=>'I-02','name'=>'Мост 14–16','code'=>'BR','quantity'=>'1','unit'=>'шт.','price'=>'8400']+$two,
        ['type'=>'Операция','key'=>'T-01','name'=>'Моделирование','code'=>'CAD','item_key'=>'I-01',
            'rate'=>'350','amount'=>'700']+$one+$stock+$done,
        ['type'=>'Операция','key'=>'T-02','name'=>'Обработка','code'=>'FIN','item_key'=>'I-01','rate'=>'500',
            'amount'=>'1000','worker'=>'T-B','statement'=>'S-B']+$one+$stock+$done,
        ['type'=>'Операция','key'=>'T-03','name'=>'Подготовка партии','code'=>'PREP','quantity'=>'1','unit'=>'наряд',
            'rate'=>'150','amount'=>'150']+$one+$done,
        ['type'=>'Операция','key'=>'T-04','name'=>'Моделирование моста','code'=>'CAD','item_key'=>'I-02','worker'=>'T-A',
            'quantity'=>'1','unit'=>'шт.','rate'=>'600','due'=>'2025-05-07']+$two,
        ['type'=>'Ведомость','key'=>'S-A','name'=>'Март','worker'=>'T-A','number'=>'В-31','created'=>'2025-03-31','amount'=>'850'],
        ['type'=>'Ведомость','key'=>'S-B','name'=>'Март','worker'=>'T-B','number'=>'В-32','created'=>'2025-03-31','amount'=>'1000'],
        ['type'=>'Документ','key'=>'D-01','name'=>'Счёт','number'=>'С-041','created'=>'2025-04-04','amount'=>'9000']+$one,
        ['type'=>'Документ','key'=>'D-02','name'=>'Акт','number'=>'А-018','created'=>'2025-04-03','amount'=>'9000']+$one,
        ['type'=>'Передача','key'=>'H-01','name'=>'Самовывоз','holder'=>'Представитель клиники',
            'delivered'=>'2025-04-03','amount'=>'9000']+$one,
        ['type'=>'Место','key'=>'P-02','name'=>'Коробка 18','holder'=>'Участок CAD','item_key'=>'I-02']+$two,
        ['type'=>'Примерка','key'=>'F-02','name'=>'Примерка каркаса','item_key'=>'I-02','due'=>'2025-05-08']+$two,
    ];
}

function trialDetailRecord(array $row,string $day,bool $excel,string $type): array {
    requireValue(isset($row['order_key']),'Для этих строк нужен расширенный шаблон и сопоставление его столбцов.');
    $fields=match($type) {
        'worker'=>[],
        'item'=>['order_key','code','quantity','unit','price'],
        'operation'=>['order_key','code','worker','quantity','unit','rate'],
        'statement'=>['worker','number','created','amount'],
        'document'=>['order_key','number','created','amount'],
        'package'=>['order_key','holder'],
        'fitting'=>['order_key','due'],
        'handoff'=>['order_key','holder','delivered','amount'],
    };
    $optional=match($type) {
        'operation'=>['item_key','due','closed','amount','statement'],
        'fitting'=>['item_key','closed'],
        'handoff','package'=>['item_key'],
        default=>[],
    };
    $labels=TRIAL_COLUMNS+TRIAL_EXTRA;
    $out=['type'=>$type,'key'=>text($row,'key','Код',80,true),'name'=>text($row,'name','Название',180,true)];
    foreach ($row as $k=>$value) {
        if (isset($out[$k])) continue;
        $required=in_array($k,$fields,true);
        if (!$required&&$value==='') continue;
        requireValue($required||in_array($k,$optional,true),'Лишнее поле для этого типа строки — '.$labels[$k].'.');
        requireValue($value!=='','Заполните поле «'.$labels[$k].'».');
        if (in_array($k,['closed','delivered','created','due'],true)) {
            $out[$k]=trialDate($value,$k,$excel);
            requireValue($k==='due'||$out[$k]<=$day,'Дата «'.$labels[$k].'» позже даты переноса.');
        } elseif (in_array($k,['price','rate','amount'],true)) $out[$k]=trialMoney($value,$labels[$k]);
        elseif ($k==='quantity') $out[$k]=countValue($value,10000);
        else $out[$k]=text($row,$k,$labels[$k],$k==='holder'?140:80,true);
    }
    if (isset($out['unit'])) requireValue(in_array($out['unit'],['шт.','зв.','компл.','ед.','пара','наряд'],true),
        'Проверьте единицу работы.');
    if ($type==='item') requireValue($out['unit']!=='наряд','Укажите единицу изделия.');
    if ($type==='operation') {
        if ($out['unit']==='наряд') {
            requireValue($out['quantity']===1&&!isset($out['item_key']),'Операция за наряд выполняется один раз без кода изделия.');
        } else requireValue(isset($out['item_key']),'Выберите изделие для операции.');
        if (isset($out['closed'])) {
            requireValue(($out['amount']??null)===$out['quantity']*$out['rate'],'Сумма операции должна совпадать с количеством × ставкой.');
        } else {
            requireValue(isset($out['due']),'Укажите срок незавершённой операции.');
            requireValue(!isset($out['amount'])&&!isset($out['statement']),'Открытая операция не может попасть в выработку или ведомость.');
        }
    }
    return $out;
}

function trialValidateDetails(array $records,callable $fail,callable $unique): array {
    $byType=$itemTotals=$statementTotals=$transfers=$byOrder=$operations=[];
    $audit=['orders'=>0,'open'=>0,'work'=>0,'booked'=>0,'documents'=>0,'places'=>0,'workers'=>[]];
    foreach ($records as $line=>$r) $byType[$r['type']][$r['key']]=$line;
    $get=static fn($kind,$key)=>$records[$byType[$kind][$key]??0]??null;
    $workers=[];
    foreach ($records as $line=>$r) {
        $type=$r['type'];
        if ($type==='order'||$type==='clinic'||$type==='worker') continue;
        $order=$get('order',$r['order_key']??'');
        if ($type!=='statement') {
            if (!$order) { $fail($line,'Нет наряда с кодом '.$r['order_key'].'.'); continue; }
            $oid=$order['key'];
            foreach (['due','created','closed','delivered'] as $date) {
                if (isset($r[$date])&&$r[$date]<$order['created']) $fail($line,'Дата раньше создания наряда '.$order['number'].'.');
            }
            if (isset($r['item_key'])) {
                $item=$get('item',$r['item_key']);
                if (!$item||$item['order_key']!==$oid) $fail($line,'В этом наряде нет изделия '.$r['item_key'].'.');
            }
        }
        if (isset($r['worker'])&&!$get('worker',$r['worker'])) $fail($line,'Нет техника с кодом '.$r['worker'].'.');
        switch ($type) {
            case 'item':
                $itemTotals[$oid]=($itemTotals[$oid]??0)+$r['quantity']*$r['price'];
                $byOrder[$oid]=($byOrder[$oid]??0)+$r['quantity'];
                break;
            case 'statement':
                $unique('sheet:'.json_encode([$r['worker'],$r['number']]),$line,'Повтор номера ведомости техника.');
                break;
            case 'operation':
                $operations[$oid]=true;
                $worker=$r['worker'];
                $workers[$worker]??=['code'=>$worker,'name'=>$get('worker',$worker)['name']??$worker,'work'=>0,'booked'=>0,'open'=>0];
                $unique('task:'.json_encode([$oid,$r['item_key']??null,$r['code'],$worker]),$line,
                    'Работа техника повторяется. Проверьте код операции и изделие.');
                if (!isset($r['closed'])) {
                    if ($order['closed']) $fail($line,'В закрытом наряде есть незавершённая операция.');
                    $workers[$worker]['open']++;
                    $audit['open']++;
                    break;
                }
                if ($order['closed']&&$r['closed']>$order['closed']) $fail($line,'Операция завершена позже даты закрытия наряда в цехе.');
                $audit['work']+=$r['amount'];
                $workers[$worker]['work']+=$r['amount'];
                if (isset($r['statement'])) {
                    $key=$r['statement'];
                    $sheet=$get('statement',$key);
                    if (!$sheet||$sheet['worker']!==$worker) $fail($line,'Нет ведомости этого техника с кодом '.$key.'.');
                    elseif ($sheet['created']<$r['closed']) $fail($line,'Ведомость составлена до выполнения операции.');
                    $statementTotals[$key]=($statementTotals[$key]??0)+$r['amount'];
                    $audit['booked']+=$r['amount'];
                    $workers[$worker]['booked']+=$r['amount'];
                }
                break;
            case 'document':
                $unique('paper:'.json_encode([$oid,mb_strtolower($r['name']),$r['number']]),$line,'Повтор документа наряда.');
                $audit['documents']++;
                break;
            case 'handoff':
                $transfers[$oid]['sum']=($transfers[$oid]['sum']??0)+$r['amount'];
                $transfers[$oid]['day']=max($transfers[$oid]['day']??'',$r['delivered']);
                break;
            case 'package': $audit['places']++; break;
        }
    }
    $money=static fn(int $amount)=>number_format($amount/100,2,',',' ').' ₽';
    foreach ($byType['order']??[] as $key=>$line) {
        $order=$records[$line];
        $audit['orders']++;
        if (!isset($itemTotals[$key])) $fail($line,'В файле нет изделий этого наряда.');
        else {
            if ($itemTotals[$key]!==$order['price'])
                $fail($line,'По изделиям '.$money($itemTotals[$key]).', в наряде '.$money($order['price']).
                    '. Разница '.$money(abs($itemTotals[$key]-$order['price'])).'.');
            if ($byOrder[$key]!==$order['quantity'])
                $fail($line,'Количество по изделиям '.$byOrder[$key].', в наряде '.$order['quantity'].'.');
        }
        if (!$order['closed']&&!isset($operations[$key])) $fail($line,'Нет плана операций незакрытого наряда.');
        $sum=$transfers[$key]['sum']??0;
        if ($sum!==$order['charged']) $fail($line,'По передачам '.$money($sum).', начислено '.$money($order['charged']).
            '. Разница '.$money(abs($sum-$order['charged'])).'.');
        if (($transfers[$key]['day']??'')!==$order['delivered'])
            $fail($line,'Дата последней передачи не совпадает с нарядом.');
    }
    foreach ($byType['statement']??[] as $key=>$line) {
        $sum=$statementTotals[$key]??null;
        $declared=$records[$line]['amount'];
        if ($sum===null) $fail($line,'У ведомости нет выполненных операций в этом файле.');
        elseif ($sum!==$declared) $fail($line,'Итог ведомости не совпал. В ведомости '.$money($declared).
            ', по операциям '.$money($sum).'. Разница '.$money(abs($sum-$declared)).'.');
    }
    $audit['workers']=array_values($workers);
    return $audit;
}
