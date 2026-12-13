<?php
declare(strict_types=1);

// An unassigned pickup may include several cases. The package is indivisible,
// but several units in the same order may depend on the same package.
function distributionPickup(PDO $db,array $user,array $params): array {
    $request=logisticsRecord($db,$user,id($params['pickup']??null));
    requireValue($request['kind']==='pickup'&&!$request['order_id']&&!$request['local_intake']
        &&$request['status']!=='canceled','Заявка недоступна для привязки.',409);
    return $request;
}

function sampleCandidates(PDO $db,array $pickup,string $search='',?array $only=null,int $limit=51): array {
    $params=[$pickup['lab_id'],$pickup['clinic_id'],$pickup['branch']['id']??null,
        $pickup['requested_doctor_id'],$pickup['requested_doctor_id']];
    $filter='';
    if ($only!==null) {
        $filter=' AND o.id=ANY(?::uuid[])';
        $params[]='{'.implode(',',$only).'}';
    } elseif (preg_match('/^№\s*([0-9]+)$/uD',$search,$match)) {
        $filter=' AND o.number::text=?';
        $params[]=$match[1];
    } elseif ($search!=='') {
        $filter=" AND (o.number::text=? OR strpos(dental_fold(o.case_code),dental_fold(?))>0
            OR strpos(dental_fold(o.doctor),dental_fold(?))>0)";
        array_push($params,$search,$search,$search);
    }
    $rows=query($db,"SELECT o.id,o.number,o.doctor,o.doctor_id,o.title,o.case_code,o.due_on,
        (SELECT jsonb_agg(jsonb_build_object('id',i.id::text,'name',i.name,'teeth',i.teeth,
                    'input_kind',i.input_kind,'sku',i.sku) ORDER BY i.id)
            FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
            AND i.input_kind IN ('physical','both') AND i.canceled_at IS NULL) AS items
        FROM orders o WHERE o.lab_id=? AND o.clinic_id=? AND o.branch_snapshot->>'id' IS NOT DISTINCT FROM ?::text
        AND (?::uuid IS NULL OR o.doctor_id=?::uuid) AND o.handover_mode IS NOT NULL
        AND o.status IN ('accepted','production','quality') $filter
        AND EXISTS(SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
            AND i.input_kind IN ('physical','both') AND i.canceled_at IS NULL)
        AND NOT EXISTS(SELECT 1 FROM sample_assignments a WHERE a.lab_id=o.lab_id AND a.order_id=o.id)
        ORDER BY o.due_on,o.number LIMIT $limit",$params)->fetchAll();
    foreach ($rows as &$row) {
        $row['items']=json_decode($row['items'],true,8,JSON_THROW_ON_ERROR);
        $row['version']=hash('sha256',json_encode([$pickup['id'],$row],JSON_THROW_ON_ERROR));
        unset($row['doctor_id']);
    }
    return $rows;
}

function distributionPlaces(PDO $db,array $user,array $pickup): array {
    requireValue(!$pickup['branch_check'],'Сначала проверьте изменение филиала в заявке.',409);
    $places=query($db,"SELECT s.id,s.number,s.contents,s.state,s.custody_revision FROM logistics_shipments s
        WHERE s.lab_id=? AND s.request_id=? AND s.state<>'unknown'
        AND NOT EXISTS(SELECT 1 FROM shipment_incidents e WHERE e.lab_id=s.lab_id AND e.shipment_id=s.id AND e.closed_at IS NULL)
        AND NOT EXISTS(SELECT 1 FROM sample_assignments a WHERE a.lab_id=s.lab_id AND a.shipment_id=s.id)
        ORDER BY s.number",[$pickup['lab_id'],$pickup['id']])->fetchAll();
    $version=hash('sha256',json_encode([$user['id'],$pickup['lab_id'],$pickup['clinic_id'],$pickup['id'],
        $pickup['branch'],$pickup['requested_doctor_id'],$pickup['status'],$pickup['visit_date'],$places],JSON_THROW_ON_ERROR));
    return ['version'=>$version,'places'=>$places];
}

function sampleDistribution(PDO $db,array $user,array $params): array {
    $pickup=distributionPickup($db,$user,$params);
    $overview=distributionPlaces($db,$user,$pickup);
    $rows=$overview['places']?sampleCandidates($db,$pickup,text($params,'q','Номер, код или врач',100)):[];
    return $overview+['orders'=>array_slice($rows,0,50),'more'=>count($rows)>50];
}

// workspace.php holds the lab lock for the entire command, including the
// version checks. Never derive case identity from an address, name or tooth.
function distributeSamples(PDO $db,array $user,array $data): array {
    $pickup=distributionPickup($db,$user,$data);
    $overview=distributionPlaces($db,$user,$pickup);
    requireValue($overview['version']===($data['version']??null),
        'Состав или состояние заявки изменились. Обновите список мест.',409);
    $links=$data['links']??null;
    requireValue(is_array($links)&&array_is_list($links)&&$links&&count($links)<=20,'Выберите от одного до двадцати мест.');
    $places=array_column($overview['places'],null,'id');
    $groups=[];
    foreach ($links as $link) {
        $box=id($link['shipment_id']??null);
        $order=id($link['order_id']??null);
        requireValue(isset($places[$box]),'Место недоступно в этой заявке или выбрано дважды.',409);
        unset($places[$box]);
        $groups[$order][]=$link;
    }
    $orders=array_column(sampleCandidates($db,$pickup,'',array_keys($groups)),null,'id');
    $saved=[];
    foreach ($groups as $orderId=>$group) {
        $order=$orders[$orderId]??null;
        requireValue($order!==null,'Наряд уже связан, закрыт или не подходит к этой заявке. Обновите список.',409);
        $required=array_column($order['items'],'id');
        $covered=[];
        foreach ($group as $link) {
            requireValue(($link['order_version']??null)===$order['version'],
                'Состав наряда изменился. Обновите список изделий.',409);
            $items=$link['item_ids']??null;
            requireValue(is_array($items)&&array_is_list($items)&&$items&&count($items)<=count($required),
                'Проверьте состав каждого места.');
            $seen=[];
            foreach ($items as $item) {
                requireValue(in_array($item,$required,true)&&!isset($seen[$item]),
                    'Выберите без повторов изделия этого наряда, которым нужны образцы.');
                $seen[$item]=$covered[$item]=true;
            }
        }
        requireValue(count($covered)===count($required),'Укажите образцы для всех зависимых изделий наряда № '.$order['number'].'.');
        $ids=linkSamplePackages($db,$user,visibleOrder($db,$user,$orderId),
            ['mode'=>'existing','shipment_ids'=>array_column($group,'shipment_id')]);
        foreach ($group as $link) foreach ($link['item_ids'] as $item)
            attachSampleItem($db,$pickup['lab_id'],$orderId,$item,$link['shipment_id']);
        $saved[]=['id'=>$orderId,'number'=>$order['number'],'shipment_ids'=>$ids];
    }
    return ['pickup'=>$pickup['id'],'orders'=>$saved,'remaining'=>count($places)];
}
