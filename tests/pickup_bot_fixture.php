<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
foreach(['core','logistics','logistics-shipments','branches','notifications','courier','courier-stops',
    'route-inputs','route-calculations','pickup-bot','pickup-bot-transport','journal','doctors'] as $module)
    require_once __DIR__.'/../server/'.$module.'.php';

$db=db();
$args=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$root=query($db,"SELECT u.id FROM users u JOIN labs l ON u.lab_id=l.id
    WHERE u.email=? AND u.email LIKE 'synthetic-%@example.test' AND u.role='clinic' AND l.name='QA бот A'",[$args['email']])->fetchColumn();
if (!$root||!in_array($args['channel'],PICKUP_BOT_CHANNELS,true)) throw new RuntimeException('An isolated QA clinic is required.');
$channel=$args['channel'];
if ($args['action']==='code') {
    $db->beginTransaction();
    lockPickupBotAccount($db,$root);
    $code=pickupBotCode($db,$root,$channel);
    if ($args['expired']??false) query($db,"UPDATE pickup_bot_codes SET expires_at=now()-interval '1 minute' WHERE token_hash=?",
        [hash('sha256',$code)]);
    $db->commit();
    echo json_encode($code,JSON_THROW_ON_ERROR);
    exit;
}
$results=[];
foreach($args['updates'] as $update) {
    $event=pickupBotEvent($channel,$update);
    if (!$event) {
        $results[]=null;
        continue;
    }
    $linked=query($db,'SELECT root_id FROM pickup_bot_links WHERE channel=? AND external_id=?',[$channel,$event['external']])->fetchColumn();
    if ($linked&&$linked!==$root) throw new RuntimeException('A different account is linked.');
    $key=acceptPickupBotEvent($db,$channel,$event);
    $results[]=query($db,'SELECT reply FROM pickup_bot_updates WHERE channel=? AND event_key=?',[$channel,$key])->fetchColumn();
}
echo json_encode($results,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
