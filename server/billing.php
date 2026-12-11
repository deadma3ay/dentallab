<?php
declare(strict_types=1);

function prepareBilling(PDO $db,array $order): void {
    query($db,"INSERT INTO billing_preparations(lab_id,order_id,mode)
        SELECT lab_id,?,billing_mode FROM clinics WHERE lab_id=? AND id=? AND billing_mode<>'manual'
        ON CONFLICT(lab_id,order_id) DO NOTHING",[$order['id'],$order['lab_id'],$order['clinic_id']]);
}

function billingPreparations(PDO $db,array $user): array {
    owner($user);
    return query($db,"SELECT p.order_id,p.mode,p.ready_on,to_char(p.ready_on,'YYYY-MM') AS period,
        o.number,o.title,o.total,c.id AS clinic_id,c.name AS clinic,
        (SELECT count(*) FROM documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id) AS issued_count
        FROM billing_preparations p JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        WHERE p.lab_id=? AND o.status IN ('ready','transferred','delivered','closed')
        AND (SELECT count(*) FROM documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id)
            < CASE WHEN p.mode='monthly' THEN 1 ELSE 3 END
        ORDER BY p.ready_on DESC,o.number DESC LIMIT 200",[$user['lab_id']])->fetchAll();
}

function saveBillingMode(PDO $db,array $user,array $data): array {
    owner($user);
    $mode=text($data,'mode','Правило подготовки',20,true);
    requireValue(in_array($mode,['manual','per_order','monthly'],true),'Выберите правило подготовки документов.');
    $clinic=query($db,'UPDATE clinics SET billing_mode=? WHERE lab_id=? AND id=? RETURNING id',
        [$mode,$user['lab_id'],id($data['id']??null)])->fetchColumn();
    requireValue(is_string($clinic),'Клиника не найдена.',404);
    return ['id'=>$clinic];
}
