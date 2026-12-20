<?php
declare(strict_types=1);

const ANALYTICS_COSTS=['material','labor','equipment','contractor','other'];

// Rounded cumulative shares give exactly the original number of kopecks, including the last cent.
function splitAnalyticsAmount(int $amount,array $weights): array {
    $sum=array_sum($weights);
    $running=$allocated=0;
    $parts=[];
    foreach ($weights as $key=>$weight) {
        $running+=$weight;
        $through=$sum ? ($running===$sum?$amount:(int)round($amount*$running/$sum)) : 0;
        $parts[$key]=$through-$allocated;
        $allocated=$through;
    }
    return $parts;
}

// Keep cash on its own time axis, as in the reconciliation journal. Transfers and
// applications of an advance do not bring fresh cash into the laboratory.
function analyticsCash(PDO $db,array $scope): array {
    $params=[$scope[0],$scope[3]??null,$scope[1],$scope[2]];
    return query($db,"WITH scope AS (
        SELECT ?::uuid AS lab,?::uuid AS clinic,?::date AS lo,?::date AS hi
    ), ledger AS (
        SELECT COALESCE(p.received_on,(p.created_at AT TIME ZONE dental_zone(p.lab_id))::date) AS day,
            o.clinic_id,p.amount AS incoming,0 AS outgoing
        FROM scope s JOIN payments p ON p.lab_id=s.lab
        LEFT JOIN documents d ON d.lab_id=p.lab_id AND d.id=p.document_id
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=COALESCE(p.order_id,d.order_id)
        UNION ALL
        SELECT (r.created_at AT TIME ZONE dental_zone(r.lab_id))::date,o.clinic_id,0,r.amount
        FROM scope s JOIN payment_refunds r ON r.lab_id=s.lab
        JOIN documents d ON d.lab_id=r.lab_id AND d.id=r.document_id
        JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
        UNION ALL
        SELECT COALESCE(a.received_on,(a.created_at AT TIME ZONE dental_zone(a.lab_id))::date),a.clinic_id,a.amount,0
        FROM scope s JOIN clinic_advances a ON a.lab_id=s.lab WHERE a.origin_invoice IS NULL
          AND NOT EXISTS (SELECT 1 FROM clinic_opening_lines l WHERE l.lab_id=a.lab_id AND l.clinic_id=a.clinic_id AND l.advance_id=a.id)
        UNION ALL
        SELECT (v.created_at AT TIME ZONE dental_zone(v.lab_id))::date,v.clinic_id,-a.amount,0
        FROM scope s JOIN clinic_receipt_voids v ON v.lab_id=s.lab
        JOIN clinic_advances a ON a.lab_id=v.lab_id AND a.clinic_id=v.clinic_id AND a.id=v.advance_id
        UNION ALL
        SELECT (m.created_at AT TIME ZONE dental_zone(m.lab_id))::date,m.clinic_id,0,m.amount
        FROM scope s JOIN clinic_advance_moves m ON m.lab_id=s.lab WHERE m.kind='refund'
    )
    SELECT day,clinic_id,sum(incoming)::bigint AS incoming,sum(outgoing)::bigint AS outgoing
    FROM ledger CROSS JOIN scope WHERE day BETWEEN lo-(hi-lo+1) AND hi AND (clinic IS NULL OR clinic_id=clinic)
    GROUP BY day,clinic_id",$params)->fetchAll();
}

// Use the very same attribution for charges, invoicing and receipts. The calling
// query binds i to the individual order item, including its laboratory.
const ANALYTICS_PEOPLE="(
                SELECT jsonb_agg(jsonb_build_object('user',COALESCE(pc.technician_id,t.technician_id),
                    'name',COALESCE(u.name,NULLIF(trim(t.assignee),'')),'external',t.outsourced,
                    'weight',CASE WHEN t.untimed THEN 1 ELSE t.planned_minutes END::bigint*COALESCE(pc.share_bp,10000)) ORDER BY t.id,pc.technician_id)
                FROM production_tasks t
                LEFT JOIN piecework_credits pc ON pc.lab_id=t.lab_id AND pc.order_id=t.order_id AND pc.task_id=t.id
                LEFT JOIN users u ON u.lab_id=t.lab_id AND u.id=COALESCE(pc.technician_id,t.technician_id)
                WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id
                    AND t.finished_at IS NOT NULL AND t.rework_of IS NULL
            )";

// A journal charge can exist without an invoice. Payment dates are independent
// of charge dates. Only split a payment if the order is known unambiguously.
function analyticsActivity(PDO $db,array $scope): PDOStatement {
    $people=ANALYTICS_PEOPLE;
    return query($db,"WITH scope AS (
        SELECT ?::uuid AS lab,?::uuid AS clinic,?::date AS lo,?::date AS hi
    ), direct AS (
        SELECT o.lab_id,o.id AS order_id,sum(p.amount)::bigint AS amount
        FROM scope s JOIN payments p ON p.lab_id=s.lab
        LEFT JOIN documents d ON d.lab_id=p.lab_id AND d.id=p.document_id
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=COALESCE(p.order_id,d.order_id)
        WHERE COALESCE(p.received_on,(p.created_at AT TIME ZONE dental_zone(p.lab_id))::date) BETWEEN s.lo AND s.hi
          AND (s.clinic IS NULL OR o.clinic_id=s.clinic)
          AND (p.order_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM period_invoice_orders b
              WHERE b.lab_id=d.lab_id AND b.anchor_order_id=d.order_id AND b.order_id<>d.order_id AND b.retired_by IS NULL))
        GROUP BY o.lab_id,o.id
    ), events AS (
        SELECT c.lab_id,c.order_id,c.item_id,c.amount AS charged,c.charged_on,0 AS credited,0 AS paid
        FROM scope s JOIN dental_charge_events c ON c.lab_id=s.lab WHERE c.charged_on BETWEEN s.lo AND s.hi
        UNION ALL
        SELECT x.lab_id,x.order_id,x.item_id,0,NULL,x.amount,0
        FROM scope s JOIN dental_open_allocations x ON x.lab_id=s.lab
        JOIN clinic_advances a ON a.lab_id=x.lab_id AND a.clinic_id=x.clinic_id AND a.id=x.advance_id
        WHERE a.origin_invoice IS NULL AND COALESCE(a.received_on,(a.created_at AT TIME ZONE dental_zone(a.lab_id))::date) BETWEEN s.lo AND s.hi
          AND NOT EXISTS (SELECT 1 FROM clinic_opening_lines l WHERE l.lab_id=a.lab_id AND l.clinic_id=a.clinic_id AND l.advance_id=a.id)
          AND NOT EXISTS (SELECT 1 FROM clinic_receipt_voids v WHERE v.lab_id=a.lab_id AND v.clinic_id=a.clinic_id AND v.advance_id=a.id)
        UNION ALL
        SELECT d.lab_id,d.order_id,i.id,0,NULL,0,d.amount FROM direct d
        JOIN order_items i ON i.lab_id=d.lab_id AND i.order_id=d.order_id AND i.canceled_at IS NULL
    ), flow AS (
        SELECT lab_id,order_id,item_id,sum(charged)::bigint AS charged,max(charged_on) AS day,
            sum(credited)::bigint AS credited,max(paid) AS paid
        FROM events GROUP BY lab_id,order_id,item_id
    )
    SELECT o.number,o.clinic_id,max(f.paid) AS paid,
        jsonb_agg(jsonb_build_object('name',i.name,'unit',i.unit,'units',i.quantity,'day',f.day,
            'price',CASE WHEN o.handover_mode IS NULL THEN i.quantity*i.unit_price+i.price_adjustment ELSE COALESCE(c.amount,0) END,
            'charged',f.charged,'credited',f.credited,'people',$people) ORDER BY i.id) AS items
    FROM scope s JOIN flow f ON f.lab_id=s.lab JOIN orders o ON o.lab_id=f.lab_id AND o.id=f.order_id
    JOIN order_items i ON i.lab_id=f.lab_id AND i.order_id=f.order_id AND i.id=f.item_id
    LEFT JOIN order_charges c ON c.lab_id=f.lab_id AND c.order_id=f.order_id AND c.item_id=f.item_id
    WHERE s.clinic IS NULL OR s.clinic=o.clinic_id GROUP BY o.id,o.number,o.clinic_id",
        [$scope[0],$scope[3]??null,$scope[1],$scope[2]]);
}

function analyticsOrders(PDO $db,array $scope,string $filter): PDOStatement {
    $source=profitabilitySource($filter);
    $people=ANALYTICS_PEOPLE;
    return query($db,"$source, costs AS (
        SELECT original_id,sum(material) AS material,sum(labor) AS labor,sum(equipment) AS equipment,
            sum(contractor) AS contractor,sum(other) AS other,count(*) FILTER (WHERE warranty) AS warranties,
            sum(COALESCE(material,0)+COALESCE(labor,0)+COALESCE(equipment,0)+COALESCE(contractor,0)+COALESCE(other,0))
                FILTER (WHERE warranty) AS warranty_cost,
            count(*) FILTER (WHERE missing_material OR missing_labor OR missing_equipment OR missing_entries
                OR legacy_work OR open_warranty OR missing_manual OR num_nonnulls(material,labor,equipment,contractor,other)=0) AS incomplete
        FROM order_actual GROUP BY original_id
    )
    SELECT b.order_id,o.number,b.invoice_id,b.clinic_id,b.day,b.revenue,x.*,
        (SELECT jsonb_agg(jsonb_build_object('id',i.id,'name',i.name,'units',i.quantity,'unit',i.unit,
            'price',i.quantity*i.unit_price+i.price_adjustment,'people',$people) ORDER BY i.id) FROM order_items i WHERE i.lab_id=b.lab_id AND i.order_id=b.order_id
                AND i.canceled_at IS NULL) AS items
    FROM billed_orders b JOIN orders o ON o.lab_id=b.lab_id AND o.id=b.order_id
    JOIN costs x ON x.original_id=b.order_id ORDER BY b.day,b.order_id",$scope);
}

function analyticsTeam(PDO $db,array $scope,string $filter): array {
    // Operations are counted on completion, even if the invoice comes in another month.
    return query($db,"SELECT COALESCE(pc.technician_id,t.technician_id) AS staff_id,
        COALESCE(u.name,NULLIF(trim(t.assignee),'')) AS name,
        count(*) AS tasks,count(DISTINCT t.order_id) AS jobs,
        count(*) FILTER (WHERE t.rework_of IS NOT NULL OR o.warranty) AS reworks,
        count(*) FILTER (WHERE (t.finished_at AT TIME ZONE dental_zone(o.lab_id))::date<=COALESCE(t.agreed_due_on,o.due_on)) AS ontime,
        round(sum(t.planned_minutes*COALESCE(pc.share_bp,10000)::numeric/10000))::bigint AS planned,
        round(sum(t.actual_minutes*COALESCE(pc.share_bp,10000)::numeric/10000))::bigint AS minutes,
        count(*) FILTER (WHERE t.actual_minutes IS NULL) AS missing_time
        FROM orders o JOIN production_tasks t ON t.lab_id=o.lab_id AND t.order_id=o.id
        LEFT JOIN piecework_credits pc ON pc.lab_id=t.lab_id AND pc.order_id=t.order_id AND pc.task_id=t.id
        LEFT JOIN users u ON u.lab_id=t.lab_id AND u.id=COALESCE(pc.technician_id,t.technician_id)
        WHERE o.lab_id=? AND t.finished_at>=(?::date::timestamp AT TIME ZONE dental_zone(o.lab_id))
            AND t.finished_at<((?::date+1)::timestamp AT TIME ZONE dental_zone(o.lab_id)) AND NOT t.outsourced $filter
        GROUP BY 1,2",$scope)->fetchAll();
}

const ANALYTICS_SHARES=['charged'=>0,'linked'=>0,'revenue'=>0,'orders'=>[]];

function analyticsAttribute(array &$works,array &$staff,array $item,int $number,array $amounts): int {
    $key=$item['name']."\0".$item['unit'];
    $works[$key]??=['name'=>$item['name'],'unit'=>$item['unit'],'units'=>0,'charged_units'=>0,
        'actual'=>0,'incomplete'=>false]+ANALYTICS_SHARES;
    $works[$key]['orders'][$number]=true;
    $people=$item['people']??[];
    $weights=array_column($people,'weight');
    $assignedRevenue=0;
    foreach ($amounts as $field=>$amount) {
        $works[$key][$field]+=$amount;
        if (!$amount) continue;
        $sums=splitAnalyticsAmount($amount,$weights);
        foreach ($people as $i=>$person) {
            if ($person['external']||!$person['user']||!$person['name']||!$sums[$i]) continue;
            $id=$person['user'];
            $staff[$id]??=['name'=>$person['name']]+ANALYTICS_SHARES;
            $staff[$id][$field]+=$sums[$i];
            $staff[$id]['orders'][$number]=true;
            if ($field==='revenue') $assignedRevenue+=$sums[$i];
        }
    }
    return $assignedRevenue;
}

function analyticsSales(array $order,array &$works,array &$staff): int {
    $amount=(int)$order['revenue'];
    $items=json_decode($order['items']??'[]',true,16,JSON_THROW_ON_ERROR);
    $weights=array_column($items,'price');
    if (!array_sum($weights)) {
        $items=[['name'=>'Без стоимости позиций','units'=>0,'unit'=>'']];
        $weights=[1];
    }
    $shares=splitAnalyticsAmount($amount,$weights);
    $costs=splitAnalyticsAmount((int)$order['actual'],$weights);
    $assigned=0;
    foreach ($items as $index=>$item) {
        $key=$item['name']."\0".$item['unit'];
        $assigned+=analyticsAttribute($works,$staff,$item,(int)$order['number'],['revenue'=>$shares[$index]]);
        $works[$key]['units']+=$item['units'];
        $works[$key]['actual']+=$costs[$index];
        if ($order['incomplete']) $works[$key]['incomplete']=true;
    }
    return $amount-$assigned;
}

function analyticsRank(array $rows): array {
    foreach ($rows as &$row) {
        if (isset($row['orders'])&&is_array($row['orders'])) $row['orders']=count($row['orders']);
    }
    unset($row);
    usort($rows,fn($a,$b)=>$b['revenue']<=>$a['revenue']?:strcmp($a['name'],$b['name']));
    return $rows;
}

function laboratoryAnalytics(PDO $db,array $user,array $params): array {
    [$scope,$filter]=profitabilityPeriod($db,$user,$params);
    [$lab,$from,$to]=$scope;
    $start=new DateTimeImmutable($from);
    $days=1+$start->diff(new DateTimeImmutable($to))->days;
    $priorFrom=$start->modify("-$days days")->format('Y-m-d');
    $priorTo=$start->modify('-1 day')->format('Y-m-d');
    $priorScope=[$lab,$priorFrom,$priorTo];
    if (isset($scope[3])) $priorScope[]=$scope[3];
    $previous=query($db,"SELECT COALESCE(sum(d.total+COALESCE((SELECT sum(delta) FROM invoice_corrections c
            WHERE c.lab_id=d.lab_id AND c.invoice_id=d.id),0)),0)::bigint AS revenue,count(*) AS invoices
        FROM dental_current_documents d JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
        WHERE d.lab_id=? AND d.kind='invoice' AND d.created_at>=(?::date::timestamp AT TIME ZONE dental_zone(d.lab_id))
          AND d.created_at<((?::date+1)::timestamp AT TIME ZONE dental_zone(d.lab_id)) $filter",$priorScope)->fetch()
        +['cash'=>0,'from'=>$priorFrom,'to'=>$priorTo];

    $zero=array_fill_keys(ANALYTICS_COSTS,null)+['orders'=>0,'invoices'=>0,'revenue'=>0,'incomplete'=>0,'warranties'=>0,
        'warranty_cost'=>0,'loss'=>0,'loss_count'=>0,'cash'=>0,'charged'=>0,'linked'=>0,'active_orders'=>0,'incoming'=>0,'refunds'=>0];
    $totals=$zero;
    $clinics=$daily=$rows=$staff=$works=$invoices=$attention=[];
    $unassigned=0;
    $point=['charged'=>0,'revenue'=>0,'cash'=>0,'orders'=>0];
    foreach (query($db,"SELECT id,name FROM clinics WHERE lab_id=? ORDER BY name,id",[$lab]) as $clinic) {
        $clinics[]=$clinic;
        $rows[$clinic['id']]=$clinic+$zero;
    }
    foreach (analyticsCash($db,$scope) as $entry) {
        $net=$entry['incoming']-$entry['outgoing'];
        if ($entry['day']<$from) {
            $previous['cash']+=$net;
            continue;
        }
        $day=$entry['day'];
        $daily[$day]??=['day'=>$day]+$point;
        $daily[$day]['cash']+=$net;
        $row=&$rows[$entry['clinic_id']];
        $row['cash']+=$net;
        $row['incoming']+=$entry['incoming'];
        $row['refunds']+=$entry['outgoing'];
        unset($row);
    }
    foreach (analyticsTeam($db,$scope,$filter) as $member) {
        if (!$member['staff_id']||!$member['name']) continue;
        $key=$member['staff_id'];
        unset($member['staff_id']);
        if ($member['missing_time']) $member['minutes']=null;
        $staff[$key]=$member+ANALYTICS_SHARES;
    }
    $active=[];
    foreach (analyticsActivity($db,$scope) as $order) {
        $items=json_decode($order['items'],true,16,JSON_THROW_ON_ERROR);
        $payments=splitAnalyticsAmount((int)$order['paid'],array_column($items,'price'));
        foreach ($items as $index=>$item) {
            $linked=$item['credited']+$payments[$index];
            if (!$linked&&!$item['charged']) continue;
            $active[$order['clinic_id']][$order['number']]=true;
            $rows[$order['clinic_id']]['charged']+=$item['charged'];
            $rows[$order['clinic_id']]['linked']+=$linked;
            analyticsAttribute($works,$staff,$item,(int)$order['number'],['charged'=>$item['charged'],'linked'=>$linked]);
            if ($item['charged']) {
                $works[$item['name']."\0".$item['unit']]['charged_units']+=$item['units'];
                $day=$item['day'];
                $daily[$day]??=['day'=>$day]+$point;
                $daily[$day]['charged']+=$item['charged'];
            }
        }
    }
    foreach (analyticsOrders($db,$scope,$filter) as $order) {
        $day=$order['day'];
        $daily[$day]??=['day'=>$day]+$point;
        $daily[$day]['revenue']+=$order['revenue'];
        $daily[$day]['orders']++;
        $row=&$rows[$order['clinic_id']];
        if (!isset($invoices[$order['invoice_id']])) {
            $row['invoices']++;
            $invoices[$order['invoice_id']]=true;
        }
        $active[$order['clinic_id']][$order['number']]=true;
        $row['orders']++;
        foreach (array_merge(ANALYTICS_COSTS,['revenue','warranties','warranty_cost','incomplete']) as $field) {
            if ($order[$field]!==null) $row[$field]=($row[$field]??0)+(int)$order[$field];
        }
        $result=profitabilityTotals($order,ANALYTICS_COSTS);
        $loss=max(0,-($result['profit']??0));
        if ($loss) {
            $row['loss']+=$loss;
            $row['loss_count']++;
        }
        if ($loss||$order['incomplete']||$order['warranties']) {
            $attention[]=['id'=>$order['order_id'],'number'=>$order['number'],'clinic'=>$row['name'],'day'=>$day,
                'revenue'=>(int)$order['revenue'],'actual'=>$result['actual'],'profit'=>$result['profit'],
                'warranties'=>$order['warranties'],'incomplete'=>$order['incomplete']];
        }
        unset($row);
        $unassigned+=analyticsSales($result,$works,$staff);
    }
    foreach ($works as &$work) {
        if ($work['incomplete']||!$work['units']) $work['actual']=null;
        $work['profit']=$work['actual']===null?null:$work['revenue']-$work['actual'];
        $work['margin']=$work['profit']!==null&&$work['revenue']?round(100*$work['profit']/$work['revenue'],2):null;
    }
    unset($work);
    foreach ($staff as &$employee) {
        $employee+=['tasks'=>0,'jobs'=>0,'reworks'=>0,'ontime'=>0,'minutes'=>null,'planned'=>0];
    }
    unset($employee);
    foreach ($rows as $id=>$row) {
        $row['active_orders']=count($active[$id]??[]);
        if (!$row['active_orders']&&!$row['incoming']&&!$row['refunds']) {
            unset($rows[$id]);
            continue;
        }
        foreach ($zero as $key=>$_) if ($row[$key]!==null) $totals[$key]=($totals[$key]??0)+$row[$key];
        $rows[$id]=profitabilityTotals($row,ANALYTICS_COSTS);
    }
    ksort($daily);
    usort($attention,fn($a,$b)=>($a['profit']??0)<=>($b['profit']??0)?:$b['number']<=>$a['number']);
    return ['from'=>$from,'to'=>$to,'days'=>$days,'clinics'=>$clinics,'totals'=>profitabilityTotals($totals,ANALYTICS_COSTS),
        'previous'=>$previous,'rows'=>analyticsRank($rows),'works'=>analyticsRank($works),'staff'=>analyticsRank($staff),
        'cash'=>$totals['cash'],'daily'=>array_values($daily),'unassigned'=>$unassigned,'attention'=>$attention];
}
