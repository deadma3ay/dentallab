<?php
declare(strict_types=1);

function subscriptionState(PDO $db,string $lab): string {
    return query($db,'SELECT dental_subscription_state(?)',[$lab])->fetchColumn();
}

function readSubscription(PDO $db,array $user): array {
    owner($user);
    $lab=$user['lab_id'];
    $summary=query($db,'SELECT p.price,p.trial_days,p.billing_days,p.grace_days,dental_subscription_state(?) AS state,
        s.trial_until,s.paid_until,s.grace_until,s.renewal_stopped_at
        FROM subscription_plan p LEFT JOIN lab_subscriptions s ON s.lab_id=?',[$lab,$lab])->fetch();
    $summary['events']=query($db,'SELECT kind,reference,amount,paid_until,created_at FROM subscription_events
        WHERE lab_id=? ORDER BY id DESC LIMIT 50',[$lab])->fetchAll();
    return $summary;
}

function requireSubscriptionWrite(PDO $db,array $user,string $action,array $data): void {
    if (in_array($action,[
        'support-create','support-reply','support-status','subscription-stop-renewal','pickup-bot-disconnect','pickup-receipt-review',
        'notification-read','notification-read-all','notification-settings',
    ],true)) return;
    if (subscriptionState($db,$user['lab_id'])!=='expired') return;
    if (in_array($action,['shipment-incident','shipment-incident-close'],true)) return;
    if ($action==='courier-action'&&in_array($data['step']??null,['arrive','collect','deliver','delay','problem','incident'],true)) return;
    if ($action==='logistics-status'&&in_array($data['status']??null,['picked_up','completed','failed','canceled'],true)) return;
    if (in_array($action,['logistics-shipment-accept','logistics-shipment-return','journal-sample-accept','order-sample-accept'],true)) return;
    if ($action==='logistics-new'&&($data['kind']??null)==='return'&&!empty($data['order_id'])) {
        $order=visibleOrder($db,$user,$data['order_id']);
        if ($order['status']==='canceled') return;
    }
    throw new RequestError('Подписка завершилась. Доступны история, экспорт и завершение текущих передач.',403);
}

function subscriptionStopRenewal(PDO $db,array $user): array {
    owner($user);
    $lab=$user['lab_id'];
    $sub=query($db,'SELECT paid_until,renewal_stopped_at FROM lab_subscriptions WHERE lab_id=?',[$lab])->fetch();
    requireValue($sub&&$sub['paid_until']!==null,'Оплаченного периода пока нет.',409);
    if ($sub['renewal_stopped_at']!==null) return ['ok'=>true];
    query($db,'UPDATE lab_subscriptions SET renewal_stopped_at=now() WHERE lab_id=?',[$lab]);
    $cycle=query($db,"SELECT reference FROM subscription_events WHERE lab_id=? AND kind='payment' ORDER BY id DESC LIMIT 1",[$lab])->fetchColumn();
    query($db,"INSERT INTO subscription_events(lab_id,kind,reference,author_id) VALUES (?,'renewal_stopped',?,?)",
        [$lab,$cycle,$user['id']]);
    return ['ok'=>true];
}

function recordSubscriptionEvent(PDO $db,string $lab,string $kind,string $reference,int|string|null $value): array {
    $lab=id($lab);
    $reference=text(['ref'=>$reference],'ref','Номер платежа или попытки',100,true);
    requireValue(in_array($kind,['payment','renewal_failed'],true),'Неизвестный тип операции подписки.');
    $amount=$kind==='payment'?money($value):null;
    $cycle=$kind==='renewal_failed'?text(['cycle'=>$value],'cycle','Номер платежа за текущий период',100,true):null;
    $db->beginTransaction();
    try {
        requireValue((bool)query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab])->fetchColumn(),'Лаборатория не найдена.',404);
        $sub=query($db,'SELECT paid_until,renewal_stopped_at FROM lab_subscriptions WHERE lab_id=?',[$lab])->fetch();
        $prior=query($db,'SELECT amount,cycle_reference,paid_until FROM subscription_events WHERE lab_id=? AND kind=? AND reference=?',
            [$lab,$kind,$reference])->fetch();
        if ($prior) {
            requireValue(($prior['amount']===null?null:(int)$prior['amount'])===$amount&&$prior['cycle_reference']===$cycle,
                'Этот номер уже зарегистрирован с другими данными.',409);
            $db->commit();
            return ['replayed'=>true,'paid_until'=>$prior['paid_until']];
        }
        $plan=query($db,'SELECT price,billing_days,grace_days FROM subscription_plan')->fetch();
        if ($kind==='payment') {
            requireValue($plan['price']!==null&&$amount===(int)$plan['price'],'Сумма должна совпадать с настроенным тарифом.',409);
            if (!$sub) query($db,'INSERT INTO lab_subscriptions(lab_id,trial_until) VALUES (?,now())',[$lab]);
            // Reserve the payment reference before extending service, including across labs.
            $event=query($db,"INSERT INTO subscription_events(lab_id,kind,reference,amount,paid_until)
                SELECT lab_id,'payment',?,?,GREATEST(now(),paid_until,trial_until)+make_interval(days=>?::int)
                FROM lab_subscriptions WHERE lab_id=? ON CONFLICT DO NOTHING RETURNING id,paid_until",
                [$reference,$amount,$plan['billing_days'],$lab])->fetch();
            requireValue((bool)$event,'Этот платёж уже учтён.',409);
            query($db,'UPDATE lab_subscriptions SET paid_until=?,grace_until=NULL,renewal_stopped_at=NULL WHERE lab_id=?',[$event['paid_until'],$lab]);
        } else {
            $latest=query($db,"SELECT reference FROM subscription_events WHERE lab_id=? AND kind='payment' ORDER BY id DESC LIMIT 1",[$lab])->fetchColumn();
            requireValue($sub&&$cycle===$latest&&$sub['renewal_stopped_at']===null,
                'Неуспешная попытка должна относиться к действующему циклу продления.',409);
            query($db,"UPDATE lab_subscriptions SET grace_until=COALESCE(grace_until,paid_until+make_interval(days=>?::int))
                WHERE lab_id=? AND paid_until+make_interval(days=>?::int)>now()",[$plan['grace_days'],$lab,$plan['grace_days']]);
            $event=query($db,"INSERT INTO subscription_events(lab_id,kind,reference,cycle_reference)
                VALUES (?,'renewal_failed',?,?) RETURNING id,paid_until",[$lab,$reference,$cycle])->fetch();
        }
        notify($db,$lab,'subscription_'.$kind,'subscription:'.$event['id'],'subscription',$lab);
        $db->commit();
        return ['replayed'=>false,'paid_until'=>$event['paid_until']];
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
}
