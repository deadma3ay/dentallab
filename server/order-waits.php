<?php
declare(strict_types=1);

// A coordinator can follow up on a case, never approve a CAD file or answer
// on behalf of the doctor by being assigned to a rule.
const WAIT_KINDS=['question','cad','stock'];
const WAIT_LATEST='SELECT DISTINCT ON (kind) * FROM order_wait_rules WHERE lab_id=? ORDER BY kind,revision DESC';

function waitRules(PDO $db,string $lab): array {
    return query($db,WAIT_LATEST,[$lab])->fetchAll();
}

function setWaitRule(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    requireValue(journalPilot($db,$user),'Журнал отключён.',403);
    $kind=$data['kind']??null;
    $enabled=$data['enabled']??null;
    requireValue(in_array($kind,WAIT_KINDS,true)&&is_bool($enabled),'Укажите причину ожидания и режим.');
    $prior=array_column(waitRules($db,$lab),null,'kind')[$kind]??null;
    $revision=(int)($prior['revision']??0);
    requireValue(($data['revision']??null)===$revision,'Правило изменилось. Обновите список.',409);
    $lead=$backup=$minutes=null;
    if ($enabled) {
        $lead=id($data['lead_id']??null);
        $backup=id($data['backup_id']??null);
        $minutes=countValue($data['minutes']??null,43200);
        $roles=$kind==='stock'?"'owner','storekeeper','purchaser'":"'owner','administrator'";
        $people=query($db,"SELECT DISTINCT root.id FROM users m
            JOIN users root ON root.lab_id=m.lab_id AND root.id=COALESCE(m.login_user_id,m.id)
            WHERE m.lab_id=? AND m.id IN (?,?) AND m.role IN ($roles)
              AND m.disabled_at IS NULL AND root.disabled_at IS NULL",[$lab,$lead,$backup])->fetchAll();
        requireValue(count($people)===2,'Нужны два разных сотрудника с действующим доступом к разделу.');
    } else {
        requireValue(!empty($prior['lead_id']),'Правило уже выключено.',409);
    }
    query($db,'INSERT INTO order_wait_rules(lab_id,kind,revision,lead_id,backup_id,minutes,changed_by)
        VALUES (?,?,?,?,?,?,?)',[$lab,$kind,$revision+1,$lead,$backup,$minutes,$user['id']]);
    return ['revision'=>$revision+1];
}

// Removing a role also revokes rules bound to its login. Re-enabling a
// suspended login must not bring back its previous assignments.
function revokeWaitRules(PDO $db,array $user,string $member): void {
    $lab=$user['lab_id'];
    $scope=[$lab,$member,$member];
    $affected='SELECT id FROM users WHERE lab_id=? AND (id=? OR login_user_id=?)';
    query($db,'WITH affected AS ('.$affected.'), latest AS ('.WAIT_LATEST.')
        INSERT INTO order_wait_rules(lab_id,kind,revision,changed_by)
        SELECT lab_id,kind,revision+1,? FROM latest WHERE lead_id IN (SELECT id FROM affected)
            OR backup_id IN (SELECT id FROM affected)',[...$scope,$lab,$user['id']]);
    query($db,"WITH affected AS ($affected)
        UPDATE order_waits w SET closed_at=clock_timestamp(),closed_reason='access'
        FROM order_wait_rules r WHERE r.lab_id=? AND r.lab_id=w.lab_id AND r.kind=w.kind AND r.revision=w.revision
            AND w.closed_at IS NULL AND (r.lead_id IN (SELECT id FROM affected) OR r.backup_id IN (SELECT id FROM affected))",
        [...$scope,$lab]);
}

// Called under the same lab lock as intake, CAD upload, allocation and
// acceptance. Observe the final allocation only, never a transient shortage.
// The episode stores its opening snapshot. Reuse the same demand calculation
// to show the current shortage without changing its deadline or audit trail.
function waitStockSql(bool $oneOrder=false): string {
    $scope=$oneOrder?' AND t.order_id=?':'';
    return "SELECT t.lab_id,t.order_id,'stock' AS kind,t.material_id AS source_id,m.name||' · не хватает '||
        replace(trim_scale(sum(t.required_quantity-t.reserved_quantity)/1000)::text,'.',',')||' '||m.unit AS detail
        FROM dental_production_demands t JOIN materials m ON m.lab_id=t.lab_id AND m.id=t.material_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        WHERE t.lab_id=?$scope AND t.finished_at IS NULL AND t.reserved_quantity<t.required_quantity
            AND i.canceled_at IS NULL AND i.quality_checked_at IS NULL
        GROUP BY t.lab_id,t.order_id,t.material_id,m.name,m.unit";
}

function syncOrderWaits(PDO $db,string $lab): void {
    if (!query($db,'SELECT 1 FROM order_wait_rules WHERE lab_id=? LIMIT 1',[$lab])->fetchColumn()) return;
    $sources=[
        'question'=>"SELECT q.lab_id,q.order_id,'question'::text AS kind,q.id AS source_id,
            'Запрошены данные у врача'::text AS detail FROM order_clarifications q
            WHERE q.lab_id=? AND q.state='waiting'",
        'cad'=>"SELECT s.lab_id,s.order_id,'cad',v.id,'Версия '||v.version||' · '||s.title
            FROM cad_versions v JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id
            AND s.current_version=v.version WHERE s.order_id IS NOT NULL AND v.lab_id=? AND v.decision='pending'",
        'stock'=>waitStockSql(),
    ];
    $enabled=[];
    foreach (waitRules($db,$lab) as $rule) if ($rule['lead_id']) $enabled[]=$rule['kind'];
    if (!$enabled) {
        query($db,"UPDATE order_waits SET closed_at=clock_timestamp(),closed_reason='disabled'
            WHERE lab_id=? AND closed_at IS NULL",[$lab]);
        return;
    }
    $parts=[];
    foreach ($enabled as $kind) $parts[]=$sources[$kind];
    $sql=implode(" UNION ALL ",$parts);
    $latest=WAIT_LATEST;
    query($db,"WITH rules AS ($latest), active AS (
        SELECT s.*,r.revision,r.minutes FROM ($sql) AS s(lab_id,order_id,kind,source_id,detail)
        JOIN rules r ON r.lab_id=s.lab_id AND r.kind=s.kind
        JOIN orders o ON o.lab_id=s.lab_id AND o.id=s.order_id
        WHERE o.status IN ('new','waiting','accepted','modeling','production','quality')
    ), settled AS (
        UPDATE order_waits w SET closed_at=clock_timestamp(),
            closed_reason=CASE WHEN r.lead_id IS NULL THEN 'disabled' ELSE 'ended' END
        FROM rules r WHERE r.lab_id=w.lab_id AND r.kind=w.kind AND w.closed_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM active a WHERE a.lab_id=w.lab_id AND a.kind=w.kind
            AND a.order_id=w.order_id AND a.source_id=w.source_id)
    ), opened AS (
        INSERT INTO order_waits(lab_id,order_id,kind,source_id,revision,detail,opened_at,deadline)
        SELECT a.lab_id,a.order_id,a.kind,a.source_id,a.revision,a.detail,statement_timestamp(),
            statement_timestamp()+a.minutes*interval '1 minute'
        FROM active a WHERE NOT EXISTS (SELECT 1 FROM order_waits w WHERE w.lab_id=a.lab_id
            AND w.kind=a.kind AND w.order_id=a.order_id AND w.source_id=a.source_id AND w.closed_at IS NULL)
        ON CONFLICT DO NOTHING RETURNING *
    )
    INSERT INTO notifications(lab_id,user_id,type,event_key,target,reference_id,deliver_at,wait_id)
    SELECT w.lab_id,n.member,'wait_'||n.stage||'_'||w.kind,'wait:'||w.id||':'||n.stage,
        CASE WHEN w.kind='stock' THEN 'material' ELSE 'order' END,
        CASE WHEN w.kind='stock' THEN w.source_id ELSE w.order_id END,n.due,w.id
    FROM opened w JOIN rules r ON r.lab_id=w.lab_id AND r.kind=w.kind
    CROSS JOIN LATERAL (VALUES (r.lead_id,'lead',w.opened_at),(r.backup_id,'backup',w.deadline)) n(member,stage,due)",
        [$lab,...array_fill(0,count($enabled),$lab)]);
}

function orderWaitHistory(PDO $db,array $scope,bool $owner=true): array {
    $item=$owner?'w.source_id,w.detail':"CASE WHEN w.kind<>'stock' THEN w.source_id END AS source_id,
        CASE WHEN w.kind<>'stock' THEN w.detail END AS detail";
    $history=query($db,"SELECT w.id,w.kind,$item,w.revision,w.opened_at,w.deadline,
        w.closed_at,w.closed_reason,r.minutes,aa.name AS lead,bb.name AS backup,
        greatest(0,floor(extract(epoch FROM COALESCE(w.closed_at,statement_timestamp())-w.opened_at)/60))::int AS elapsed,
        COALESCE(w.closed_at,statement_timestamp())>=w.deadline AS overdue
        FROM order_waits w JOIN order_wait_rules r USING(lab_id,kind,revision)
        JOIN users a ON a.id=r.lead_id AND a.lab_id=w.lab_id JOIN users b ON b.id=r.backup_id AND b.lab_id=w.lab_id
        JOIN users aa ON aa.id=COALESCE(a.login_user_id,a.id) AND aa.lab_id=w.lab_id
        JOIN users bb ON bb.id=COALESCE(b.login_user_id,b.id) AND bb.lab_id=w.lab_id
        WHERE w.lab_id=? AND w.order_id=? ORDER BY (w.closed_at IS NULL) DESC,
        CASE WHEN w.closed_at IS NULL THEN w.deadline END,
        CASE WHEN w.closed_at IS NULL THEN w.opened_at END,w.opened_at DESC,w.id",$scope)->fetchAll();
    if ($owner) foreach ($history as $key=>$wait) {
        if ($wait['closed_at']||$wait['kind']!=='stock') continue;
        $current??=array_column(query($db,waitStockSql(true),$scope)->fetchAll(),'detail','source_id');
        $history[$key]['current_detail']=$current[$wait['source_id']]??null;
    }
    return $history;
}
