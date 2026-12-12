<?php
declare(strict_types=1);

const PAUSABLE_PRODUCTION_STAGES=['accepted','modeling','production','quality'];
const ACTIVE_PRODUCTION_SECONDS="greatest(0,extract(epoch FROM
    COALESCE(o.production_paused_at,clock_timestamp())-t.started_at-(o.production_pause_total-t.order_pause_offset)))";

// The first open pause freezes both the wall clock and the accumulated order
// pause offset. Closed task intervals exclude only time outside an order pause.
const ACTIVE_TASK_SECONDS="greatest(0,extract(epoch FROM
    COALESCE(p.paused_at,o.production_paused_at,statement_timestamp())-t.started_at
    -(COALESCE(p.order_offset,o.production_pause_total)-t.order_pause_offset)
    -COALESCE(p.excluded,interval '0 seconds')))";
const TASK_PAUSE_JOIN="LEFT JOIN LATERAL (
    SELECT max(a.paused_at) FILTER(WHERE a.ended_at IS NULL) AS paused_at,
        max(a.order_pause_offset) FILTER(WHERE a.ended_at IS NULL) AS order_offset,
        sum(a.excluded) AS excluded,
        jsonb_agg(jsonb_build_object('id',a.id,'reason',a.reason,'paused_at',a.paused_at,'ended_at',a.ended_at,
            'outcome',a.outcome,'author',u.name,'ended_by',v.name) ORDER BY a.paused_at DESC,a.id) AS history
    FROM production_task_pauses a JOIN users u ON u.lab_id=a.lab_id AND u.id=a.paused_by
    LEFT JOIN users v ON v.lab_id=a.lab_id AND v.id=a.ended_by
    WHERE a.lab_id=t.lab_id AND a.order_id=t.order_id AND a.task_id=t.id
) p ON true";
const TECH_TASK_COMMANDS=['production-start','production-finish','production-reserve-request','production-task-pause','production-task-resume','production-shift','production-equipment'];

function closeTaskPauses(PDO $db,array $user,string $orderId,?string $taskId=null): int {
    return query($db,"UPDATE production_task_pauses a SET ended_at=statement_timestamp(),ended_by=?,outcome=?,
        excluded=greatest(interval '0 seconds',statement_timestamp()-a.paused_at-(o.production_pause_total-a.order_pause_offset))
        FROM orders o WHERE a.lab_id=o.lab_id AND a.order_id=o.id AND a.lab_id=? AND a.order_id=?
        AND a.ended_at IS NULL AND (?::uuid IS NULL OR a.task_id=?)",
        [$user['id'],$taskId?'resumed':'canceled',$user['lab_id'],$orderId,$taskId,$taskId])->rowCount();
}

function writeTaskPause(PDO $db,array $user,array $order,array $task,string $action,array $data): array {
    requireActiveProduction($order);
    requireValue((bool)$task['started_at'],'Сначала запустите таймер задания.',409);
    $current=$task['pauses'][0]??null;
    requireValue(($data['last_pause_id']??null)===($current['id']??null),'История пауз изменилась. Обновите задание.',409);
    if ($action==='production-task-pause') {
        requireValue($task['can_pause_task'],'Пауза задания не включена для лаборатории.',403);
        requireValue(!$task['task_paused_at'],'Задание уже на паузе.',409);
        $reason=text($data,'reason','Причина паузы',300,true);
        if (($data['release_equipment']??false)===true) {
            requireValue(!empty($task['equipment']['held']),'Оборудование уже освобождено.',409);
            releaseEquipment($db,$user,[$user['lab_id'],$order['id'],$task['id']],'pause');
        }
        $pause=query($db,'INSERT INTO production_task_pauses(lab_id,order_id,task_id,reason,paused_by,order_pause_offset)
            SELECT lab_id,id,?,?,?,production_pause_total FROM orders WHERE lab_id=? AND id=? RETURNING id',
            [$task['id'],$reason,$user['id'],$user['lab_id'],$order['id']])->fetchColumn();
    } else {
        requireValue($task['task_paused_at']&&closeTaskPauses($db,$user,$order['id'],$task['id'])===1,
            'У задания нет активной паузы.',409);
        $pause=$current['id'];
        if ($task['equipment_name']!==null) resumeEquipment($db,$user,[$user['lab_id'],$order['id'],$task['id']],'resume');
    }
    return ['id'=>$task['id'],'pause_id'=>$pause];
}

function requireActiveProduction(array $order): void {
    requireValue(!$order['production_paused_at'],'Производство на паузе. Сначала возобновите заказ.',409);
}

function writeProductionPause(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(in_array($order['status'],PAUSABLE_PRODUCTION_STAGES,true),
        'Пауза доступна с приёмки до окончания контроля качества.',409);
    if ($action==='production-pause') {
        requireValue(!$order['production_paused_at'],'Производство уже на паузе.',409);
        $reason=text($data,'reason','Причина паузы',300,true);
        query($db,'UPDATE orders SET production_paused_at=clock_timestamp() WHERE lab_id=? AND id=?',[$order['lab_id'],$order['id']]);
        recordProductionPause($db,$user,$order,'paused',$reason);
    } else {
        requireValue((bool)$order['production_paused_at'],'Производство уже возобновлено.',409);
        endProductionPause($db,$user,$order,'resumed');
    }
    return ['id'=>$order['id']];
}

function endProductionPause(PDO $db,array $user,array $order,string $state): void {
    if (!$order['production_paused_at']) return;
    query($db,'UPDATE orders SET production_pause_total=production_pause_total+(clock_timestamp()-production_paused_at),
        production_paused_at=NULL WHERE lab_id=? AND id=?',[$order['lab_id'],$order['id']]);
    recordProductionPause($db,$user,$order,$state,'');
}

function recordProductionPause(PDO $db,array $user,array $order,string $state,string $reason): void {
    $event=query($db,'INSERT INTO order_pause_events(lab_id,order_id,action,reason,author_id,created_at)
        VALUES (?,?,?,?,?,clock_timestamp()) RETURNING id',[$order['lab_id'],$order['id'],$state,$reason,$user['id']])->fetchColumn();
    if ($state!=='canceled') notifyOrder($db,$user,$order['id'],'order_'.$state,'order-pause:'.$event);
}
