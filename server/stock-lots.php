<?php
declare(strict_types=1);

const STOCK_MOVEMENT_LOT_COST_JOIN = "LEFT JOIN LATERAL (
    SELECT sum(cost) AS cost,sum(quantity) FILTER (WHERE cost IS NOT NULL) AS valued_quantity
    FROM stock_movement_lots WHERE lab_id=s.lab_id AND material_id=s.material_id AND movement_id=s.id
) a ON true";

function stockLotDetails(array $data,?int $price=null,?string $batch=null): array {
    return ['label'=>text($data,'lot','Партия',80),'expires_on'=>optionalDate($data,'expires_on','Годен до'),
        'unit_cost'=>($data['unit_cost']??'')!==''?money($data['unit_cost']):$price,'batch_id'=>$batch];
}

function stockLotValue(int $quantity,int $unitCost): int {
    return intdiv($quantity,1000)*$unitCost+intdiv(($quantity%1000)*$unitCost+500,1000);
}

// Keep the exact kopecks originally charged, even when later jobs took a
// fraction of the same lot. Use decimal arithmetic for large products.
function stockCostShare(PDO $db,?int $value,int $total,int $part): ?int {
    if ($value===null||$part===$total) return $value;
    return (int)query($db,'SELECT round(?::numeric*?::numeric/?::numeric)::bigint',[$value,$part,$total])->fetchColumn();
}

function stockLotOutflow(PDO $db,array $lot,int $take): ?int {
    if ($lot['unit_cost']===null) return null;
    if ($lot['remaining_cost']!==null) return stockCostShare($db,(int)$lot['remaining_cost'],(int)$lot['remaining'],$take);
    $used=(int)$lot['quantity']-(int)$lot['remaining'];
    return stockLotValue($used+$take,(int)$lot['unit_cost'])-stockLotValue($used,(int)$lot['unit_cost']);
}

function stockLotLinks(PDO $db,array $scope,int $movement,string $kind,int $quantity,array $row,array $details): void {
    if ($kind!=='consume') {
        $lot=query($db,'INSERT INTO stock_lots(lab_id,material_id,batch_id,label,expires_on,unit_cost,quantity,remaining)
            VALUES (?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$details['batch_id'],$details['label'],$details['expires_on'],
                $details['unit_cost'],$quantity,$quantity])->fetchColumn();
        $cost=$details['unit_cost']===null?null:stockLotValue($quantity,$details['unit_cost']);
        query($db,'INSERT INTO stock_movement_lots(lab_id,material_id,movement_id,lot_id,quantity,cost)
            VALUES (?,?,?,?,?,?)',[...$scope,$movement,$lot,$quantity,$cost]);
        return;
    }

    $lots=query($db,"SELECT id,quantity,remaining,unit_cost,remaining_cost FROM stock_lots
        WHERE lab_id=? AND material_id=? AND remaining>0 AND NOT quarantined
        AND (NOT ?::boolean OR expires_on IS NULL OR expires_on>=(now() AT TIME ZONE 'Asia/Yekaterinburg')::date)
        ORDER BY expires_on NULLS LAST, opening_balance DESC,received_at,id FOR UPDATE",
        [...$scope,$row['block_expired']?'true':'false'])->fetchAll();
    $usage=$details['usage']??null;
    if ($usage!==null) {
        $byId=array_column($lots,null,'id');
        $lots=[];
        foreach ($usage as $id=>$take) {
            $lot=$byId[$id]??null;
            requireValue($lot&&$take<=(int)$lot['remaining'],'Партия недоступна или её остаток изменился. Обновите задание и сверьте расход.',409);
            $lots[]=$lot;
        }
    }
    foreach($lots as $lot) {
        $take=$usage===null?min($quantity,(int)$lot['remaining']):$usage[$lot['id']];
        $cost=stockLotOutflow($db,$lot,$take);
        query($db,'UPDATE stock_lots SET remaining=remaining-?,remaining_cost=remaining_cost-? WHERE lab_id=? AND material_id=? AND id=?',
            [$take,$cost,...$scope,$lot['id']]);
        query($db,'INSERT INTO stock_movement_lots(lab_id,material_id,movement_id,lot_id,quantity,cost)
            VALUES (?,?,?,?,?,?)',[...$scope,$movement,$lot['id'],$take,$cost]);
        $quantity-=$take;
        if ($quantity===0) break;
    }
    requireValue($quantity===0,'Недостаточно материала в доступных партиях. Проверьте сроки годности.',409);
}

function orderStockCost(PDO $db,string $lab,string $order): array {
    return query($db,"SELECT m.id,m.name,m.unit,sum(s.quantity*s.direction) AS quantity,
        COALESCE(sum(a.cost*s.direction),0) AS known_cost,sum((s.quantity-COALESCE(a.valued_quantity,0))*s.direction) AS unknown_quantity
        FROM dental_stock_usage s JOIN materials m ON m.lab_id=s.lab_id AND m.id=s.material_id
        ".STOCK_MOVEMENT_LOT_COST_JOIN."
        WHERE s.lab_id=? AND s.order_id=? GROUP BY m.id HAVING sum(s.quantity*s.direction)>0 ORDER BY m.name,m.id",[$lab,$order])->fetchAll();
}
