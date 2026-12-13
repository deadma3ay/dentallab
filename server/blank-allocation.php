<?php
declare(strict_types=1);

// Read totals and the visible page in a single snapshot. Use posted kopecks
// including corrections, since a fresh per-item multiplication loses rounding.
function blankAllocation(PDO $db,array $user,array $params): array {
    owner($user);
    $size=10;
    $page=stockAuditNumber($params['page']??1,1);
    requireValue($page<=1000000,'Укажите номер страницы.');
    $scope=[$user['lab_id'],id($params['material']??null),stockAuditNumber($params['lot_id']??null,1)];
    $lot=query($db,"WITH blank AS (
        SELECT l.lab_id,l.material_id,l.id,l.quantity,l.remaining,l.remaining_cost,l.unit_cost
        FROM manufacturing_blanks b JOIN stock_lots l ON l.lab_id=b.lab_id AND l.material_id=b.material_id AND l.id=b.lot_id
        WHERE b.lab_id=? AND b.material_id=? AND b.lot_id=?
    ), ledger AS (
        SELECT s.id,s.lab_id,s.kind,s.created_at,s.order_id,s.production_task_id,
            CASE WHEN s.kind IN ('opening','receipt','purchase') THEN 'received'
                 WHEN s.kind IN ('consume','usage_return') THEN 'allocated' ELSE 'other' END AS bucket,
            direction.sign*a.quantity AS quantity,direction.sign*a.cost AS cost
        FROM blank b JOIN stock_movement_lots a ON a.lab_id=b.lab_id AND a.material_id=b.material_id AND a.lot_id=b.id
        JOIN stock_movements s ON s.lab_id=a.lab_id AND s.material_id=a.material_id AND s.id=a.movement_id
        CROSS JOIN LATERAL (SELECT CASE WHEN s.kind IN ('usage_return','count_in','reversal_in') THEN -1 ELSE 1 END AS sign) direction
        WHERE s.kind NOT IN ('reserve','release')
    ), totals AS (
        SELECT bucket,sum(quantity) AS quantity,CASE WHEN count(cost)=count(*) THEN sum(cost) END AS cost
        FROM ledger GROUP BY bucket
    ), entries AS (
        SELECT * FROM ledger WHERE bucket<>'received' ORDER BY id DESC LIMIT ? OFFSET ?
    ), details AS (
        SELECT e.id,e.kind,e.created_at,e.quantity,e.cost,e.order_id,o.number AS order_number,
            i.name AS item_name,i.teeth,t.name AS task_name,r.job,r.run,r.outcome,r.basis,v.revision,
            c.revision AS correction
        FROM entries e
        LEFT JOIN orders o ON o.lab_id=e.lab_id AND o.id=e.order_id
        LEFT JOIN production_tasks t ON t.lab_id=e.lab_id AND t.order_id=e.order_id AND t.id=e.production_task_id
        LEFT JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN manufacturing_runs r ON r.lab_id=e.lab_id AND r.movement_id=e.id
        LEFT JOIN manufacturing_outputs v ON v.lab_id=r.lab_id AND v.task_id=r.task_id AND v.id=r.output_id
        LEFT JOIN production_usage_corrections c ON c.lab_id=e.lab_id AND c.order_id=e.order_id AND c.task_id=e.production_task_id
            AND e.id IN (c.returned,c.consumed)
    ) SELECT b.*,
        (SELECT count(*) FROM ledger WHERE bucket<>'received') AS movements,
        (SELECT count(DISTINCT order_id) FROM ledger WHERE bucket='allocated') AS orders,
        (SELECT jsonb_object_agg(bucket,jsonb_build_object('quantity',quantity,'cost',cost)) FROM totals) AS sums,
        (SELECT jsonb_agg(to_jsonb(d) ORDER BY d.id DESC) FROM details d) AS entries
    FROM blank b",[...$scope,$size,($page-1)*$size])->fetch();
    requireValue((bool)$lot,'Заготовка для этой партии не найдена.',404);
    $sums=json_decode($lot['sums']??'{}',true,8,JSON_THROW_ON_ERROR);
    $sums['remaining']=['quantity'=>(int)$lot['remaining'],'cost'=>lotBalanceCost($lot)];
    $zero=['quantity'=>0,'cost'=>0];
    $sums+=['received'=>['quantity'=>null,'cost'=>null],'allocated'=>$zero,'other'=>$zero];
    $matches=fn($key)=>$sums['received'][$key]===$sums['allocated'][$key]+$sums['other'][$key]+$sums['remaining'][$key];
    $state=match(true) {
        $sums['received']['quantity']===null=>'missing',
        !$matches('quantity')=>'review',
        in_array(null,array_column($sums,'cost'),true)=>'unpriced',
        !$matches('cost')=>'review',
        default=>'balanced',
    };
    return ['totals'=>$sums,'state'=>$state,'orders'=>(int)$lot['orders'],'movements'=>(int)$lot['movements'],
        'page'=>$page,'pages'=>max(1,(int)ceil($lot['movements']/$size)),
        'entries'=>json_decode($lot['entries']??'[]',true,8,JSON_THROW_ON_ERROR)];
}
