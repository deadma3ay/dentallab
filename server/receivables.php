<?php
declare(strict_types=1);

// The date range selects the original charges. Settlement is current, not a
// rewrite of the clinic's statement at the end of the selected period.
function receivableScope(PDO $db,array $user,array $params): array {
    financeAccess($user);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    requireValue(journalPilot($db,$user),
        'Расчёты по работам доступны в журнале нарядов.',403);
    return $scope;
}

function receivableRowsSql(bool $single): string {
    $items=receiptItemBalancesSql($single);
    // A promise describes an expectation, never an allocation. If the debt
    // changes, the original terms remain in history pending manual review.
    return "SELECT b.order_id,b.number,b.clinic_reference,b.item_id::text,b.name,b.teeth,b.doctor,
        COALESCE(b.doctor_id::text,CASE WHEN b.doctor='' THEN 'none' ELSE 'name-'||md5(b.doctor) END) AS doctor_key,
        b.charged_on,b.charge_kind,b.handed_on,b.invoice_id,b.invoice_number,b.pay_due_on,
        b.charged,b.effective,b.effective-b.charged AS correction,b.effective-b.outstanding AS settled,b.outstanding,
        b.entered_at,b.author_id,COALESCE(f.revision,0) AS revision,COALESCE(f.disputed,false) AS disputed,
        COALESCE(f.expectation,'none') AS expectation,f.expected_on,f.expected_amount,
        (b.outstanding>0 AND f.expectation IS DISTINCT FROM 'none' AND f.revision IS NOT NULL AND
            (b.outstanding<>f.outstanding OR b.effective<>f.effective)) AS review,
        (b.outstanding>0 AND b.pay_due_on IS NOT NULL AND b.pay_due_on<(now() AT TIME ZONE dental_zone(b.lab_id))::date) AS overdue
    FROM ($items) b
    LEFT JOIN LATERAL (SELECT revision,disputed,expectation,expected_on,expected_amount,outstanding,effective
        FROM charge_followups n WHERE n.lab_id=b.lab_id AND n.order_id=b.order_id AND n.item_id=b.item_id
        ORDER BY n.revision DESC LIMIT 1) f ON true";
}

function receivables(PDO $db,array $user,array $params,bool $full=false): array {
    $scope=receivableScope($db,$user,$params);
    $from=optionalDate($params,'from','С');
    $to=optionalDate($params,'to','По');
    $today=journalToday();
    requireValue($from&&$to&&$from<=$to&&$to<=$today,'Проверьте даты начислений.');
    $doctor=text($params,'doctor','Врач',40)?:'all';
    $state=text($params,'state','Статус',20)?:'all';
    $term=text($params,'q','Номер или работа',100);
    $exact=preg_match('/^№\s*(\d+)$/uD',$term,$number)===1;
    if ($exact) $term=$number[1];
    $search=$exact?'number::text=term':"(term='' OR strpos(dental_fold(concat_ws(' ',number,clinic_reference,name,teeth,invoice_number)),term)>0)";
    $filter=match($state) {
        'all'=>'true','open'=>'outstanding>0','paid'=>'outstanding=0','overdue'=>'overdue',
        'disputed'=>'disputed','unbilled'=>'invoice_id IS NULL','review'=>'review',
        'promised','transit'=>"outstanding>0 AND NOT review AND expectation='$state'",
        default=>throw new RequestError('Выберите статус из списка.',422),
    };
    $page=max(1,min(10000000,(int)($params['page']??1)));
    $size=25;
    $slice=$full?'':' LIMIT '.$size.' OFFSET '.(($page-1)*$size);
    $items=receivableRowsSql(false);
    $sort='charged_on DESC,number DESC,item_id::bigint';
    $report=query($db,"WITH amounts AS ($items), period AS (
        SELECT * FROM amounts WHERE charged_on BETWEEN ?::date AND ?::date
    ), staff AS (
        SELECT doctor_key AS key,COALESCE(NULLIF((array_agg(doctor ORDER BY charged_on DESC,number DESC))[1],''),'Врач не указан') AS label
        FROM period GROUP BY doctor_key
    ), selected AS (
        SELECT p.* FROM period p CROSS JOIN (SELECT ?::text AS employee, dental_fold(?::text) AS term) args
        WHERE (employee='all' OR employee=p.doctor_key) AND ($filter) AND ($search)
    ), listed AS (
        SELECT * FROM selected ORDER BY $sort $slice
    )
    SELECT count(*) AS count,COALESCE(sum(charged),0)::bigint AS charged,
        COALESCE(sum(correction),0)::bigint AS correction,COALESCE(sum(effective),0)::bigint AS effective,
        COALESCE(sum(settled),0)::bigint AS settled,COALESCE(sum(outstanding),0)::bigint AS outstanding,
        count(*) FILTER(WHERE disputed) AS disputed,
        COALESCE(sum(expected_amount) FILTER (WHERE NOT review AND outstanding>0 AND expectation='promised'),0)::bigint AS promised,
        COALESCE(sum(expected_amount) FILTER (WHERE NOT review AND outstanding>0 AND expectation='transit'),0)::bigint AS transit,
        COALESCE((SELECT jsonb_agg(staff ORDER BY label,key) FROM staff),'[]') AS doctors,
        COALESCE((SELECT jsonb_agg(to_jsonb(l)-'entered_at'-'author_id' ORDER BY $sort) FROM listed l),'[]') AS rows
        FROM selected",[...$scope,...$scope,$scope[0],$from,$to,$doctor,$term])->fetch();
    foreach (['doctors','rows'] as $key) $report[$key]=json_decode($report[$key],true,8,JSON_THROW_ON_ERROR);
    $report['clinic']=query($db,'SELECT name FROM clinics WHERE lab_id=? AND id=?',$scope)->fetchColumn();
    $counts=array_count_values(array_column($report['doctors'],'label'));
    foreach ($report['doctors'] as &$option) {
        if ($counts[$option['label']]>1) $option['label'].=' · '.substr($option['key'],-6);
    }
    unset($option);
    return $report+['page'=>$page,'page_size'=>$size,'from'=>$from,'to'=>$to,'today'=>$today,
        'can_open_order'=>$user['role']==='owner'];
}

function chargeRecord(PDO $db,array $scope,array $params): array {
    $order=id($params['order']??null);
    $item=text($params,'item_id','Работа',19,true);
    requireValue(preg_match('/^[1-9][0-9]{0,18}$/D',$item)===1,'Проверьте номер работы.');
    $items=receivableRowsSql(true);
    $row=query($db,"SELECT a.*,u.name AS author FROM ($items) a LEFT JOIN users u ON u.id=a.author_id
        WHERE a.item_id=?",[...$scope,...$scope,$order,$scope[0],$item])->fetch();
    requireValue((bool)$row,'Начисление не найдено у этой клиники.',404);
    unset($row['author_id']);
    $row['version']=documentVersion([$scope,$row],(int)$row['outstanding']);
    return $row;
}

function chargeHistory(PDO $db,array $user,array $params): array {
    $scope=receivableScope($db,$user,$params);
    $row=chargeRecord($db,$scope,$params);
    $keys=[$scope[0],$row['order_id'],$row['item_id']];
    $row['history']=query($db,'SELECT n.revision,n.disputed,n.expectation,n.expected_on,n.expected_amount,
        n.outstanding,n.note,u.name AS author,n.created_at FROM charge_followups n JOIN users u ON u.id=n.author_id
        WHERE n.lab_id=? AND n.order_id=? AND n.item_id=? AND n.revision<=? ORDER BY n.revision DESC',
        [...$keys,$row['revision']])->fetchAll();
    $row['assignments']=query($db,'SELECT a.reference,a.received_on,x.amount,x.created_at,u.name AS author,
        r.created_at AS reversed_at,r.reason AS reversal_reason
        FROM order_payment_allocations x JOIN clinic_advances a
        ON a.lab_id=x.lab_id AND a.clinic_id=x.clinic_id AND a.id=x.advance_id
        JOIN users u ON u.id=x.author_id
        LEFT JOIN order_allocation_reversals r ON r.lab_id=x.lab_id AND r.clinic_id=x.clinic_id AND r.allocation_id=x.id
        WHERE x.lab_id=? AND x.order_id=? AND x.item_id=? ORDER BY x.created_at DESC,x.id',$keys)->fetchAll();
    // Keep multi-item payments at their original scope, separate from the
    // calculated share of the selected work.
    $row['direct']=query($db,'SELECT p.reference,p.received_on,p.amount,p.created_at,u.name AS author FROM payments p
        LEFT JOIN users u ON u.id=p.author_id WHERE p.lab_id=? AND p.order_id=?
        AND (p.document_id IS NULL OR p.document_id=?) ORDER BY p.created_at DESC,p.id',
        [$scope[0],$row['order_id'],$row['invoice_id']])->fetchAll();
    $tagged=0;
    foreach($row['assignments'] as $entry) if (!$entry['reversed_at']) $tagged+=(int)$entry['amount'];
    $row['share']=max(0,(int)$row['settled']-$tagged);
    return $row;
}

function chargeFollowup(PDO $db,array $user,array $data): array {
    $scope=receivableScope($db,$user,$data);
    $row=chargeRecord($db,$scope,$data);
    requireValue(($data['version']??null)===$row['version'],'Данные изменились. Откройте работу повторно и сверьте остаток.',409);
    $state=text($data,'expectation','Ожидание',16,true);
    $disputed=$data['disputed']??null;
    requireValue(is_bool($disputed)&&in_array($state,['none','promised','transit'],true),'Проверьте состояние оплаты и спора.');
    $note=text($data,'note','Основание',600,true);
    $date=optionalDate($data,'expected_on','Когда ожидаем оплату');
    $amount=null;
    if ($state==='none') {
        requireValue(!$date&&($data['expected_amount']??'')==='','Для снятия ожидания не указывайте сумму или дату.');
    } else {
        $amount=money($data['expected_amount']??null);
        requireValue($amount>0&&$amount<=$row['outstanding'],'Ожидаемая сумма должна быть положительной и не превышать остаток.');
        requireValue($date&&$date>=$row['charged_on'],'Укажите ожидаемую дату с момента начисления.');
    }
    $revision=(int)$row['revision']+1;
    query($db,'INSERT INTO charge_followups(lab_id,clinic_id,order_id,item_id,revision,disputed,expectation,
        expected_on,expected_amount,outstanding,effective,note,author_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [...$scope,$row['order_id'],$row['item_id'],$revision,(int)$disputed,$state,$date,$amount,
            $row['outstanding'],$row['effective'],$note,$user['id']]);
    return ['revision'=>$revision];
}

function receivablesCsv(array $report): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dental-items-'.$report['from'].'-'.$report['to'].'.csv"');
    $out=fopen('php://output','wb');
    fwrite($out,"\xEF\xBB\xBF");
    $write=static fn(array $cells)=>fputcsv($out,$cells,';','"','',"\r\n");
    $money=static fn($amount)=>number_format((int)$amount/100,2,',','');
    $write(['Клиника · '.$report['clinic'],'Начисления с',$report['from'],'по',$report['to'],'Оплата на',$report['today']]);
    $write(['Начислено','Основание','Наряд','Врач','Работа','Зубы','Счёт','Оплатить до','Цена, ₽','Корректировка, ₽',
        'Итого, ₽','Погашено, ₽','Долг, ₽','Спор','Ожидание','Ожидаем, ₽','Когда ожидаем']);
    foreach ($report['rows'] as $r) {
        $active=$r['outstanding']&&!$r['review']&&$r['expectation']!=='none';
        $write([$r['charged_on'],$r['charge_kind']==='readiness'?'ОТК':'Вручение',$r['number'],'Врач · '.$r['doctor'],
            'Работа · '.$r['name'],'Зубы · '.$r['teeth'],$r['invoice_number'],$r['pay_due_on'],$money($r['charged']),
            $money($r['correction']),$money($r['effective']),$money($r['settled']),$money($r['outstanding']),
            $r['disputed']?'Да':'Нет',$r['review']?'Сверить остаток':($active?($r['expectation']==='promised'?'Обещано':'В пути'):''),
            $active?$money($r['expected_amount']):'',$active?$r['expected_on']:'']);
    }
    $write(['Итого','','','','','','','',...array_map($money,[$report['charged'],$report['correction'],
        $report['effective'],$report['settled'],$report['outstanding']])]);
    fclose($out);
    exit;
}
