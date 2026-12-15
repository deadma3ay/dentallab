<?php
declare(strict_types=1);

// The same scope protects the list, item details, source downloads and both decisions.
const INSPECTABLE_ITEM = <<<'SQL'
    o.planned_production AND o.status IN ('production','quality')
      AND o.production_paused_at IS NULL AND i.quality_checked_at IS NULL AND i.canceled_at IS NULL
      AND EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.item_id=i.id)
      AND NOT EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.item_id=i.id AND t.finished_at IS NULL)
      AND NOT EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=o.lab_id AND f.order_id=o.id AND f.item_id=i.id)
      AND NOT EXISTS(SELECT 1 FROM delivery_items d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.item_id=i.id AND d.released_at IS NULL)
      AND NOT EXISTS(SELECT 1 FROM order_handoff_items h WHERE h.lab_id=o.lab_id AND h.order_id=o.id AND h.item_id=i.id)
      AND (o.source<>'digital' OR i.input_kind IN ('physical','none') OR dental_item_source_ready(o.lab_id,o.id,i.id,o.digital_source_ref))
      AND (i.input_kind IS NULL OR i.input_kind NOT IN ('physical','both') OR dental_samples_ready(o.lab_id,o.id,i.id))
SQL;
const PENDING_INSPECTION = ' FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
    WHERE o.lab_id=? AND '.INSPECTABLE_ITEM;

function inspectionId(mixed $value): string {
    requireValue((is_string($value)||is_int($value))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$value)===1,
        'Выберите одно изделие из очереди.');
    return (string)$value;
}

function qualityQueue(PDO $db,array $user,array $params): array {
    requireValue($user['role']==='controller','Нет доступа к очереди контроля.',403);
    $lab=$user['lab_id'];
    $select='SELECT i.id::text AS id,i.name,i.teeth,i.shade,i.material,i.quantity,i.unit,
        o.id AS order_id,o.number,o.due_on,o.priority,o.case_code, jsonb_array_length(i.quality_checks) AS check_count,
        EXISTS(SELECT 1 FROM production_tasks r WHERE r.lab_id=o.lab_id AND r.order_id=o.id AND r.item_id=i.id AND r.rework_of IS NOT NULL) AS repeat ';
    if (isset($params['item'])) {
        $item=query($db,$select.',o.status,o.handover_mode,i.quality_checked_at,i.canceled_at '.PENDING_INSPECTION.
            ' AND i.id::text=?',[$lab,inspectionId($params['item'])])->fetch();
        requireValue((bool)$item,'Изделие больше не ожидает проверки. Обновите очередь.',404);
        $items=[$item];
        attachQualityReviews($db,[$lab,$item['order_id']],$items);
        requireValue(!empty($items[0]['review_steps']),'Состав работы изменился. Обновите очередь.',409);
        return $items[0];
    }
    $search=text($params,'q','Номер наряда или изделие',100);
    $where=PENDING_INSPECTION;
    $args=[$lab];
    if ($search!=='') {
        $where.=" AND (o.number::text=? OR strpos(lower(concat_ws(' ',o.case_code,i.name,i.teeth)),lower(?))>0)";
        array_push($args,trim(ltrim($search,'№ ')),$search);
    }
    $page=filter_var($params['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
    requireValue($page!==false,'Проверьте номер страницы.');
    $total=(int)query($db,'SELECT count(*) '.$where,$args)->fetchColumn();
    $size=20;
    $page=min($page,max(1,(int)ceil($total/$size)));
    $rows=query($db,$select.$where." ORDER BY (o.priority='urgent') DESC,o.due_on,o.number,i.id LIMIT $size OFFSET ".(($page-1)*$size),
        $args)->fetchAll();
    return ['rows'=>$rows,'total'=>$total,'page'=>$page,'size'=>$size];
}

function checkControllerDecision(PDO $db,array $user,string $action,array $data): void {
    requireValue(in_array($action,['production-quality','production-rework'],true),'Доступен только контроль изделий.',403);
    $item=inspectionId($data['item_id']??null);
    requireValue((bool)query($db,'SELECT 1 '.PENDING_INSPECTION.' AND o.id=? AND i.id::text=?',
        [$user['lab_id'],id($data['order_id']??null),$item])->fetchColumn(),
        'Изделие больше не ожидает проверки. Обновите очередь.',409);
    $version=$action==='production-quality'?($data['review_versions'][$item]??null):($data['review_version']??null);
    requireValue(is_string($version)&&$version!=='','Заново откройте изделие и сверьте исходники.',409);
}

function requireControllerSource(PDO $db,array $user,array $version): void {
    requireValue($version['decision']==='approved'&&(bool)query($db,"SELECT 1 ".PENDING_INSPECTION."
        AND o.id=? AND COALESCE(i.input_kind,o.source) IN ('digital','both') AND EXISTS(SELECT 1 FROM dental_item_cad_versions(o.lab_id,o.id,i.id) v WHERE v.id=?) LIMIT 1",
        [$user['lab_id'],$version['order_id'],$version['id']])->fetchColumn(),'Файл не найден.',404);
}
