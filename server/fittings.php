<?php
declare(strict_types=1);

function fittingScope(PDO $db,array $user,mixed $id): array {
    requireValue(canManageClinic($user)||$user['role']==='clinic','Нет доступа к примерке.',403);
    $order=visibleOrder($db,$user,$id);
    requireValue($order['handover_mode']&&$order['planned_production'],'Нужен наряд с планом производства.',409);
    return $order;
}

function noOpenFitting(PDO $db,array $scope,?string $item=null): void {
    $filter=$item!==null?' AND item_id::text=?':'';
    if ($item!==null) $scope[]=$item;
    requireValue(!query($db,'SELECT 1 FROM dental_open_fitting_items WHERE lab_id=? AND order_id=?'.$filter.' LIMIT 1',$scope)->fetchColumn(),
        'Сначала завершите примерку и приёмку возврата либо отмените ещё не переданную примерку.',409);
}

function fittingDetail(PDO $db,array $user,array $order): array {
    $scope=[$user['lab_id'],$order['id']];
    $staff=canManageClinic($user);
    $history=query($db,"SELECT f.*,d.id AS outbound,d.status AS outbound_status,p.id AS pickup,p.status AS pickup_status,
        p.address AS pickup_address,p.contact AS pickup_contact,
        COALESCE(s.state='courier',false) AS dispatched,COALESCE(b.state='courier',false) AS collected
        FROM order_fittings f
        LEFT JOIN logistics_requests d ON d.lab_id=f.lab_id AND d.fitting_id=f.id AND d.kind='delivery'
        LEFT JOIN logistics_shipments s ON s.lab_id=d.lab_id AND s.request_id=d.id
        LEFT JOIN logistics_requests p ON p.lab_id=f.lab_id AND p.fitting_id=f.id AND p.kind='pickup'
        LEFT JOIN logistics_shipments b ON b.lab_id=p.lab_id AND b.request_id=p.id
        WHERE f.lab_id=? AND f.order_id=?
        ORDER BY (f.status IN ('completed','canceled')),f.visit_date,f.window_from,f.id",$scope)->fetchAll();
    $items=$events=[];
    foreach (query($db,'SELECT a.fitting_id,a.item_id::text,i.name,i.teeth,a.correction,a.repeat_task,
        t.name AS step,t.finished_at IS NOT NULL AS ready,a.source_snapshot
        FROM fitting_items a JOIN order_items i ON i.id=a.item_id JOIN production_tasks t ON t.id=a.checkpoint
        WHERE a.lab_id=? AND a.order_id=? ORDER BY i.id',$scope) as $row) {
        $row['files']=json_decode($row['source_snapshot']??'{}',true,16,JSON_THROW_ON_ERROR)['versions']??[];
        unset($row['source_snapshot']);
        $items[$row['fitting_id']][]=$row;
    }
    foreach (query($db,'SELECT e.fitting_id,e.action,e.created_at,e.visit_date,e.window_from,e.window_to,e.note,u.name AS author
        FROM fitting_events e JOIN users u ON u.id=e.author_id WHERE e.lab_id=? AND e.order_id=? ORDER BY e.id DESC',$scope)
        as $row) $events[$row['fitting_id']][]=$row;
    foreach ($history as &$f) {
        $f['items']=$items[$f['id']];
        $f['events']=$events[$f['id']]??[];
        $f['can_move']=in_array($f['status'],['planned','packed'],true)&&!$f['dispatched']
            &&(!$f['outbound']||in_array($f['outbound_status'],['new','scheduled','failed'],true));
        foreach ($f['items'] as &$item) {
            if (!$staff) unset($item['step'],$item['repeat_task']);
            if (!$staff&&$f['mode']!=='digital') unset($item['files']);
        }
        unset($item);
    }
    unset($f);
    $options=[];
    if ($staff&&journalPilot($db,$user)&&in_array($order['status'],['accepted','production','quality'],true)) {
        $options=query($db,'SELECT t.id,t.name,t.item_id::text,i.name AS item_name,i.teeth,t.position,
            t.finished_at IS NOT NULL AS done FROM production_tasks t JOIN order_items i ON i.id=t.item_id
            WHERE t.lab_id=? AND t.order_id=? AND i.quality_checked_at IS NULL AND i.canceled_at IS NULL
            AND NOT EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=t.lab_id AND f.item_id=i.id)
            AND NOT EXISTS(SELECT 1 FROM production_tasks x WHERE x.lab_id=t.lab_id AND x.item_id=i.id
                AND x.position>t.position AND (x.started_at IS NOT NULL OR x.finished_at IS NOT NULL))
            ORDER BY i.id,t.position',$scope)->fetchAll();
    }
    $branch=$order['branch_snapshot']?json_decode($order['branch_snapshot'],true,8,JSON_THROW_ON_ERROR):null;
    return ['history'=>$history,'options'=>$options,'today'=>journalToday(),'final'=>$order['due_on'],
        'default_mode'=>$order['handover_mode'],'address'=>$branch['address']??'','contact'=>$branch?branchContact($branch):'',
        'staff'=>$staff,'owner'=>$user['role']==='owner','doctor'=>$order['doctor']];
}

function fittingEvent(PDO $db,array $user,array $f,string $action,string $note='',bool $conflict=false): void {
    $key=query($db,'INSERT INTO fitting_events(lab_id,order_id,fitting_id,author_id,action,visit_date,window_from,window_to,note)
        VALUES (?,?,?,?,?,?,?,?,?) RETURNING id',[$f['lab_id'],$f['order_id'],$f['id'],$user['id'],$action,
            $f['visit_date'],$f['window_from'],$f['window_to'],$note])->fetchColumn();
    if ($conflict) {
        notify($db,$f['lab_id'],'fitting_conflict','fitting:'.$key,'order',$f['order_id'],'clinic_staff');
        $clinic=query($db,'SELECT clinic_id FROM orders WHERE lab_id=? AND id=?',[$f['lab_id'],$f['order_id']])->fetchColumn();
        notify($db,$f['lab_id'],'fitting_'.$action,'fitting:'.$key,'order',$f['order_id'],'clinic',$clinic,$user['id']);
    } elseif (in_array($action,['planned','moved','location','doctor','feedback','received','canceled'],true))
        notifyOrder($db,$user,$f['order_id'],'fitting_'.$action,'fitting:'.$key);
}

function fittingDates(array $data): array {
    [$day,$from,$to]=visitWindow($data);
    requireValue($day>=journalToday(),'Дата визита уже прошла.');
    return [$day,$from,$to];
}

function fittingTiming(PDO $db,array $order,array $f): bool {
    // The limit per technician accounts for two constructions assigned to the same person.
    $minutes=(int)query($db,"WITH remaining AS (
        SELECT t.item_id,t.technician_id,CASE WHEN j.id IS NULL THEN t.planned_minutes ELSE
            GREATEST(0,ceil(EXTRACT(EPOCH FROM (((j.due_on+time '23:59') AT TIME ZONE dental_zone(t.lab_id))-now()))/60)) END AS planned_minutes
        FROM dental_fitting_tasks ft JOIN production_tasks t ON t.lab_id=ft.lab_id AND t.id=ft.task_id
        LEFT JOIN contract_jobs j ON j.lab_id=t.lab_id AND j.task_id=t.id AND j.canceled_at IS NULL
        WHERE ft.lab_id=? AND ft.fitting_id=? AND NOT ft.blocked AND t.finished_at IS NULL
    ) SELECT max(load) FROM (
        SELECT sum(planned_minutes) AS load FROM remaining GROUP BY item_id
        UNION ALL SELECT sum(planned_minutes) FROM remaining WHERE technician_id IS NOT NULL GROUP BY technician_id
    ) AS loads",[$f['lab_id'],$f['id']])->fetchColumn();
    $start=new DateTimeImmutable($f['visit_date'].' '.$f['window_from'],LabClock::zone());
    $conflict=$f['visit_date']>$order['due_on']||$start->getTimestamp()<time()+60*$minutes;
    query($db,'UPDATE order_fittings SET conflict=? WHERE lab_id=? AND id=?',[$conflict?'true':'false',$f['lab_id'],$f['id']]);
    return $conflict;
}

function fittingTrip(PDO $db,array $user,array $order,array $f,bool $pickup,array $window): string {
    $lab=$user['lab_id'];
    $label=($pickup?'С примерки':'На примерку').' · наряд № '.$order['number'];
    $kind=$pickup?'pickup':'delivery';
    // The return leg starts at the confirmed outbound destination, which may
    // have changed since intake. A later branch edit will need a fresh review.
    $snapshot=$pickup?query($db,"SELECT branch_snapshot FROM logistics_requests
        WHERE lab_id=? AND order_id=? AND fitting_id=? AND kind='delivery'",[$lab,$order['id'],$f['id']])->fetchColumn()
        :$order['branch_snapshot'];
    $request=query($db,"INSERT INTO logistics_requests(lab_id,clinic_id,order_id,fitting_id,kind,address,contact,
        visit_date,window_from,window_to,comment,branch_snapshot,strict_handoff,position_delivery)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,true,false) RETURNING id",[$lab,$order['clinic_id'],$order['id'],$f['id'],$kind,$f['address'],
            $f['contact'],...$window,$label,$snapshot?:null])->fetchColumn();
    $codes=query($db,"SELECT i.id::text FROM fitting_items a JOIN order_items i ON i.id=a.item_id
        WHERE a.lab_id=? AND a.fitting_id=? ORDER BY i.id",[$lab,$f['id']])->fetchAll(PDO::FETCH_COLUMN);
    // One sealed package. Its complete contents are listed by fitting_items, with no fractional handoff.
    $list=implode(', ',$codes);
    createLogisticsShipments($db,$lab,$request,$kind,['shipment_contents'=>[$label.' · '.(strlen($list)>175?count($codes).' изделий':'изделия '.$list)]]);
    recordLogisticsEvent($db,$user,$request,'new',$label);
    return $request;
}

function scheduleFitting(PDO $db,array $user,array $order,array $data): array {
    requireValue(canManageClinic($user),'Назначить примерку может сотрудник лаборатории.',403);
    requireActiveProduction($order);
    $window=fittingDates($data);
    $mode=$data['mode']??null;
    requireValue(in_array($mode,['self','delivery','digital'],true),'Выберите способ передачи.');
    $address=$mode==='digital'?'Цифровая примерка':text($data,'address','Точка примерки',350,true);
    $contact=text($data,'contact','Контакт',200,true);
    $ids=$data['checkpoints']??null;
    requireValue(is_array($ids)&&array_is_list($ids)&&count($ids)>0&&count($ids)<=20,'Выберите от одного до двадцати изделий.');
    $options=array_column(fittingDetail($db,$user,$order)['options'],null,'id');
    $items=[];
    foreach ($ids as $id) {
        $step=$options[id($id)]??null;
        requireValue($step&&!isset($items[$step['item_id']]),'Проверьте этапы. Изделие уже на примерке или прошло выбранный этап.',409);
        $items[$step['item_id']]=$id;
    }
    $f=query($db,"INSERT INTO order_fittings(lab_id,order_id,visit_date,window_from,window_to,mode,address,contact)
        VALUES (?,?,?,?,?,?,?,?) RETURNING *",[$order['lab_id'],$order['id'],...$window,$mode,$address,$contact])->fetch();
    foreach ($items as $item=>$id)
        query($db,'INSERT INTO fitting_items(lab_id,order_id,fitting_id,item_id,checkpoint) VALUES (?,?,?,?,?)',
            [$f['lab_id'],$order['id'],$f['id'],$item,$id]);
    $trip=$mode==='delivery'?fittingTrip($db,$user,$order,$f,false,$window):null;
    $risk=fittingTiming($db,$order,$f);
    fittingEvent($db,$user,$f,'planned','',$risk);
    return ['id'=>$f['id'],'outbound'=>$trip,'conflict'=>$risk,'revision'=>1];
}

function changeFittingDate(PDO $db,array $user,array $order,array $f,array $data,bool $cancel): array {
    requireValue(in_array($f['status'],['planned','packed'],true),'Примерка уже передана врачу.',409);
    $reason=text($data,'reason','Причина',300,true);
    $lab=$order['lab_id'];
    $trip=query($db,"SELECT r.* FROM logistics_requests r WHERE r.lab_id=? AND r.fitting_id=? AND r.kind='delivery'",
        [$lab,$f['id']])->fetch();
    if ($trip) {
        $package=logisticsShipments($db,$lab,$trip['id']);
        requireValue(in_array($trip['status'],['new','scheduled','failed'],true)&&count($package)===1&&$package[0]['state']==='origin',
            'Сначала верните упаковку из рейса.',409);
    }
    if ($cancel) {
        requireValue(canManageClinic($user),'Отмену подтверждает лаборатория.',403);
        if ($trip) {
            query($db,"UPDATE logistics_requests SET status='canceled' WHERE lab_id=? AND id=?",[$lab,$trip['id']]);
            recordLogisticsEvent($db,$user,$trip['id'],'canceled',$reason);
        }
        query($db,"UPDATE order_fittings SET status='canceled',revision=revision+1 WHERE lab_id=? AND id=?",[$lab,$f['id']]);
        fittingEvent($db,$user,$f,'canceled',$reason);
        return ['id'=>$f['id']];
    }
    $window=fittingDates($data);
    requireValue($window!==[$f['visit_date'],substr($f['window_from'],0,5),substr($f['window_to'],0,5)],'Выберите новое время.');
    $f=query($db,"UPDATE order_fittings SET visit_date=?,window_from=?,window_to=?,revision=revision+1
        WHERE lab_id=? AND id=? RETURNING *",[...$window,$lab,$f['id']])->fetch();
    if ($trip) moveVisitWindow($db,$user,$trip,$window,$reason);
    $risk=fittingTiming($db,$order,$f);
    fittingEvent($db,$user,$f,'moved',$reason,$risk);
    return ['id'=>$f['id'],'revision'=>$f['revision'],'conflict'=>$risk];
}

function fittingCheck(PDO $db,array $order,array $f,bool $seal): void {
    requireActiveProduction($order);
    $scope=[$order['lab_id'],$order['id']];
    $items=query($db,"SELECT a.item_id::text,t.finished_at,a.source_snapshot,i.input_kind,i.canceled_at,
        i.input_kind IN ('physical','both') AND NOT dental_samples_ready(i.lab_id,i.order_id,i.id) AS missing_sample
        FROM fitting_items a JOIN order_items i ON i.id=a.item_id JOIN production_tasks t ON t.id=a.checkpoint
        WHERE a.lab_id=? AND a.fitting_id=?",[$scope[0],$f['id']])->fetchAll();
    requireValue((bool)$items,'Состав примерки пуст.',409);
    if ($order['source']==='digital') requireReviewedCadForItems($db,$order,array_column($items,'item_id'));
    $sources=qualitySources($db,$scope);
    foreach ($items as $item) {
        requireValue($item['finished_at']&&!$item['canceled_at']&&!$item['missing_sample'],
            'Завершите выбранные операции и проверьте образцы.',409);
        $source=$sources[$item['item_id']];
        if ($f['mode']==='digital') requireValue(!empty($source['versions']),'Для цифровой примерки прикрепите и согласуйте файл каждого изделия.',409);
        if ($seal) query($db,'UPDATE fitting_items SET source_snapshot=? WHERE lab_id=? AND fitting_id=? AND item_id=?',
            [json_encode($source,JSON_THROW_ON_ERROR),$scope[0],$f['id'],$item['item_id']]);
        else requireValue(json_decode($item['source_snapshot'],true,16,JSON_THROW_ON_ERROR)==$source,
            'Исходники изменились. Проверьте упаковку повторно.',409);
    }
}

function fittingForTrip(PDO $db,array $order,array $trip): array {
    $f=query($db,'SELECT * FROM order_fittings WHERE lab_id=? AND order_id=? AND id=?',
        [$order['lab_id'],$order['id'],$trip['fitting_id']])->fetch();
    requireValue((bool)$f&&$f['mode']==='delivery','Примерка не найдена.',409);
    return $f;
}

function fittingDispatch(PDO $db,array $user,array $trip): void {
    $order=visibleOrder($db,$user,$trip['order_id']);
    $f=fittingForTrip($db,$order,$trip);
    requireValue($f['status']==='packed','Сначала пройдите промежуточный контроль и подтвердите упаковку.',409);
    fittingCheck($db,$order,$f,false);
}

function fittingDelivered(PDO $db,array $user,array $f,string $recipient): void {
    requireValue($f['status']==='packed','Упаковка для примерки ещё не готова.',409);
    query($db,"UPDATE order_fittings SET status='doctor',recipient=?,revision=revision+1 WHERE lab_id=? AND id=?",
        [$recipient,$f['lab_id'],$f['id']]);
    fittingEvent($db,$user,$f,'doctor',$recipient);
}

// Insert a separate zero-tariff operation directly after the fitted stage.
// Later operations cannot have started while this item awaited its fitting.
function fittingCorrection(PDO $db,array $user,array $order,array $f,array $step): void {
    $lab=$order['lab_id'];
    $scope=[$lab,$order['id'],$step['item_id']];
    $later=query($db,'SELECT id,started_at,finished_at FROM production_tasks WHERE lab_id=? AND order_id=? AND item_id=?
        AND position>? ORDER BY position DESC',[...$scope,$step['position']])->fetchAll();
    foreach ($later as $next) {
        requireValue(!$next['started_at']&&!$next['finished_at'],'Проверьте последовательность операций.',409);
        query($db,'UPDATE production_tasks SET position=position+1 WHERE lab_id=? AND id=?',[$lab,$next['id']]);
    }
    $tech=$step['technician_id']?query($db,"SELECT id,name FROM users WHERE lab_id=? AND id=? AND role='technician'
        AND disabled_at IS NULL",[$lab,$step['technician_id']])->fetch():null;
    $reason='После примерки · '.$f['comment'];
    $task=query($db,"INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,assignee,technician_id,planned_minutes,
        billing_unit,billing_rate,billing_included,labor_cost_hour,equipment_cost_hour,rework_of,rework_reason)
        VALUES (?,?,?,?,?,?,?,?,'minute',0,true,?,?,?,?) RETURNING id",
        [...$scope,$step['position']+1,$step['name'],$tech['name']??'',$tech['id']??null,$step['planned_minutes'],
            $step['labor_cost_hour'],$step['equipment_cost_hour'],$step['rework_of']??$step['id'],$reason])->fetchColumn();
    if ($step['outsourced']) query($db,"UPDATE production_tasks SET outsourced=true,billing_unit='fixed' WHERE lab_id=? AND id=?",
        [$lab,$task]);
    else query($db,'UPDATE production_tasks t SET work_code_id=prev.work_code_id FROM production_tasks prev
        WHERE t.lab_id=? AND t.id=? AND prev.lab_id=t.lab_id AND prev.id=t.rework_of AND prev.work_code_id IS NOT NULL',[$lab,$task]);
    query($db,'UPDATE fitting_items SET repeat_task=? WHERE lab_id=? AND fitting_id=? AND item_id=?',
        [$task,$lab,$f['id'],$step['item_id']]);
    query($db,'INSERT INTO production_quality_events(lab_id,order_id,item_id,checked_task,repeat_task,reason,author_id,source_snapshot)
        VALUES (?,?,?,?,?,?,?,?)',[...$scope,$step['id'],$task,$reason,$user['id'],$step['review_source']]);
    if ($tech) notify($db,$lab,'task','task:'.$task,'production',$order['id'],'account',$tech['id']);
}

function fittingComplete(PDO $db,array $user,array $order,array $f,string $note): void {
    requireValue($f['status']==='returning'&&$f['decision'],'Ожидается ответ врача.',409);
    $scope=[$order['lab_id'],$order['id']];
    $corrections=query($db,'SELECT t.*,a.source_snapshot AS review_source FROM fitting_items a
        JOIN production_tasks t ON t.id=a.checkpoint WHERE a.lab_id=? AND a.order_id=? AND a.fitting_id=?
        AND a.correction AND a.repeat_task IS NULL ORDER BY t.item_id',[...$scope,$f['id']])->fetchAll();
    requireValue(($f['decision']==='adjust')===(bool)$corrections,'Проверьте комплект возврата.',409);
    foreach ($corrections as $step) fittingCorrection($db,$user,$order,$f,$step);
    if ($corrections&&$order['status']!=='production') productionStatus($db,$user,$order,'production');
    query($db,"UPDATE order_fittings SET status='completed',revision=revision+1 WHERE lab_id=? AND id=?",[$scope[0],$f['id']]);
    fittingEvent($db,$user,$f,'received',$note);
}

function fittingTripCompleted(PDO $db,array $user,array $trip,array $input): void {
    $order=visibleOrder($db,$user,$trip['order_id']);
    $f=fittingForTrip($db,$order,$trip);
    if ($trip['kind']==='pickup') {
        requireValue(canManageClinic($user),'Приёмку подтверждает лаборатория.',403);
        fittingComplete($db,$user,$order,$f,'Принято от курьера · '.$trip['courier']);
    } else fittingDelivered($db,$user,$f,text($input,'recipient','Получатель',140,true));
}

function fittingFeedback(PDO $db,array $user,array $order,array $f,array $data): array {
    requireValue($f['status']==='doctor','Изделия ещё не переданы врачу или решение уже принято.',409);
    $decision=$data['decision']??'';
    requireValue(in_array($decision,['fits','adjust'],true),'Укажите результат примерки.');
    $comment=text($data,'comment','Комментарий врача',450,$decision==='adjust');
    $name=canManageClinic($user)?text($data,'reported_by','Кто сообщил результат',100,true):$order['doctor'];
    $lab=$order['lab_id'];
    if ($decision==='adjust') {
        $items=$data['item_ids']??null;
        requireValue(is_array($items)&&array_is_list($items)&&count($items)>=1&&count($items)<=20,'Укажите изделия для корректировки.');
        foreach ($items as $item) {
            requireValue(is_string($item)&&query($db,'UPDATE fitting_items SET correction=true WHERE lab_id=? AND fitting_id=?
                AND item_id::text=? AND NOT correction RETURNING item_id',[$lab,$f['id'],$item])->fetchColumn(),
                'Проверьте перечень изделий.');
        }
    }
    $f=query($db,"UPDATE order_fittings SET decision=?,comment=?,status='returning',revision=revision+1
        WHERE lab_id=? AND id=? RETURNING *",[$decision,$comment,$lab,$f['id']])->fetch();
    fittingEvent($db,$user,$f,'feedback',$name.' · '.($decision==='fits'?'Подходит':'Нужна корректировка'));
    $pickup=$f['mode']==='delivery'?fittingTrip($db,$user,$order,$f,true,fittingDates($data)):null;
    if ($f['mode']==='digital') fittingComplete($db,$user,$order,$f,'Цифровая примерка завершена');
    return ['id'=>$f['id'],'pickup'=>$pickup];
}

function fittingWrite(PDO $db,array $user,string $action,array $data): array {
    $order=fittingScope($db,$user,$data['order_id']??null);
    requireValue(journalPilot($db,$user)||$action!=='fitting-new','Назначение примерок доступно в пилотной лаборатории.',403);
    if ($action==='fitting-new') return scheduleFitting($db,$user,$order,$data);
    $lab=$user['lab_id'];
    $f=query($db,'SELECT * FROM order_fittings WHERE lab_id=? AND order_id=? AND id=?',
        [$lab,$order['id'],id($data['id']??null)])->fetch();
    requireValue((bool)$f,'Примерка не найдена.',404);
    requireValue((int)$f['revision']===($data['revision']??null),'Примерка изменилась. Обновите наряд.',409);
    if ($action==='fitting-move'||$action==='fitting-cancel')
        return changeFittingDate($db,$user,$order,$f,$data,$action==='fitting-cancel');
    if ($action==='fitting-feedback') return fittingFeedback($db,$user,$order,$f,$data);
    requireValue(canManageClinic($user),'Передачу подтверждает лаборатория.',403);
    if ($action==='fitting-pack') {
        owner($user);
        requireValue($f['status']==='planned'&&($data['checked']??false)===true,'Подтвердите готовность всего комплекта.',409);
        fittingCheck($db,$order,$f,true);
        $f=query($db,"UPDATE order_fittings SET status='packed',revision=revision+1 WHERE lab_id=? AND id=? RETURNING *",
            [$lab,$f['id']])->fetch();
        fittingEvent($db,$user,$f,'packed',$f['mode']==='digital'?'Проверены файлы':'Упаковка на примерку');
        if ($f['mode']==='digital') fittingDelivered($db,$user,$f,$order['doctor']);
    } elseif ($action==='fitting-handoff'&&$f['mode']==='self') {
        fittingCheck($db,$order,$f,false);
        fittingDelivered($db,$user,$f,text($data,'recipient','Получатель',140,true));
    } elseif ($action==='fitting-receive'&&$f['mode']==='self') {
        fittingComplete($db,$user,$order,$f,text($data,'sender','Кто вернул изделия',140,true));
    } else throw new RequestError('Выберите действие для текущего способа передачи.',409);
    return ['id'=>$f['id']];
}
