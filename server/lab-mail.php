<?php
declare(strict_types=1);

function labMailStatus(PDO $db,string $lab): ?array {
    return query($db,'SELECT address,provider,connection_id,problem,checked_at,test_state,tested_at
        FROM purchase_mailboxes WHERE lab_id=?',[$lab])->fetch()?:null;
}

function mailKey(): string {
    $path=__DIR__.'/private/lab-mail.key';
    $key=is_file($path)?file_get_contents($path):false;
    requireValue(is_string($key)&&strlen($key)===32,'Почта временно недоступна. Обратитесь в поддержку.',503);
    return $key;
}

function sealMailAccount(#[SensitiveParameter] array $account): string {
    $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $context=implode('|',[$account['lab'],$account['provider'],$account['address']]);
    return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($account['password'],$context,$nonce,mailKey()));
}

function mailAccount(#[SensitiveParameter] array $row): array {
    $bytes=base64_decode($row['secret'],true);
    $n=SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    $context=implode('|',[$row['lab_id'],$row['provider'],$row['address']]);
    $pass=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes,$n),$context,substr($bytes,0,$n),mailKey());
    requireValue(is_string($pass),'Подключите почту заново.',409);
    return ['lab'=>$row['lab_id'],'provider'=>$row['provider'],'address'=>$row['address'],'password'=>$pass];
}

// No credentials in process arguments, settings responses, shell or logs.
function runMailbox(string $operation,#[SensitiveParameter] array $account,array $extra=[]): array {
    $payload=json_encode(['operation'=>$operation,'account'=>$account]+$extra,JSON_THROW_ON_ERROR);
    $pipes=[];
    $proc=proc_open(['/usr/bin/timeout','28','/usr/bin/python3','-I','-B',__DIR__.'/lab_mail.py'],
        [['pipe','r'],['pipe','w'],['file','/dev/null','a']],$pipes,__DIR__,['PATH'=>'/usr/bin:/bin','LC_ALL'=>'C.UTF-8']);
    if (!$proc) return ['status'=>'failed'];
    $written=0;
    while ($written<strlen($payload)) {
        $n=fwrite($pipes[0],substr($payload,$written));
        if (!$n) break;
        $written+=$n;
    }
    fclose($pipes[0]);
    $out=stream_get_contents($pipes[1],4096);
    fclose($pipes[1]);
    $ok=proc_close($proc)===0;
    $result=json_decode($out?:'',true);
    return $ok&&isset($result['status'])?$result:['status'=>'unknown'];
}

function labSend(#[SensitiveParameter] array $row,array $message): string {
    if (!filter_var($message['recipient'],FILTER_VALIDATE_EMAIL)) return 'failed';
    return runMailbox('send',mailAccount($row),['message'=>array_intersect_key($message,
        array_flip(['id','recipient','subject','body']))])['status'];
}

function changeLabMail(PDO $db,array $user,string $action,#[SensitiveParameter] array $data): ?array {
    owner($user);
    $lab=$user['lab_id'];
    if ($action!=='lab-mail-disconnect') requireSubscriptionWrite($db,$user,$action,[]);
    rateLimit($db,'lab-mail-'.$user['id'],12);
    if ($action==='lab-mail-test') {
        $test=id($_SERVER['HTTP_X_REQUEST_ID']??'');
        $connection=id($data['connection_id']??null);
        $box=query($db,"UPDATE purchase_mailboxes SET test_id=?,tested_at=clock_timestamp(),test_state='sending'
            WHERE lab_id=? AND connection_id=? AND test_id IS DISTINCT FROM ?::uuid
            AND (tested_at IS NULL OR tested_at<now()-interval '1 minute') RETURNING *",[$test,$lab,$connection,$test])->fetch();
        requireValue((bool)$box,'Обновите настройки. Новая проверка доступна через минуту.',409);
        $status=labSend($box,['id'=>'dental-test-'.$test,'recipient'=>$box['address'],'subject'=>'Dental · Проверка почты лаборатории',
            'body'=>'Проверочное письмо Dental. Почта лаборатории подключена для запросов поставщикам. Отвечать не нужно.']);
        query($db,"UPDATE purchase_mailboxes SET test_state=? WHERE lab_id=? AND connection_id=? AND test_id=? AND test_state='sending'",
            [$status==='ok'?'sent':$status,$lab,$connection,$test]);
        return labMailStatus($db,$lab);
    }
    if ($action==='lab-mail-connect') {
        $provider=text($data,'provider','Почтовый сервис',24,true);
        $address=text($data,'address','Адрес почты',254,true);
        $password=$data['password']??null;
        requireValue(in_array($provider,['netangels','yandex','mailru','gmail'],true),'Выберите почтовый сервис.');
        requireValue(filter_var($address,FILTER_VALIDATE_EMAIL)!==false,'Проверьте адрес почты.');
        requireValue(is_string($password)&&strlen($password)>0&&strlen($password)<=512&&!preg_match('/[\x00\r\n]/',$password),'Укажите пароль для почты.');
        $account=compact('lab','provider','address','password');
        $secret=sealMailAccount($account);
        $probe=runMailbox('probe',$account);
        requireValue($probe['status']==='ok'&&isset($probe['uid'],$probe['version']),
            'Не удалось подключиться. Проверьте адрес, почтовый сервис, пароль приложения и доступ по IMAP и SMTP.',409);
    }
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab]);
        $old=query($db,"SELECT connection_id,test_state='sending' AND tested_at>now()-interval '1 minute' AS testing
            FROM purchase_mailboxes WHERE lab_id=? FOR UPDATE",[$lab])->fetch();
        requireValue(($old['connection_id']??'')===($data['connection_id']??''),'Настройки изменились. Обновите страницу.',409);
        requireValue(empty($old['testing'])&&!query($db,"SELECT 1 FROM purchase_mail WHERE lab_id=? AND state IN ('sending','queued') LIMIT 1",[$lab])->fetchColumn(),
            'Дождитесь отправки писем или проверьте состояние отправки в закупках.',409);
        if ($action==='lab-mail-disconnect') {
            query($db,'DELETE FROM purchase_mailboxes WHERE lab_id=?',[$lab]);
        } else {
            query($db,"INSERT INTO purchase_mailboxes(lab_id,address,provider,secret,uid_validity,last_uid) VALUES (?,?,?,?,?,?)
                ON CONFLICT(lab_id) DO UPDATE SET address=excluded.address,provider=excluded.provider,secret=excluded.secret,
                connection_id=excluded.connection_id,uid_validity=excluded.uid_validity,last_uid=excluded.last_uid,
                test_id=NULL,tested_at=NULL,test_state='',checked_at=now(),problem=''",
                [$lab,$address,$provider,$secret,$probe['version'],$probe['uid']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return labMailStatus($db,$lab);
}

function checkLabReplies(PDO $db,#[SensitiveParameter] array $box): void {
    $lab=$box['lab_id'];
    $requested=query($db,"SELECT id,lower(recipient) FROM purchase_mail WHERE lab_id=? AND state IN ('submitted','sending')
        AND created_at>=now()-interval '180 days' ORDER BY created_at DESC LIMIT 3000",[$lab])->fetchAll(PDO::FETCH_KEY_PAIR);
    $cursor=['connection'=>$box['connection_id'],'uid'=>$box['last_uid'],'version'=>$box['uid_validity'],
        'test'=>$box['test_id'],'requested'=>(object)$requested];
    $result=runMailbox('poll',mailAccount($box),['cursor'=>$cursor]);
    if ($result['status']!=='ok') throw new RuntimeException('IMAP unavailable');
    query($db,"UPDATE purchase_mailboxes SET last_uid=?,uid_validity=?,checked_at=now(),problem='',
        test_state=CASE WHEN test_id=? AND ?::boolean THEN 'received' ELSE test_state END
        WHERE lab_id=? AND connection_id=? AND last_uid=? AND uid_validity=? AND test_id IS NOT DISTINCT FROM ?::uuid",
        [$result['uid'],$result['version'],$box['test_id'],$result['received']?'true':'false',
         $lab,$box['connection_id'],$box['last_uid'],$box['uid_validity'],$box['test_id']]);
}
