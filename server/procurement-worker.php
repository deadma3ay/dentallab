<?php
declare(strict_types=1);

require __DIR__ . '/core.php';
require __DIR__ . '/stock.php';
require __DIR__ . '/stock-lots.php';
require __DIR__ . '/notifications.php';
require __DIR__ . '/procurement.php';

if (PHP_SAPI!=='cli') exit(1);
$db=db();
$from=purchaseMailSender();
$mode=$argv[1]??'';
if ($mode==='--check') {
    $queued=query($db,"SELECT count(*) FROM purchase_mail WHERE state='queued'")->fetchColumn();
    printf("Supplier mail: %s. Messages queued: %d\n",$from?'configured':'not configured',$queued);
    exit;
}
if ($mode!=='--dispatch'||!$from) {
    fwrite(STDERR,"Use --check or configure the dedicated sender before --dispatch.\n");
    exit(1);
}

$suppliers=query($db,"SELECT DISTINCT s.lab_id,s.id FROM suppliers s JOIN supplier_materials sm
    ON s.lab_id=sm.lab_id AND s.id=sm.supplier_id AND sm.preferred JOIN purchase_orders p
    ON sm.lab_id=p.lab_id AND sm.material_id=p.material_id AND p.status='draft'
    WHERE s.auto_email AND s.email<>'' AND dental_subscription_state(s.lab_id)<>'expired' ORDER BY s.lab_id,s.id LIMIT 20")->fetchAll();
foreach($suppliers as $supplier) {
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$supplier['lab_id']]);
        if (query($db,"SELECT dental_subscription_state(?)<>'expired'",[$supplier['lab_id']])->fetchColumn())
            preparePurchase($db,$supplier['lab_id'],$supplier['id'],true);
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        error_log('Dental supplier preparation failed: ' . get_class($failure));
    }
}

$pending=query($db,"SELECT id,lab_id FROM purchase_mail WHERE state='queued' AND dental_subscription_state(lab_id)<>'expired'
    ORDER BY created_at,id LIMIT 20")->fetchAll();
foreach($pending as $candidate) {
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$candidate['lab_id']]);
        $message=query($db,"UPDATE purchase_mail SET state='sending',handled_at=now() WHERE lab_id=? AND id=? AND state='queued'
            AND dental_subscription_state(lab_id)<>'expired'
            RETURNING id,lab_id,batch_id,recipient,subject,body,handled_at",[$candidate['lab_id'],$candidate['id']])->fetch();
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
    if (!$message) continue;

    $headers=['From'=>$from,'Reply-To'=>$from,'Content-Type'=>'text/plain; charset=UTF-8',
        'Message-ID'=>'<' . $message['id'] . '@' . substr(strrchr($from,'@'),1) . '>'];
    $accepted=filter_var($message['recipient'],FILTER_VALIDATE_EMAIL)!==false &&
        mail($message['recipient'],mb_encode_mimeheader($message['subject'],'UTF-8','B'),$message['body'],$headers);
    $db->beginTransaction();
    try {
        $changed=finishPurchaseMail($db,$message,$accepted);
        $db->commit();
        if (!$changed) error_log('Dental supplier mail state changed before transport returned for request ' . $message['id']);
    } catch (Throwable $failure) {
        $db->rollBack();
        // An uncertain handoff stays in 'sending' for inspection rather than being resent.
        throw $failure;
    }
}
