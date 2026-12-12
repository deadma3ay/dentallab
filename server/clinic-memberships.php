<?php
declare(strict_types=1);

function clinicWorkspaces(PDO $db,array $user,bool $withRevision=false): array {
    if ($user['role']!=='clinic') return [];
    $login=$_SESSION['user'];
    $revision=$withRevision?',u.auth_revision':'';
    return query($db,"SELECT u.id,u.clinic_doctor_id,l.name AS lab_name,c.name AS clinic_name$revision FROM users u
        JOIN labs l ON l.id=u.lab_id JOIN clinics c ON c.lab_id=u.lab_id AND c.id=u.clinic_id
        WHERE (u.id=? OR u.login_user_id=?) AND u.role='clinic' AND u.disabled_at IS NULL
        AND ".DOCTOR_WORKSPACE_ACTIVE." ORDER BY l.name,c.name,u.id",[$login,$login])->fetchAll();
}

function selectClinicWorkspace(PDO $db,array $user,mixed $id): array {
    requireValue($user['role']==='clinic','Переключение доступно сотруднику клиники.',403);
    $member=id($id);
    $available=array_column(clinicWorkspaces($db,$user,true),'auth_revision','id');
    requireValue(isset($available[$member]),'Кабинет недоступен.',404);
    $_SESSION['workspace']=$member;
    $_SESSION['clinic_revision']=(int)$available[$member];
    $_SESSION['csrf']=bin2hex(random_bytes(24));
    return ['ok'=>true];
}

function assignedClinicAccess(PDO $db,array $scope,array $data,bool $legacyInvite=false): ?string {
    // Older clients outside the journal pilot used a clinic-only invitation.
    if ($legacyInvite&&!array_key_exists('clinic_doctor_id',$data)&&
        !journalPilot($db,['lab_id'=>$scope[0]])) return null;
    $value=$data['clinic_doctor_id']??null;
    requireValue(is_string($value)&&trim($value)!=='','Выберите врача или явно назначьте администратора клиники.');
    return clinicDoctorAccess($db,$scope,$value);
}

function clinicMemberRows(PDO $db,array $scope,?string $member=null): array {
    $extra=$member?' AND u.id=?':'';
    $rows=query($db,"SELECT u.id,root.email,root.name,u.disabled_at,u.clinic_doctor_id,u.login_user_id IS NOT NULL AS linked,
            u.xmin::text AS version FROM users u JOIN users root ON root.id=COALESCE(u.login_user_id,u.id)
            WHERE u.lab_id=? AND u.clinic_id=? AND u.role='clinic'$extra ORDER BY root.name,root.email,u.id",
            $member?[...$scope,$member]:$scope)->fetchAll();
    foreach ($rows as &$row) $row['version']=hash('sha256',json_encode([$scope,$row],JSON_THROW_ON_ERROR));
    return $rows;
}

function readClinicMemberships(PDO $db,array $user,array $params): array {
    owner($user);
    $scope=clinicScope($db,$user,$params['id']??null);
    return [
        'members'=>clinicMemberRows($db,$scope),
        'pending'=>query($db,"SELECT i.token_hash AS id,i.recipient_email AS email,i.expires_at,i.clinic_doctor_id,'join' AS kind
            FROM clinic_workspace_invitations i
            WHERE i.lab_id=? AND i.clinic_id=?
            AND i.used_at IS NULL AND i.revoked_at IS NULL AND i.expires_at>now()
            UNION ALL SELECT token_hash,NULL,expires_at,clinic_doctor_id,'register' FROM invitations
            WHERE lab_id=? AND clinic_id=? AND used_at IS NULL AND expires_at>now()
            ORDER BY expires_at DESC,id",[...$scope,...$scope])->fetchAll(),
    ];
}

function writeClinicMembership(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    if (in_array($action,['clinic-workspace-profile','clinic-workspace-revoke','clinic-workspace-restore'],true)) {
        $id=id($data['id']??null);
        $member=clinicMemberRows($db,$scope,$id)[0]??null;
        requireValue((bool)$member,'Сотрудник не найден.',404);
        $restore=$action==='clinic-workspace-restore';
        $revoke=$action==='clinic-workspace-revoke';
        if ($restore||($revoke&&!$member['linked'])||array_key_exists('version',$data))
            requireValue(($data['version']??null)===$member['version'],'Доступ изменился. Обновите список и проверьте назначение.',409);
        requireValue(($member['disabled_at']!==null)===$restore,'Доступ уже изменён. Обновите список.',409);
        if ($revoke) {
            query($db,"UPDATE users SET disabled_at=now(),auth_revision=auth_revision+1
                WHERE lab_id=? AND clinic_id=? AND id=? AND role='clinic'",[...$scope,$id]);
        } else {
            $doctor=assignedClinicAccess($db,$scope,$data);
            query($db,"UPDATE users SET disabled_at=NULL,clinic_doctor_id=?
                WHERE lab_id=? AND clinic_id=? AND id=? AND role='clinic'",[$doctor,...$scope,$id]);
        }
        query($db,'UPDATE clinic_workspace_invitations SET revoked_at=now() WHERE lab_id=? AND clinic_id=?
            AND recipient_email=? AND used_at IS NULL AND revoked_at IS NULL',[...$scope,$member['email']]);
        return ['id'=>$id,'ok'=>true];
    }
    if ($action==='clinic-workspace-invite-revoke') {
        $hash=text($data,'id','Приглашение',64,true);
        $sql=($data['kind']??'join')==='register'?
            'UPDATE invitations SET expires_at=now() WHERE lab_id=? AND clinic_id=?
                AND token_hash=? AND used_at IS NULL AND expires_at>now() RETURNING token_hash':
            'UPDATE clinic_workspace_invitations SET revoked_at=now() WHERE lab_id=? AND clinic_id=?
                AND token_hash=? AND used_at IS NULL AND expires_at>now() AND revoked_at IS NULL RETURNING token_hash';
        $revoked=query($db,$sql,[...$scope,$hash])->fetchColumn();
        requireValue(is_string($revoked),'Приглашение уже недоступно.',404);
        return ['ok'=>true];
    }
    $email=strtolower(text($data,'email','Почта аккаунта клиники',254,true));
    requireValue(filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'Проверьте адрес почты.');
    $doctor=assignedClinicAccess($db,$scope,$data,true);
    requireValue(!query($db,"SELECT 1 FROM users WHERE lab_id=? AND clinic_id=? AND email=? AND role='clinic'
        AND login_user_id IS NULL AND disabled_at IS NOT NULL",[...$scope,$email])->fetchColumn(),
        'Найдите сотрудника в списке и восстановите доступ к его кабинету.',409);
    requireValue(!query($db, "SELECT 1 FROM users member JOIN users root ON root.id=COALESCE(member.login_user_id,member.id)
        WHERE member.lab_id=? AND member.clinic_id=? AND member.role='clinic' AND member.disabled_at IS NULL AND root.email=?",
        [...$scope,$email])->fetchColumn(),'Эта учётная запись уже подключена к кабинету.',409);
    query($db,'UPDATE clinic_workspace_invitations SET revoked_at=now() WHERE lab_id=? AND clinic_id=?
        AND recipient_email=? AND used_at IS NULL AND revoked_at IS NULL',[...$scope,$email]);
    $token=bin2hex(random_bytes(24));
    query($db,'INSERT INTO clinic_workspace_invitations(token_hash,lab_id,clinic_id,recipient_email,created_by,clinic_doctor_id)
        VALUES (?,?,?,?,?,?)',[hash('sha256',$token),...$scope,$email,$user['id'],$doctor]);
    return ['token'=>$token];
}

function clinicWorkspaceInvitation(PDO $db,array $user,array $input): array {
    requireValue($user['role']==='clinic','Войдите в приглашённую учётную запись клиники.',403);
    $token=text($input,'token','Приглашение',48,true);
    $hash=hash('sha256',$token);
    $invite=query($db,'SELECT i.lab_id,i.clinic_id,i.clinic_doctor_id,l.name AS lab_name,c.name AS clinic_name FROM clinic_workspace_invitations i
        JOIN labs l ON l.id=i.lab_id JOIN clinics c ON c.lab_id=i.lab_id AND c.id=i.clinic_id
        WHERE i.token_hash=? AND i.recipient_email=? AND i.used_at IS NULL AND i.revoked_at IS NULL AND i.expires_at>now()',
        [$hash,$user['email']])->fetch();
    requireValue((bool)$invite,'Приглашение недействительно для этой учётной записи.',404);
    return $invite;
}

function acceptClinicWorkspace(PDO $db,array $user,array $data): array {
    $invite=clinicWorkspaceInvitation($db,$user,$data);
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$invite['lab_id']]);
        $used=query($db,'UPDATE clinic_workspace_invitations SET used_at=now(),used_by=? WHERE token_hash=? AND recipient_email=?
            AND used_at IS NULL AND revoked_at IS NULL AND expires_at>now() RETURNING clinic_doctor_id',
            [$_SESSION['user'],hash('sha256',trim($data['token'])),$user['email']])->fetch();
        requireValue((bool)$used,'Приглашение уже недоступно.',404);
        $scope=[$invite['lab_id'],$invite['clinic_id']];
        clinicDoctorAccess($db,$scope,$used['clinic_doctor_id']);
        requireValue(!query($db,'SELECT 1 FROM users WHERE lab_id=? AND clinic_id=? AND
            (id=? OR (login_user_id=? AND disabled_at IS NULL))',
            [...$scope,$_SESSION['user'],$_SESSION['user']])->fetchColumn(),
            'Эта учётная запись уже подключена к кабинету.',409);
        $member=query($db,"INSERT INTO users(lab_id,clinic_id,role,name,email,password_hash,login_user_id,clinic_doctor_id)
            VALUES (?,?,'clinic',?,gen_random_uuid()::text||'@workspace.invalid','',?,?)
            ON CONFLICT(lab_id,clinic_id,login_user_id) WHERE login_user_id IS NOT NULL
            DO UPDATE SET disabled_at=NULL,clinic_doctor_id=EXCLUDED.clinic_doctor_id RETURNING id",
            [...$scope,$user['name'],$_SESSION['user'],$used['clinic_doctor_id']])->fetchColumn();
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
    return selectClinicWorkspace($db,$user,$member);
}
