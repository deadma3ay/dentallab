<?php
declare(strict_types=1);
require_once __DIR__.'/sample-distribution.php';

// A box belongs to one order and can be needed by several of its units.
// An unassigned pickup may supply distinct boxes to several orders.
function sampleOptions(PDO $db,array $user,array $params,bool $office=false): array {
    [$lab,$clinic]=clinicScope($db,$user,$params['clinic']??null);
    $branch=selectClinicBranch($db,$lab,$clinic,$params['branch']??null);
    $request=isset($params['pickup'])?id($params['pickup']):null;
    $doctor=!empty($params['doctor_id'])?id($params['doctor_id']):null;
    $available=$office?OFFICE_AVAILABLE_PICKUP:'';
    return query($db,"SELECT s.id,s.request_id,s.number,s.state,s.contents,p.visit_date,p.window_from,p.window_to,p.status
        FROM logistics_requests p JOIN logistics_shipments s ON p.lab_id=s.lab_id AND p.id=s.request_id
        WHERE p.lab_id=? AND p.clinic_id=? AND p.branch_snapshot->>'id' IS NOT DISTINCT FROM ?::text
        AND p.kind='pickup' AND p.order_id IS NULL AND p.status<>'canceled' AND NOT p.local_intake
        AND (p.requested_doctor_id IS NULL OR p.requested_doctor_id=?)
        AND (?::uuid IS NULL OR p.id=?::uuid) AND s.state<>'unknown' $available
        AND NOT EXISTS(SELECT 1 FROM shipment_incidents e WHERE e.lab_id=s.lab_id AND e.shipment_id=s.id AND e.closed_at IS NULL)
        AND NOT EXISTS(SELECT 1 FROM sample_assignments a WHERE a.lab_id=s.lab_id AND a.shipment_id=s.id)
        ORDER BY p.status='completed',p.visit_date DESC,p.id,s.number LIMIT 200",
        [$lab,$clinic,$branch['id']??null,$doctor,$request,$request])->fetchAll();
}

function awaitingSampleOrders(PDO $db,array $user,array $params): array {
    $pickup=distributionPickup($db,$user,$params);
    $rows=sampleCandidates($db,$pickup,'',null,100);
    // Keep the original API response for existing clients.
    foreach ($rows as &$row) unset($row['items'],$row['version']);
    return $rows;
}

function linkPendingSamples(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    $scope=[$user['lab_id'],$order['id']];
    $plan=$data['samples']??null;
    requireValue(is_array($plan)&&in_array($plan['mode']??null,['existing','collect','here'],true),'Укажите, как получить образцы.');
    requireValue($order['handover_mode']&&in_array($order['status'],['accepted','production','quality'],true)
        &&!query($db,'SELECT 1 FROM sample_assignments WHERE lab_id=? AND order_id=? LIMIT 1',$scope)->fetchColumn(),
        'Наряд уже связан с местами или закрыт. Обновите список.',409);
    $kinds=query($db,'SELECT input_kind FROM order_items WHERE lab_id=? AND order_id=? ORDER BY id',$scope)->fetchAll(PDO::FETCH_COLUMN);
    requireValue((bool)array_intersect($kinds,['physical','both']),'Для наряда не нужны образцы.',409);
    configureJournalInputs($db,$user,$order['id'],$kinds,$plan);
    return ['id'=>$order['id']];
}

function journalOrderSource(array $inputs): string {
    if (array_intersect($inputs,['digital','both'])) return 'digital';
    return in_array('physical',$inputs,true)?'physical':'none';
}

function journalInputKinds(array $data,int $count,string $reason=''): array {
    $kinds=$data['input_kinds']??array_fill(0,$count,$data['source']??null);
    requireValue(is_array($kinds)&&array_is_list($kinds)&&count($kinds)===$count,'Укажите источник для каждого изделия.');
    foreach ($kinds as $kind) {
        if ($kind==='none') {
            requireValue($reason!=='','Шаблон не разрешает работу без исходника.');
            requireValue(($data['no_input_reason']??null)===$reason,'Проверьте основание работы без исходника в текущем шаблоне.',409);
        } else requireValue(in_array($kind,['physical','digital','both'],true),'Проверьте вид исходника.');
    }
    return $kinds;
}

function localIntake(PDO $db,array $user,array $order,array $plan): string {
    $lab=$user['lab_id'];
    $branch=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    $request=query($db,"INSERT INTO logistics_requests(lab_id,clinic_id,branch_snapshot,kind,address,contact,
        visit_date,window_from,window_to,comment,status,local_intake,strict_handoff)
        VALUES (?,?,?,'pickup',?,?,?,'00:00','23:59','Принято без курьера','completed',true,true) RETURNING id",
        [$lab,$order['clinic_id'],$order['branch_snapshot'],$branch['address']??'Лаборатория',
         text($plan,'received_from','Кто передал',140,true),journalToday()])->fetchColumn();
    createLogisticsShipments($db,$lab,$request,'pickup',$plan);
    query($db,"UPDATE logistics_shipments SET state='received' WHERE lab_id=? AND request_id=?",[$lab,$request]);
    query($db,"INSERT INTO logistics_shipment_events(lab_id,request_id,shipment_id,action,from_state,to_state,holder_name,author_id)
        SELECT lab_id,request_id,id,'accept','origin','received','Лаборатория',? FROM logistics_shipments
        WHERE lab_id=? AND request_id=?",[$user['id'],$lab,$request]);
    recordLogisticsEvent($db,$user,$request,'completed','Принято в лаборатории без курьера');
    return $request;
}

const OFFICE_AVAILABLE_PICKUP=" AND NOT p.local_intake AND p.status<>'failed' AND p.fitting_id IS NULL
    AND NOT EXISTS(SELECT 1 FROM dental_branch_visit_checks v WHERE v.lab_id=p.lab_id AND v.request_id=p.id)";

function linkSamplePackages(PDO $db,array $user,array $order,mixed $plan,bool $office=false): array {
    requireValue(is_array($plan),'Укажите, как получить образцы.');
    $mode=$plan['mode']??null;
    $lab=$user['lab_id'];
    $branch=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    if ($mode==='existing') {
        $ids=$plan['shipment_ids']??[];
        requireValue(is_array($ids)&&array_is_list($ids)&&count($ids)>0&&count($ids)<=20,'Выберите от одного до двадцати мест.');
        $ids=array_map('id',$ids);
        requireValue(count(array_unique($ids))===count($ids),'Место указано дважды.');
    } else {
        requireValue(in_array($mode,['here','collect'],true),'Выберите забор или приём в лаборатории.');
        $count=countValue($plan['shipment_count']??1,20);
        $contents=$plan['shipment_contents']??array_fill(0,$count,'Слепок или модель');
        if ($mode==='here') $request=localIntake($db,$user,$order,$plan);
        else {
            requireValue($office||!empty($branch['id']),'Для выезда выберите филиал.');
            $extra=[];
            if ($office) {
                [$visit]=visitWindow($plan);
                requireValue($visit<=$order['due_on'],'Забор назначен после срока сдачи. Проверьте даты.');
                $extra=['pickup_review'=>$plan['pickup_review']??null,'address'=>$plan['address']??''];
            }
            $request=logisticsWrite($db,$user,'logistics-new',[
                'kind'=>'pickup','clinic'=>$order['clinic_id'],'branch'=>$branch['id']??null,'contact'=>$plan['contact']??'',
                'visit_date'=>$plan['visit_date']??null,'window_from'=>$plan['window_from']??null,'window_to'=>$plan['window_to']??null,
                'shipment_count'=>$count,'shipment_contents'=>$contents,'comment'=>$plan['comment']??'']+$extra)['id'];
        }
        $ids=array_column(logisticsShipments($db,$lab,$request),'id');
    }
    $available=$office&&$mode==='existing'?OFFICE_AVAILABLE_PICKUP:'';
    foreach ($ids as $shipment) {
        $linked=query($db,"INSERT INTO sample_assignments(lab_id,order_id,request_id,shipment_id,linked_by)
            SELECT s.lab_id,?,s.request_id,s.id,? FROM logistics_shipments s
            JOIN logistics_requests p ON p.lab_id=s.lab_id AND p.id=s.request_id
            WHERE s.lab_id=? AND s.id=? AND s.state<>'unknown' AND p.kind='pickup' AND p.status<>'canceled'
            AND NOT EXISTS(SELECT 1 FROM shipment_incidents e WHERE e.lab_id=s.lab_id AND e.shipment_id=s.id AND e.closed_at IS NULL)
            AND p.order_id IS NULL AND p.clinic_id=? AND p.branch_snapshot->>'id' IS NOT DISTINCT FROM ?::text $available
            AND (p.requested_doctor_id IS NULL OR p.requested_doctor_id=?)
            ON CONFLICT DO NOTHING RETURNING shipment_id",
            [$order['id'],$user['id'],$lab,$shipment,$order['clinic_id'],$branch['id']??null,$order['doctor_id']])->fetchColumn();
        requireValue((bool)$linked,'Проверьте доступность места, клинику, филиал и врача в заявке.',409);
    }
    return $ids;
}

function attachSampleItem(PDO $db,string $lab,string $order,string $item,string $shipment): void {
    query($db,'INSERT INTO sample_items(lab_id,order_id,item_id,shipment_id) VALUES (?,?,?,?)',[$lab,$order,$item,$shipment]);
}

// Keep the ordinary order workflow separate from journal permissions. A direct
// pickup already attached to the whole order retains its original receipt flow.
function officePhysicalOrder(array $order): bool {
    return $order['source']==='physical'&&!$order['handover_mode']&&!$order['warranty'];
}

function officeSampleCard(PDO $db,array $order): ?array {
    if (!officePhysicalOrder($order)) return null;
    $scope=[$order['lab_id'],$order['id']];
    $samples=orderSamples($db,$order);
    if (!$samples&&(journalPilot($db,$order)||!in_array($order['status'],['new','waiting','accepted'],true)||
        query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=? AND kind='pickup' AND status<>'canceled'
            UNION ALL SELECT 1 FROM production_tasks WHERE lab_id=? AND order_id=? AND started_at IS NOT NULL
            UNION ALL SELECT 1 FROM operations WHERE lab_id=? AND order_id=? LIMIT 1",[...$scope,...$scope,...$scope])->fetchColumn())) return null;
    $items=query($db,"SELECT i.id::text AS id,i.name,i.teeth,i.canceled_at,'physical' AS input_kind,
        (SELECT string_agg(b.shipment_id::text,',') FROM sample_items b
            WHERE b.lab_id=i.lab_id AND b.order_id=i.order_id AND b.item_id=i.id AND b.replaced_at IS NULL) AS sample_ids
        FROM order_items i WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",$scope)->fetchAll();
    return ['office'=>true,'id'=>$order['id'],'clinic_id'=>$order['clinic_id'],'doctor_id'=>$order['doctor_id'],
        'branch_id'=>$order['branch']['id']??null,'items'=>$items,'samples'=>$samples,'unassigned_samples'=>!$samples,
        'version'=>hash('sha256',json_encode([$scope,$order['status'],$items],JSON_THROW_ON_ERROR)),
        'unaccepted'=>in_array($order['status'],['new','waiting'],true),
        'active'=>in_array($order['status'],['accepted','production','quality'],true)];
}

function officeLinkSamples(PDO $db,array $user,string $order,int $count,mixed $plan): void {
    requireValue(is_array($plan)&&in_array($plan['mode']??null,['here','existing','collect'],true)
        &&is_array($plan['positions']??null),'Укажите, где слепок и к каким изделиям он относится.');
    configureJournalInputs($db,$user,$order,array_fill(0,$count,'physical'),$plan,true);
}

function officeSampleAction(PDO $db,array $user,string $action,array $data): array {
    manageClinic($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(officePhysicalOrder($order),'Откройте наряд со слепком или моделью.',409);
    if ($action==='order-sample-link') {
        $card=officeSampleCard($db,$order);
        requireValue($card&&$card['unassigned_samples']&&($data['version']??null)===$card['version'],
            'Наряд или забор изменился. Обновите карточку и проверьте слепки.',409);
        officeLinkSamples($db,$user,$order['id'],count($card['items']),$data['samples']??null);
        return ['id'=>$order['id']];
    }
    return sampleAction($db,$user,str_replace('order-sample-','journal-sample-',$action),$data,true);
}

function officeAppendSamples(PDO $db,array $user,array $order,array $data): array {
    if (!officePhysicalOrder($order)) return [];
    $samples=orderSamples($db,$order);
    if (!$samples) return [];
    manageClinic($user);
    $ids=$data['sample_ids']??null;
    requireValue(is_array($ids)&&array_is_list($ids)&&$ids&&count($ids)<=20,'Выберите слепки для новых работ.');
    $ids=array_map('id',$ids);
    requireValue(count(array_unique($ids))===count($ids)&&!array_diff($ids,array_column($samples,'id')),
        'Состав слепков изменился. Обновите карточку.',409);
    return $ids;
}

function attachAddedSamples(PDO $db,string $lab,string $order,string $item,array $places): void {
    if (!$places) return;
    query($db,"UPDATE order_items SET input_kind='physical' WHERE lab_id=? AND order_id=? AND id=?",[$lab,$order,$item]);
    foreach ($places as $place) attachSampleItem($db,$lab,$order,$item,$place);
}

function configureJournalInputs(PDO $db,array $user,string $orderId,array $kinds,mixed $plan,bool $office=false): void {
    $scope=[$user['lab_id'],$orderId];
    $rows=query($db,'SELECT i.id::text AS id,i.canceled_at FROM order_items i WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id',$scope)->fetchAll();
    $items=array_column($rows,'id');
    requireValue(count($items)===count($kinds),'Состав наряда изменился.',409);
    $physical=in_array('physical',$kinds,true)||in_array('both',$kinds,true);
    $pending=$physical&&($plan['mode']??null)==='pending';
    if ($pending) requireValue(count($plan)===1,'При отложенной привязке не указывайте места.');
    $places=$physical&&!$pending?linkSamplePackages($db,$user,visibleOrder($db,$user,$orderId),$plan,$office):[];
    $map=$plan['positions']??null;
    if (($plan['mode']??null)==='existing'&&count($places)>1&&count(array_intersect($kinds,['physical','both']))>1)
        requireValue($map!==null,'Распределите выбранные места по изделиям.');
    if ($map!==null) requireValue(is_array($map)&&array_is_list($map)&&count($map)===count($items),'Проверьте распределение мест.');
    $used=[];
    foreach ($items as $index=>$item) {
        if ($rows[$index]['canceled_at']!==null) {
            requireValue(!isset($map[$index])||$map[$index]===[],'К отменённому изделию нельзя привязать образцы.');
            continue;
        }
        $kind=$kinds[$index];
        if ($kind==='none') {
            // Delayed assignment on a mixed order preserves the original authorization.
            $saved=query($db,"UPDATE order_items i SET input_kind='none',
                no_input_reason=CASE WHEN i.input_kind='none' THEN i.no_input_reason ELSE c.no_input_reason END
                FROM catalog_items c WHERE i.lab_id=? AND i.order_id=? AND i.id=?
                AND c.lab_id=i.lab_id AND c.id=i.catalog_item_id
                AND (i.input_kind='none' OR (i.input_kind IS NULL AND c.active AND c.no_input_reason<>'')) RETURNING i.id",
                [...$scope,$item])->fetchColumn();
            requireValue((bool)$saved,'Шаблон больше не разрешает работу без исходника.',409);
            requireValue(!isset($map[$index])||$map[$index]===[],'К работе без исходника нельзя привязать образцы.');
            continue;
        }
        query($db,'UPDATE order_items SET input_kind=? WHERE lab_id=? AND order_id=? AND id=?',[$kind,...$scope,$item]);
        if ($kind==='digital'||$pending) {
            requireValue(!isset($map[$index])||$map[$index]===[],'Проверьте образцы у цифровой работы.');
            continue;
        }
        $indices=$map===null?array_keys($places):$map[$index];
        requireValue(is_array($indices)&&array_is_list($indices)&&$indices!==[]&&count($indices)<=count($places),
            'Укажите нужные места для каждого изделия.');
        $seen=[];
        foreach ($indices as $i) {
            requireValue(is_int($i)&&isset($places[$i])&&!isset($seen[$i]),'Проверьте номера мест у изделия.');
            $used[$i]=$seen[$i]=true;
            attachSampleItem($db,$scope[0],$orderId,$item,$places[$i]);
        }
    }
    requireValue(count($used)===count($places),'Каждое выбранное место должно быть связано хотя бы с одним изделием.');
}

function orderSamples(PDO $db,array $order): array {
    return query($db,"SELECT a.shipment_id AS id,a.request_id,s.number,s.contents,s.state,s.holder_name,
        EXISTS(SELECT 1 FROM shipment_incidents i WHERE i.lab_id=s.lab_id AND i.request_id=s.request_id
            AND i.shipment_id=s.id AND i.closed_at IS NULL) AS incident,
        p.status,p.visit_date,p.window_from,p.window_to,p.courier,p.local_intake,p.address,p.contact,
        v.decision,v.reason,v.checked_at,a.withdrawn_at,dental_sample_canceled(a.lab_id,a.order_id,s.id) AS only_canceled,
        x.received_at,b.replaced,ret.request_id AS return_request,ret.state AS return_state
        FROM sample_assignments a JOIN logistics_shipments s ON s.id=a.shipment_id AND s.lab_id=a.lab_id
        JOIN logistics_requests p ON p.id=a.request_id AND p.lab_id=a.lab_id
        LEFT JOIN sample_reviews v ON v.lab_id=a.lab_id AND v.shipment_id=a.shipment_id
        LEFT JOIN LATERAL (SELECT max(created_at) AS received_at FROM logistics_shipment_events
            WHERE lab_id=a.lab_id AND shipment_id=a.shipment_id AND action='accept') x ON true
        LEFT JOIN LATERAL (SELECT bool_and(replaced_at IS NOT NULL) AS replaced FROM sample_items
            WHERE lab_id=a.lab_id AND order_id=a.order_id AND shipment_id=a.shipment_id) b ON true
        LEFT JOIN LATERAL (SELECT rs.request_id,rs.state FROM logistics_shipments rs
            JOIN logistics_requests r ON r.lab_id=rs.lab_id AND r.id=rs.request_id
            WHERE rs.lab_id=a.lab_id AND rs.return_sample_id=a.shipment_id AND r.status<>'canceled' LIMIT 1) ret ON true
        WHERE a.lab_id=? AND a.order_id=? ORDER BY a.linked_at,a.request_id,s.number",[$order['lab_id'],$order['id']])->fetchAll();
}

function sampleAction(PDO $db,array $user,string $action,array $data,bool $office=false): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    $lab=$user['lab_id'];
    $shipment=id($data['shipment_id']??null);
    $sample=array_column(orderSamples($db,$order),null,'id')[$shipment]??null;
    requireValue($sample&&!$sample['withdrawn_at']&&!$sample['replaced'],'Место не найдено в составе этого наряда.',409);
    $request=logisticsRecord($db,$user,$sample['request_id']);
    if ($action==='journal-sample-accept') {
        requireValue($sample['state']==='courier','Место уже принято или ещё не передано курьеру.',409);
        advanceLogistics($db,$user,$request,'completed','',[$shipment]);
        return ['id'=>$order['id'],'shipment_id'=>$shipment];
    }
    $missed=$sample['state']==='origin'&&$sample['status']==='canceled';
    requireValue(in_array($order['status'],['accepted','production','quality'],true)&&($sample['state']==='received'||$missed),
        'Сначала примите место в лаборатории.',409);
    if ($action==='journal-sample-replace') {
        requireValue($missed||$sample['decision']==='rejected','Образец не требует замены.',409);
        $replacement=linkSamplePackages($db,$user,$order,$data['samples']??null,$office);
        $items=query($db,'UPDATE sample_items SET replaced_at=now() WHERE lab_id=? AND order_id=?
            AND shipment_id=? AND replaced_at IS NULL RETURNING item_id',[$lab,$order['id'],$shipment])->fetchAll(PDO::FETCH_COLUMN);
        requireValue($items!==[],'Образец уже заменён.',409);
        foreach ($items as $item) foreach ($replacement as $place)
            query($db,'INSERT INTO sample_items(lab_id,order_id,item_id,shipment_id) VALUES (?,?,?,?)',[$lab,$order['id'],$item,$place]);
        return ['id'=>$order['id'],'shipment_ids'=>$replacement];
    }
    $decision=$data['decision']??null;
    requireValue(in_array($decision,['approved','rejected'],true)&&($data['checked']??false)===true,
        'Подтвердите проверку состава и пригодности.');
    $reason=text($data,'reason','Причина',350,$decision==='rejected');
    requireValue(!$missed&&!$sample['decision'],'Место отменено или уже проверено.',409);
    query($db,'INSERT INTO sample_reviews(lab_id,shipment_id,decision,reason,checked_by) VALUES (?,?,?,?,?)',
        [$lab,$shipment,$decision,$reason,$user['id']]);
    return ['id'=>$order['id'],'shipment_id'=>$shipment,'decision'=>$decision];
}

function withdrawUncollectedSamples(PDO $db,array $user,string $order): void {
    $lab=$user['lab_id'];
    $affected=query($db,"UPDATE sample_assignments a SET withdrawn_at=now() FROM logistics_shipments s
        WHERE a.lab_id=? AND a.order_id=? AND a.withdrawn_at IS NULL AND s.lab_id=a.lab_id
        AND s.id=a.shipment_id AND s.state='origin' RETURNING a.request_id",[$lab,$order])->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_unique($affected) as $request) {
        $states=array_column(logisticsShipments($db,$lab,$request),'state');
        if (array_intersect($states,['origin','unknown'])) continue;
        $status=!$states?'canceled':(in_array('courier',$states,true)?'picked_up':'completed');
        $updated=query($db,"UPDATE logistics_requests SET status=? WHERE lab_id=? AND id=?
            AND status NOT IN ('canceled','completed') AND status<>? RETURNING id",[$status,$lab,$request,$status])->fetchColumn();
        if ($updated) recordLogisticsEvent($db,$user,$request,$status,'Отменён забор оставшихся мест наряда');
    }
}

function pendingSampleReturns(PDO $db,array $order): array {
    return array_values(array_filter(orderSamples($db,$order),fn($s)=>
        ($order['status']==='canceled'||$s['only_canceled'])&&$s['state']==='received'&&!$s['return_request']&&!$s['withdrawn_at']));
}
