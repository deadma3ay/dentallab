<?php
declare(strict_types=1);
require_once __DIR__.'/package-eligibility.php';

// A waiver is an explicit decision. Do not infer it from a missing tariff.
const OFFICE_FREE_ORDER = "(o.handover_mode IS NULL AND o.total=0 AND EXISTS (
    SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
        AND i.no_charge AND i.canceled_at IS NULL))";

function officeFreeOrder(PDO $db,array $order): bool {
    return !$order['handover_mode']&&(int)$order['total']===0&&(bool)query($db,
        'SELECT 1 FROM orders o WHERE o.lab_id=? AND o.id=? AND '.OFFICE_FREE_ORDER,
        [$order['lab_id'],$order['id']])->fetchColumn();
}

function prepareBilling(PDO $db,array $order): void {
    if ($order['warranty']||!empty($order['handover_mode'])) return;
    if (officeFreeOrder($db,$order)) return;
    query($db,"INSERT INTO billing_preparations(lab_id,order_id,mode)
        SELECT lab_id,?,billing_mode FROM clinics WHERE lab_id=? AND id=? AND billing_mode<>'manual'
        ON CONFLICT(lab_id,order_id) DO NOTHING",[$order['id'],$order['lab_id'],$order['clinic_id']]);
}

// Search inside the authorised set, before pagination. A direct link is only a sort hint.
function billingSearch(PDO $db,string $sql,array $scope,array $params,bool $preparations): array {
    $q=text($params,'q','Поиск',100);
    $paged=isset($params['page']);
    $offset=$paged?(countValue($params['page'],100000)-1)*30:0;
    $limit=$paged?30:($preparations?200:100);
    if ($preparations&&($params['mode']??'')==='handoff'&&isset($params['suggest_clinic'])) {
        $sql="SELECT * FROM ($sql) choices WHERE choices.clinic_id=?";
        $scope[]=id($params['suggest_clinic']);
        if (isset($params['basis'])) {
            $sql.=' AND choices.accrual_basis=?';
            $scope[]=text($params,'basis','Основание',12,true);
        }
        $limit=50;
        $offset=0;
        $paged=true;
    }
    $pinned=!$preparations&&$q===''&&($params['target']??'')!==''?id($params['target']):null;
    $filter='true';
    $facets='';
    if ($preparations&&in_array($params['mode']??'',['monthly','handoff'],true)) {
        $period=text($params,'period','Период',7);
        $doctor=text($params,'doctor','Врач',220);
        $facets=", (SELECT jsonb_agg(DISTINCT period ORDER BY period DESC) FROM eligible) AS periods,
            (SELECT jsonb_agg(d ORDER BY d.label,d.key) FROM (SELECT DISTINCT
                COALESCE(doctor_id::text,'name:'||doctor) AS key,
                CASE WHEN doctor_id IS NULL THEN doctor ELSE doctor||' · '||clinic END AS label
                FROM eligible WHERE doctor<>'' AND (period=inp.month OR inp.month='')) d) AS doctors";
        $filter="(e.period=inp.month OR inp.month='') AND
            (inp.staff='' OR COALESCE(e.doctor_id::text,'name:'||e.doctor)=inp.staff)";
    }
    $sort=($preparations?'ready_on DESC,':'').'number DESC';
    $scope[]=$q;
    $scope[]=$pinned;
    $scope[]=($period??'')==='all'?'':($period??'');
    $scope[]=($doctor??'')==='all'?'':($doctor??'');
    $id=$preparations?'order_id':'id';
    $result=query($db,"WITH eligible AS ($sql),
        inp AS (SELECT dental_fold(?::text) AS term,?::uuid AS pinned,?::text AS month,?::text AS staff),
        filtered AS (
            SELECT e.*,CASE WHEN e.$id=inp.pinned THEN 3
                WHEN e.number::text=regexp_replace(inp.term,'^№ *','') THEN 2
                WHEN inp.term<>'' AND inp.term IN (dental_fold(e.clinic_reference),dental_fold(e.case_code)) THEN 1 ELSE 0 END AS relevance
            FROM eligible e CROSS JOIN inp WHERE $filter AND
                (inp.term='' OR e.number::text=regexp_replace(inp.term,'^№ *','')
                 OR strpos(dental_fold(concat_ws(' ',e.number,e.title,e.clinic,e.doctor,e.case_code,e.clinic_reference)),inp.term)>0)
        ), page AS (SELECT * FROM filtered ORDER BY relevance DESC,$sort LIMIT $limit OFFSET $offset)
        SELECT (SELECT count(*) FROM filtered) AS count,
            (SELECT jsonb_agg(to_jsonb(p)-'relevance' ORDER BY relevance DESC,$sort) FROM page p) AS rows
            $facets FROM inp",$scope)->fetch();
    foreach (['rows','periods','doctors'] as $key) $result[$key]=json_decode($result[$key]??'[]',true,8,JSON_THROW_ON_ERROR);
    return $paged?$result:$result['rows'];
}

function billingPreparations(PDO $db,array $user,array $params=[]): array {
    $mode=$params['mode']??'';
    $grant=invoiceReadAccess($db,$user,$mode==='handoff');
    // Hide identifying fields before full-text search, doctor filters and counts.
    $info=$grant?"'' AS title,'' AS case_code,'' AS clinic_reference,'' AS doctor,NULL::uuid AS doctor_id":
        'o.title,o.case_code,o.clinic_reference,o.doctor,o.doctor_id';
    requireValue(in_array($mode,['','monthly','per_order','handoff'],true),'Укажите режим подготовки.');
    if ($mode==='handoff') return billingSearch($db,"SELECT o.id AS order_id,'handoff' AS mode,
        h.ready_on,to_char(h.ready_on,'YYYY-MM') AS period,o.accrual_basis,o.accrual_revision,
        o.number,$info,h.total+COALESCE(adj.delta,0) AS total,c.id AS clinic_id,c.name AS clinic
        FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        LEFT JOIN dental_released_adjustments adj ON adj.lab_id=o.lab_id AND adj.order_id=o.id
        JOIN LATERAL (SELECT max(a.charged_on) AS ready_on,sum(a.amount) AS total FROM dental_charge_events a
            WHERE a.lab_id=o.lab_id AND a.order_id=o.id) h ON h.total=o.total
        WHERE o.lab_id=? AND o.handover_mode IS NOT NULL AND NOT o.warranty
        AND (o.status IN ('delivered','closed') OR (o.accrual_basis='ready' AND o.status IN ('ready','transferred')))
        AND NOT EXISTS(SELECT 1 FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind='invoice')
        AND NOT EXISTS(SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)",
        [$user['lab_id']],$params,true);
    $scope=[$user['lab_id']];
    if ($mode!=='') $scope[]=$mode;
    $modeFilter=$mode!==''?'AND p.mode=?':'';
    return billingSearch($db,"SELECT p.order_id,p.mode,p.ready_on,to_char(p.ready_on,'YYYY-MM') AS period,o.case_code,o.clinic_reference,
        o.number,o.title,o.total,o.doctor_id,o.doctor,c.id AS clinic_id,c.name AS clinic,
        (SELECT count(*) FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind<>'work_order') AS issued_count
        FROM billing_preparations p JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        WHERE p.lab_id=? $modeFilter AND o.status IN ('ready','transferred','delivered','closed')
        AND NOT EXISTS(SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)
        AND (SELECT count(*) FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind<>'work_order')
            < CASE WHEN p.mode='monthly' THEN 1 ELSE 3 END",$scope,$params,true);
}

function handoffInvoiceDraft(PDO $db,array $user,string $clinic,string $period,array $ids,bool $useCredit,array $reserved=[]): array {
    invoiceReadAccess($db,$user,true);
    $lab=$user['lab_id'];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $orders=query($db,"SELECT o.id,o.number,o.title,o.total+COALESCE(adj.delta,0) AS total,o.doctor,h.ready_on,
        COALESCE(adj.delta,0) AS prior_correction,o.accrual_basis,o.accrual_revision,
        COALESCE((SELECT sum(p.amount) FROM payments p WHERE p.lab_id=o.lab_id AND p.order_id=o.id AND p.document_id IS NULL),0)
        +COALESCE((SELECT sum(x.amount) FROM dental_open_allocations x WHERE x.lab_id=o.lab_id AND x.order_id=o.id),0) AS paid_before_issue
        FROM orders o LEFT JOIN dental_released_adjustments adj ON adj.lab_id=o.lab_id AND adj.order_id=o.id
        JOIN LATERAL (
            SELECT max(c.charged_on) AS ready_on,sum(c.amount) AS total FROM dental_charge_events c
            WHERE c.lab_id=o.lab_id AND c.order_id=o.id
        ) h ON h.total=o.total
        WHERE o.lab_id=? AND o.clinic_id=? AND o.id IN ($in) AND o.handover_mode IS NOT NULL AND NOT o.warranty
        AND (o.status IN ('delivered','closed') OR (o.accrual_basis='ready' AND o.status IN ('ready','transferred')))
        AND to_char(h.ready_on,'YYYY-MM')=?
        AND NOT EXISTS(SELECT 1 FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind='invoice')
        AND NOT EXISTS(SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)
        ORDER BY o.number",[$lab,$clinic,...$ids,$period])->fetchAll();
    requireValue(count($orders)===count($ids),'Выберите наряды одной клиники с полным начислением за один месяц без выставленного счёта.',409);
    requireValue(count(array_unique(array_column($orders,'accrual_basis')))===1,
        'У нарядов разные основания начисления. Подготовьте отдельные счета.',409);
    $items=query($db,"SELECT concat_ws(' · ',i.name,NULLIF(i.teeth,'')) AS name,i.quantity,i.unit_price,i.sku,i.unit,i.teeth,o.number AS order_number,
        i.price_adjustment,(i.price_snapshot->>'applied_bp')::integer AS applied_bp,c.item_id::text,c.handoff_id,c.amount FROM order_charges c
        JOIN orders o ON o.lab_id=c.lab_id AND o.id=c.order_id
        JOIN order_items i ON i.lab_id=c.lab_id AND i.order_id=c.order_id AND i.id=c.item_id
        WHERE c.lab_id=? AND c.order_id IN ($in) AND i.canceled_at IS NULL
        ORDER BY o.number,i.id",[$lab,...$ids])->fetchAll();
    requireValue(count($items)<=500,'Выберите меньшую группу. В счёте может быть до 500 строк.');
    $total=array_sum(array_column($orders,'total'));
    $previous=array_sum(array_column($orders,'prior_correction'));
    requireValue($total>=0&&$total<=10000000000&&array_sum(array_column($items,'amount'))+$previous===$total,
        'Проверьте начисления по выбранным нарядам.',409);
    foreach ($items as $item) requireValue($item['quantity']*$item['unit_price']+$item['price_adjustment']===(int)$item['amount'],
        'Стоимость работы отличается от начисления. Проверьте наряд № '.$item['order_number'].'.',409);
    $ready=$orders[0]['accrual_basis']==='ready';
    $snapshot=['order_number'=>$orders[0]['number'],'title'=>($ready?'Работы после ОТК за ':'Сданные работы за ').$period,'period'=>$period,
        'accrual_basis'=>$orders[0]['accrual_basis'],
        'charge_label'=>$ready?'Начислено после ОТК полных нарядов':'Начислено при получении изделий',
        'by_handoff'=>true,'orders'=>$orders,'prior_correction'=>$previous,'paid_before_issue'=>array_sum(array_column($orders,'paid_before_issue')),
        'seller'=>query($db,'SELECT '.partyColumns('lab').' FROM labs WHERE id=?',[$lab])->fetch(),
        'client'=>query($db,'SELECT '.partyColumns('clinic').' FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetch(),
        'items'=>$items,'operations'=>[]];
    $credits=[];
    $remaining=$total-$snapshot['paid_before_issue'];
    if ($user['role']==='owner'&&$remaining>0) {
        $base=clinicAdvanceScope('AND a.amount>moves.used');
        $funds=query($db,"SELECT a.id,a.reference,a.amount-moves.used AS available $base
            ORDER BY COALESCE(a.received_on,(a.created_at AT TIME ZONE dental_zone(a.lab_id))::date),a.created_at,a.id",
            [$lab,$clinic]);
        while ($remaining>0&&($row=$funds->fetch())) {
            $amount=min($remaining,(int)$row['available']-($reserved[$row['id']]??0));
            if ($amount<=0) continue;
            $credits[]=['id'=>$row['id'],'reference'=>$row['reference'],'amount'=>$amount];
            $remaining-=$amount;
        }
    }
    $apply=$useCredit?$credits:[];
    $snapshot['advance_at_issue']=array_sum(array_column($apply,'amount'));
    $snapshot['paid_before_issue']+=$snapshot['advance_at_issue'];
    return ['snapshot'=>$snapshot,'total'=>$total,'offered'=>$credits,'apply'=>$apply,
        'preview_hash'=>documentVersion([$snapshot,$apply],$total)];
}

function packageOrders(PDO $db,array $user,array $params): array {
    manageClinic($user);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    return billingSearch($db,"SELECT o.id,o.number,o.total,o.title,o.doctor,o.case_code,o.clinic_reference,c.name AS clinic
        FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        WHERE o.lab_id=? AND o.clinic_id=? AND ".PACKAGE_ELIGIBLE,$scope,$params,false);
}

function periodBillingDraft(PDO $db,array $user,array $params): array {
    invoiceReadAccess($db,$user,($params['mode']??'')==='handoff');
    $lab=$user['lab_id'];
    $clinic=id($params['clinic']??null);
    $period=text($params,'period','Период',7,true);
    requireValue(preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$period)===1,'Укажите календарный месяц.');
    $first=$period.'-01';
    $ids=array_map('id',explode(',',text($params,'orders','Заказы',1850,true)));
    requireValue(count($ids)<=50&&count($ids)===count(array_unique($ids)),'Выберите до 50 разных заказов.');
    if (($params['mode']??'')==='handoff')
        return handoffInvoiceDraft($db,$user,$clinic,$period,$ids,($params['use_credit']??'')==='1');
    $in=implode(',',array_fill(0,count($ids),'?'));
    $selected=($params['mode']??'')==='selection';
    $orders=$selected?query($db,"SELECT o.id,o.number,o.title,o.total,o.doctor
        FROM orders o WHERE o.lab_id=? AND o.clinic_id=? AND o.id IN ($in) AND ".PACKAGE_ELIGIBLE." ORDER BY o.number",
        [$lab,$clinic,...$ids])->fetchAll():query($db,"SELECT o.id,o.number,o.title,o.total,o.doctor,p.ready_on FROM orders o
        JOIN billing_preparations p ON p.lab_id=o.lab_id AND p.order_id=o.id
        WHERE o.lab_id=? AND o.clinic_id=? AND o.handover_mode IS NULL AND p.mode='monthly' AND p.ready_on>=?::date
        AND p.ready_on<?::date+interval '1 month' AND o.status IN ('ready','transferred','delivered','closed')
        AND (o.status<>'ready' OR o.source<>'digital' OR NOT EXISTS(
            SELECT 1 FROM cad_series s WHERE s.lab_id=o.lab_id AND s.order_id=o.id
        ) OR dental_source_ready(o.lab_id,o.id,o.digital_source_ref))
        AND o.id IN ($in) AND NOT EXISTS(SELECT 1 FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind NOT IN ('work_order','act'))
        AND NOT EXISTS(SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)
        ORDER BY o.number",[$lab,$clinic,$first,$first,...$ids])->fetchAll();
    requireValue(count($orders)===count($ids),$selected?'Выберите наряды одной клиники без действующего счёта или детализации.':'Выберите готовые наряды одной клиники за один месяц без действующего счёта или детализации.',409);
    $issuedActs=query($db,"SELECT a.id,a.number,a.revision,o.number AS order_number
        FROM dental_current_documents a JOIN orders o ON o.lab_id=a.lab_id AND o.id=a.order_id
        WHERE a.lab_id=? AND a.order_id IN ($in) AND a.kind='act' AND a.handoff_id IS NULL ORDER BY o.number",
        [$lab,...$ids])->fetchAll();
    requireValue(!$issuedActs||count($issuedActs)===count($orders),
        'Отдельные акты есть только у части нарядов. Оформите акты по остальным или выберите наряды с одинаковым статусом актов.',409);
    $items=query($db,"SELECT concat_ws(' · ',i.name,CASE WHEN i.catalog_item_id IS NOT NULL AND i.teeth ~ '^[1-4][1-8]( [1-4][1-8])*$' THEN i.teeth END) AS name,
        i.quantity,i.unit_price,i.sku,i.unit,o.number AS order_number,
        i.price_adjustment,(i.price_snapshot->>'applied_bp')::integer AS applied_bp,i.no_charge
        FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
        WHERE i.lab_id=? AND i.order_id IN ($in) AND i.canceled_at IS NULL ORDER BY o.number,i.id",[$lab,...$ids])->fetchAll();
    $operations=query($db,"SELECT w.name,w.minutes,w.rate,w.included,w.billing_unit,w.billing_quantity,w.billing_amount,o.number AS order_number
        FROM operations w JOIN orders o ON o.lab_id=w.lab_id AND o.id=w.order_id
        WHERE w.lab_id=? AND w.order_id IN ($in) ORDER BY o.number,w.id",[$lab,...$ids])->fetchAll();
    requireValue(count($items)+count($operations)<=500,'Выберите меньшую группу: в комплекте может быть до 500 строк.');
    $total=array_sum(array_column($orders,'total'));
    $details=array_sum(array_map(static fn($i)=>$i['quantity']*$i['unit_price']+$i['price_adjustment'],$items))
        +array_sum(array_map('operationAmount',$operations));
    requireValue($details===$total,'Стоимость работ за месяц не совпала с итогом нарядов. Проверьте детализацию.',409);
    requireValue($total<=10000000000,'Итог превышает допустимую сумму комплекта.');
    $snapshot=['order_number'=>$orders[0]['number'],'title'=>'Работы за '.$period,'period'=>$period,'orders'=>$orders,
        'seller'=>query($db,'SELECT '.partyColumns('lab').' FROM labs WHERE id=?',[$lab])->fetch(),
        'client'=>query($db,'SELECT '.partyColumns('clinic').' FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetch(),
        'items'=>$items,'operations'=>$operations];
    if ($issuedActs) $snapshot['existing_acts']=$issuedActs;
    if ($selected) $snapshot['paid_before_issue']=(int)query($db,"SELECT COALESCE(sum(amount),0) FROM payments WHERE lab_id=? AND order_id IN ($in) AND document_id IS NULL",[$lab,...$ids])->fetchColumn();
    return ['snapshot'=>$snapshot,'total'=>$total,'preview_hash'=>documentVersion($snapshot,$total)];
}

function issuePeriodDocuments(PDO $db,array $user,array $data,bool $preparedOnly=false): array {
    requireAccountantCommand($db,$user,'period-document-issue',$data);
    $draft=periodBillingDraft($db,$user,$data);
    requireValue(hash_equals($draft['preview_hash'],text($data,'preview_hash','Версия предпросмотра',64,true)),
        'Данные изменились. Обновите предпросмотр перед выпуском.',409);
    $lab=$user['lab_id'];
    $snapshot=$draft['snapshot'];
    requireInvoiceBank($snapshot['seller']);
    $anchor=$snapshot['orders'][0]['id'];
    foreach($snapshot['orders'] as $order) {
        query($db,'INSERT INTO period_invoice_orders(lab_id,order_id,anchor_order_id,amount) VALUES (?,?,?,?)',
            [$lab,$order['id'],$anchor,$order['total']]);
    }
    $due=optionalDate($data,'pay_due_on','Оплатить до');
    $issued=[];
    $byHandoff=!empty($snapshot['by_handoff']);
    $kinds=$byHandoff?['invoice']:(!empty($snapshot['existing_acts'])?['invoice','detail']:['invoice','act','detail']);
    foreach($kinds as $kind)
        $issued[$kind]=insertIssuedDocument($db,$lab,$anchor,$kind,$snapshot,$draft['total'],$kind==='invoice'?$due:null,null,$preparedOnly);
    if ($byHandoff||($data['mode']??'')==='selection') query($db,'UPDATE payments p SET document_id=? FROM dental_current_coverage b
        WHERE b.lab_id=? AND b.anchor_order_id=? AND p.lab_id=b.lab_id AND p.order_id=b.order_id AND p.document_id IS NULL',
        [$issued['invoice'],$lab,$anchor]);
    foreach ($draft['apply']??[] as $credit) {
        moveClinicAdvance($db,$user,'advance-allocate',['advance'=>$credit['id'],'invoice'=>$issued['invoice'],
            'amount'=>number_format($credit['amount']/100,2,'.',''),'reason'=>'Зачёт при выпуске общего счёта']);
    }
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
