<?php
declare(strict_types=1);

// Use the very same queue for actual reservations and the expected arrival
// of the last missing unit. An ETA is not a reservation or clearance to start.
const PRODUCTION_DEMAND_OPEN = "t.finished_at IS NULL AND t.required_quantity>t.reserved_quantity
    AND o.status IN ('accepted','modeling','production','quality')";
const PRODUCTION_ALLOCATION_ORDER = "(o.priority='urgent') DESC,o.due_on,o.number,t.item_id,t.position,t.id";
const CONFIRMED_MATERIAL_ARRIVAL = "p.status='ordered' AND p.received<p.quantity AND b.status IN ('sent','invoiced','paid','partial')
    AND b.expected_on>=(now() AT TIME ZONE dental_zone(p.lab_id))::date";
const ORDER_SHORT_MATERIAL = "EXISTS (SELECT 1 FROM dental_production_demands t
    JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
    WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND i.canceled_at IS NULL AND i.quality_checked_at IS NULL
        AND ".PRODUCTION_DEMAND_OPEN.")";

// Only select the authorised page's unfinished items. For those SKUs, intersect
// cumulative demand in priority order with the remaining confirmed deliveries.
// Never expose the queue, the warehouse balance or supplier terms to reception.
function orderSupplyGaps(PDO $db,array $user,array $ids): array {
    if (!$ids||!canManageClinic($user)) return [];
    $lab=$user['lab_id'];
    $open=PRODUCTION_DEMAND_OPEN;
    $priority=PRODUCTION_ALLOCATION_ORDER;
    $confirmed=CONFIRMED_MATERIAL_ARRIVAL;
    $rows=query($db,"WITH wanted AS MATERIALIZED (
        SELECT t.id,t.material_id,t.ordinal,m.name,m.unit,t.required_quantity-t.reserved_quantity AS missing,
            least(o.due_on,t.agreed_due_on,(ft.finish_by AT TIME ZONE dental_zone(t.lab_id))::date) AS need_by
        FROM dental_production_demands t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN materials m ON m.lab_id=t.lab_id AND m.id=t.material_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN dental_fitting_tasks ft ON ft.lab_id=t.lab_id AND ft.task_id=t.id
        WHERE t.lab_id=? AND t.order_id=ANY(?::uuid[]) AND $open
            AND i.canceled_at IS NULL AND i.quality_checked_at IS NULL
    ), incoming AS MATERIALIZED (
        SELECT p.material_id,b.id,b.number,b.expected_on,p.quantity-p.received AS amount,
            sum(p.quantity-p.received) OVER (PARTITION BY p.material_id
                ORDER BY b.expected_on,b.number,p.id ROWS UNBOUNDED PRECEDING) AS supplied
        FROM purchase_orders p JOIN purchase_batches b ON b.lab_id=p.lab_id AND b.id=p.batch_id
        WHERE p.lab_id=? AND p.material_id IN (SELECT material_id FROM wanted)
            AND $confirmed
    ), queue AS (
        SELECT t.id,t.material_id,sum(t.required_quantity-t.reserved_quantity)
            OVER (PARTITION BY t.material_id ORDER BY $priority ROWS UNBOUNDED PRECEDING) AS demand
        FROM dental_production_demands t JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        WHERE t.lab_id=? AND $open AND t.material_id IN (SELECT material_id FROM incoming)
    )
    SELECT w.*,b.id AS batch_id,b.number,b.expected_on,
        least(q.demand,b.supplied)-greatest(q.demand-w.missing,b.supplied-b.amount) AS portion
    FROM wanted w LEFT JOIN queue q ON q.id=w.id AND q.material_id=w.material_id
    LEFT JOIN incoming b ON b.material_id=w.material_id AND b.supplied>q.demand-w.missing
        AND b.supplied-b.amount<q.demand
    ORDER BY w.id,w.ordinal,b.expected_on,b.number",[$lab,'{'.implode(',',$ids).'}',$lab,$lab]);
    $result=[];
    foreach ($rows as $line) {
        $id=$line['id'];
        $material=$line['material_id'];
        $result[$id][$material]??=['name'=>$line['name'],'unit'=>$line['unit'],'missing'=>(int)$line['missing'],
            'need_by'=>$line['need_by'],'scheduled'=>0,'expected_on'=>null];
        $gap=&$result[$id][$material];
        if ($user['role']==='owner') $gap['material_id']=$material;
        if ($line['batch_id']) {
            $gap['scheduled']+=(int)$line['portion'];
            if ($gap['scheduled']===$gap['missing']) $gap['expected_on']=$line['expected_on'];
            if ($user['role']==='owner') $gap['deliveries'][]=['id'=>$line['batch_id'],'number'=>(int)$line['number'],
                'expected_on'=>$line['expected_on'],'amount'=>(int)$line['portion']];
        }
        unset($gap);
    }
    if ($user['role']==='owner') return array_map('array_values',$result);
    // The office may discuss a date for the work, never the SKU, quantities
    // or supplier. One operation has no ETA until all its components do.
    return array_map(static function (array $lines): array {
        $dates=array_column($lines,'expected_on');
        return [['need_by'=>min(array_column($lines,'need_by')),
            'expected_on'=>in_array(null,$dates,true)?null:max($dates)]];
    },$result);
}
