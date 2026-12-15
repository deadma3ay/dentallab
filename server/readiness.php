<?php
declare(strict_types=1);
require_once __DIR__.'/production-calendar.php';
require_once __DIR__.'/readiness-timeline.php';
require_once __DIR__.'/order-supplies.php';

function previewReadiness(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $db->beginTransaction();
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $calendar=productionCalendar($db,$user['lab_id']);
        if (!$calendar['enabled']) return ['enabled'=>false];
        $now=(int)query($db,'SELECT ceil(extract(epoch FROM now())/60)::bigint*60')->fetchColumn();
        $result=['enabled'=>true,'as_of'=>readinessLocal($now),'revision'=>$calendar['revision']];
        try {
            return $result+calculateReadiness($db,$user,$calendar,$now,$data);
        } catch (ReadinessPending $e) {
            return $result+['reason'=>$e->getMessage()];
        }
    } finally {
        $db->rollBack();
    }
}

function readinessInputs(array $data,array $works,int $now,?array $road): array {
    $physical=$scan=false;
    foreach ($works as $work) foreach ($work['inputs'] as $kind) {
        if ($kind==='none') continue;
        if ($kind!=='digital') $physical=true;
        if ($kind!=='physical') $scan=true;
    }
    $zone=LabClock::zone();
    $input=text($data,'available_at','Готовность исходников',16);
    $ready=$now;
    if (($physical||$scan)&&$input!=='') {
        $at=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$input,$zone);
        requireValue($at&&$at->format('Y-m-d\TH:i')===$input,'Проверьте время готовности исходников.');
        $ready=max($ready,$at->getTimestamp());
    }
    $mode=$data['sample_mode']??'';
    $return=$now;
    if ($physical&&$mode==='collect') {
        if (!$road) throw new ReadinessPending('Проверьте время обратной дороги для филиала.');
        if (empty($data['visit_date'])||empty($data['window_to'])) throw new ReadinessPending('Укажите дату и конец окна забора.');
        $day=optionalDate($data,'visit_date','Дата забора');
        $end=calendarClock($data,'window_to');
        $return=(new DateTimeImmutable($day.' '.$end,$zone))->getTimestamp()+60*$road['inbound'];
        if ($return<$now) throw new ReadinessPending('Уточните прошедшее окно забора.');
    } elseif ($physical&&$mode!=='here'&&!$input) {
        throw new ReadinessPending('Укажите, когда все исходники будут доступны в лаборатории.');
    }
    return [$ready,max($ready,$return),$scan&&$input===''];
}

function readinessWorks(PDO $db,string $lab,array $data): array {
    $items=calendarRows($data,'works',20);
    if (!$items) throw new ReadinessPending('Выберите работы из каталога.');
    $templates=$works=[];
    $units=0;
    foreach ($items as $item) {
        $catalog=id($item['catalog_id']??null);
        $row=$templates[$catalog]??=query($db,'SELECT name,journal_kind,production_template,no_input_reason FROM catalog_items
            WHERE lab_id=? AND id=? AND active',[$lab,$catalog])->fetch();
        requireValue((bool)$row,'Работа недоступна.',404);
        $kind=$item['kind']??null;
        $amount=$item['quantity']??0;
        if (!$amount) throw new ReadinessPending('Укажите состав работы.');
        $counted=in_array($kind,['repair','kit'],true);
        $qty=countValue($amount,$counted?100:32);
        requireValue(in_array($row['journal_kind'],['ask',$kind],true)&&match($kind) {
            'single'=>$qty<=20,'bridge'=>$qty>=2,'model'=>$qty===1,'repair','kit'=>true,default=>false,
        },'Проверьте конструкцию и количество.');
        $count=$kind==='single'?$qty:1;
        $units+=$count;
        requireValue($units<=20,'Не более 20 выдаваемых изделий.');
        $steps=json_decode($row['production_template']??'[]',true,8,JSON_THROW_ON_ERROR);
        if (!$steps) throw new ReadinessPending('Не задан маршрут работы «'.$row['name'].'».');
        $works[]=['steps'=>$steps,'factor'=>($kind==='bridge'||$counted)?$qty:1,'inputs'=>journalInputKinds($item,$count,$row['no_input_reason'])];
    }
    return $works;
}

// Use the active queue, including other orders and the shared preparation at the
// start of a batch. All promised work consumes capacity, even when waiting for input.
function readinessWorkload(PDO $db,string $lab): array {
    $elapsed=ACTIVE_TASK_SECONDS;
    $target=TASK_TARGET_SECONDS;
    $estimateJoin=TASK_ESTIMATE_JOIN;
    $tasks=query($db,"SELECT t.id,t.item_id,t.batch_task_id,t.technician_id,t.work_code_id,t.started_at,t.outsourced,
        EXTRACT(EPOCH FROM ((j.due_on+time '23:59') AT TIME ZONE dental_zone(t.lab_id)))::bigint AS vendor_due,
        CASE WHEN t.started_at IS NOT NULL THEN CASE WHEN t.equipment_name IS NOT NULL AND
            (SELECT e.end_kind FROM equipment_intervals e WHERE e.lab_id=t.lab_id AND e.task_id=t.id
                ORDER BY e.started_at DESC,e.id LIMIT 1)='release' THEN '' ELSE COALESCE(t.equipment_name,'') END END AS pinned,
        EXISTS(SELECT 1 FROM equipment_intervals e WHERE e.lab_id=t.lab_id AND e.task_id=t.id AND e.ended_at IS NULL) AS occupied,
        CASE WHEN t.started_at IS NOT NULL THEN ceil(($target-floor($elapsed))/60.0)::int
            ELSE t.planned_minutes END AS minutes,
        i.quality_checked_at,t.order_id,t.agreed_due_on,t.assignment_revision,t.position,t.name,i.teeth,
        o.due_on,o.number,o.handover_mode,CASE WHEN o.result_destination IS NULL THEN o.branch_snapshot->>'id'
            ELSE o.result_destination#>>'{point,id}' END AS branch,w.dispatch,f.finish_by,f.blocked AS fitting_blocked,
        bool_or(t.started_at IS NOT NULL) OVER (PARTITION BY t.order_id) AS running,
        min(least(o.due_on+time '23:59',t.agreed_due_on+time '23:59',f.finish_by))
            OVER (PARTITION BY t.order_id) AS deadline
        FROM production_tasks t JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN contract_jobs j ON j.lab_id=t.lab_id AND j.task_id=t.id AND j.canceled_at IS NULL
        LEFT JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id
        LEFT JOIN dental_fitting_tasks f ON f.lab_id=t.lab_id AND f.task_id=t.id
        $estimateJoin
        LEFT JOIN LATERAL (SELECT max(a.paused_at) FILTER(WHERE a.ended_at IS NULL) AS paused_at,
            max(a.order_pause_offset) FILTER(WHERE a.ended_at IS NULL) AS order_offset,sum(a.excluded) AS excluded
            FROM production_task_pauses a WHERE a.lab_id=t.lab_id AND a.order_id=t.order_id AND a.task_id=t.id) p ON true
        WHERE t.lab_id=? AND t.finished_at IS NULL AND i.canceled_at IS NULL
            AND o.status IN ('accepted','modeling','production','quality')
        ORDER BY occupied DESC,(t.started_at IS NOT NULL) DESC,running DESC,(o.priority='urgent') DESC,deadline,o.number,t.item_id,t.position LIMIT 1501",[$lab])->fetchAll();
    $waiting=(int)query($db,"SELECT count(*) FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
        WHERE i.lab_id=? AND i.quality_checked_at IS NULL AND i.canceled_at IS NULL
        AND o.status IN ('accepted','modeling','production','quality') AND o.planned_production
        AND EXISTS (SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.item_id=i.id)
        AND NOT EXISTS (SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.item_id=i.id AND t.finished_at IS NULL)",[$lab])->fetchColumn();
    if (count($tasks)+$waiting>1500) throw new ReadinessPending('Слишком много открытых заданий для оперативного расчёта.');
    return [$tasks,$waiting];
}

function readinessRates(PDO $db,string $lab): array {
    return query($db,'SELECT work_code_id,technician_id,valid_from,allowed FROM piecework_rates
        WHERE lab_id=? ORDER BY valid_from DESC,id DESC',[$lab])->fetchAll();
}

// Preserve the queue's priority but place each open predecessor first.
// Shared preparation may live on a different item with a larger identifier.
function orderedWorkload(array $tasks): array {
    $steps=$prior=$pending=$ordered=[];
    $byId=array_column($tasks,null,'id');
    foreach ($tasks as $task) $steps[$task['item_id']][$task['position']]=$task['id'];
    foreach ($steps as $row) {
        ksort($row,SORT_NUMERIC);
        $last=null;
        foreach ($row as $id) {
            $prior[$id]=$last;
            $last=$id;
        }
    }
    $place=function(string $id) use (&$place,&$ordered,&$pending,$byId,$prior): void {
        if (isset($ordered[$id])) return;
        if (isset($pending[$id])) throw new ReadinessPending('Проверьте последовательность операций в маршруте.');
        $pending[$id]=true;
        $task=$byId[$id];
        foreach ([$prior[$id],$task['batch_task_id']] as $before)
            if ($before!==null&&isset($byId[$before])) $place($before);
        $ordered[$id]=$task;
        unset($pending[$id]);
    };
    foreach ($tasks as $task) $place($task['id']);
    return array_values($ordered);
}

function projectWorkload(ReadinessTimeline $line,int $now,int $qc,array $tasks,int $waiting,?string $inspect=null): array {
    for ($i=0;$i<$waiting;$i++) $line->place('qc',null,$qc,$now,true);
    $finish=$items=$placements=$options=$checks=[];
    foreach (orderedWorkload($tasks) as $task) {
        if ($task['minutes']<=0) throw new ReadinessPending('Наряд № '.$task['number'].' · '.$task['name'].'. В разделе «Производство» уточните остаток времени или передайте номер технику.');
        $item=$task['item_id'];
        $after=max($now,$items[$item]??0,$finish[$task['batch_task_id']??'']??0);
        if (!empty($task['outsourced'])) {
            // External lead time occupies no bench or technician.
            $end=$task['vendor_due']??($after+$task['minutes']*60);
            if ($end<$now) throw new ReadinessPending('Наряд № '.$task['number'].' · уточните просроченную поставку у подрядчика.');
            $items[$item]=$finish[$task['id']]=max($after,$end);
            $placements[$task['id']]=[$after,$items[$item],null,0,false];
            continue;
        }
        if ($task['id']===$inspect) $options=$line->options(null,$task['work_code_id'],$task['minutes'],$after);
        $slot=$line->place($task['technician_id'],$task['work_code_id'],$task['minutes'],$after,true,$task['pinned']??null);
        $placements[$task['id']]=$slot;
        $end=$slot[1];
        $items[$item]=$finish[$task['id']]=$end;
    }
    asort($items);
    foreach ($items as $item=>$end) $checks[$item]=$line->place('qc',null,$qc,$end,true)[1];
    return ['load'=>['queue'=>count($tasks),'checks'=>$waiting+count($items)],
        'placements'=>$placements,'options'=>$options,'checks'=>$checks];
}

function readinessMaterials(PDO $db,string $lab,array $needs): array {
    if (!$needs) return [];
    $args=array_keys($needs);
    $keys=implode(',',array_fill(0,count($args),'?'));
    $open=PRODUCTION_DEMAND_OPEN;
    $rows=query($db,"SELECT m.id,m.name,m.stock,m.reserved,m.block_expired,
        COALESCE((SELECT sum(t.required_quantity-t.reserved_quantity) FROM dental_production_demands t
            JOIN orders o ON t.lab_id=o.lab_id AND t.order_id=o.id
            WHERE t.lab_id=m.lab_id AND t.material_id=m.id AND $open),0) AS waiting
        FROM materials m WHERE m.lab_id=? AND m.id IN ($keys)",[$lab,...$args])->fetchAll();
    if (count($rows)!==count($needs)) throw new ReadinessPending('Проверьте материалы в маршруте.');
    $lots=query($db,"SELECT material_id,expires_on,quarantined,sum(remaining) AS amount FROM stock_lots
        WHERE lab_id=? AND material_id IN ($keys) AND remaining>0 AND (quarantined OR expires_on IS NOT NULL)
        GROUP BY material_id,expires_on,quarantined",[$lab,...$args])->fetchAll();
    $blocked=[];
    foreach ($lots as $lot) $blocked[$lot['material_id']][]=$lot;
    $available=static function(array $material,string $day) use ($blocked): int {
        $free=(int)$material['stock'];
        foreach ($blocked[$material['id']]??[] as $lot)
            if ($lot['quarantined']||($material['block_expired']&&$lot['expires_on']<$day)) $free-=$lot['amount'];
        return $free;
    };
    $requiredByMaterial=$lastDay=[];
    $reason=null;
    foreach ($rows as $m) {
        $days=$needs[$m['id']];
        krsort($days);
        $required=$m['reserved']+$m['waiting'];
        foreach ($days as $day=>$quantity) {
            $required+=$quantity;
            if ($available($m,$day)<$required) $reason??='К дате операции не хватает доступного материала «'.$m['name'].'».';
        }
        $requiredByMaterial[$m['id']]=$required;
        $lastDay[$m['id']]=array_key_first($days);
    }
    if ($reason===null) return [];
    $confirmed=CONFIRMED_MATERIAL_ARRIVAL;
    $arrivals=query($db,"SELECT b.expected_on,p.material_id,sum(p.quantity-p.received) AS amount
        FROM purchase_orders p JOIN purchase_batches b ON b.lab_id=p.lab_id AND b.id=p.batch_id
        WHERE p.lab_id=? AND p.material_id IN ($keys) AND $confirmed
        GROUP BY b.expected_on,p.material_id ORDER BY b.expected_on",[$lab,...$args])->fetchAll();
    $byDate=$incoming=[];
    foreach ($arrivals as $line) $byDate[$line['expected_on']][$line['material_id']]=(int)$line['amount'];
    // Compare the entire draft, including other materials that could expire
    // while it waits. Reserve prior commitments before considering this draft.
    foreach ($byDate as $day=>$delivery) {
        foreach ($delivery as $id=>$amount) $incoming[$id]=($incoming[$id]??0)+$amount;
        foreach ($rows as $m) {
            $id=$m['id'];
            if ($available($m,max($day,$lastDay[$id]))+($incoming[$id]??0)<$requiredByMaterial[$id]) continue 2;
        }
        return ['reason'=>$reason,'material_expected_on'=>$day];
    }
    return ['reason'=>$reason,'material_expected_on'=>null];
}

function calculateReadiness(PDO $db,array $user,array $calendar,int $now,array $data): array {
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $lab=$scope[0];
    $delivery=$data['handover_mode']??null;
    requireValue(in_array($delivery,['self','delivery'],true),'Укажите, как выдать работу.');
    $branch=$road=null;
    if (!empty($data['branch'])) {
        $branch=query($db,'SELECT id,opens_at,closes_at,revision FROM clinic_branches
            WHERE lab_id=? AND clinic_id=? AND id=? AND active',[...$scope,id($data['branch'])])->fetch();
        requireValue((bool)$branch,'Проверьте филиал.',404);
        foreach ($calendar['roads'] as $candidate)
            if ($candidate['branch']===$branch['id']&&$candidate['revision']===$branch['revision']) $road=$candidate;
    }
    $works=readinessWorks($db,$lab,$data);
    [$inputs,$sample,$assumeScan]=readinessInputs($data,$works,$now,$road);
    $staff=array_column(journalLeadOptions($db,$lab),'id');
    $rates=readinessRates($db,$lab);
    $timeline=new ReadinessTimeline($now,$calendar,$staff,$rates);
    $qc=$calendar['qc'];
    $load=projectWorkload($timeline,$now,$qc,...readinessWorkload($db,$lab))['load'];
    $batches=$needs=$stages=$ends=[];
    $minutes=0;
    $unit=0;
    foreach ($works as $work) foreach ($work['inputs'] as $kind) {
        $unit++;
        $after=match($kind) {'none'=>$now,'digital'=>$inputs,default=>$sample};
        foreach ($work['steps'] as $step) {
            $code=$step['work_code_id']??null;
            $shared=($step['work_basis']??null)==='order';
            if ($shared&&isset($batches[$code])) {
                [$prior,$finished]=$batches[$code];
                if ($step!=$prior) throw new ReadinessPending('Сверьте норматив общей подготовки в шаблонах.');
                $after=max($after,$finished);
                continue;
            }
            if (!empty($step['outsourced'])) {
                $start=$after;
                $after+=$step['minutes']*60;
                $stages[]=['unit'=>$unit,'name'=>$step['name'].' · подрядчик','minutes'=>$step['minutes'],'days'=>intdiv($step['minutes'],1440),
                    'start'=>readinessLocal($start),'end'=>readinessLocal($after)];
                continue;
            }
            $factor=$shared?1:$work['factor'];
            $duration=($step['minutes']??0)*$factor;
            [$start,$after]=$timeline->place($step['technician_id']??null,$code,$duration,$shared?max($after,$sample):$after);
            if ($shared) $batches[$code]=[$step,$after];
            $day=readinessTime($after)->format('Y-m-d');
            foreach ([$step,...($step['extra_materials']??[])] as $supply) {
                $mid=$supply['material_id']??null;
                if (!$mid) continue;
                $needs[$mid][$day]=($needs[$mid][$day]??0)+$factor*$supply['quantity'];
            }
            $minutes+=$duration;
            $stages[]=['unit'=>$shared?0:$unit,'name'=>$step['name'],'minutes'=>$duration,
                'start'=>readinessLocal($start),'end'=>readinessLocal($after)];
        }
        $ends[$unit]=$after;
    }
    $shortage=readinessMaterials($db,$lab,$needs);
    if ($shortage) return $shortage;
    asort($ends);
    $ready=$now;
    foreach ($ends as $index=>$after) {
        [$start,$end]=$timeline->place('qc',null,$qc,$after);
        $stages[]=['unit'=>$index,'name'=>'Контроль качества','minutes'=>$qc,
            'start'=>readinessLocal($start),'end'=>readinessLocal($end)];
        $ready=max($ready,$end);
    }
    usort($stages,static fn($a,$b)=>strcmp($a['start'],$b['start']));
    $result=$load+['stages'=>$stages,'minutes'=>$minutes+$unit*$qc,'ready_at'=>readinessLocal($ready),
        'inputs_at'=>readinessLocal($sample),'assume_scan'=>$assumeScan];
    if ($delivery==='delivery') {
        if (isset($data['delivery_to'])) {
            $to=$data['delivery_to'];
            if (!is_array($to)||($to['kind']??null)!=='branch')
                return $result+['reason'=>'Для разового адреса согласуйте время в пути и вручения отдельно.'];
            if (empty($to['id'])) return $result+['reason'=>'Выберите филиал доставки.'];
            $branch=query($db,'SELECT id,opens_at,closes_at,revision FROM clinic_branches
                WHERE lab_id=? AND clinic_id=? AND id=? AND active',[...$scope,id($to['id'])])->fetch();
            if (!$branch||$branch['revision']!==($to['revision']??null))
                return $result+['reason'=>'Сверьте филиал доставки.'];
            $road=null;
            foreach ($calendar['roads'] as $candidate)
                if ($candidate['branch']===$branch['id']&&$candidate['revision']===$branch['revision']) $road=$candidate;
        }
        if (!$branch||!$branch['opens_at']) return $result+['reason'=>'Укажите филиал с часами приёма для доставки.'];
        if (!$road) return $result+['reason'=>'Проверьте время в пути до филиала.'];
        $arrival=$timeline->delivery($ready,$branch,$road['outbound']);
        if (!$arrival) return $result+['reason'=>'Не удалось совместить отправку и окно приёма филиала.'];
        $result+=['road_minutes'=>$road['outbound'],'delivery_at'=>readinessLocal($arrival)];
    }
    return $result;
}
