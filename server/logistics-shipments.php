<?php
declare(strict_types=1);
require_once __DIR__.'/shipment-incidents.php';
require_once __DIR__.'/route-load.php';

function createLogisticsShipments(PDO $db,string $lab,string $request,string $kind,array $data): void {
    $count=countValue($data['shipment_count']??1,20);
    $contents=$data['shipment_contents']??array_fill(0,$count,'');
    requireValue(is_array($contents)&&array_is_list($contents)&&count($contents)===$count,'Проверьте количество и состав отправлений.');
    $fallback=match($kind) {'pickup'=>'Слепок или модель','return'=>'Образцы',default=>'Изделия'};
    foreach($contents as $index=>$description)
        query($db,"INSERT INTO logistics_shipments(lab_id,request_id,number,contents,state) VALUES (?,?,?,?,'origin')",
            [$lab,$request,$index+1,text(['contents'=>$description],'contents','Состав отправления',240)?:$fallback]);
}

function logisticsShipments(PDO $db,string $lab,string $request): array {
    return query($db,'SELECT id,number,contents,state,holder_id,holder_name,return_sample_id,custody_revision,
        (SELECT kind FROM shipment_incidents i WHERE i.lab_id=s.lab_id AND i.request_id=s.request_id
            AND i.shipment_id=s.id AND i.closed_at IS NULL) AS incident FROM logistics_shipments s
        WHERE lab_id=? AND request_id=? AND NOT EXISTS(SELECT 1 FROM sample_assignments a
            WHERE a.lab_id=s.lab_id AND a.shipment_id=s.id AND a.withdrawn_at IS NOT NULL)
        ORDER BY number',[$lab,$request])->fetchAll();
}

function moveLogisticsShipments(PDO $db,array $user,array $visit,string $action,mixed $selected=null): bool {
    $lab=$user['lab_id'];
    $request=$visit['id'];
    $all=logisticsShipments($db,$lab,$request);
    $origin=['origin','unknown'];
    [$from,$to]=match($action) {
        'collect','dispatch'=>[$origin,'courier'],
        'return_to_lab'=>[['courier'],'origin'],
        default=>[['courier'],'received'],
    };
    $eligible=array_values(array_filter($all,static fn(array $item): bool=>in_array($item['state'],$from,true)
        &&($action!=='deliver'||$user['role']!=='courier'||$item['holder_id']===$user['id'])));
    if ($selected===null) {
        requireValue(count($eligible)<=1||$action==='dispatch','Отметьте фактически переданные отправления.');
        $move=$eligible;
    } else {
        requireValue(is_array($selected)&&array_is_list($selected)&&count($selected)>0&&count($selected)<=20,'Выберите отправления.');
        $ids=array_map('id',$selected);
        $available=array_column($eligible,null,'id');
        requireValue(count($ids)===count(array_unique($ids))&&!array_diff($ids,array_keys($available)),
            'Некоторые отправления уже переданы или относятся к другой заявке.',409);
        $move=array_map(static fn(string $id): array=>$available[$id],$ids);
    }
    requireValue($move!==[]||$action==='dispatch','Нет отправлений для этого действия.',409);
    $holder=$to==='courier'?($visit['courier_id']??null):null;
    if ($holder&&$move) checkCourierSpace(courierLoad($db,$lab,$holder,$visit['visit_date']),count($move));
    $holderName=$to==='courier'?$visit['courier']:'';
    foreach($move as $shipment) {
        requireValue(!$shipment['incident'],'Место № '.$shipment['number'].' заблокировано. Сначала разберите инцидент в заявке.',409);
        query($db,'UPDATE logistics_shipments SET state=?,holder_id=?,holder_name=?,custody_revision=custody_revision+1
            WHERE lab_id=? AND request_id=? AND id=?',
            [$to,$holder,$holderName,$lab,$request,$shipment['id']]);
        query($db,'INSERT INTO logistics_shipment_events(lab_id,request_id,shipment_id,action,from_state,to_state,holder_name,author_id)
            VALUES (?,?,?,?,?,?,?,?)',[$lab,$request,$shipment['id'],$action,$shipment['state'],$to,$holderName,$user['id']]);
    }
    if ($action==='return_to_lab'||$action==='dispatch') return true;
    $done=$action==='collect'?['courier','received']:['received'];
    foreach($all as $shipment) {
        if (!in_array($shipment['state'],$done,true)&&!in_array($shipment['id'],array_column($move,'id'),true)) return false;
    }
    return true;
}

function checkShipmentCourier(PDO $db,array $user,array $visit,?string $courier,string $name): void {
    foreach(logisticsShipments($db,$user['lab_id'],$visit['id']) as $shipment) {
        if ($shipment['state']!=='courier') continue;
        if ($visit['kind']==='pickup'&&!$shipment['incident']) continue;
        requireValue($shipment['holder_id']===$courier&&($courier!==null||$shipment['holder_name']===$name),
            'Перед сменой курьера подтвердите возврат непереданных отправлений в лабораторию.',409);
    }
}
