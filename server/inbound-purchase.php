<?php
declare(strict_types=1);

function ingestPurchaseInvoice(PDO $db,array $data): int {
    $sender=text($data,'sender','Отправитель',254,true);
    requireValue(filter_var($sender,FILTER_VALIDATE_EMAIL)!==false,'Некорректный адрес отправителя.');
    $batches=$data['batches']??[];
    $replies=$data['replies']??[];
    $files=$data['files']??[];
    foreach([$batches,$replies,$files] as $list)
        requireValue(is_array($list)&&array_is_list($list)&&count($list)<=4,'Неверный формат входящего письма.');
    $dedicated=isset($data['mailbox_lab'])?id($data['mailbox_lab']):null;
    $keys=[json_encode(array_map('id',$batches),JSON_THROW_ON_ERROR),json_encode(array_map('id',$replies),JSON_THROW_ON_ERROR)];
    $lookup=static fn()=>query($db,"SELECT DISTINCT b.lab_id,b.id,b.status,lower(b.recipient)=lower(?) AS sender_matches
        FROM purchase_batches b LEFT JOIN purchase_mail p ON p.lab_id=b.lab_id AND p.batch_id=b.id
        WHERE b.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb)) OR
              p.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))",[$sender,...$keys])->fetchAll();
    $matches=$lookup();
    $labs=array_unique(array_column($matches,'lab_id'));
    // A shared mailbox must not guess a tenant from a common supplier address.
    if (count($labs)>1||($labs&&$dedicated&&$dedicated!==$labs[0])) return 0;
    $lab=$dedicated??($labs[0]??null);
    if (!$lab||(!$dedicated&&!array_filter($matches,static fn($r)=>$r['sender_matches']))) return 0;
    requireValue((bool)query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab])->fetchColumn(),'Лаборатория не найдена.',404);
    $matches=$lookup();
    foreach ($matches as $row) if ($row['lab_id']!==$lab) return 0;
    $single=count($matches)===1?$matches[0]:null;
    // A personal inbox must only contribute replies to this lab's actual requests.
    if (isset($data['connection_id'])) {
        if (!$single||!$single['sender_matches']||count($replies)!==1||!query($db,"SELECT 1
            FROM purchase_mailboxes b JOIN purchase_mail m ON m.lab_id=b.lab_id
            WHERE b.lab_id=? AND b.connection_id=? AND m.id=? AND m.batch_id=?
            AND lower(m.recipient)=lower(?) AND m.state IN ('submitted','sending')",
            [$lab,id($data['connection_id']),$replies[0],$single['id'],$sender])->fetchColumn()) return 0;
    }
    $known=(bool)array_filter($matches,static fn($r)=>$r['sender_matches']);
    if (!$known&&$dedicated) $known=(bool)query($db,'SELECT 1 FROM suppliers WHERE lab_id=? AND lower(email)=lower(?) LIMIT 1',[$lab,$sender])->fetchColumn();
    $reason=match(true) {
        !$known||($single&&!$single['sender_matches'])=>'address',
        !$matches=>'missing_ref',
        !$single=>'ambiguous',
        $single['status']!=='sent'=>'pending',
        default=>'',
    };
    $hash=$data['message_hash']??hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    requireValue(is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash)===1,'Некорректная контрольная сумма.');
    if ($reason==='address') {
        holdPurchaseReply($db,$lab,$sender,$reason,$hash);
        return 0;
    }
    $added=0;
    $usable=0;
    foreach ($files as $file) {
        try { [$name,$pdf]=supplierInvoiceAttachment($file); }
        catch (RequestError) { continue; }
        $usable++;
        $digest=hash('sha256',$pdf);
        if ($single&&(bool)query($db,"SELECT 1 FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=? AND sha256=?
            UNION ALL SELECT 1 FROM supplier_invoice_files WHERE lab_id=? AND batch_id=? AND sha256(contents)=decode(?,'hex')",
            [$lab,$single['id'],$digest,$lab,$single['id'],$digest])->fetchColumn()) continue;
        $issue=$reason;
        if (!$issue&&(int)query($db,'SELECT count(*) FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=?',
            [$lab,$single['id']])->fetchColumn()>=10) $issue='capacity';
        if ($issue) {
            holdPurchaseReply($db,$lab,$sender,$issue,$hash,$name,$pdf);
            continue;
        }
        if (purchaseInboxAdd($db,$lab,$single['id'],$sender,$name,$pdf)) $added++;
    }
    if (!$usable) holdPurchaseReply($db,$lab,$sender,'missing_pdf',$hash);
    return $added;
}

function confirmIncomingPurchaseInvoice(PDO $db,array $user,string $batch,string $inbox): string {
    $sender=query($db,'SELECT sender FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=? AND id=?',
        [$user['lab_id'],$batch,$inbox])->fetchColumn();
    requireValue(is_string($sender),'Вложение к этой закупке не найдено.',404);
    query($db,'INSERT INTO supplier_invoice_files(lab_id,batch_id,original_name,contents,author_id)
        SELECT lab_id,batch_id,original_name,contents,? FROM purchase_invoice_inbox
        WHERE lab_id=? AND batch_id=? AND id=?',[$user['id'],$user['lab_id'],$batch,$inbox]);
    query($db,'DELETE FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=? AND id=?',[$user['lab_id'],$batch,$inbox]);
    return mb_substr($sender,0,220);
}

function downloadIncomingPurchaseInvoice(PDO $db,array $user,array $params): never {
    supplyAccess($user,'purchaser');
    if (isset($params['review'])) {
        $contents=query($db,"SELECT encode(contents,'base64') FROM purchase_reply_reviews
            WHERE lab_id=? AND id=? AND resolved_at IS NULL",[$user['lab_id'],id($params['review'])])->fetchColumn();
        requireValue(is_string($contents),'Вложение не найдено.',404);
        outputSupplierInvoicePdf(base64_decode($contents,true),'supplier-review.pdf');
    }
    $contents=query($db,"SELECT encode(i.contents,'base64') FROM purchase_invoice_inbox i
        JOIN purchase_batches b ON b.lab_id=i.lab_id AND b.id=i.batch_id AND b.status='sent'
        WHERE i.lab_id=? AND i.id=?",[$user['lab_id'],id($params['id']??null)])->fetchColumn();
    requireValue(is_string($contents),'Вложение не найдено.',404);
    outputSupplierInvoicePdf(base64_decode($contents,true),'dental-incoming-invoice.pdf');
}
