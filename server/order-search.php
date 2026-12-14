<?php
declare(strict_types=1);

// Both registers accept an unambiguous number or tooth as well as free text.
// Always compare FDI codes as separate values, including old comma-separated lists.
function orderSearchTarget(string $term): ?array {
    if (preg_match('/^(?:№|#|наряд\s*№?)\s*([0-9]+)$/iuD',$term,$m))
        return ['number',ltrim($m[1],'0')?:'0'];
    if (preg_match('/^(?:зуб|fdi)\s*№?\s*([1-4][1-8])$/iuD',$term,$m))
        return ['tooth',$m[1]];
    return null;
}

const ORDER_FDI_MATCH = "?=ANY(regexp_split_to_array(i.teeth,'[^0-9]+'))";

function restrictOrderTarget(array $target,array &$scope): string {
    [$kind,$term]=$target;
    $scope[]=$term;
    if ($kind==='number') return ' AND o.number::text=?';
    return ' AND EXISTS (SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
        AND i.canceled_at IS NULL AND '.ORDER_FDI_MATCH.')';
}

// Apply the same predicates before the register count, queue classification,
// debt sum and pagination. Staff search must not become a name oracle for clinics.
function orderSearchFilter(string $term,bool $staff,array &$scope): string {
    if ($term==='') return '';
    if ($target=orderSearchTarget($term)) return restrictOrderTarget($target,$scope);
    $where=" AND (strpos(dental_fold(concat_ws(' ',o.number,o.title,o.case_code,o.clinic_reference,o.doctor,c.name)),dental_fold(?))>0
        OR EXISTS (SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL
            AND (strpos(dental_fold(i.name),dental_fold(?))>0";
    array_push($scope,$term,$term);
    if ($staff) {
        $where.=' OR strpos(dental_fold(i.sku),dental_fold(?))>0';
        $scope[]=$term;
    }
    if (preg_match('/^[1-4][1-8]$/D',$term)) {
        $where.=' OR '.ORDER_FDI_MATCH;
        $scope[]=$term;
    }
    $where.='))';
    if ($staff) {
        $where.=" OR EXISTS (SELECT 1 FROM production_tasks t
            JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
            WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND i.canceled_at IS NULL
                AND (o.status<>'canceled' OR t.finished_at IS NOT NULL)
                AND NOT t.outsourced AND strpos(dental_fold(t.assignee),dental_fold(?))>0)
            OR EXISTS (SELECT 1 FROM operation_timers t JOIN users u ON u.lab_id=t.lab_id AND u.id=t.author_id
                WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.ended_at IS NULL
                AND o.status<>'canceled' AND strpos(dental_fold(u.name),dental_fold(?))>0)";
        array_push($scope,$term,$term);
    }
    return $where.')';
}

// Only fetch the matched line for the authorised page. Keep multiple matching
// items from multiplying rows or balances in any of the register queries.
function attachOrderWork(PDO $db,string $lab,string $search,array &$rows): void {
    if (!$rows) return;
    $target=orderSearchTarget($search);
    $term=$target ? ($target[0]==='tooth'?$target[1]:'') : $search;
    $tooth=preg_match('/^[1-4][1-8]$/D',$term)?$term:null;
    if ($term==='') $term=null;
    $ids=array_column($rows,'id');
    $in=implode(',',array_fill(0,count($ids),'?'));
    $items=query($db,"WITH lines AS (
        SELECT i.order_id,i.id,i.name,i.teeth,i.shade,
            CASE WHEN ".ORDER_FDI_MATCH." THEN 2 WHEN strpos(dental_fold(i.name),dental_fold(?))>0 THEN 1 ELSE 0 END AS relevance,
            CASE WHEN strpos(dental_fold(i.sku),dental_fold(?))>0 THEN i.sku END AS code,
            count(*) OVER (PARTITION BY i.order_id)-1 AS others
        FROM order_items i WHERE i.lab_id=? AND i.order_id IN ($in) AND i.canceled_at IS NULL
    ) SELECT DISTINCT ON (order_id) order_id,name,teeth,shade,code,others FROM lines
        ORDER BY order_id,relevance DESC,(code IS NOT NULL) DESC,id",
        [$tooth,$term,$term,$lab,...$ids])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    foreach ($rows as &$row) if (isset($items[$row['id']])) $row['work']=$items[$row['id']];
}
