<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__ . '/core.php';
require __DIR__ . '/procurement.php';
require __DIR__ . '/inbound-purchase.php';
require __DIR__ . '/notifications.php';

$db=db();
$db->beginTransaction();
try {
    $json=stream_get_contents(STDIN,23000000);
    $data=json_decode($json,true,16,JSON_THROW_ON_ERROR);
    $added=ingestPurchaseInvoice($db,$data);
    $db->commit();
    echo $added . PHP_EOL;
} catch (Throwable $failure) {
    $db->rollBack();
    fwrite(STDERR,"Dental invoice import failed: ".get_class($failure).PHP_EOL);
    exit(1);
}
