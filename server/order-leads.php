<?php
declare(strict_types=1);

// Coordinator visibility is separate from task assignment, scanner claims and piecework.
const LEAD_OPEN_STATES="'new','waiting','accepted','modeling','production','quality','ready'";

function journalLeadOptions(PDO $db,string $lab): array {
    return query($db,"SELECT u.id,root.name FROM users u JOIN users root ON root.id=COALESCE(u.login_user_id,u.id)
        WHERE u.lab_id=? AND u.role='technician' AND u.disabled_at IS NULL AND root.disabled_at IS NULL
        AND root.lab_id=u.lab_id ORDER BY root.name,u.id",[$lab])->fetchAll();
}

function orderLeadHistory(PDO $db,array $scope): array {
    return query($db,'SELECT h.revision,h.lead_name,h.changed_at,h.reason,u.name AS author
        FROM order_lead_history h JOIN users u ON u.lab_id=h.lab_id AND u.id=h.changed_by
        WHERE h.lab_id=? AND h.order_id=? ORDER BY h.revision DESC',$scope)->fetchAll();
}

function assignOrderLead(PDO $db,array $user,array $data): array {
    // All writes, including staff suspension, take the lab lock in writeWorkspace.
    $scope=[$user['lab_id'],id($data['id']??null)];
    $states=LEAD_OPEN_STATES;
    $row=query($db,"SELECT o.status IN ($states) AS editable,h.technician_id,COALESCE(h.revision,0) AS revision
        FROM orders o LEFT JOIN dental_order_leads h ON h.lab_id=o.lab_id AND h.order_id=o.id
        WHERE o.lab_id=? AND o.id=? FOR UPDATE OF o",$scope)->fetch();
    requireValue((bool)$row,'Наряд не найден.',404);
    requireValue($row['editable'],'Назначения в этом наряде уже закрыты.',409);
    requireValue(($data['revision']??null)===$row['revision'],'Назначение изменилось. Обновите карточку и сверьте ответственного.',409);
    requireValue(array_key_exists('lead_id',$data),'Выберите главного техника или снимите назначение.');
    $lead=$data['lead_id']===null?null:id($data['lead_id']);
    $name=null;
    if ($lead!==null) {
        $name=array_column(journalLeadOptions($db,$scope[0]),'name','id')[$lead]??null;
        requireValue($name!==null,'Выбранный техник недоступен. Выберите другого сотрудника.',404);
    }
    requireValue($row['technician_id']!==$lead,'Назначение не изменилось.',409);
    $reason=text($data,'reason','Комментарий',240);
    $revision=$row['revision']+1;
    query($db,'INSERT INTO order_lead_history(lab_id,order_id,revision,technician_id,lead_name,changed_by,reason)
        VALUES(?,?,?,?,?,?,?)',[...$scope,$revision,$lead,$name,$user['id'],$reason]);
    if ($lead) notify($db,$scope[0],'order_lead','order-lead:'.$scope[1].':'.$revision,'production',$scope[1],'account',$lead);
    return ['id'=>$scope[1],'revision'=>$revision];
}

function revokeOrderLeads(PDO $db,array $user,string $member): void {
    $states=LEAD_OPEN_STATES;
    query($db,"INSERT INTO order_lead_history(lab_id,order_id,revision,changed_by,reason)
        SELECT h.lab_id,h.order_id,h.revision+1,?,'Доступ сотрудника отключён'
        FROM dental_order_leads h JOIN users u ON u.lab_id=h.lab_id AND u.id=h.technician_id
        JOIN orders o ON o.lab_id=h.lab_id AND o.id=h.order_id
        WHERE h.lab_id=? AND (u.id=? OR u.login_user_id=?) AND o.status IN ($states)",
        [$user['id'],$user['lab_id'],$member,$member]);
}

function orderLeadBoard(PDO $db,array $user,array $params): array {
    requireValue($user['role']==='technician'&&journalPilot($db,$user),'Координация недоступна.',403);
    $scope=[$user['lab_id'],$user['id']];
    $states=LEAD_OPEN_STATES;
    $where='';
    if (!empty($params['order'])) {
        $where='AND o.id=?';
        $scope[]=id($params['order']);
    }
    $page=$where?1:min(100000,max(1,(int)($params['page']??1)));
    $offset=($page-1)*20;
    // One snapshot of the current assignment, order and its technical progress.
    // No patient, clinic, source URLs, task IDs, rates, expenses or financial data.
    $result=query($db,"WITH active AS (
        SELECT o.id,o.lab_id,o.number,o.due_on,o.priority,o.status,o.source,o.digital_source_ref,o.production_paused_at IS NOT NULL AS paused,
            (SELECT min(f.visit_date) FROM dental_open_fitting_items f WHERE f.lab_id=o.lab_id AND f.order_id=o.id) AS fitting_date
        FROM dental_order_leads h JOIN orders o ON o.lab_id=h.lab_id AND o.id=h.order_id
        WHERE h.lab_id=? AND h.technician_id=? AND o.status IN ($states) $where
    ), selection AS (
        SELECT a.*,row_number() OVER seq AS pos FROM active a
        WINDOW seq AS (ORDER BY (priority='urgent') DESC,least(due_on,fitting_date),number)
        ORDER BY pos LIMIT 20 OFFSET least($offset,(SELECT greatest(0,(count(*)-1)/20*20) FROM active))
    ), cards AS (
        SELECT o.number,o.due_on,o.priority,o.status,o.paused,o.fitting_date,o.pos,(
            SELECT jsonb_agg(jsonb_build_object(
                'name',i.name,'teeth',i.teeth,'checked',i.quality_checked_at IS NOT NULL,
                'handed',EXISTS(SELECT 1 FROM order_handoff_items a WHERE a.lab_id=o.lab_id AND a.order_id=o.id AND a.item_id=i.id),
                'operations',(SELECT jsonb_agg(jsonb_build_object('name',t.name,'assignee',t.assignee,
                    'due_on',t.agreed_due_on,'finished',t.finished_at IS NOT NULL,'started',t.started_at IS NOT NULL,
                    'paused',EXISTS(SELECT 1 FROM production_task_pauses p WHERE p.task_id=t.id AND p.ended_at IS NULL),
                    'fitting',EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=t.lab_id AND f.order_id=t.order_id
                        AND f.item_id=i.id AND f.position<t.position),
                    'shortage',EXISTS(SELECT 1 FROM dental_production_demands d WHERE d.lab_id=t.lab_id AND d.order_id=t.order_id
                        AND d.id=t.id AND d.required_quantity>d.reserved_quantity),
                    'sample',CASE WHEN i.input_kind IN ('physical','both') THEN NOT dental_samples_ready(o.lab_id,o.id,i.id)
                        WHEN i.input_kind IS NULL AND o.source='physical' THEN NOT EXISTS(SELECT 1 FROM logistics_requests l
                            WHERE l.lab_id=o.lab_id AND l.order_id=o.id AND l.kind='pickup' AND l.status='completed') ELSE false END,
                    'scan',CASE WHEN o.source='digital' AND COALESCE(i.input_kind,'digital') IN ('digital','both') AND t.source_snapshot IS NULL
                        THEN NOT dental_item_source_ready(o.lab_id,o.id,i.id,o.digital_source_ref) ELSE false END
                ) ORDER BY t.position) FROM production_tasks t WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.item_id=i.id)
            ) ORDER BY i.id) FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL
        ) AS items FROM selection o)
    SELECT (SELECT count(*) FROM active) AS count,jsonb_agg(to_jsonb(c)-'pos' ORDER BY c.pos) AS rows FROM cards c",
        $scope)->fetch();
    $last=1+intdiv(max(0,$result['count']-1),20);
    return ['count'=>$result['count'],'page'=>min($page,$last),'rows'=>json_decode($result['rows']??'[]',true,12,JSON_THROW_ON_ERROR)];
}
