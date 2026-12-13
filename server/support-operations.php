<?php
declare(strict_types=1);

const SUPPORT_OPERATIONS_ACTIONS=[
    'support-operations'=>'operations_overview',
    'support-operations-labs'=>'operations_labs',
    'support-operations-audit'=>'operations_audit',
];

function readSupportOperations(PDO $db,array $user,string $action,array $params): array {
    requireSupportOperator($db,$user);
    supportAudit($db,$user['id'],SUPPORT_OPERATIONS_ACTIONS[$action]);
    $page=min(10000,max(1,(int)($params['page']??1)));
    $offset=($page-1)*25;
    if ($action==='support-operations-audit') {
        $rows=query($db,"SELECT a.id::text,a.action,a.occurred_at,a.ticket_id,u.name AS operator
            FROM support_audit a JOIN users u ON u.id=a.operator_id ORDER BY a.id DESC LIMIT 26 OFFSET $offset")->fetchAll();
        return ['rows'=>array_slice($rows,0,25),'more'=>count($rows)>25];
    }
    if ($action==='support-operations-labs') return supportSubscriptionLabs($db,$params,$offset);
    return supportOperationsOverview($db);
}

function supportSubscriptionLabs(PDO $db,array $params,int $offset): array {
    $term=text($params,'q','Лаборатория',160);
    $state=text($params,'state','Статус подписки',16);
    requireValue(in_array($state,['','pilot','trial','active','grace','expired'],true),'Выберите статус подписки.');
    $where='WHERE strpos(lower(l.name),lower(?))>0';
    $scope=[$term];
    if ($state!=='') {
        $where.=' AND dental_subscription_state(l.id)=?';
        $scope[]=$state;
    }
    $rows=query($db,"SELECT l.id,l.name,dental_subscription_state(l.id) AS state,
        s.trial_until,s.paid_until,s.grace_until,s.renewal_stopped_at,
        e.kind AS last_event,e.created_at AS last_event_at
        FROM labs l LEFT JOIN lab_subscriptions s ON s.lab_id=l.id
        LEFT JOIN LATERAL (SELECT kind,created_at FROM subscription_events WHERE lab_id=l.id ORDER BY id DESC LIMIT 1) e ON true
        $where ORDER BY lower(l.name),l.id LIMIT 26 OFFSET $offset",$scope)->fetchAll();
    return ['rows'=>array_slice($rows,0,25),'more'=>count($rows)>25];
}

function supportOperationsOverview(PDO $db): array {
    $subscriptions=query($db,"SELECT dental_subscription_state(id) AS state,count(*) AS count
        FROM labs GROUP BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $queues=query($db,"SELECT 'purchase_mail' AS queue,
            count(*) FILTER(WHERE state='queued') AS pending,
            count(*) FILTER(WHERE state='sending' AND handled_at>=now()-interval '10 minutes') AS processing,
            count(*) FILTER(WHERE state='failed' AND COALESCE(handled_at,created_at)>=now()-interval '7 days') AS failed,
            count(*) FILTER(WHERE state='sending' AND (handled_at IS NULL OR handled_at<now()-interval '10 minutes')) AS review,
            min(created_at) FILTER(WHERE state='queued') AS oldest FROM purchase_mail
        UNION ALL SELECT 'purchase_inbox',count(*),0,0,0,min(received_at) FROM purchase_invoice_inbox
        UNION ALL SELECT 'routing',count(*) FILTER(WHERE state='queued' AND input_ready),
            count(*) FILTER(WHERE state='running' AND lease_until>now()),
            count(*) FILTER(WHERE state='failed' AND created_at>=now()-interval '7 days'),
            count(*) FILTER(WHERE (state='queued' AND NOT input_ready)
                OR (state='running' AND COALESCE(lease_until<=now(),true))),
            min(created_at) FILTER(WHERE state='queued' AND input_ready) FROM route_calculations
        UNION ALL SELECT 'bot_replies',count(*) FILTER(WHERE state='pending'),
            count(*) FILTER(WHERE state='sending'),count(*) FILTER(WHERE state='failed'),
            count(*) FILTER(WHERE state IN ('unknown','stalled')),
            min(queued) FILTER(WHERE state IN ('pending','unknown','failed','stalled')) FROM (
                SELECT ".PICKUP_ANSWER_STATUS." AS state,b.created_at AS queued FROM pickup_bot_receipts b
                UNION ALL SELECT CASE WHEN p.reply_state IN ('pending','sending')
                    AND COALESCE(p.claimed_at,p.created_at)<=now()-interval '10 minutes' THEN 'stalled'
                    ELSE p.reply_state END,p.created_at FROM pickup_bot_updates p
                WHERE p.reply_context IS NOT NULL AND p.created_at>now()-interval '1 day'
                    AND NOT EXISTS (SELECT 1 FROM pickup_bot_receipts b WHERE b.channel=p.channel AND b.event_key=p.event_key)
            ) answers
        UNION ALL SELECT 'support',count(*) FILTER(WHERE state='open'),0,0,0,
            min(updated_at) FILTER(WHERE state='open') FROM support_tickets")->fetchAll();
    $bots=pickupBotConfig();
    $private=__DIR__.'/private/';
    return [
        'as_of'=>query($db,'SELECT now()')->fetchColumn(),
        'subscriptions'=>$subscriptions?:new stdClass(),
        'plan'=>query($db,'SELECT price,trial_days,billing_days,grace_days FROM subscription_plan')->fetch(),
        'queues'=>$queues,
        'integrations'=>[
            'routing'=>operatorConfigStatus($private.'routing-yandex.json',
                function_exists('curl_init')&&operatorJsonConfigured($private.'routing-yandex.json',['key'])),
            'cad'=>operatorConfigStatus($private.'cad-scanner.ini',cadScannerConfig()!==null),
            'telegram'=>isset($bots['telegram'])?'configured':'missing',
            'max'=>isset($bots['max'])?'configured':'missing',
            'purchase_mail'=>operatorConfigStatus($private.'procurement-mail.ini',purchaseMailSender()!==null),
            'purchase_inbox'=>operatorConfigStatus($private.'procurement-inbox.json',
                operatorJsonConfigured($private.'procurement-inbox.json',['host','username','password'])),
            'cloudpayments'=>'missing',
        ],
    ];
}

function operatorConfigStatus(string $file,bool $ready): string {
    return $ready?'configured':(is_file($file)?'unavailable':'missing');
}

function operatorJsonConfigured(string $file,array $fields): bool {
    if (!is_readable($file)) return false;
    $permissions=fileperms($file);
    if ($permissions===false||($permissions&0077)!==0) return false;
    $data=json_decode(file_get_contents($file),true);
    foreach($fields as $key) {
        if (!is_string($data[$key]??null)||trim($data[$key])==='') return false;
    }
    return true;
}
