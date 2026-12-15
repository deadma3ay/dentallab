<?php
declare(strict_types=1);

// Both registers accept an unambiguous number or tooth as well as free text.
// Always compare FDI codes as separate values, including old comma-separated lists.
function orderSearchTarget(string $term): ?array {
    if (preg_match('/^(DL-[0-9A-F]{12})(?:-I([1-9][0-9]{0,18}))?$/iD',$term,$m))
        return ['tag',strtoupper($m[1]),$m[2]??null];
    if (preg_match('/^DLP-([0-9A-F]{32})$/iD',$term,$m))
        return ['place',$m[1]];
    if (preg_match('/^(?:прежний|старый)\s+№?\s*(\S.*)$/iuD',$term,$m))
        return ['legacy',$m[1]];
    if (preg_match('/^(?:№|#|наряд\s*№?)\s*([0-9]+)$/iuD',$term,$m))
        return ['number',ltrim($m[1],'0')?:'0'];
    if (preg_match('/^(?:зуб|fdi)\s*№?\s*([1-4][1-8])$/iuD',$term,$m))
        return ['tooth',$m[1]];
    return null;
}

const ORDER_FDI_MATCH = "?=ANY(regexp_split_to_array(i.teeth,'[^0-9]+'))";

// A transferred order retains the link to its original archive even after
// rollback or reimport. Never join by number alone or infer the original
// year from the date of the transfer.
const ORDER_HISTORY_JOIN = 'FROM trial_work_transfers t JOIN trial_archive_orders a
    ON a.lab_id=t.lab_id AND a.batch_number=t.batch_number AND a.external_key=t.external_key';
const ORDER_HISTORY_FIELDS = "t.prior_case,a.legacy_number,left(t.plan#>>'{old,created}',4) AS legacy_year";

function restrictOrderTarget(array $target,array &$scope): string {
    [$kind,$term]=$target;
    $scope[]=$term;
    if ($kind==='tag') {
        $where=" AND o.case_code=? AND o.status<>'canceled' AND NOT EXISTS
            (SELECT 1 FROM orders duplicate WHERE duplicate.lab_id=o.lab_id AND duplicate.case_code=o.case_code AND duplicate.id<>o.id)";
        if ($target[2]===null) return $where;
        $scope[]=$target[2];
        return $where.' AND EXISTS (SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
            AND i.canceled_at IS NULL AND i.id::text=?)';
    }
    if ($kind==='place') {
        $scope[]=$term;
        return " AND o.status<>'canceled' AND EXISTS (SELECT 1 FROM order_items tagged
            WHERE tagged.lab_id=o.lab_id AND tagged.order_id=o.id AND tagged.canceled_at IS NULL AND ".PLACE_TAG_MATCH.')';
    }
    if ($kind==='number') return ' AND o.number::text=?';
    if ($kind==='legacy') return ' AND EXISTS (SELECT 1 '.ORDER_HISTORY_JOIN."
        WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND dental_fold(ltrim(a.legacy_number,'№ '))=dental_fold(?))";
    return ' AND EXISTS (SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
        AND i.canceled_at IS NULL AND '.ORDER_FDI_MATCH.')';
}

// Use a UTF-8 lowercase operation even on a C-locale restore. Fall back to the
// deterministic Cyrillic translation if the host has no C.utf8 collation.
function orderSearchFold(PDO $db): Closure {
    $unicode=$db->query("SELECT to_regcollation('pg_catalog.\"C.utf8\"') IS NOT NULL")->fetchColumn();
    return static fn(string $sql): string=>$unicode?"lower($sql COLLATE pg_catalog.\"C.utf8\")":"dental_fold($sql)";
}

// The picker accepts parts of the same person's name in any order. Keep
// text search consistent in both registers, including timers without tasks.
function orderPerformerSearch(Closure $fold,string $lab,string $term,array &$scope): string {
    $parts=preg_split('/\s+/u',trim($term),4,PREG_SPLIT_NO_EMPTY);
    if (!$parts) return 'false';
    $person=static function(string $column) use($fold,$parts): string {
        $words=[];
        foreach ($parts as $part) {
            $name=$fold($column);
            $needle=$fold('?::text');
            if (preg_match('/[её]/iu',$part)) {
                $name="replace($name,'ё','е')";
                $needle="replace($needle,'ё','е')";
            }
            $words[]="strpos($name,$needle)>0";
        }
        return implode(' AND ',$words);
    };
    // Build the matching sets once. Canceled orders keep finished work
    // only, exactly as in attachOrderTeam. Never combine different workers.
    array_push($scope,$lab,...$parts);
    array_push($scope,$lab,$lab,...$parts);
    return "(o.id IN (SELECT t.order_id FROM production_tasks t
        JOIN order_items line ON line.lab_id=t.lab_id AND line.order_id=t.order_id AND line.id=t.item_id
        WHERE t.lab_id=? AND line.canceled_at IS NULL AND NOT t.outsourced AND ".$person('t.assignee')."
            AND (t.finished_at IS NOT NULL OR t.order_id NOT IN (
                SELECT job.id FROM orders job WHERE job.lab_id=? AND job.status='canceled')))
        OR (o.status<>'canceled' AND o.id IN (
            SELECT t.order_id FROM operation_timers t JOIN users u ON u.lab_id=t.lab_id AND u.id=t.author_id
            WHERE t.lab_id=? AND t.ended_at IS NULL AND ".$person('u.name').')))';
}

// Apply the same predicates before the register count, queue classification,
// debt sum and pagination. Staff search must not become a name oracle for clinics.
function orderSearchFilter(PDO $db,string $lab,string $term,bool $staff,array &$scope): string {
    if ($term==='') return '';
    $target=orderSearchTarget($term);
    if ($target&&($staff||in_array($target[0],['number','tooth'],true))) return restrictOrderTarget($target,$scope);
    $fold=orderSearchFold($db);
    $matches=static fn(string $sql): string=>"strpos(".$fold($sql).",".$fold('?::text').")>0";
    // A short number like 12 must not match random digits embedded in a generated label.
    $case=preg_match('/^[0-9]{1,3}$/D',$term)?"CASE WHEN o.case_code !~ '^DL-[0-9A-F]{12}$' THEN o.case_code END":'o.case_code';
    $header=$matches("concat_ws(' ',o.number,o.title,$case,o.clinic_reference,o.doctor,c.name)");
    $scope[]=$term;
    $where=" AND ($header";
    if ($staff) $where.=' OR '.orderPerformerSearch($fold,$lab,$term,$scope);
    $where.=" OR EXISTS (
        SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL
            AND (".$matches('i.name');
    $scope[]=$term;
    if ($staff) {
        $where.=' OR '.$matches('i.sku');
        $scope[]=$term;
    }
    if (preg_match('/^[1-4][1-8]$/D',$term)) {
        $where.=' OR '.ORDER_FDI_MATCH;
        $scope[]=$term;
    }
    $where.='))';
    if ($staff) {
        $where.=" OR o.id IN (SELECT t.order_id ".ORDER_HISTORY_JOIN."
            WHERE t.lab_id=? AND ".$matches("concat_ws(' ',a.legacy_number,t.prior_case,t.external_key)").')';
        array_push($scope,$lab,$term);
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
    $history=query($db,'SELECT t.order_id,'.ORDER_HISTORY_FIELDS.' '.ORDER_HISTORY_JOIN."
        WHERE t.lab_id=? AND t.order_id IN ($in)",[$lab,...$ids])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $items=query($db,"WITH lines AS (
        SELECT i.order_id,i.id,i.name,i.teeth,i.shade,
            CASE WHEN i.id::text=? THEN 3 WHEN ".ORDER_FDI_MATCH." THEN 2 WHEN strpos(dental_fold(i.name),dental_fold(?))>0 THEN 1 ELSE 0 END AS relevance,
            CASE WHEN strpos(dental_fold(i.sku),dental_fold(?))>0 THEN i.sku END AS code,
            count(*) OVER (PARTITION BY i.order_id)-1 AS others,
            count(*) FILTER (WHERE EXISTS (SELECT 1 FROM order_handoff_items h
                WHERE h.lab_id=i.lab_id AND h.order_id=i.order_id AND h.item_id=i.id))
                OVER (PARTITION BY i.order_id) AS handed
        FROM order_items i WHERE i.lab_id=? AND i.order_id IN ($in) AND i.canceled_at IS NULL
    ) SELECT DISTINCT ON (order_id) order_id,name,teeth,shade,code,others,handed FROM lines
        ORDER BY order_id,relevance DESC,(code IS NOT NULL) DESC,id",
        [$target[2]??null,$tooth,$term,$term,$lab,...$ids])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        if (isset($items[$row['id']])) {
            $row['work']=$items[$row['id']];
            if (!$row['work']['handed']) unset($row['work']['handed']);
        }
        if (isset($history[$row['id']])) $row+=$history[$row['id']];
    }
}
