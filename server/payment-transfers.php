<?php
declare(strict_types=1);

function transferableInvoice(PDO $db,array $user,string $invoiceId): array {
    $base=documentScopeSql(" AND d.id=? AND d.kind='invoice'");
    $balance=EFFECTIVE_DOCUMENT_TOTAL.'-'.APPLIED_DOCUMENT_PAYMENTS;
    $cash=APPLIED_DOCUMENT_CASH;
    $invoice=query($db,"SELECT d.id,d.number,o.clinic_id,$balance AS balance,$cash AS cash,
        GREATEST(0,LEAST(-($balance),$cash)) AS transferable $base",[$user['lab_id'],$invoiceId])->fetch();
    requireValue((bool)$invoice,'Счёт не найден.',404);
    return $invoice;
}

function paymentTransferTargets(PDO $db,array $user,array $params): array {
    financeAccess($user);
    $source=transferableInvoice($db,$user,id($params['id']??null));
    if ($source['transferable']<=0) return [];
    $term=text($params,'q','Номер счёта',20);
    $balance=EFFECTIVE_DOCUMENT_TOTAL.'-'.APPLIED_DOCUMENT_PAYMENTS;
    $base=documentScopeSql(" AND d.kind='invoice' AND o.clinic_id=? AND d.id<>?
        AND strpos(d.number::text,?)>0 AND ($balance)>0");
    return query($db,"SELECT d.id,d.number,d.created_at,d.issued_on,$balance AS balance $base
        ORDER BY COALESCE(d.pay_due_on,d.issued_on,(d.created_at AT TIME ZONE dental_zone(d.lab_id))::date),d.number LIMIT 100",
        [$user['lab_id'],$source['clinic_id'],$source['id'],$term])->fetchAll();
}

function transferInvoicePayment(PDO $db,array $user,array $data): array {
    financeAccess($user);
    $source=transferableInvoice($db,$user,id($data['id']??null));
    $target=transferableInvoice($db,$user,id($data['target_id']??null));
    requireValue($source['id']!==$target['id']&&$source['clinic_id']===$target['clinic_id'],
        'Выберите другой счёт этой же клиники.',409);
    $amount=money($data['amount']??null);
    requireValue($amount>0,'Укажите положительную сумму переноса.');
    requireValue($amount<=(int)$source['transferable'],'Сумма превышает доступную переплату.',409);
    requireValue($amount<=(int)$target['balance'],'Сумма превышает остаток счёта, на который переносится оплата.',409);
    $reason=text($data,'reason','Основание переноса',400,true);
    $id=query($db,'INSERT INTO payment_transfers(lab_id,clinic_id,source_id,target_id,amount,reason,author_id)
        VALUES (?,?,?,?,?,?,?) RETURNING id',[$user['lab_id'],$source['clinic_id'],$source['id'],$target['id'],$amount,$reason,$user['id']])->fetchColumn();
    notify($db,$user['lab_id'],'payment_transfer','payment-transfer:'.$id,'document',$target['id'],'clinic',$source['clinic_id']);
    return ['id'=>(string)$id];
}

function reverseInvoiceTransfer(PDO $db,array $user,array $data): array {
    requireAccountantCommand($db,$user,'payment-transfer-reverse',$data);
    $lab=$user['lab_id'];
    $invoice=id($data['id']??null);
    $id=text($data,'transfer','Номер переноса',19,true);
    requireValue(preg_match('/^[1-9][0-9]*$/D',$id)===1&&(string)(int)$id===$id,'Проверьте номер переноса.');
    $reason=text($data,'reason','Причина сторно',400,true);
    $original=query($db,'SELECT t.*,r.id AS reversed_by,r.reason AS reversed_reason FROM payment_transfers t
        LEFT JOIN payment_transfers r ON r.lab_id=t.lab_id AND r.reversal_of=t.id
        WHERE t.lab_id=? AND t.id=? AND (t.source_id=? OR t.target_id=?)',[$lab,$id,$invoice,$invoice])->fetch();
    requireValue((bool)$original,'Перенос по этому счёту не найден.',404);
    requireValue(!$original['reversal_of'],'Нельзя повторно сторнировать обратную запись.',409);
    if ($original['reversed_by']) {
        requireValue($reason===$original['reversed_reason'],'Перенос уже сторнирован.',409);
        return ['id'=>(string)$original['reversed_by']];
    }
    transferableInvoice($db,$user,$original['source_id']);
    $target=transferableInvoice($db,$user,$original['target_id']);
    requireValue((int)$target['cash']>=(int)$original['amount'],
        'Часть денег уже использована. Сначала проверьте последующие переносы и возвраты по счёту № '.$target['number'].'.',409);
    $reversal=query($db,'INSERT INTO payment_transfers(lab_id,clinic_id,source_id,target_id,amount,reason,author_id,reversal_of)
        VALUES (?,?,?,?,?,?,?,?) RETURNING id',[$lab,$original['clinic_id'],$original['target_id'],$original['source_id'],
            $original['amount'],$reason,$user['id'],$id])->fetchColumn();
    notify($db,$lab,'payment_transfer_reversal','payment-transfer:'.$reversal,'document',$original['source_id'],'clinic',$original['clinic_id']);
    return ['id'=>(string)$reversal];
}

function invoicePaymentTransfers(PDO $db,string $lab,string $invoice): array {
    return query($db,"SELECT t.id::text AS id, t.reason,t.created_at,d.id AS other_id,d.number AS other_number,
        t.reversal_of::text,r.id::text AS reversed_by,d.cancelled_at AS other_cancelled_at,
        CASE WHEN t.source_id=? THEN -t.amount ELSE t.amount END AS delta
        FROM payment_transfers t JOIN documents d ON d.lab_id=t.lab_id
        AND d.id=CASE WHEN t.source_id=? THEN t.target_id ELSE t.source_id END
        LEFT JOIN payment_transfers r ON r.lab_id=t.lab_id AND r.reversal_of=t.id
        WHERE t.lab_id=? AND (t.source_id=? OR t.target_id=?) ORDER BY t.id DESC",
        [$invoice,$invoice,$lab,$invoice,$invoice])->fetchAll();
}

function registerInvoiceRefund(PDO $db,array $user,array $data): array {
    requireAccountantCommand($db,$user,'payment-refund',$data);
    $lab=$user['lab_id'];
    $invoiceId=id($data['id']??null);
    $base=documentScopeSql(" AND d.id=? AND d.kind='invoice'");
    $invoice=query($db,'SELECT o.clinic_id,'.REFUNDABLE_DOCUMENT_PAYMENTS.' AS refundable '.$base,[$lab,$invoiceId])->fetch();
    requireValue((bool)$invoice,'Счёт не найден.',404);
    $amount=money($data['amount']??null);
    $reference=text($data,'reference','Номер платежа возврата',100,true);
    $reason=text($data,'reason','Основание возврата',400,true);
    $prior=query($db,'SELECT id,amount,reason FROM payment_refunds WHERE lab_id=? AND document_id=? AND reference=?',
        [$lab,$invoiceId,$reference])->fetch();
    if ($prior) {
        requireValue((int)$prior['amount']===$amount&&$prior['reason']===$reason,
            'Возврат с этим номером уже зарегистрирован.',409);
        return ['id'=>(string)$prior['id']];
    }
    requireValue(!query($db,"SELECT 1 FROM clinic_advance_moves WHERE lab_id=? AND clinic_id=? AND reference=? AND kind='refund'",
        [$lab,$invoice['clinic_id'],$reference])->fetchColumn(),'Этот возврат уже учтён по авансу клиники.',409);
    requireValue($amount>0,'Укажите положительную сумму возврата.');
    requireValue($amount<=(int)$invoice['refundable'],'Сумма превышает доступную для возврата оплату по счёту.',409);
    $refund=query($db,'INSERT INTO payment_refunds(lab_id,document_id,amount,reference,reason,author_id)
        VALUES (?,?,?,?,?,?) RETURNING id',[$lab,$invoiceId,$amount,$reference,$reason,$user['id']])->fetchColumn();
    notify($db,$lab,'payment_refund','payment-refund:'.$refund,'document',$invoiceId,'clinic',$invoice['clinic_id']);
    notify($db,$lab,'payment_refund','payment-refund:'.$refund,'document',$invoiceId,'accountants',null,$user['id']);
    if ($user['role']==='accountant') notify($db,$lab,'payment_refund','payment-refund:'.$refund,'document',$invoiceId);
    return ['id'=>(string)$refund];
}
