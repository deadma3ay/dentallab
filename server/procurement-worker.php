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
$individual=$mode==='--lab-dispatch';
if ($mode==='--check') {
    $queued=query($db,"SELECT count(*) FROM purchase_mail WHERE state='queued'")->fetchColumn();
    printf("Supplier mail: %s. Messages queued: %d\n",$from?'configured':'not configured',$queued);
    exit;
}
if (!$individual&&($mode!=='--dispatch'||!$from)) {
    fwrite(STDERR,"Use --check or configure the dedicated sender before --dispatch.\n");
    exit(1);
}

// Only explicit requests are eligible for the lab mailbox transport.
if (!$individual) {
    $suppliers=query($db,"SELECT DISTINCT s.lab_id,s.id FROM suppliers s JOIN supplier_materials sm
        ON s.lab_id=sm.lab_id AND s.id=sm.supplier_id AND sm.preferred JOIN purchase_orders p
        ON sm.lab_id=p.lab_id AND sm.material_id=p.material_id AND p.status='draft'
        WHERE s.auto_email AND NOT EXISTS (SELECT 1 FROM purchase_mailboxes m WHERE m.lab_id=s.lab_id) AND s.email<>'' AND dental_subscription_state(s.lab_id)<>'expired' ORDER BY s.lab_id,s.id LIMIT 20")->fetchAll();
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
}

$transport=$individual?'EXISTS':'NOT EXISTS';
$pending=query($db,"SELECT id,lab_id FROM purchase_mail p WHERE state='queued' AND dental_subscription_state(lab_id)<>'expired'
    AND $transport (SELECT 1 FROM purchase_mailboxes m WHERE m.lab_id=p.lab_id)
    ORDER BY created_at,id LIMIT 20")->fetchAll();
foreach($pending as $candidate) {
    $db->beginTransaction();
    try {
        $box=$individual?query($db,'SELECT * FROM purchase_mailboxes WHERE lab_id=?',[$candidate['lab_id']])->fetch():null;
        $message=(!$individual||$box)?claimPurchaseMail($db,$candidate):null;
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
    if (!$message) continue;

    if ($individual) {
        try {
            $status=labSend($box,$message);
        } catch (Throwable $e) {
            $status='unknown';
        }
        if ($status==='unknown') continue;
        $accepted=$status==='ok';
    } else {
        $headers=['From'=>$from,'Reply-To'=>$from,'Content-Type'=>'text/plain; charset=UTF-8',
            'Message-ID'=>'<' . $message['id'] . '@' . substr(strrchr($from,'@'),1) . '>'];
        $accepted=filter_var($message['recipient'],FILTER_VALIDATE_EMAIL)!==false &&
            mail($message['recipient'],mb_encode_mimeheader($message['subject'],'UTF-8','B'),$message['body'],$headers);
    }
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

if ($individual) {
    $inboxes=query($db,"SELECT * FROM purchase_mailboxes WHERE dental_subscription_state(lab_id)<>'expired'
        ORDER BY checked_at LIMIT 20")->fetchAll();
    foreach ($inboxes as $box) {
        try {
            checkLabReplies($db,$box);
        } catch (Throwable $e) {
            query($db,"UPDATE purchase_mailboxes SET problem='Не удалось проверить входящие. Проверьте подключение почты.',checked_at=now()
                WHERE lab_id=? AND connection_id=?",[$box['lab_id'],$box['connection_id']]);
        }
    }
}
