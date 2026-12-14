<?php
declare(strict_types=1);
require_once __DIR__.'/scan-assignment.php';

// One receipt per complete set. Never request a URL, guess work from a mesh
// or mark a version suitable for production during reception.
function scanManifest(mixed $raw): array {
    requireValue(is_array($raw)&&array_is_list($raw)&&count($raw)<=20,'Выберите до 20 разных файлов.');
    foreach ($raw as $sha) requireValue(is_string($sha)&&preg_match('/^[a-f0-9]{64}$/D',$sha),'Проверьте состав комплекта.');
    sort($raw,SORT_STRING);
    requireValue(count(array_unique($raw))===count($raw),'В комплекте два одинаковых файла.');
    return $raw;
}

function scanLink(array $data): string {
    $url=text($data,'source_url','Ссылка',2048);
    if ($url!=='') requireValue(filter_var($url,FILTER_VALIDATE_URL)&&parse_url($url,PHP_URL_SCHEME)==='https'
        &&parse_url($url,PHP_URL_USER)===null&&!str_contains($url,'\\'),'Нужна полная ссылка HTTPS без логина и пароля.');
    return $url;
}

// Read-only suggestions. Never resolve a person from login addresses or
// suggest a recipient from an unverified, still open scan receipt.
function scanSenderMatches(PDO $db,array $user,array $data): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    $term=text($data,'sender','Отправитель',160,true);
    if (preg_match('/<([^<>\s]+@[^<>\s]+)>$/uD',$term,$m)) $term=$m[1];
    if (mb_strlen($term)<3) return ['rows'=>[],'more'=>false];
    $phone=preg_match('/^\+?[\d ()\h.-]+$/uD',$term)?clinicPhoneKey($term):'';
    $email=filter_var($term,FILTER_VALIDATE_EMAIL)?mb_strtolower($term):'';
    $name=$email===''&&$phone===''&&preg_match('/\p{L}/u',$term)?mb_strtolower($term):'';
    if ($name===''&&$email===''&&(strlen($phone)<10||strlen($phone)>15)) return ['rows'=>[],'more'=>false];
    $sql=<<<'SQL'
        WITH input AS (SELECT ?::uuid AS lab,?::text AS phone,?::text AS email,?::text AS name),
        candidates AS (
            SELECT c.id AS clinic_id,NULL::uuid AS branch_id,NULL::uuid AS doctor_id,1 AS priority
            FROM clinics c JOIN input i ON i.lab=c.lab_id
            WHERE (i.email<>'' AND dental_fold(c.email)=i.email)
                OR (i.phone<>'' AND regexp_replace(regexp_replace(c.phone,'[^0-9]','','g'),'^[78]([0-9]{10})$','\1')=i.phone)
                OR (i.name<>'' AND i.name IN (dental_fold(c.name),dental_fold(c.legal_name)))
            UNION ALL
            SELECT b.clinic_id,b.id,NULL,2
            FROM clinic_branches b JOIN input i ON i.lab=b.lab_id
            WHERE b.active AND i.phone<>''
                AND regexp_replace(regexp_replace(b.phone,'[^0-9]','','g'),'^[78]([0-9]{10})$','\1')=i.phone
            UNION ALL
            SELECT d.clinic_id,NULL,d.id,3
            FROM clinic_doctors d JOIN input i ON i.lab=d.lab_id
            WHERE d.active AND i.name<>'' AND dental_fold(d.name)=i.name
            UNION ALL
            SELECT m.clinic_id,m.branch_id,o.doctor_id,4
            FROM scan_messages m JOIN input i ON i.lab=m.lab_id
            JOIN orders o ON o.lab_id=m.lab_id AND o.clinic_id=m.clinic_id AND o.id=m.order_id
            WHERE (i.email<>'' AND dental_fold(regexp_replace(m.sender,'^.*<([^<> ]+)>$','\1'))=i.email)
                OR (i.phone<>'' AND m.sender ~ '^[+0-9 ().-]+$'
                   AND regexp_replace(regexp_replace(m.sender,'[^0-9]','','g'),'^[78]([0-9]{10})$','\1')=i.phone)
        ), matches AS (
            SELECT clinic_id,branch_id,doctor_id,min(priority) AS priority FROM candidates GROUP BY clinic_id,branch_id,doctor_id
        )
        SELECT m.*,c.name AS clinic_name,c.inn,b.name AS branch_name,b.address,d.name AS doctor_name,d.specialty
        FROM matches m CROSS JOIN input i JOIN clinics c ON c.lab_id=i.lab AND c.id=m.clinic_id
        LEFT JOIN clinic_branches b ON b.lab_id=c.lab_id AND b.clinic_id=c.id AND b.id=m.branch_id AND b.active
        LEFT JOIN clinic_doctors d ON d.lab_id=c.lab_id AND d.clinic_id=c.id AND d.id=m.doctor_id AND d.active
        WHERE (m.branch_id IS NULL OR b.id IS NOT NULL) AND (m.doctor_id IS NULL OR d.id IS NOT NULL)
        ORDER BY m.priority,c.name,b.name,d.name,m.clinic_id,m.branch_id,m.doctor_id LIMIT 7
        SQL;
    $rows=query($db,$sql,[$user['lab_id'],$phone,$email,$name])->fetchAll();
    return ['rows'=>array_slice($rows,0,6),'more'=>count($rows)>6];
}

function scanSenderScope(PDO $db,array $user,array $data): array {
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $branch=empty($data['branch'])?null:id($data['branch']);
    $doctor=empty($data['doctor'])?null:id($data['doctor']);
    $sites=query($db,'SELECT id FROM clinic_branches WHERE lab_id=? AND clinic_id=? AND active',$scope)->fetchAll(PDO::FETCH_COLUMN);
    requireValue($branch?in_array($branch,$sites,true):!$sites,'Проверьте филиал отправителя.');
    if ($doctor) requireValue((bool)query($db,'SELECT 1 FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=? AND active',
        [...$scope,$doctor])->fetchColumn(),'Проверьте врача клиники.');
    return [...$scope,$branch,$doctor];
}

function scanFiles(PDO $db,string $lab,string $message): array {
    return query($db,'SELECT v.id,v.sha256,v.bytes,v.version,s.title,s.format FROM cad_series s
        JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id AND v.version=1
        WHERE s.lab_id=? AND s.incoming_id=? ORDER BY s.title,s.format',[$lab,$message])->fetchAll();
}

function scanReceipt(PDO $db,string $lab,mixed $id): array {
    $row=query($db,'SELECT m.*,c.name AS clinic_name,b.name AS branch_name,d.name AS doctor_name,o.number AS order_number
        FROM scan_messages m JOIN clinics c ON c.lab_id=m.lab_id AND c.id=m.clinic_id
        LEFT JOIN clinic_branches b ON b.lab_id=m.lab_id AND b.clinic_id=c.id AND b.id=m.branch_id
        LEFT JOIN clinic_doctors d ON d.lab_id=m.lab_id AND d.clinic_id=c.id AND d.id=m.doctor_id
        LEFT JOIN orders o ON o.lab_id=m.lab_id AND o.id=m.order_id WHERE m.lab_id=? AND m.id=?',[$lab,id($id)])->fetch();
    requireValue((bool)$row,'Комплект не найден.',404);
    $row['manifest']=json_decode($row['manifest'],true,8,JSON_THROW_ON_ERROR);
    $row['viewer']=(bool)query($db,'SELECT viewer_enabled FROM labs WHERE id=?',[$lab])->fetchColumn();
    $row['files']=scanFiles($db,$lab,$row['id']);
    $row['complete']=!!$row['manifest']&&scanManifest(array_column($row['files'],'sha256'))===$row['manifest'];
    $row['ready']=$row['complete']&&$row['assignment']!==''&&!$row['expired']&&!$row['order_id'];
    unset($row['fingerprint'],$row['author_id'],$row['accepted_by'],$row['lab_id']);
    return $row;
}

function incomingScans(PDO $db,array $user,array $params): array {
    $lab=$user['lab_id'];
    if (isset($params['id'])) {
        $row=scanReceipt($db,$lab,$params['id']);
        if ($row['ready']) {
            $row['proposal']=scanAssignment($db,$lab,$row['assignment']);
            $row['proposal_version']=hash('sha256',json_encode($row['proposal'],JSON_THROW_ON_ERROR));
        }
        return $row;
    }
    $page=filter_var($params['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
    requireValue($page!==false,'Проверьте номер страницы.');
    $offset=($page-1)*25;
    $rows=query($db,"SELECT m.id,m.channel,m.sender,m.created_at,m.expired,m.order_id,o.number AS order_number,
        m.clinic_id,m.branch_id,m.doctor_id,d.name AS doctor_name,
        m.assignment<>'' AS assigned,jsonb_array_length(m.manifest) AS expected,c.name AS clinic_name,b.name AS branch_name,
        (SELECT count(*) FROM cad_series s WHERE s.lab_id=m.lab_id AND s.incoming_id=m.id AND s.current_version>0) AS received
        FROM scan_messages m JOIN clinics c ON c.lab_id=m.lab_id AND c.id=m.clinic_id
        LEFT JOIN clinic_branches b ON b.lab_id=m.lab_id AND b.id=m.branch_id
        LEFT JOIN clinic_doctors d ON d.lab_id=m.lab_id AND d.clinic_id=m.clinic_id AND d.id=m.doctor_id
        LEFT JOIN orders o ON o.lab_id=m.lab_id AND o.id=m.order_id
        WHERE m.lab_id=? ORDER BY m.order_id IS NOT NULL,m.created_at DESC,m.id LIMIT 26 OFFSET $offset",[$lab])->fetchAll();
    return ['rows'=>array_slice($rows,0,25),'more'=>count($rows)>25,'page'=>$page,'open'=>openScanCount($db,$lab)];
}

function openScanCount(PDO $db,string $lab): int {
    return (int)query($db,'SELECT count(*) FROM scan_messages WHERE lab_id=? AND order_id IS NULL',[$lab])->fetchColumn();
}

function registerIncomingScan(PDO $db,array $user,array $data): array {
    [$lab,$clinic,$branch,$doctor]=$scope=scanSenderScope($db,$user,$data);
    $sender=text($data,'sender','Отправитель',160,true);
    $channel=$data['channel']??null;
    requireValue(in_array($channel,['manual','mail','whatsapp'],true),'Выберите канал.');
    $assignment=text($data,'assignment','Задание врача',2000);
    $url=scanLink($data);
    $files=scanManifest($data['manifest']??[]);
    requireValue($url!==''||$files,'Приложите исходники или укажите ссылку.');
    $source=text($data,'message_id','Идентификатор сообщения',512);
    $key=$source!==''?hash('sha256','id:'.$source):null;
    $fingerprint=$files?hash('sha256',implode('',$files)):null;
    // The same link can be forwarded through another channel. Keep aliases
    // when an expired link is replaced or a second message is recognised.
    $keys=[];
    if ($key) $keys[]=[$channel,$key];
    if ($url!=='') $keys[]=['link',hash('sha256',$url)];
    $matches=[];
    foreach ($keys as [$kind,$value]) {
        $match=scanKeyOwner($db,$lab,$kind,$value);
        if ($match) $matches[]=$match;
    }
    if ($fingerprint) {
        $other=query($db,'SELECT id FROM scan_messages WHERE lab_id=? AND fingerprint=?',[$lab,$fingerprint])->fetchColumn();
        if ($other) $matches[]=$other;
    }
    requireValue(count(array_unique($matches))<=1,'Ссылка и файлы относятся к разным сообщениям. Проверьте комплект.',409);
    if ($matches) {
        $id=$matches[0];
        $row=scanReceipt($db,$lab,$id);
        requireValue($row['clinic_id']===$clinic&&$row['branch_id']===$branch&&(!$doctor||!$row['doctor_id']||$doctor===$row['doctor_id']),
            'Комплект уже зарегистрирован для другого получателя. Проверьте принадлежность.',409);
        requireValue(!$files||!$row['manifest']||$files===$row['manifest'],
            'Под таким идентификатором есть другой комплект. Проверьте исходники.',409);
    } else {
        $id=query($db,'INSERT INTO scan_messages(lab_id,clinic_id,branch_id,doctor_id,channel,sender,assignment,source_url,manifest,fingerprint,author_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$channel,$sender,$assignment,$url,json_encode($files),$fingerprint,$user['id']])->fetchColumn();
    }
    foreach ($keys as [$kind,$value]) bindScanKey($db,$lab,$id,$kind,$value);
    return ['id'=>$id,'duplicate'=>!!$matches,'order_id'=>$row['order_id']??null];
}

function scanKeyOwner(PDO $db,string $lab,string $channel,string $key): string|false {
    return query($db,'SELECT message_id FROM scan_message_keys WHERE lab_id=? AND channel=? AND source_key=?',
        [$lab,$channel,$key])->fetchColumn();
}

function bindScanKey(PDO $db,string $lab,string $id,string $channel,string $key): void {
    query($db,'INSERT INTO scan_message_keys(lab_id,message_id,channel,source_key) VALUES (?,?,?,?) ON CONFLICT DO NOTHING',
        [$lab,$id,$channel,$key]);
    requireValue(scanKeyOwner($db,$lab,$channel,$key)===$id,'Ссылка уже занята другим комплектом.',409);
}

function checkScanRevision(array $row,mixed $revision): void {
    requireValue(!$row['order_id'],'Комплект уже принят. Откройте наряд из входящих.',409);
    requireValue($row['revision']===$revision,'Комплект изменился. Откройте его заново и проверьте данные.',409);
}

function updateIncomingScan(PDO $db,array $user,array $data): array {
    $lab=$user['lab_id'];
    $row=scanReceipt($db,$lab,$data['id']??null);
    checkScanRevision($row,$data['revision']??null);
    $assignment=isset($data['assignment'])?text($data,'assignment','Задание врача',2000):$row['assignment'];
    $url=isset($data['source_url'])?scanLink($data):$row['source_url'];
    $expired=$data['expired']??$row['expired'];
    requireValue(is_bool($expired)&&(!$expired||($url!==''&&!$row['complete'])),'Проверьте статус ссылки.');
    requireValue(!$row['expired']||$expired||($url!==''&&$url!==$row['source_url']),'Укажите новую ссылку.');
    $files=isset($data['manifest'])?scanManifest($data['manifest']):$row['manifest'];
    requireValue($files||$url!=='','Приложите исходники или укажите ссылку.');
    if ($url!=='') bindScanKey($db,$lab,$row['id'],'link',hash('sha256',$url));
    if ($files!==$row['manifest']) {
        requireValue(!$expired&&!$row['complete']&&$files&&!array_diff(array_column($row['files'],'sha256'),$files),
            'Уже полученные файлы должны остаться в комплекте.',409);
        requireValue(!query($db,'SELECT 1 FROM scan_messages WHERE lab_id=? AND fingerprint=? AND id<>?',
            [$lab,hash('sha256',implode('',$files)),$row['id']])->fetchColumn(),'Такой комплект уже есть во входящих.',409);
    }
    return query($db,'UPDATE scan_messages SET assignment=?,source_url=?,expired=?,manifest=?,fingerprint=?,revision=gen_random_uuid()
        WHERE lab_id=? AND id=? RETURNING id,revision',[$assignment,$url,$expired?'true':'false',json_encode($files),
        $files?hash('sha256',implode('',$files)):null,$lab,$row['id']])->fetch();
}

function incomingUploadState(PDO $db,array $user,array $params,string $digest): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    $row=scanReceipt($db,$user['lab_id'],$params['incoming']??null);
    requireValue(!$row['order_id']&&!$row['expired'],'Комплект уже принят или доступ по ссылке истёк.',409);
    foreach ($row['files'] as $file) if ($file['sha256']===$digest)
        return ['id'=>$file['id'],'revision'=>$row['revision'],'duplicate'=>true];
    checkScanRevision($row,$params['revision']??null);
    requireValue(in_array($digest,$row['manifest'],true),'Этого файла нет в составе комплекта.',409);
    return ['id'=>$row['id'],'duplicate'=>false];
}

function uploadIncomingScan(PDO $db,array $user,array $params,array $files): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    $lab=$user['lab_id'];
    [$path,$size,$format,$title,$digest]=cadUploadInfo($files);
    $receipt=incomingUploadState($db,$user,$params,$digest);
    if ($receipt['duplicate']) return $receipt;
    cadValidateUpload($db,$lab,$receipt['id'],$path,$format,$size);
    $stored=null;
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab]);
        account($db);
        requireSubscriptionWrite($db,$user,'journal-scan-upload',[]);
        $receipt=incomingUploadState($db,$user,$params,$digest);
        if ($receipt['duplicate']) {
            $db->commit();
            return $receipt;
        }
        $incoming=$receipt['id'];
        cadCheckCapacity($db,$lab,$incoming,$size);
        requireValue(!query($db,'SELECT 1 FROM cad_series WHERE lab_id=? AND incoming_id=? AND lower(title)=lower(?) AND format=?',
            [$lab,$incoming,$title,$format])->fetchColumn(),'Два разных файла названы одинаково. Переименуйте файл и повторите загрузку.',409);
        $series=query($db,'INSERT INTO cad_series(lab_id,incoming_id,title,format) VALUES (?,?,?,?) RETURNING *',
            [$lab,$incoming,$title,$format])->fetch();
        [$id]=cadStoreVersion($db,$user,$series,$path,$size,$digest,$stored);
        $revision=query($db,'UPDATE scan_messages SET revision=gen_random_uuid() WHERE lab_id=? AND id=? RETURNING revision',
            [$lab,$incoming])->fetchColumn();
    } catch (Throwable $failure) {
        $db->rollBack();
        if ($stored&&is_file($stored)) unlink($stored);
        throw $failure;
    }
    $db->commit();
    return ['id'=>$id,'revision'=>$revision,'duplicate'=>false];
}

function downloadIncomingScan(PDO $db,array $user,array $params): never {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    foreach (scanFiles($db,$user['lab_id'],id($params['incoming']??null)) as $file)
        if ($file['id']===($params['id']??null)) serveCadVersion($user,$file);
    requireValue(false,'Файл не найден.',404);
}

function checkScanDraft(PDO $db,array $user,array $body): array {
    $row=scanReceipt($db,$user['lab_id'],$body['incoming_id']);
    requireValue($row['ready'],'Проверьте входящий комплект и задание врача.',409);
    requireValue($body['clinic']===$row['clinic_id']&&(!$row['branch_id']||$row['branch_id']===($body['branch']??null))
        &&(!$row['doctor_id']||$row['doctor_id']===($body['doctor']??null))
        &&empty($body['pickup'])&&empty($body['project_id']),'Проверьте принадлежность комплекта и источник наряда.',409);
    return $row;
}

function acceptIncomingScan(PDO $db,array $user,array $data,array $inputs,string $order): void {
    $lab=$user['lab_id'];
    $row=checkScanDraft($db,$user,array_merge($data,['doctor'=>$data['doctor_id']??null]));
    checkScanRevision($row,$data['incoming_revision']??null);
    requireValue(($data['incoming_reviewed']??false)===true,'Подтвердите проверку скана и задания.');
    requireValue(!!array_intersect(['digital','both'],$inputs),'Укажите скан как исходник хотя бы одной работы.');
    $scope=[$lab,$row['id']];
    $linked=query($db,'UPDATE cad_series SET order_id=? WHERE lab_id=? AND incoming_id=? AND order_id IS NULL',[$order,...$scope]);
    requireValue($linked->rowCount()===count($row['files']),'Файлы комплекта изменились. Обновите страницу.',409);
    query($db,"UPDATE scan_messages SET order_id=?,accepted_at=now(),accepted_by=?,source_url='',revision=gen_random_uuid()
        WHERE lab_id=? AND id=?",[$order,$user['id'],...$scope]);
    if (count($row['files'])>1) notifyOrder($db,$user,$order,'cad_set_uploaded','cad-set-upload:'.$order);
    elseif ($row['files']) notifyOrder($db,$user,$order,'cad_uploaded','cad-upload:'.$row['files'][0]['id']);
}
