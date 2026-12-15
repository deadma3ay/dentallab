<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/core.php';
require __DIR__.'/courier.php';
require __DIR__.'/courier-stops.php';
require __DIR__.'/logistics.php';
require __DIR__.'/route-inputs.php';
require __DIR__.'/route-calculations.php';

require_once __DIR__.'/notifications.php';

if ($argc===2&&$argv[1]==='--check') {
    echo json_encode(['engine'=>'dental','external_dispatch'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
try {
    if ($argc===2&&$argv[1]==='--prepare') {
        $db=db();
        $counts=['checked'=>0,'errors'=>0];
        foreach (dueRoutingLabs($db) as $lab) {
            try {
                if (checkRoutingDay($db,$lab)) $counts['checked']++;
            } catch (Throwable) { $counts['errors']++; }
        }
        echo json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
        exit($counts['errors']?1:0);
    }
    // No dispatch credentials are read. Obsolete cron commands fail closed.
    fwrite(STDERR,"External routing disabled. Use local planning in Dental.\n");
    exit(2);
} catch (Throwable) {
    fwrite(STDERR,"Local route preparation stopped. Check the calculation state.\n");
    exit(1);
}
