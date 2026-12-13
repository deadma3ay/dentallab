<?php
declare(strict_types=1);

const CONTRACT_COMMANDS=['contract-place','contract-receive','contract-cancel'];

function attachContractJobs(PDO $db,array $user,array &$tasks): void {
    if (!$tasks||$user['role']!=='owner') return;
    $ids=[];
    foreach ($tasks as $i=>$task) {
        if (!$task['outsourced']&&!$task['contract_revision']) continue;
        $ids[$task['id']]=$i;
        $tasks[$i]['contract_history']=[];
        if ($task['outsourced']) {
            // Keep the original internal plan only for cancel and restore.
            $tasks[$i]['material_id']=null;
            $tasks[$i]['extra_materials']=[];
            $tasks[$i]['expired_short']=false;
            $tasks[$i]['required_quantity']=0;
            $tasks[$i]['material']=null;
            $tasks[$i]['available_lots']=[];
        }
    }
    if (!$ids) return;
    $rows=query($db,'SELECT j.id,j.task_id,j.supplier_id,j.supplier_name,j.reference,j.model_ref,
        j.due_on,j.due_on < (now() AT TIME ZONE dental_zone(j.lab_id))::date AS overdue,
        j.placed_at,p.name AS placed_by,j.received_at,r.name AS received_by,j.receipt,
        j.canceled_at,c.name AS canceled_by,j.reason,e.planned,e.actual,j.cost_id
        FROM contract_jobs j JOIN order_cost_entries e ON e.lab_id=j.lab_id AND e.order_id=j.order_id AND e.id=j.cost_id
        JOIN users p ON p.id=j.placed_by LEFT JOIN users r ON r.id=j.received_by LEFT JOIN users c ON c.id=j.canceled_by
        WHERE j.lab_id=? AND j.task_id=ANY(?::uuid[]) ORDER BY j.placed_at DESC,j.id DESC',
        [$user['lab_id'],'{'.implode(',',array_keys($ids)).'}']);
    foreach ($rows as $j) {
        $i=$ids[$j['task_id']];
        if ($j['canceled_at']) $tasks[$i]['contract_history'][]=$j;
        else $tasks[$i]['contract']=$j;
    }
}

function ensureNoPendingContract(PDO $db,array $scope): void {
    requireValue(!query($db,'SELECT 1 FROM contract_jobs WHERE lab_id=? AND order_id=?
        AND received_at IS NULL AND canceled_at IS NULL LIMIT 1',$scope)->fetchColumn(),
        'Сначала примите или отмените открытый заказ подрядчику.',409);
}

function writeContractJob(PDO $db,array $user,array $order,array $task,string $action,array $data): array {
    owner($user);
    $scope=[$user['lab_id'],$order['id'],$task['id']];
    [$lab,$oid,$tid]=$scope;
    requireValue(!$task['started_at']&&!$task['finished_at']&&!$task['item_canceled_at']&&$task['billing_included']
        &&$task['work_basis']!=='order','Выберите отдельный неначатый этап, включённый в цену изделия.',409);
    requireValue(($data['contract_revision']??null)===$task['contract_revision'],'Заказ подрядчику изменился. Обновите карточку.',409);
    $job=$task['contract']??null;
    if ($action!=='contract-place') requireValue($job&&!$job['received_at']&&id($data['job_id']??null)===$job['id'],
        'Эту работу уже приняли или отменили.',409);
    if ($action==='contract-cancel') return cancelContractJob($db,$user,$scope,$job,$data);
    requireActiveProduction($order);
    requireValue(!$task['cad_blocked']&&$task['source_ready']&&!$task['prior_open']&&!$task['fitting_blocked']&&!$task['batch_waiting'],
        'Проверьте исходники, предыдущие операции и возврат с примерки.',409);
    if ($action==='contract-receive') {
        requireValue(($data['confirmed']??null)===true,'Подтвердите получение изделия.');
        $actual=money($data['actual']??null);
        $receipt=text($data,'receipt','Основание приёмки',160,true);
        requireValue(query($db,'UPDATE contract_jobs SET received_at=now(),received_by=?,receipt=?
            WHERE lab_id=? AND order_id=? AND task_id=? AND id=? AND received_at IS NULL AND canceled_at IS NULL',
            [$user['id'],$receipt,...$scope,$job['id']])->rowCount()===1,'Заказ уже закрыт.',409);
        requireValue(query($db,'UPDATE order_cost_entries SET actual=? WHERE lab_id=? AND order_id=? AND id=?
            AND voided_at IS NULL AND actual IS NULL',[$actual,$lab,$oid,$job['cost_id']])->rowCount()===1,
            'Сверьте затраты на работу подрядчика.',409);
        query($db,'UPDATE production_tasks SET finished_at=now(),contract_revision=contract_revision+1
            WHERE lab_id=? AND order_id=? AND id=?',$scope);
        query($db,"INSERT INTO operations(lab_id,order_id,name,minutes,rate,included,author_id,billing_unit,
            billing_quantity,billing_amount,production_task_id,contract_job_id) VALUES (?,?,?,0,0,true,?,'fixed',0,0,?,?)",
            [$lab,$oid,$task['name'],$user['id'],$tid,$job['id']]);
        advanceAfterOperation($db,$user,$order);
        return ['id'=>$job['id']];
    }
    requireValue(!$job,'По этому этапу уже есть заказ подрядчику.',409);
    requireValue(($data['start_version']??null)===$task['start_version']
        &&($data['assignment_revision']??null)===$task['assignment_revision']
        &&($data['material_revision']??null)===$task['material_revision'],
        'План или исходники изменились. Обновите задание.',409);
    $supplier=procurementSupplier($db,$lab,id($data['supplier_id']??null));
    $reference=text($data,'reference','Номер заказа подрядчика',80,true);
    $model=text($data,'model_ref','Код модели или комплекта',120,true);
    $due=optionalDate($data,'due_on','Срок получения');
    requireValue($due!==null&&$due>=pieceworkDay(),'Укажите срок получения не раньше сегодняшнего дня.');
    $price=money($data['planned']??null);
    requireValue(($data['confirmed']??false)===true,'Подтвердите передачу изделия.');
    $name=mb_substr($task['name'].' · '.$supplier['name'].' № '.$reference,0,120,'UTF-8');
    $cost=query($db,"INSERT INTO order_cost_entries(lab_id,order_id,category,name,planned,author_id)
        VALUES (?,?,'contractor',?,?,?) RETURNING id",[$lab,$oid,$name,$price,$user['id']])->fetchColumn();
    cancelPendingProductionReserve($db,$user,$oid,$tid,'Этап передан подрядчику.');
    pinTaskDigitalSource($db,$order,$task);
    $jobId=query($db,"INSERT INTO contract_jobs(lab_id,order_id,task_id,supplier_id,supplier_name,reference,model_ref,
        input_snapshot,due_on,cost_id,previous_assignment,placed_by)
        SELECT lab_id,order_id,id,?,?,?,?,source_snapshot,?,?,jsonb_build_object('technician',technician_id,'assignee',assignee,
            'code',work_code_id,'external',outsourced),?
        FROM production_tasks WHERE lab_id=? AND order_id=? AND id=? RETURNING id",
        [$supplier['id'],$supplier['name'],$reference,$model,$due,$cost,$user['id'],...$scope])->fetchColumn();
    query($db,"UPDATE production_tasks SET outsourced=true,technician_id=NULL,work_code_id=NULL,assignee='',
        assignment_revision=assignment_revision+1,material_revision=material_revision+1,contract_revision=contract_revision+1,
        reserved_quantity=0 WHERE lab_id=? AND order_id=? AND id=?",$scope);
    query($db,'UPDATE production_task_supplies SET reserved_quantity=0 WHERE lab_id=? AND order_id=? AND task_id=?',$scope);
    foreach ([$task,...$task['extra_materials']] as $line) {
        if (!$line['material_id']) continue;
        if ($line['reserved_quantity']>0) stockMovement($db,$user,$line['material_id'],$oid,'release',
            (int)$line['reserved_quantity'],'Передано подрядчику · № '.$reference,null,$tid);
        allocateProductionMaterial($db,$user,$line['material_id']);
    }
    if ($order['status']==='accepted') productionStatus($db,$user,$order,'production');
    return ['id'=>$jobId];
}

function cancelContractJob(PDO $db,array $user,array $scope,array $job,array $data): array {
    [$lab,$oid,$tid]=$scope;
    $reason=text($data,'reason','Причина отмены',240,true);
    $prior=query($db,'UPDATE contract_jobs SET canceled_at=now(),canceled_by=?,reason=?
        WHERE lab_id=? AND order_id=? AND task_id=? AND id=? AND received_at IS NULL AND canceled_at IS NULL
        RETURNING previous_assignment',[$user['id'],$reason,...$scope,$job['id']])->fetchColumn();
    requireValue((bool)$prior,'Заказ уже закрыт.',409);
    $before=json_decode($prior,true,4,JSON_THROW_ON_ERROR);
    $tech=$before['technician'];
    $assignee=$before['assignee'];
    if ($tech&&!query($db,"SELECT 1 FROM users WHERE lab_id=? AND id=? AND disabled_at IS NULL AND role='technician'",
        [$lab,$tech])->fetchColumn()) {
        $tech=null;
        $assignee='';
    }
    query($db,'UPDATE order_cost_entries SET voided_at=now(),voided_by=?,void_reason=?
        WHERE lab_id=? AND order_id=? AND id=?',[$user['id'],$reason,$lab,$oid,$job['cost_id']]);
    query($db,'UPDATE production_tasks SET outsourced=?,technician_id=?,assignee=?,work_code_id=?,source_snapshot=NULL,
        assignment_revision=assignment_revision+1,material_revision=material_revision+1,contract_revision=contract_revision+1
        WHERE lab_id=? AND order_id=? AND id=?',[$before['external']?'true':'false',$tech,$assignee,$before['code'],...$scope]);
    $materials=query($db,'SELECT material_id FROM dental_production_demands
        WHERE lab_id=? AND order_id=? AND id=? AND material_id IS NOT NULL',$scope)->fetchAll(PDO::FETCH_COLUMN);
    foreach ($materials as $mid) allocateProductionMaterial($db,$user,$mid);
    return ['id'=>$job['id']];
}
