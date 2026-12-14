<?php
declare(strict_types=1);
require_once __DIR__.'/receipt-purpose.php';

// All credit writers run under the same lab lock in writeWorkspace.
function requireUnusedReference(PDO $db,array $scope,string $reference): void {
    $duplicate=query($db,'SELECT 1 FROM payments p
        LEFT JOIN documents d ON d.lab_id=p.lab_id AND d.id=p.document_id
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=COALESCE(p.order_id,d.order_id)
        WHERE p.lab_id=? AND o.clinic_id=? AND dental_fold(trim(p.reference))=dental_fold(?)
        UNION ALL SELECT 1 FROM clinic_advances
        WHERE lab_id=? AND clinic_id=? AND dental_fold(trim(reference))=dental_fold(?) LIMIT 1',
        [...$scope,$reference,...$scope,$reference])->fetchColumn();
    requireValue(!$duplicate,'Поступление с таким основанием уже учтено у этой клиники. Проверьте сверку.',409);
}

function invoiceOrderAllocations(PDO $db,string $lab,string $order): array {
    return query($db,"SELECT x.id,x.amount,a.reference,x.created_at,concat_ws(' ',
        CASE WHEN b.order_id IS NOT NULL THEN '№ '||o.number END,i.name,NULLIF(i.teeth,'')) AS item
        FROM dental_open_allocations x JOIN clinic_advances a
        ON a.lab_id=x.lab_id AND a.clinic_id=x.clinic_id AND a.id=x.advance_id
        JOIN order_items i ON i.lab_id=x.lab_id AND i.order_id=x.order_id AND i.id=x.item_id
        JOIN orders o ON o.lab_id=x.lab_id AND o.id=x.order_id
        LEFT JOIN dental_current_coverage b ON b.lab_id=x.lab_id AND b.order_id=x.order_id
        WHERE x.lab_id=? AND COALESCE(b.anchor_order_id,x.order_id)=? ORDER BY x.created_at,x.id",[$lab,$order])->fetchAll();
}

// One invoice may cover several orders. Reserve earmarked credits first, then
// settle the remaining orders by number. An overpayment belongs to the invoice
// and is displayed once, on its anchor order. Refunds cannot consume item credits.
function journalInvoiceShares(bool $oneClinic,bool $onlyCandidates=false,bool $includeOfficePeriods=false): string {
    // Narrow the set of whole invoices, never the positions used to split one.
    // A hit on a non-anchor order must still account for its neighbours' payments.
    $scope=$onlyCandidates?' AND d.order_id IN (SELECT COALESCE(b.anchor_order_id,c.id)
        FROM candidates c LEFT JOIN dental_current_coverage b ON b.lab_id=c.lab_id AND b.order_id=c.id)':'';
    $periodFilter=$includeOfficePeriods?'':" AND (o.handover_mode IS NOT NULL OR NOT EXISTS(
        SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=d.lab_id AND b.order_id=d.order_id))";
    $base=documentScopeSql("AND d.kind='invoice'".$periodFilter.
        ($oneClinic?' AND o.clinic_id=?':'').$scope,selectInvoicesFirst:$onlyCandidates);
    $bill=EFFECTIVE_DOCUMENT_TOTAL;
    $paid=APPLIED_DOCUMENT_PAYMENTS;
    $cash=APPLIED_DOCUMENT_CASH;
    return "WITH invoices AS (
        SELECT d.id,d.lab_id,d.order_id AS anchor,d.number AS invoice_number,d.pay_due_on,d.revision,
            $bill AS amount,$bill-$paid AS due,$cash AS cash $base
    ), shares AS (
        SELECT f.*,o.id AS order_id,o.number,b.order_id IS NOT NULL AS grouped,
            CASE WHEN b.order_id IS NULL THEN f.amount ELSE b.amount+COALESCE((
                SELECT sum(c.delta) FROM invoice_corrections c WHERE c.lab_id=f.lab_id AND c.invoice_id=f.id AND c.order_id=o.id
            ),0) END AS value,
            COALESCE((SELECT sum(x.amount) FROM dental_open_allocations x WHERE x.lab_id=f.lab_id AND x.order_id=o.id),0) AS credits,
            COALESCE((SELECT sum(p.amount) FROM payments p WHERE p.lab_id=f.lab_id AND p.document_id=f.id AND p.order_id=o.id),0) AS direct
        FROM invoices f LEFT JOIN dental_current_coverage b ON b.lab_id=f.lab_id AND b.anchor_order_id=f.anchor
        JOIN orders o ON o.lab_id=f.lab_id AND o.id=COALESCE(b.order_id,f.anchor)
    ), rooms AS (
        SELECT *,GREATEST(0,value-credits-LEAST(direct,GREATEST(0,cash-COALESCE(
            sum(direct) OVER (PARTITION BY id ORDER BY number ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0)))) AS room
        FROM shares
    )
    SELECT id,order_id,invoice_number,pay_due_on,value AS amount,revision,grouped,amount AS invoice_total,due AS invoice_due,
        CASE WHEN due<0 AND order_id=anchor THEN due ELSE LEAST(room,GREATEST(0,due-COALESCE(
            sum(room) OVER (PARTITION BY id ORDER BY number ROWS BETWEEN 1 FOLLOWING AND UNBOUNDED FOLLOWING),0))) END AS due
    FROM rooms";
}

// Compute shares before applying any date, doctor or display filter. Earmarked
// credits stay on their item. Untagged payments cover the earliest open work.
function receiptItemBalancesSql(bool $single): string {
    $bills=journalInvoiceShares(true);
    $filter=$single?' AND o.id=?':'';
    return "WITH invoices AS ($bills), charges AS (
        SELECT o.lab_id,o.clinic_id,o.id AS order_id,o.number,o.clinic_reference,i.id AS item_id,i.name,i.teeth,
            o.doctor_id,o.doctor,c.amount AS charged,COALESCE(tagged.amount,0) AS assigned,
            d.id AS invoice_id,d.pay_due_on,c.entered_at,c.author_id,
            c.charged_on,c.kind AS charge_kind,h.handed_on,
            COALESCE(d.amount-o.total,adj.delta,0) AS adjustment,
            row_number() OVER (PARTITION BY o.id ORDER BY c.charged_on DESC,i.id DESC) AS reverse_position,
            COALESCE(d.pay_due_on,c.charged_on) AS due_on,d.invoice_number,d.due
        FROM orders o JOIN dental_charge_events c ON c.lab_id=o.lab_id AND c.order_id=o.id
        LEFT JOIN ready_handoff_items r ON r.lab_id=c.lab_id AND r.order_id=c.order_id AND r.item_id=c.item_id
        LEFT JOIN order_handoffs h ON h.lab_id=c.lab_id AND h.order_id=c.order_id AND h.id=COALESCE(c.handoff_id,r.handoff_id)
        JOIN order_items i ON i.lab_id=c.lab_id AND i.order_id=c.order_id AND i.id=c.item_id
        LEFT JOIN invoices d ON d.order_id=o.id
        LEFT JOIN dental_released_adjustments adj ON adj.lab_id=o.lab_id AND adj.order_id=o.id
        LEFT JOIN LATERAL (SELECT sum(x.amount) AS amount FROM dental_open_allocations x
            WHERE x.lab_id=c.lab_id AND x.order_id=c.order_id AND x.item_id=c.item_id) tagged ON true
        WHERE o.lab_id=? AND o.clinic_id=? AND o.handover_mode IS NOT NULL $filter
    ), prices AS (
        SELECT *,charged+CASE WHEN reverse_position=1 THEN GREATEST(adjustment,0) ELSE 0 END AS price
        FROM charges
    ), items AS (
        SELECT *,GREATEST(price-assigned,0) AS remaining,LEAST(price,assigned) AS covered FROM prices
    ), balances AS (
        SELECT i.*,COALESCE(i.due,sum(price-assigned) OVER (PARTITION BY order_id)+LEAST(adjustment,0)-COALESCE(p.paid,0)) AS balance,
            sum(i.remaining) OVER (PARTITION BY order_id)+LEAST(adjustment,0) AS uncredited,
            COALESCE(sum(i.remaining) OVER subsequent,0) AS later,
            COALESCE(sum(i.covered) OVER subsequent,0) AS covered_later
        FROM items i LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM payments
            WHERE lab_id=? AND document_id IS NULL GROUP BY order_id) p USING(order_id)
        WINDOW subsequent AS (PARTITION BY order_id ORDER BY charged_on,item_id ROWS BETWEEN 1 FOLLOWING AND UNBOUNDED FOLLOWING)
    )
    SELECT b.*,
        -- A credit note can lower the net price below the amount already assigned.
        -- Reduce open items first, then cap the paid share. Do not invent a refund.
        (GREATEST(0,covered+LEAST(0,uncredited+covered_later))
            +LEAST(remaining,GREATEST(0,uncredited-later)))::bigint AS effective,
        GREATEST(0,LEAST(remaining,balance-later))::bigint AS outstanding
    FROM balances b";
}

function unpaidReceiptItems(PDO $db,array $scope,?string $order=null): array {
    $balances=receiptItemBalancesSql($order!==null);
    $args=[...$scope,...$scope];
    if ($order) $args[]=$order;
    $rows=query($db,"SELECT order_id,number,clinic_reference,item_id::text,name,teeth,handed_on,charged_on,charge_kind,due_on,
        invoice_number,adjustment,outstanding FROM ($balances) b WHERE outstanding>0 ORDER BY due_on,number,b.item_id",
        [...$args,$scope[0]])->fetchAll();
    if ($order) return $rows;
    $prior=query($db,"SELECT NULL AS order_id,l.legacy_number AS number,l.external_key AS clinic_reference,
        'b'||l.id AS item_id,l.title AS name,'' AS teeth,NULL::date AS handed_on,o.as_of AS due_on,
        NULL AS invoice_number,0 AS adjustment,true AS opening,(l.balance-COALESCE(sum(x.amount),0))::bigint AS outstanding
        FROM clinic_opening_lines l JOIN clinic_openings o USING(lab_id,clinic_id)
        LEFT JOIN clinic_opening_allocations x ON x.lab_id=l.lab_id AND x.clinic_id=l.clinic_id
            AND x.line_id=l.id AND x.reversed_at IS NULL
        WHERE l.lab_id=? AND l.clinic_id=? AND l.balance>0
        GROUP BY l.id,o.as_of HAVING l.balance>COALESCE(sum(x.amount),0) ORDER BY l.id",$scope)->fetchAll();
    if (!$prior) return $rows;
    $rows=array_merge($prior,$rows);
    usort($rows,static fn($a,$b)=>strcmp($a['due_on'],$b['due_on']));
    return $rows;
}

// A delegated receipt is a new payment against one journal order only.
function receiptAuthority(PDO $db,array $user,array $params): int {
    if ($user['role']!=='administrator') {
        financeAccess($user);
        return 0;
    }
    $revision=journalReceiptRevision($db,$user);
    requireValue($revision>0,'Владелец не предоставил право принимать оплату.',403);
    requireValue(isset($params['order'],$params['clinic'])&&!isset($params['advance']),
        'Администратор принимает оплату по одному наряду. Авансы доступны бухгалтеру.',403);
    requireValue(in_array($params['receipt_revision']??null,[$revision,(string)$revision],true),
        'Право на приём оплат изменилось. Откройте наряд заново.',409);
    requireValue((bool)query($db,"SELECT 1 FROM orders o WHERE o.lab_id=? AND o.clinic_id=? AND o.id=?
        AND o.handover_mode IS NOT NULL AND NOT o.warranty AND o.status<>'canceled'
        AND EXISTS(SELECT 1 FROM order_charges c WHERE c.lab_id=o.lab_id AND c.order_id=o.id)",
        [$user['lab_id'],id($params['clinic']),id($params['order'])])->fetchColumn(),'Начисления наряда недоступны.',404);
    return $revision;
}

function receiptTargets(PDO $db,array $user,array $params): array {
    receiptAuthority($db,$user,$params);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $rows=unpaidReceiptItems($db,$scope,isset($params['order'])?id($params['order']):null);
    $term=mb_strtolower(trim(str_replace('№','',text($params,'q','Наряд или работа',100))));
    if ($term!=='') $rows=array_values(array_filter($rows,static fn($r)=>
        (string)$r['number']===$term || str_contains(mb_strtolower(implode(' ',[$r['clinic_reference'],$r['name'],$r['teeth']])), $term)));
    $page=max(1,min(100000,(int)($params['page']??1)));
    return ['rows'=>array_slice($rows,($page-1)*25,25),'count'=>count($rows)];
}

function planReceipt(PDO $db,array $user,array $data,bool $confirm): array {
    $delegated=receiptAuthority($db,$user,$data);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $advance=isset($data['advance'])?id($data['advance']):null;
    $auto=$data['auto']??false;
    $lines=$data['lines']??[];
    requireValue(is_bool($auto)&&is_array($lines)&&array_is_list($lines)&&count($lines)<=500,'Проверьте назначение платежа.');
    $explicit=[];
    foreach ($lines as $line) {
        requireValue(is_array($line),'Проверьте работу.');
        $item=text($line,'item_id','Работа',20,true);
        requireValue(preg_match('/^b?[1-9][0-9]{0,18}$/D',$item)&&!isset($explicit[$item]),'Укажите каждую работу один раз.');
        $value=money($line['amount']??null);
        requireValue($value>0,'Сумма по работе должна быть положительной.');
        $explicit[$item]=$value;
    }
    $order=isset($data['order'])?id($data['order']):null;
    $input=['clinic'=>$scope[1],'advance'=>$advance,'auto'=>$auto,'items'=>$explicit,'order'=>$order];
    $purpose=text($data,'purpose','Назначение платежа',600);
    if ($purpose!=='') {
        financeAccess($user);
        requireValue(!$advance&&!$order&&!$explicit&&($data['method']??null)==='bank',
            'Назначение доступно для нового банковского поступления по клинике без ручного выбора работ.');
        $input['purpose']=$purpose;
    }
    if ($delegated) $input+=['receiver'=>$user['id'],'receipt_revision'=>$delegated];
    if ($advance!==null) {
        $base=clinicAdvanceScope('AND a.id=? AND v.advance_id IS NULL');
        $credit=query($db,"SELECT a.reference,a.amount-moves.used AS available $base",[...$scope,$advance])->fetch();
        requireValue((bool)$credit,'Поступление не найдено или сторнировано.',404);
        $amount=(int)$credit['available'];
        $reference=$credit['reference'];
    } else {
        $reference=text($data,'reference','Номер или основание',100,true);
        $amount=money($data['amount']??null);
        $date=optionalDate($data,'received_on','Дата поступления');
        $method=text($data,'method','Способ',20,true);
        $note=text($data,'note','Комментарий',400);
        requireValue($date!==null&&$date<=journalToday(),'Укажите фактическую дату поступления.');
        requireValue(in_array($method,['bank','cash','card','other'],true),'Выберите способ оплаты.');
        $input+=['reference'=>$reference,'received_on'=>$date,'method'=>$method,'note'=>$note];
        $fingerprint=documentVersion($input,$amount);
        $prior=query($db,'SELECT id,request_hash FROM clinic_advances WHERE lab_id=? AND clinic_id=? AND reference=?',
            [...$scope,$reference])->fetch();
        if ($prior) {
            requireValue($confirm&&$prior['request_hash']===$fingerprint,'Поступление с таким основанием уже зарегистрировано.',409);
            return ['id'=>$prior['id']];
        }
        requireOpenPostingDay($db,$scope,$date);
        requireUnusedReference($db,$scope,$reference);
    }
    requireValue($amount>0,'Нет суммы для распределения.');
    $free=$amount-array_sum($explicit);
    requireValue($free>=0,'Назначено больше, чем доступно.',409);
    $chosen=[];
    $suggested=[];
    $targets=$explicit||$auto||$purpose!==''?unpaidReceiptItems($db,$scope,$order):[];
    // A second handoff or a receipt on another item can change the order
    // balance without touching any row in a partial payment plan.
    if (array_key_exists('expected_balance',$data)) {
        requireValue($order!==null&&is_int($data['expected_balance']),'Проверьте остаток по наряду.');
        $input['expected_balance']=$data['expected_balance'];
        requireValue($data['expected_balance']===array_sum(array_column($targets,'outstanding')),
            'Долг по наряду изменился. Обновите наряд и проверьте сумму оплаты.',409);
    }
    $matched=[];
    $detail=[];
    if ($purpose!=='') {
        [$chosen,$free,$matched,$snapshot]=receiptPurposePlan($db,$scope,$purpose,$targets,$amount);
        $detail=['purpose'=>$snapshot];
        $input['matches']=$snapshot;
    }
    foreach ($targets as $row) {
        $key=$row['item_id'];
        if (isset($matched[$key])) continue;
        $due=(int)$row['outstanding'];
        if (isset($explicit[$key])) {
            requireValue($explicit[$key]<=$due,'Назначение превышает остаток по работе в наряде № '.$row['number'].'.',409);
            $chosen[]=$row+['amount'=>$explicit[$key],'explicit'=>true];
            unset($explicit[$key]);
        } elseif ($auto&&$free>0) {
            $value=min($free,$due);
            $suggested[]=$row+['amount'=>$value,'explicit'=>false];
            $free-=$value;
        }
    }
    requireValue(!$explicit,'Работа уже оплачена или отсутствует у выбранной клиники. Проверьте назначение.',409);
    $rows=array_merge($chosen,$suggested);
    requireValue(!$order||$rows,'В этом наряде нет выбранных работ с долгом. Проверьте назначение.',409);
    if ($delegated) {
        requireValue($free===0,'Распределите оплату в пределах долга наряда. Аванс оформляет бухгалтер.',409);
        requireValue($date>=max(array_column($rows,'charged_on')),
            'Для платежа раньше начисления обратитесь к бухгалтеру, чтобы оформить аванс.',409);
    }
    requireValue($advance===null||$rows,'Выберите работы для зачёта остатка.');
    $version=documentVersion([$input,$rows],$amount);
    if (!$confirm) return ['version'=>$version,'amount'=>$amount,'reference'=>$reference,'rows'=>$rows,'free'=>$free]+$detail;
    requireValue($version===($data['version']??null),'Остатки изменились. Проверьте распределение ещё раз.',409);
    if ($advance===null) {
        $advance=query($db,'INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id,received_on,method,note,request_hash,payment_purpose)
            VALUES (?,?,?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$amount,$reference,$user['id'],$date,$method,$note,$fingerprint,
                $detail?json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):null])->fetchColumn();
    }
    foreach ($rows as $row) {
        if (!empty($row['opening'])) {
            query($db,'INSERT INTO clinic_opening_allocations(lab_id,clinic_id,advance_id,line_id,amount,author_id)
                VALUES (?,?,?,?,?,?)',[...$scope,$advance,substr($row['item_id'],1),$row['amount'],$user['id']]);
            continue;
        }
        query($db,'INSERT INTO order_payment_allocations(lab_id,clinic_id,advance_id,order_id,item_id,amount,author_id)
            VALUES (?,?,?,?,?,?,?)',[...$scope,$advance,$row['order_id'],$row['item_id'],$row['amount'],$user['id']]);
    }
    return ['id'=>$advance];
}

function reverseReceipt(PDO $db,array $user,array $data,string $action): array {
    requireAccountantCommand($db,$user,$action,$data);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $reason=text($data,'reason','Причина сторно',400,true);
    $advance=id($data['advance']??null);
    $base=clinicAdvanceScope('AND a.id=?');
    $receipt=query($db,"SELECT moves.used,v.reason,a.origin_invoice $base",[...$scope,$advance])->fetch();
    requireValue((bool)$receipt,'Поступление не найдено.',404);
    if ($action==='receipt-void') {
        requireValue(!query($db,'SELECT 1 FROM clinic_opening_lines WHERE lab_id=? AND clinic_id=? AND advance_id=?',
            [...$scope,$advance])->fetchColumn(),'Начальный аванс входит в подтверждённое сальдо. Для возврата оформите отдельное движение.',409);
        requireValue(!$receipt['origin_invoice'],'Оплата перенесена с отменённого счёта. Для возврата оформите отдельное движение.',409);
        if ($receipt['reason']!==null) {
            requireValue($receipt['reason']===$reason,'Поступление уже сторнировано.',409);
            return ['id'=>$advance];
        }
        requireValue((int)$receipt['used']===0,'Сначала отмените распределения. Поступление с фактическим возвратом сторнировать нельзя.',409);
        query($db,'INSERT INTO clinic_receipt_voids(lab_id,clinic_id,advance_id,reason,author_id) VALUES (?,?,?,?,?)',
            [...$scope,$advance,$reason,$user['id']]);
        return ['id'=>$advance];
    }
    $allocation=id($data['allocation']??null);
    $args=[...$scope,$advance,$allocation];
    $prior=query($db,'SELECT reason FROM clinic_opening_allocations WHERE lab_id=? AND clinic_id=? AND advance_id=? AND id=? FOR UPDATE',$args)->fetch();
    if ($prior) {
        requireValue($prior['reason']===null||$prior['reason']===$reason,'Зачёт уже отменён.',409);
        if ($prior['reason']===null) query($db,'UPDATE clinic_opening_allocations SET reason=?,reversed_by=?,reversed_at=now()
            WHERE lab_id=? AND clinic_id=? AND advance_id=? AND id=?',[$reason,$user['id'],...$args]);
        return ['id'=>$allocation];
    }
    $row=query($db,'SELECT x.id,r.reason FROM order_payment_allocations x
        LEFT JOIN order_allocation_reversals r ON r.lab_id=x.lab_id AND r.clinic_id=x.clinic_id AND r.allocation_id=x.id
        WHERE x.lab_id=? AND x.clinic_id=? AND x.advance_id=? AND x.id=?',[...$scope,$advance,$allocation])->fetch();
    requireValue((bool)$row,'Зачёт не найден.',404);
    if ($row['reason']!==null) {
        requireValue($row['reason']===$reason,'Зачёт уже отменён.',409);
    } else {
        query($db,'INSERT INTO order_allocation_reversals(lab_id,clinic_id,allocation_id,reason,author_id) VALUES (?,?,?,?,?)',
            [...$scope,$allocation,$reason,$user['id']]);
    }
    return ['id'=>$allocation];
}
