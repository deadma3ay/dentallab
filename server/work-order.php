<?php
declare(strict_types=1);

const WORK_ORDER_STATUSES=['accepted','modeling','production','quality','ready','transferred','delivered','closed'];

function workOrderPreview(PDO $db,array $order): array {
    requireValue(in_array($order['status'],WORK_ORDER_STATUSES,true),'Заказ-наряд доступен после приёмки заказа.',409);
    $scope=[$order['lab_id'],$order['id']];
    $branch=$order['branch_snapshot']?json_decode($order['branch_snapshot'],true,8,JSON_THROW_ON_ERROR):[];
    $operations=$order['planned_production']
        ? query($db,'SELECT t.name,i.name AS item_name,i.teeth,CASE WHEN NOT t.outsourced THEN t.planned_minutes END AS planned_minutes,t.actual_minutes,
                CASE WHEN t.outsourced THEN \'Подрядчик\' ELSE t.assignee END AS assignee
            FROM production_tasks t JOIN order_items i ON i.id=t.item_id
            WHERE t.lab_id=? AND t.order_id=? AND i.canceled_at IS NULL ORDER BY t.item_id,t.position',$scope)->fetchAll()
        : query($db,'SELECT name,minutes AS actual_minutes FROM operations WHERE lab_id=? AND order_id=? ORDER BY id',$scope)->fetchAll();
    $snapshot=[
        'order_number'=>$order['number'],'title'=>$order['title'],'doctor'=>$order['doctor'],'branch'=>$branch['name']??'',
        'case_code'=>$order['case_code'],'clinic_reference'=>$order['clinic_reference']??'',
        'due_on'=>$order['due_on'],'source'=>$order['source'],'priority'=>$order['priority'],
        'seller'=>query($db,'SELECT name,legal_name,inn FROM labs WHERE id=?',[$scope[0]])->fetch(),
        'client'=>query($db,'SELECT name,legal_name,inn FROM clinics WHERE lab_id=? AND id=?',[$scope[0],$order['clinic_id']])->fetch(),
        'items'=>query($db,'SELECT name,sku,quantity,unit,teeth,material,shade,technical_note,work_content,no_input_reason,input_kind,implant_system FROM order_items
            WHERE lab_id=? AND order_id=? AND canceled_at IS NULL ORDER BY id',$scope)->fetchAll(),
        'operations'=>$operations,
    ];
    foreach ($snapshot['items'] as $index=>$line)
        if ($line['no_input_reason']==='') unset($snapshot['items'][$index]['no_input_reason']);
    $lead=query($db,'SELECT lead_name,revision FROM dental_order_leads WHERE lab_id=? AND order_id=?',$scope)->fetch();
    if ($lead) {
        $snapshot['lead_revision']=$lead['revision'];
        $snapshot['lead_name']=$lead['lead_name'];
    }
    if ($order['handover_mode']&&preg_match('/^DL-[A-F0-9]{12}$/D',$order['case_code'])) {
        $schedule=query($db,"SELECT f.visit_date AS day,left(f.window_from::text,5)||'–'||left(f.window_to::text,5) AS slot,
            CASE f.mode WHEN 'digital' THEN 'Цифровая' WHEN 'delivery' THEN 'Курьер' ELSE 'Самовывоз' END AS handoff,
            string_agg(concat_ws(' · ',i.name,NULLIF(i.teeth,''),t.name),', ' ORDER BY i.id) AS contents,
            CASE f.status WHEN 'planned' THEN 'Запланирована' WHEN 'packed' THEN 'Упаковано'
                WHEN 'doctor' THEN 'У врача' WHEN 'returning' THEN 'Ждём возврата'
                WHEN 'completed' THEN CASE f.decision WHEN 'adjust' THEN 'Корректировка' ELSE 'Подходит' END END AS result
            FROM order_fittings f JOIN fitting_items a ON a.lab_id=f.lab_id AND a.fitting_id=f.id
            JOIN order_items i ON i.id=a.item_id JOIN production_tasks t ON t.id=a.checkpoint
            WHERE f.lab_id=? AND f.order_id=? AND f.status<>'canceled'
            GROUP BY f.id ORDER BY f.visit_date,f.window_from,f.id",$scope)->fetchAll();
        if ($schedule) $snapshot['fittings']=$schedule;
        $kinds=array_unique(array_filter(array_column($snapshot['items'],'input_kind')));
        if ($kinds) {
            $required=array_diff($kinds,['none']);
            $snapshot['source']=count($required)>1||in_array('both',$required,true)?'mixed':($required?reset($required):'none');
        }
    }
    if (productionCodeOrder($db,$order['lab_id'],$order['case_code'])===$order['id'])
        $snapshot['tag']=$order['case_code'];
    $snapshot=workOrderWithArches($snapshot);
    return ['snapshot'=>$snapshot,'total'=>0,'preview_hash'=>documentVersion($snapshot,0)];
}

function workOrderWithArches(array $snapshot): array {
    $teeth=array_unique(preg_split('/[^0-9]+/',implode(' ',array_column($snapshot['items'],'teeth')),-1,PREG_SPLIT_NO_EMPTY));
    if ($teeth) $snapshot['arches']=array_map(static fn(array $arch): array=>array_map(
        static fn(int $tooth): array=>['tooth'=>$tooth,'selected'=>in_array((string)$tooth,$teeth,true)],$arch),
        [[...range(18,11),...range(21,28)],[...range(48,41),...range(31,38)]]);
    return $snapshot;
}

// Working copies use the current items and the last issued note. Reprinting
// must not issue a revision or change the hash of a document preview.
function workOrderWorkingCopy(PDO $db,array $order): array {
    $snapshot=workOrderPreview($db,$order)['snapshot'];
    $issued=query($db,"SELECT number,revision,snapshot FROM dental_current_documents
        WHERE lab_id=? AND order_id=? AND kind='work_order'",[$order['lab_id'],$order['id']])->fetch();
    if ($issued) {
        $saved=json_decode($issued['snapshot'],true,32,JSON_THROW_ON_ERROR);
        $snapshot['instructions']=$saved['instructions']??'';
    }
    return ['paper'=>$snapshot,'issued'=>$issued?['number'=>$issued['number'],'revision'=>$issued['revision']]:null];
}

function confirmedWorkOrder(PDO $db,array $order,array $data): array {
    $preview=workOrderPreview($db,$order);
    requireValue(hash_equals($preview['preview_hash'],text($data,'preview_hash','Версия предпросмотра',64,true)),
        'Данные заказа изменились. Обновите предпросмотр.',409);
    return $preview['snapshot']+['instructions'=>text($data,'instructions','Примечание к заказу-наряду',1200)];
}

function issueWorkOrder(PDO $db,array $order,array $data): array {
    $existing=query($db,"SELECT id FROM documents WHERE lab_id=? AND order_id=? AND kind='work_order'",
        [$order['lab_id'],$order['id']])->fetchColumn();
    if (!$existing) {
        $snapshot=confirmedWorkOrder($db,$order,$data);
        $existing=insertIssuedDocument($db,$order['lab_id'],$order['id'],'work_order',$snapshot,0,null);
    }
    return ['id'=>$existing,'documents'=>['work_order'=>$existing]];
}

function documentBillingAnchor(PDO $db,string $lab,string $order): string {
    return query($db,'SELECT anchor_order_id FROM dental_current_coverage WHERE lab_id=? AND order_id=?',[$lab,$order])->fetchColumn()?:$order;
}

function relatedDocuments(PDO $db,array $doc,?string $doctor=null): array {
    $lab=$doc['lab_id'];
    if (!empty($doc['cancelled_at'])) {
        $args=[$lab,$doc['order_id'],$doc['id']];
        if ($doctor) $args[]=$doctor;
        return query($db,"SELECT d.id,d.kind,d.number,d.created_at,d.issued_on,d.total FROM dental_current_documents d
            WHERE d.lab_id=? AND (d.order_id=? OR EXISTS (SELECT 1 FROM period_invoice_orders b
                WHERE b.lab_id=d.lab_id AND b.order_id=d.order_id AND b.retired_by=?))".
            ($doctor?' AND '.doctorDocumentVisibility():'').' ORDER BY d.number',$args)->fetchAll();
    }
    $anchor=documentBillingAnchor($db,$lab,$doc['order_id']);
    $scope=[$lab,$doc['id'],$doc['order_id'],$anchor];
    $extra='';
    if ($doc['kind']==='invoice') {
        $extra="OR EXISTS(SELECT 1 FROM dental_current_coverage p
            WHERE p.lab_id=d.lab_id AND p.order_id=d.order_id AND p.anchor_order_id=?)";
        $scope[]=$anchor;
    } elseif ($doc['kind']!=='work_order'&&$doc['handoff_id']===null) {
        $extra="OR (d.kind='work_order' AND EXISTS(SELECT 1 FROM dental_current_coverage p
            WHERE p.lab_id=d.lab_id AND p.order_id=d.order_id AND p.anchor_order_id=?))";
        $scope[]=$anchor;
    }
    if ($doctor) $scope[]=$doctor;
    return query($db,"SELECT d.id,d.kind,d.number,d.created_at,d.issued_on,d.total FROM dental_current_documents d
        WHERE d.lab_id=? AND d.id<>? AND (d.order_id=? OR (d.order_id=? AND d.snapshot->>'period' IS NOT NULL) $extra)".
        ($doctor?' AND '.doctorDocumentVisibility():'').' ORDER BY d.kind DESC,d.number',$scope)->fetchAll();
}
