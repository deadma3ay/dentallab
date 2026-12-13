<?php
declare(strict_types=1);

// An undelivered prompt is only meaningful for the same binding, active
// profiles, branch revisions and conversation turn. Never store a chat id here.
function pickupBotReplyContext(PDO $db,string $channel,string $external): ?string {
    $link=query($db,'SELECT root_id,last_event,draft FROM pickup_bot_links WHERE channel=? AND external_id=?',
        [$channel,$external])->fetch();
    if (!$link) return pickupBotStamp(['unlinked',$channel,$external]);
    $rows=pickupBotWorkspaces($db,$link['root_id']);
    $draft=json_decode($link['draft'],true,16,JSON_THROW_ON_ERROR);
    $step=$draft['step']??null;
    if ($step!==null) {
        $profile=$step==='workspace'?$rows:(array_column($rows,null,'id')[$draft['member']??'']??null);
        if (!$profile||($draft['access']??null)!==pickupBotStamp($profile)) return null;
        if ($step!=='workspace'&&$step!=='done'&&($draft['branches']??null)!==pickupBotStamp(pickupBotBranches($db,$profile)))
            return null;
    }
    return pickupBotStamp([$channel,$external,$link['root_id'],$link['last_event'],$rows]);
}

// Receipt state travels with the pickup on recovery, not with the external login.
// A hung process may have sent a message. Require a human decision in that case.
const PICKUP_ANSWER_STATUS="CASE WHEN b.decision IS NOT NULL THEN b.decision
    WHEN b.state IN ('pending','sending') AND b.changed_at<=statement_timestamp()-interval '10 minutes' THEN 'stalled'
    ELSE b.state END";

function pickupReceiptQueue(PDO $db,array $user,array $params): array {
    manageClinic($user);
    $lab=$user['lab_id'];
    $mode=$params['mode']??'review';
    $filter=match($mode) {
        'review'=>"status IN ('failed','unknown','stalled')",
        'open'=>"status IN ('pending','sending')",
        'history'=>"status IN ('received','informed','sent')",
        default=>throw new RequestError('Выберите состояние ответа.',422),
    };
    $offset=(countValue($params['page']??1,10000)-1)*20;
    $status=PICKUP_ANSWER_STATUS;
    $summary=query($db,"SELECT count(*) AS total,
        count(*) FILTER(WHERE status IN ('failed','unknown','stalled')) AS review,
        count(*) FILTER(WHERE status IN ('pending','sending')) AS open,
        count(*) FILTER(WHERE status IN ('received','informed','sent')) AS history,
        min(created_at) FILTER(WHERE status IN ('failed','unknown','stalled','pending','sending')) AS oldest,
        max(changed_at) FILTER(WHERE status='sent') AS last_sent
        FROM (SELECT $status AS status,b.created_at,b.changed_at FROM pickup_bot_receipts b WHERE b.lab_id=?) s",[$lab])->fetch();
    $rows=query($db,"SELECT s.request_id,s.created_at,s.channel,s.attempt,s.status,s.issue,s.reviewed_at,
        u.name AS reviewer,r.visit_date,c.name AS clinic,
        greatest(0,floor(extract(epoch FROM statement_timestamp()-s.created_at)/60))::integer AS age
        FROM (SELECT b.*,$status AS status FROM pickup_bot_receipts b WHERE b.lab_id=?) s
        JOIN logistics_requests r ON r.lab_id=s.lab_id AND r.id=s.request_id
        JOIN clinics c ON c.lab_id=r.lab_id AND c.id=r.clinic_id
        LEFT JOIN users u ON u.lab_id=s.lab_id AND u.id=s.reviewed_by
        WHERE s.$filter ORDER BY ".($mode==='history'?'COALESCE(s.reviewed_at,s.changed_at) DESC':'s.created_at').",
            s.request_id LIMIT 20 OFFSET $offset",[$lab])->fetchAll();
    return ['summary'=>$summary,'rows'=>$rows];
}

function reviewPickupReceipt(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $request=id($data['request_id']??null);
    $decision=$data['decision']??null;
    requireValue(in_array($decision,['received','informed'],true)&&($data['confirmed']??false)===true,
        'Сначала сверьте ответ с клиникой.');
    $state=$data['status']??null;
    requireValue(is_int($data['attempt']??null)&&$data['attempt']>=0&&$data['attempt']<=2,'Проверьте номер попытки.');
    requireValue(in_array($state,['unknown','failed','stalled'],true)&&($state!=='failed'||$decision==='informed'),
        'Для несостоявшейся отправки сообщите код клинике.');
    $reviewed=query($db,"UPDATE pickup_bot_receipts b SET reviewed_at=statement_timestamp(),reviewed_by=?,decision=?
        WHERE b.lab_id=? AND b.request_id=? AND (".PICKUP_ANSWER_STATUS.")=? AND b.attempt=?
        RETURNING b.request_id",[$user['id'],$decision,$user['lab_id'],$request,$state,$data['attempt']??-1])->fetchColumn();
    requireValue((bool)$reviewed,'Статус изменился. Обновите список ответов.',409);
    return ['id'=>$request];
}

// The transport runs outside both transactions. Retry only a proven failure
// before any request bytes were sent, and re-check the context every time.
function deliverPickupReply(PDO $db,string $channel,string $external,string $key,callable $transport): void {
    $args=[$channel,$key];
    $db->beginTransaction();
    try {
        $row=query($db,"UPDATE pickup_bot_updates SET reply_state='sending',claimed_at=statement_timestamp()
            WHERE channel=? AND event_key=? AND reply_state='pending' AND reply_context IS NOT NULL
            RETURNING reply,reply_context,created_at>statement_timestamp()-interval '10 minutes' AS recent",$args)->fetch();
        if (!$row) { $db->commit(); return; }
        $receipt=query($db,"UPDATE pickup_bot_receipts SET state='sending',changed_at=statement_timestamp()
            WHERE channel=? AND event_key=? AND state='pending' AND reviewed_at IS NULL RETURNING request_id",$args)->fetchColumn();
        if (!$receipt&&query($db,'SELECT 1 FROM pickup_bot_receipts WHERE channel=? AND event_key=?',$args)->fetchColumn()) {
            $db->rollBack();
            return;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    $result='obsolete';
    $attempt=0;
    while ($attempt<2) {
        if (!$row['recent']||!is_string($row['reply'])||$row['reply_context']!==pickupBotReplyContext($db,$channel,$external)) {
            $result='obsolete';
            break;
        }
        $attempt++;
        if ($receipt&&!query($db,"UPDATE pickup_bot_receipts SET attempt=? WHERE channel=? AND event_key=?
            AND state='sending' AND reviewed_at IS NULL AND changed_at>statement_timestamp()-interval '10 minutes'",
            [$attempt,...$args])->rowCount()) return;
        try {
            $result=$transport($row['reply']);
        } catch (Throwable) {
            $result='uncertain';
        }
        if ($result!=='connect'||$attempt===2) break;
        usleep(300000);
    }
    $state=match($result) {
        'sent'=>'sent','connect','disabled','obsolete'=>'failed',default=>'unknown',
    };
    $issue=$state==='sent'?null:($state==='failed'?$result:'uncertain');
    $db->beginTransaction();
    try {
        query($db,"UPDATE pickup_bot_updates SET reply_state=?,reply=NULL WHERE channel=? AND event_key=?
            AND reply_state='sending'",[$state==='sent'?'sent':'unknown',...$args]);
        if ($receipt) query($db,"UPDATE pickup_bot_receipts SET state=?,issue=?,changed_at=statement_timestamp()
            WHERE channel=? AND event_key=? AND state='sending' AND reviewed_at IS NULL",[$state,$issue,...$args]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
