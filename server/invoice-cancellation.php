<?php
declare(strict_types=1);

function invoiceCancellationRecord(PDO $db,array $user,string $invoice): array {
    $row=query($db,"SELECT v.reason,u.name AS author,v.snapshot FROM invoice_cancellations v
        JOIN users u ON u.id=v.author_id WHERE v.lab_id=? AND v.invoice_id=?",[$user['lab_id'],$invoice])->fetch();
    requireValue((bool)$row,'История отмены не найдена.',409);
    $snapshot=json_decode($row['snapshot'],true,16,JSON_THROW_ON_ERROR);
    $summary=['paid'=>$snapshot['paid'],'total'=>$snapshot['total']];
    if (!in_array($user['role'],['owner','accountant'],true)) return $summary;
    return $summary+['reason'=>$row['reason'],'author'=>$row['author'],'orders'=>$snapshot['orders'],'free'=>$snapshot['free']];
}

function invoiceCancellationPreview(PDO $db,array $user,array $params): array {
    owner($user);
    $lab=$user['lab_id'];
    $id=id($params['id']??null);
    $base=documentScopeSql("AND d.kind='invoice' AND d.id=?");
    $invoice=query($db,'SELECT d.id,d.order_id,d.number,d.revision,o.clinic_id,o.handover_mode,'.
        EFFECTIVE_DOCUMENT_TOTAL.' AS total,'.APPLIED_DOCUMENT_CASH.' AS cash,'.APPLIED_DOCUMENT_PAYMENTS.' AS paid '.
        $base,[$lab,$id])->fetch();
    requireValue((bool)$invoice,'Действующий счёт не найден.',404);
    requireValue((bool)$invoice['handover_mode'],'Для отмены нужны отдельные начисления по выдачам.',409);
    $shares=journalInvoiceShares(true);
    $rows=query($db,"SELECT s.order_id,o.number,s.amount,s.due,
        COALESCE((SELECT sum(x.amount) FROM dental_open_allocations x WHERE x.lab_id=o.lab_id AND x.order_id=o.id),0) AS assigned,
        (SELECT count(*) FROM order_charges c WHERE c.lab_id=o.lab_id AND c.order_id=o.id) AS charges
        FROM ($shares) s JOIN orders o ON o.id=s.order_id WHERE s.id=? ORDER BY o.number",
        [$lab,$invoice['clinic_id'],$id])->fetchAll();
    $advances=query($db,"SELECT m.advance_id,a.reference,sum(CASE WHEN m.kind='allocate' THEN m.amount ELSE -m.amount END) AS amount
        FROM clinic_advance_moves m JOIN clinic_advances a
        ON a.lab_id=m.lab_id AND a.clinic_id=m.clinic_id AND a.id=m.advance_id
        WHERE m.lab_id=? AND m.invoice_id=? GROUP BY m.advance_id,a.reference
        HAVING sum(CASE WHEN m.kind='allocate' THEN m.amount ELSE -m.amount END)>0 ORDER BY min(m.id)",[$lab,$id])->fetchAll();
    $cash=(int)$invoice['cash'];
    $paid=(int)$invoice['paid'];
    $total=(int)$invoice['total'];
    $available=$cash+array_sum(array_column($advances,'amount'));
    requireValue($cash>=0&&$rows&&array_sum(array_column($rows,'amount'))===$total&&
        $available+array_sum(array_column($rows,'assigned'))===$paid&&array_sum(array_column($rows,'due'))===$total-$paid,
        'Не удалось сверить суммы. Проверьте движения счёта.',409);
    $orders=[];
    foreach ($rows as $row) {
        requireValue((int)$row['charges']>0,'Не найдено начисление по наряду № '.$row['number'].'.',409);
        $due=max(0,(int)$row['due']);
        $applied=(int)$row['amount']-$due;
        $amount=$applied-(int)$row['assigned'];
        requireValue($amount>=0&&$amount<=$available,
            'Назначенная оплата превышает стоимость наряда № '.$row['number'].' после корректировок. Снимите лишний зачёт.',409);
        $orders[]=['id'=>$row['order_id'],'number'=>$row['number'],'total'=>(int)$row['amount'],
            'paid'=>$applied,'due'=>$due,'allocate'=>$amount];
        $available-=$amount;
    }
    $preview=['id'=>$id,'number'=>$invoice['number'],'clinic'=>$invoice['clinic_id'],'anchor'=>$invoice['order_id'],
        'revision'=>$invoice['revision'],'total'=>$total,'paid'=>$paid,'cash'=>$cash,'free'=>$available,
        'orders'=>$orders,'advances'=>$advances];
    // Also invalidate a preview if two compensating entries left the same balance.
    $activity=query($db,"SELECT
        (SELECT max(id) FROM payments WHERE lab_id=? AND document_id=?) AS payment,
        (SELECT max(id) FROM payment_refunds WHERE lab_id=? AND document_id=?) AS refund,
        (SELECT max(id) FROM payment_transfers WHERE lab_id=? AND (source_id=? OR target_id=?)) AS transfer,
        (SELECT max(id) FROM clinic_advance_moves WHERE lab_id=? AND invoice_id=?) AS movement,
        (SELECT max(number) FROM invoice_corrections WHERE lab_id=? AND invoice_id=?) AS correction",
        [$lab,$id,$lab,$id,$lab,$id,$id,$lab,$id,$lab,$id])->fetch();
    $assigned=invoiceOrderAllocations($db,$lab,$invoice['order_id']);
    return $preview+['version'=>documentVersion([$preview,$activity,$assigned],$total)];
}

// Only net invoice cash changes its application. The original payment, transfer
// and refund records stay on the original invoice for reconciliation. Credits
// with an origin_invoice are internal balances and never new cash receipts.
function releaseInvoiceCredits(PDO $db,array $user,array $plan): array {
    $lab=$user['lab_id'];
    $funds=[];
    $note='Отмена счёта № '.$plan['number'];
    foreach ($plan['advances'] as $advance) {
        query($db,"INSERT INTO clinic_advance_moves(lab_id,clinic_id,advance_id,invoice_id,kind,amount,reason,author_id)
            VALUES (?,?,?,?,'release',?,?,?)",
            [$lab,$plan['clinic'],$advance['advance_id'],$plan['id'],$advance['amount'],$note,$user['id']]);
        $funds[]=['id'=>$advance['advance_id'],'available'=>(int)$advance['amount']];
    }
    // A single invoice can include receipts exceeding the individual receipt limit.
    $left=$plan['cash'];
    for ($index=1;$left>0;$index++) {
        $amount=min(1000000000,$left);
        $reference='Оплата со счёта № '.$plan['number'].($index>1?' · '.$index:'');
        $credit=query($db,"INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id,note,origin_invoice)
            VALUES (?,?,?,?,?,?,?) ON CONFLICT(lab_id,clinic_id,reference) DO NOTHING RETURNING id",
            [$lab,$plan['clinic'],$amount,$reference,$user['id'],$note,$plan['id']])->fetchColumn();
        if (!$credit) $credit=query($db,"INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id,note,origin_invoice)
            VALUES (?,?,?,?,?,?,?) RETURNING id",[$lab,$plan['clinic'],$amount,$reference.' · '.bin2hex(random_bytes(6)),
                $user['id'],$note,$plan['id']])->fetchColumn();
        $funds[]=['id'=>$credit,'available'=>$amount];
        $left-=$amount;
    }
    return $funds;
}

function cancelInvoice(PDO $db,array $user,array $data): array {
    owner($user);
    requireValue($db->inTransaction(),'Требуется транзакция.',409);
    $lab=$user['lab_id'];
    $id=id($data['id']??null);
    $reason=text($data,'reason','Причина отмены',400,true);
    $version=text($data,'version','Проверка отмены',64,true);
    $prior=query($db,'SELECT version,reason FROM invoice_cancellations WHERE lab_id=? AND invoice_id=?',[$lab,$id])->fetch();
    if ($prior) {
        requireValue($prior['version']===$version&&$prior['reason']===$reason,'Счёт уже отменён.',409);
        return ['id'=>$id];
    }
    $plan=invoiceCancellationPreview($db,$user,$data);
    requireValue(hash_equals($plan['version'],$version),'Данные счёта изменились. Проверьте разбивку ещё раз.',409);
    query($db,'INSERT INTO invoice_cancellations(lab_id,invoice_id,author_id,reason,version,snapshot)
        VALUES (?,?,?,?,?,?)',[$lab,$id,$user['id'],$reason,$version,json_encode($plan,JSON_THROW_ON_ERROR)]);
    query($db,'UPDATE documents SET cancelled_at=now() WHERE lab_id=? AND id=?',[$lab,$id]);
    query($db,'UPDATE period_invoice_orders SET retired_by=? WHERE lab_id=? AND anchor_order_id=? AND retired_by IS NULL',
        [$id,$lab,$plan['anchor']]);
    $funds=releaseInvoiceCredits($db,$user,$plan);
    $index=0;
    $needed=array_column($plan['orders'],'allocate','id');
    $items=unpaidReceiptItems($db,[$lab,$plan['clinic']]);
    foreach ($items as $item) {
        $order=$item['order_id'];
        if (empty($needed[$order])) continue;
        $apply=min($needed[$order],(int)$item['outstanding']);
        while ($apply>0) {
            requireValue(isset($funds[$index]),'Остаток поступления изменился.',409);
            $amount=min($apply,$funds[$index]['available']);
            query($db,'INSERT INTO order_payment_allocations(lab_id,clinic_id,advance_id,order_id,item_id,amount,author_id)
                VALUES (?,?,?,?,?,?,?)',[$lab,$plan['clinic'],$funds[$index]['id'],$order,$item['item_id'],$amount,$user['id']]);
            $needed[$order]-=$amount;
            $apply-=$amount;
            $funds[$index]['available']-=$amount;
            if (!$funds[$index]['available']) $index++;
        }
    }
    requireValue(array_sum($needed)===0&&array_sum(array_column($funds,'available'))===$plan['free'],
        'Не удалось сохранить разбивку по работам. Счёт остаётся действующим.',409);
    notify($db,$lab,'invoice_cancel','invoice-cancel:'.$id,'document',$id,'clinic',$plan['clinic']);
    notify($db,$lab,'invoice_cancel','invoice-cancel:'.$id,'document',$id,'accountants');
    return ['id'=>$id];
}

function documentWithdrawalPreview(PDO $db,array $user,array $params): array {
    owner($user);
    $lab=$user['lab_id'];
    $id=id($params['id']??null);
    $document=query($db,"SELECT d.id,d.order_id,d.kind,d.handoff_id,d.snapshot->>'period' AS period,o.handover_mode
        FROM dental_current_documents d JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
        WHERE d.lab_id=? AND d.id=?",[$lab,$id])->fetch();
    requireValue((bool)$document,'Действующий документ не найден.',404);
    requireValue(!$document['handover_mode']&&!$document['handoff_id'],
        'Документ по выданным изделиям нужно исправлять из журнала.',409);
    $rows=query($db,"SELECT d.id,d.kind,d.number,d.revision,
        CASE WHEN d.kind='invoice' THEN array_to_json(array_remove(ARRAY[
            CASE WHEN EXISTS(SELECT 1 FROM payments p WHERE p.lab_id=d.lab_id AND p.document_id=d.id) THEN 'записи об оплате' END,
            CASE WHEN EXISTS(SELECT 1 FROM payment_transfers t WHERE t.lab_id=d.lab_id AND (t.source_id=d.id OR t.target_id=d.id)) THEN 'переносы оплаты' END,
            CASE WHEN EXISTS(SELECT 1 FROM clinic_advance_moves m WHERE m.lab_id=d.lab_id AND m.invoice_id=d.id) THEN 'движения аванса' END,
            CASE WHEN EXISTS(SELECT 1 FROM dental_open_allocations a WHERE a.lab_id=d.lab_id AND
                (a.order_id=d.order_id OR EXISTS (SELECT 1 FROM dental_current_coverage b
                    WHERE b.lab_id=d.lab_id AND b.anchor_order_id=d.order_id AND b.order_id=a.order_id))) THEN 'распределения поступлений' END,
            CASE WHEN EXISTS(SELECT 1 FROM invoice_corrections c WHERE c.lab_id=d.lab_id AND c.invoice_id=d.id) THEN 'корректировки' END,
            CASE WHEN EXISTS(SELECT 1 FROM monthly_document_files f WHERE f.lab_id=d.lab_id AND f.source_invoice_id=d.id) THEN 'связанные документы периода' END
        ],NULL))::text ELSE '[]' END AS blockers
        FROM dental_current_documents d
        WHERE d.lab_id=? AND d.order_id=? AND (d.id=? OR
            (? <> 'work_order' AND d.handoff_id IS NULL AND d.kind IN ('invoice','act','detail')
            AND d.snapshot->>'period' IS NOT DISTINCT FROM ?::text))
        ORDER BY CASE d.kind WHEN 'invoice' THEN 0 WHEN 'act' THEN 1 ELSE 2 END,d.id",
        [$lab,$document['order_id'],$id,$document['kind'],$document['period']])->fetchAll();
    foreach ($rows as &$row) {
        $row['blockers']=json_decode($row['blockers'],true,4,JSON_THROW_ON_ERROR);
        $row['blocked']=$row['blockers']!==[];
    }
    unset($row);
    return ['current'=>$id,'rows'=>$rows,'version'=>documentVersion($rows,0)];
}

function withdrawDocument(PDO $db,array $user,array $data): array {
    $preview=documentWithdrawalPreview($db,$user,$data);
    $version=text($data,'version','Проверка комплекта',64,true);
    requireValue(hash_equals($preview['version'],$version),'Комплект изменился. Откройте подтверждение заново.',409);
    $reason=text($data,'reason','Причина удаления',400,true);
    $whole=($data['whole']??false)===true;
    $rows=array_filter($preview['rows'],fn($row)=>$whole||$row['id']===$preview['current']);
    foreach ($rows as $row) requireValue(!$row['blocked'],'По счёту есть оплаты, корректировки или связанные документы. Разберите их перед удалением.',409);
    foreach ($rows as $row) {
        $scope=[$user['lab_id'],$row['id']];
        $order=query($db,'UPDATE documents SET cancelled_at=now() WHERE lab_id=? AND id=? AND cancelled_at IS NULL
            RETURNING order_id',$scope)->fetchColumn();
        requireValue((bool)$order,'Документ уже удалён.',409);
        query($db,'INSERT INTO document_withdrawals(lab_id,document_id,author_id,reason) VALUES (?,?,?,?)',
            [...$scope,$user['id'],$reason]);
        if ($row['kind']==='invoice') query($db,'UPDATE period_invoice_orders SET retired_by=?
            WHERE lab_id=? AND anchor_order_id=? AND retired_by IS NULL',[$row['id'],$user['lab_id'],$order]);
    }
    return ['ids'=>array_values(array_column($rows,'id'))];
}
