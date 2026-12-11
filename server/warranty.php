<?php
declare(strict_types=1);

function warrantyClaims(PDO $db,array $user,array $params): array {
    $order=visibleOrder($db,$user,$params['order']??null);
    $claims=query($db,'SELECT w.*,child.number AS child_number,child.status AS child_status,reporter.name AS reporter
        FROM warranty_claims w JOIN users reporter ON reporter.id=w.reported_by
        LEFT JOIN orders child ON child.lab_id=w.lab_id AND child.id=w.child_order_id
        WHERE w.lab_id=? AND w.original_order_id=? ORDER BY w.created_at DESC,w.id DESC',
        [$user['lab_id'],$order['id']])->fetchAll();
    foreach($claims as &$claim) {
        $claim['items']=json_decode($claim['items'],true,8,JSON_THROW_ON_ERROR);
        $claim['photos']=query($db,'SELECT id FROM warranty_photos WHERE lab_id=? AND claim_id=? ORDER BY created_at,id',
            [$user['lab_id'],$claim['id']])->fetchAll(PDO::FETCH_COLUMN);
    }
    return $claims;
}

function visibleWarranty(PDO $db,array $user,mixed $claimId): array {
    $claim=query($db,'SELECT * FROM warranty_claims WHERE lab_id=? AND id=?',[$user['lab_id'],id($claimId)])->fetch();
    requireValue((bool)$claim,'Рекламация не найдена.',404);
    visibleOrder($db,$user,$claim['original_order_id']);
    return $claim;
}

function warrantyReport(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['order']??null);
    $scope=[$user['lab_id'],$order['id']];
    requireValue(!$order['warranty']&&in_array($order['status'],['delivered','closed'],true),'Рекламация доступна после доставки исходного заказа.',409);
    requireValue(!query($db,"SELECT 1 FROM warranty_claims w LEFT JOIN orders child ON child.lab_id=w.lab_id AND child.id=w.child_order_id
        WHERE w.lab_id=? AND w.original_order_id=? AND (w.state='reported' OR child.status NOT IN ('closed','canceled','delivered')) LIMIT 1",
        $scope)->fetchColumn(),'По заказу уже есть открытая рекламация.',409);
    $available=query($db,'SELECT id,name,quantity FROM order_items WHERE lab_id=? AND order_id=? ORDER BY id',$scope)
        ->fetchAll();
    $byId=array_column($available,null,'id');
    $submitted=$data['items']??null;
    requireValue(is_array($submitted)&&array_is_list($submitted)&&count($submitted)>=1&&count($submitted)<=20,'Выберите позиции для переделки.');
    $items=[];
    foreach($submitted as $line) {
        $item=is_array($line)?($line['item_id']??null):null;
        requireValue((is_int($item)||is_string($item))&&isset($byId[$item])&&!isset($items[$item]),'Позиция заказа недоступна.');
        $items[$item]=['item_id'=>$byId[$item]['id'],'name'=>$byId[$item]['name'],
            'quantity'=>countValue($line['quantity']??null,(int)$byId[$item]['quantity'])];
    }
    $claim=query($db,'INSERT INTO warranty_claims(lab_id,original_order_id,reported_by,reason,items) VALUES (?,?,?,?,?) RETURNING id',
        [...$scope,$user['id'],text($data,'reason','Причина рекламации',1200,true),json_encode(array_values($items),JSON_THROW_ON_ERROR)])->fetchColumn();
    notifyOrder($db,$user,$order['id'],'warranty','warranty:'.$claim);
    return ['id'=>$claim];
}

function warrantyDecision(PDO $db,array $user,array $data): array {
    owner($user);
    $claim=visibleWarranty($db,$user,$data['id']??null);
    requireValue($claim['state']==='reported','По рекламации уже принято решение.',409);
    $lab=$user['lab_id'];
    $state=text($data,'decision','Решение',16,true);
    $responsibility=text($data,'responsibility','Ответственность',16,true);
    requireValue(in_array($state,['approved','declined'],true)&&in_array($responsibility,['lab','clinic','undetermined'],true),
        'Укажите решение и ответственность.');
    $note=text($data,'note','Комментарий к решению',600,$state==='declined');
    $child=null;
    if ($state==='approved') {
        $order=visibleOrder($db,$user,$claim['original_order_id']);
        $source=text($data,'source','Исходные данные',16,true);
        requireValue(in_array($source,['physical','digital'],true),'Укажите исходные данные для переделки.');
        $due=optionalDate($data,'due_on','Срок переделки');
        requireValue($due!==null,'Укажите срок переделки.');
        $number=query($db,'SELECT COALESCE(max(number),0)+1 FROM orders WHERE lab_id=?',[$lab])->fetchColumn();
        $child=query($db,'INSERT INTO orders(lab_id,clinic_id,number,title,due_on,doctor_id,doctor,case_code,source,priority,total,branch_snapshot,warranty)
            VALUES (?,?,?,?,?,?,?,?,?,\'normal\',0,?,true) RETURNING id',[$lab,$order['clinic_id'],$number,
                'Гарантийная переделка заказа № '.$order['number'],$due,$order['doctor_id'],$order['doctor'],$order['case_code'],
                $source,$order['branch_snapshot']])->fetchColumn();
        foreach(json_decode($claim['items'],true,8,JSON_THROW_ON_ERROR) as $line) {
            query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,catalog_item_id,sku,unit,pricing_source)
                SELECT lab_id,?,name,teeth,material,shade,?,0,catalog_item_id,sku,unit,'manual'
                FROM order_items WHERE lab_id=? AND order_id=? AND id=?",[$child,$line['quantity'],$lab,$order['id'],$line['item_id']]);
        }
        addEvent($db,$user,$child,'new');
    }
    query($db,'UPDATE warranty_claims SET state=?,responsibility=?,resolution_note=?,resolved_by=?,resolved_at=now(),child_order_id=?
        WHERE lab_id=? AND id=?',[$state,$responsibility,$note,$user['id'],$child,$lab,$claim['id']]);
    return ['id'=>$claim['id'],'order_id'=>$child];
}

function warrantySourceReady(PDO $db,array $order): bool {
    if ($order['source']==='digital') return digitalSourceReady($db,$order);
    return (bool)query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=? AND kind='pickup'
        AND status='completed' LIMIT 1",[$order['lab_id'],$order['id']])->fetchColumn();
}

function warrantyPhotoAdd(PDO $db,array $user,array $data): array {
    $claim=visibleWarranty($db,$user,$data['id']??null);
    requireValue($claim['state']==='reported','Фото добавляются до решения по рекламации.',409);
    $lab=$user['lab_id'];
    requireValue((int)query($db,'SELECT count(*) FROM warranty_photos WHERE lab_id=? AND claim_id=?',[$lab,$claim['id']])->fetchColumn()<6,
        'К рекламации можно приложить до шести фотографий.');
    requireValue(function_exists('imagecreatefromstring'),'Обработка фото временно недоступна.',503);
    $encoded=text($data,'image','Фото',1000000,true);
    $bytes=base64_decode($encoded,true);
    requireValue(is_string($bytes)&&strlen($bytes)<=750000,'Проверьте размер фото.');
    $dimensions=@getimagesizefromstring($bytes);
    requireValue($dimensions&&in_array($dimensions[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)
        &&$dimensions[0]<=3000&&$dimensions[1]<=3000&&$dimensions[0]*$dimensions[1]<=6000000,
        'Приложите изображение JPEG или PNG до 3000 пикселей по стороне.');
    $photo=@imagecreatefromstring($bytes);
    requireValue((bool)$photo,'Не удалось прочитать изображение.');
    ob_start();
    $written=imagejpeg($photo,null,82);
    $normalized=ob_get_clean();
    requireValue($written&&is_string($normalized)&&strlen($normalized)<=750000,'Не удалось сохранить фото нужного размера.');
    $id=query($db,'INSERT INTO warranty_photos(lab_id,claim_id,author_id,jpeg_base64) VALUES (?,?,?,?) RETURNING id',
        [$lab,$claim['id'],$user['id'],base64_encode($normalized)])->fetchColumn();
    return ['id'=>$id];
}

function streamWarrantyPhoto(PDO $db,array $user,array $params): never {
    $photo=query($db,'SELECT claim_id,jpeg_base64 FROM warranty_photos WHERE lab_id=? AND id=?',
        [$user['lab_id'],id($params['id']??null)])->fetch();
    requireValue((bool)$photo,'Фото не найдено.',404);
    visibleWarranty($db,$user,$photo['claim_id']);
    header('Content-Type: image/jpeg');
    header('Content-Disposition: inline; filename="warranty-photo.jpg"');
    echo base64_decode($photo['jpeg_base64'],true);
    exit;
}
