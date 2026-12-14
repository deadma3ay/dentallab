<?php
declare(strict_types=1);
require_once __DIR__.'/project-handoff.php';
require_once __DIR__.'/cad-status.php';

function notify(PDO $db,string $lab,string $type,string $key,string $target,string $reference,
    string $audience='owners',?string $recipient=null,?string $except=null,?string $routeDate=null): void {
    [$scope,$accounts]=match($audience) {
        'owners'=>["u.role='owner'",[]],
        'dispatchers'=>["u.role='dispatcher' AND u.disabled_at IS NULL",[]],
        'planners'=>["u.role IN ('owner','dispatcher') AND u.disabled_at IS NULL",[]],
        'clinic_staff'=>["u.role IN ('owner','administrator') AND u.disabled_at IS NULL",[]],
        'clinic_and_staff'=>["(u.role IN ('owner','administrator') AND u.disabled_at IS NULL) OR
            (u.role='clinic' AND u.clinic_id=?)",[$recipient]],
        'accountants'=>["u.role='accountant' AND u.disabled_at IS NULL",[]],
        'storekeepers'=>["u.role='storekeeper' AND u.disabled_at IS NULL",[]],
        'purchasers'=>["u.role='purchaser' AND u.disabled_at IS NULL",[]],
        'clinic'=>["u.role='clinic' AND u.clinic_id=?",[$recipient]],
        'both'=>["u.role='owner' OR (u.role='clinic' AND u.clinic_id=?)",[$recipient]],
        'account'=>['u.id=?',[$recipient]],
    };
    query($db,"INSERT INTO notifications(lab_id,user_id,type,event_key,target,reference_id,route_date)
        SELECT u.lab_id,u.id,?::text,?::text,?::text,?::uuid,?::date FROM users u WHERE u.lab_id=? AND ($scope)
        AND (u.role<>'clinic' OR (u.disabled_at IS NULL AND ".DOCTOR_WORKSPACE_ACTIVE."))
        AND u.id IS DISTINCT FROM ?::uuid AND (?::text NOT IN ('message','clinic_message') OR u.notify_messages)
        ON CONFLICT(lab_id,user_id,event_key) DO NOTHING",[$type,$key,$target,$reference,$routeDate,$lab,...$accounts,$except,$type]);
}

function notifyOrder(PDO $db,array $actor,string $order,string $type,string $key): void {
    $lab=$actor['lab_id'];
    $clinic=query($db,'SELECT clinic_id FROM orders WHERE lab_id=? AND id=?',[$lab,$order])->fetchColumn();
    $audience=$type==='message'?(canManageClinic($actor)?'clinic':'clinic_staff'):'clinic_and_staff';
    $automatic=$type==='order_accepted'&&!empty($actor['automatic_intake']);
    notify($db,$lab,$type,$key,'order',$order,$audience,$clinic,$automatic?null:$actor['id']);
}

function scheduleOrderNotices(PDO $db,string $lab,string $order): void {
    query($db,"INSERT INTO notifications(lab_id,user_id,type,event_key,target,reference_id,deliver_at)
        SELECT o.lab_id,u.id,x.type,x.type || ':' || o.id,'order',o.id,
            ((o.due_on+x.offset_days)+x.local_time) AT TIME ZONE dental_zone(o.lab_id)
        FROM orders o JOIN users u ON u.lab_id=o.lab_id AND u.disabled_at IS NULL
            AND (u.role IN ('owner','administrator') OR (u.clinic_id=o.clinic_id AND ".DOCTOR_WORKSPACE_ACTIVE."))
        CROSS JOIN (VALUES ('due',-1,time '09:00'),('overdue',1,time '00:00')) x(type,offset_days,local_time)
        WHERE o.lab_id=? AND o.id=? ON CONFLICT(lab_id,user_id,event_key) DO NOTHING",[$lab,$order]);
}

function notificationsFilter(array $user): array {
    $where="WHERE lab_id=? AND user_id=? AND deliver_at<=now() AND (
        type NOT IN ('due','overdue') OR EXISTS(SELECT 1 FROM orders o WHERE o.lab_id=notifications.lab_id
            AND o.id=notifications.reference_id AND o.status IN ('new','waiting','accepted','modeling','production','quality'))
            AND (type<>'due' OR NOT EXISTS(SELECT 1 FROM orders o WHERE o.lab_id=notifications.lab_id
                AND o.id=notifications.reference_id AND o.due_on<(now() AT TIME ZONE dental_zone(o.lab_id))::date)))";
    $where.=" AND (wait_id IS NULL OR EXISTS (SELECT 1 FROM order_waits w JOIN labs l ON l.id=w.lab_id
        WHERE w.lab_id=notifications.lab_id AND w.id=notifications.wait_id AND l.journal_enabled AND w.closed_at IS NULL))";
    $scope=[$user['lab_id'],$user['id']];
    $where.=" AND (type NOT IN ('task_help','task_help_reply') OR EXISTS (
        SELECT 1 FROM dental_open_task_help h WHERE h.lab_id=notifications.lab_id AND h.order_id=notifications.reference_id
        AND ((notifications.type='task_help' AND h.answered_at IS NULL AND notifications.event_key='task-help:'||h.id)
            OR (notifications.type='task_help_reply' AND h.answered_at IS NOT NULL AND h.author_id=notifications.user_id
                AND notifications.event_key='task-help-reply:'||h.id))))";
    if ($user['role']!=='owner') $where.=" AND type<>'task_help'";
    if ($user['role']!=='technician') $where.=" AND type<>'task_help_reply'";
    $where.=" AND (type<>'reserve_review' OR EXISTS (
        SELECT 1 FROM dental_reserve_inbox v WHERE v.lab_id=notifications.lab_id AND v.reviewer_id=notifications.user_id
            AND v.order_id=notifications.reference_id AND notifications.event_key='reserve-review:'||v.request_id||':'||v.rule_revision))
        AND (type<>'task_reserve_requested' OR EXISTS (SELECT 1 FROM production_reserve_requests r
            WHERE r.lab_id=notifications.lab_id AND r.order_id=notifications.reference_id AND r.status='pending'
            AND notifications.event_key='task-reserve-requested:'||r.id))";
    $where.=" AND (type<>'purchase_return' OR EXISTS (
        SELECT 1 FROM stock_lot_audits a WHERE a.lab_id=notifications.lab_id
        AND a.kind='supplier_return' AND notifications.event_key='purchase-return:'||a.id
        AND NOT EXISTS (SELECT 1 FROM stock_lot_audits r WHERE r.lab_id=a.lab_id AND r.reverses_id=a.id)
        AND NOT EXISTS (SELECT 1 FROM purchase_return_settlements z WHERE z.lab_id=a.lab_id AND z.audit_id=a.id)))";
    if ($user['role']!=='technician') $where.=" AND type<>'scan_verified'";
    if ($user['role']==='technician') {
        $states=LEAD_OPEN_STATES;
        $where.=" AND (type<>'scan_verified' OR EXISTS(SELECT 1 ".SCAN_ASSIGNEES."
            AND t.lab_id=notifications.lab_id AND t.order_id=notifications.reference_id
            AND t.technician_id=notifications.user_id))";
        $where.=" AND (type<>'shift_offer' OR EXISTS(SELECT 1 FROM production_shift_requests s
            JOIN labs l ON l.id=s.lab_id JOIN orders o ON o.lab_id=s.lab_id AND o.id=s.order_id
            JOIN order_items i ON i.lab_id=s.lab_id AND i.order_id=s.order_id
            JOIN production_tasks t ON t.lab_id=s.lab_id AND t.id=s.task_id AND t.item_id=i.id
            WHERE s.lab_id=notifications.lab_id AND s.to_id=notifications.user_id AND s.outcome='pending'
            AND s.order_id=notifications.reference_id AND l.journal_enabled AND o.status IN ('accepted','production','quality')
            AND t.finished_at IS NULL AND i.canceled_at IS NULL AND notifications.event_key='shift:'||s.id))";
        $where.=" AND (type<>'task' OR EXISTS(SELECT 1 FROM production_tasks t
            WHERE t.lab_id=notifications.lab_id AND t.order_id=notifications.reference_id
            AND t.technician_id=notifications.user_id AND notifications.event_key='task:'||t.id||
            CASE WHEN t.assignment_revision=0 THEN '' ELSE ':'||t.assignment_revision END))";
        $where.=" AND (type<>'order_lead' OR EXISTS(SELECT 1 FROM dental_order_leads h
            JOIN labs l ON l.id=h.lab_id JOIN orders o ON o.lab_id=h.lab_id AND o.id=h.order_id
            WHERE h.lab_id=notifications.lab_id AND h.order_id=notifications.reference_id
            AND h.technician_id=notifications.user_id AND l.journal_enabled AND o.status IN ($states)
            AND notifications.event_key='order-lead:'||o.id||':'||h.revision))";
    }
    $where.=" AND (type<>'purchase_reply_review' OR EXISTS(
        SELECT 1 FROM purchase_reply_reviews i WHERE i.lab_id=notifications.lab_id
          AND i.id=notifications.reference_id AND i.resolved_at IS NULL))";
    $where.=" AND (type NOT IN ('purchase_mail_unknown','purchase_mail_failed') OR EXISTS(
        SELECT 1 FROM purchase_mail pm JOIN purchase_batches b ON b.lab_id=pm.lab_id AND b.id=pm.batch_id
        WHERE pm.lab_id=notifications.lab_id AND pm.batch_id=notifications.reference_id AND b.status='prepared'
          AND notifications.event_key=notifications.type||':'||pm.batch_id||':'||pm.attempt
          AND pm.state=CASE WHEN notifications.type='purchase_mail_unknown' THEN 'sending' ELSE 'failed' END))";
    if ($doctor=$user['clinic_doctor_id']??null) {
        $where.=" AND (
            target='support'
            OR (target='order' AND EXISTS (SELECT 1 FROM orders o WHERE o.lab_id=notifications.lab_id
                AND o.id=notifications.reference_id AND o.doctor_id=?))
            OR (target='document' AND EXISTS (SELECT 1 FROM documents d WHERE d.lab_id=notifications.lab_id
                AND d.id=notifications.reference_id AND ".doctorDocumentVisibility()."))
            OR (target='logistics' AND EXISTS (SELECT 1 FROM logistics_requests r
                LEFT JOIN orders o ON o.lab_id=r.lab_id AND o.id=r.order_id WHERE r.lab_id=notifications.lab_id
                AND r.id=notifications.reference_id AND (CASE WHEN r.order_id IS NULL THEN r.requested_doctor_id ELSE o.doctor_id END)=?)))";
        array_push($scope,$doctor,$doctor,$doctor);
    }
    return [$where.dentalNoticeFilter($user['role']),$scope];
}

function readNotifications(PDO $db,array $user,array $params): array {
    [$where,$scope]=notificationsFilter($user);
    $unread=(int)query($db,"SELECT count(*) FROM notifications $where AND read_at IS NULL",$scope)->fetchColumn();
    if (($params['summary']??'')==='1') return ['unread'=>$unread];
    if (($params['unread']??'')==='1') $where.=' AND read_at IS NULL';
    $page=min(10000,max(1,(int)($params['page']??1)));
    $offset=($page-1)*25;
    return ['unread'=>$unread,'total'=>(int)query($db,"SELECT count(*) FROM notifications $where",$scope)->fetchColumn(),
        'messages'=>query($db,'SELECT notify_messages FROM users WHERE lab_id=? AND id=?',[$user['lab_id'],$user['id']])->fetchColumn(),
        'rows'=>query($db,"SELECT id,type,target,reference_id,route_date,read_at,deliver_at,
            CASE WHEN wait_id IS NOT NULL THEN (SELECT 'Наряд № '||o.number||' · '||r.minutes||' мин'
                FROM order_waits w JOIN order_wait_rules r USING(lab_id,kind,revision)
                JOIN orders o ON o.lab_id=w.lab_id AND o.id=w.order_id
                WHERE w.lab_id=notifications.lab_id AND w.id=notifications.wait_id) END AS wait_label,
            CASE target
                WHEN 'dental_project' THEN (SELECT c.name||' · DentalCAD · версия '||r.revision
                    FROM dental_current_reviews r JOIN clinics c ON c.lab_id=r.lab_id AND c.id=r.clinic_id
                    WHERE r.lab_id=notifications.lab_id AND r.id=notifications.reference_id)
                WHEN 'order' THEN (SELECT 'Заказ № '||o.number FROM orders o WHERE o.lab_id=notifications.lab_id AND o.id=reference_id)
                WHEN 'production' THEN (SELECT 'Заказ № '||o.number FROM orders o WHERE o.lab_id=notifications.lab_id AND o.id=reference_id)
                WHEN 'document' THEN (SELECT 'Документ № '||d.number FROM documents d WHERE d.lab_id=notifications.lab_id AND d.id=reference_id)
                WHEN 'material' THEN (SELECT m.name FROM materials m WHERE m.lab_id=notifications.lab_id AND m.id=reference_id)
                WHEN 'purchase' THEN (SELECT 'Закупка № '||b.number FROM purchase_batches b WHERE b.lab_id=notifications.lab_id AND b.id=reference_id)
                WHEN 'route' THEN to_char(route_date,'DD.MM.YYYY')
                WHEN 'logistics' THEN (SELECT to_char(r.visit_date,'DD.MM.YYYY') FROM logistics_requests r WHERE r.lab_id=notifications.lab_id AND r.id=reference_id)
                WHEN 'clinic_chat' THEN (SELECT c.name FROM clinics c WHERE c.lab_id=notifications.lab_id AND c.id=reference_id)
                WHEN 'support' THEN (SELECT t.subject FROM support_tickets t WHERE t.lab_id=notifications.lab_id
                    AND t.requester_id=notifications.user_id AND t.id=reference_id)
            END AS reference_label FROM notifications $where ORDER BY deliver_at DESC,id DESC LIMIT 25 OFFSET $offset",$scope)->fetchAll()];
}

function writeNotifications(PDO $db,array $user,string $action,array $data): array {
    [$where,$scope]=notificationsFilter($user);
    if ($action==='notification-settings') {
        requireValue(is_bool($data['messages']??null),'Укажите, нужны ли уведомления о сообщениях.');
        query($db,'UPDATE users SET notify_messages=? WHERE lab_id=? AND id=?',
            [$data['messages']?'true':'false',$user['lab_id'],$user['id']]);
    } elseif ($action==='notification-read') {
        $changed=query($db,'UPDATE notifications SET read_at=COALESCE(read_at,now()) '.$where.' AND id=? RETURNING id',
            [...$scope,id($data['id']??null)])->fetchColumn();
        requireValue((bool)$changed,'Уведомление не найдено.',404);
    } else {
        query($db,'UPDATE notifications SET read_at=now() '.$where.' AND read_at IS NULL',$scope);
    }
    return ['ok'=>true];
}
