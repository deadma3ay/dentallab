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

$path=__DIR__.'/private/routing-yandex.json';
$curlReady=function_exists('curl_init');
if ($argc===2&&$argv[1]==='--check') {
    echo json_encode(['private_configuration'=>is_readable($path),'curl'=>$curlReady],JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
try {
    if ($argc!==3||$argv[1]!=='--dispatch'||!$curlReady||!is_readable($path))
        throw new RuntimeException('A configured CLI dispatch with a specific job ID is required.');
    $id=id($argv[2]);
    $config=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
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
