<?php
declare(strict_types=1);
require_once __DIR__.'/order-leads.php';

// An offer grants no access to the order, CAD files, rates or task commands.
// The assignee changes only when the addressed technician accepts the offer.
function incomingShifts(PDO $db,array $user,array $params): array {
    requireValue($user['role']==='technician','Раздел доступен технику.',403);
    $order=!empty($params['order'])?id($params['order']):null;
    return query($db,"SELECT s.id AS offer,s.order_id,s.task_id AS id,s.from_name,s.requested_at,s.note,s.share_bp,
        t.name AS operation,i.teeth,i.name AS item_name,o.number,o.case_code,o.production_paused_at IS NOT NULL AS paused,
        EXISTS(SELECT 1 FROM production_task_pauses a WHERE a.task_id=t.id AND a.ended_at IS NULL) AS resume,
        10000-s.share_bp-COALESCE((SELECT sum(h.share_bp) FROM production_shift_requests h
            WHERE h.lab_id=s.lab_id AND h.task_id=s.task_id AND h.outcome='accepted'),0) AS remaining
        FROM production_shift_requests s JOIN labs l ON l.id=s.lab_id AND l.journal_enabled
        JOIN orders o ON o.lab_id=s.lab_id AND o.id=s.order_id
        JOIN production_tasks t ON t.lab_id=s.lab_id AND t.order_id=s.order_id AND t.id=s.task_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.id=t.item_id
        WHERE s.lab_id=? AND s.to_id=? AND s.outcome='pending' AND t.finished_at IS NULL AND i.canceled_at IS NULL
        AND o.status IN ('accepted','production','quality') AND s.revision=t.assignment_revision AND s.from_id=t.technician_id
        AND (?::uuid IS NULL OR s.order_id=?) ORDER BY s.requested_at,s.id",
        [$user['lab_id'],$user['id'],$order,$order])->fetchAll();
}

function attachTaskShifts(PDO $db,array $user,array &$tasks): void {
    $ids=[];
    foreach ($tasks as $i=>$t) if ($t['journal_order']&&$t['started_at']&&$t['technician_id']) $ids[$t['id']]=$i;
    if (!$ids) return;
    $credited=[];
    $rows=query($db,"SELECT s.task_id,s.id,s.from_id,s.from_name,s.to_name,s.requested_at,s.resolved_at,s.outcome,
        s.elapsed_seconds,s.share_bp,s.note,s.response,u.name AS author,v.name AS resolved_by
        FROM production_shift_requests s JOIN users u ON u.id=s.requested_by AND u.lab_id=s.lab_id
        LEFT JOIN users v ON v.id=s.resolved_by AND v.lab_id=s.lab_id
        WHERE s.lab_id=? AND s.task_id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))
        ORDER BY s.revision,s.requested_at,s.id",[$user['lab_id'],json_encode(array_keys($ids),JSON_THROW_ON_ERROR)]);
    foreach ($rows as $row) {
        $t=&$tasks[$ids[$row['task_id']]];
        if ($row['outcome']==='accepted') {
            $credited[$row['task_id']][$row['from_id']]=true;
            $row['since']=$t['shift_since']??$t['started_at'];
            $row['seconds']=max(0,(int)$row['elapsed_seconds']-($t['shift_offset']??0));
            $t['shift_id']=$row['id'];
            $t['shift_since']=$row['resolved_at'];
            $t['shift_offset']=(int)$row['elapsed_seconds'];
            $t['shift_allocated']=($t['shift_allocated']??0)+(int)$row['share_bp'];
        } elseif ($row['outcome']==='pending') $t['shift_pending']=$row['id'];
        unset($row['from_id']);
        $t['shifts'][]=$row;
        unset($t);
    }
    $staff=null;
    foreach ($ids as $i) {
        $t=&$tasks[$i];
        if (!$t['finished_at']&&$t['can_pause_task']&&!$t['item_canceled_at']&&
            in_array($t['order_status'],['accepted','production','quality'],true)) {
            $staff??=journalLeadOptions($db,$user['lab_id']);
            $eligible=$t['work_code_id']?array_column($t['crew']??[],'id'):null;
            $t['shift_options']=array_values(array_filter($staff,fn($p)=>$p['id']!==$t['technician_id']&&
                ($eligible===null||in_array($p['id'],$eligible,true))));
            if ($eligible!==null&&!empty($credited[$t['id']]))
                $t['crew']=array_values(array_filter($t['crew'],fn($p)=>!isset($credited[$t['id']][$p['id']])));
        }
        unset($t);
    }
}

function shiftShare(mixed $value,int $allocated): int {
    requireValue((is_string($value)||is_int($value))&&preg_match('/^\d{1,3}([.,]\d{1,2})?$/D',trim((string)$value)),
        'Укажите долю выполненной работы в процентах с точностью до сотых.');
    $bp=money($value);
    requireValue($bp>0&&$allocated+$bp<10000,'Оставьте часть работы принимающему технику.');
    return $bp;
}

// Called inside writeWorkspace under the lab lock. Resolve the specific offer,
// never the latest one by task ID. A declined request cannot be reused.
function productionShift(PDO $db,array $user,array $order,string $id,array $data): array {
    $lab=$user['lab_id'];
    $actor=$user['id'];
    $scope=[$lab,$order['id'],$id];
    $action=$data['decision']??'';
    $owner=$user['role']==='owner';
    requireValue($order['handover_mode']&&journalPilot($db,$user),'Передача смены недоступна.',409);
    $task=query($db,"SELECT t.technician_id,t.assignee,t.assignment_revision,t.work_code_id,t.item_id,
        COALESCE((SELECT sum(s.share_bp) FROM production_shift_requests s WHERE s.lab_id=t.lab_id AND s.task_id=t.id
          AND s.outcome='accepted'),0) AS allocated
        FROM production_tasks t JOIN order_items i ON i.lab_id=t.lab_id AND i.id=t.item_id
        WHERE t.lab_id=? AND t.order_id=? AND t.id=? AND t.started_at IS NOT NULL
          AND t.technician_id IS NOT NULL AND t.finished_at IS NULL AND i.canceled_at IS NULL",$scope)->fetch();
    requireValue((bool)$task,'Начатое задание не найдено.',404);
    $open=query($db,"SELECT * FROM production_shift_requests WHERE lab_id=? AND order_id=? AND task_id=?
        AND outcome='pending' FOR UPDATE",$scope)->fetch();
    $from=$task['technician_id'];
    $code=$task['work_code_id'];
    $revision=(int)$task['assignment_revision'];
    if ($action==='offer') {
        requireValue($owner||$actor===$from,'Передать можно только своё задание.',403);
        requireValue(!$open&&($data['revision']??null)===$revision,'Исполнитель или запрос изменились. Обновите задание.',409);
        requireActiveProduction($order);
        $note=text($data,'note','Что осталось сделать',300,true);
        $to=id($data['to_id']??null);
        $staff=array_column(journalLeadOptions($db,$lab),'name','id');
        requireValue($to!==$from&&isset($staff[$to]),'Выберите другого действующего техника.',409);
        $rate=$share=null;
        if ($code) {
            $share=shiftShare($data['percent']??null,(int)$task['allocated']);
            productionRate($db,$lab,$code,$to,pieceworkDay());
            $rate=productionRate($db,$lab,$code,$from,pieceworkDay())['id'];
        }
        $offer=query($db,'INSERT INTO production_shift_requests
            (lab_id,order_id,task_id,from_id,to_id,revision,from_name,to_name,note,share_bp,rate_id,requested_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$from,$to,$revision,$task['assignee'],
            $staff[$to],$note,$share,$rate,$actor])->fetchColumn();
        notify($db,$lab,'shift_offer','shift:'.$offer,'production',$order['id'],'account',$to);
        return ['id'=>$id,'offer'=>$offer];
    }
    requireValue($open&&$open['id']===($data['offer']??null)&&$open['from_id']===$from&&
        (int)$open['revision']===$revision,'Запрос уже закрыт или изменился. Обновите задания.',409);
    $offer=$open['id'];
    $to=$open['to_id'];
    requireValue($action==='withdraw'?($owner||$actor===$from):($actor===$to&&$user['role']==='technician'),
        'Нельзя ответить за другого сотрудника.',403);
    if ($action==='withdraw'||$action==='decline') {
        $reply=$action==='decline'?text($data,'response','Причина отказа',300,true):'';
        query($db,'UPDATE production_shift_requests SET outcome=?,resolved_by=?,resolved_at=statement_timestamp(),response=?
            WHERE lab_id=? AND id=?',[$action==='withdraw'?'withdrawn':'declined',$actor,$reply,$lab,$offer]);
        if ($action==='decline') notify($db,$lab,'shift_declined','shift-declined:'.$offer,'production',$order['id'],'account',$from);
        return ['id'=>$id,'offer'=>$offer];
    }
    requireValue($action==='accept','Укажите действие.');
    requireActiveProduction($order);
    requireReviewedCadForItems($db,$order,[$task['item_id']]);
    $names=array_column(journalLeadOptions($db,$lab),'name','id');
    requireValue(isset($names[$to]),'Доступ принимающего техника изменился.',409);
    if ($code) {
        productionRate($db,$lab,$code,$to,pieceworkDay());
        requireValue((int)productionRate($db,$lab,$code,$from,pieceworkDay())['id']===(int)$open['rate_id'],
            'Условия выработки изменились. Отзовите запрос и создайте новый.',409);
    }
    $elapsed=ACTIVE_TASK_SECONDS;
    $join=TASK_PAUSE_JOIN;
    $accepted=query($db,"UPDATE production_shift_requests s SET outcome='accepted',resolved_at=statement_timestamp(),
        resolved_by=?,elapsed_seconds=floor($elapsed)::bigint FROM production_tasks t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id $join
        WHERE s.lab_id=? AND s.id=? AND s.task_id=t.id AND s.lab_id=t.lab_id AND s.outcome='pending'
        RETURNING s.resolved_at",[$actor,$lab,$offer])->fetchColumn();
    requireValue((bool)$accepted,'Передача уже закрыта.',409);
    resumeEquipment($db,$user,$scope,'shift',$accepted);
    // If the previous worker paused while waiting, resume at the same instant.
    query($db,"UPDATE production_task_pauses a SET ended_at=?::timestamptz,ended_by=?,outcome='resumed',
        excluded=greatest(interval '0 seconds',?::timestamptz-a.paused_at-(o.production_pause_total-a.order_pause_offset))
        FROM orders o WHERE a.lab_id=o.lab_id AND a.order_id=o.id AND a.lab_id=? AND a.order_id=? AND a.task_id=?
        AND a.ended_at IS NULL",[$accepted,$actor,$accepted,...$scope]);
    $saved=query($db,'UPDATE production_tasks SET technician_id=?,assignee=?,assignment_revision=assignment_revision+1
        WHERE lab_id=? AND order_id=? AND id=? AND assignment_revision=? AND technician_id=? AND finished_at IS NULL',
        [$to,$names[$to],...$scope,$revision,$from])->rowCount();
    requireValue($saved===1,'Исполнитель уже сменился.',409);
    notify($db,$lab,'task','task:'.$id.':'.($revision+1),'production',$order['id'],'account',$to);
    return ['id'=>$id,'offer'=>$offer];
}
