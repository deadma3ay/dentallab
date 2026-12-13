<?php
declare(strict_types=1);
require_once __DIR__.'/billable-claim.php';

function warrantyClaims(PDO $db,array $user,array $params): array {
    $order=visibleOrder($db,$user,$params['order']??null);
    $claims=query($db,'SELECT w.*,child.number AS child_number,child.status AS child_status,
        child.handover_mode IS NOT NULL AS journal_child,reporter.name AS reporter,resolver.name AS resolver
        FROM warranty_claims w JOIN users reporter ON reporter.id=w.reported_by
        LEFT JOIN users resolver ON resolver.lab_id=w.lab_id AND resolver.id=w.resolved_by
        LEFT JOIN orders child ON child.lab_id=w.lab_id AND child.id=COALESCE(w.child_order_id,w.billable_order_id)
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

function warrantyEligibleLines(array $order,array $lines): array {
    if ($order['warranty']||$order['status']==='canceled') return [];
    if ($order['handover_mode']??null) return array_values(array_filter($lines,static fn(array $line): bool=>!empty($line['handoff_id'])));
    if (in_array($order['status'],['delivered','closed'],true)) return $lines;
    return array_values(array_filter($lines,static fn(array $line): bool=>($line['delivery_status']??null)==='completed'));
}

function warrantyReport(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['order']??null);
    $scope=[$user['lab_id'],$order['id']];
    $available=warrantyEligibleLines($order,orderPositionDelivery($db,$order));
    requireValue($available!==[],'Рекламация доступна по доставленным позициям исходного заказа.',409);
    $open=query($db,"SELECT w.items FROM warranty_claims w LEFT JOIN orders child ON child.lab_id=w.lab_id AND child.id=COALESCE(w.child_order_id,w.billable_order_id)
        WHERE w.lab_id=? AND w.original_order_id=? AND (w.state='reported' OR child.status NOT IN ('closed','canceled','delivered'))",
        $scope)->fetchAll(PDO::FETCH_COLUMN);
    requireValue(!$open||$order['handover_mode'],'По заказу уже есть открытая рекламация.',409);
    $pending=[];
    foreach ($open as $json) foreach (json_decode($json,true,8,JSON_THROW_ON_ERROR) as $entry) $pending[$entry['item_id']]=true;
    $byId=array_column($available,null,'id');
    $submitted=$data['items']??null;
    requireValue(is_array($submitted)&&array_is_list($submitted)&&count($submitted)>=1&&count($submitted)<=20,'Выберите позиции для переделки.');
    $items=[];
    foreach($submitted as $line) {
        $item=is_array($line)?($line['item_id']??null):null;
        requireValue((is_int($item)||is_string($item))&&isset($byId[$item])&&!isset($items[$item]),
            'Для переделки выберите доставленные позиции без повторов.');
        $original=$byId[$item];
        requireValue(!isset($pending[$item]),'По этому изделию уже открыта рекламация.',409);
        $quantity=countValue($line['quantity']??null,(int)$original['quantity']);
        if ($order['handover_mode']) requireValue($quantity===(int)$original['quantity'],'Мост переделывается целиком. Выберите все звенья.');
        $items[$item]=['item_id'=>$original['id'],'name'=>$original['name'],'teeth'=>$original['teeth'],
            'quantity'=>$quantity,'handoff_id'=>$original['handoff_id']??null,
            'delivery_request_id'=>$original['delivery_request_id']];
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
    requireValue(in_array($state,['approved','declined','billable'],true)&&in_array($responsibility,['lab','clinic','undetermined'],true),
        'Укажите решение и ответственность.');
    $note=text($data,'note','Комментарий к решению',600,$state!=='approved');
    if ($state==='billable') return acceptBillableClaim($db,$user,$claim,$data,$responsibility,$note);
    $child=null;
    if ($state==='approved') {
        $order=visibleOrder($db,$user,$claim['original_order_id']);
        $source=text($data,'source','Исходные данные',16,true);
        requireValue(in_array($source,['physical','digital'],true),'Укажите исходные данные для переделки.');
        $due=optionalDate($data,'due_on','Срок переделки');
        requireValue($due!==null,'Укажите срок переделки.');
        $journal=(bool)$order['handover_mode'];
        $number=query($db,'SELECT COALESCE(max(number),0)+1 FROM orders WHERE lab_id=?',[$lab])->fetchColumn();
        $child=query($db,'INSERT INTO orders(lab_id,clinic_id,number,title,due_on,doctor_id,doctor,case_code,source,priority,total,branch_snapshot,warranty)
            VALUES (?,?,?,?,?,?,?,?,?,\'normal\',0,?,true) RETURNING id',[$lab,$order['clinic_id'],$number,
                'Гарантийная переделка заказа № '.$order['number'],$due,$order['doctor_id'],$order['doctor'],
                $journal?'DL-'.strtoupper(bin2hex(random_bytes(6))):$order['case_code'],
                $source,$order['branch_snapshot']])->fetchColumn();
        $lines=json_decode($claim['items'],true,8,JSON_THROW_ON_ERROR);
        if ($journal) {
            prepareJournalWarranty($db,$user,$order,$child,$claim['id'],$lines,$source,$data['handover_mode']??$order['handover_mode']);
        } else foreach ($lines as $line) {
            query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,catalog_item_id,sku,unit,pricing_source)
                SELECT lab_id,?,name,teeth,material,shade,?,0,catalog_item_id,sku,unit,'manual'
                FROM order_items WHERE lab_id=? AND order_id=? AND id=?",[$child,$line['quantity'],$lab,$order['id'],$line['item_id']]);
        }
        addEvent($db,$user,$child,'new');
        if ($journal) applyChange($db,$user,'status',['id'=>$child,'status'=>'accepted']);
    }
    query($db,'UPDATE warranty_claims SET state=?,responsibility=?,resolution_note=?,resolved_by=?,resolved_at=now(),child_order_id=?
        WHERE lab_id=? AND id=?',[$state,$responsibility,$note,$user['id'],$child,$lab,$claim['id']]);
    return ['id'=>$claim['id'],'order_id'=>$child];
}

function prepareJournalWarranty(PDO $db,array $user,array $order,string $child,string $claim,array $lines,string $source,mixed $mode): void {
    $lab=$user['lab_id'];
    requireValue(in_array($mode,['self','delivery'],true),'Укажите способ выдачи замены.');
    requireValue($mode!=='delivery'||$order['branch_snapshot'],'Для доставки нужен филиал исходного наряда.');
    query($db,'UPDATE orders SET handover_mode=?,allow_partial_handoff=? WHERE lab_id=? AND id=?',
        [$mode,(int)$order['allow_partial_handoff'],$lab,$child]);
    $handed=array_column(warrantyEligibleLines($order,orderPositionDelivery($db,$order)),null,'id');
    foreach ($lines as $line) {
        $original=$handed[$line['item_id']]??null;
        requireValue($original&&(int)$line['quantity']===(int)$original['quantity']&&
            (!isset($line['handoff_id'])||$line['handoff_id']===$original['handoff_id']),
            'Состав претензии не совпадает с выдачей. Отклоните её и выберите целое выданное изделие.',409);
        $snapshot=['source'=>'warranty','price'=>0,'claim'=>$claim,'handover_mode'=>$mode,
            'original_order'=>$order['id'],'original_item'=>(string)$line['item_id'],'original_handoff'=>$original['handoff_id']];
        $inserted=query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,
            catalog_item_id,sku,unit,pricing_source,price_snapshot,technical_note,implant_system,work_content)
            SELECT i.lab_id,?,i.name,i.teeth,i.material,i.shade,i.quantity,0,i.catalog_item_id,i.sku,i.unit,'manual',
                jsonb_build_object('kind',i.price_snapshot->'kind','work_number',i.price_snapshot->'work_number') || ?::jsonb,
                i.technical_note,i.implant_system,i.work_content
            FROM order_items i JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
            WHERE i.lab_id=? AND i.order_id=? AND i.id=? AND i.canceled_at IS NULL AND jsonb_array_length(c.production_template)>0",
            [$child,json_encode($snapshot,JSON_THROW_ON_ERROR),$lab,$order['id'],$line['item_id']])->rowCount();
        requireValue($inserted===1,'Проверьте шаблон производства в каталоге. Гарантийная переделка требует задания.',409);
    }
    // Neither the old sample nor its digital approval is evidence for the new work.
    configureJournalInputs($db,$user,$child,array_fill(0,count($lines),$source),['mode'=>'pending']);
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
    $id=query($db,'INSERT INTO warranty_photos(lab_id,claim_id,author_id,jpeg_base64) VALUES (?,?,?,?) RETURNING id',
        [$lab,$claim['id'],$user['id'],normalizedPhoto($data)])->fetchColumn();
    return ['id'=>$id];
}

function streamWarrantyPhoto(PDO $db,array $user,array $params): never {
    $photo=query($db,'SELECT claim_id,jpeg_base64 FROM warranty_photos WHERE lab_id=? AND id=?',
        [$user['lab_id'],id($params['id']??null)])->fetch();
    requireValue((bool)$photo,'Фото не найдено.',404);
    visibleWarranty($db,$user,$photo['claim_id']);
    streamPrivatePhoto($photo['jpeg_base64'],'warranty-photo.jpg');
}
