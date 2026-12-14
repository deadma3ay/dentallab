<?php
declare(strict_types=1);

// Use the same private blob storage and quota as office drafts. A clinic
// batch has no editable body or read route. Only its author can consume it.
function clinicScanScope(array $user): array {
    requireValue($user['role']==='clinic'&&!empty($user['clinic_id']),'Доступно только в кабинете клиники.',403);
    return [$user['lab_id'],$user['id']];
}

function clinicScanRecipient(PDO $db,array $user,array $data): array {
    $clinic=$user['clinic_id'];
    requireValue(($data['clinic']??$clinic)===$clinic,'Клиника изменилась. Выберите сканы заново.',403);
    if ($assigned=$user['clinic_doctor_id']??null) {
        requireValue(($data['doctor_id']??'')===''||$data['doctor_id']===$assigned,'Заказ можно создать только для себя.',403);
        $data['doctor_id']=$assigned;
    }
    [$doctor,$name]=orderDoctor($db,$user['lab_id'],$clinic,$data);
    $branch=selectClinicBranch($db,$user['lab_id'],$clinic,$data['branch']??null);
    return [$clinic,$assigned,$doctor,$doctor?null:$name,$branch['id']??null];
}

function prepareClinicScans(PDO $db,array $user,array $data): array {
    $scope=clinicScanScope($user);
    $keys=array_map('id',draftList($data['scan_keys']??null,20));
    requireValue($keys&&count(array_unique($keys))===count($keys),'Выберите от 1 до 20 разных сканов.');
    $recipient=clinicScanRecipient($db,$user,$data);
    expireClinicScans($db,$scope[0]);
    $count=query($db,"SELECT count(*) FROM office_drafts WHERE lab_id=? AND author_id=?
        AND body->>'clinic_batch'='true'",$scope)->fetchColumn();
    requireValue((int)$count<20,'Завершите отправку открытых заявок со сканами.',409);
    $body=['clinic_batch'=>true,'clinic'=>$user['clinic_id'],'recipient'=>$recipient,
        'scan_keys'=>$keys,'file_count'=>count($keys),'source'=>'digital'];
    return query($db,'INSERT INTO office_drafts(lab_id,author_id,body) VALUES (?,?,?)
        RETURNING draft_id,revision',[...$scope,json_encode($body,JSON_THROW_ON_ERROR)])->fetch();
}

function clinicScanBatch(PDO $db,array $user,array $params,bool $lock): array {
    $scope=[...clinicScanScope($user),id($params['draft_id']??null)];
    $json=query($db,"SELECT body FROM office_drafts WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=?
        AND body->>'clinic_batch'='true' AND updated_at>now()-interval '24 hours'".($lock?' FOR UPDATE':''),
        [...$scope,id($params['revision']??null)])->fetchColumn();
    requireValue((bool)$json,'Срок загрузки истёк или комплект уже отправлен. Проверьте список заказов.',404);
    $body=json_decode($json,true,12,JSON_THROW_ON_ERROR);
    requireValue($body['clinic']===$user['clinic_id']&&$body['recipient'][1]===($user['clinic_doctor_id']??null),
        'Изменился кабинет клиники. Выберите сканы заново.',403);
    return [$scope,$body];
}

function clearClinicScans(PDO $db,array $user,array $params): array {
    $scope=clinicScanScope($user);
    query($db,"DELETE FROM office_drafts WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=?
        AND body->>'clinic_batch'='true' AND (body->>'clinic')::uuid=?",
        [...$scope,id($params['draft_id']??null),id($params['revision']??null),$user['clinic_id']]);
    return ['cleared'=>true];
}

function registerClinicOrder(PDO $db,array $user,array $data,array &$written): array {
    $batch=$data['clinic_scans'];
    requireValue(is_array($batch)&&($data['source']??null)==='digital'&&($data['pickup']??'')===''
        &&!array_intersect(['draft_id','draft_revision','office_scans','office_samples','collection'],array_keys($data)),
        'Сканы можно приложить только к цифровой заявке клиники.',409);
    [$scope,$body]=clinicScanBatch($db,$user,$batch,true);
    requireValue($body['recipient']===clinicScanRecipient($db,$user,$data),
        'Врач или филиал изменился. Проверьте сканы перед отправкой.',409);
    $scans=selectedDraftScans($db,$scope,$body,$batch['ids']??null);
    $order=createOrder($db,$user,$data);
    $order['scan_count']=attachOfficeScans($db,$user,$order['id'],$scans,$written);
    clearClinicScans($db,$user,$batch);
    return $order;
}
