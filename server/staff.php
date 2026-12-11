<?php
declare(strict_types=1);

function accountingStaff(PDO $db,array $user): array {
    owner($user);
    $scope=[$user['lab_id']];
    return [
        'accounts'=>query($db,"SELECT id,name,email,disabled_at FROM users WHERE lab_id=? AND role='accountant' ORDER BY name,id",$scope)->fetchAll(),
        'invitations'=>query($db,'SELECT invitation_id AS id,accountant_email AS email,expires_at FROM invitations
            WHERE lab_id=? AND accountant_email IS NOT NULL AND used_at IS NULL AND expires_at>now()
            ORDER BY expires_at DESC,invitation_id',$scope)->fetchAll(),
    ];
}

function accountingAccessWrite(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    if ($action==='invite-accountant') {
        $email=strtolower(text($data,'email','Почта бухгалтера',254,true));
        requireValue(filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'Проверьте электронную почту.');
        requireValue(!query($db,'SELECT 1 FROM users WHERE lab_id=? AND email=?',[$lab,$email])->fetchColumn(),
            'Этот адрес уже используется в лаборатории.',409);
        query($db,'UPDATE invitations SET expires_at=now() WHERE lab_id=? AND accountant_email=?
            AND used_at IS NULL AND expires_at>now()',[$lab,$email]);
        $token=bin2hex(random_bytes(24));
        query($db,'INSERT INTO invitations(token_hash,lab_id,accountant_email) VALUES (?,?,?)',[hash('sha256',$token),$lab,$email]);
        return ['token'=>$token];
    }

    $id=id($data['id']??null);
    if ($action==='accountant-invite-revoke') {
        $found=query($db,'UPDATE invitations SET expires_at=now() WHERE lab_id=? AND invitation_id=?
            AND accountant_email IS NOT NULL AND used_at IS NULL AND expires_at>now() RETURNING invitation_id',[$lab,$id])->fetchColumn();
        requireValue((bool)$found,'Активное приглашение не найдено.',404);
        return ['id'=>$id];
    }

    $enabled=$data['enabled']??null;
    requireValue(is_bool($enabled),'Укажите доступ сотрудника.');
    $found=query($db,"UPDATE users SET disabled_at=CASE WHEN ?::boolean THEN NULL ELSE COALESCE(disabled_at,now()) END,
        auth_revision=auth_revision+CASE WHEN disabled_at IS NULL AND NOT ?::boolean THEN 1 ELSE 0 END
        WHERE lab_id=? AND id=? AND role='accountant' RETURNING id",[$enabled?'true':'false',$enabled?'true':'false',$lab,$id])->fetchColumn();
    requireValue((bool)$found,'Бухгалтер не найден.',404);
    return ['id'=>$id];
}
