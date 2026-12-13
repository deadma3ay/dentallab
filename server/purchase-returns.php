<?php
declare(strict_types=1);

// Physical returns are stock movements, separate from a shortage during delivery.
// Neither a return nor a financial settlement changes received quantities.
function openPurchaseReturns(PDO $db,string $lab,array $params): array {
    $from="FROM stock_lot_audits a JOIN stock_lots l ON l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
        JOIN purchase_batches b ON b.lab_id=l.lab_id AND b.id=l.batch_id
        WHERE a.lab_id=? AND a.kind='supplier_return'
        AND NOT EXISTS (SELECT 1 FROM stock_lot_audits r WHERE r.lab_id=a.lab_id AND r.reverses_id=a.id)
        AND NOT EXISTS (SELECT 1 FROM purchase_return_settlements z WHERE z.lab_id=a.lab_id AND z.audit_id=a.id)";
    $count=(int)query($db,"SELECT count(DISTINCT b.id) $from",[$lab])->fetchColumn();
    $page=min(max(1,(int)($params['return_page']??1)),max(1,(int)ceil($count/10)));
    $rows=$count?query($db,"SELECT b.id,b.number,b.supplier_name,count(*) AS pending,min(a.created_at) AS oldest
        $from GROUP BY b.id ORDER BY min(a.id),b.id LIMIT 10 OFFSET ?",[$lab,10*($page-1)])->fetchAll():[];
    return ['count'=>$count,'page'=>$page,'rows'=>$rows];
}

function purchaseCompensationLimit(PDO $db,array $batch): int {
    $scope=[$batch['lab_id'],$batch['id']];
    $used=query($db,"SELECT COALESCE((SELECT sum(amount) FROM purchase_return_settlements WHERE lab_id=? AND batch_id=?),0)
        +COALESCE((SELECT amount FROM purchase_short_settlements WHERE lab_id=? AND batch_id=?),0)",
        [...$scope,...$scope])->fetchColumn();
    return max(0,(int)$batch['invoice_amount']-(int)$used);
}

function addPurchaseReturns(PDO $db,array &$batch,bool $receiving,bool $canReturn): void {
    $batch['returns']=[];
    if (!in_array($batch['status'],['received','short_closed','partial'],true)) return;
    $lots=[];
    if ($canReturn) {
        $available=query($db,"SELECT l.id,l.material_id,l.label,l.expires_on,l.remaining,l.batch_id,
            w.number AS waybill_number,w.issued_on AS waybill_date,
            (SELECT max(x.movement_id) FROM stock_movement_lots x
                WHERE x.lab_id=l.lab_id AND x.material_id=l.material_id AND x.lot_id=l.id) AS last_movement
            FROM stock_lots l LEFT JOIN purchase_waybills w ON w.lab_id=l.lab_id AND w.id=l.waybill_id
            WHERE l.lab_id=? AND l.batch_id=? AND l.remaining>0 ORDER BY l.id DESC",[$batch['lab_id'],$batch['id']])->fetchAll();
        foreach ($available as $lot) $lots[$lot['material_id']][]=$lot;
    }
    $rows=query($db,"SELECT a.id,a.material_id,a.lot_id,a.return_number,a.reason,a.created_at,u.name AS author,
        a.before_quantity-a.after_quantity AS quantity,l.label,l.expires_on,w.number AS waybill_number,w.issued_on AS waybill_date,
        r.reason AS reversal_reason,r.created_at AS reversed_at,ru.name AS reversed_by,
        x.cost,z.method,z.amount,z.settled_on,z.reference,z.note,zu.name AS settled_by
        FROM stock_lots l JOIN stock_lot_audits a ON a.lab_id=l.lab_id AND a.material_id=l.material_id AND a.lot_id=l.id
        JOIN users u ON u.lab_id=a.lab_id AND u.id=a.author_id
        LEFT JOIN purchase_waybills w ON w.lab_id=l.lab_id AND w.id=l.waybill_id
        LEFT JOIN stock_lot_audits r ON r.lab_id=a.lab_id AND r.reverses_id=a.id
        LEFT JOIN users ru ON ru.lab_id=r.lab_id AND ru.id=r.author_id
        LEFT JOIN stock_movement_lots x ON x.lab_id=a.lab_id AND x.material_id=a.material_id
            AND x.lot_id=a.lot_id AND x.movement_id=a.movement_id
        LEFT JOIN purchase_return_settlements z ON z.lab_id=a.lab_id AND z.audit_id=a.id
        LEFT JOIN users zu ON zu.lab_id=z.lab_id AND zu.id=z.author_id
        WHERE l.lab_id=? AND l.batch_id=? AND a.kind='supplier_return'
        ORDER BY (r.id IS NULL AND z.audit_id IS NULL) DESC,a.id DESC",[$batch['lab_id'],$batch['id']])->fetchAll();
    $items=array_column($batch['items'],'item','material_id');
    $returned=[];
    foreach ($rows as $row) {
        $id=$row['material_id'];
        $item=$items[$id];
        $row['name']=$item['name'];
        $row['unit']=$item['unit'];
        $row['status']=$row['reversed_at']?'reversed':($row['method']?'settled':'pending');
        if (!$row['reversed_at']) $returned[$id]=($returned[$id]??0)+(int)$row['quantity'];
        $settlement=['method','amount','settled_on','reference','note','settled_by'];
        if ($receiving) {
            unset($row['cost']);
        } elseif ($row['status']==='settled') {
            $row['settlement']=array_intersect_key($row,array_flip($settlement));
        } elseif ($row['status']==='pending') {
            $document=$row['return_number']?' по возвратной накладной № '.$row['return_number']:'';
            $source=$row['waybill_number']?' по накладной № '.$row['waybill_number'].' от '.date('d.m.Y',strtotime($row['waybill_date'])):'';
            $row['letter']=['subject'=>'Возврат по закупочному листу № '.$batch['number'].$document,
                'body'=>"Здравствуйте!\n\nПо счёту № ".$batch['invoice_number'].$source." получен материал «".$item['name'].'»'.
                ($item['supplier_sku']!==''?' ('.$item['supplier_sku'].')':'').($row['label']!==''?', партия '.$row['label']:'').'.'.
                "\nВозвращено". $document.' — '.purchaseQuantity((int)$row['quantity']).' '.$item['unit'].".\nПричина — ".$row['reason'].
                "\n\nПросим подтвердить получение возврата и согласовать сумму и способ компенсации."];
        }
        $batch['returns'][]=array_diff_key($row,array_flip($settlement));
    }
    foreach ($batch['items'] as &$line) {
        $line['returned']=$returned[$line['material_id']]??0;
        if ($canReturn) $line['return_lots']=$lots[$line['material_id']]??[];
    }
    unset($line);
    if (!$receiving) $batch['compensation_limit']=purchaseCompensationLimit($db,$batch);
}

function closePurchaseReturn(PDO $db,array $user,array $batch,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $audit=stockAuditNumber($data['audit_id']??null,1);
    $row=query($db,"SELECT a.material_id,a.lot_id,(a.created_at AT TIME ZONE 'Asia/Yekaterinburg')::date AS returned_on,
        r.id IS NOT NULL OR z.audit_id IS NOT NULL AS closed
        FROM stock_lot_audits a JOIN stock_lots l ON l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
        LEFT JOIN stock_lot_audits r ON r.lab_id=a.lab_id AND r.reverses_id=a.id
        LEFT JOIN purchase_return_settlements z ON z.lab_id=a.lab_id AND z.audit_id=a.id
        WHERE a.lab_id=? AND l.batch_id=? AND a.id=? AND a.kind='supplier_return' AND a.supplier_id=?",
        [$lab,$batch['id'],$audit,$batch['supplier_id']])->fetch();
    requireValue((bool)$row,'Возврат по этому листу не найден.',404);
    requireValue(!$row['closed'],'Возврат уже согласован или исправлен. Обновите лист.',409);
    $method=text($data,'method','Результат сверки',20,true);
    requireValue(in_array($method,['refund','credit','no_compensation'],true),'Выберите результат сверки.');
    $amount=money($data['amount']??'0');
    requireValue($method==='no_compensation'?$amount===0:$amount>0,'Проверьте сумму компенсации.');
    $limit=purchaseCompensationLimit($db,$batch);
    requireValue(($data['expected_limit']??null)===$limit,'Сумма по счёту изменилась. Обновите лист и сверьте компенсации.',409);
    requireValue($amount<=$limit,'Общая сумма компенсаций не может превышать оплаченный счёт.');
    $settled=optionalDate($data,'settled_on','Дата сверки');
    $today=(new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
    requireValue($settled!==null&&$settled>=$row['returned_on']&&$settled<=$today,
        'Укажите дату не раньше регистрации возврата и не позже сегодняшнего дня.');
    $reference=text($data,'reference','Основание сверки',150,true);
    $note=text($data,'note','Комментарий к сверке',500);
    query($db,'INSERT INTO purchase_return_settlements(lab_id,batch_id,material_id,lot_id,audit_id,author_id,
        method,amount,settled_on,reference,note) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$lab,$batch['id'],$row['material_id'],$row['lot_id'],$audit,$user['id'],$method,$amount,$settled,$reference,$note]);
    foreach (['purchasers','storekeepers'] as $audience)
        notify($db,$lab,'purchase_return_closed','purchase-return-closed:'.$audit,'purchase',$batch['id'],$audience);
    return ['id'=>$batch['id'],'audit_id'=>$audit];
}
