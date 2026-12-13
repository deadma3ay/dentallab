<?php
declare(strict_types=1);
// No transport or API credentials. Run only on a temporary, socket-only test server.
if (PHP_SAPI!=='cli'||!str_starts_with(getenv('PGHOST')?:'','/tmp/dental-check-')) exit(1);
foreach (['core','logistics','logistics-shipments','branches','notifications','courier','courier-stops',
    'route-inputs','route-calculations','pickup-bot','pickup-bot-transport','journal','doctors'] as $module)
    require_once __DIR__.'/../server/'.$module.'.php';
$db=db();
if ($db->query('SHOW unix_socket_directories')->fetchColumn()!==getenv('PGHOST')) exit(1);
$args=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$channel=$args['channel'];
$results=[];
foreach ($args['updates'] as $body) {
    $event=pickupBotEvent($channel,$body);
    if (!$event) throw new RuntimeException('Invalid fixture');
    $external=$event['external'];
    $key=acceptPickupBotEvent($db,$channel,$event);
    $mode=$args['mode']??'normal';
    $reply=query($db,'SELECT reply FROM pickup_bot_updates WHERE channel=? AND event_key=?',[$channel,$key])->fetchColumn();
    $calls=0;
    $receipt=query($db,'SELECT request_id FROM pickup_bot_receipts WHERE channel=? AND event_key=?',[$channel,$key])->fetchColumn();
    if ($receipt&&$mode==='stalled') {
        query($db,"UPDATE pickup_bot_receipts SET state='sending',attempt=1,changed_at=now()-interval '11 minutes' WHERE request_id=?",[$receipt]);
        query($db,"UPDATE pickup_bot_updates SET reply_state='sending',claimed_at=now()-interval '11 minutes' WHERE channel=? AND event_key=?",[$channel,$key]);
    }
    if ($receipt&&$mode==='old')
        query($db,'UPDATE pickup_bot_updates SET reply_context=NULL WHERE channel=? AND event_key=?',[$channel,$key]);
    if ($mode!=='skip'||!$receipt)
        deliverPickupReply($db,$channel,$external,$key,static function(string $text) use (&$calls,$db,$mode,$receipt): string {
            if ($db->inTransaction()) exit(3);
            $calls++;
            if (!$receipt) return 'sent';
            return match ($mode) {
                'offline'=>'connect','retry'=>$calls===1?'connect':'sent','unknown'=>'uncertain',
                'disabled'=>'disabled','error'=>throw new RuntimeException('simulated'),default=>'sent',
            };
        });
    $results[]=['reply'=>$reply,'calls'=>$calls,'receipt'=>$receipt];
}
echo json_encode($results,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
