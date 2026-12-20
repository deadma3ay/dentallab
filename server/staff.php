<?php
declare(strict_types=1);

const OFFICE_ROLES=['accountant','storekeeper','purchaser','administrator','controller','dispatcher'];
const STAFF_ROLES=[...OFFICE_ROLES,'technician','courier'];
const INVITATION_ROLE="COALESCE(staff_role,CASE WHEN accountant_email IS NOT NULL THEN 'accountant' END)";

function staffWorkspaces(PDO $db,array $user): array {
    $login=$_SESSION['user'];
    return query($db,"SELECT u.id,u.role FROM users u WHERE u.lab_id=? AND u.clinic_id IS NULL AND u.disabled_at IS NULL
        AND (u.id=? OR u.login_user_id=? AND u.role NOT IN ('owner','clinic')) ORDER BY (u.id=?) DESC,u.role,u.id",
        [$user['lab_id'],$login,$login,$login])->fetchAll();
}

function selectStaffWorkspace(PDO $db,array $user,mixed $id): array {
    $member=id($id);
    requireValue(in_array($member,array_column(staffWorkspaces($db,$user),'id'),true),'Роль недоступна.',404);
    $_SESSION['workspace']=$member;
    $_SESSION['csrf']=bin2hex(random_bytes(24));
    return ['ok'=>true];
}

function officeStaff(PDO $db,array $user,bool $accountingOnly=false): array {
    owner($user);
    $role=$accountingOnly?'accountant':null;
    return [
        'wait_rules'=>!$accountingOnly&&journalPilot($db,$user)?waitRules($db,$user['lab_id']):null,
        'accounts'=>query($db,"SELECT u.id,root.name,root.email,u.role,u.disabled_at,root.id AS account_id,
                r.revision AS receipt_revision,r.enabled AS receipt_enabled,
                d.revision AS discount_revision,d.max_discount,
                f.version AS finance_version,f.issue,f.correction,f.refund,f.reversal
            FROM users u JOIN users root ON root.lab_id=u.lab_id AND root.id=COALESCE(u.login_user_id,u.id)
            LEFT JOIN dental_journal_receivers r ON r.lab_id=u.lab_id AND r.member_id=u.id
            LEFT JOIN dental_journal_discounts d ON d.lab_id=u.lab_id AND d.member_id=u.id
            LEFT JOIN dental_accountant_access f ON f.lab_id=u.lab_id AND f.member_id=u.id
            WHERE u.lab_id=? AND u.clinic_id IS NULL AND (?::text IS NULL OR u.role=?) ORDER BY root.name,root.id,u.id<>root.id,u.role,u.id",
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
    if ($action==='staff-role-add') {
        $role=text($data,'role','Роль',15,true);
        requireValue(in_array($role,STAFF_ROLES,true),'Выберите дополнительную роль.');
        $account=query($db,"SELECT id,name,role FROM users WHERE lab_id=? AND id=? AND login_user_id IS NULL
            AND clinic_id IS NULL AND disabled_at IS NULL",[$lab,id($data['id']??null)])->fetch();
        requireValue((bool)$account,'Активная учётная запись сотрудника не найдена.',404);
        requireValue($role!==$account['role'],'У сотрудника уже есть эта роль.',409);
        $member=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role,login_user_id)
            VALUES (?,?,gen_random_uuid()::text||'@workspace.invalid','',?,?)
            ON CONFLICT DO NOTHING RETURNING id",[$lab,$account['name'],$role,$account['id']])->fetchColumn();
        requireValue(is_string($member),'Эта роль уже назначена. Приостановленный доступ можно восстановить.',409);
        return ['id'=>$member];
    }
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

    if ($action==='staff-finance-access') {
        $rights=[];
        foreach (['issue','correction','refund','reversal'] as $name) {
            requireValue(is_bool($data[$name]??null),'Укажите все четыре права бухгалтера.');
            $rights[]=(int)$data[$name];
        }
        $version=text($data,'finance_version','Версия прав',128,true);
        $next=query($db,'INSERT INTO accountant_access(lab_id,member_id,revision,member_revision,login_revision,
                issue,correction,refund,reversal,author_id)
            SELECT lab_id,member_id,revision+1,member_revision,login_revision,?,?,?,?,? FROM dental_accountant_access
            WHERE lab_id=? AND member_id=? AND version=? AND (issue,correction,refund,reversal)<>(?::boolean,?::boolean,?::boolean,?::boolean)
            ON CONFLICT DO NOTHING RETURNING revision',[...$rights,$user['id'],$lab,$id,$version,...$rights])->fetchColumn();
        requireValue($next!==false,'Права не изменились или данные сотрудника устарели. Обновите список.',409);
        return ['revision'=>$next];
    }
    if ($action==='staff-discount-access') {
        $revision=$data['revision']??null;
        requireValue(is_int($revision)&&$revision>=0,'Обновите список сотрудников.');
        $limit=journalPercent($data['limit']??null);
        requireValue($limit<10000,'Скидка должна быть меньше 100%. Бесплатную работу согласует владелец.');
        $next=query($db,'INSERT INTO journal_discount_access(lab_id,member_id,revision,member_revision,login_revision,max_discount,author_id)
            SELECT lab_id,member_id,revision+1,member_revision,login_revision,?,? FROM dental_journal_discounts
            WHERE lab_id=? AND member_id=? AND revision=? AND max_discount<>? ON CONFLICT DO NOTHING RETURNING revision',
            [$limit,$user['id'],$lab,$id,$revision,$limit])->fetchColumn();
        requireValue($next!==false,'Лимит не изменился или сотрудник недоступен. Обновите список.',409);
        return ['revision'=>$next,'max_discount'=>$limit];
    }
    $enabled=$data['enabled']??null;
    requireValue(is_bool($enabled),'Укажите доступ сотрудника.');
    if ($action==='staff-receipt-access') {
        $revision=$data['revision']??null;
        requireValue(is_int($revision)&&$revision>=0,'Обновите список сотрудников.');
        $next=query($db,'INSERT INTO journal_receipt_access(lab_id,member_id,revision,member_revision,login_revision,enabled,author_id)
            SELECT lab_id,member_id,revision+1,member_revision,login_revision,?,? FROM dental_journal_receivers
            WHERE lab_id=? AND member_id=? AND revision=? AND enabled<>? ON CONFLICT DO NOTHING RETURNING revision',
            [(int)$enabled,$user['id'],$lab,$id,$revision,(int)$enabled])->fetchColumn();
        requireValue($next!==false,'Доступ изменился или сотрудник недоступен. Обновите список.',409);
        return ['revision'=>$next,'enabled'=>$enabled];
    }
    $found=query($db,"UPDATE users SET disabled_at=CASE WHEN ?::boolean THEN NULL ELSE COALESCE(disabled_at,now()) END,
        auth_revision=auth_revision+CASE WHEN disabled_at IS NULL AND NOT ?::boolean THEN 1 ELSE 0 END
        WHERE lab_id=? AND id=? AND role IN ('accountant','storekeeper','purchaser','administrator','technician','courier','controller','dispatcher')
        AND (?::text IS NULL OR role=?) RETURNING id",
        [$enabled?'true':'false',$enabled?'true':'false',$lab,$id,$role,$role])->fetchColumn();
    requireValue((bool)$found,'Сотрудник не найден.',404);
    if (!$enabled) {
        // A disabled planner's unpublished work must not lock or silently resume the queue.
        query($db,"UPDATE route_calculations j SET state='stale',
            lease_until=CASE WHEN provider_dispatches>0 AND provider_id IS NULL THEN lease_until END
            FROM users u WHERE u.lab_id=? AND u.id=? AND u.role='dispatcher'
            AND j.lab_id=u.lab_id AND j.author_id=u.id AND j.published_revisions IS NULL
            AND j.state IN ('queued','running','ready')",[$lab,$id]);
        revokeWaitRules($db,$user,$id);
        revokeOrderLeads($db,$user,$id);
        // Record revocation as a new rule, invalidating settings forms open before suspension.
        query($db,'INSERT INTO production_reserve_rules(lab_id,revision,allowance,changed_by)
            SELECT p.lab_id,p.revision+1,p.allowance,? FROM
            (SELECT * FROM production_reserve_rules WHERE lab_id=? ORDER BY revision DESC LIMIT 1) p
            JOIN users t ON t.lab_id=p.lab_id AND t.id=p.reviewer_id
            WHERE t.id=? OR t.login_user_id=?',[$user['id'],$lab,$id,$id]);
        recheckDentalRecipients($db,$user['lab_id'],$id);
    }
    return ['id'=>$id];
}

function officeRoute(array $user,string $method,string $action): void {
    $shared=['stock','material','purchases','purchase-workspace','purchase-batch','notifications'];
    $notifications=['notification-read','notification-read-all','notification-settings'];
    $allowed=match ([$user['role'],$method]) {
        ['dispatcher','GET']=>['notifications','couriers','dispatch-visit','courier-route','courier-route-pdf',
            'routing-inputs','routing-calculation','routing-pickup-options'],
        ['dispatcher','POST']=>[...$notifications,'dispatch-assign','logistics-reschedule','logistics-branch-review',
            'routing-shift','routing-visit','routing-calculate','routing-optimize','routing-publish','courier-publish','routing-pickup'],
        ['controller','GET']=>['quality-queue','cad-download','quality-models','quality-model-download','notifications'],
        ['controller','POST']=>[...$notifications,'production-quality','production-rework'],
        ['storekeeper','GET']=>[...$shared,'stock-units'],
        ['storekeeper','POST']=>[...$notifications,'material','stock-receipt','stock-count','stock-lot-audit','stock-lot-quarantine','purchase-receive','purchase-check'],
        ['purchaser','GET']=>[...$shared,'supplier','suppliers','purchase-pdf','supplier-invoice-pdf','supplier-invoice-inbox-pdf'],
        ['purchaser','POST']=>[...$notifications,'supplier','supplier-material','purchase-prepare','purchase-arrival','purchase-mail-queue',
            'purchase-mail-reconcile','purchase-sent','supplier-invoice','supplier-invoice-attachment','purchase-cancel','purchase-reply-review'],
        ['administrator','GET']=>['dashboard','orders','order','clinics','clinic-info','clinic-overview','clinic-branches','clinic-doctors','clinic-doctor-review',
            'catalog','stock-units','order-constructions','quality-models','quality-model-download','technicians','order-filter-doctors','inbox','clinic-chat','clinic-chat-threads','order-chat','order-notes','chat-photo','notifications','logistics','logistics-item','pickup-receipts',
            'documents','document','pdf','order-documents','document-orders','document-package-orders','document-preview','billing-preparations','period-document-preview',
            'cad-files','cad-download','correction-pdf','journal','journal-archive','journal-archive-page','journal-question-state',
            'office-draft','office-repeat-preview','order-reference','journal-quote','journal-draft','journal-repeat-preview','journal-suggestions','journal-reference','journal-leads','dental-projects',
            'journal-batch','journal-packing','journal-scans','journal-scan-download','office-draft-download',
            'journal-month-documents','journal-month-zip',
            'order-sample-options','journal-sample-options','journal-sample-orders','journal-sample-distribution','fittings','receipt-targets'],
        ['administrator','POST']=>[...$notifications,'clinic','clinic-directory','clinic-branch','clinic-branch-active','clinic-doctor','clinic-doctor-active',
            'office-doctor-search','office-assignment','journal-doctor-search','journal-assignment',
            'office-draft-save','office-draft-clear','office-draft-upload','office-repeat',
            'new-order','quality-model-upload','quality-model-publish','quality-model-discard','order-construction-import','order-construction-remove','production-assign','production-quality','order-catalog','order-edit','status','order-delete','order-cancel','message','order-clarify','order-clarification-record','order-clarification-withdraw',
            'clinic-chat-send','clinic-chat-read','order-note','message-delete','order-note-delete','clinic-chat-delete',
            'logistics-new','shipment-incident','pickup-receipt-review',
            'issue','document-revise','period-document-issue','cad-upload','cad-delete','journal-create','journal-handoff','journal-draft-save','journal-draft-clear','journal-repeat',
            'journal-sample-accept','journal-sample-review','journal-sample-replace','journal-sample-link','journal-sample-distribute','journal-lead',
            'order-sample-accept','order-sample-review','order-sample-replace','order-sample-link',
            'journal-scan-register','journal-scan-update','journal-scan-upload','journal-scan-match',
            'journal-batch-review','journal-batch-create','journal-unpack','journal-forecast','dental-project-submit',
            'journal-month-documents','journal-month-prepare','journal-month-issue',
            'dental-project-transfer','dental-project-open',
            'fitting-new','fitting-move','fitting-cancel','fitting-feedback','fitting-handoff','fitting-receive',
            'receipt-plan','receipt-confirm'],
        default=>null,
    };
    if ($allowed!==null) requireValue(in_array($action,$allowed,true),'Действие недоступно для вашей роли.',403);
}
