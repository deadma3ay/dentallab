<?php
declare(strict_types=1);

const STOCK_UNITS = [
    'шт.' => 'Штука (шт.)',
    'зв.' => 'Звено моста (зв.)',
    'диск' => 'Диск',
    'блок' => 'Блок',
    'уп.' => 'Упаковка (уп.)',
    'ед.' => 'Единица (ед.)',
    'пара' => 'Пара',
    'компл.' => 'Комплект (компл.)',
    'г' => 'Грамм (г)',
    'кг' => 'Килограмм (кг)',
    'мл' => 'Миллилитр (мл)',
    'л' => 'Литр (л)',
    'мм' => 'Миллиметр (мм)',
    'см' => 'Сантиметр (см)',
    'м' => 'Метр (м)',
    'усл. ед.' => 'Условная единица (усл. ед.)',
];
const STOCK_EXPIRED_QUANTITY = "COALESCE((SELECT sum(l.remaining) FROM stock_lots l
    WHERE l.lab_id=m.lab_id AND l.material_id=m.id AND l.remaining>0
    AND l.expires_on<(now() AT TIME ZONE dental_zone(l.lab_id))::date),0)";
const STOCK_UNAVAILABLE_QUANTITY = "COALESCE((SELECT sum(l.remaining) FROM stock_lots l
    WHERE l.lab_id=m.lab_id AND l.material_id=m.id AND l.remaining>0
    AND (l.quarantined OR (m.block_expired AND l.expires_on<(now() AT TIME ZONE dental_zone(l.lab_id))::date))),0)";

function milliQuantity(mixed $value, bool $zero = false): int {
    requireValue((is_string($value)||is_int($value)) &&
        preg_match('/^([0-9]{1,7})(?:[.,]([0-9]{1,3}))?$/D',trim((string)$value),$matches)===1,
        'Укажите количество с точностью до трёх знаков.');
    $result=(int)$matches[1]*1000+(int)str_pad($matches[2]??'',3,'0');
    requireValue($zero || $result>0,'Количество должно быть положительным.');
    return $result;
}

function stockMaterial(PDO $db, string $lab, string $material): array {
    $row = query($db,'SELECT m.*,'.STOCK_EXPIRED_QUANTITY.' AS expired_quantity,'.STOCK_UNAVAILABLE_QUANTITY.'
        AS blocked_quantity FROM materials m WHERE lab_id=? AND id=?',[$lab,$material])->fetch();
    requireValue((bool)$row,'Материал не найден.',404);
    return $row;
}

function usableStock(array $row): int {
    return (int)$row['stock']-(int)$row['blocked_quantity'];
}

// Estimates only. Do not reserve lots or count an incoming purchase as available.
function estimateStepStock(PDO $db,string $lab,array &$stock,array $step,int $factor): void {
    foreach ([$step,...($step['extra_materials']??[])] as $supply) {
        $m=$supply['material_id'];
        if (!$m) continue;
        if (!isset($stock[$m])) {
            $material=stockMaterial($db,$lab,$m);
            $stock[$m]=array_intersect_key($material,array_flip(['name','sku','unit']))+
                ['required'=>0,'free'=>max(0,usableStock($material)-(int)$material['reserved'])];
        }
        $stock[$m]['required']+=$supply['quantity']*$factor;
    }
}

function roundSupplyQuantity(int $need,?int $pack): int {
    if ($need<=0) return 0;
    return $pack===null?$need:intdiv($need-1,$pack)*$pack+$pack;
}

// An existing request prevents a second request for the same units. It is not
// evidence of supply by a deadline. See purchaseCoverage for that calculation.
function additionalPurchase(int $available,int $minimum,int $target,int $requested,?int $pack): int {
    if ($available>=$minimum) return 0;
    return roundSupplyQuantity(($pack===null?$target:$minimum)-$available-$requested,$pack);
}

function purchasePosition(PDO $db,string $lab,string $material,?string $excludeBatch=null): array {
    $row = stockMaterial($db,$lab,$material);
    $available = usableStock($row)-(int)$row['reserved'];
    $available-=(int)query($db,"SELECT COALESCE(sum(t.required_quantity-t.reserved_quantity),0) FROM dental_production_demands t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        WHERE t.lab_id=? AND t.material_id=? AND t.finished_at IS NULL
            AND o.status IN ('accepted','modeling','production','quality')",[$lab,$material])->fetchColumn();
    $pending = query($db,"SELECT COALESCE(sum(quantity-received),0) AS requested,
        (SELECT pack_quantity FROM supplier_materials WHERE lab_id=? AND material_id=? AND preferred) AS pack
        FROM purchase_orders WHERE lab_id=? AND material_id=? AND status='ordered'
            AND (?::uuid IS NULL OR batch_id IS DISTINCT FROM ?::uuid)",
        [$lab,$material,$lab,$material,$excludeBatch,$excludeBatch])->fetch();
    $need=additionalPurchase($available,(int)$row['minimum'],(int)$row['target'],(int)$pending['requested'],$pending['pack']);
    return [$row,$available,$need];
}

function refreshPurchaseDraft(PDO $db, string $lab, string $material): void {
    [$row,$available,$need]=purchasePosition($db,$lab,$material);
    if ($available < (int)$row['minimum']) {
        $alert=query($db,'INSERT INTO stock_alerts(lab_id,material_id) VALUES (?,?)
            ON CONFLICT(lab_id,material_id) WHERE resolved_at IS NULL DO NOTHING RETURNING id',[$lab,$material])->fetchColumn();
        if ($alert) {
            notify($db,$lab,'stock','stock:'.$alert,'material',$material);
            notify($db,$lab,'stock','stock:'.$alert,'material',$material,'purchasers');
        }
    } else {
        query($db,'UPDATE stock_alerts SET resolved_at=now() WHERE lab_id=? AND material_id=? AND resolved_at IS NULL',[$lab,$material]);
    }
    if ($need>0) {
        query($db,"INSERT INTO purchase_orders(lab_id,material_id,quantity) VALUES (?,?,?)
            ON CONFLICT(lab_id,material_id) WHERE status='draft' DO UPDATE SET quantity=excluded.quantity",[$lab,$material,$need]);
    } else {
        query($db,"UPDATE purchase_orders SET status='canceled' WHERE lab_id=? AND material_id=? AND status='draft'",[$lab,$material]);
    }
}

function stockMovement(PDO $db, array $user, string $material, ?string $order, string $kind, int $quantity, string $note,
    ?array $lot=null,?string $taskId=null,bool $openingReserve=false): array {
    $lab = $user['lab_id'];
    $row = stockMaterial($db,$lab,$material);
    $stock = (int)$row['stock'];
    $reserved = (int)$row['reserved'];
    $receipt=in_array($kind,['receipt','purchase','opening'],true);
    if ($receipt) {
        $stock += $quantity;
    } else {
        requireValue($order!==null, 'Укажите заказ.');
        $existing = (int)query($db,'SELECT quantity FROM stock_reservations WHERE lab_id=? AND material_id=? AND order_id=?',
            [$lab,$material,$order])->fetchColumn();
        if ($kind==='reserve') {
            requireValue($quantity<=usableStock($row)-$reserved,'Недостаточно доступного остатка.',409);
            $reserved += $quantity;
            $existing += $quantity;
        } else {
            requireValue($quantity<=$existing,'Количество превышает резерв заказа.',409);
            $reserved -= $quantity;
            $existing -= $quantity;
            if ($kind==='consume') $stock -= $quantity;
        }
        query($db,'INSERT INTO stock_reservations(lab_id,material_id,order_id,quantity) VALUES (?,?,?,?)
            ON CONFLICT(lab_id,material_id,order_id) DO UPDATE SET quantity=excluded.quantity',
            [$lab,$material,$order,$existing]);
    }
    query($db,'UPDATE materials SET stock=?,reserved=? WHERE lab_id=? AND id=?',[$stock,$reserved,$lab,$material]);
    $movement=(int)query($db,'INSERT INTO stock_movements(lab_id,material_id,order_id,author_id,kind,quantity,note,production_task_id)
        VALUES (?,?,?,?,?,?,?,?) RETURNING id',[$lab,$material,$order,$user['id'],$kind,$quantity,$note,$taskId])->fetchColumn();
    if ($receipt||$kind==='consume') stockLotLinks($db,[$lab,$material],$movement,$kind,$quantity,$row,$lot??stockLotDetails([]));
    // Opening stock must restore every named hold before giving the remainder to the queue.
    if ($kind==='opening'||($kind==='reserve'&&$openingReserve)) return ['movement'=>$movement];
    if ($receipt) return allocateProductionMaterial($db,$user,$material);
    refreshPurchaseDraft($db,$lab,$material);
    if ($kind==='consume'&&!empty($lot['return_movement'])) return ['movement'=>$movement];
    return [];
}

function releaseOrderStock(PDO $db, array $user, string $order): void {
    $reservations = query($db,'SELECT material_id,quantity FROM stock_reservations WHERE lab_id=? AND order_id=? AND quantity>0',
        [$user['lab_id'],$order])->fetchAll();
    foreach ($reservations as $row) {
        stockMovement($db,$user,$row['material_id'],$order,'release',(int)$row['quantity'],'Снят остаток резерва при закрытии заказа');
    }
}

function stockRead(PDO $db, array $user, string $action, array $params): array {
    if ($action==='stock-units') {
        supplyAccess($user,'storekeeper','administrator');
        return array_map(static fn(string $unit, string $label): array => [$unit,$label],
            array_keys(STOCK_UNITS),array_values(STOCK_UNITS));
    }
    supplyAccess($user,'storekeeper','purchaser');
    $lab = $user['lab_id'];
    if ($action==='stock') {
        if (($params['count']??'')==='1') return stockCountRows($db,$user);
        if (isset($params['buy'])) return stockPurchaseOptions($db,$user,id($params['buy']));
        // A quarantined lot may also be expired. Only the union reduces availability.
        return query($db,'SELECT m.*,'.STOCK_EXPIRED_QUANTITY.' AS expired_quantity,'.STOCK_UNAVAILABLE_QUANTITY.' AS blocked_quantity,
            COALESCE((SELECT sum(l.remaining) FROM stock_lots l WHERE l.lab_id=m.lab_id AND l.material_id=m.id
                AND l.remaining>0 AND l.quarantined),0) AS quarantined_quantity
            FROM materials m WHERE m.lab_id=? ORDER BY m.name,m.id',[$lab])->fetchAll();
    }
    if ($action==='purchases') {
        $filter=$user['role']==='storekeeper'?" AND p.status='ordered'":'';
        return query($db,"SELECT p.*,m.name AS material,m.sku,m.unit,s.id AS supplier_id,s.name AS preferred_supplier,sm.pack_quantity
            FROM purchase_orders p JOIN materials m ON p.lab_id=m.lab_id AND p.material_id=m.id
            LEFT JOIN supplier_materials sm ON sm.lab_id=m.lab_id AND sm.material_id=m.id AND sm.preferred
            LEFT JOIN suppliers s ON s.id=sm.supplier_id AND s.lab_id=sm.lab_id
            WHERE p.lab_id=? AND p.batch_id IS NULL $filter ORDER BY (p.status='draft') DESC,p.created_at DESC,p.id DESC LIMIT 100",[$lab])->fetchAll();
    }
    $material = stockMaterial($db,$lab,id($params['id']??null));
    $material['suppliers']=query($db,'SELECT sm.supplier_id,s.name,sm.supplier_sku,sm.unit_price,sm.preferred,sm.auto_limit,sm.pack_quantity
        FROM supplier_materials sm JOIN suppliers s ON s.lab_id=sm.lab_id AND s.id=sm.supplier_id
        WHERE sm.lab_id=? AND sm.material_id=? ORDER BY sm.preferred DESC,s.name',[$lab,$material['id']])->fetchAll();
    if ($user['role']==='purchaser') return $material;
    $material['movements'] = query($db,'SELECT s.id,s.kind,s.quantity,s.note,s.created_at,s.order_id,s.production_task_id,
        uc.revision AS correction_revision,sa.return_number,rb.id AS return_batch,rb.number AS return_batch_number,
        rs.name AS return_supplier,mv.revision AS model_revision,mr.basis AS usage_basis,mr.loss,mb.code AS blank,
        mr.reference AS run_reference,mv.estimate,mv.estimate_basis,mv.estimate_program,est.name AS estimate_author,
        CASE WHEN s.kind=\'consume\' AND uc.revision IS NULL AND mr.id IS NULL
            THEN CASE WHEN s.material_id=t.material_id THEN t.usage_origin ELSE extra.usage_origin END END AS manual_origin,
        t.item_id::text AS item_id,i.name AS item_name,i.teeth AS item_teeth,t.name AS task_name,
        o.number AS order_number,o.title AS order_title,c.name AS clinic,u.name AS author,
        COALESCE(a.lots,\'[]\'::jsonb) AS lots
        FROM stock_movements s LEFT JOIN orders o ON s.lab_id=o.lab_id AND s.order_id=o.id
        LEFT JOIN manufacturing_runs mr ON mr.lab_id=s.lab_id AND mr.movement_id=s.id
        LEFT JOIN manufacturing_outputs mv ON mv.lab_id=mr.lab_id AND mv.task_id=mr.task_id AND mv.id=mr.output_id
        LEFT JOIN users est ON est.lab_id=mv.lab_id AND est.id=mv.author_id
        LEFT JOIN manufacturing_blanks mb ON mb.lab_id=mr.lab_id AND mb.material_id=mr.material_id AND mb.lot_id=mr.lot_id
        LEFT JOIN stock_lot_audits sa ON sa.lab_id=s.lab_id AND sa.material_id=s.material_id AND sa.movement_id=s.id AND sa.kind=\'supplier_return\'
        LEFT JOIN stock_lots sl ON sl.lab_id=sa.lab_id AND sl.material_id=sa.material_id AND sl.id=sa.lot_id
        LEFT JOIN purchase_batches rb ON rb.lab_id=sl.lab_id AND rb.id=sl.batch_id
        LEFT JOIN suppliers rs ON rs.lab_id=sa.lab_id AND rs.id=sa.supplier_id
        LEFT JOIN production_usage_corrections uc ON uc.lab_id=s.lab_id AND uc.order_id=s.order_id AND uc.task_id=s.production_task_id
            AND s.id IN (uc.returned,uc.consumed)
        LEFT JOIN production_tasks t ON t.lab_id=s.lab_id AND t.order_id=s.order_id AND t.id=s.production_task_id
        LEFT JOIN production_task_supplies extra ON extra.lab_id=t.lab_id AND extra.task_id=t.id AND extra.material_id=s.material_id
        LEFT JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        JOIN users u ON u.lab_id=s.lab_id AND u.id=s.author_id
        LEFT JOIN LATERAL (SELECT jsonb_agg(jsonb_build_object(\'id\',l.id,\'label\',l.label,\'opening_balance\',l.opening_balance,
            \'quantity\',a.quantity,\'cost\',a.cost) ORDER BY l.id) AS lots
            FROM stock_movement_lots a JOIN stock_lots l ON l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
            WHERE a.lab_id=s.lab_id AND a.material_id=s.material_id AND a.movement_id=s.id) a ON true
        WHERE s.lab_id=? AND s.material_id=? ORDER BY s.id DESC LIMIT 100',[$lab,$material['id']])->fetchAll();
    foreach($material['movements'] as &$movement) {
        $movement['lots']=json_decode($movement['lots'],true,8,JSON_THROW_ON_ERROR);
        if ($user['role']==='storekeeper') unset($movement['order_id'],$movement['order_title'],$movement['production_task_id'],$movement['item_id']);
    }
    unset($movement);
    $material['lots']=query($db,"SELECT l.id,l.batch_id,l.label,l.expires_on,l.unit_cost,l.quantity,l.remaining,l.received_at,l.opening_balance,
        l.quarantined,l.review_revision,r.reason AS review_reason,b.number AS batch_number,w.number AS waybill_number,w.issued_on AS waybill_date,
        mb.code AS blank,l.remaining_cost,
        (SELECT max(x.movement_id) FROM stock_movement_lots x
            WHERE x.lab_id=l.lab_id AND x.material_id=l.material_id AND x.lot_id=l.id) AS last_movement,
        l.expires_on<(now() AT TIME ZONE dental_zone(l.lab_id))::date AS expired,b.supplier_id,s.name AS supplier
        FROM stock_lots l LEFT JOIN purchase_batches b ON b.lab_id=l.lab_id AND b.id=l.batch_id
        LEFT JOIN manufacturing_blanks mb ON mb.lab_id=l.lab_id AND mb.material_id=l.material_id AND mb.lot_id=l.id
        LEFT JOIN purchase_waybills w ON w.lab_id=l.lab_id AND w.id=l.waybill_id
        LEFT JOIN stock_lot_reviews r ON r.lab_id=l.lab_id AND r.material_id=l.material_id AND r.lot_id=l.id AND r.revision=l.review_revision
        LEFT JOIN suppliers s ON s.lab_id=b.lab_id AND s.id=b.supplier_id
        WHERE l.lab_id=? AND l.material_id=? ORDER BY (l.remaining>0) DESC,l.received_at DESC,l.id DESC LIMIT 100",
        [$lab,$material['id']])->fetchAll();
    foreach ($material['lots'] as &$lot) $lot['remaining_cost']=lotBalanceCost($lot);
    unset($lot);
    $material['lot_audits']=stockAuditHistory($db,[$lab,$material['id']]);
    $material['lot_reviews']=query($db,'SELECT r.lot_id,r.quarantined,r.created_at,r.reason,u.name AS author,l.label
        FROM stock_lot_reviews r JOIN users u ON u.lab_id=r.lab_id AND u.id=r.author_id
        JOIN stock_lots l ON l.lab_id=r.lab_id AND l.material_id=r.material_id AND l.id=r.lot_id
        WHERE r.lab_id=? AND r.material_id=? ORDER BY r.created_at DESC,r.revision DESC LIMIT 100',[$lab,$material['id']])->fetchAll();
    return $material;
}

function stockWrite(PDO $db, array $user, string $action, array $data): array {
    $roles=match($action) {
        'material','stock-receipt','purchase-receive'=>['storekeeper'],
        default=>[],
    };
    supplyAccess($user,...$roles);
    $lab = $user['lab_id'];
    if ($action==='stock-expiry-policy') {
        requireValue(is_bool($data['block_expired']??null),'Укажите, можно ли использовать просроченные партии.');
        $material=stockMaterial($db,$lab,id($data['material']??null))['id'];
        query($db,'UPDATE materials SET block_expired=? WHERE lab_id=? AND id=?',
            [$data['block_expired']?'true':'false',$lab,$material]);
        reconcileUnavailableLots($db,$user,$material);
        return ['ok'=>true];
    }
    if ($action==='material') {
        $minimum=milliQuantity($data['minimum']??'0',true);
        $target=milliQuantity($data['target']??'0',true);
        requireValue($target>=$minimum,'Целевой запас должен быть не меньше минимального.');
        $unit=text($data,'unit','Единица учёта',16,true);
        requireValue(isset(STOCK_UNITS[$unit]),'Выберите единицу учёта из списка.');
        $material = query($db,'INSERT INTO materials(lab_id,sku,name,unit,minimum,target)
            VALUES (?,?,?,?,?,?) ON CONFLICT(lab_id,sku) DO NOTHING RETURNING id',
            [$lab,text($data,'sku','SKU',48,true),text($data,'name','Материал',120,true),$unit,$minimum,$target])->fetchColumn();
        requireValue(is_string($material),'Материал с таким SKU уже существует.',409);
        refreshPurchaseDraft($db,$lab,$material);
        return ['id'=>$material];
    }
    if ($action==='purchase-order' || $action==='purchase-receive') {
        $id=id($data['id']??null);
        $purchase=query($db,'SELECT * FROM purchase_orders WHERE lab_id=? AND id=?',[$lab,$id])->fetch();
        requireValue((bool)$purchase,'Закупка не найдена.',404);
        requireValue(!$purchase['batch_id'],'Управляйте закупкой в её листе.',409);
        $material=$purchase['material_id'];
        if ($action==='purchase-order') {
            requireValue($purchase['status']==='draft','Закупка уже обработана.',409);
            query($db,"UPDATE purchase_orders SET status='ordered',supplier=? WHERE lab_id=? AND id=?",
                [text($data,'supplier','Поставщик',160,true),$lab,$id]);
            refreshPurchaseDraft($db,$lab,$material);
        } else {
            requireValue($purchase['status']==='ordered','Приход доступен для подтверждённой закупки.',409);
            [$waybill,$suffix]=registerWaybill($db,$user,$data,$purchase,false);
            if (isset($data['expected'])) requireValue($data['expected']===(int)$purchase['quantity']-(int)$purchase['received'],
                'После открытия формы была другая приёмка. Обновите закупку и сверьте остаток.',409);
            $quantity=milliQuantity($data['quantity']??null);
            $received=(int)$purchase['received']+$quantity;
            requireValue($received<=(int)$purchase['quantity'],'Количество превышает остаток закупки.',409);
            $details=purchaseLotDetails($data,$quantity,null,null,$waybill!==null);
            query($db,'UPDATE purchase_orders SET received=?,status=? WHERE lab_id=? AND id=?',
                [$received,$received===(int)$purchase['quantity']?'received':'ordered',$lab,$id]);
            stockMovement($db,$user,$material,null,'purchase',$quantity,'Поставка от ' . $purchase['supplier'] . $suffix,$details);
        }
        return ['ok'=>true];
    }
    $material = id($data['material']??null);
    $order = null;
    $kind = match($action) { 'stock-receipt'=>'receipt','stock-reserve'=>'reserve',default=>'release' };
    if ($kind!=='receipt') {
        $order = visibleOrder($db,$user,$data['id']??null);
        requireValue(!$order['planned_production'],'Резерв связан с производственными заданиями.',409);
        requireValue(in_array($order['status'],['accepted','modeling','production','quality'],true),'Резерв доступен после приёмки заказа до его готовности.',409);
    }
    stockMovement($db,$user,$material,$order['id']??null,$kind,milliQuantity($data['quantity']??null),
        text($data,'note','Основание',240,$kind==='receipt'),$kind==='receipt'?stockLotDetails($data):null);
    return ['ok'=>true];
}
