<?php
declare(strict_types=1);

// For legacy orders the issued invoice creates the receivable. For journal
// orders a handoff or a complete quality check can create it before billing.
// Always split the whole invoice before selecting a doctor's or worker's rows.
function officeOrderLedger(): string {
    $shares=journalInvoiceShares(false,true,true);
    return "SELECT c.id AS order_id,c.number,c.due_on,c.by_work,c.journal_enabled,c.accrual_basis AS basis,
            inv.id AS invoice_id,inv.invoice_number,inv.revision,inv.grouped,inv.invoice_total,inv.invoice_due,inv.pay_due_on,
            COALESCE(inv.amount,charge.amount+COALESCE(adj.delta,0)) AS amount,
            COALESCE(inv.due,charge.amount+COALESCE(adj.delta,0)-COALESCE(cash.paid,0)-COALESCE(credit.paid,0)) AS balance
        FROM candidates c
        LEFT JOIN ($shares) inv ON inv.order_id=c.id
        LEFT JOIN (SELECT order_id,sum(amount) AS amount FROM order_charges
            WHERE lab_id=? AND order_id IN (SELECT id FROM candidates WHERE by_work) GROUP BY order_id) charge ON charge.order_id=c.id
        LEFT JOIN dental_released_adjustments adj ON adj.lab_id=c.lab_id AND adj.order_id=c.id
        LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM payments
            WHERE lab_id=? AND document_id IS NULL AND order_id IN (SELECT id FROM candidates WHERE by_work)
            GROUP BY order_id) cash ON cash.order_id=c.id
        LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM dental_open_allocations
            WHERE lab_id=? AND order_id IN (SELECT id FROM candidates WHERE by_work) GROUP BY order_id) credit ON credit.order_id=c.id
        WHERE inv.id IS NOT NULL OR charge.amount IS NOT NULL";
}

const OFFICE_BALANCE_KEYS="o.id,o.lab_id,o.number,o.due_on,o.handover_mode IS NOT NULL AS by_work,o.accrual_basis,
    (SELECT journal_enabled FROM labs WHERE id=o.lab_id) AS journal_enabled";

function officeSettlement(array $entry): array {
    unset($entry['number'],$entry['due_on']);
    if (!$entry['by_work']) unset($entry['basis']);
    if (!$entry['by_work'] && $entry['balance']>0) {
        $entry['version']=hash('sha256',json_encode($entry,JSON_THROW_ON_ERROR));
    }
    return $entry;
}

// A receiver sees only the charged portion of the individual journal order.
// Check the enabled grant in the same snapshot as the bill. Do not send the
// rest of a grouped invoice or a legacy payment token to a delegated user.
function officeVisibleBalances(PDO $db,array $user,array $rows): array {
    if ($user['role']==='owner') return officeBalances($db,$user['lab_id'],array_column($rows,'id'));
    if ($user['role']!=='administrator') return [];
    $orders=array_filter($rows,static fn($r)=>$r['handover_mode']&&!$r['warranty']&&$r['status']!=='canceled');
    if (!$orders||!journalReceiptRevision($db,$user)) return [];
    return officeBalances($db,$user['lab_id'],array_column($orders,'id'),$user['id']);
}

function officeBalances(PDO $db,string $lab,array $ids,?string $receiver=null): array {
    if (!$ids) return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $access=$receiver?" AND o.handover_mode IS NOT NULL AND NOT o.warranty AND o.status<>'canceled'
        AND EXISTS (SELECT 1 FROM dental_journal_receivers r WHERE r.lab_id=o.lab_id AND r.member_id=? AND r.enabled)
        AND EXISTS (SELECT 1 FROM order_charges ch WHERE ch.lab_id=o.lab_id AND ch.order_id=o.id)":'';
    $fields=$receiver?'order_id,by_work,journal_enabled,basis,amount,balance':'*';
    $sql='WITH candidates AS MATERIALIZED (SELECT '.OFFICE_BALANCE_KEYS."
        FROM orders o WHERE o.lab_id=? AND o.id IN ($in)$access), ledger AS (".officeOrderLedger().")
        SELECT jsonb_agg(b) AS entries FROM (SELECT $fields FROM ledger) b";
    $data=journalPage($db,$sql,[$lab,...$ids,...($receiver?[$receiver]:[]),$lab,$lab,$lab,$lab]);
    $entries=json_decode($data['entries']??'[]',true,6,JSON_THROW_ON_ERROR);
    $balances=array_column(array_map('officeSettlement',$entries),null,'order_id');
    if ($receiver) foreach ($balances as $key=>$entry) unset($balances[$key]['order_id']);
    return $balances;
}

function officeDebtPage(PDO $db,array $user,string $fields,string $where,array $scope,string $sort,int $offset): array {
    $lab=$user['lab_id'];
    $rows=officePageRows($user['role']==='owner',$sort);
    $sql='WITH candidates AS MATERIALIZED (SELECT '.OFFICE_BALANCE_KEYS." $where),
        ledger AS (".officeOrderLedger()."),
        outstanding AS MATERIALIZED (SELECT * FROM ledger WHERE balance>0),
        page AS (SELECT * FROM outstanding o ORDER BY $sort LIMIT 20 OFFSET $offset),
        details AS (SELECT $fields,to_jsonb(p) AS settlement FROM page p
            JOIN orders o ON o.id=p.order_id AND o.lab_id=?
            JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id)
        SELECT count(*) AS count,COALESCE(sum(balance),0) AS debt,
            (SELECT $rows FROM details o CROSS JOIN (SELECT ?::uuid AS viewer) inp) AS rows FROM outstanding";
    $result=journalPage($db,$sql,[...$scope,$lab,$lab,$lab,$lab,$lab,$user['id']]);
    $rows=json_decode($result['rows']??'[]',true,8,JSON_THROW_ON_ERROR);
    foreach ($rows as &$row) $row['settlement']=officeSettlement($row['settlement']);
    return [$rows,(int)$result['count'],(int)$result['debt']];
}

// Called under the lab lock. An ordinary payment is one existing invoice
// receipt earmarked to the chosen order, including a non-anchor period member.
function officeOrderPayment(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $order=visibleOrder($db,$user,$data['id']??null);
    $id=$order['id'];
    requireValue(!$order['handover_mode']&&!$order['warranty'],'Используйте расчёты по выданным работам.',409);
    $invoice=id($data['invoice_id']??null);
    $amount=money($data['amount']??null);
    $reference=text($data,'reference','Номер или основание',100,true);
    $day=optionalDate($data,'received_on','Дата поступления');
    $method=text($data,'method','Способ',20,true);
    $note=text($data,'note','Комментарий',400);
    requireValue($day&&$day<=journalToday()&&$amount>0,'Проверьте сумму и дату поступления.');
    requireValue(in_array($method,['bank','cash','card','other'],true),'Выберите способ оплаты.');
    requireValue(($data['confirmed']??false)===true,'Подтвердите поступление денег.');
    $prior=query($db,'SELECT order_id,amount,received_on,office_method,office_note FROM payments
        WHERE lab_id=? AND document_id=? AND reference=?',[$lab,$invoice,$reference])->fetch();
    if ($prior) {
        requireValue($prior['order_id']===$id&&(int)$prior['amount']===$amount&&$prior['received_on']===$day
            &&$prior['office_method']===$method&&$prior['office_note']===$note,
            'Платёж с этим основанием уже учтён с другими данными.',409);
        return ['ok'=>true];
    }
    $current=officeBalances($db,$lab,[$id])[$id]??null;
    requireValue($current&&$current['invoice_id']===$invoice&&isset($current['version'])
        &&$current['version']===($data['version']??null),
        'Счёт или остаток изменился. Откройте оплату заново и проверьте сумму.',409);
    requireValue($amount<=$current['balance'],'Сумма превышает остаток по этому наряду.',409);
    requireOpenPostingDay($db,[$lab,$order['clinic_id']],$day);
    addPayment($db,$user,['id'=>$invoice,'amount'=>$data['amount'],'reference'=>$reference]);
    $saved=query($db,'UPDATE payments SET order_id=?,received_on=?,office_method=?,office_note=?
        WHERE lab_id=? AND document_id=? AND reference=? AND order_id IS NULL',
        [$id,$day,$method,$note,$lab,$invoice,$reference]);
    requireValue($saved->rowCount()===1,'Не удалось связать платёж с нарядом.',409);
    return ['ok'=>true];
}
