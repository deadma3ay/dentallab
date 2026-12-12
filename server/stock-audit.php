<?php
declare(strict_types=1);

function stockAuditNumber(mixed $value,int $minimum): int {
    $number=(is_string($value)||is_int($value))?filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$minimum]]):false;
    requireValue(is_int($number),'Проверьте номер партии или остаток.');
    return $number;
}

function stockAuditHistory(PDO $db,array $scope): array {
    return query($db,"SELECT a.*,l.label,l.opening_balance,u.name AS author,s.name AS supplier,x.cost,
        a.kind<>'reverse' AND a.movement_id IS NOT NULL AND a.id=(
            SELECT max(id) FROM stock_lot_audits WHERE lab_id=a.lab_id AND material_id=a.material_id AND lot_id=a.lot_id)
        AND a.movement_id=(SELECT max(movement_id) FROM stock_movement_lots
            WHERE lab_id=a.lab_id AND material_id=a.material_id AND lot_id=a.lot_id) AS reversible
        FROM stock_lot_audits a JOIN stock_lots l ON l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
        JOIN users u ON u.lab_id=a.lab_id AND u.id=a.author_id
        LEFT JOIN suppliers s ON s.lab_id=a.lab_id AND s.id=a.supplier_id
        LEFT JOIN stock_movement_lots x ON x.lab_id=a.lab_id AND x.material_id=a.material_id
            AND x.lot_id=a.lot_id AND x.movement_id=a.movement_id
        WHERE a.lab_id=? AND a.material_id=? ORDER BY a.id DESC LIMIT 100",$scope)->fetchAll();
}

function reconcileUnavailableLots(PDO $db,array $user,string $material): void {
    $lab=$user['lab_id'];
    $row=stockMaterial($db,$lab,$material);
    $missing=(int)$row['reserved']-usableStock($row);
    if ($missing>0) {
        // Keep started tasks first, then urgent orders and nearest deadlines.
        $tasks=query($db,"SELECT t.id,t.order_id,t.reserved_quantity
            FROM production_tasks t JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
            WHERE t.lab_id=? AND t.material_id=? AND t.finished_at IS NULL AND t.reserved_quantity>0
                AND o.status IN ('accepted','modeling','production','quality')
            ORDER BY (t.started_at IS NOT NULL),(o.priority='urgent'),o.due_on DESC,o.number DESC,t.item_id DESC,t.position DESC",
            [$lab,$material])->fetchAll();
        foreach ($tasks as $task) {
            $release=min($missing,(int)$task['reserved_quantity']);
            query($db,'UPDATE production_tasks SET reserved_quantity=reserved_quantity-? WHERE lab_id=? AND id=?',
                [$release,$lab,$task['id']]);
            stockMovement($db,$user,$material,$task['order_id'],'release',$release,'Партия недоступна для производства',null,$task['id']);
            $missing-=$release;
            if ($missing===0) break;
        }
    }
    allocateProductionMaterial($db,$user,$material);
}

function stockLotQuarantine(PDO $db,array $user,array $data): array {
    supplyAccess($user,'storekeeper');
    $hold=$data['quarantined']??null;
    requireValue(is_bool($hold),'Выберите решение по партии.');
    if (!$hold) owner($user);
    $scope=[$user['lab_id'],id($data['material']??null),stockAuditNumber($data['lot_id']??null,1)];
    $revision=stockAuditNumber($data['revision']??null,0);
    $reason=text($data,'reason','Причина решения',240,true);
    $flag=$hold?'true':'false';
    $changed=query($db,'UPDATE stock_lots SET quarantined=?,review_revision=review_revision+1
        WHERE lab_id=? AND material_id=? AND id=? AND review_revision=? AND quarantined<>?
        RETURNING review_revision',[$flag,...$scope,$revision,$flag])->fetchColumn();
    requireValue((bool)$changed,'Состояние партии изменилось. Обновите карточку материала.',409);
    query($db,'INSERT INTO stock_lot_reviews(lab_id,material_id,lot_id,revision,quarantined,reason,author_id)
        VALUES (?,?,?,?,?,?,?)',[...$scope,$changed,$flag,$reason,$user['id']]);
    reconcileUnavailableLots($db,$user,$scope[1]);
    return ['ok'=>true,'revision'=>$changed];
}

function stockLotAudit(PDO $db,array $user,array $data): array {
    supplyAccess($user,'storekeeper');
    $lab=$user['lab_id'];
    $material=id($data['material']??null);
    $row=stockMaterial($db,$lab,$material);
    $scope=[$lab,$material,stockAuditNumber($data['lot_id']??null,1)];
    $lot=query($db,"SELECT l.*,b.supplier_id,l.expires_on<(now() AT TIME ZONE 'Asia/Yekaterinburg')::date AS expired
        FROM stock_lots l LEFT JOIN purchase_batches b ON b.lab_id=l.lab_id AND b.id=l.batch_id
        WHERE l.lab_id=? AND l.material_id=? AND l.id=?", $scope)->fetch();
    requireValue((bool)$lot,'Партия материала не найдена.',404);
    $before=(int)$lot['remaining'];
    requireValue($before===stockAuditNumber($data['expected_remaining']??null,0),'Остаток партии изменился. Обновите карточку и проверьте количество.',409);
    $kind=text($data,'kind','Операция',20,true);
    $reason=text($data,'reason','Основание',240,true);
    $supplier=null;
    $reverses=null;
    $changeToTotal=0;
    $cost=null;

    switch($kind) {
        case 'count':
            $after=milliQuantity($data['quantity']??null,true);
            $movementKind=$after>$before?'count_in':'count_out';
            $changeToTotal=max(0,$after-$before);
            break;
        case 'supplier_return':
            $supplier=$lot['supplier_id']??id($data['supplier_id']??null);
            requireValue($lot['supplier_id']!==null||(bool)query($db,'SELECT 1 FROM supplier_materials
                WHERE lab_id=? AND material_id=? AND supplier_id=?',[$lab,$material,$supplier])->fetchColumn(),
                'Поставщик не связан с материалом.',404);
            // Return reduces stock. Settlement with the supplier is recorded separately.
            $after=$before-milliQuantity($data['quantity']??null);
            $movementKind='supplier_return';
            break;
        case 'waste':
            $after=$before-milliQuantity($data['quantity']??null);
            $movementKind='waste';
            break;
        case 'reverse':
            $reverses=stockAuditNumber($data['audit_id']??null,1);
            $original=query($db,"SELECT a.before_quantity,a.after_quantity,a.kind,x.cost FROM stock_lot_audits a
                JOIN stock_movement_lots x ON x.lab_id=a.lab_id AND x.material_id=a.material_id
                    AND x.lot_id=a.lot_id AND x.movement_id=a.movement_id
                WHERE a.lab_id=? AND a.material_id=? AND a.lot_id=? AND a.id=? AND a.kind<>'reverse'
                AND a.id=(SELECT max(id) FROM stock_lot_audits WHERE lab_id=a.lab_id AND material_id=a.material_id AND lot_id=a.lot_id)
                AND x.movement_id=(SELECT max(movement_id) FROM stock_movement_lots
                    WHERE lab_id=a.lab_id AND material_id=a.material_id AND lot_id=a.lot_id)",[...$scope,$reverses])->fetch();
            requireValue((bool)$original&&$before===(int)$original['after_quantity'],
                'После этой записи партия изменилась. Зафиксируйте фактический остаток инвентаризацией.',409);
            $after=(int)$original['before_quantity'];
            $movementKind=$after>$before?'reversal_in':'reversal_out';
            $changeToTotal=$after<$before?$after-$before:0;
            $cost=$original['cost'];
            break;
        default:
            throw new RequestError('Выберите операцию по партии.',422);
    }

    $delta=$after-$before;
    $stock=(int)$row['stock']+$delta;
    requireValue($after>=0,'Количество превышает остаток партии.',409);
    if ($delta<0) {
        $reserved=(int)$row['reserved'];
        $usableDelta=$lot['quarantined']||($lot['expired']&&$row['block_expired'])?0:$delta;
        requireValue($stock>=$reserved&&($usableDelta===0||usableStock($row)+$usableDelta>=$reserved),
            'Операция затрагивает резерв заказов. Сначала пересмотрите резерв.',409);
    }
    $movement=null;
    if ($delta!==0) {
        $unitCost=$lot['unit_cost'];
        if ($kind!=='reverse'&&$unitCost!==null) {
            $cost=$delta<0?stockLotOutflow($db,$lot,-$delta):
                stockLotValue((int)$lot['quantity']+$delta,(int)$unitCost)-stockLotValue((int)$lot['quantity'],(int)$unitCost);
        }
        query($db,'UPDATE stock_lots SET quantity=quantity+?,remaining=?,remaining_cost=remaining_cost+?
            WHERE lab_id=? AND material_id=? AND id=?',[$changeToTotal,$after,$delta>0?$cost:-$cost,...$scope]);
        query($db,'UPDATE materials SET stock=? WHERE lab_id=? AND id=?',[$stock,$lab,$material]);
        $movement=query($db,'INSERT INTO stock_movements(lab_id,material_id,author_id,kind,quantity,note)
            VALUES (?,?,?,?,?,?) RETURNING id',[$lab,$material,$user['id'],$movementKind,abs($delta),$reason])->fetchColumn();
        query($db,'INSERT INTO stock_movement_lots(lab_id,material_id,lot_id,movement_id,quantity,cost)
            VALUES (?,?,?,?,?,?)',[...$scope,$movement,abs($delta),$cost]);
        if ($delta>0) allocateProductionMaterial($db,$user,$material);
        else refreshPurchaseDraft($db,$lab,$material);
    }
    $audit=query($db,'INSERT INTO stock_lot_audits(lab_id,material_id,lot_id,movement_id,author_id,supplier_id,kind,
        before_quantity,after_quantity,reason,reverses_id) VALUES (?,?,?,?,?,?,?,?,?,?,?) RETURNING id',
        [...$scope,$movement,$user['id'],$supplier,$kind,$before,$after,$reason,$reverses])->fetchColumn();
    return ['id'=>$audit,'movement_id'=>$movement];
}
