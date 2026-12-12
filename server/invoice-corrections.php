<?php
declare(strict_types=1);

function issueInvoiceCorrection(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $invoiceId=id($data['id']??null);
    $orderId=id($data['order_id']??null);
    $invoice=query($db,"SELECT d.id,d.number,d.total,d.snapshot,d.order_id,o.clinic_id FROM dental_current_documents d
        JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id WHERE d.lab_id=? AND d.id=? AND d.kind='invoice'",
        [$lab,$invoiceId])->fetch();
    requireValue((bool)$invoice,'Счёт не найден.',404);
    $order=query($db,'SELECT b.amount,o.number,o.title FROM dental_current_coverage b JOIN orders o ON o.lab_id=b.lab_id AND o.id=b.order_id
        WHERE b.lab_id=? AND b.anchor_order_id=? AND b.order_id=?',[$lab,$invoice['order_id'],$orderId])->fetch();
    requireValue((bool)$order,'Заказ должен входить в этот сводный счёт.',409);
    $direction=text($data,'direction','Направление',10,true);
    $amount=money($data['amount']??null);
    requireValue(in_array($direction,['increase','decrease'],true)&&$amount>0,'Выберите направление и укажите сумму.');
    $delta=$direction==='increase'?$amount:-$amount;
    $adjustments=query($db,'SELECT COALESCE(sum(delta),0) AS invoice_delta, COALESCE(sum(delta) FILTER (WHERE order_id=?),0) AS order_delta
        FROM invoice_corrections WHERE lab_id=? AND invoice_id=?',[$orderId,$lab,$invoiceId])->fetch();
    $orderBefore=(int)$order['amount']+(int)$adjustments['order_delta'];
    $invoiceBefore=(int)$invoice['total']+(int)$adjustments['invoice_delta'];
    requireValue($orderBefore+$delta>=0&&$invoiceBefore+$delta>=0&&$invoiceBefore+$delta<=10000000000,
        'Итог заказа и счёта должен быть неотрицательным и в пределах допустимой суммы.',409);
    $reason=text($data,'reason','Основание корректировки',500,true);
    $source=json_decode($invoice['snapshot'],true,16,JSON_THROW_ON_ERROR);
    $snapshot=['seller'=>$source['seller'],'client'=>$source['client'],'period'=>$source['period']??null,
        'invoice_number'=>$invoice['number'],'order_number'=>$order['number'],'order_title'=>$order['title']];
    $number=query($db,'SELECT COALESCE(max(number),0)+1 FROM invoice_corrections WHERE lab_id=?',[$lab])->fetchColumn();
    $id=query($db,'INSERT INTO invoice_corrections(lab_id,invoice_id,order_id,number,delta,order_before,invoice_before,reason,snapshot,author_id)
        VALUES (?,?,?,?,?,?,?,?,?,?) RETURNING id',[$lab,$invoiceId,$orderId,$number,$delta,$orderBefore,$invoiceBefore,$reason,
            json_encode($snapshot,JSON_THROW_ON_ERROR),$user['id']])->fetchColumn();
    notify($db,$lab,'invoice_correction','invoice-correction:'.$id,'document',$invoiceId,'clinic',$invoice['clinic_id']);
    notify($db,$lab,'invoice_correction','invoice-correction:'.$id,'document',$invoiceId,'accountants');
    return ['id'=>$id];
}

function invoiceCorrections(PDO $db,array $user,array $invoice): array {
    return query($db,"SELECT c.id,c.number,c.delta,c.reason,c.created_at,c.order_id,c.snapshot->>'order_number' AS order_number
        FROM invoice_corrections c WHERE c.lab_id=? AND c.invoice_id=? ORDER BY c.number DESC",
        [$user['lab_id'],$invoice['id']])->fetchAll();
}

function invoiceCorrectionPdf(PDO $db,array $user,array $params): never {
    $doctor=$user['clinic_doctor_id']??null;
    $scope=[$user['lab_id'],id($params['id']??null),$user['clinic_id'],$user['clinic_id']];
    if ($doctor) $scope[]=$doctor;
    $entry=query($db,'SELECT x.* FROM invoice_corrections x JOIN documents d ON d.lab_id=x.lab_id AND d.id=x.invoice_id
        JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id WHERE x.lab_id=? AND x.id=?
        AND (?::uuid IS NULL OR o.clinic_id=?)'.($doctor?' AND '.doctorDocumentVisibility():''),$scope)->fetch();
    requireValue((bool)$entry,'Корректировка не найдена.',404);
    $snapshot=json_decode($entry['snapshot'],true,16,JSON_THROW_ON_ERROR);
    $escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $money=static fn(int $amount): string=>number_format($amount/100,2,',',' ').' руб.';
    $when=(new DateTimeImmutable($entry['created_at']))->setTimezone(new DateTimeZone('Asia/Yekaterinburg'));
    $title='Корректировка начисления № '.(int)$entry['number'].' от '.$when->format('d.m.Y');
    $party=static function(array $value) use ($escape): string {
        return $escape($value['legal_name']?:$value['name']).(!empty($value['inn'])?' · ИНН '.$escape($value['inn']):'');
    };
    $delta=(int)$entry['delta'];
    $html='<!doctype html><html lang="ru"><meta charset="UTF-8"><title>'.$escape($title).'</title><style>
        @page { margin: 40pt; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #17243b; word-wrap: break-word; }
        h1 { font-size: 19pt; margin: 0 0 10pt; }
        table { width: 100%; border-collapse: collapse; margin: 16pt 0; }
        td, th { text-align: left; padding: 7pt; border-bottom: 1px solid #dce4f0; }
        th { background: #f2f5fa; color: #42516b; }
        th+th, td+td { text-align: right; }
        </style><body><h1>'.$escape($title).'</h1><p>К сводному счёту № '.$escape($snapshot['invoice_number']).
        ' · За период '.$escape($snapshot['period']).'</p><p><strong>Лаборатория</strong> '.$party($snapshot['seller']).
        '<br><strong>Клиника</strong> '.$party($snapshot['client']).'</p><p><strong>Заказ № '.(int)$snapshot['order_number'].
        '</strong> '.$escape($snapshot['order_title']).'</p><p><strong>Основание</strong><br>'.nl2br($escape($entry['reason']),false).
        '</p><table><thead><tr><th>Начисление</th><th>До корректировки</th><th>Изменение</th><th>После корректировки</th></tr></thead><tbody>'.
        '<tr><td>По заказу</td><td>'.$money((int)$entry['order_before']).'</td><td>'.$money($delta).
        '</td><td>'.$money((int)$entry['order_before']+$delta).'</td></tr><tr><td>По счёту</td><td>'.$money((int)$entry['invoice_before']).
        '</td><td>'.$money($delta).'</td><td>'.$money((int)$entry['invoice_before']+$delta).'</td></tr></tbody></table></body></html>';
    streamDentalPdf($html,'dental-invoice-correction-'.(int)$entry['number'].'-'.$when->format('Y-m-d').'.pdf');
}
