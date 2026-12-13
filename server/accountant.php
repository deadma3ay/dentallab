<?php
declare(strict_types=1);

const ACCOUNTANT_COMMANDS=[
    'issue'=>'issue','period-document-issue'=>'issue','invoice-correction'=>'correction',
    'payment-refund'=>'refund','advance-refund'=>'refund','payment-transfer-reverse'=>'reversal',
    'allocation-reverse'=>'reversal','receipt-void'=>'reversal','advance-release'=>'reversal',
];

function accountantAccess(PDO $db,array $user): array {
    requireValue($user['role']==='accountant','Выберите рабочее место бухгалтера.',403);
    $access=query($db,'SELECT version,issue,correction,refund,reversal FROM dental_accountant_access
        WHERE lab_id=? AND member_id=?',[$user['lab_id'],$user['id']])->fetch();
    requireValue((bool)$access,'Рабочее место недоступно.',403);
    return $access;
}

// Recheck under the lab lock, including requests replayed after revocation.
function requireAccountantCommand(PDO $db,array $user,string $action,array $data): void {
    if ($user['role']!=='accountant') {
        if (ACCOUNTANT_COMMANDS[$action]==='issue') manageClinic($user);
        else owner($user);
        return;
    }
    $access=accountantAccess($db,$user);
    requireValue($access[ACCOUNTANT_COMMANDS[$action]],'Для этого действия нужно отдельное разрешение владельца.',403);
    requireValue($access['version']===($data['finance_version']??null),'Права бухгалтера изменились. Обновите страницу и проверьте данные.',409);
    if ($action==='issue') {
        requireValue(($data['kind']??'')==='invoice'&&empty($data['with_act'])&&empty($data['with_detail'])&&!isset($data['handoff_id']),
            'Бухгалтер может выпустить только счёт.',403);
    }
    if ($action==='period-document-issue') requireValue(($data['mode']??'')==='handoff',
        'Бухгалтер может выпустить только общий счёт по начислениям.',403);
}

function invoiceReadAccess(PDO $db,array $user,bool $invoiceOnly): array {
    if ($user['role']!=='accountant') {
        manageClinic($user);
        return [];
    }
    $access=accountantAccess($db,$user);
    requireValue($invoiceOnly&&$access['issue'],'Для подготовки счёта нужно разрешение владельца.',403);
    return ['finance_version'=>$access['version']];
}

function accountantInvoice(array $snapshot): array {
    unset($snapshot['doctor'],$snapshot['doctor_id']);
    foreach (array_keys($snapshot['orders']??[]) as $index)
        unset($snapshot['orders'][$index]['doctor'],$snapshot['orders'][$index]['doctor_id']);
    return $snapshot;
}
