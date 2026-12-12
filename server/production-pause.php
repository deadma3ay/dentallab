<?php
declare(strict_types=1);

const PAUSABLE_PRODUCTION_STAGES=['accepted','modeling','production','quality'];
const ACTIVE_PRODUCTION_SECONDS="greatest(0,extract(epoch FROM
    COALESCE(o.production_paused_at,clock_timestamp())-t.started_at-(o.production_pause_total-t.order_pause_offset)))";

function requireActiveProduction(array $order): void {
    requireValue(!$order['production_paused_at'],'Производство на паузе. Сначала возобновите заказ.',409);
}

function writeProductionPause(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(in_array($order['status'],PAUSABLE_PRODUCTION_STAGES,true),
        'Пауза доступна с приёмки до окончания контроля качества.',409);
    if ($action==='production-pause') {
        requireValue(!$order['production_paused_at'],'Производство уже на паузе.',409);
        $reason=text($data,'reason','Причина паузы',300,true);
        query($db,'UPDATE orders SET production_paused_at=clock_timestamp() WHERE lab_id=? AND id=?',[$order['lab_id'],$order['id']]);
        recordProductionPause($db,$user,$order,'paused',$reason);
    } else {
        requireValue((bool)$order['production_paused_at'],'Производство уже возобновлено.',409);
        endProductionPause($db,$user,$order,'resumed');
    }
    return ['id'=>$order['id']];
}

function endProductionPause(PDO $db,array $user,array $order,string $state): void {
    if (!$order['production_paused_at']) return;
    query($db,'UPDATE orders SET production_pause_total=production_pause_total+(clock_timestamp()-production_paused_at),
        production_paused_at=NULL WHERE lab_id=? AND id=?',[$order['lab_id'],$order['id']]);
    recordProductionPause($db,$user,$order,$state,'');
}

function recordProductionPause(PDO $db,array $user,array $order,string $state,string $reason): void {
    $event=query($db,'INSERT INTO order_pause_events(lab_id,order_id,action,reason,author_id,created_at)
        VALUES (?,?,?,?,?,clock_timestamp()) RETURNING id',[$order['lab_id'],$order['id'],$state,$reason,$user['id']])->fetchColumn();
    if ($state!=='canceled') notifyOrder($db,$user,$order['id'],'order_'.$state,'order-pause:'.$event);
}
