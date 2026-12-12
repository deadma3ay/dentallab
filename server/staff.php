<?php
declare(strict_types=1);

const OFFICE_ROLES=['accountant','storekeeper','purchaser','administrator'];
const INVITATION_ROLE="COALESCE(staff_role,CASE WHEN accountant_email IS NOT NULL THEN 'accountant' END)";

function officeStaff(PDO $db,array $user,bool $accountingOnly=false): array {
    owner($user);
    $role=$accountingOnly?'accountant':null;
    return [
        'accounts'=>query($db,"SELECT id,name,email,role,disabled_at FROM users WHERE lab_id=?
            AND role IN ('accountant','storekeeper','purchaser','administrator') AND (?::text IS NULL OR role=?) ORDER BY name,id",
            [$user['lab_id'],$role,$role])->fetchAll(),
        'invitations'=>query($db,'SELECT invitation_id AS id,COALESCE(staff_email,accountant_email) AS email,'.INVITATION_ROLE.' AS role,
            expires_at FROM invitations WHERE lab_id=? AND COALESCE(staff_email,accountant_email) IS NOT NULL
            AND used_at IS NULL AND expires_at>now() AND (?::text IS NULL OR '.INVITATION_ROLE.'=?)
            ORDER BY expires_at DESC,invitation_id',[$user['lab_id'],$role,$role])->fetchAll(),
    ];
}

function officeAccessWrite(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $accountingOnly=str_contains($action,'accountant');
    $role=$accountingOnly?'accountant':null;
    if (in_array($action,['invite-staff','invite-accountant'],true)) {
        $role??=text($data,'role','Роль',15,true);
        requireValue(in_array($role,OFFICE_ROLES,true),'Выберите роль сотрудника.');
        $email=strtolower(text($data,'email','Почта сотрудника',254,true));
        requireValue(filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'Проверьте электронную почту.');
        requireValue(!query($db,'SELECT 1 FROM users WHERE lab_id=? AND email=?',[$lab,$email])->fetchColumn(),
            'Этот адрес уже используется в лаборатории.',409);
        query($db,'UPDATE invitations SET expires_at=now() WHERE lab_id=? AND COALESCE(staff_email,accountant_email)=?
            AND used_at IS NULL AND expires_at>now()',[$lab,$email]);
        $token=bin2hex(random_bytes(24));
        query($db,'INSERT INTO invitations(token_hash,lab_id,staff_email,staff_role) VALUES (?,?,?,?)',
            [hash('sha256',$token),$lab,$email,$role]);
        return ['token'=>$token];
    }

    $id=id($data['id']??null);
    if (in_array($action,['staff-invite-revoke','accountant-invite-revoke'],true)) {
        $found=query($db,'UPDATE invitations SET expires_at=now() WHERE lab_id=? AND invitation_id=?
            AND COALESCE(staff_email,accountant_email) IS NOT NULL AND used_at IS NULL AND expires_at>now()
            AND (?::text IS NULL OR '.INVITATION_ROLE.'=?) RETURNING invitation_id',[$lab,$id,$role,$role])->fetchColumn();
        requireValue((bool)$found,'Активное приглашение не найдено.',404);
        return ['id'=>$id];
    }

    $enabled=$data['enabled']??null;
    requireValue(is_bool($enabled),'Укажите доступ сотрудника.');
    $found=query($db,"UPDATE users SET disabled_at=CASE WHEN ?::boolean THEN NULL ELSE COALESCE(disabled_at,now()) END,
        auth_revision=auth_revision+CASE WHEN disabled_at IS NULL AND NOT ?::boolean THEN 1 ELSE 0 END
        WHERE lab_id=? AND id=? AND role IN ('accountant','storekeeper','purchaser','administrator') AND (?::text IS NULL OR role=?) RETURNING id",
        [$enabled?'true':'false',$enabled?'true':'false',$lab,$id,$role,$role])->fetchColumn();
    requireValue((bool)$found,'Сотрудник не найден.',404);
    return ['id'=>$id];
}

function officeRoute(array $user,string $method,string $action): void {
    $shared=['stock','material','purchases','purchase-workspace','purchase-batch','notifications'];
    $notifications=['notification-read','notification-read-all','notification-settings'];
    $allowed=match ([$user['role'],$method]) {
        ['storekeeper','GET']=>[...$shared,'stock-units'],
        ['storekeeper','POST']=>[...$notifications,'material','stock-receipt','stock-lot-audit','purchase-receive','purchase-check'],
        ['purchaser','GET']=>[...$shared,'supplier','suppliers','purchase-pdf','supplier-invoice-pdf','supplier-invoice-inbox-pdf'],
        ['purchaser','POST']=>[...$notifications,'supplier','supplier-material','purchase-prepare','purchase-mail-queue',
            'purchase-mail-reconcile','purchase-sent','supplier-invoice','supplier-invoice-attachment','purchase-cancel'],
        ['administrator','GET']=>['dashboard','orders','order','clinics','clinic-info','clinic-overview','clinic-branches','clinic-doctors',
            'catalog','stock-units','inbox','clinic-chat','clinic-chat-threads','chat-photo','notifications','logistics','logistics-item',
            'documents','document','pdf','order-documents','document-orders','document-preview','billing-preparations','period-document-preview',
            'cad-files','cad-download','correction-pdf'],
        ['administrator','POST']=>[...$notifications,'clinic','clinic-branch','clinic-branch-active','clinic-doctor','clinic-doctor-active',
            'new-order','order-catalog','status','message','clinic-chat-send','clinic-chat-read','logistics-new',
            'issue','document-revise','period-document-issue','cad-upload'],
        default=>null,
    };
    if ($allowed!==null) requireValue(in_array($action,$allowed,true),'Действие недоступно для вашей роли.',403);
}
