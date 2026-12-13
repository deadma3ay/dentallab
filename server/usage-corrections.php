<?php
declare(strict_types=1);

function usageHistory(PDO $db,array $scope): array {
    $rows=query($db,"SELECT c.task_id,c.material_id,c.revision,c.reason,c.created_at,c.before_usage,c.after_usage,m.name AS material,m.unit,
        c.returned,c.consumed,u.name AS author FROM production_usage_corrections c JOIN users u
            ON u.lab_id=c.lab_id AND u.id=c.author_id
        JOIN materials m ON m.lab_id=c.lab_id AND m.id=c.material_id
        WHERE c.lab_id=? AND c.order_id=? ORDER BY c.created_at DESC,c.revision DESC",$scope)->fetchAll();
    foreach ($rows as &$row) {
        foreach (['before_usage','after_usage'] as $name) $row[$name]=json_decode($row[$name],true,8,JSON_THROW_ON_ERROR);
    }
    return $rows;
}

function appliedUsage(PDO $db,array $scope): array {
    return query($db,"SELECT a.lot_id::text AS id,l.label,l.opening_balance,a.quantity,a.cost FROM dental_task_lots a
        JOIN stock_lots l ON l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
        WHERE a.lab_id=? AND a.order_id=? AND a.task_id=? AND a.material_id=? ORDER BY a.lot_id",$scope)->fetchAll();
}

function usageOptions(PDO $db,array $user,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['order_id']??null);
    $lab=$user['lab_id'];
    $scope=[$lab,$order['id'],id($data['task_id']??null)];
    $materialFilter=' AND t.ordinal=0';
    $args=$scope;
    if (isset($data['material_id'])) {
        $materialFilter=' AND t.material_id=?';
        $args[]=id($data['material_id']);
    }
    $task=query($db,"SELECT t.name,t.material_id,t.actual_quantity,t.required_quantity,t.ordinal,
        CASE WHEN t.ordinal=0 AND NOT p.included AND p.billing_unit IN ('gram','ml') THEN p.billing_quantity END AS billed,
        (SELECT coalesce(max(revision),0) FROM production_usage_corrections c
            WHERE c.lab_id=t.lab_id AND c.order_id=t.order_id AND c.task_id=t.id) AS revision
        FROM dental_production_demands t JOIN operations p ON p.lab_id=t.lab_id AND p.order_id=t.order_id AND p.production_task_id=t.id
        WHERE t.lab_id=? AND t.order_id=? AND t.id=? AND t.finished_at IS NOT NULL AND t.material_id IS NOT NULL $materialFilter",$args)->fetch();
    requireValue((bool)$task,'Завершённое задание с привязанным расходом не найдено.',404);
    $id=$task['material_id'];
    $material=stockMaterial($db,$lab,$id);
    $before=appliedUsage($db,[...$scope,$id]);
    requireValue(array_sum(array_column($before,'quantity'))===(int)$task['actual_quantity'],
        'Складские движения и расход задания расходятся. Сначала сверьте журнал партий.',409);
    $lots=query($db,"SELECT l.id::text AS id,l.label,l.opening_balance,l.expires_on,l.remaining,l.unit_cost,l.remaining_cost,
            l.quantity,l.quarantined,l.review_revision,
            COALESCE(l.expires_on<(now() AT TIME ZONE dental_zone(l.lab_id))::date,false) AS expired
        FROM stock_lots l WHERE l.lab_id=? AND l.material_id=? AND (l.remaining>0 OR l.id IN
            (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb)))
        ORDER BY l.expires_on NULLS LAST,l.received_at,l.id",[$lab,$id,json_encode(array_column($before,'id'),JSON_THROW_ON_ERROR)])->fetchAll();
    $previous=array_column($before,'quantity','id');
    $options=[];
    foreach ($lots as $lot) {
        $retained=(int)($previous[$lot['id']]??0);
        $blocked=$lot['quarantined']||($lot['expired']&&$material['block_expired']);
        if (!$blocked||$retained) $options[]=$lot+['blocked'=>$blocked,'retained'=>$retained,
            'maximum'=>$retained+($blocked?0:(int)$lot['remaining'])];
    }
    $result=$task+['order_id'=>$order['id'],'task_id'=>$scope[2],'unit'=>$material['unit'],'material'=>$material['name'],
        'available'=>usableStock($material)-(int)$material['reserved'],'before'=>$before,'lots'=>$options];
    $result['version']=hash('sha256',json_encode($result,JSON_THROW_ON_ERROR));
    return $result;
}

// The API holds the laboratory lock for the whole command. No intermediate
// stock is offered to waiting jobs between the return and the new consumption.
function correctUsage(PDO $db,array $user,array $data): array {
    $state=usageOptions($db,$user,$data);
    requireValue(($data['version']??null)===$state['version'],'Расход или остатки изменились. Обновите партии и повторите сверку.',409);
    $actual=milliQuantity($data['quantity']??null,true);
    requireValue(isset($data['lot_usage']),'Сверьте фактический расход по партиям.');
    $desired=productionLotUsage($state,$data,$actual);
    $reason=text($data,'reason','Причина исправления',240,true);
    if ($state['billed']!==null&&$actual!==(int)$state['billed'])
        requireValue(($data['keep_billing']??false)===true,'Подтвердите, что меняете только складской расход.');
    $lab=$user['lab_id'];
    $mid=$state['material_id'];
    $order=$state['order_id'];
    $task=$state['task_id'];
    $scope=[$lab,$order,$task,$mid];
    $old=array_column($state['before'],null,'id');
    $lots=array_column($state['lots'],null,'id');
    $changes=['usage_return'=>[],'consume'=>[]];
    $available=$state['available'];
    foreach (array_keys($desired+$old) as $lotId) {
        $lot=$lots[$lotId]??null;
        $after=$desired[$lotId]??0;
        requireValue($lot&&$after<=$lot['maximum'],'Партия недоступна или превышен её остаток.',409);
        $delta=$after-$lot['retained'];
        if (!$delta) continue;
        if (!$lot['blocked']) $available-=$delta;
        $kind=$delta<0?'usage_return':'consume';
        $cost=$delta<0?stockCostShare($db,$old[$lotId]['cost'],$lot['retained'],-$delta):stockLotOutflow($db,$lot,$delta);
        $changes[$kind][]=['id'=>$lotId,'quantity'=>abs($delta),'cost'=>$cost];
    }
    requireValue($changes['usage_return']||$changes['consume'],'Расход и партии не изменились.');
    requireValue(!$changes['consume']||$available>=0,'Исправление затрагивает резерв других заданий. Проверьте свободный остаток.',409);
    $moves=['usage_return'=>null,'consume'=>null];
    foreach ($changes as $kind=>$lines) {
        if (!$lines) continue;
        $move=query($db,'INSERT INTO stock_movements(lab_id,order_id,production_task_id,material_id,author_id,kind,quantity,note)
            VALUES (?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$user['id'],$kind,array_sum(array_column($lines,'quantity')),$reason])->fetchColumn();
        $moves[$kind]=$move;
        foreach ($lines as $line) {
            $lot=$lots[$line['id']];
            $return=$kind==='usage_return';
            $qty=$line['quantity'];
            $next=$lot['remaining']+($return?$qty:-$qty);
            requireValue($next>=0&&$next<=$lot['quantity'],'Сверьте остаток партии.',409);
            $remainingCost=$lot['remaining_cost'];
            if ($return&&$line['cost']!==null) {
                $remainingCost??=stockLotValue($lot['quantity'],$lot['unit_cost'])
                    -stockLotValue($lot['quantity']-$lot['remaining'],$lot['unit_cost']);
                $remainingCost+=$line['cost'];
            } elseif ($remainingCost!==null) $remainingCost-=$line['cost'];
            query($db,'UPDATE stock_lots SET remaining=?,remaining_cost=? WHERE lab_id=? AND material_id=? AND id=?',
                [$next,$remainingCost,$lab,$mid,$line['id']]);
            query($db,'INSERT INTO stock_movement_lots(lab_id,material_id,lot_id,movement_id,quantity,cost)
                VALUES (?,?,?,?,?,?)',[$lab,$mid,$line['id'],$move,$qty,$line['cost']]);
        }
    }
    $delta=(int)$state['actual_quantity']-$actual;
    query($db,'UPDATE materials SET stock=stock+? WHERE lab_id=? AND id=?',[$delta,$lab,$mid]);
    if ($state['ordinal']) query($db,'UPDATE production_task_supplies SET actual_quantity=?
        WHERE lab_id=? AND order_id=? AND task_id=? AND material_id=?',[$actual,...$scope]);
    else query($db,'UPDATE production_tasks SET actual_quantity=? WHERE lab_id=? AND order_id=? AND id=?',[$actual,$lab,$order,$task]);
    $after=appliedUsage($db,$scope);
    requireValue(array_sum(array_column($after,'quantity'))===$actual,'Не удалось сверить расход по партиям.',409);
    $revision=(int)$state['revision']+1;
    query($db,'INSERT INTO production_usage_corrections(lab_id,order_id,task_id,material_id,revision,before_usage,after_usage,
        returned,consumed,author_id,reason) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[...$scope,$revision,
        json_encode($state['before'],JSON_THROW_ON_ERROR),json_encode($after,JSON_THROW_ON_ERROR),
        $moves['usage_return'],$moves['consume'],$user['id'],$reason]);
    $allocated=allocateProductionMaterial($db,$user,$mid);
    return ['id'=>$order,'revision'=>$revision,'allocations'=>$allocated];
}
