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
require __DIR__.'/route-yandex.php';
require __DIR__.'/route-yandex-worker.php';
require_once __DIR__.'/notifications.php';

$path=__DIR__.'/private/routing-yandex.json';
$curlReady=function_exists('curl_init');
if ($argc===2&&$argv[1]==='--check') {
    echo json_encode(['private_configuration'=>is_readable($path),'curl'=>$curlReady],JSON_THROW_ON_ERROR).PHP_EOL;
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
    $scheduled=$argc===2&&$argv[1]==='--scheduled';
    if ((!$scheduled&&($argc!==3||$argv[1]!=='--dispatch'))||!$curlReady||!is_readable($path))
        throw new RuntimeException('A configured CLI dispatch with a specific job ID is required.');
    $config=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    $id=id($scheduled?($config['job_id']??null):$argv[2]);
    $config['scheduled']=$scheduled;
    if ($scheduled&&!scheduledRoutePermitted(db(),$id,$config,new DateTimeImmutable())) {
        echo json_encode(['outcome'=>'disabled','requests'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
        exit;
    }
    $key=$config['key']??null;
    if (!is_string($key)||trim($key)==='') throw new RuntimeException('Missing API key.');
    $result=processYandexRouting(db(),$id,$config,
        static fn(string $endpoint,?array $body): array=>yandexRoutingHttp($key,$endpoint,$body),
        static fn(int $seconds)=>sleep($seconds));
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR,"Routing worker stopped. Check local configuration and the calculation state.\n");
    exit(1);
}
