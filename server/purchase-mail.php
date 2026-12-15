<?php
declare(strict_types=1);

const PURCHASE_BUYER_FIELDS='name,legal_name,inn,kpp,address,delivery_address,email';

function purchaseBuyer(PDO $db,string $lab): array {
    return query($db,'SELECT '.PURCHASE_BUYER_FIELDS.' FROM labs WHERE id=?',[$lab])->fetch();
}

function purchaseBuyerText(array $buyer): string {
    $parts=[];
    $name=trim($buyer['legal_name']??'')?:trim($buyer['name']??'');
    if ($name!=='') $parts[]='Покупатель · '.$name;
    foreach (['inn'=>'ИНН','kpp'=>'КПП','address'=>'Юридический адрес','delivery_address'=>'Адрес доставки','email'=>'Электронная почта'] as $key=>$label) {
        $value=trim($buyer[$key]??'');
        if ($value!=='') $parts[]=$label.' · '.$value;
    }
    return implode("\n",$parts);
}

// Count a delayed handoff against the day it was actually claimed as well as
// reserving today's prepared amounts. Never count the candidate itself twice.
function purchaseDailyCommitted(PDO $db,string $lab,string $supplier,?string $exclude=null): int {
    return (int)query($db,"SELECT COALESCE(sum(b.amount),0) FROM purchase_batches b
        LEFT JOIN purchase_mail pm ON pm.lab_id=b.lab_id AND pm.batch_id=b.id
        WHERE b.lab_id=? AND b.supplier_id=? AND b.automatic AND b.status<>'canceled'
        AND b.id IS DISTINCT FROM ?::uuid
        AND (clock_timestamp() AT TIME ZONE dental_zone(b.lab_id))::date IN (
          (b.created_at AT TIME ZONE dental_zone(b.lab_id))::date,
          (coalesce(pm.claimed_at,pm.handled_at) AT TIME ZONE dental_zone(b.lab_id))::date)",
        [$lab,$supplier,$exclude])->fetchColumn();
}

function purchaseMailProblem(PDO $db,array $batch,array $lines): string {
    $lab=$batch['lab_id'];
    $supplier=procurementSupplier($db,$lab,$batch['supplier_id']);
    if ($batch['recipient']!==$supplier['email']||(($batch['automatic']||$batch['recipient']!=='')
        &&!filter_var($batch['recipient'],FILTER_VALIDATE_EMAIL)))
        return 'Адрес получателя изменился или не указан. Проверьте карточку поставщика и пересоберите лист.';
    $snapshot=json_decode($batch['party_snapshot']??'{}',true,8,JSON_THROW_ON_ERROR);
    if (purchaseBuyerText($snapshot['buyer']??[])!==purchaseBuyerText(purchaseBuyer($db,$lab)))
        return 'Реквизиты покупателя изменились. Подготовьте новый лист с актуальными данными.';
    if (!$batch['automatic']) return '';
    if (!$supplier['auto_email']) return 'Владелец отключил автоотправку этому поставщику.';
    if ((int)$batch['amount']+purchaseDailyCommitted($db,$lab,$supplier['id'],$batch['id'])>(int)$supplier['auto_budget'])
        return 'Сумма превышает оставшийся дневной лимит автозакупок у поставщика.';
    $total=0;
    foreach ($lines as $line) {
        $item=$line['item'];
        $qty=(int)$line['quantity'];
        $link=query($db,"SELECT sm.supplier_sku,sm.unit_price,sm.pack_quantity,sm.auto_limit
            FROM supplier_materials sm JOIN purchase_orders p ON p.lab_id=sm.lab_id AND p.material_id=sm.material_id
            WHERE sm.lab_id=? AND sm.supplier_id=? AND sm.preferred AND p.batch_id=? AND p.id=?
                AND p.status='ordered' AND p.received=0",[$lab,$supplier['id'],$batch['id'],$line['id']])->fetch();
        if (!$link) return 'Изменился основной поставщик или состав закупки. Пересоберите лист.';
        if ($qty>(int)$link['auto_limit']) return 'Превышен лимит количества для артикула '.$item['supplier_sku'].'.';
        [$m,,$need]=purchasePosition($db,$lab,$line['material_id'],$batch['id']);
        if ($link['supplier_sku']!==$item['supplier_sku']||$link['unit_price']!==$item['unit_price']
            ||($link['pack_quantity']??null)!==($item['pack_quantity']??null)||$m['name']!==$item['name']||$m['unit']!==$item['unit']
            ||($link['pack_quantity']&&$qty%$link['pack_quantity']))
            return 'Изменились артикул, цена, материал или фасовка. Пересоберите лист.';
        if ($qty>$need) return 'Потребность в материале «'.$m['name'].'» снизилась. Пересчитайте закупку.';
        $total+=purchaseCost($qty,(int)$link['unit_price']);
    }
    if ($total<=0||$total!==(int)$batch['amount']) return 'Сумма листа не совпала с расчётом. Пересоберите лист.';
    return '';
}

function purchaseMailEvent(PDO $db,string $lab,string $id,int $attempt,string $kind,?string $actor=null,string $reason=''): void {
    query($db,'INSERT INTO purchase_mail_events(lab_id,batch_id,attempt,kind,actor_id,reason)
        VALUES (?,?,?,?,?,?)',[$lab,$id,$attempt,$kind,$actor,$reason]);
    if (!in_array($kind,['blocked','failed','sending'],true)) return;
    $type=$kind==='sending'?'purchase_mail_unknown':'purchase_mail_failed';
    $key=$type.':'.$id.':'.$attempt;
    foreach (['owners','purchasers'] as $audience) notify($db,$lab,$type,$key,'purchase',$id,$audience);
    if ($kind==='sending') query($db,"UPDATE notifications SET deliver_at=clock_timestamp()+interval '15 minutes'
        WHERE lab_id=? AND event_key=?",[$lab,$key]);
}

function checkPurchaseAttempt(array $batch,array $data): void {
    requireValue(($data['mail_attempt']??0)===(int)$batch['mail_attempt'],
        'Состояние отправки изменилось. Обновите лист и сверьте последнюю попытку.',409);
}

// The caller commits the claim before calling the transport. A crash or
// timeout after that point must leave the row in sending until reconciliation.
function claimPurchaseMail(PDO $db,array $candidate): ?array {
    $lab=$candidate['lab_id'];
    query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab]);
    $mail=query($db,"SELECT pm.* FROM purchase_mail pm JOIN purchase_batches b
        ON b.lab_id=pm.lab_id AND b.id=pm.batch_id
        WHERE pm.lab_id=? AND pm.id=? AND pm.state='queued' AND b.status='prepared'
        AND dental_subscription_state(pm.lab_id)<>'expired' FOR UPDATE OF pm",[$lab,$candidate['id']])->fetch();
    if (!$mail) return null;
    $id=$mail['batch_id'];
    $batch=procurementBatch($db,$lab,$id);
    $lines=purchaseLines($db,$lab,$id);
    $problem=purchaseMailProblem($db,$batch,$lines);
    [$subject,$body]=purchaseLetter($batch,$lines);
    // Requests queued before the subject format changed retain their original marker.
    $legacy='Запрос счёта по закупочному листу № '.$batch['number'].' [DL-'.$batch['id'].']';
    if (!$problem&&($mail['recipient']!==$batch['recipient']||$mail['body']!==$body||!in_array($mail['subject'],[$subject,$legacy],true)))
        $problem='Текст или адрес письма не совпал с листом. Проверьте запрос перед повторной постановкой в очередь.';
    if ($problem) {
        query($db,"UPDATE purchase_mail SET state='failed',last_error=?,handled_at=clock_timestamp() WHERE lab_id=? AND id=?",
            [$problem,$lab,$mail['id']]);
        purchaseMailEvent($db,$lab,$id,$mail['attempt'],'blocked',null,$problem);
        return null;
    }
    $message=query($db,"UPDATE purchase_mail SET state='sending',handled_at=clock_timestamp(),claimed_at=clock_timestamp()
        WHERE lab_id=? AND id=? RETURNING *",[$lab,$mail['id']])->fetch();
    purchaseMailEvent($db,$lab,$id,$mail['attempt'],'sending');
    return $message;
}
