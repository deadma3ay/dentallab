<?php
declare(strict_types=1);

function pickupBotConfig(): array {
    $file=__DIR__.'/private/pickup-bots.json';
    if (!is_readable($file)||!function_exists('curl_init')) return [];
    $settings=json_decode(file_get_contents($file),true);
    $enabled=[];
    foreach(PICKUP_BOT_CHANNELS as $channel) {
        $config=$settings[$channel]??null;
        if (!is_array($config)) continue;
        $username=$config['username']??null;
        $token=$config['token']??null;
        $secret=$config['webhook_secret']??null;
        if (!is_string($username)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{1,63}$/D',$username)
            ||!is_string($token)||strlen($token)>1024||!ctype_graph($token)
            ||!is_string($secret)||$secret===$token||!preg_match('/^[A-Za-z0-9_-]{32,256}$/D',$secret)) continue;
        if ($channel==='telegram'&&!preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D',$token)) continue;
        $enabled[$channel]=$config;
    }
    return $enabled;
}

function pickupBotEvent(string $channel,array $body): ?array {
    if ($channel==='telegram') {
        $message=$body['message']??[];
        $sender=$message['from']??[];
        $external=$sender['id']??null;
        if (($message['chat']['type']??null)!=='private'||($message['chat']['id']??null)!==$external) return null;
        $eventId=$body['update_id']??null;
        $value=$message['text']??null;
        if (!is_int($eventId)||$eventId<0) return null;
        $eventId=(string)$eventId;
    } elseif (($body['update_type']??null)==='bot_started') {
        $sender=$body['user']??[];
        $external=$sender['user_id']??null;
        $payload=$body['payload']??'';
        $timestamp=$body['timestamp']??null;
        if (!is_string($payload)||strlen($payload)>128||!is_int($timestamp)) return null;
        $eventId='start:'.$timestamp.':'.hash('sha256',$payload);
        $value=trim('/start '.$payload);
    } elseif (($body['update_type']??null)==='message_created') {
        $message=$body['message']??[];
        $sender=$message['sender']??[];
        $external=$sender['user_id']??null;
        if (($message['recipient']['chat_type']??null)!=='dialog') return null;
        $eventId=$message['body']['mid']??null;
        $value=$message['body']['text']??null;
    } else {
        return null;
    }
    if (!is_int($external)||$external<=0||($sender['is_bot']??false)||!is_string($eventId)||$eventId===''||strlen($eventId)>256
        ||!is_string($value)||strlen($value)>2048||str_contains($value,"\0")) return null;
    return ['external'=>(string)$external,'id'=>$eventId,'text'=>$value];
}

function pickupBotSend(string $channel,array $config,string $external,string $reply): bool {
    $headers=['Content-Type: application/json'];
    $body=['text'=>mb_substr($reply,0,3900)];
    if ($channel==='telegram') {
        $url='https://api.telegram.org/bot'.$config['token'].'/sendMessage';
        $body['chat_id']=(int)$external;
    } else {
        $url='https://platform-api2.max.ru/messages?user_id='.rawurlencode($external).'&disable_link_preview=true';
        $headers[]='Authorization: '.$config['token'];
    }
    $curl=curl_init($url);
    curl_setopt_array($curl,[CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>6,CURLOPT_CONNECTTIMEOUT=>3,
        CURLOPT_RETURNTRANSFER=>true]);
    $response=curl_exec($curl);
    if (!is_string($response)||curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) return false;
    $returned=json_decode($response,true);
    return $channel==='telegram'?($returned['ok']??false)===true:isset($returned['message']['body']['mid']);
}

function pickupBotWebhook(PDO $db,string $method,array $params,array $body): array {
    requireValue($method==='POST','Метод не поддерживается.',405);
    $channel=$params['channel']??null;
    $config=is_string($channel)?pickupBotConfig()[$channel]??null:null;
    requireValue($config!==null,'Канал не подключён.',404);
    $header=$channel==='telegram'?'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN':'HTTP_X_MAX_BOT_API_SECRET';
    requireValue(hash_equals($config['webhook_secret'],$_SERVER[$header]??''),'Неверный секрет канала.',403);
    $event=pickupBotEvent($channel,$body);
    if (!$event) return ['ok'=>true];
    $key=acceptPickupBotEvent($db,$channel,$event);
    $reply=query($db,"UPDATE pickup_bot_updates SET reply_state='sending'
        WHERE channel=? AND event_key=? AND reply_state='pending' RETURNING reply",[$channel,$key])->fetchColumn();
    if (is_string($reply)) {
        $sent=pickupBotSend($channel,$config,$event['external'],$reply);
        query($db,'UPDATE pickup_bot_updates SET reply_state=?,reply=NULL WHERE channel=? AND event_key=?',
            [$sent?'sent':'unknown',$channel,$key]);
    }
    return ['ok'=>true];
}
