<?php
declare(strict_types=1);

const SUPPORT_READ_ACTIONS=['support-tickets','support-ticket','support-photo'];
const SUPPORT_WRITE_ACTIONS=['support-create','support-reply','support-status'];

function requireSupportOperator(PDO $db,array $user): void {
    requireValue((bool)query($db,'SELECT 1 FROM support_operators WHERE user_id=? AND revoked_at IS NULL',
        [$user['id']])->fetchColumn(),'Раздел доступен операторам поддержки.',403);
}

function platformSupport(PDO $db,array $user,array $data): bool {
    $desk=($data['desk']??'')==='1';
    if ($desk) requireSupportOperator($db,$user);
    return $desk;
}

function supportAudit(PDO $db,string $operator,string $action,?string $ticket=null): void {
    query($db,'INSERT INTO support_audit(operator_id,ticket_id,action) VALUES (?,?,?)',[$operator,$ticket,$action]);
}

function supportTicket(PDO $db,array $user,mixed $id,bool $desk,bool $lock=false): array {
    $scope=[id($id)];
    $where='';
    if (!$desk) {
        $where=' AND t.lab_id=? AND t.requester_id=?';
        array_push($scope,$user['lab_id'],$user['id']);
    }
    $suffix=$lock?' FOR UPDATE OF t':'';
    $ticket=query($db,"SELECT t.*,u.name AS requester FROM support_tickets t JOIN users u ON u.id=t.requester_id
        WHERE t.id=? $where $suffix",$scope)->fetch();
    requireValue((bool)$ticket,'Обращение не найдено.',404);
    return $ticket;
}

function readSupport(PDO $db,array $user,string $action,array $params): array {
    $desk=platformSupport($db,$user,$params);
    if ($action==='support-tickets') {
        $state=text($params,'state','Статус',16);
        $term=text($params,'q','Поиск',160);
        requireValue(in_array($state,['','open','answered','closed'],true),'Выберите статус.');
        $page=min(10000,max(1,(int)($params['page']??1)));
        $scope=[$state,$state,$term];
        $filter='';
        if ($desk) supportAudit($db,$user['id'],'queue');
        else {
            $filter=' AND t.lab_id=? AND t.requester_id=?';
            array_push($scope,$user['lab_id'],$user['id']);
        }
        $rows=query($db,"SELECT t.id,t.subject,t.state,t.updated_at,u.name AS requester FROM support_tickets t
            JOIN users u ON u.id=t.requester_id WHERE (?='' OR t.state=?) AND strpos(lower(t.subject),lower(?))>0 $filter
            ORDER BY t.updated_at DESC,t.id LIMIT 26 OFFSET ".(($page-1)*25),$scope)->fetchAll();
        return ['rows'=>array_slice($rows,0,25),'more'=>count($rows)>25];
    }
    if ($action==='support-photo') {
        $photo=id($params['id']??null);
        $linked=query($db,'SELECT m.ticket_id FROM support_photos p JOIN support_messages m ON m.id=p.message_id
            WHERE p.id=?',[$photo])->fetchColumn();
        requireValue(is_string($linked),'Фото не найдено.',404);
        supportTicket($db,$user,$linked,$desk);
        if ($desk) supportAudit($db,$user['id'],'photo',$linked);
        $encoded=query($db,'SELECT jpeg_base64 FROM support_photos WHERE id=?',[$photo])->fetchColumn();
        requireValue(is_string($encoded),'Фото не найдено.',404);
        streamPrivatePhoto($encoded,'dental-support.jpg');
    }
    $ticket=supportTicket($db,$user,$params['id']??null,$desk);
    if ($desk) supportAudit($db,$user['id'],'read',$ticket['id']);
    $cursor=$params['before']??'';
    requireValue(is_string($cursor)&&($cursor===''||preg_match('/^[1-9][0-9]{0,17}$/D',$cursor)===1),'Неверная страница.',400);
    if (!$desk&&$cursor==='') query($db,"UPDATE notifications SET read_at=now()
        WHERE lab_id=? AND user_id=? AND target='support' AND reference_id=? AND read_at IS NULL",
        [$user['lab_id'],$user['id'],$ticket['id']]);
    $scope=[$ticket['id']];
    $filter='';
    if ($cursor!=='') {
        $filter='AND m.id<?';
        $scope[]=$cursor;
    }
    $messages=query($db,"SELECT m.id::text,m.body,m.side,m.created_at,
        CASE WHEN m.side='operator' THEN 'Поддержка' ELSE u.name END AS author,
        COALESCE((SELECT json_agg(p.id ORDER BY p.position) FROM support_photos p WHERE p.message_id=m.id),'[]'::json) AS photos
        FROM support_messages m JOIN users u ON u.id=m.author_id
        WHERE m.ticket_id=? $filter ORDER BY m.id DESC LIMIT 51",$scope)->fetchAll();
    $firstPage=array_slice($messages,0,50);
    $before=count($messages)>50?$firstPage[49]['id']:null;
    unset($ticket['lab_id'],$ticket['requester_id']);
    return ['ticket'=>$ticket,'messages'=>decodeChatPhotos(array_reverse($firstPage)),'before'=>$before];
}

function writeSupport(PDO $db,array $user,string $action,array $data): array {
    $desk=platformSupport($db,$user,$data);
    if ($action==='support-create') {
        requireValue(!$desk,'Создайте обращение в разделе «Поддержка».',403);
        [$body,$photos]=chatMessageContent($data);
        $ticket=query($db,'INSERT INTO support_tickets(lab_id,requester_id,subject) VALUES (?,?,?) RETURNING id',
            [$user['lab_id'],$user['id'],text($data,'subject','Тема обращения',160,true)])->fetchColumn();
        addSupportMessage($db,$ticket,$user['id'],false,$body,$photos);
        return ['id'=>$ticket];
    }
    $ticket=supportTicket($db,$user,$data['id']??null,$desk,true);
    $id=$ticket['id'];
    if ($action==='support-status') {
        $status=text($data,'state','Статус',16,true);
        $next=$ticket['state']==='closed'?'open':'closed';
        requireValue($status===$next,'Статус обращения уже изменился.',409);
        $updated=query($db,'UPDATE support_tickets SET state=?,updated_at=now() WHERE id=? RETURNING updated_at',[$next,$id])->fetchColumn();
        if ($desk) {
            supportAudit($db,$user['id'],$next==='closed'?'close':'reopen',$id);
            notify($db,$ticket['lab_id'],'support_status','support-status:'.$id.':'.$updated,'support',$id,'account',$ticket['requester_id']);
        }
    } else {
        requireValue($ticket['state']!=='closed','Чтобы ответить, откройте обращение снова.',409);
        [$body,$photos]=chatMessageContent($data);
        $message=addSupportMessage($db,$id,$user['id'],$desk,$body,$photos);
        query($db,'UPDATE support_tickets SET state=?,updated_at=now() WHERE id=?',[$desk?'answered':'open',$id]);
        if ($desk) {
            supportAudit($db,$user['id'],'reply',$id);
            notify($db,$ticket['lab_id'],'support_reply','support-reply:'.$message,'support',$id,'account',$ticket['requester_id']);
        }
    }
    return ['id'=>$id];
}

function addSupportMessage(PDO $db,string $ticket,string $author,bool $desk,string $body,array $photos): string {
    $message=query($db,'INSERT INTO support_messages(ticket_id,author_id,side,body) VALUES (?,?,?,?) RETURNING id',
        [$ticket,$author,$desk?'operator':'requester',$body])->fetchColumn();
    foreach($photos as $position=>$photo) {
        query($db,'INSERT INTO support_photos(message_id,position,jpeg_base64) VALUES (?,?,?)',[$message,$position,$photo]);
    }
    return (string)$message;
}

function setSupportAccess(PDO $db,string $email,bool $enable): void {
    $user=query($db,'SELECT id FROM users WHERE lower(email)=lower(?)',[$email])->fetchColumn();
    requireValue(is_string($user),'Аккаунт не найден.',404);
    $db->beginTransaction();
    try {
        if ($enable) {
            $changed=query($db,'INSERT INTO support_operators(user_id) VALUES (?) ON CONFLICT(user_id) DO UPDATE
                SET revoked_at=NULL,granted_at=now() WHERE support_operators.revoked_at IS NOT NULL RETURNING user_id',[$user])->fetchColumn();
        } else {
            $changed=query($db,'UPDATE support_operators SET revoked_at=now() WHERE user_id=? AND revoked_at IS NULL RETURNING user_id',
                [$user])->fetchColumn();
        }
        if ($changed) supportAudit($db,$user,$enable?'grant':'revoke');
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
}
