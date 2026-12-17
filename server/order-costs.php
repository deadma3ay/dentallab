<?php
declare(strict_types=1);

// A configured piece rate replaces the hourly estimate for the actual
// labour cost. Pending approval is an unknown amount, never an implicit zero.
const ORDER_TASK_COST_SOURCE = "production_tasks LEFT JOIN LATERAL (
    SELECT sum(CASE WHEN p.sheet_id IS NOT NULL THEN p.amount WHEN d.accepted=false THEN 0 END) AS confirmed_fee
    FROM piecework_credits p LEFT JOIN piecework_decisions d ON d.lab_id=p.lab_id AND d.task_id=p.task_id
    WHERE p.lab_id=production_tasks.lab_id AND p.task_id=production_tasks.id
) pay ON production_tasks.work_code_id IS NOT NULL";
const ORDER_TASK_ACTUAL_COSTS = "sum(CASE WHEN work_code_id IS NOT NULL THEN pay.confirmed_fee
        ELSE round(actual_minutes::numeric*labor_cost_hour/60) END) AS labor_actual,
    sum(round(COALESCE(equipment_seconds::numeric,actual_minutes::numeric*60)*equipment_cost_hour/3600)) AS equipment_actual,
    count(*) FILTER (WHERE finished_at IS NOT NULL AND CASE WHEN work_code_id IS NOT NULL
        THEN pay.confirmed_fee IS NULL ELSE labor_cost_hour IS NULL END) AS labor_actual_unpriced,
    count(*) FILTER (WHERE finished_at IS NOT NULL AND equipment_cost_hour IS NULL) AS equipment_actual_unpriced";

function optionalCost(array $data,string $key): ?int {
    $value=$data[$key]??'';
    return $value===''?null:money($value);
}

function plannedMaterialUnitCost(PDO $db,string $lab,string $material): ?int {
    $price=query($db,'SELECT COALESCE(
        (SELECT unit_price FROM supplier_materials WHERE lab_id=? AND material_id=? AND preferred),
        (SELECT unit_cost FROM stock_lots WHERE lab_id=? AND material_id=? AND unit_cost IS NOT NULL
            ORDER BY received_at DESC,id DESC LIMIT 1))',[$lab,$material,$lab,$material])->fetchColumn();
    return $price===null?null:(int)$price;
}

function orderCosts(PDO $db,string $lab,array $order): array {
    $scope=[$lab,$order['id']];
    $planned=query($db,"SELECT
        sum(round(COALESCE(base_material_quantity,required_quantity)::numeric*material_cost_unit/1000)) AS material_planned,
        sum(round((authorized_quantity-COALESCE(base_material_quantity,authorized_quantity))::numeric*material_cost_unit/1000)) AS material_extra_planned,
        count(*) FILTER (WHERE material_id IS NOT NULL AND material_cost_unit IS NULL) AS material_unpriced
        FROM dental_production_demands WHERE lab_id=? AND order_id=?",$scope)->fetch();
    $tasks=$planned+query($db,"SELECT
        sum(round(planned_minutes::numeric*labor_cost_hour/60)) AS labor_planned,
        sum(round(planned_minutes::numeric*equipment_cost_hour/60)) AS equipment_planned,
        ".ORDER_TASK_ACTUAL_COSTS.",
        sum(pay.confirmed_fee) AS piecework_actual,
        count(*) FILTER (WHERE finished_at IS NOT NULL AND work_code_id IS NOT NULL AND pay.confirmed_fee IS NULL) AS awaiting_piecework,
        count(*) FILTER (WHERE labor_cost_hour IS NULL) AS labor_unpriced,
        count(*) FILTER (WHERE equipment_cost_hour IS NULL) AS equipment_unpriced
        FROM ".ORDER_TASK_COST_SOURCE." WHERE lab_id=? AND order_id=? AND NOT outsourced
        AND EXISTS(SELECT 1 FROM order_items line WHERE line.lab_id=production_tasks.lab_id
            AND line.order_id=production_tasks.order_id AND line.id=production_tasks.item_id
            AND (line.canceled_at IS NULL OR production_tasks.started_at IS NOT NULL OR production_tasks.finished_at IS NOT NULL))",$scope)->fetch();
    $manual=query($db,'SELECT e.id,e.category,e.name,e.planned,e.actual,e.created_at,e.voided_at,e.void_reason,
        j.id AS contract_job,j.received_at,u.name AS author,v.name AS void_author FROM order_cost_entries e
        LEFT JOIN contract_jobs j ON j.lab_id=e.lab_id AND j.cost_id=e.id
        JOIN users u ON e.author_id=u.id LEFT JOIN users v ON e.voided_by=v.id
        WHERE e.lab_id=? AND e.order_id=? ORDER BY e.created_at DESC,e.id', $scope)->fetchAll();
    $totals=[];
    foreach(['material','labor','equipment','contractor','other'] as $category) {
        $totals[$category]=[
            'planned'=>$tasks[$category.'_planned']??null,
            'actual'=>$tasks[$category.'_actual']??null,
        ];
    }
    $valued=array_filter($order['material_costs'],static fn($r)=>(int)$r['quantity']>(int)$r['unknown_quantity']);
    if ($valued) $totals['material']['actual']=array_sum(array_column($valued,'known_cost'));
    $plannedOnly=[];
    foreach($manual as $entry) {
        if ($entry['voided_at']) continue;
        if ($entry['actual']===null) $plannedOnly[$entry['category']]=true;
        foreach(['planned','actual'] as $stage) {
            if ($entry[$stage]!==null) $totals[$entry['category']][$stage]+=$entry[$stage];
        }
    }
    $actual=array_column($totals,'actual');
    $planned=array_column($totals,'planned');
    $hasActual=count(array_filter($actual,static fn($value)=>$value!==null))>0;
    $actualTotal=$hasActual?array_sum($actual):null;
    $commercial=$order['invoice_total']!==false?(int)$order['invoice_total']:
        ($order['status']==='canceled'?0:(int)$order['total']);
    $manualWork=!$order['planned_production']&&$order['operations']!==[];
    $gaps=[
        'legacy_work'=>(bool)query($db,"SELECT 1 FROM trial_work_transfers WHERE lab_id=? AND order_id=?
            AND plan->'history' @> '[{\"type\":\"operation\"}]'::jsonb",$scope)->fetchColumn(),
        'material_actual'=>array_sum(array_column($order['material_costs'],'unknown_quantity'))>0,
        'labor_actual'=>(int)$tasks['labor_actual_unpriced'],
        'equipment_actual'=>(int)$tasks['equipment_actual_unpriced'],
        'manual_operations'=>$manualWork&&($totals['labor']['actual']===null||$totals['equipment']['actual']===null),
    ];
    $unfinished=!in_array($order['status'],['canceled','delivered','closed'],true)
        &&(($order['warranty']&&!in_array($order['status'],['ready','transferred'],true))||
            ($order['planned_production']&&array_filter($order['tasks'],static fn($t)=>!$t['finished_at']&&!$t['item_canceled_at'])));
    $incomplete=$actualTotal===null||array_filter($gaps)||$plannedOnly||$unfinished;
    $profit=$incomplete?null:$commercial-$actualTotal;
    return [
        'categories'=>$totals,'entries'=>$manual,
        'piecework_actual'=>$tasks['piecework_actual'],'awaiting_piecework'=>(int)$tasks['awaiting_piecework'],
        'material_extra_planned'=>$tasks['material_extra_planned'],
        'commercial'=>$commercial,'commercial_source'=>$order['invoice_total']!==false?'invoice':'order',
        'planned_total'=>array_filter($planned,static fn($value)=>$value!==null)?array_sum($planned):null,
        'actual_total'=>$actualTotal,'profit'=>$profit,'incomplete'=>$incomplete,
        'missing_actuals'=>array_keys($plannedOnly),'unfinished'=>$unfinished,
        'margin'=>$profit!==null&&$commercial>0?round(100*$profit/$commercial,2):null,
        'gaps'=>$gaps+[
            'material_planned'=>(int)$tasks['material_unpriced'],
            'labor_planned'=>(int)$tasks['labor_unpriced'],
            'equipment_planned'=>(int)$tasks['equipment_unpriced'],
        ],
    ];
}

function writeOrderCost(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    $scope=[$user['lab_id'],$order['id']];
    if ($action==='order-cost-void') {
        $entry=query($db,'UPDATE order_cost_entries SET voided_at=now(),voided_by=?,void_reason=?
            WHERE lab_id=? AND order_id=? AND id=? AND voided_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM contract_jobs j WHERE j.cost_id=order_cost_entries.id) RETURNING id',
            [$user['id'],text($data,'reason','Причина отмены',240,true),...$scope,id($data['entry_id']??null)])->fetchColumn();
        requireValue(is_string($entry),'Расход не найден или уже отменён.',409);
        return ['id'=>$entry];
    }
    $category=text($data,'category','Вид расхода',20,true);
    requireValue(in_array($category,['labor','equipment','contractor','other'],true),'Выберите вид расхода.');
    $planned=optionalCost($data,'planned');
    $actual=optionalCost($data,'actual');
    requireValue($planned!==null||$actual!==null,'Укажите плановую или фактическую сумму.');
    $entry=query($db,'INSERT INTO order_cost_entries(lab_id,order_id,category,name,planned,actual,author_id)
        VALUES (?,?,?,?,?,?,?) RETURNING id',[...$scope,$category,text($data,'name','Расход',120,true),
        $planned,$actual,$user['id']])->fetchColumn();
    return ['id'=>$entry];
}
