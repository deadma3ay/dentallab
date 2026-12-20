<?php
declare(strict_types=1);
require_once __DIR__.'/order-supplies.php';
require_once __DIR__.'/production-lots.php';
require_once __DIR__.'/cad-status.php';
require_once __DIR__.'/manufacturing.php';
require_once __DIR__.'/contract-work.php';
require_once __DIR__.'/production-shifts.php';
require_once __DIR__.'/production-equipment.php';
require_once __DIR__.'/task-supplies.php';
require_once __DIR__.'/material-options.php';
require_once __DIR__.'/production-review.php';
require_once __DIR__.'/quality-queue.php';
require_once __DIR__.'/piecework.php';
require_once __DIR__.'/accrual.php';

function normalizeProductionSteps(PDO $db,array $user,mixed $steps): array {
    requireValue(is_array($steps)&&array_is_list($steps)&&count($steps)<=12,'Добавьте до 12 операций.');
    $template=[];
    foreach($steps as $step) {
        requireValue(is_array($step),'Проверьте данные операции.');
        if (($step['outsourced']??false)===true) {
            requireValue(empty($step['technician_id'])&&empty($step['work_code_id'])&&empty($step['material_id'])
                &&empty($step['extra_materials'])&&($step['billing_included']??true)===true,
                'Для внешнего этапа уберите назначение техника, складские материалы и отдельный тариф.');
            $template[]=['name'=>text($step,'name','Операция',120,true),'outsourced'=>true,
                'assignee'=>'','technician_id'=>null,'material_id'=>null,'extra_materials'=>[],'quantity'=>0,
                'minutes'=>countValue($step['days']??null,365)*1440,'billing_included'=>true,
                'billing_unit'=>'fixed','billing_rate'=>0,'labor_cost_hour'=>0,'equipment_cost_hour'=>0];
            continue;
        }
        $materialId=text($step,'material_id','Материал',36);
        $material=$materialId!==''?stockMaterial($db,$user['lab_id'],id($materialId)):null;
        $included=($step['billing_included']??true)===true;
        $unit=$included?'minute':operationBillingUnit($step);
        if (in_array($unit,['gram','ml'],true))
            requireValue(($material['unit']??null)===OPERATION_BILLING_UNITS[$unit],
                'Для тарифа по расходу выберите складской материал с той же единицей учёта.');
        $technician=null;
        if (($step['technician_id']??'')!=='') {
            $technician=query($db,"SELECT id,name FROM users WHERE lab_id=? AND id=? AND role='technician' AND disabled_at IS NULL",
                [$user['lab_id'],id($step['technician_id'])])->fetch();
            requireValue((bool)$technician,'Техник не найден.',404);
        }
        $template[]=normalizePiecework($db,$user,$step,count($template),count($steps))+['name'=>text($step,'name','Операция',120,true),
            'assignee'=>$technician['name']??text($step,'assignee','Исполнитель',100),'technician_id'=>$technician['id']??null,
            'minutes'=>countValue($step['minutes']??null,480),
            'material_id'=>$material['id']??null,
            'extra_materials'=>normalizeTaskSupplies($db,$user['lab_id'],$step,$material['id']??null),
            'quantity'=>$material?milliQuantity($step['quantity']??null):0,
            'labor_cost_hour'=>optionalCost($step,'labor_cost_hour'),
            'equipment_cost_hour'=>optionalCost($step,'equipment_cost_hour'),
            'billing_unit'=>$unit,'billing_included'=>$included,'billing_rate'=>$included?0:money($step['billing_rate']??null)]
            +replacementRule($db,$user['lab_id'],$step,$material);
    }
    return $template;
}

function saveProductionTemplate(PDO $db,array $user,array $data): array {
    owner($user);
    $template=normalizeProductionSteps($db,$user,$data['steps']??null);
    $scope=[$user['lab_id'],id($data['id']??null)];
    $row=query($db,"SELECT production_revision,quality_checks,
        (jsonb_path_exists(production_template,'$[*].replacement_ids')
         OR jsonb_path_exists(production_template,'$[*].extra_materials[*].replacement_ids')) AS restricted
        FROM catalog_items WHERE lab_id=? AND id=? FOR UPDATE",$scope)->fetch();
    requireValue((bool)$row,'Позиция каталога не найдена.',404);
    $checks=$row['quality_checks'];
    if (array_key_exists('quality_checks',$data)||isset($data['production_revision'])||$row['restricted']) {
        requireValue(($data['production_revision']??null)===$row['production_revision'],
            'Шаблон уже изменён. Обновите страницу и сверьте операции и контроль.',409);
        if (array_key_exists('quality_checks',$data))
            $checks=json_encode(normalizeQualityChecks($data['quality_checks']),JSON_THROW_ON_ERROR);
    }
    return query($db,'UPDATE catalog_items SET production_template=?,quality_checks=?,production_revision=production_revision+1
        WHERE lab_id=? AND id=? RETURNING id,production_revision',[json_encode($template,JSON_THROW_ON_ERROR),$checks,...$scope])->fetch();
}

function buildProductionPlan(PDO $db,array $user,array $order,bool $required=false,?string $itemId=null,array $manualSteps=[],array $extraChecks=[],array $onlyItems=[]): void {
    $scope=[$user['lab_id'],$order['id']];
    $lines=query($db,'SELECT i.id,i.name,i.quantity,i.no_charge,c.production_template,c.quality_checks FROM order_items i
        LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL
        AND NOT EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id)
        ORDER BY i.id',$scope)->fetchAll();
    if ($onlyItems) $lines=array_values(array_filter($lines,static fn(array $line): bool=>in_array((string)$line['id'],$onlyItems,true)));
    if ($itemId!==null) {
        $lines=array_values(array_filter($lines,static fn(array $line): bool=>(string)$line['id']===$itemId));
        requireValue($lines!==[],'Позиция уже запланирована или недоступна.',409);
    }
    $simple=$order['source']==='none'&&!$order['handover_mode']&&!$order['warranty'];
    $stepsByLine=[];
    foreach($lines as $line) {
        $steps=$itemId===null?json_decode($line['production_template']??'[]',true,8,JSON_THROW_ON_ERROR):$manualSteps;
        if (!$steps&&$simple) $steps=[['name'=>'Изготовление','assignee'=>'','minutes'=>1]];
        if ($simple) foreach ($steps as &$step) {
            $step['material_id']=null;
            $step['quantity']=0;
            $step['extra_materials']=[];
            $step['billing_included']=true;
            $step['billing_rate']=0;
            $step['labor_cost_hour']=$step['equipment_cost_hour']=null;
        }
        unset($step);
        if ($steps!==[]) $stepsByLine[$line['id']]=$steps;
    }
    if ($stepsByLine===[]) {
        requireValue(!$required,'Нет незапланированных позиций с шаблоном производства.',409);
        return;
    }
    if (!$order['planned_production']) requireValue(!(bool)query($db,'SELECT 1 FROM operations WHERE lab_id=? AND order_id=? LIMIT 1',$scope)->fetchColumn()
        && !(bool)query($db,'SELECT 1 FROM stock_reservations WHERE lab_id=? AND order_id=? AND quantity>0 LIMIT 1',$scope)->fetchColumn()
        && !activeTimer($db,...$scope),'У заказа уже есть ручные операции или резерв.',409);
    query($db,'UPDATE orders SET planned_production=true WHERE lab_id=? AND id=?',$scope);
    $materials=[];
    $assigned=[];
    $batches=[];
    $created=[];
    foreach($lines as $line) {
        $batch=null;
        if (!empty($stepsByLine[$line['id']])) {
            $checks=json_decode($line['quality_checks']??'[]',true,4,JSON_THROW_ON_ERROR);
            if ($extraChecks) $checks=normalizeQualityChecks([...$checks,...$extraChecks],48);
            if ($checks) query($db,'UPDATE order_items SET quality_checks=? WHERE lab_id=? AND order_id=? AND id=?',
                [json_encode($checks,JSON_THROW_ON_ERROR),...$scope,$line['id']]);
        }
        foreach($stepsByLine[$line['id']]??[] as $position=>$step) {
            if (!empty($order['handover_mode'])&&!$order['warranty'])
                requireValue($step['billing_included']??true,'В наряде журнала стоимость операций уже включена в цену изделия.',409);
            $workCode=$step['work_code_id']??null;
            $shared=($step['work_basis']??null)==='order';
            $factor=$shared?1:$line['quantity'];
            if ($shared) {
                if (!isset($batches[$workCode])) {
                    $existing=query($db,'SELECT id FROM production_tasks WHERE lab_id=? AND order_id=? AND work_code_id=?
                        AND rework_of IS NULL',[...$scope,$workCode])->fetchColumn();
                    if ($existing) $batches[$workCode]=[$existing,$step];
                }
                if (isset($batches[$workCode])) {
                    [$batch,$prior]=$batches[$workCode];
                    requireValue($prior==$step,'Сверьте норматив и исполнителя общей подготовки в шаблонах.',409);
                    continue;
                }
            }
            $material=$step['material_id'];
            if ($material&&!array_key_exists($material,$materials))
                $materials[$material]=plannedMaterialUnitCost($db,$scope[0],$material);
            $candidate=$step['technician_id']??null;
            if ($candidate!==null&&!array_key_exists($candidate,$assigned)) {
                $assigned[$candidate]=query($db,"SELECT id FROM users WHERE lab_id=? AND id=?
                    AND role='technician' AND disabled_at IS NULL",[$scope[0],$candidate])->fetchColumn()?:null;
            }
            $technician=$candidate!==null?$assigned[$candidate]:null;
            $assignee=$candidate===null||$technician!==null?$step['assignee']:'';
            $task=query($db,'INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,assignee,technician_id,planned_minutes,
                material_id,required_quantity,billing_unit,billing_rate,billing_included,labor_cost_hour,equipment_cost_hour,material_cost_unit,
                work_code_id,batch_task_id,material_options,outsourced)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$line['id'],$position,$step['name'],$assignee,
                    $technician,$step['minutes']*(!empty($step['outsourced'])?1:$factor),$material,
                    $step['quantity']*$factor,$step['billing_unit']??'minute',$step['billing_rate']??0,
                    $order['warranty']||$line['no_charge']||($step['billing_included']??true)?'true':'false',
                    $step['labor_cost_hour']??null,$step['equipment_cost_hour']??null,$material?$materials[$material]:null,
                    $workCode,$batch,materialSnapshot($step),!empty($step['outsourced'])?'true':'false'])->fetchColumn();
            $created[$task]=$candidate===null&&$workCode!==null;
            foreach ($step['extra_materials']??[] as $index=>$supply) {
                $mid=$supply['material_id'];
                if (!array_key_exists($mid,$materials)) $materials[$mid]=plannedMaterialUnitCost($db,$scope[0],$mid);
                addTaskSupply($db,$scope,$task,$mid,$index+1,$supply['quantity']*$factor,$materials[$mid],materialSnapshot($supply));
            }
            if ($shared) {
                $batches[$workCode]=[$task,$step];
                $batch=$task;
            }
            if ($technician!==null)
                notify($db,$scope[0],'task','task:'.$task,'production',$order['id'],'account',$technician);
        }
    }
    foreach(array_keys($materials) as $material) allocateProductionMaterial($db,$user,$material,false);
    if (in_array(true,$created,true)) autoAssignNewTasks($db,$user,$order,$created);
}

function unplannedProductionOrders(PDO $db,array $user): array {
    owner($user);
    return query($db,"SELECT o.id,o.number,o.title,o.due_on,o.priority,
        count(i.id) AS item_count,count(i.id) FILTER (WHERE planned.item_id IS NULL) AS unplanned_count,
        count(i.id) FILTER (WHERE planned.item_id IS NULL AND i.catalog_item_id IS NULL) AS manual_items,
        count(i.id) FILTER (WHERE planned.item_id IS NULL AND i.catalog_item_id IS NOT NULL
            AND COALESCE(c.production_template,'[]'::jsonb)='[]'::jsonb) AS missing_templates,
        NOT o.planned_production AND (EXISTS(SELECT 1 FROM operations a WHERE a.lab_id=o.lab_id AND a.order_id=o.id)
            OR EXISTS(SELECT 1 FROM stock_reservations s WHERE s.lab_id=o.lab_id AND s.order_id=o.id AND s.quantity>0)
            OR EXISTS(SELECT 1 FROM operation_timers t WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.ended_at IS NULL)) AS manual_work
        FROM orders o
        JOIN order_items i ON i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL
        LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        LEFT JOIN LATERAL (SELECT t.item_id FROM production_tasks t
            WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id LIMIT 1) planned ON true
        WHERE o.lab_id=? AND (o.status='accepted' OR (o.planned_production AND o.status='production'))
        GROUP BY o.id HAVING count(i.id) FILTER (WHERE planned.item_id IS NULL)>0
        ORDER BY (o.priority='urgent') DESC,o.due_on,o.number LIMIT 100",[$user['lab_id']])->fetchAll();
}

function productionMaterialQueue(PDO $db,string $lab,string $material): array {
    return query($db,"SELECT t.id,t.order_id,t.technician_id,t.material_revision,t.name,t.started_at,t.reserved_quantity,
        o.number,t.required_quantity-t.reserved_quantity AS missing FROM dental_production_demands t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        WHERE t.lab_id=? AND t.material_id=? AND ".PRODUCTION_DEMAND_OPEN."
        ORDER BY ".PRODUCTION_ALLOCATION_ORDER,[$lab,$material])->fetchAll();
}

function allocateProductionMaterial(PDO $db,array $user,string $material,bool $notifyTechnicians=true,?string $silentTask=null): array {
    $lab=$user['lab_id'];
    $row=stockMaterial($db,$lab,$material);
    $available=max(0,usableStock($row)-(int)$row['reserved']);
    $tasks=productionMaterialQueue($db,$lab,$material);
    $allocated=[];
    foreach($tasks as $task) {
        $amount=min($available,(int)$task['missing']);
        if ($amount===0) break;
        adjustTaskHold($db,$lab,$task['id'],$material,$amount);
        stockMovement($db,$user,$material,$task['order_id'],'reserve',$amount,'Резерв по производственному заданию',null,$task['id']);
        $order=$task['order_id'];
        $allocated[$order]??=['id'=>$order,'number'=>(int)$task['number'],'quantity'=>0];
        $allocated[$order]['quantity']+=$amount;
        if ($notifyTechnicians&&$task['id']!==$silentTask&&$task['technician_id']&&$amount===(int)$task['missing']
            &&!query($db,'SELECT 1 FROM dental_production_demands WHERE lab_id=? AND id=?
                AND reserved_quantity<required_quantity LIMIT 1',[$lab,$task['id']])->fetchColumn())
            notify($db,$lab,'task_material_reserved','task-material-reserved:'.$task['id'].($task['material_revision']?':'.$task['material_revision']:''),'production',
                $order,'account',$task['technician_id']);
        $available-=$amount;
    }
    refreshPurchaseDraft($db,$lab,$material);
    return array_values($allocated);
}

// The front desk only needs the availability of an operation. Never forward a
// raw task, an estimate, the stock ledger, pay or the names of other crew.
function productionProgress(array $tasks): array {
    $result=[];
    $keys=array_flip(['order_paused','fitting_blocked','fitting_status','cad_blocked','cad_needs_replacement','expired_short',
        'samples_ready','input_kind','batch_waiting','source_ready','prior_open','work_dispatch','no_admission']);
    foreach ($tasks as $task) {
        if ($task['finished_at']||$task['item_canceled_at']||$task['outsourced']) continue;
        $blocked=array_intersect_key($task,$keys);
        $blocked['equipment_busy']=!empty($task['equipment']['busy']);
        foreach ([$task,...$task['extra_materials']] as $material) {
            if ($material['material_id']&&$material['required_quantity']-($material['run_quantity']??0)>$material['reserved_quantity']) {
                $blocked['material_short']=true;
                break;
            }
        }
        $result[$task['id']]=$blocked;
    }
    return $result;
}

function productionTasks(PDO $db,array $user,?string $order=null,bool $queueOnly=false,string $tag='',bool $needsEstimate=false,
    bool $progressOnly=false,string $worker='',string $search=''): array {
    if ($progressOnly) {
        requireValue($order!==null&&!$queueOnly&&$tag===''&&canManageClinic($user),'Карточка недоступна.',403);
    } else requireValue(in_array($user['role'],['owner','technician'],true)||
        ($user['role']==='administrator'&&$order!==null&&!$queueOnly&&$tag===''),
        'Раздел доступен сотрудникам лаборатории.',403);
    $where=$order?'AND o.id=?':'';
    $scope=$order ? [$user['lab_id'],$order] : [$user['lab_id']];
    if ($queueOnly||$progressOnly) $where.=" AND o.status IN ('accepted','modeling','production','quality')
        AND t.finished_at IS NULL AND i.canceled_at IS NULL";
    else $where.=' AND (i.canceled_at IS NULL OR t.started_at IS NOT NULL OR t.finished_at IS NOT NULL)';
    if ($user['role']==='technician') {
        $where.=' AND (t.technician_id=?';
        $scope[]=$user['id'];
        if ($tag!=='') {
            $where.=" OR (t.technician_id IS NULL AND t.started_at IS NULL AND t.finished_at IS NULL AND w.dispatch='scan'
                AND (SELECT journal_enabled FROM labs WHERE id=t.lab_id)
                AND (SELECT r.allowed FROM piecework_rates r WHERE r.lab_id=t.lab_id AND r.work_code_id=w.id
                    AND r.technician_id=? AND r.valid_from<=(now() AT TIME ZONE dental_zone(r.lab_id))::date
                    ORDER BY r.valid_from DESC,r.id DESC LIMIT 1))";
            $scope[]=$user['id'];
        }
        $where.=')';
    }
    if ($tag!=='') {
        $tag=mb_strtoupper($tag);
        $itemFilter=null;
        if (preg_match('/^LEGACY:([А-ЯЁA-Z0-9][А-ЯЁA-Z0-9._\/-]{0,79})$/uD',$tag,$match)) {
            // Only a confirmed transfer establishes a legacy alias. Resolve
            // ambiguity lab-wide before applying technician visibility.
            $ids=query($db,'SELECT DISTINCT tr.order_id FROM trial_work_transfers tr
                JOIN trial_archive_orders a ON a.lab_id=tr.lab_id AND a.batch_number=tr.batch_number AND a.external_key=tr.external_key
                WHERE tr.lab_id=? AND (upper(a.legacy_number)=? OR upper(tr.prior_case)=?) LIMIT 2',
                [$user['lab_id'],$match[1],$match[1]])->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids)!==1) return [];
            $where.=' AND o.id=?';
            $scope[]=$ids[0];
        } elseif (preg_match('/^(DL-[0-9A-F]{12})(?:-I([1-9][0-9]{0,18}))?$/D',$tag,$match)) {
            $resolved=productionCodeOrder($db,$user['lab_id'],$match[1]);
            if (!$resolved) return [];
            $where.=' AND o.id=?';
            $scope[]=$resolved;
            if (isset($match[2])) {
                $itemFilter='tagged.id::text=?';
                $scope[]=$match[2];
            }
        } elseif (preg_match('/^DLP-([0-9A-F]{32})$/D',$tag,$match)) {
            $itemFilter=PLACE_TAG_MATCH;
            array_push($scope,$match[1],$match[1]);
        } elseif (preg_match('/^[1-9][0-9]{0,18}$/D',$tag)) {
            $where.=' AND o.number::text=?';
            $scope[]=$tag;
        } else return [];
        // A shared preparation belongs to every dependent item. Resolve the same
        // active set when listing and when claiming, without exposing sibling steps.
        if ($itemFilter!==null) $where.=" AND EXISTS(SELECT 1 FROM order_items tagged
            WHERE tagged.lab_id=t.lab_id AND tagged.order_id=t.order_id AND tagged.canceled_at IS NULL
            AND (tagged.id=t.item_id OR (w.basis='order' AND EXISTS(SELECT 1 FROM production_tasks child
                WHERE child.lab_id=t.lab_id AND child.order_id=t.order_id
                  AND child.batch_task_id=t.id AND child.item_id=tagged.id))) AND $itemFilter)";
    }
    if ($search!=='') {
        requireValue($queueOnly&&$user['role']==='owner','Поиск доступен владельцу.',403);
        $term=preg_replace('/^№\s*/u','',$search);
        if (str_starts_with($search,'№')&&ctype_digit($term)) {
            $where.=' AND o.number::text=?';
            $scope[]=$term;
        } else {
            // Match words in any order, before applying the queue limit.
            $where.=" AND NOT EXISTS (
                SELECT 1 FROM regexp_split_to_table(replace(dental_fold(?::text),'ё','е'),'[[:space:]]+') word
                WHERE strpos(replace(dental_fold(concat_ws(' ',o.number,o.case_code,t.name,t.assignee,
                    i.name,i.teeth,i.shade,i.material,i.work_content,m.name,m.sku,
                    CASE WHEN t.outsourced THEN (SELECT j.supplier_name FROM contract_jobs j
                        WHERE j.lab_id=t.lab_id AND j.task_id=t.id AND j.canceled_at IS NULL LIMIT 1) END
                )),'ё','е'),word)=0)";
            $scope[]=$term;
        }
    }
    if ($worker!=='') {
        requireValue($queueOnly&&$user['role']==='owner'&&preg_match('/^[a-f0-9]{32}$/D',$worker)===1,'Проверьте исполнителя.');
        // Apply the same identity as the workload before the queue limit, even for namesakes.
        $where.=" AND NOT t.outsourced AND (CASE WHEN t.technician_id IS NOT NULL THEN md5('user:'||t.technician_id::text)
            WHEN t.assignee<>'' THEN md5('manual:'||t.assignee) END)=?";
        $scope[]=$worker;
    }
    $elapsed=ACTIVE_TASK_SECONDS;
    $pauseJoin=TASK_PAUSE_JOIN;
    $estimateJoin=TASK_ESTIMATE_JOIN;
    if ($needsEstimate) $where.=" AND t.started_at IS NOT NULL AND i.canceled_at IS NULL AND (SELECT journal_enabled FROM labs WHERE id=t.lab_id)
        AND ".TASK_TARGET_SECONDS."<=floor($elapsed)";
    $history=!$progressOnly&&!$queueOnly&&$order&&$user['role']==='owner'?"(SELECT jsonb_agg(jsonb_build_object(
        'revision',v.revision,'minutes',v.minutes,'elapsed_seconds',v.elapsed_seconds,'author',u.name,
        'reason',v.reason,'recorded_at',v.recorded_at) ORDER BY v.revision DESC)
        FROM production_time_estimates v JOIN users u ON u.lab_id=v.lab_id AND u.id=v.author_id
        WHERE v.lab_id=t.lab_id AND v.order_id=t.order_id AND v.task_id=t.id) AS estimate_history,":'';
    $limit=$order?'':'LIMIT 250';
    $lead=$queueOnly?"(SELECT h.lead_name FROM dental_order_leads h JOIN labs l ON l.id=h.lab_id
        WHERE h.lab_id=t.lab_id AND h.order_id=t.order_id AND l.journal_enabled) AS lead_name,":'';
    $tasks=query($db,"SELECT t.*,i.name AS item_name,i.quantity AS item_quantity,i.teeth AS item_teeth,i.canceled_at AS item_canceled_at,
        $lead
        $history
        (SELECT n.body FROM order_lab_notes n WHERE n.lab_id=t.lab_id AND n.order_id=t.order_id ORDER BY n.id DESC LIMIT 1) AS order_comment,
        CASE WHEN estimate.revision IS NOT NULL THEN jsonb_build_object('revision',estimate.revision,
            'minutes',estimate.minutes,'elapsed_seconds',estimate.elapsed_seconds,'recorded_at',estimate.recorded_at,
            'reason',estimate.reason,'author',estimator.name) END AS time_estimate,
        i.unit AS item_unit,w.code AS work_code,w.dispatch AS work_dispatch,w.basis AS work_basis,
        COALESCE(dependencies.waiting,false) AS batch_waiting,
        CASE WHEN t.started_at IS NULL AND t.finished_at IS NULL AND (o.handover_mode IS NOT NULL OR t.technician_id IS NOT NULL) THEN
          encode(sha256(convert_to(jsonb_build_array(t.id,t.technician_id,t.assignment_revision,t.material_revision,dependencies.inputs,
            i.name,i.teeth,i.quantity,i.shade,i.material,i.implant_system,i.work_content,
            CASE WHEN COALESCE(i.input_kind,'digital') IN ('digital','both') THEN o.digital_source_ref END,
            CASE WHEN COALESCE(i.input_kind,'digital') IN ('digital','both') THEN (SELECT jsonb_agg(v ORDER BY v.id)
              FROM dental_item_cad_versions(t.lab_id,t.order_id,t.item_id) v) END,
            CASE WHEN i.input_kind IN ('physical','both') THEN (SELECT jsonb_agg(b.shipment_id ORDER BY b.shipment_id)
              FROM sample_items b WHERE b.lab_id=t.lab_id AND b.order_id=t.order_id AND b.item_id=t.item_id AND b.replaced_at IS NULL) END
          )::text,'UTF8')),'hex') END AS start_version,
        o.number,o.status AS order_status,o.due_on,o.priority,i.shade AS item_shade,i.technical_note,i.work_content,i.implant_system,i.material AS item_material,o.case_code,
        ft.blocked AS fitting_blocked,ft.status AS fitting_status,ft.visit_date AS fitting_date,
        ft.finish_by AT TIME ZONE dental_zone(t.lab_id) AS finish_by,
        o.production_paused_at IS NOT NULL AS order_paused,p.paused_at AS task_paused_at,p.history AS pauses,
        (SELECT journal_enabled FROM labs WHERE id=t.lab_id) AS can_pause_task,o.handover_mode IS NOT NULL AS journal_order,
        CASE WHEN NOT t.untimed AND t.started_at IS NOT NULL AND t.finished_at IS NULL AND o.status<>'canceled' THEN floor($elapsed)::bigint END AS elapsed_seconds,
        CASE WHEN NOT t.untimed AND t.started_at IS NOT NULL AND t.finished_at IS NULL AND o.status<>'canceled' THEN ceil($elapsed/60)::bigint END AS elapsed_minutes,
        m.name AS material,m.sku AS material_sku,m.unit,reserve.request AS reserve_request,
        COALESCE(m.stock-".STOCK_UNAVAILABLE_QUANTITY."<t.required_quantity-t.run_quantity,false) AS expired_short,
        o.source='digital' AND COALESCE(i.input_kind,'digital') IN ('digital','both') AS uses_scan,
        i.input_kind,i.no_input_reason,CASE WHEN i.input_kind IN ('physical','both') THEN dental_samples_ready(o.lab_id,o.id,t.item_id)
            WHEN i.input_kind IS NULL AND o.source='physical' THEN EXISTS(SELECT 1 FROM logistics_requests l
                WHERE l.lab_id=o.lab_id AND l.order_id=o.id AND l.kind='pickup' AND l.status='completed')
            ELSE true END AS samples_ready,
        o.source='digital' AND COALESCE(i.input_kind,'digital') IN ('digital','both') AND dental_cad_blocked(o.lab_id,o.id,t.item_id) AS cad_blocked,
        CASE WHEN o.source='digital' AND COALESCE(i.input_kind,'digital') IN ('digital','both')
            THEN CASE WHEN t.source_snapshot IS NOT NULL THEN NOT dental_cad_blocked(o.lab_id,o.id,t.item_id)
                ELSE dental_item_source_ready(o.lab_id,o.id,t.item_id,o.digital_source_ref) END
            ELSE true END AS scan_ready,
        EXISTS(SELECT 1 FROM production_tasks x WHERE x.lab_id=t.lab_id AND x.order_id=t.order_id
            AND ((x.item_id=t.item_id AND x.position<t.position) OR x.id=t.batch_task_id) AND x.finished_at IS NULL) AS prior_open
        FROM production_tasks t JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        LEFT JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id
        JOIN order_items i ON i.id=t.item_id
        -- A shared step is stored on the first item, but every dependent item
        -- must be ready. Only a digest of their input versions leaves this query.
        LEFT JOIN LATERAL (
            SELECT bool_or(
                (j.input_kind IN ('physical','both') AND NOT dental_samples_ready(j.lab_id,j.order_id,j.id))
                OR (COALESCE(j.input_kind,o.source) IN ('digital','both') AND
                    NOT dental_item_source_ready(j.lab_id,j.order_id,j.id,o.digital_source_ref))
            ) AS waiting,
            jsonb_agg(jsonb_build_array(j.id,j.input_kind,j.name,j.teeth,j.quantity,j.shade,j.material,j.implant_system,j.work_content,
                CASE WHEN COALESCE(j.input_kind,o.source) IN ('digital','both') THEN o.digital_source_ref END,
                CASE WHEN COALESCE(j.input_kind,o.source) IN ('digital','both') THEN
                    (SELECT jsonb_agg(v ORDER BY v.id) FROM dental_item_cad_versions(j.lab_id,j.order_id,j.id) v) END,
                CASE WHEN j.input_kind IN ('physical','both') THEN
                    (SELECT jsonb_agg(s.shipment_id ORDER BY s.shipment_id) FROM sample_items s
                        WHERE s.lab_id=j.lab_id AND s.order_id=j.order_id AND s.item_id=j.id AND s.replaced_at IS NULL) END
            ) ORDER BY j.id) AS inputs
            FROM order_items j
            WHERE w.basis='order' AND t.finished_at IS NULL AND j.lab_id=t.lab_id AND j.order_id=t.order_id
                AND j.canceled_at IS NULL AND j.id<>i.id AND EXISTS (
                    SELECT 1 FROM production_tasks child WHERE child.lab_id=j.lab_id AND child.order_id=j.order_id
                    AND child.batch_task_id=t.id AND child.item_id=j.id)
        ) dependencies ON true
        LEFT JOIN dental_fitting_tasks ft ON ft.lab_id=t.lab_id AND ft.task_id=t.id
        $pauseJoin
        $estimateJoin
        LEFT JOIN users estimator ON estimator.lab_id=t.lab_id AND estimator.id=estimate.author_id
        LEFT JOIN materials m ON m.lab_id=t.lab_id AND m.id=t.material_id
        LEFT JOIN LATERAL (SELECT jsonb_build_object('id',r.id,'quantity',r.quantity,'reason',r.reason,
            'status',r.status,'decision_note',r.decision_note,'allowance_at_request',r.allowance_at_request,
            'norm_at_request',r.norm_at_request,'required_at_request',r.required_at_request) AS request FROM production_reserve_requests r
            WHERE r.lab_id=t.lab_id AND r.task_id=t.id AND r.material_id=t.material_id
            ORDER BY (r.status='pending') DESC,r.requested_at DESC,r.id LIMIT 1) reserve ON true
        WHERE t.lab_id=? $where ORDER BY (o.priority='urgent') DESC,
            least(o.due_on+time '23:59',t.agreed_due_on+time '23:59',ft.finish_by),o.number,t.item_id,t.position $limit",
        $scope)->fetchAll();
    $replacements=[];
    $labelCodes=[];
    if ($queueOnly&&$user['role']==='technician') {
        $codes=array_unique(array_filter(array_column($tasks,'case_code'),
            static fn($code)=>preg_match('/^DL-[0-9A-F]{12}$/D',$code??'')));
        // Check the whole laboratory once, including orders outside this queue.
        if ($codes) $labelCodes=array_flip(query($db,'SELECT case_code FROM orders
            WHERE lab_id=? AND case_code=ANY(?::text[]) GROUP BY case_code HAVING count(*)=1',
            [$user['lab_id'],'{'.implode(',',$codes).'}'])->fetchAll(PDO::FETCH_COLUMN));
    }
    $blockedOrders=array_unique(array_column(array_filter($tasks,fn($t)=>$t['cad_blocked']),'order_id'));
    if ($blockedOrders) {
        $replacements=array_flip(query($db,"SELECT o.id FROM orders o WHERE o.lab_id=? AND o.id=ANY(?::uuid[])
            AND (".ORDER_SCAN_STATE.")='replace'",[$user['lab_id'],'{'.implode(',',$blockedOrders).'}'])->fetchAll(PDO::FETCH_COLUMN));
    }
    foreach($tasks as &$task) {
        if ($task['cad_blocked']&&isset($replacements[$task['order_id']])) $task['cad_needs_replacement']=true;
        if ($queueOnly&&$user['role']==='technician') {
            $task['item_tag']=$task['work_basis']!=='order'&&isset($labelCodes[$task['case_code']])
                ?$task['case_code'].'-I'.$task['item_id']:null;
            if (!isset($labelCodes[$task['case_code']])&&preg_match('/^DL-[0-9A-F]{12}$/D',$task['case_code']??''))
                $task['case_code']=null;
        }
        unset($task['order_pause_offset']);
        if ($task['time_estimate']!==null) $task['time_estimate']=json_decode($task['time_estimate'],true,4,JSON_THROW_ON_ERROR);
        if (isset($task['estimate_history'])) $task['estimate_history']=json_decode($task['estimate_history'],true,4,JSON_THROW_ON_ERROR);
        $task['source_ready']=$task['scan_ready']&&$task['samples_ready']&&!$task['batch_waiting'];
        $task['pauses']=json_decode($task['pauses']??'[]',true,8,JSON_THROW_ON_ERROR);
        if ($task['source_snapshot']!==null) $task['source_snapshot']=json_decode($task['source_snapshot'],true,16,JSON_THROW_ON_ERROR);
        if ($task['reserve_request']!==null) $task['reserve_request']=json_decode($task['reserve_request'],true,16,JSON_THROW_ON_ERROR);
    }
    unset($task);
    attachWorkCrew($db,$user,$tasks);
    if ($progressOnly) {
        attachEquipment($db,$user,$tasks);
        attachTaskSupplies($db,$user,$tasks);
        return productionProgress($tasks);
    }
    attachTaskShifts($db,$user,$tasks);
    attachTaskHelp($db,$user,$tasks,!$queueOnly&&$order&&$user['role']==='owner');
    attachEquipment($db,$user,$tasks);
    attachTaskSupplies($db,$user,$tasks);
    attachMaterialOptions($db,$user,$tasks);
    taskLotDetails($db,$user,$tasks,$order);
    attachManufacturing($db,$user,$tasks);
    attachContractJobs($db,$user,$tasks);
    return $tasks;
}

function productionStatus(PDO $db,array $user,array $order,string $next): void {
    query($db,'UPDATE orders SET status=? WHERE lab_id=? AND id=?',[$next,$user['lab_id'],$order['id']]);
    addEvent($db,$user,$order['id'],$next);
}

function changeProductionMaterial(PDO $db,array $user,array $order,array $task,array $data): array {
    requireActiveProduction($order);
    requireValue(!$task['started_at'],'Материал можно изменить до запуска операции.',409);
    $revision=(int)$task['material_revision'];
    requireValue(($data['material_revision']??null)===$revision,'План материала изменился. Обновите заказ.',409);
    $reason=text($data,'reason','Причина изменения',300,true);
    $lab=$user['lab_id'];
    $all=array_column($task['extra_materials'],'material_id');
    $main=$task['material_id'];
    $adding=($data['add_supply']??false)===true;
    if ($adding) {
        requireValue($main!==null,'Сначала выберите основной материал.',409);
        $task=['ordinal'=>max([0,...array_column($task['extra_materials'],'ordinal')])+1,
            'material_id'=>null,'material'=>null,'material_sku'=>null,'unit'=>null,'material_options'=>null,
            'required_quantity'=>0,'reserved_quantity'=>0]+$task;
    } elseif (isset($data['previous_material_id'])) $task=taskSupply($task,id($data['previous_material_id']));
    $extra=!empty($task['ordinal']);
    $previous=$task['material_id'];
    $choice=text($data,'material_id','Материал',36);
    $next=$choice===''?null:id($choice);
    $material=$next?stockMaterial($db,$lab,$next):null;
    requireValue(!$next||$next===$previous||!in_array($next,[$main,...$all],true),'Этот материал уже есть в операции.');
    requireValue($next||$extra||!$all,'Сначала уберите дополнительные материалы.');
    if (!$extra&&in_array($task['billing_unit'],['gram','ml'],true))
        requireValue(($material['unit']??null)===OPERATION_BILLING_UNITS[$task['billing_unit']],
            'Для тарифа по расходу выберите складской материал с той же единицей учёта.');
    $required=$next?milliQuantity($data['quantity']??null):0;
    $expected=checkMaterialOption($task,$next,$required,$data);
    $previousRequired=(int)$task['required_quantity'];
    requireValue($previous!==$next||$previousRequired!==$required,'Укажите новый материал или измените норматив.');
    $reserved=(int)$task['reserved_quantity'];
    $keep=$previous===$next?min($reserved,$required):0;
    $unitCost=$previous===$next?$task['material_cost_unit']:($next?plannedMaterialUnitCost($db,$lab,$next):null);
    $newRevision=$revision+1;
    if ($extra) {
        if ($adding) addTaskSupply($db,[$lab,$order['id']],$task['id'],$next,$task['ordinal'],$required,$unitCost);
        elseif (!$next) query($db,'DELETE FROM production_task_supplies WHERE lab_id=? AND task_id=? AND material_id=?',
            [$lab,$task['id'],$previous]);
        else query($db,'UPDATE production_task_supplies SET material_id=?,required_quantity=?,reserved_quantity=?,
            material_cost_unit=? WHERE lab_id=? AND task_id=? AND material_id=?',
            [$next,$required,$keep,$unitCost,$lab,$task['id'],$previous]);
        query($db,'UPDATE production_tasks SET material_revision=? WHERE lab_id=? AND id=?',[$newRevision,$lab,$task['id']]);
    } else query($db,'UPDATE production_tasks SET material_id=?,required_quantity=?,reserved_quantity=?,
        material_cost_unit=?,material_revision=? WHERE lab_id=? AND id=?',
        [$next,$required,$keep,$unitCost,$newRevision,$lab,$task['id']]);
    if ($reserved>$keep)
        stockMovement($db,$user,$previous,$order['id'],'release',$reserved-$keep,'Изменён план материала · '.$task['name'],null,$task['id']);
    if ($previous&&$previous!==$next) allocateProductionMaterial($db,$user,$previous);
    if ($next) allocateProductionMaterial($db,$user,$next,true,$task['id']);
    $newReserve=$next?(int)query($db,'SELECT reserved_quantity FROM dental_production_demands
        WHERE lab_id=? AND id=? AND material_id=?',[$lab,$task['id'],$next])->fetchColumn():0;
    $before=['id'=>$previous,'name'=>$task['material'],'sku'=>$task['material_sku'],'unit'=>$task['unit'],
        'quantity'=>$previousRequired,'reserved'=>$reserved];
    $after=['id'=>$next,'name'=>$material['name']??null,'sku'=>$material['sku']??null,'unit'=>$material['unit']??null,
        'quantity'=>$required,'reserved'=>$newReserve];
    if ($expected!==null) {
        requireValue($newReserve>=$expected,'Свободный остаток уменьшился. Обновите наряд и проверьте резерв. Замена отменена.',409);
        $after['approved_replacement']=true;
    }
    query($db,'INSERT INTO production_material_changes
        (lab_id,order_id,task_id,revision,before_change,after_change,reason,author_id) VALUES (?,?,?,?,?,?,?,?)',
        [$lab,$order['id'],$task['id'],$newRevision,json_encode($before,JSON_THROW_ON_ERROR),
            json_encode($after,JSON_THROW_ON_ERROR),$reason,$user['id']]);
    if ($task['technician_id'])
        notify($db,$lab,'task_material_changed','task-material-changed:'.$task['id'].':'.$newRevision,'production',
            $order['id'],'account',$task['technician_id']);
    return ['id'=>$task['id'],'material_revision'=>$newRevision];
}

function readProductionMaterialChanges(PDO $db,array $scope): array {
    $rows=query($db,'SELECT c.id,c.reason,c.created_at,c.before_change,c.after_change,u.name AS author,
        t.name AS operation,i.name AS item_name FROM production_material_changes c
        JOIN users u ON u.lab_id=c.lab_id AND u.id=c.author_id
        JOIN production_tasks t ON t.id=c.task_id AND t.lab_id=c.lab_id AND t.order_id=c.order_id
        JOIN order_items i ON i.id=t.item_id WHERE c.lab_id=? AND c.order_id=? ORDER BY c.id DESC LIMIT 100',$scope)->fetchAll();
    foreach($rows as &$row) {
        $row['before_change']=json_decode($row['before_change'],true,8,JSON_THROW_ON_ERROR);
        $row['after_change']=json_decode($row['after_change'],true,8,JSON_THROW_ON_ERROR);
    }
    return $rows;
}

function deliveryDraftDetails(PDO $db,array $order): array {
    $clinic=query($db,'SELECT address,delivery_address,mailing_address,contact,phone FROM clinics WHERE lab_id=? AND id=?',
        [$order['lab_id'],$order['clinic_id']])->fetch();
    $draft=['address'=>$clinic['delivery_address']?:($clinic['mailing_address']?:$clinic['address']),
        'contact'=>implode(' · ',array_filter([$clinic['contact'],$clinic['phone']]))];
    $branch=resultPoint($order)??json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    if ($branch) {
        $draft=['address'=>$branch['address'],'contact'=>branchContact($branch),'branch'=>$branch['name']];
    }
    return $draft;
}

function prepareDeliveryDraft(PDO $db,array $order): void {
    query($db,'UPDATE orders SET delivery_draft=? WHERE lab_id=? AND id=?',
        [json_encode(deliveryDraftDetails($db,$order),JSON_THROW_ON_ERROR),$order['lab_id'],$order['id']]);
}

function confirmProductionQuality(PDO $db,array $user,array $order,array $data): array {
    $scope=[$user['lab_id'],$order['id']];
    requireValue(($data['checked']??false)===true,'Подтвердите проверку качества.');
    $itemFilter='';
    $itemScope=[];
    if (isset($data['item_id'])) {
        $itemId=$data['item_id'];
        requireValue((is_int($itemId)||is_string($itemId))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$itemId)===1,
            'Выберите позицию заказа.');
        $itemFilter='AND i.id::text=?';
        $itemScope[]=(string)$itemId;
    } else {
        requireValue($order['status']==='quality','Сначала завершите все операции.',409);
    }
    if ($order['handover_mode']) noOpenFitting($db,$scope,$itemScope[0]??null);
    if ($order['source']==='digital'&&$order['handover_mode']) requireReviewedCadForItems($db,$order,$itemScope);
    requireValue(!query($db,"SELECT 1 FROM order_items i WHERE i.lab_id=? AND i.order_id=? $itemFilter
        AND i.input_kind IN ('physical','both') AND NOT dental_samples_ready(i.lab_id,i.order_id,i.id) LIMIT 1",
        [...$scope,...$itemScope])->fetchColumn(),'Примите и проверьте все требуемые образцы.',409);
    $checked=query($db,"SELECT i.id FROM order_items i
        WHERE i.lab_id=? AND i.order_id=? $itemFilter AND i.quality_checked_at IS NULL
        AND i.canceled_at IS NULL
        AND EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id)
        AND NOT EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id
            AND t.item_id=i.id AND t.finished_at IS NULL) ORDER BY i.id FOR UPDATE", [...$scope,...$itemScope])->fetchAll(PDO::FETCH_COLUMN);
    requireValue($checked!==[],'Позиция уже проверена или её операции ещё не завершены.',409);
    recordQualityChecks($db,$user,$order,$data,$checked);
    query($db,'UPDATE order_items SET quality_checked_at=now(),quality_checked_by=?
        WHERE lab_id=? AND order_id=? AND id=ANY(?::bigint[])',[$user['id'],...$scope,'{'.implode(',',$checked).'}']);
    $remaining=query($db,'SELECT 1 FROM order_items WHERE lab_id=? AND order_id=? AND canceled_at IS NULL AND quality_checked_at IS NULL LIMIT 1',
        $scope)->fetchColumn();
    if (!$remaining) {
        requireValue($order['status']==='quality','Сначала завершите все операции.',409);
        query($db,'UPDATE orders SET quality_checked_at=now(),quality_checked_by=? WHERE lab_id=? AND id=?',[$user['id'],...$scope]);
        productionStatus($db,$user,$order,'ready');
        postReadyAccrual($db,$user,$order);
        includePiecework($db,$scope);
        prepareBilling($db,$order);
    }
    if ($order['handover_mode']) syncPositionDeliveryDraft($db,$order);
    return ['id'=>$order['id']];
}

function productionWrite(PDO $db,array $user,string $action,array $data): array {
    if ($user['role']==='controller') checkControllerDecision($db,$user,$action,$data);
    elseif (in_array($action,['production-assign','production-quality'],true)) manageClinic($user);
    elseif (!in_array($action,TECH_TASK_COMMANDS,true)||$user['role']!=='technician') owner($user);
    $lab=$user['lab_id'];
    $order=visibleOrder($db,$user,$data['order_id']??null);
    $id=$order['id'];
    $scope=[$lab,$id];
    if ($action==='production-rework') return returnForRework($db,$user,$order,$data);
    if (in_array($action,['production-plan','production-plan-position'],true)) {
        requireValue($order['status']==='accepted'||($order['planned_production']&&$order['status']==='production'),
            'План можно дополнить для принятого заказа или заказа в производстве.',409);
        requireActiveProduction($order);
        if ($action==='production-plan-position') {
            $itemId=$data['item_id']??null;
            requireValue(is_string($itemId)&&preg_match('/^[1-9][0-9]{0,18}$/D',$itemId)===1,'Выберите позицию заказа.');
            $steps=normalizeProductionSteps($db,$user,$data['steps']??null);
            requireValue($steps!==[],'Добавьте хотя бы одну операцию.');
            buildProductionPlan($db,$user,$order,true,$itemId,$steps,normalizeQualityChecks($data['quality_checks']??[]));
        } else buildProductionPlan($db,$user,$order,true);
        return ['id'=>$id];
    }
    if ($action==='production-source') {
        requireValue(($order['planned_production']||$order['warranty'])&&in_array($order['status'],['accepted','modeling','production','quality'],true),
            'Подтверждение доступно для принятого заказа до готовности.',409);
        requireValue($order['source']!=='none','Для этого наряда исходник не требуется.',409);
        requireValue($order['source']==='digital','Физический заказ открывается после передачи слепка в лабораторию.',409);
        requireValue(!hasCadFiles($db,$order),'Согласуйте текущие версии на вкладке «Файлы».',409);
        $reference=text($data,'reference','Ссылка или номер проверенного исходного файла',240,true);
        if ($order['digital_source_ref']!==$reference) {
            requireValue(!query($db,"SELECT 1 FROM order_items WHERE lab_id=? AND order_id=?
                AND COALESCE(input_kind,'digital') IN ('digital','both') AND canceled_at IS NULL AND quality_checked_at IS NOT NULL LIMIT 1",
                $scope)->fetchColumn(),'Общий исходник уже подтверждён при контроле изделия. Для замены укажите новую версию в разделе «Файлы».',409);
            query($db,'UPDATE orders SET digital_source_ref=? WHERE lab_id=? AND id=?',[$reference,...$scope]);
            notifyScanVerified($db,$order);
        }
        return ['id'=>$id];
    }
    requireValue($order['planned_production']&&in_array($order['status'],['accepted','production','quality'],true),
        'У заказа нет активного производственного плана.',409);
    if ($action==='production-quality') {
        if ($order['handover_mode']) requireActiveProduction($order);
        return confirmProductionQuality($db,$user,$order,$data);
    }
    $taskId=id($data['id']??null);
    if ($action==='production-shift') return productionShift($db,$user,$order,$taskId,$data);
    $task=null;
    $tag=$action==='production-start'&&$user['role']==='technician'?text($data,'tag','Код бирки',87):'';
    foreach(productionTasks($db,$user,$id,false,$tag) as $candidate) {
        if ($candidate['id']===$taskId) $task=$candidate;
    }
    requireValue($task!==null,'Задание не найдено.',404);
    requireValue(!$task['item_canceled_at'],'Изделие отменено. Обновите наряд.',409);
    if (in_array($action,CONTRACT_COMMANDS,true)) return writeContractJob($db,$user,$order,$task,$action,$data);
    requireValue(!$task['outsourced'],'Внешний этап завершается при приёмке у подрядчика.',409);
    if ($action==='production-run') {
        $report=manufacturingReport($data);
        if ($prior=priorManufacturingRun($db,$user,$task,$report)) return $prior;
    }
    requireValue(!$task['finished_at'],'Задание уже завершено.',409);
    if (in_array($action,['production-take-work','production-complete-work'],true))
        return untimedProduction($db,$user,$order,$task,$action);
    if ($task['untimed']&&in_array($action,['production-start','production-finish','production-task-pause','production-task-resume',
        'production-time-estimate','production-equipment','production-shift'],true))
        throw new RequestError('Откройте актуальный список заданий и завершите работу.',409);
    if ($task['cad_blocked']&&(in_array($action,['production-start','production-finish','production-task-resume','production-run','production-output'],true)
        ||($action==='production-equipment'&&($data['decision']??null)==='take')))
        throw new RequestError('Для этого изделия ещё не согласован исходник CAD.',409);
    if (!empty($task['shift_id'])&&in_array($action,TECH_TASK_COMMANDS,true))
        requireValue(($data['shift_id']??null)===$task['shift_id'],'Исполнитель сменился. Обновите задание.',409);
    if ($task['equipment_name']!==null&&in_array($action,['production-equipment','production-task-pause','production-task-resume','production-finish','production-run','production-help'],true))
        requireValue(($data['equipment_version']??null)===$task['equipment']['version'],'Состояние оборудования изменилось. Обновите задание.',409);
    if (in_array($action,['production-help','production-help-reply','production-help-dismiss'],true))
        return writeTaskHelp($db,$user,$order,$task,$action,$data);
    if ($action==='production-time-estimate') return updateTimeEstimate($db,$user,$task,$data);
    if ($action==='production-equipment') return equipmentChange($db,$user,$order,$task,$data);
    if (in_array($action,['production-task-pause','production-task-resume'],true))
        return writeTaskPause($db,$user,$order,$task,$action,$data);
    if ($action==='production-material-change') return changeProductionMaterial($db,$user,$order,$task,$data);
    if (in_array($action,['production-reserve-request','production-reserve-review'],true))
        return changeProductionReserve($db,$user,$order,$task,$action,$data);
    if ($action==='production-assign') {
        requireValue(!$task['started_at'],'У начатого задания нельзя изменить исполнителя.',409);
        $expectedAssignment=$data['expected_assignment_revision']??null;
        if (array_key_exists('expected_assignment_revision',$data)) requireValue(
            $expectedAssignment===(int)$task['assignment_revision'],
            'Исполнитель уже изменился. Обновите наряд перед назначением.',409);
        if ($order['handover_mode']&&$task['work_code_id']&&journalPilot($db,$user)) {
            requireValue($task['work_dispatch']==='assign','Эту операцию техник берёт по бирке.',409);
            applyTaskDecision($db,$user,$task,$data);
            return ['id'=>$taskId];
        }
        $technician=null;
        if (($data['technician_id']??'')!=='') {
            $technician=query($db,"SELECT id,name FROM users WHERE lab_id=? AND id=? AND role='technician' AND disabled_at IS NULL",
                [$lab,id($data['technician_id'])])->fetch();
            requireValue((bool)$technician,'Техник не найден.',404);
        }
        if ($task['work_code_id']&&$technician) productionRate($db,$lab,$task['work_code_id'],$technician['id'],pieceworkDay());
        $free=($data['only_if_free']??false)===true?" AND technician_id IS NULL AND assignee=''":'';
        $changed=($technician['id']??null)!==$task['technician_id'];
        $revision=(int)$task['assignment_revision']+(int)$changed;
        $written=query($db,"UPDATE production_tasks SET assignment_revision=?,assignee=?,technician_id=? WHERE lab_id=? AND id=?
            AND started_at IS NULL AND finished_at IS NULL AND assignment_revision=? $free",
            [$revision,$technician['name']??text($data,'assignee','Исполнитель',100,true),$technician['id']??null,$lab,$taskId,$task['assignment_revision']]);
        requireValue($written->rowCount()===1,'Задание уже изменено. Обновите наряд.',409);
        if ($technician&&$changed)
            notify($db,$lab,'task','task:'.$taskId.':'.$revision,'production',$order['id'],'account',$technician['id']);
        return ['id'=>$taskId];
    }
    requireActiveProduction($order);
    requireValue(!$task['task_paused_at'],'Сначала возобновите задание.',409);
    requireValue(!$task['fitting_blocked'],'Дождитесь завершения примерки и приёмки изделия.',409);
    requireValue(($data['material_revision']??0)===(int)$task['material_revision'],
        'План материала изменился. Обновите задание перед работой.',409);
    requireValue($task['samples_ready'],'Примите и проверьте все образцы для этого изделия.',409);
    requireValue(!$task['batch_waiting'],'Для общей подготовки дождитесь исходников всех связанных изделий.',409);
    requireValue($task['source_ready'],'Подтвердите получение исходных данных.',409);
    requireValue(!$task['prior_open'],'Сначала завершите предыдущую операцию по конструкции.',409);
    if (in_array($action,['production-run','production-output'],true)) {
        requireValue($task['started_at']&&$task['material_id']&&!$task['item_canceled_at']&&empty($task['shift_pending'])
            &&empty($task['no_admission']),'Начните доступное задание с материалом и завершите передачу смены.',409);
        return $action==='production-output'?manufacturingOutput($db,$user,$task,$data):
            confirmManufacturingRun($db,$user,$task,$report);
    }
    if (!$task['started_at']) foreach ($task['extra_materials'] as $s)
        requireValue((int)$s['reserved_quantity']===(int)$s['required_quantity'],'Не хватает материала · '.$s['material'],409);
    requireValue(($action==='production-finish'&&$task['started_at'])||
        (int)$task['reserved_quantity']===(int)$task['required_quantity'],'Для операции не хватает материала.',409);
    if (!$task['started_at']) requireValue(!$task['expired_short'],'Недостаточно доступного материала. Проверьте срок годности и карантин.',409);
    if (!$task['started_at']&&$task['start_version']&&($task['work_code_id']||isset($data['start_version'])))
        requireValue(hash_equals($task['start_version'],text($data,'start_version','Версия задания',64)),
            'Задание или исходники изменились. Проверьте обновлённую версию перед работой.',409);
    if ($task['work_code_id']&&$action==='production-start') {
        $claim=$task['technician_id']===null&&$task['work_dispatch']==='scan'&&$tag!==''&&$user['role']==='technician';
        productionRate($db,$lab,$task['work_code_id'],$claim?$user['id']:$task['technician_id'],pieceworkDay());
        if ($claim) {
            $task['assignee']=query($db,'UPDATE production_tasks t SET technician_id=u.id,assignee=u.name
                FROM users u WHERE t.lab_id=? AND t.id=? AND t.technician_id IS NULL AND t.started_at IS NULL
                AND u.lab_id=t.lab_id AND u.id=? RETURNING t.assignee',[$lab,$taskId,$user['id']])->fetchColumn();
            requireValue((bool)$task['assignee'],'Задание уже взято. Обновите очередь.',409);
        }
    }
    requireValue($task['assignee']!=='','Назначьте исполнителя.',409);
    if ($action==='production-start') {
        requireValue(!$task['started_at'],'Таймер уже запущен.',409);
        pinTaskDigitalSource($db,$order,$task);
        $station=$task['equipment']['name']??null;
        $started=query($db,'UPDATE production_tasks t SET started_at=clock_timestamp(),equipment_name=?,order_pause_offset=o.production_pause_total,
            base_material_quantity=t.required_quantity
            FROM orders o WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.lab_id=? AND t.id=? RETURNING t.started_at',
            [$station,$lab,$taskId])->fetchColumn();
        if ($station!==null) takeEquipment($db,$user,[$lab,$id,$taskId],$station,'start',$started);
        query($db,'UPDATE production_task_supplies SET base_material_quantity=required_quantity
            WHERE lab_id=? AND task_id=?',[$lab,$taskId]);
        if ($order['status']==='accepted') productionStatus($db,$user,$order,'production');
        return ['id'=>$taskId];
    }
    requireValue($action==='production-finish','Действие недоступно.',404);
    requireValue(!isset($task['equipment'])||$task['started_at'],'Сначала начните работу на оборудовании.',409);
    requireValue(empty($task['shift_pending']),'Передача смены ожидает ответа. Сначала отзовите запрос.',409);
    $work=$task['work_code_id']?pieceworkShares($db,$user,$order,$task,$data):null;
    $minutes=$data['minutes']??'';
    if ($minutes==='') {
        requireValue((bool)$task['started_at'],'Введите фактическое время или запустите таймер.');
        $minutes=max(1,(int)$task['elapsed_minutes']);
    }
    $minutes=countValue($minutes,1440);
    $reserved=(int)$task['reserved_quantity'];
    $ran=(int)$task['run_quantity'];
    $origin=null;
    if (!empty($task['outputs'])) {
        $last=$task['runs'][0]??null;
        requireValue($last&&$last['outcome']==='done'&&$last['output_id']===$task['outputs'][0]['id']
            &&($data['run_id']??null)===$last['id'],'Подтвердите успешный запуск с актуальной моделью.',409);
        requireValue(!isset($data['quantity'])&&!isset($data['lot_usage']),'Расход уже учтён по запускам.',409);
        $actual=$ran;
        $billable=(int)$last['quantity']-(int)$last['loss'];
        $origin='runs';
        $usage=null;
    } else {
        $billable=$actual=$task['material_id']?milliQuantity($data['quantity']??null,true):0;
        requireValue($actual<=$reserved,'Фактический расход превышает резерв задания.',409);
        $usage=productionLotUsage($task,$data,$actual);
        if ($task['material_id']) $origin=materialUsageOrigin($task,$data,$actual);
    }
    $supplies=extraTaskUsage($task,$data);
    $unit=$task['billing_unit'];
    $quantity=match($unit) {
        'piece'=>(int)$task['item_quantity']*1000,
        'gram','ml'=>$billable,
        default=>0,
    };
    $included=$order['warranty']||$task['billing_included'];
    $rate=(int)$task['billing_rate'];
    $amount=operationBillingAmount($unit,$minutes,$quantity,$rate,$included);
    $total=(int)$order['total']+$amount;
    requireValue($total<=10000000000,'Сумма заказа превышает допустимый предел.');
    pinTaskDigitalSource($db,$order,$task);
    query($db,'UPDATE production_tasks SET finished_at=statement_timestamp(),actual_minutes=?,actual_quantity=?,timer_seconds=?,usage_origin=?,
        reserved_quantity=0 WHERE lab_id=? AND id=?',[$minutes,$actual,$task['elapsed_seconds'],$origin,$lab,$taskId]);
    if ($task['equipment_name']!==null) finishEquipment($db,$user,$id,$taskId);
    cancelPendingProductionReserve($db,$user,$id,$taskId,'Операция завершена.');
    $credit=$work?savePiecework($db,$user,$task,$work):null;
    query($db,'INSERT INTO operations(lab_id,order_id,name,minutes,rate,included,author_id,billing_unit,billing_quantity,billing_amount,production_task_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$lab,$id,$task['name'],$minutes,$rate,$included?'true':'false',$user['id'],$unit,$quantity,$amount,$taskId]);
    query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$total,$lab,$id]);
    if ($task['material_id']) {
        $actual-=$ran; // Only the unposted part can leave stock at close.
        if ($actual>0) stockMovement($db,$user,$task['material_id'],$id,'consume',$actual,$task['name'],['usage'=>$usage],$taskId);
        if ($reserved>$actual) stockMovement($db,$user,$task['material_id'],$id,'release',$reserved-$actual,'Возврат остатка задания',null,$taskId);
        allocateProductionMaterial($db,$user,$task['material_id']);
    }
    applyExtraTaskUsage($db,$user,$task,$supplies);
    advanceAfterOperation($db,$user,$order);
    return ['id'=>$taskId]+($credit?['work'=>$credit]:[]);
}

// Opening an assignment records acceptance. Completing it records the
// technician and piecework while leaving all duration fields unset.
function untimedProduction(PDO $db,array $user,array $order,array $task,string $action): array {
    requireValue($user['role']==='technician'&&$task['technician_id']===$user['id'],
        'Принять или завершить задание может назначенный техник.',403);
    $scope=[$user['lab_id'],$order['id'],$task['id']];
    $take=$action==='production-take-work';
    requireValue(!$task['prior_open'],'Сначала завершите предыдущий этап.',409);
    requireValue(!$task['fitting_blocked']&&empty($task['shift_pending']),'Сначала завершите передачу изделия.',409);
    requireValue($task['equipment_name']===null&&empty($task['outputs'])&&empty($task['runs']),
        'В задании есть незавершённый учёт оборудования или выпуска.',409);
    requireValue($task['billing_included']||(int)$task['billing_rate']===0,
        'Сначала согласуйте стоимость этапа с владельцем.',409);
    if ($take) {
        if ($task['work_code_id']) productionRate($db,$scope[0],$task['work_code_id'],$user['id'],pieceworkDay());
        $changed=query($db,'UPDATE production_tasks SET started_at=statement_timestamp(),untimed=true
            WHERE lab_id=? AND order_id=? AND id=? AND technician_id=? AND started_at IS NULL AND finished_at IS NULL',
            [...$scope,$user['id']])->rowCount();
        requireValue($changed===1,'Задание уже принято или изменилось.',409);
        if ($order['status']==='accepted') productionStatus($db,$user,$order,'production');
        return ['id'=>$task['id']];
    }
    requireValue((bool)$task['started_at'],'Сначала примите задание.',409);
    $credit=$task['work_code_id']?pieceworkShares($db,$user,$order,$task,[]):null;
    $finished=query($db,'UPDATE production_tasks SET finished_at=statement_timestamp(),reserved_quantity=0,untimed=true
        WHERE lab_id=? AND order_id=? AND id=? AND technician_id=? AND started_at IS NOT NULL AND finished_at IS NULL',
        [...$scope,$user['id']])->rowCount();
    requireValue($finished===1,'Задание уже завершено или изменилось.',409);
    // Previous workflows could reserve stock before the task. Release any
    // old reservation here. Actual consumption is a separate accounting event.
    if ($task['material_id']&&$task['reserved_quantity']>0)
        stockMovement($db,$user,$task['material_id'],$order['id'],'release',(int)$task['reserved_quantity'],'Завершение этапа без списания',null,$task['id']);
    $supplies=$task['extra_materials'];
    if ($supplies) {
        foreach ($supplies as $s) if ($s['reserved_quantity']>0)
            stockMovement($db,$user,$s['material_id'],$order['id'],'release',(int)$s['reserved_quantity'],'Завершение этапа без списания',null,$task['id']);
        query($db,'UPDATE production_task_supplies SET reserved_quantity=0 WHERE lab_id=? AND order_id=? AND task_id=?',$scope);
    }
    cancelPendingProductionReserve($db,$user,$order['id'],$task['id'],'Этап завершён.');
    $work=$credit?savePiecework($db,$user,$task,$credit):null;
    advanceAfterOperation($db,$user,$order);
    return ['id'=>$task['id']]+($work?['work'=>true]:[]);
}

function advanceAfterOperation(PDO $db,array $user,array $order): void {
    $scope=[$user['lab_id'],$order['id']];
    if ($order['status']==='accepted') productionStatus($db,$user,$order,'production');
    if (!query($db,'SELECT 1 FROM order_items i WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL
        AND (NOT EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id)
        OR EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id
            AND t.finished_at IS NULL)) LIMIT 1',$scope)->fetchColumn())
        productionStatus($db,$user,$order,'quality');
}
