<?php
declare(strict_types=1);

function purchaseInboxAdd(PDO $db,string $lab,string $batch,string $sender,string $name,string $pdf): bool {
    $inbox=query($db,"INSERT INTO purchase_invoice_inbox(lab_id,batch_id,sender,original_name,sha256,contents)
        VALUES (?,?,?,?,?,decode(?,'base64')) ON CONFLICT(lab_id,batch_id,sha256) DO NOTHING RETURNING id",
        [$lab,$batch,$sender,$name,hash('sha256',$pdf),base64_encode($pdf)])->fetchColumn();
    if (!$inbox) return false;
    foreach(['owners','purchasers'] as $audience)
        notify($db,$lab,'purchase_invoice_received','purchase-invoice:'.$inbox,'purchase',$batch,$audience);
    return true;
}

function holdPurchaseReply(PDO $db,string $lab,string $sender,string $reason,string $hash,?string $name=null,?string $pdf=null): void {
    $digest=hash('sha256',strtolower($sender).'|'.($pdf===null?'message:'.$hash:'file:'.hash('sha256',$pdf)));
    $review=query($db,"INSERT INTO purchase_reply_reviews(lab_id,sender,reason,digest,original_name,contents)
        VALUES (?,?,?,?,?,decode(?,'base64')) ON CONFLICT(lab_id,digest) DO NOTHING RETURNING id",
        [$lab,$sender,$reason,$digest,$name,$pdf===null?null:base64_encode($pdf)])->fetchColumn();
    if ($review) foreach (['owners','purchasers'] as $audience)
        notify($db,$lab,'purchase_reply_review','purchase-reply:'.$review,'purchase_review',$review,$audience);
}

function purchaseReplyPage(PDO $db,string $lab,array $params): array {
    $count=(int)query($db,'SELECT count(*) FROM purchase_reply_reviews WHERE lab_id=? AND resolved_at IS NULL',[$lab])->fetchColumn();
    $page=max(1,min((int)ceil($count/10),(int)($params['reply_page']??1)));
    $focus=!empty($params['review'])?id($params['review']):null;
    $offset=($page-1)*10;
    $rows=query($db,"SELECT r.id,r.sender,r.reason,r.received_at,r.original_name,
        CASE WHEN r.contents IS NOT NULL THEN (SELECT jsonb_agg(jsonb_build_object(
            'id',b.id,'number',b.number,'supplier',b.supplier_name,'amount',b.amount) ORDER BY b.number DESC)
            FROM purchase_batches b WHERE b.lab_id=r.lab_id AND b.status='sent'
                AND lower(b.recipient)=lower(r.sender)) END AS candidates
        FROM purchase_reply_reviews r WHERE lab_id=? AND resolved_at IS NULL
        ORDER BY (r.id=?::uuid) DESC NULLS LAST,r.received_at DESC,r.id LIMIT 10 OFFSET $offset",[$lab,$focus])->fetchAll();
    foreach ($rows as &$row) $row['candidates']=json_decode($row['candidates']??'[]',true,6,JSON_THROW_ON_ERROR);
    return ['rows'=>$rows,'count'=>$count,'page'=>$page];
}

function resolvePurchaseReply(PDO $db,array $user,array $data): array {
    supplyAccess($user,'purchaser');
    $lab=$user['lab_id'];
    $id=id($data['id']??null);
    $mode=$data['decision']??null;
    requireValue(in_array($mode,['attach','dismiss'],true),'Выберите результат проверки.');
    $row=query($db,"SELECT sender,original_name,encode(contents,'base64') AS pdf,resolved_at
        FROM purchase_reply_reviews WHERE lab_id=? AND id=? FOR UPDATE",[$lab,$id])->fetch();
    requireValue((bool)$row,'Ответ поставщика не найден.',404);
    requireValue(!$row['resolved_at'],'Этот ответ уже разобран. Обновите список.',409);
    $batch=null;
    $note=text($data,'note','Основание',240,$mode==='dismiss');
    if ($mode==='attach') {
        $batch=id($data['batch_id']??null);
        requireValue(($data['confirmed']??false)===true&&!empty($row['pdf']),'Проверьте счёт и выбранный закупочный лист.');
        requireValue((bool)query($db,"SELECT 1 FROM purchase_batches WHERE lab_id=? AND id=?
            AND lower(recipient)=lower(?) AND status='sent' FOR UPDATE",[$lab,$batch,$row['sender']])->fetchColumn(),
            'Проверьте адрес поставщика и статус закупки. Выберите лист, ожидающий счёт.',409);
        $pdf=base64_decode($row['pdf'],true);
        $n=(int)query($db,'SELECT count(*) FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=?',[$lab,$batch])->fetchColumn();
        requireValue($n<10,'У закупки уже десять вложений. Проверьте их перед разбором.',409);
        purchaseInboxAdd($db,$lab,$batch,$row['sender'],$row['original_name'],$pdf);
    }
    query($db,'UPDATE purchase_reply_reviews SET resolved_by=?,resolved_at=now(),note=?,batch_id=?,contents=NULL
        WHERE lab_id=? AND id=?',[$user['id'],$note,$batch,$lab,$id]);
    return ['id'=>$id,'batch_id'=>$batch];
}
