<?php
declare(strict_types=1);

function profitabilityPeriod(PDO $db,array $user,array $params): array {
    owner($user);
    $from=optionalDate($params,'from','Начало периода');
    $to=optionalDate($params,'to','Конец периода');
    requireValue($from!==null&&$to!==null&&$from<=$to,'Укажите период отчёта.');
    $today=(new DateTimeImmutable('today',LabClock::zone()))->format('Y-m-d');
    requireValue($to<=$today,'Конец периода не может быть позже сегодняшней даты.');
    $scope=[$user['lab_id'],$from,$to];
    $clinicFilter='';
    if (($params['clinic']??'')!=='') {
        [, $clinic]=clinicScope($db,$user,$params['clinic']);
        $clinicFilter='AND o.clinic_id=?';
        $scope[]=$clinic;
    }

    return [$scope,$clinicFilter];
}

// Both reports must apply the same cost and warranty rules, including missing prices.
function profitabilitySource(string $clinicFilter): string {
    $taskCosts=ORDER_TASK_ACTUAL_COSTS;
    $taskSource=ORDER_TASK_COST_SOURCE;
    $stockCostJoin=STOCK_MOVEMENT_LOT_COST_JOIN;
    return "WITH invoices AS MATERIALIZED (
        SELECT d.id,d.lab_id,d.order_id,o.clinic_id,(d.created_at AT TIME ZONE dental_zone(d.lab_id))::date AS day,
            d.total+COALESCE(correction.delta,0) AS revenue
        FROM dental_current_documents d JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
        LEFT JOIN LATERAL (SELECT sum(delta) AS delta FROM invoice_corrections
            WHERE lab_id=d.lab_id AND invoice_id=d.id) correction ON true
        WHERE d.lab_id=? AND d.kind='invoice'
        AND d.created_at>=(?::date::timestamp AT TIME ZONE dental_zone(d.lab_id))
        AND d.created_at<((?::date+1)::timestamp AT TIME ZONE dental_zone(d.lab_id)) $clinicFilter
    ), billed_orders AS (
        SELECT i.lab_id,i.clinic_id,i.id AS invoice_id,i.day,COALESCE(p.order_id,i.order_id) AS order_id,
            CASE WHEN p.order_id IS NULL THEN i.revenue ELSE p.amount+COALESCE((
                SELECT sum(c.delta) FROM invoice_corrections c
                WHERE c.lab_id=i.lab_id AND c.invoice_id=i.id AND c.order_id=p.order_id),0) END AS revenue
        FROM invoices i LEFT JOIN dental_current_coverage p ON p.lab_id=i.lab_id AND p.anchor_order_id=i.order_id
    ), cost_orders AS (
        SELECT b.lab_id,b.clinic_id,b.order_id,b.order_id AS original_id,false AS warranty FROM billed_orders b
        UNION ALL
        SELECT b.lab_id,b.clinic_id,w.child_order_id,b.order_id,true FROM billed_orders b
        JOIN warranty_claims w ON w.lab_id=b.lab_id AND w.original_order_id=b.order_id
        WHERE w.child_order_id IS NOT NULL
    ), order_actual AS (
        SELECT c.clinic_id,c.original_id,c.warranty,
            stock.material,
            CASE WHEN t.labor_actual IS NOT NULL OR m.labor IS NOT NULL THEN COALESCE(t.labor_actual,0)+COALESCE(m.labor,0) END AS labor,
            CASE WHEN t.equipment_actual IS NOT NULL OR m.equipment IS NOT NULL
                THEN COALESCE(t.equipment_actual,0)+COALESCE(m.equipment,0) END AS equipment,
            m.contractor,m.other,
            COALESCE(stock.unpriced,false) AS missing_material,
            t.labor_actual_unpriced>0 AS missing_labor,t.equipment_actual_unpriced>0 AS missing_equipment,
            COALESCE(m.planned_only,false) AS missing_entries,
            EXISTS(SELECT 1 FROM trial_work_transfers tr WHERE tr.lab_id=c.lab_id AND tr.order_id=c.order_id
                AND tr.plan->'history' @> '[{\"type\":\"operation\"}]'::jsonb) AS legacy_work,
            c.warranty AND o.status NOT IN ('ready','transferred','delivered','closed','canceled') AS open_warranty,
            NOT o.planned_production AND (m.labor IS NULL OR m.equipment IS NULL) AND EXISTS(SELECT 1 FROM operations
                WHERE lab_id=c.lab_id AND order_id=c.order_id) AS missing_manual
        FROM cost_orders c JOIN orders o ON o.lab_id=c.lab_id AND o.id=c.order_id
        CROSS JOIN LATERAL (SELECT $taskCosts FROM $taskSource WHERE lab_id=c.lab_id AND order_id=c.order_id AND NOT outsourced) t
        CROSS JOIN LATERAL (SELECT CASE WHEN sum(s.quantity*s.direction)>0 THEN sum(a.cost*s.direction) END AS material,
            sum((s.quantity-COALESCE(a.valued_quantity,0))*s.direction)>0 AS unpriced
            FROM dental_stock_usage s $stockCostJoin
            WHERE s.lab_id=c.lab_id AND s.order_id=c.order_id) stock
        CROSS JOIN LATERAL (SELECT bool_or(actual IS NULL) AS planned_only,
            sum(actual) FILTER (WHERE category='labor') AS labor,
            sum(actual) FILTER (WHERE category='equipment') AS equipment,
            sum(actual) FILTER (WHERE category='contractor') AS contractor,
            sum(actual) FILTER (WHERE category='other') AS other
            FROM order_cost_entries WHERE lab_id=c.lab_id AND order_id=c.order_id AND voided_at IS NULL) m
    )";
}

function profitability(PDO $db,array $user,array $params): array {
    [$scope,$clinicFilter]=profitabilityPeriod($db,$user,$params);
    [, $from,$to]=$scope;
    $source=profitabilitySource($clinicFilter);
    $rows=query($db,"$source, clinic_costs AS (
        SELECT clinic_id,count(*) FILTER (WHERE NOT warranty) AS orders,count(*) FILTER (WHERE warranty) AS warranties,
            sum(material) AS material,sum(labor) AS labor,sum(equipment) AS equipment,sum(contractor) AS contractor,sum(other) AS other,
            bool_or(missing_material) AS missing_material,bool_or(missing_labor) AS missing_labor,
            bool_or(missing_equipment) AS missing_equipment,bool_or(missing_entries) AS missing_entries,
            bool_or(open_warranty) AS open_warranty,bool_or(missing_manual) AS missing_manual,
            bool_or(legacy_work) AS legacy_work,
            bool_or(num_nonnulls(material,labor,equipment,contractor,other)=0) AS missing_all,
            count(*) FILTER (WHERE missing_material OR missing_labor OR missing_equipment OR missing_entries
                OR legacy_work OR open_warranty OR missing_manual OR num_nonnulls(material,labor,equipment,contractor,other)=0) AS incomplete
        FROM order_actual GROUP BY clinic_id
    ), clinic_sales AS (
        SELECT clinic_id,count(*) AS invoices,sum(revenue) AS revenue FROM invoices GROUP BY clinic_id
    )
    SELECT c.id,c.name,s.invoices,s.revenue,x.orders,x.warranties,x.incomplete,x.material,x.labor,x.equipment,x.contractor,x.other,
        x.missing_material,x.missing_labor,x.missing_equipment,x.missing_entries,x.open_warranty,x.missing_manual,x.missing_all,x.legacy_work
    FROM clinic_sales s JOIN clinics c ON c.id=s.clinic_id JOIN clinic_costs x ON x.clinic_id=s.clinic_id
    ORDER BY s.revenue DESC,c.name,c.id",$scope)->fetchAll();
    $money=['material','labor','equipment','contractor','other'];
    $total=array_fill_keys($money,null)+array_fill_keys(['revenue','orders','invoices','warranties','incomplete'],0);
    foreach($rows as &$row) {
        $row=profitabilityTotals($row,$money);
        foreach(array_keys($total) as $key) {
            if ($row[$key]!==null) $total[$key]=($total[$key]??0)+$row[$key];
        }
    }
    unset($row);
    return ['from'=>$from,'to'=>$to,'rows'=>$rows,'totals'=>profitabilityTotals($total,$money)];
}

function profitabilityTotals(array $metrics,array $money): array {
    $costs=array_intersect_key($metrics,array_flip($money));
    $reported=array_filter($costs,static fn($amount)=>$amount!==null);
    $metrics['actual']=$reported?array_sum($reported):null;
    $metrics['profit']=$metrics['actual']===null||$metrics['incomplete']>0?null:$metrics['revenue']-$metrics['actual'];
    $metrics['margin']=$metrics['profit']!==null&&$metrics['revenue']>0?
        round(100*$metrics['profit']/$metrics['revenue'],2):null;
    return $metrics;
}
