<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/core.php';

$db=db();
$lab=query($db,"SELECT l.id FROM labs l JOIN users u ON u.lab_id=l.id
    WHERE u.email=? AND u.email LIKE 'synthetic-%@example.test' AND u.role='owner'
    AND l.name LIKE 'QA подписка %'",[$argv[1]??''])->fetchColumn();
if (!$lab) throw new RuntimeException('An isolated QA subscription lab is required.');
$changed=query($db,"UPDATE lab_subscriptions SET trial_until=now()-interval '1 hour' WHERE lab_id=?
    AND paid_until IS NULL AND trial_until>now() RETURNING lab_id",[$lab])->fetchColumn();
if (!$changed) throw new RuntimeException('The QA lab does not have a running trial.');
