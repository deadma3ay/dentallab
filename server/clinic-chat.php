<?php
declare(strict_types=1);

function clinicChatMessageId(mixed $value): int {
    $number=(is_string($value)||is_int($value))?filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
    requireValue(is_int($number),'Неверный номер сообщения.');
    return $number;
}

function orderThread(PDO $db,array $user,array $params,bool $internal): array {
    if ($internal||$user['role']!=='clinic') manageClinic($user);
    $order=visibleOrder($db,$user,$params['id']??null);
    $scope=[$user['lab_id'],$order['id']];
    $filter='';
    if (($params['before']??'')!=='') {
        $filter=' AND m.id<?';
        $scope[]=clinicChatMessageId($params['before']);
    }
    $table=$internal?'order_lab_notes':'messages';
    $photos=$internal?'':','.chatPhotoSql(false);
    $rows=query($db,"SELECT m.id::text AS id,m.body,m.author_id,m.created_at,u.name AS author$photos
        FROM $table m JOIN users u ON u.id=m.author_id AND u.lab_id=m.lab_id
        WHERE m.lab_id=? AND m.order_id=? $filter ORDER BY m.id DESC LIMIT 51",$scope)->fetchAll();
    $page=array_slice($rows,0,50);
    return ['rows'=>$internal?$page:decodeChatPhotos($page),'older'=>count($rows)>50?$page[49]['id']:null];
}

// Called inside writeWorkspace's transaction, with the lab lock held just as for send/read.
function deleteChatEntry(PDO $db,array $user,string $action,array $data): array {
    $internal=$action==='order-note-delete';
    $general=$action==='clinic-chat-delete';
    if ($internal||$user['role']!=='clinic') manageClinic($user);
    if ($general) {
        [$lab,$parent]=clinicScope($db,$user,$data['clinic']??null);
    } else {
        $lab=$user['lab_id'];
        $parent=visibleOrder($db,$user,$data['id']??null)['id'];
    }
    $message=clinicChatMessageId($data['message_id']??null);
    $scope=[$lab,$parent,$message];
    $table=match($action) {
        'order-note-delete'=>'order_lab_notes',
        'message-delete'=>'messages',
        'clinic-chat-delete'=>'clinic_messages',
    };
    $column=$general?'clinic_id':'order_id';
    $owned="FROM $table WHERE lab_id=? AND $column=? AND id=? AND author_id=?";
    $args=[...$scope,$user['id']];
    requireValue((bool)query($db,"SELECT 1 $owned FOR UPDATE",$args)->fetchColumn(),
        $internal?'Заметка не найдена.':'Сообщение не найдено.',404);

    if ($general) {
        // A read cursor references a real row. Preserve all earlier reads, never advance it.
        $previous=query($db,'SELECT max(id) FROM clinic_messages WHERE lab_id=? AND clinic_id=? AND id<?',$scope)->fetchColumn();
        $cursor='WHERE lab_id=? AND clinic_id=? AND last_read_id=?';
        if ($previous===null) query($db,"DELETE FROM clinic_chat_reads $cursor",$scope);
        else query($db,"UPDATE clinic_chat_reads SET last_read_id=? $cursor",[$previous,...$scope]);
    }
    if (!$internal) {
        $field=chatPhotoField($general);
        query($db,"DELETE FROM chat_photos WHERE lab_id=? AND $field=?",[$lab,$message]);
        $key=($general?'clinic-message:':'message:').$message;
        query($db,'DELETE FROM notifications WHERE lab_id=? AND reference_id=? AND event_key=?',[$lab,$parent,$key]);
    }
    query($db,"DELETE $owned",$args);
    return ['ok'=>true];
}

function clinicChatThreads(PDO $db,array $user,array $params): array {
    $search=text($params,'q','Поиск клиники',100);
    $scope=[$user['lab_id'],$search];
    $filter='';
    if ($user['clinic_id']) {
        $filter=' AND c.id=?';
        $scope[]=$user['clinic_id'];
    }
    $page=min(10000,max(1,(int)($params['page']??1)));
    $base="FROM clinics c WHERE c.lab_id=? AND strpos(lower(c.name),lower(?))>0 $filter";
    return ['count'=>(int)query($db,"SELECT count(*) $base",$scope)->fetchColumn(),
        'rows'=>query($db,"SELECT c.id,c.name,CASE WHEN latest.body='' THEN 'Фото' ELSE latest.body END AS body,
            latest.created_at,latest.id::text AS message_id,
            (SELECT count(*) FROM clinic_messages m WHERE m.lab_id=c.lab_id AND m.clinic_id=c.id AND m.author_id<>?
                AND m.id>COALESCE(history.last_read_id,0)) AS unread
            FROM clinics c LEFT JOIN LATERAL (
                SELECT m.id,m.body,m.created_at FROM clinic_messages m WHERE m.lab_id=c.lab_id AND m.clinic_id=c.id
                ORDER BY m.id DESC LIMIT 1
            ) latest ON true
            LEFT JOIN clinic_chat_reads history ON history.lab_id=c.lab_id AND history.clinic_id=c.id AND history.user_id=?
            WHERE c.lab_id=? AND strpos(lower(c.name),lower(?))>0 $filter
            ORDER BY latest.id DESC NULLS LAST,c.name,c.id LIMIT 30 OFFSET ".(($page-1)*30),
            [$user['id'],$user['id'],...$scope])->fetchAll()];
}

function readClinicChat(PDO $db,array $user,array $params): array {
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $term=text($params,'q','Поиск по сообщениям',100);
    $before=($params['before']??'')!==''?clinicChatMessageId($params['before']):null;
    $filter=$before?' AND m.id<?':'';
    $bindings=[...$scope,$term];
    if ($before) $bindings[]=$before;
    $rows=query($db,"SELECT m.id::text AS id,m.body,m.created_at,u.name AS author,u.id AS author_id,
        m.order_id,o.number AS order_number,".chatPhotoSql(true)."
        FROM clinic_messages m JOIN users u ON u.lab_id=m.lab_id AND u.id=m.author_id
        LEFT JOIN orders o ON o.lab_id=m.lab_id AND o.clinic_id=m.clinic_id AND o.id=m.order_id
        WHERE m.lab_id=? AND m.clinic_id=? AND strpos(lower(m.body),lower(?))>0 $filter
        ORDER BY m.id DESC LIMIT 51",$bindings)->fetchAll();
    $more=count($rows)>50;
    if ($more) array_pop($rows);
    return ['clinic'=>query($db,'SELECT id,name FROM clinics WHERE lab_id=? AND id=?',$scope)->fetch(),
        'rows'=>decodeChatPhotos($rows),'older'=>$more?$rows[49]['id']:null,
        'unread'=>(int)query($db,'SELECT count(*) FROM clinic_messages m
            LEFT JOIN clinic_chat_reads r ON r.lab_id=m.lab_id AND r.clinic_id=m.clinic_id AND r.user_id=?
            WHERE m.lab_id=? AND m.clinic_id=? AND m.author_id<>? AND m.id>COALESCE(r.last_read_id,0)',
            [$user['id'],...$scope,$user['id']])->fetchColumn()];
}

function writeClinicChat(PDO $db,array $user,string $action,array $data): array {
    [$lab,$clinic]=clinicScope($db,$user,$data['clinic']??null);
    if ($action==='clinic-chat-read') {
        $last=clinicChatMessageId($data['message_id']??null);
        $changed=query($db,'INSERT INTO clinic_chat_reads(lab_id,clinic_id,user_id,last_read_id)
            SELECT lab_id,clinic_id,?::uuid,id FROM clinic_messages WHERE lab_id=? AND clinic_id=? AND id=?
            ON CONFLICT(lab_id,clinic_id,user_id) DO UPDATE SET last_read_id=GREATEST(clinic_chat_reads.last_read_id,excluded.last_read_id)
            RETURNING last_read_id',[$user['id'],$lab,$clinic,$last])->fetchColumn();
        requireValue($changed!==false,'Сообщение не найдено.',404);
        query($db,"UPDATE notifications n SET read_at=now() WHERE lab_id=? AND user_id=? AND reference_id=?
            AND target='clinic_chat' AND type='clinic_message' AND read_at IS NULL
            AND EXISTS(SELECT 1 FROM clinic_messages m WHERE m.lab_id=n.lab_id AND m.clinic_id=n.reference_id
                AND m.id<=? AND n.event_key='clinic-message:'||m.id)",[$lab,$user['id'],$clinic,$changed]);
        return ['ok'=>true];
    }

    $order=null;
    if (($data['order_number']??'')!=='') {
        $number=countValue($data['order_number'],999999);
        $order=query($db,'SELECT id FROM orders WHERE lab_id=? AND clinic_id=? AND number=?',[$lab,$clinic,$number])->fetchColumn();
        requireValue(is_string($order),'Заказ этой клиники не найден.',404);
    }
    [$body,$photos]=chatMessageContent($data);
    $message=query($db,'INSERT INTO clinic_messages(lab_id,clinic_id,author_id,order_id,body) VALUES (?,?,?,?,?) RETURNING id::text',
        [$lab,$clinic,$user['id'],$order,$body])->fetchColumn();
    insertChatPhotos($db,$lab,$message,$photos,true);
    notify($db,$lab,'clinic_message','clinic-message:'.$message,'clinic_chat',$clinic,
        canManageClinic($user)?'clinic':'clinic_staff',$clinic,$user['id']);
    return ['id'=>$message];
}
