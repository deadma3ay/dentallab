<?php
declare(strict_types=1);

// All mutations run inside writeWorkspace's lab lock. An estimate consumes
// in-memory capacity only, including operations the team will claim by label.
function assignmentContext(PDO $db,string $lab,array $calendar): array {
    $people=array_column(journalLeadOptions($db,$lab),'name','id');
    $now=(int)query($db,'SELECT ceil(extract(epoch FROM now())/60)::bigint*60')->fetchColumn();
    $timeline=new ReadinessTimeline($now,$calendar,array_keys($people),readinessRates($db,$lab));
    $roads=[];
    $routes=array_column($calendar['roads'],'outbound','branch');
    $versions=array_column($calendar['roads'],'revision','branch');
    if ($routes) foreach (query($db,'SELECT id,opens_at,closes_at,revision FROM clinic_branches
        WHERE lab_id=? AND active AND opens_at IS NOT NULL',[$lab]) as $branch) {
        if (($versions[$branch['id']]??null)===$branch['revision'])
            $roads[$branch['id']]=$branch+['minutes'=>$routes[$branch['id']]];
    }
    return compact('calendar','people','now','timeline','roads');
}

function assignmentPlan(array $context,array $tasks,int $waiting,?string $inspect=null): array {
    if (!$context['calendar']['weekly']||!$context['calendar']['qc'])
        throw new ReadinessPending('Укажите смены и время контроля в календаре производства.');
    $line=clone $context['timeline'];
    $plan=projectWorkload($line,$context['now'],$context['calendar']['qc'],$tasks,$waiting,$inspect);
    $ready=$destinations=[];
    foreach ($tasks as $task) {
        if ($task['handover_mode']!=='delivery') continue;
        $id=$task['order_id'];
        $ready[$id]=max($ready[$id]??0,$plan['checks'][$task['item_id']]);
        $destinations[$id]=$task['branch'];
    }
    foreach ($ready as $id=>$at) {
        $road=$context['roads'][$destinations[$id]??'']??null;
        $plan['arrival'][$id]=$road?$line->delivery($at,$road,$road['minutes']):null;
    }
    return $plan;
}

function assignmentSlot(array $slot): array {
    [$start,$end,$technician,$previous,$delayed]=$slot;
    return ['start'=>readinessLocal($start),'end'=>readinessLocal($end),'technician'=>$technician,
        'load'=>$previous,'waits_for_station'=>$delayed];
}

// Report a missed promise for the selected order or a deterioration for
// another order. An unrelated old delay must not prevent a new assignment.
function assignmentImpact(array $tasks,array $plan,string $order,?array $before): array {
    $impacts=[];
    foreach ($tasks as $task) {
        $id=$task['id'];
        $item=$task['item_id'];
        $end=$plan['placements'][$id][1];
        $limits=[
            ['Этап',$task['agreed_due_on']?$task['agreed_due_on'].'T23:59':null,$end,$before['placements'][$id][1]??null],
            ['Примерка',$task['finish_by']?str_replace(' ','T',substr($task['finish_by'],0,16)):null,$end,$before['placements'][$id][1]??null],
            ['Готовность',$task['due_on']?$task['due_on'].'T23:59':null,$plan['checks'][$item],$before['checks'][$item]??null],
        ];
        if ($task['handover_mode']==='delivery'&&$task['due_on']) {
            $arrival=$plan['arrival'][$task['order_id']]??null;
            if ($arrival) {
                $limits[]=['Доставка',$task['due_on'].'T23:59',$arrival,$before['arrival'][$task['order_id']]??null];
            } elseif ($task['order_id']===$order) {
                $impacts['delivery']=['number'=>$task['number'],'label'=>'Доставка','due'=>$task['due_on'].'T23:59','estimate'=>null];
            }
        }
        foreach ($limits as [$label,$due,$stamp,$previous]) {
            if (!$due||($task['order_id']!==$order&&(!$previous||$stamp<=$previous))) continue;
            $estimate=readinessLocal($stamp);
            if ($estimate<=$due) continue;
            $key=$task['number'].'/'.$label.'/'.$due;
            if (($impacts[$key]['estimate']??'')<$estimate)
                $impacts[$key]=['number'=>$task['number'],'label'=>$label,'due'=>$due,'estimate'=>$estimate];
        }
    }
    return array_values($impacts);
}

function recordTaskAssignment(PDO $db,array $user,array $task,string $person,string $name,string $method,array $snapshot,string $reason=''): void {
    $scope=[$user['lab_id'],$task['order_id'],$task['id']];
    $revision=query($db,'UPDATE production_tasks SET technician_id=?,assignee=?,assignment_revision=assignment_revision+1
        WHERE lab_id=? AND order_id=? AND id=? AND assignment_revision=? AND started_at IS NULL AND finished_at IS NULL
        RETURNING assignment_revision',[$person,$name,...$scope,$task['assignment_revision']])->fetchColumn();
    requireValue((bool)$revision,'Назначение изменилось. Обновите задание.',409);
    query($db,'INSERT INTO production_assignment_history
        (lab_id,order_id,task_id,revision,technician_id,technician_name,method,changed_by,reason,snapshot)
        VALUES (?,?,?,?,?,?,?,?,?,?)',[...$scope,$revision,$person,$name,$method,$user['id'],$reason,
            json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
    notify($db,$scope[0],'task','task:'.$scope[2].':'.$revision,'production',$scope[1],'account',$person);
}

function autoAssignNewTasks(PDO $db,array $user,array $order,array $created): void {
    if (!$created||empty($order['handover_mode'])||!journalPilot($db,$user)) return;
    $lab=$user['lab_id'];
    $calendar=productionCalendar($db,$lab);
    $rules=array_column($calendar['rules']??[],null,'code');
    if (!array_filter(array_column($rules,'automatic'))) return;
    // Finalize a whole proposal before writing. Missing capacity leaves
    // unassigned work in the queue without preventing intake.
    $context=assignmentContext($db,$lab,$calendar);
    try {
        [$tasks,$waiting]=readinessWorkload($db,$lab);
        $plan=assignmentPlan($context,$tasks,$waiting);
        $previous=array_filter($tasks,fn($t)=>!isset($created[$t['id']]));
        $baseline=assignmentPlan($context,$previous,$waiting);
        if (assignmentImpact($tasks,$plan,$order['id'],$baseline)) return;
    } catch (ReadinessPending) {
        return;
    }
    foreach ($tasks as $task) {
        $id=$task['id'];
        $rule=$rules[$task['work_code_id']??'']??null;
        if (empty($created[$id])||empty($rule['automatic'])||$task['order_id']!==$order['id']||
            $task['dispatch']!=='assign'||$task['technician_id']||$task['started_at']||$task['fitting_blocked']) continue;
        $slot=assignmentSlot($plan['placements'][$id]);
        $person=$slot['technician'];
        recordTaskAssignment($db,$user,$task,$person,$context['people'][$person],'rule',
            $slot+['station'=>$rule['station'],'calendar_revision'=>$calendar['revision']]);
    }
}

function assignmentHistory(PDO $db,string $lab,string $id): array {
    return query($db,"SELECT h.revision,h.method,h.changed_at,h.technician_name,h.reason,u.name AS author,
        h.snapshot->>'start' AS start,h.snapshot->>'end' AS end,h.snapshot->>'station' AS station
        FROM production_assignment_history h JOIN users u ON u.lab_id=h.lab_id AND u.id=h.changed_by
        WHERE h.lab_id=? AND h.task_id=? ORDER BY h.revision DESC",[$lab,$id])->fetchAll();
}

function taskDecision(PDO $db,array $user,array $data): array {
    owner($user);
    requireValue(journalPilot($db,$user),'Планирование недоступно.',403);
    $lab=$user['lab_id'];
    $id=id($data['id']??null);
    $row=query($db,"SELECT t.id,t.technician_id,t.work_code_id,t.planned_minutes,t.assignment_revision,t.order_id,
        o.due_on,o.number,t.name,t.agreed_due_on,t.assignee FROM production_tasks t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id AND w.dispatch='assign'
        WHERE t.lab_id=? AND t.id=? AND t.started_at IS NULL AND t.finished_at IS NULL AND i.canceled_at IS NULL
        AND o.handover_mode IS NOT NULL AND o.status IN ('accepted','production','quality')",[$lab,$id])->fetch();
    requireValue((bool)$row,'Задание недоступно для назначения.',404);
    $calendar=productionCalendar($db,$lab);
    $ctx=assignmentContext($db,$lab,$calendar);
    $code=$row['work_code_id'];
    $rule=array_column($calendar['rules']??[],null,'code')[$code]??null;
    $explicit=!empty($data['technician_id'])?id($data['technician_id']):null;
    $allowed=$ctx['timeline']->eligible($code);
    requireValue(!$explicit||in_array($explicit,$allowed,true),'У техника нет действующего допуска. Обновите выбор.',409);
    $options=$impacts=[];
    $reason=$recommended=$slot=null;
    $chosen=$explicit;
    try {
        [$tasks,$waiting]=readinessWorkload($db,$lab);
        $index=array_search($id,array_column($tasks,'id'),true);
        requireValue($index!==false,'Задание изменилось.',409);
        $trial=$tasks;
        $trial[$index]['technician_id']=null;
        $best=assignmentPlan($ctx,$trial,$waiting,$id);
        $recommended=$best['placements'][$id][2];
        $chosen??=$recommended;
        foreach ($best['options'] as [$end,$load,$who,$start,,,,$delay]) {
            $options[$who]=assignmentSlot([$start,$end,$who,$load,$delay]);
        }
        if (!isset($options[$chosen])) throw new ReadinessPending('Нет свободной смены с допуском на дату операции.');
        $trial[$index]['technician_id']=$chosen;
        $projected=$chosen===$recommended?$best:assignmentPlan($ctx,$trial,$waiting);
        $slot=assignmentSlot($projected['placements'][$id]);
        try {
            $before=$row['technician_id']?assignmentPlan($ctx,$tasks,$waiting):$best;
        } catch (ReadinessPending) {
            $before=$best;
        }
        $impacts=assignmentImpact($trial,$projected,$row['order_id'],$before);
    } catch (ReadinessPending $e) {
        $reason=$e->getMessage();
    }
    foreach ($allowed as $person) $options[$person]??=['technician'=>$person];
    foreach ($options as $person=>&$option) $option['name']=$ctx['people'][$person];
    unset($option);
    $decision=['task'=>$row,'choices'=>array_values($options),'selected'=>$chosen,'recommended'=>$recommended,'slot'=>$slot,
        'station'=>$rule['station']??'','automatic'=>$rule['automatic']??false,'impacts'=>$impacts,'reason'=>$reason,
        'calendar_revision'=>$calendar['revision']];
    $decision['version']=hash('sha256',json_encode([$lab,$user['id'],$decision],JSON_THROW_ON_ERROR));
    $decision['history']=assignmentHistory($db,$lab,$id);
    return $decision;
}

function applyTaskDecision(PDO $db,array $user,array $task,array $data): void {
    $decision=taskDecision($db,$user,$data);
    requireValue(hash_equals($decision['version'],text($data,'version','Версия расчёта',64)),
        'Изменились назначение, смены, загрузка или сроки. Обновите расчёт.',409);
    $person=$decision['selected'];
    requireValue($person&&$person!==$task['technician_id'],'Выберите нового исполнителя.');
    $name=array_column($decision['choices'],'name','technician')[$person];
    $reason=text($data,'reason','Причина решения',240,(bool)($decision['reason']||$decision['impacts']||
        $person!==$decision['recommended']||$task['technician_id']));
    productionRate($db,$user['lab_id'],$task['work_code_id'],$person,pieceworkDay());
    recordTaskAssignment($db,$user,$task,$person,$name,'review',($decision['slot']??[])+[
        'station'=>$decision['station'],'calendar_revision'=>$decision['calendar_revision'],
        'impacts'=>$decision['impacts'],'warning'=>$decision['reason']],$reason);
}

// Coordinators see a technical suggestion for their own unassigned steps only.
// Do not expose identifiers, colleagues' schedules, rates or other orders.
function coordinatorAdvice(PDO $db,array $user,array $params): array {
    requireValue($user['role']==='technician'&&journalPilot($db,$user),'Координация недоступна.',403);
    $lab=$user['lab_id'];
    $number=text($params,'number','Номер наряда',12,true);
    requireValue(ctype_digit($number)&&(int)$number<=2147483647,'Укажите номер наряда.');
    $order=query($db,"SELECT o.id FROM dental_order_leads h JOIN orders o ON o.lab_id=h.lab_id AND o.id=h.order_id
        WHERE h.lab_id=? AND h.technician_id=? AND o.number=? AND o.status IN ('accepted','production','quality')",
        [$lab,$user['id'],$number])->fetchColumn();
    requireValue((bool)$order,'Наряд недоступен.',404);
    $rows=[];
    try {
        $context=assignmentContext($db,$lab,productionCalendar($db,$lab));
        [$tasks,$waiting]=readinessWorkload($db,$lab);
        $plan=assignmentPlan($context,$tasks,$waiting);
        $late=assignmentImpact($tasks,$plan,$order,null);
        foreach ($tasks as $task) {
            if ($task['order_id']!==$order||$task['dispatch']!=='assign'||$task['technician_id']||$task['started_at']) continue;
            $slot=assignmentSlot($plan['placements'][$task['id']]);
            $rows[]=['operation'=>$task['name'],'teeth'=>$task['teeth'],'person'=>$context['people'][$slot['technician']],
                'start'=>$slot['start'],'end'=>$slot['end']];
        }
        return ['rows'=>$rows,'late'=>(bool)$late];
    } catch (ReadinessPending) {
        return ['rows'=>[],'reason'=>'Для подбора нужны свободные смены и действующие допуски. Сообщите владельцу.'];
    }
}
