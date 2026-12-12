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
    $matches=query($db,"SELECT DISTINCT b.lab_id,b.id FROM purchase_batches b
        LEFT JOIN purchase_mail p ON p.lab_id=b.lab_id AND p.batch_id=b.id AND p.state='submitted'
        WHERE b.status='sent' AND lower(b.recipient)=lower(?) AND (
            b.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb)) OR
            p.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))) LIMIT 2",
        [$sender,json_encode(array_map('id',$batches),JSON_THROW_ON_ERROR),
            json_encode(array_map('id',$replies),JSON_THROW_ON_ERROR)])->fetchAll();
    if (count($matches)!==1||!$files) return 0;
    $batch=$matches[0];
    $scope=[$batch['lab_id'],$batch['id']];
    query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$scope[0]]);
    if (!query($db,"SELECT 1 FROM purchase_batches WHERE lab_id=? AND id=? AND status='sent' AND lower(recipient)=lower(?)",
        [...$scope,$sender])->fetchColumn()) return 0;
    $capacity=10-(int)query($db,'SELECT count(*) FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=?',$scope)->fetchColumn();
    $added=0;
    foreach($files as $file) {
        if ($added>=$capacity) break;
        try { [$name,$pdf]=supplierInvoiceAttachment($file); }
        catch (RequestError) { continue; }
        $inbox=query($db,"INSERT INTO purchase_invoice_inbox(lab_id,batch_id,sender,original_name,sha256,contents)
            VALUES (?,?,?,?,?,decode(?,'base64')) ON CONFLICT(lab_id,batch_id,sha256) DO NOTHING RETURNING id",
            [...$scope,$sender,$name,hash('sha256',$pdf),base64_encode($pdf)])->fetchColumn();
        if (!$inbox) continue;
        $added++;
        foreach(['owners','purchasers'] as $audience)
            notify($db,$scope[0],'purchase_invoice_received','purchase-invoice:'.$inbox,'purchase',$scope[1],$audience);
    }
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
    $contents=query($db,"SELECT encode(i.contents,'base64') FROM purchase_invoice_inbox i
        JOIN purchase_batches b ON b.lab_id=i.lab_id AND b.id=i.batch_id AND b.status='sent'
        WHERE i.lab_id=? AND i.id=?",[$user['lab_id'],id($params['id']??null)])->fetchColumn();
    requireValue(is_string($contents),'Вложение не найдено.',404);
    outputSupplierInvoicePdf(base64_decode($contents,true),'dental-incoming-invoice.pdf');
}
