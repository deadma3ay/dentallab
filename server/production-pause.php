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
const TECH_TASK_COMMANDS=['production-take-work','production-complete-work','production-start','production-finish','production-reserve-request','production-task-pause','production-task-resume','production-shift','production-equipment','production-time-estimate',
    'production-output','production-run','production-help','production-help-dismiss'];

// The target is expressed on the active timer, so neither kind of pause
// consumes an estimate. Only the newest revision participates in scheduling.
const TASK_ESTIMATE_JOIN="LEFT JOIN LATERAL (
    SELECT v.revision,v.elapsed_seconds,v.minutes,v.recorded_at,v.reason,v.author_id
    FROM production_time_estimates v WHERE v.lab_id=t.lab_id AND v.order_id=t.order_id AND v.task_id=t.id
    ORDER BY v.revision DESC LIMIT 1
) estimate ON true";
const TASK_TARGET_SECONDS='COALESCE(estimate.elapsed_seconds+estimate.minutes*60,t.planned_minutes*60)';

function updateTimeEstimate(PDO $db,array $user,array $task,array $data): array {
    requireValue($task['can_pause_task'],'Уточнение времени недоступно.',403);
    requireValue($task['started_at']&&$task['elapsed_seconds']!==null&&!$task['item_canceled_at'],
        'Время можно уточнить только для начатой работы.',409);
    $current=$task['time_estimate']['revision']??0;
    requireValue(($data['revision']??null)===$current&&($data['last_pause_id']??null)===($task['pauses'][0]['id']??null)
        &&($data['task_paused_at']??null)===$task['task_paused_at']&&($data['order_paused']??null)===$task['order_paused'],
        'Изменились оценка или состояние работы. Обновите задание.',409);
    $minutes=countValue($data['minutes']??null,480);
    $reason=text($data,'reason','Причина уточнения',240,true);
    $saved=query($db,'INSERT INTO production_time_estimates
        (lab_id,order_id,task_id,revision,elapsed_seconds,minutes,reason,author_id)
        VALUES (?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING revision',
        [$user['lab_id'],$task['order_id'],$task['id'],$current+1,$task['elapsed_seconds'],$minutes,$reason,$user['id']])->fetchColumn();
    requireValue((bool)$saved,'Оценка уже изменилась. Обновите задание.',409);
    return ['id'=>$task['id'],'revision'=>$saved];
}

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
    if ($action==='production-task-pause'||$action==='production-help') {
        // Reporting a problem also works in the standard production queue.
        // Only writeTaskHelp supplies this action, after checking assignment.
        requireValue($action==='production-help'||$task['can_pause_task'],'Пауза задания не включена для лаборатории.',403);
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

// The administrator gets productionProgress before this query. The text is
// private to the assigned technician and the owner, even on a scanned tag.
function attachTaskHelp(PDO $db,array $user,array &$tasks,bool $history): void {
    if (!$tasks) return;
    $scope=[$user['lab_id'],'{'.implode(',',array_column($tasks,'id')).'}'];
    $source=$history?'production_task_help':'dental_open_task_help';
    $active=$history?'EXISTS (SELECT 1 FROM dental_open_task_help v WHERE v.id=h.id)':'true';
    $where='';
    if ($user['role']==='technician') {
        $where=' AND h.author_id=?';
        $scope[]=$user['id'];
    }
    $rows=query($db,"SELECT h.task_id,h.id,h.question,h.asked_at,a.name AS author,h.answer,h.answered_at,
        b.name AS responder,h.dismissed_at,$active AS active,
        floor(extract(epoch FROM COALESCE(h.answered_at,h.dismissed_at,statement_timestamp())-h.asked_at)/60)::int AS minutes
        FROM $source h JOIN users a ON a.lab_id=h.lab_id AND a.id=h.author_id
        LEFT JOIN users b ON b.lab_id=h.lab_id AND b.id=h.answered_by
        WHERE h.lab_id=? AND h.task_id=ANY(?::uuid[]) $where ORDER BY h.asked_at DESC,h.id",$scope);
    $positions=array_flip(array_column($tasks,'id'));
    foreach ($rows as $row) {
        $i=$positions[$row['task_id']];
        if ($row['active']) $tasks[$i]['help']=$row;
        elseif ($history) $tasks[$i]['help_history'][]=$row;
    }
}

function writeTaskHelp(PDO $db,array $user,array $order,array $task,string $action,array $data): array {
    $reply=$action==='production-help-reply';
    requireValue($reply?$user['role']==='owner':($user['role']==='technician'&&$task['technician_id']===$user['id']),
        'Вопрос доступен исполнителю и владельцу.',403);
    $lab=$user['lab_id'];
    $scope=[$lab,$order['id'],$task['id']];
    $help=$task['help']??null;
    $stale='Задание или вопрос изменились. Обновите список заданий.';
    requireValue(!$task['item_canceled_at'],'Изделие отменено.',409);
    if ($action==='production-help') {
        requireValue(!$help&&($data['assignment_revision']??null)===$task['assignment_revision']
            &&($data['started']??null)===(bool)$task['started_at']
            &&($data['paused']??null)===(bool)$task['task_paused_at']
            &&($data['last_pause_id']??null)===($task['pauses'][0]['id']??null),$stale,409);
        $question=text($data,'question','Что мешает работе',300,true);
        $pauseId=$task['task_paused_at']?$task['pauses'][0]['id']:null;
        if ($task['started_at']&&!$pauseId) {
            $pause=writeTaskPause($db,$user,$order,$task,'production-help',[
                'reason'=>'Техник обратился к владельцу','last_pause_id'=>$data['last_pause_id']??null,
                'release_equipment'=>$data['release_equipment']??false]);
            $pauseId=$pause['pause_id'];
        }
        $id=query($db,'INSERT INTO production_task_help
            (lab_id,order_id,task_id,author_id,assignment_revision,pause_id,question)
            VALUES (?,?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING id',
            [...$scope,$user['id'],$task['assignment_revision'],$pauseId,$question])->fetchColumn();
        requireValue((bool)$id,$stale,409);
        notify($db,$lab,'task_help','task-help:'.$id,'production',$order['id']);
    } else {
        requireValue($help&&($data['help_id']??null)===$help['id'],$stale,409);
        $id=$help['id'];
        if ($reply) {
            $answer=text($data,'answer','Ответ технику',300,true);
            $updated=query($db,'UPDATE production_task_help SET answer=?,answered_by=?,answered_at=statement_timestamp()
                WHERE lab_id=? AND order_id=? AND task_id=? AND id=? AND answered_at IS NULL AND dismissed_at IS NULL',
                [$answer,$user['id'],...$scope,$id]);
            requireValue($updated->rowCount()===1,$stale,409);
            notify($db,$lab,'task_help_reply','task-help-reply:'.$id,'production',$order['id'],'account',$task['technician_id']);
        } else {
            requireValue(($data['answered']??null)===(bool)$help['answered_at'],$stale,409);
            $updated=query($db,'UPDATE production_task_help SET dismissed_at=statement_timestamp()
                WHERE lab_id=? AND order_id=? AND task_id=? AND id=? AND author_id=? AND dismissed_at IS NULL
                AND answered_at IS NOT DISTINCT FROM ?::timestamptz',[...$scope,$id,$user['id'],$help['answered_at']]);
            requireValue($updated->rowCount()===1,$stale,409);
        }
    }
    return ['id'=>$task['id'],'help_id'=>$id];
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
