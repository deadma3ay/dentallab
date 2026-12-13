<?php
declare(strict_types=1);

function clinicAccrualRule(PDO $db,string $lab,string $clinic): array {
    $rule=query($db,'SELECT accrual_basis,accrual_revision,allow_partial_handoff FROM clinics WHERE lab_id=? AND id=?',
        [$lab,$clinic])->fetch();
    requireValue((bool)$rule,'Клиника не найдена.',404);
    return $rule;
}

function changeAccrualRule(PDO $db,array $user,array $data): array {
    owner($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $basis=$data['basis']??null;
    $revision=$data['revision']??null;
    requireValue(in_array($basis,['ready','handoff','review'],true)&&is_int($revision)&&$revision>=0,
        'Выберите основание начисления.');
    requireValue($basis==='review'||($data['confirmed']??null)===true,'Подтвердите сверку условий договора.');
    $next=query($db,'UPDATE clinics SET accrual_basis=?,accrual_revision=accrual_revision+1
        WHERE lab_id=? AND id=? AND accrual_revision=? AND (accrual_revision=0 OR accrual_basis<>?) RETURNING accrual_revision',
        [$basis,...$scope,$revision,$basis])->fetchColumn();
    requireValue($next!==false,'Правило изменилось или уже действует. Откройте клинику заново.',409);
    query($db,'INSERT INTO clinic_accrual_rules(lab_id,clinic_id,revision,basis,author_id) VALUES (?,?,?,?,?)',
        [...$scope,$next,$basis,$user['id']]);
    return ['basis'=>$basis,'revision'=>$next];
}

function readyContract(array $order): bool {
    return !empty($order['handover_mode']) && empty($order['warranty']) && ($order['accrual_basis']??'')==='ready';
}

// The first full QC is a financial event. A later technical recheck must not
// change either its date or author, even after the period has been locked.
function postReadyAccrual(PDO $db,array $user,array $order): int {
    if (!readyContract($order)) return 0;
    $scope=[$user['lab_id'],$order['id']];
    $live=query($db,'SELECT o.total,o.status,o.clinic_id,o.warranty,o.handover_mode,o.accrual_basis
        FROM orders o WHERE o.lab_id=? AND o.id=? FOR UPDATE',$scope)->fetch();
    requireValue($live && readyContract($live) && in_array($live['status'],['ready','delivered'],true),
        'Наряд ещё не готов к начислению.',409);
    $rows=query($db,'SELECT i.id,i.quantity*i.unit_price+i.price_adjustment AS amount,i.no_charge,i.quality_checked_at,
        c.amount AS charged,c.ready_at,EXISTS(SELECT 1 FROM production_tasks t
            WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id AND t.finished_at IS NULL) AS pending
        FROM order_items i LEFT JOIN order_charges c ON c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id FOR UPDATE OF i',$scope)->fetchAll();
    requireValue($rows && array_sum(array_column($rows,'amount'))===(int)$live['total'],
        'Стоимость наряда расходится с ценами изделий.',409);
    $posted=0;
    foreach ($rows as $item) {
        requireValue($item['quality_checked_at'] && !$item['pending'] && ($item['amount']>0||$item['no_charge']),
            'Сначала проверьте все изделия и их стоимость.',409);
        if ($item['no_charge']) requireValue($item['charged']===null,'У бесплатной работы не должно быть начислений.',409);
        if ($item['charged']!==null) {
            requireValue($item['ready_at'] && $item['amount']===$item['charged'],'Проверьте ранее начисленную стоимость.',409);
            ++$posted;
        }
    }
    $rows=array_filter($rows,fn($item)=>!$item['no_charge']);
    if ($posted===count($rows)) return 0;
    requireValue(!$posted,'Неполное начисление. Проверьте наряд.',409);
    $day=query($db,"SELECT (now() AT TIME ZONE dental_zone(?))::date",[$scope[0]])->fetchColumn();
    requireOpenPostingDay($db,[$scope[0],$live['clinic_id']],$day);
    foreach ($rows as $item)
        query($db,'INSERT INTO order_charges(lab_id,order_id,item_id,amount,ready_at,ready_by) VALUES (?,?,?,?,now(),?)',
            [...$scope,$item['id'],$item['amount'],$user['id']]);
    return (int)$live['total'];
}

function hasReadyAccrual(PDO $db,array $order): bool {
    return readyContract($order) && (bool)query($db,'SELECT 1 FROM order_charges WHERE lab_id=? AND order_id=?
        AND ready_at IS NOT NULL LIMIT 1',[$order['lab_id'],$order['id']])->fetchColumn();
}

function billableAfterAcceptance(PDO $db,array $order): bool {
    if ($order['handover_mode']&&(int)$order['total']===0) return false;
    return !$order['handover_mode'] || in_array($order['status'],['delivered','closed'],true) || hasReadyAccrual($db,$order);
}
