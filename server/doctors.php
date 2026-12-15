<?php
declare(strict_types=1);

function clinicDoctors(PDO $db,array $user,array $params): array {
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $all=canManageClinic($user)&&($params['all']??'')==='1';
    if ($doctor=$user['clinic_doctor_id']??null) {
        return query($db,'SELECT id,name,specialty,active FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=?',
            [...$scope,$doctor])->fetchAll();
    }
    return query($db,'SELECT id,name,specialty,active FROM clinic_doctors WHERE lab_id=? AND clinic_id=?'
        .($all?'':' AND active').' ORDER BY active DESC,name,specialty,id',$scope)->fetchAll();
}

function clinicDoctorReview(PDO $db,array $user,array $params): array {
    manageClinic($user);
    $scope=[...clinicScope($db,$user,$params['clinic']??null),id($params['id']??null)];
    $doctor=query($db,'SELECT id,name,specialty,active FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=?',$scope)->fetch();
    requireValue((bool)$doctor,'Врач не найден.',404);
    $open=query($db,"SELECT id,number,status,due_on FROM orders WHERE lab_id=? AND clinic_id=? AND doctor_id=?
        AND status NOT IN ('closed','delivered','canceled') ORDER BY due_on,number,id",$scope)->fetchAll();
    $profiles=query($db,"SELECT u.id,root.name,root.email FROM users u JOIN users root ON root.id=COALESCE(u.login_user_id,u.id)
        WHERE u.lab_id=? AND u.clinic_id=? AND u.clinic_doctor_id=? AND u.role='clinic'
        AND u.disabled_at IS NULL ORDER BY u.id",$scope)->fetchAll();
    $pending=query($db,'SELECT token_hash FROM invitations WHERE lab_id=? AND clinic_id=? AND clinic_doctor_id=?
        AND used_at IS NULL AND expires_at>now() UNION ALL
        SELECT token_hash FROM clinic_workspace_invitations WHERE lab_id=? AND clinic_id=? AND clinic_doctor_id=?
        AND used_at IS NULL AND revoked_at IS NULL AND expires_at>now() ORDER BY token_hash',[...$scope,...$scope])->fetchAll(PDO::FETCH_COLUMN);
    // Include the complete set, even when only the first ten orders fit in the dialog.
    $version=hash('sha256',json_encode([$scope,$user['id'],$doctor,$open,$profiles,$pending],JSON_THROW_ON_ERROR));
    return ['doctor'=>$doctor,'open_count'=>count($open),'orders'=>array_slice($open,0,10),
        'account_count'=>count($profiles),'accounts'=>$user['role']==='owner'?$profiles:[],
        'invitations'=>count($pending),'owner_required'=>(bool)($profiles||$pending),'version'=>$version];
}

function writeClinicDoctor(PDO $db,array $user,string $action,array $data): array {
    manageClinic($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    if ($action==='clinic-doctor-active') {
        requireValue(is_bool($data['active']??null),'Укажите состояние врача.');
        $review=clinicDoctorReview($db,$user,$data);
        $target=$data['active'];
        requireValue($review['doctor']['active']!==$target,'Состояние врача изменилось. Обновите список.',409);
        if ($review['owner_required']) {
            requireValue($user['role']==='owner','Проверить персональные доступы может только владелец.',403);
            requireValue(($data['review_access']??null)===true,'Подтвердите проверку доступов и приглашений.',409);
        }
        if (!$target&&$review['open_count'])
            requireValue(($data['review_work']??null)===true,'Проверьте незавершённые наряды врача.',409);
        if (isset($data['version'])||$review['owner_required']||(!$target&&$review['open_count']))
            requireValue($review['version']===($data['version']??null),'Данные врача изменились. Проверьте их ещё раз.',409);
        if (!$target) {
            $personal=[...$scope,$review['doctor']['id']];
            query($db,'UPDATE invitations SET expires_at=now() WHERE lab_id=? AND clinic_id=? AND clinic_doctor_id=?
                AND used_at IS NULL AND expires_at>now()',$personal);
            query($db,'UPDATE clinic_workspace_invitations SET revoked_at=now() WHERE lab_id=? AND clinic_id=? AND clinic_doctor_id=?
                AND used_at IS NULL AND revoked_at IS NULL AND expires_at>now()',$personal);
        }
        $doctor=query($db,'UPDATE clinic_doctors SET active=? WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id',
            [$data['active']?'true':'false',...$scope,id($data['id']??null)])->fetchColumn();
        requireValue(is_string($doctor),'Врач не найден.',404);
        return ['id'=>$doctor,'active'=>$target,'open_count'=>$review['open_count'],'accounts'=>$review['account_count'],
            'expired_invitations'=>$target?0:$review['invitations']];
    } else {
        $values=[text($data,'name','ФИО врача',100,true),text($data,'specialty','Специальность',120)];
        $doctor=($data['id']??'')===''?
            query($db,'INSERT INTO clinic_doctors(lab_id,clinic_id,name,specialty) VALUES (?,?,?,?) RETURNING id',
                [...$scope,...$values])->fetchColumn():
            query($db,'UPDATE clinic_doctors SET name=?,specialty=? WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id',
                [...$values,...$scope,id($data['id'])])->fetchColumn();
    }
    requireValue(is_string($doctor),'Врач не найден.',404);
    return ['id'=>$doctor];
}

function orderDoctor(PDO $db,string $lab,string $clinic,array $data): array {
    if (($data['doctor_id']??'')==='') return [null,text($data,'doctor','Врач',100)];
    $doctor=query($db,'SELECT id,name FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=? AND active',
        [$lab,$clinic,id($data['doctor_id'])])->fetch();
    requireValue((bool)$doctor,'Врач недоступен для этой клиники.',404);
    return [$doctor['id'],$doctor['name']];
}

function clinicDoctorAccess(PDO $db,array $scope,mixed $value): ?string {
    if ($value===null||$value===''||$value==='clinic') return null;
    return orderDoctor($db,$scope[0],$scope[1],['doctor_id'=>$value])[0];
}

function doctorDocumentVisibility(string $doc='d'): string {
    return "EXISTS (SELECT 1 FROM orders assigned
        WHERE assigned.lab_id=$doc.lab_id AND assigned.id=$doc.order_id AND assigned.doctor_id=?
        AND ($doc.kind='work_order' OR $doc.handoff_id IS NOT NULL
            OR ($doc.kind='detail' AND $doc.snapshot->>'order_breakdown'='true' AND $doc.snapshot->'orders' IS NULL)
            OR NOT EXISTS (
            SELECT 1 FROM period_invoice_orders billed
            JOIN orders member ON member.lab_id=billed.lab_id AND member.id=billed.order_id
            WHERE billed.lab_id=$doc.lab_id AND billed.anchor_order_id=$doc.order_id
            AND (($doc.cancelled_at IS NULL AND billed.retired_by IS NULL) OR billed.retired_by=$doc.id)
            AND member.doctor_id IS DISTINCT FROM assigned.doctor_id)))";
}

function doctorRoute(array $user,string $method,string $action): void {
    if (empty($user['clinic_doctor_id'])) return;
    $allowed=$method==='GET'?
        ['dashboard','orders','order','clinic-branches','clinic-doctors','catalog','documents','document','pdf','order-documents',
            'correction-pdf','warranty-claims','warranty-photo','inbox','order-chat','chat-photo','notifications','logistics','logistics-item',
            'cad-files','cad-download','fittings','pickup-bot-settings']:
        ['new-order','order-catalog','message','message-delete','order-clarification-answer','warranty-report','warranty-photo-add','logistics-new',
            'clinic-scan-prepare','clinic-scan-upload','clinic-scan-clear',
            'notification-read','notification-read-all','notification-settings','cad-upload','fitting-move','fitting-feedback',
            'pickup-bot-connect','pickup-bot-disconnect'];
    requireValue(in_array($action,$allowed,true),'В кабинете врача доступны только его заказы и связанные данные.',403);
}
