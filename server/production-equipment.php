<?php
declare(strict_types=1);
require_once __DIR__.'/production-calendar.php';

// Use the same station identity as ReadinessTimeline. Projections have no
// right to open an interval. Only work actually taken can hold a machine.
function equipmentKey(string $name): string {
    return mb_strtolower(trim($name));
}

function attachEquipment(PDO $db,array $user,array &$tasks): void {
    $lab=$user['lab_id'];
    $configured=null;
    $ids=[];
    foreach ($tasks as $index=>$t) {
        $name=$t['equipment_name'];
        if (!$t['started_at']&&!$t['finished_at']&&$t['journal_order']&&$t['can_pause_task']&&$t['work_code_id']) {
            $configured??=array_column(productionCalendar($db,$lab)['rules']??[],'station','code');
            $name=$configured[$t['work_code_id']]??'';
            if ($name!=='') $tasks[$index]['start_version']=hash('sha256',$t['start_version']."\n".equipmentKey($name));
        }
        if ($name===null||$name==='') continue;
        $ids[$t['id']]=$index;
        $tasks[$index]['equipment']=['name'=>$name,'held'=>false,'busy'=>false,'retry'=>false,
            'seconds'=>0,'version'=>null,'history'=>[]];
    }
    if (!$ids) return;
    $busy=query($db,'SELECT station_key,task_id FROM equipment_intervals WHERE lab_id=? AND ended_at IS NULL',
        [$lab])->fetchAll(PDO::FETCH_KEY_PAIR);
    $history=query($db,"SELECT e.id,e.task_id,e.started_at,e.ended_at,e.start_kind,e.end_kind,
        s.name AS starter,v.name AS closer,
        floor(sum(extract(epoch FROM COALESCE(e.ended_at,statement_timestamp())-e.started_at))
            OVER(PARTITION BY e.task_id))::bigint AS total
        FROM equipment_intervals e JOIN users s ON s.id=e.started_by AND s.lab_id=e.lab_id
        LEFT JOIN users v ON v.id=e.ended_by AND v.lab_id=e.lab_id
        WHERE e.lab_id=? AND e.task_id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))
        ORDER BY e.started_at DESC,e.id",[$lab,json_encode(array_keys($ids),JSON_THROW_ON_ERROR)]);
    foreach ($history as $row) {
        $eq=&$tasks[$ids[$row['task_id']]]['equipment'];
        if (!$eq['history']) {
            $eq['held']=$row['ended_at']===null;
            $eq['retry']=$row['end_kind']==='pause';
            $eq['seconds']=(int)$row['total'];
            $eq['version']=$row['id'].':'.($row['end_kind']??'open');
        }
        unset($row['task_id'],$row['total'],$row['id']);
        $eq['history'][]=$row;
        unset($eq);
    }
    foreach ($ids as $key=>$i) {
        $eq=&$tasks[$i]['equipment'];
        $holder=$busy[equipmentKey($eq['name'])]??null;
        $eq['busy']=$holder!==null&&$holder!==$key;
        unset($eq);
    }
}

function takeEquipment(PDO $db,array $user,array $scope,string $station,string $kind,?string $at=null): void {
    $saved=query($db,'INSERT INTO equipment_intervals(lab_id,order_id,task_id,station_key,started_by,start_kind,started_at)
        VALUES (?,?,?,?,?,?,COALESCE(?::timestamptz,clock_timestamp())) ON CONFLICT DO NOTHING RETURNING id',
        [...$scope,equipmentKey($station),$user['id'],$kind,$at])->fetchColumn();
    requireValue((bool)$saved,'Оборудование «'.$station.'» уже занято. Обновите задания и дождитесь освобождения.',409);
}

function releaseEquipment(PDO $db,array $user,array $scope,string $kind): void {
    $n=query($db,'UPDATE equipment_intervals SET ended_at=clock_timestamp(),ended_by=?,end_kind=?
        WHERE lab_id=? AND order_id=? AND task_id=? AND ended_at IS NULL',[$user['id'],$kind,...$scope])->rowCount();
    requireValue($n===1,'Интервал оборудования изменился. Обновите задание.',409);
}

// Task pause with release is different from ending machine use early.
// Only the former needs an automatic acquisition on resume or shift acceptance.
function resumeEquipment(PDO $db,array $user,array $scope,string $kind,?string $at=null): void {
    $name=query($db,"SELECT t.equipment_name FROM production_tasks t
        WHERE t.lab_id=? AND t.order_id=? AND t.id=? AND t.equipment_name IS NOT NULL
        AND (SELECT end_kind FROM equipment_intervals e WHERE e.lab_id=t.lab_id AND e.task_id=t.id
        ORDER BY e.started_at DESC,e.id LIMIT 1)='pause'",$scope)->fetchColumn();
    if ($name!==false) takeEquipment($db,$user,$scope,$name,$kind,$at);
}

function equipmentChange(PDO $db,array $user,array $order,array $task,array $data): array {
    $equipment=$task['equipment']??null;
    $scope=[$user['lab_id'],$order['id'],$task['id']];
    requireValue($equipment&&$task['started_at']&&!$task['item_canceled_at'],'Нет оборудования в работе.',409);
    $action=$data['decision']??null;
    if ($action==='release') {
        releaseEquipment($db,$user,$scope,$task['task_paused_at']?'pause':'release');
    } else {
        requireValue($action==='take','Укажите действие.');
        requireActiveProduction($order);
        requireValue(!$task['task_paused_at']&&!$task['no_admission'],'Сначала возобновите задание и проверьте допуск.',409);
        takeEquipment($db,$user,$scope,$equipment['name'],'manual');
    }
    return ['id'=>$task['id']];
}

function finishEquipment(PDO $db,array $user,string $order,?string $task): void {
    $scope=[$user['lab_id'],$order,$task,$task];
    query($db,"UPDATE equipment_intervals e SET ended_at=COALESCE(t.finished_at,clock_timestamp()),ended_by=?,end_kind=?
        FROM production_tasks t WHERE t.lab_id=e.lab_id AND t.id=e.task_id AND e.lab_id=? AND e.order_id=?
        AND (?::uuid IS NULL OR e.task_id=?) AND e.ended_at IS NULL",
        [$user['id'],$task?'finish':'cancel',...$scope]);
    query($db,"UPDATE production_tasks t SET equipment_seconds=(
        SELECT floor(sum(extract(epoch FROM e.ended_at-e.started_at)))::bigint
        FROM equipment_intervals e WHERE e.lab_id=t.lab_id AND e.task_id=t.id)
        WHERE t.lab_id=? AND t.order_id=? AND (?::uuid IS NULL OR t.id=?)
        AND t.equipment_name IS NOT NULL AND t.equipment_seconds IS NULL",$scope);
}
