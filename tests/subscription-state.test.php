<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/notifications.php';

function expectSubscription(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}

function deniedSubscription(callable $fn,int $code): void {
    try { $fn(); }
    catch (RequestError $error) {
        expectSubscription($error->getCode()===$code,$error->getMessage());
        return;
    }
    throw new RuntimeException('Request was unexpectedly allowed.');
}

$db=db();
foreach(['labs','users','subscription_plan','lab_subscriptions','subscription_events','notifications'] as $table)
    $db->exec("CREATE TEMP TABLE $table (LIKE public.$table INCLUDING ALL)");
$db->exec('SET search_path=pg_temp,public');
$db->exec('CREATE TRIGGER qa_trial AFTER INSERT ON pg_temp.labs FOR EACH ROW EXECUTE FUNCTION public.dental_initialize_trial()');
$db->exec('INSERT INTO pg_temp.subscription_plan(singleton,price,trial_days,billing_days,grace_days) VALUES (true,15000,14,30,7)');
$lab=query($db,"INSERT INTO pg_temp.labs(name) VALUES ('QA подписка') RETURNING id")->fetchColumn();
$other=query($db,"INSERT INTO pg_temp.labs(name) VALUES ('QA сосед') RETURNING id")->fetchColumn();
$user=query($db,"INSERT INTO pg_temp.users(lab_id,name,email,password_hash,role)
    VALUES (?,'QA владелец','subscription-state@example.test','unusable','owner') RETURNING id",[$lab])->fetchColumn();
$owner=['lab_id'=>$lab,'id'=>$user,'role'=>'owner'];

expectSubscription(subscriptionState($db,$lab)==='trial','The trigger must start a trial');
expectSubscription(readSubscription($db,$owner)['price']===15000,'The plan must be read from the isolated table');
deniedSubscription(fn()=>recordSubscriptionEvent($db,$lab,'payment','QA-P1','149'),409);
$first=recordSubscriptionEvent($db,$lab,'payment','QA-P1','150');
expectSubscription(subscriptionState($db,$lab)==='active'&&!$first['replayed'],'A confirmed payment must activate the lab');
$repeat=recordSubscriptionEvent($db,$lab,'payment','QA-P1','150');
expectSubscription($repeat['replayed']&&$repeat['paid_until']===$first['paid_until'],'Replaying a payment must not extend service');
deniedSubscription(fn()=>recordSubscriptionEvent($db,$other,'payment','QA-P1','150'),409);
deniedSubscription(fn()=>recordSubscriptionEvent($db,$lab,'payment','QA-P1','151'),409);

query($db,"UPDATE pg_temp.lab_subscriptions SET paid_until=now()-interval '1 day' WHERE lab_id=?",[$lab]);
expectSubscription(subscriptionState($db,$lab)==='expired','A passed paid period must expire');
recordSubscriptionEvent($db,$lab,'renewal_failed','QA-R1','QA-P1');
expectSubscription(subscriptionState($db,$lab)==='grace','An unsuccessful renewal must grant grace');
$deadline=readSubscription($db,$owner)['grace_until'];
recordSubscriptionEvent($db,$lab,'renewal_failed','QA-R2','QA-P1');
expectSubscription(readSubscription($db,$owner)['grace_until']===$deadline,'Retries must preserve the original grace deadline');
subscriptionStopRenewal($db,$owner);
subscriptionStopRenewal($db,$owner);
expectSubscription(subscriptionState($db,$lab)==='grace','Cancelling renewal must preserve existing grace');
deniedSubscription(fn()=>recordSubscriptionEvent($db,$lab,'renewal_failed','QA-R3','QA-P1'),409);
$second=recordSubscriptionEvent($db,$lab,'payment','QA-P2','150');
$state=readSubscription($db,$owner);
expectSubscription($state['state']==='active'&&$state['renewal_stopped_at']===null&&$state['grace_until']===null,
    'A confirmed new period must restore access');
expectSubscription(count($state['events'])===5&&$second['paid_until']!==null,'Single history entry per accepted event');
deniedSubscription(fn()=>recordSubscriptionEvent($db,$lab,'renewal_failed','QA-LATE','QA-P1'),409);
expectSubscription((int)query($db,'SELECT count(*) FROM pg_temp.notifications')->fetchColumn()===4,'Repeated events must not duplicate notices');
echo "OK isolated trial, payment, failed renewal, grace, cancel, replay and restoration\n";
