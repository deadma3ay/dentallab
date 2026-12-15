<?php
declare(strict_types=1);
require_once __DIR__.'/samples.php';

function logisticsNext(array $request): array {
    if (!empty($request['branch_check'])) {
        return match($request['status']) {
            'on_way'=>($request['order_status']??null)==='canceled'&&$request['kind']!=='return'?['canceled']:['failed'],
            default=>!empty($request['fitting_id'])?[]:['canceled'],
        };
    }
    if (!empty($request['fitting_id'])) {
        return match ($request['status']) {
            'new','failed'=>['scheduled'],'scheduled'=>['on_way'],
            'on_way'=>[$request['kind']==='pickup'?'picked_up':'completed','failed'],
            'picked_up'=>['completed'],default=>[],
        };
    }
    if (($request['order_status']??null)==='canceled'&&$request['kind']!=='return') {
        return match ($request['status']) {'picked_up'=>['completed'],'on_way'=>['canceled'],default=>[]};
    }
    return match ($request['status']) {
        'new'=>['scheduled','canceled'],
        'scheduled'=>['on_way','canceled'],
        'on_way'=>[$request['kind']==='pickup'?'picked_up':'completed','failed'],
        'picked_up'=>['completed'],
        'failed'=>['scheduled','canceled'],
        default=>[],
    };
}

function logisticsRecord(PDO $db, array $user, string $requestId): array {
    $params = [$user['lab_id'],$requestId];
    $filter = '';
    if ($user['clinic_id']) {
        $filter = ' AND r.clinic_id=?';
        $params[] = $user['clinic_id'];
    }
    if ($doctor=$user['clinic_doctor_id']??null) {
        $filter.=' AND (CASE WHEN r.order_id IS NULL THEN r.requested_doctor_id ELSE o.doctor_id END)=?';
        $params[]=$doctor;
    }
    if ($user['role']==='courier') {
        $filter .= ' AND r.courier_id=?';
        $params[]=$user['id'];
    }
    $record = query($db,"SELECT r.*,c.name AS clinic,o.status AS order_status,
        EXISTS(SELECT 1 FROM dental_branch_visit_checks v WHERE v.lab_id=r.lab_id AND v.request_id=r.id) AS branch_check,
        COALESCE(r.kind='delivery' AND (r.fitting_id IS NOT NULL OR o.handover_mode='delivery'),false) AS receipt_required,
        (SELECT f.status FROM order_fittings f WHERE f.lab_id=r.lab_id AND f.id=r.fitting_id) AS fitting_status
        FROM logistics_requests r
        JOIN clinics c ON r.lab_id=c.lab_id AND r.clinic_id=c.id
        LEFT JOIN orders o ON o.lab_id=r.lab_id AND o.id=r.order_id WHERE r.lab_id=? AND r.id=? $filter",
        $params)->fetch();
    requireValue((bool)$record,'Заявка не найдена.',404);
    $record['branch']=$record['branch_snapshot']?json_decode($record['branch_snapshot'],true,8,JSON_THROW_ON_ERROR):null;
    unset($record['branch_snapshot']);
    return $record;
}

function cancelPendingOrderVisits(PDO $db,array $user,string $order): void {
    $lab=$user['lab_id'];
    requireValue(!query($db,"SELECT 1 FROM logistics_requests r JOIN logistics_shipments s
        ON s.lab_id=r.lab_id AND s.request_id=r.id WHERE r.lab_id=? AND r.order_id=? AND r.kind<>'return'
        AND r.status IN ('new','scheduled','failed') AND s.state IN ('received','courier') LIMIT 1",
        [$lab,$order])->fetchColumn(),'Сначала разберите частично переданные отправления.',409);
    $canceled=query($db,"UPDATE logistics_requests SET status='canceled' WHERE lab_id=? AND order_id=? AND kind<>'return'
        AND status IN ('new','scheduled','failed') RETURNING id",[$lab,$order])->fetchAll(PDO::FETCH_COLUMN);
    foreach($canceled as $request) {
        releaseDeliveryPositions($db,$lab,$request);
        recordLogisticsEvent($db,$user,$request,'canceled','Отменён связанный заказ');
    }
}

function recordLogisticsEvent(PDO $db,array $user,string $request,string $status,string $note): void {
    $lab=$user['lab_id'];
    $event=query($db,'INSERT INTO logistics_events(lab_id,request_id,author_id,status,note) VALUES (?,?,?,?,?) RETURNING id',
        [$lab,$request,$user['id'],$status,$note])->fetchColumn();
    $notice=in_array($status,['new','scheduled','picked_up','completed','failed','rescheduled'],true);
    $replan=in_array($status,['new','canceled','rescheduled','on_way','arrived','picked_up','completed','failed','routing_delay'],true);
    if ($notice||$replan) {
        $visit=query($db,'SELECT clinic_id,visit_date,local_intake,fitting_id,kind FROM logistics_requests WHERE lab_id=? AND id=?',[$lab,$request])->fetch();
        if ($visit['local_intake']) return;
        // The fitting event already notifies the clinic and lab about the same change.
        if ($visit['fitting_id']&&($status==='new'||$status==='completed'||
            ($status==='rescheduled'&&$visit['kind']==='delivery'))) $notice=false;
        if ($notice) notify($db,$lab,'logistics_'.$status,'visit:'.$event,'logistics',$request,'both',$visit['clinic_id'],$user['id']);
        if (in_array($status,['new','failed','rescheduled','routing_delay'],true))
            notify($db,$lab,'logistics_'.$status,'visit:'.$event,'logistics',$request,'dispatchers',null,$user['id']);
        if ($replan) queueRouteReplan($db,$lab,$visit['visit_date'],$status);
    }
}

function visitWindow(array $data): array {
    $date=optionalDate($data,'visit_date','Дата визита');
    requireValue($date!==null,'Укажите дату визита.');
    $from=text($data,'window_from','Время с',5,true);
    $to=text($data,'window_to','Время до',5,true);
    $time='/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';
    requireValue(preg_match($time,$from)===1&&preg_match($time,$to)===1&&$to>$from,'Укажите корректное окно визита.');
    return [$date,$from,$to];
}

function rescheduleVisit(PDO $db,array $user,array $data): array {
    routePlanner($user);
    $current=logisticsRecord($db,$user,id($data['id']??null));
    requireValue(!$current['fitting_id']||$current['kind']==='pickup','Перенесите примерку в карточке наряда.',409);
    requireValue(in_array($current['status'],['new','scheduled','failed'],true)&&
        ($current['order_status']!=='canceled'||$current['kind']==='return'),'Визит нельзя перенести в этом статусе.',409);
    [$date,$from,$to]=visitWindow($data);
    requireValue([$date,$from,$to]!==[$current['visit_date'],substr($current['window_from'],0,5),substr($current['window_to'],0,5)],
        'Выберите другое окно визита.');
    $note=text($data,'note','Причина переноса',350,true);
    moveVisitWindow($db,$user,$current,[$date,$from,$to],$note);
    return ['id'=>$current['id']];
}

function moveVisitWindow(PDO $db,array $user,array $current,array $window,string $note): void {
    [$date,$from,$to]=$window;
    $state=$current['courier']!==''?'scheduled':'new';
    query($db,'UPDATE logistics_requests SET status=?,visit_date=?,window_from=?,window_to=?,arrived_at=NULL,route_delay_until=NULL,route_position=NULL,
        route_stop_id=NULL,route_stop_from=NULL,route_stop_to=NULL
        WHERE lab_id=? AND id=?',[$state,$date,$from,$to,$user['lab_id'],$current['id']]);
    recordLogisticsEvent($db,$user,$current['id'],'rescheduled',
        $current['visit_date'].' '.substr($current['window_from'],0,5).'–'.substr($current['window_to'],0,5).
        ' → '.$date.' '.$from.'–'.$to.' · '.$note);
    if ($date!==$current['visit_date']) queueRouteReplan($db,$user['lab_id'],$current['visit_date'],'rescheduled');
}

function logisticsRead(PDO $db, array $user, string $action, array $params): array {
    $lab = $user['lab_id'];
    if ($action === 'logistics-item') {
        $record = logisticsRecord($db,$user,id($params['id'] ?? null));
        if ($record['branch_check']&&canManageClinic($user)) $record['branch_change']=visitBranchChange($db,$record);
        unset($record['branch_confirmation']);
        $record['next'] = $user['role']==='owner' ? logisticsNext($record) : [];
        $record['events'] = query($db,'SELECT e.status,e.note,e.created_at,u.name AS author FROM logistics_events e
            JOIN users u ON e.author_id=u.id WHERE e.lab_id=? AND e.request_id=? ORDER BY e.id DESC',[$lab,$record['id']])->fetchAll();
        if (!canManageClinic($user)) foreach ($record['events'] as $index=>$event) {
            if (in_array($event['status'],['branch_confirmed','branch_updated'],true)) $record['events'][$index]['note']='';
        }
        if ($record['position_delivery']) $record['positions']=query($db,'SELECT i.name,i.quantity,i.unit,i.teeth,d.shipment_id
            FROM delivery_items d JOIN order_items i ON i.lab_id=d.lab_id AND i.order_id=d.order_id AND i.id=d.item_id
            WHERE d.lab_id=? AND d.request_id=? ORDER BY d.item_id',[$lab,$record['id']])->fetchAll();
        $record['shipments']=logisticsShipments($db,$lab,$record['id']);
        if (!canManageClinic($user)) foreach ($record['shipments'] as $index=>$shipment) {
            unset($record['shipments'][$index]['incident'],$record['shipments'][$index]['custody_revision']);
        }
        if (canManageClinic($user)) {
            $record['incidents']=shipmentIncidentHistory($db,$record);
            $record['courier_handoffs']=query($db,"SELECT m.step,m.marked_at,m.received_at,m.revision,u.name AS courier,
                m.details->>'recipient' AS recipient,m.details->'shipment_ids' AS packages,
                m.conflict IS NOT NULL AS disputed,m.closed_at
                FROM courier_marks m JOIN users u ON u.lab_id=m.lab_id AND u.id=m.courier_id
                WHERE m.lab_id=? AND m.visit_id=? AND m.step IN ('collect','deliver') ORDER BY m.received_at DESC",
                [$lab,$record['id']])->fetchAll();
            foreach ($record['courier_handoffs'] as &$mark)
                $mark['packages']=json_decode($mark['packages']??'[]',true,4,JSON_THROW_ON_ERROR);
            unset($mark);
        }
        if ($record['kind']==='pickup'&&!canManageClinic($user)) {
            $record['already_linked']=(bool)query($db,'SELECT 1 FROM sample_assignments WHERE lab_id=? AND request_id=? LIMIT 1',
                [$lab,$record['id']])->fetchColumn();
        }
        if ($record['kind']==='pickup'&&canManageClinic($user)) {
            $record['linked_samples']=query($db,"SELECT a.shipment_id,o.id,o.number,s.number AS place,
                    (SELECT string_agg(concat_ws(' · ',i.name,NULLIF(i.teeth,'')),', ' ORDER BY i.id)
                     FROM sample_items b JOIN order_items i ON i.lab_id=b.lab_id AND i.order_id=b.order_id AND i.id=b.item_id
                     WHERE b.lab_id=a.lab_id AND b.order_id=a.order_id AND b.shipment_id=a.shipment_id AND b.replaced_at IS NULL) AS units
                FROM sample_assignments a
                JOIN orders o ON o.lab_id=a.lab_id AND o.id=a.order_id
                JOIN logistics_shipments s ON s.lab_id=a.lab_id AND s.id=a.shipment_id
                WHERE a.lab_id=? AND a.request_id=? AND a.withdrawn_at IS NULL ORDER BY s.number",[$lab,$record['id']])->fetchAll();
        }
        $record['shipment_events']=query($db,'SELECT e.id,e.action,e.created_at,e.holder_name,s.number,u.name AS author
            FROM logistics_shipment_events e JOIN logistics_shipments s
            ON s.lab_id=e.lab_id AND s.request_id=e.request_id AND s.id=e.shipment_id
            JOIN users u ON u.lab_id=e.lab_id AND u.id=e.author_id WHERE e.lab_id=? AND e.request_id=? ORDER BY e.id DESC',
            [$lab,$record['id']])->fetchAll();
        return $record;
    }
    $filter = '';
    $values = [$lab];
    if ($user['clinic_id']) {
        $filter = ' AND r.clinic_id=?';
        $values[] = $user['clinic_id'];
    }
    if ($doctor=$user['clinic_doctor_id']??null) {
        $filter.=' AND (CASE WHEN r.order_id IS NULL THEN r.requested_doctor_id ELSE o.doctor_id END)=?';
        $values[]=$doctor;
    }
    if (isset($params['order'])) {
        $order = visibleOrder($db,$user,$params['order']);
        $filter .= ' AND (r.order_id=? OR EXISTS(SELECT 1 FROM sample_assignments a
            WHERE a.lab_id=r.lab_id AND a.request_id=r.id AND a.order_id=?))';
        $values[] = $order['id'];
        $values[] = $order['id'];
    }
    $incidents=canManageClinic($user)?'(SELECT count(*) FROM shipment_incidents x WHERE x.lab_id=r.lab_id
        AND x.request_id=r.id AND x.closed_at IS NULL)':'0::bigint';
    if (isset($params['check_branch'])) {
        manageClinic($user);
        $filter.=' AND v.branch_id=?';
        $values[]=id($params['check_branch']);
    }
    $limit='LIMIT 100';
    $sort='branch_check DESC,open_incidents DESC,visit_date DESC,window_from,created_at DESC,r.id';
    // Filter the full permitted register. Keep the unpaged API for existing clients.
    if (isset($params['page'])) {
        $page=countValue($params['page'],100000);
        $limit='LIMIT 51 OFFSET '.(($page-1)*50);
    }
    $term=text($params,'q','Поиск',160);
    if ($term!=='') {
        $target="concat_ws(' ',c.name,r.branch_snapshot->>'name',r.address,r.courier,o.number,left(r.id::text,8))";
        foreach (preg_split('/[\s№]+/u',$term,8,PREG_SPLIT_NO_EMPTY) as $word) {
            $filter.=" AND strpos(replace(dental_fold($target),'ё','е'),replace(dental_fold(?),'ё','е'))>0";
            $values[]=$word;
        }
    }
    $kind=text($params,'kind','Тип визита',16);
    if ($kind==='local') $filter.=' AND r.local_intake';
    elseif ($kind!=='') {
        requireValue(in_array($kind,['delivery','return','pickup'],true),'Проверьте тип визита.');
        $filter.=' AND NOT r.local_intake AND r.kind=?';
        $values[]=$kind;
    }
    $status=text($params,'status','Статус',16);
    if ($status!=='') {
        requireValue(in_array($status,['new','scheduled','on_way','picked_up','completed','failed','canceled'],true),'Проверьте статус визита.');
        $filter.=' AND r.status=?';
        $values[]=$status;
    }
    $assignment=text($params,'assignment','Курьер',16);
    if ($assignment!=='') {
        requireValue(in_array($assignment,['assigned','unassigned'],true),'Проверьте назначение курьера.');
        $filter.=' AND NOT r.local_intake AND '.($assignment==='assigned'?"(r.courier_id IS NOT NULL OR r.courier<>'')":"r.courier_id IS NULL AND r.courier=''");
    }
    $start=optionalDate($params,'start','С даты');
    $end=optionalDate($params,'end','По дату');
    requireValue(!$start||!$end||$start<=$end,'Проверьте период визита.');
    if ($start) { $filter.=' AND r.visit_date>=?'; $values[]=$start; }
    if ($end) { $filter.=' AND r.visit_date<=?'; $values[]=$end; }
    if ($day=optionalDate($params,'route_day','Дата маршрута')) {
        $filter.=" AND r.visit_date=? AND NOT r.local_intake AND r.status<>'canceled'";
        $values[]=$day;
        $sort='window_from,window_to,r.id';
    }
    return query($db,"SELECT r.*,v.request_id IS NOT NULL AS branch_check,r.branch_snapshot->>'name' AS branch_name,c.name AS clinic,o.number AS order_number,
        $incidents AS open_incidents,
        (SELECT count(*) FROM logistics_shipments s WHERE s.lab_id=r.lab_id AND s.request_id=r.id AND NOT EXISTS(
            SELECT 1 FROM sample_assignments a WHERE a.lab_id=s.lab_id AND a.shipment_id=s.id AND a.withdrawn_at IS NOT NULL))
            AS shipment_count FROM logistics_requests r
        LEFT JOIN dental_branch_visit_checks v ON v.lab_id=r.lab_id AND v.request_id=r.id
        JOIN clinics c ON r.lab_id=c.lab_id AND r.clinic_id=c.id
        LEFT JOIN orders o ON o.lab_id=r.lab_id AND o.id=r.order_id
        WHERE r.lab_id=? $filter ORDER BY $sort $limit",$values)->fetchAll();
}

function logisticsWrite(PDO $db, array $user, string $action, array $data,bool $replan=true,?string $pickupChannel=null): array {
    $lab = $user['lab_id'];
    $note = '';
    if ($action === 'logistics-new') {
        if ($pickupChannel!==null) requireSubscriptionWrite($db,$user,$action,$data);
        $orderId = ($data['order_id'] ?? '') === '' ? null : id($data['order_id']);
        $requester=$orderId===null?($user['clinic_doctor_id']??null):null;
        if ($requester) {
            requireValue(journalPilot($db,$user),'Для забора выберите свой заказ.',403);
            requireValue(($data['doctor_id']??$requester)===$requester,'Забор можно запросить только для себя.',403);
            orderDoctor($db,$lab,$user['clinic_id'],['doctor_id'=>$requester]);
        }
        $order = $orderId ? visibleOrder($db,$user,$orderId) : null;
        $clinic = $user['clinic_id'] ?? ($order['clinic_id'] ?? id($data['clinic'] ?? null));
        requireValue((bool)query($db,'SELECT 1 FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetchColumn(),'Клиника не найдена.',404);
        $kind = text($data,'kind','Тип заявки',20,true);
        $target=$kind==='delivery'&&$order?resultPoint($order):null;
        $snapshot=$order['branch_snapshot']??null;
        if ($target) {
            $branch=$target;
            $snapshot=isset($target['id'])?json_encode($target,JSON_THROW_ON_ERROR):null;
            requireValue(empty($data['branch'])||$data['branch']===($target['id']??null),
                'Для выдачи согласована другая точка. Сверьте адрес в наряде.',409);
            requireValue(!isset($data['address'])||text($data,'address','Адрес',240)===$target['address'],
                'Адрес не совпадает с согласованной точкой выдачи.',409);
        } elseif ($snapshot) {
            $branch=json_decode($snapshot,true,8,JSON_THROW_ON_ERROR);
            requireValue(($data['branch']??'')===''||$data['branch']===$branch['id'],'У заказа уже указан филиал.',409);
        } else {
            $branch=selectClinicBranch($db,$lab,$clinic,$data['branch']??null);
            $snapshot=$branch?json_encode($branch,JSON_THROW_ON_ERROR):null;
        }
        requireValue(in_array($kind,['pickup','delivery','return'],true),'Выберите тип заявки.');
        if ($user['clinic_id']) requireValue($kind==='pickup','В кабинете клиники можно запросить забор.',403);
        requireValue(($order['status']??null)!=='canceled'||$kind==='return','По отменённому заказу можно оформить возврат.',409);
        $returns=[];
        if ($kind==='pickup'&&$order&&officePhysicalOrder($order))
            requireValue(!orderSamples($db,$order),'Слепки уже указаны в наряде. Проверьте раздел «Слепки и модели».',409);
        if ($kind==='return'&&$order&&($order['handover_mode']||officePhysicalOrder($order))&&($samples=orderSamples($db,$order))
            &&($order['status']==='canceled'||array_filter($samples,fn($s)=>$s['only_canceled']))) {
            $returns=pendingSampleReturns($db,$order);
            requireValue($returns&&!array_filter($samples,fn($s)=>$s['state']==='courier'),
                'Сначала примите все забранные места. Проверьте уже оформленные возвраты.',409);
            $returns=array_slice($returns,0,20);
        } elseif ($order&&$order['status']==='canceled') {
            requireValue((bool)query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=? AND kind='pickup'
                AND status IN ('picked_up','completed') LIMIT 1",[$lab,$orderId])->fetchColumn(),'Забор по заказу ещё не подтверждён.',409);
            requireValue(!query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=? AND kind='return'
                AND status<>'canceled' LIMIT 1",[$lab,$orderId])->fetchColumn(),'Возврат уже оформлен.',409);
        }
        $positionDelivery=$kind==='delivery'&&($order['planned_production']??false);
        $items=$positionDelivery?deliverySelection($db,$order,$data):[];
        $mapped=$positionDelivery&&($order['handover_mode']??null)==='delivery';
        if (!$positionDelivery&&$kind==='delivery'&&$order) {
            if ($order['warranty'])
                requireValue(in_array($order['status'],['ready','transferred'],true),'Доставка доступна после контроля качества.',409);
            requireValue(!query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=? AND kind='delivery'
                AND status<>'canceled' LIMIT 1",[$lab,$orderId])->fetchColumn(),'Доставка уже создана.',409);
        }
        [$visit,$from,$to]=visitWindow($data);
        $address=$branch['address']??text($data,'address','Адрес',240,true);
        $contact=text($data,'contact','Контакт',200);
        if ($contact==='') $contact=$branch?branchContact($branch):'';
        requireValue($contact!=='','Укажите контакт на точке.');
        if ($target&&!isset($target['id'])) requireValue($contact===$target['contact'],
            'Проверьте согласованный контакт получателя.',409);
        $reviewed=array_key_exists('pickup_review',$data);
        if ($reviewed) {
            $review=$data['pickup_review'];
            requireValue($kind==='pickup'&&is_array($review)&&($review['ready']??null)===true,
                'Подтвердите готовность всех мест к началу окна.');
            requireValue(($review['date']??null)===$visit&&($review['from']??null)===$from&&($review['to']??null)===$to&&
                ($review['count']??null)===countValue($data['shipment_count']??null,20),
                'Число мест или время изменилось. Проверьте заявку ещё раз.',409);
            requireValue(pickupWindowOpen(['date'=>$visit,'to'=>$to]),'Окно забора прошло. Выберите другое время.',409);
            requireValue(($branch['id']??null)===($review['branch']??null)&&text($data,'address','Адрес',240,true)===$address,
                'Адрес забора изменился. Обновите страницу и проверьте заявку.',409);
            if ($branch&&!($order['branch_snapshot']??null)) {
                $revision=query($db,'SELECT revision FROM clinic_branches WHERE lab_id=? AND clinic_id=? AND id=? AND active',
                    [$lab,$clinic,$branch['id']])->fetchColumn();
                requireValue($revision!==false&&($review['revision']??null)===(int)$revision,
                    'Филиал изменился. Обновите страницу и проверьте контакт, адрес и время.',409);
            }
            requireValue(text($data,'contact','Контакт',200,true)===$contact,'Проверьте контакт на точке.');
        }
        if ($reviewed||$pickupChannel!==null) {
            $note='Подтверждена готовность всех мест к забору с '.$from.' '.date('d.m.Y',strtotime($visit)).'.';
        }
        $courierNote=text($data,'comment','Комментарий для курьера',500);
        $status = 'new';
        $request = query($db,'INSERT INTO logistics_requests(lab_id,clinic_id,order_id,kind,address,contact,visit_date,window_from,window_to,comment,branch_snapshot,position_delivery,pickup_channel,strict_handoff,requested_doctor_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,(SELECT journal_enabled FROM labs WHERE id=?),?) RETURNING id',[$lab,$clinic,$orderId,$kind,$address,$contact,$visit,$from,$to,
                $reviewed||$courierNote!==''?$courierNote:($branch['courier_note']??''),$snapshot,$positionDelivery?'true':'false',$pickupChannel,$lab,$requester])->fetchColumn();
        if ($returns) {
            $data=['shipment_count'=>count($returns),'shipment_contents'=>array_map(
                fn($s)=>'Возврат · '.strtoupper(substr($s['id'],0,8)),$returns)];
            query($db,'UPDATE logistics_requests SET strict_handoff=true WHERE lab_id=? AND id=?',[$lab,$request]);
        } elseif ($mapped) {
            // Never send work details, teeth or prices to the driver.
            $labels=[];
            foreach ($items as $item) $labels[]='Наряд № '.$order['number'].' · изделие '.$item;
            $data=['shipment_count'=>count($items),'shipment_contents'=>$labels];
            query($db,'UPDATE logistics_requests SET strict_handoff=true WHERE lab_id=? AND id=?',[$lab,$request]);
        }
        createLogisticsShipments($db,$lab,$request,$kind,$data);
        foreach ($returns as $index=>$sample) query($db,'UPDATE logistics_shipments SET return_sample_id=?
            WHERE lab_id=? AND request_id=? AND number=?',[$sample['id'],$lab,$request,$index+1]);
        if (!$target&&$orderId&&$snapshot&&!$order['branch_snapshot'])
            query($db,'UPDATE orders SET branch_snapshot=? WHERE lab_id=? AND id=?',[$snapshot,$lab,$orderId]);
        if ($positionDelivery) {
            $packages=$mapped?logisticsShipments($db,$lab,$request):[];
            foreach($items as $index=>$item) query($db,'INSERT INTO delivery_items(lab_id,request_id,order_id,item_id,shipment_id)
                VALUES (?,?,?,?,?)',[$lab,$request,$orderId,$item,$mapped?$packages[$index]['id']:null]);
            if (!$target) $order['branch_snapshot']=$snapshot;
            syncPositionDeliveryDraft($db,$order);
        } elseif ($orderId&&$kind==='delivery') {
            query($db,'UPDATE orders SET delivery_draft=NULL WHERE lab_id=? AND id=?',[$lab,$orderId]);
        }
        recordLogisticsEvent($db,$user,$request,$status,$note);
        return ['id'=>$request];
    }
    if ($action==='logistics-status'&&($data['status']??null)==='scheduled'&&!empty($data['courier_id'])) routePlanner($user);
    else owner($user);
    $request=id($data['id']??null);
    $current=logisticsRecord($db,$user,$request);
    if ($action==='logistics-shipment-dispatch') {
        requireValue(!$current['branch_check'],'Перед погрузкой сверьте изменения филиала.',409);
        if ($current['fitting_id']) fittingDispatch($db,$user,$current);
        requireValue($current['strict_handoff'] && $current['kind']!=='pickup' && $current['status']==='scheduled'
            && ($current['order_status']!=='canceled'||$current['kind']==='return'),'Погрузка недоступна.',409);
        requireValue(($data['courier_id']??null)===$current['courier_id'] && ($data['courier']??null)===$current['courier'],
            'Курьер изменился. Проверьте получателя груза.',409);
        requireValue(!empty($data['shipment_ids']),'Выберите фактически переданные места.');
        checkShipmentCourier($db,$user,$current,$current['courier_id'],$current['courier']);
        moveLogisticsShipments($db,$user,$current,'dispatch',$data['shipment_ids']);
        return ['id'=>$request];
    }
    if ($action==='logistics-shipment-accept') {
        requireValue($current['kind']==='pickup'&&in_array($current['status'],['on_way','picked_up','failed','scheduled'],true),
            'Для этой заявки приёмка недоступна.',409);
        $status=advanceLogistics($db,$user,$current,'completed','',$data['shipment_ids']??null);
        return ['id'=>$request,'status'=>$status];
    }
    if ($action==='logistics-shipment-return') {
        requireValue($current['kind']!=='pickup'&&(in_array($current['status'],['failed','canceled','scheduled'],true)||
            ($current['status']==='on_way'&&$current['order_status']==='canceled')),
            'Возврат отправлений в лабораторию недоступен.',409);
        moveLogisticsShipments($db,$user,$current,'return_to_lab',$data['shipment_ids']??null);
        return ['id'=>$request];
    }
    $status=text($data,'status','Статус',20,true);
    $note=text($data,'note','Причина',500,$status==='failed');
    requireValue(in_array($status,logisticsNext($current),true),'Этот переход недоступен.',409);
    if ($status==='scheduled') {
        $courier=($data['courier_id']??'')!==''?courierAccount($db,$lab,$data['courier_id'],true):null;
        $name=$courier['name']??text($data,'courier','Курьер',100,true);
        assignLogisticsCourier($db,$user,$current,$courier['id']??null,$name);
    }
    $result=advanceLogistics($db,$user,$current,$status,$note,$data['shipment_ids']??null,$data);
    if ($status==='scheduled'&&$replan)
        queueRouteReplan($db,$lab,$current['visit_date'],'scheduled');
    return ['id'=>$request,'status'=>$result];
}

function assignLogisticsCourier(PDO $db,array $user,array $visit,?string $courier,string $name): void {
    checkShipmentCourier($db,$user,$visit,$courier,$name);
    query($db,'UPDATE logistics_requests SET courier=?,courier_id=?,route_position=NULL,arrived_at=NULL,route_delay_until=NULL,
        route_stop_id=NULL,route_stop_from=NULL,route_stop_to=NULL WHERE lab_id=? AND id=?',
        [$name,$courier,$user['lab_id'],$visit['id']]);
}

function advanceLogistics(PDO $db,array $user,array $current,string $status,string $note,mixed $selected=null,array $input=[]): string {
    $lab=$user['lab_id'];
    requireValue(empty($current['branch_check'])||in_array($status,['canceled','failed'],true)||
        ($status==='completed'&&$current['kind']==='pickup'),'Филиал изменился. Сначала сверьте данные визита.',409);
    if ($status==='canceled') foreach(logisticsShipments($db,$lab,$current['id']) as $shipment)
        requireValue(!in_array($shipment['state'],['received','courier'],true),
            'Сначала разберите отправления, уже переданные по заявке.',409);
    if ($status==='on_way'&&$current['kind']!=='pickup') {
        checkShipmentCourier($db,$user,$current,$current['courier_id'],$current['courier']);
        if ($current['strict_handoff']) {
            $places=logisticsShipments($db,$lab,$current['id']);
            requireValue(array_filter($places,static fn($s)=>$s['state']==='courier'&&!$s['incident'])||
                !array_filter($places,static fn($s)=>$s['incident']),'Доступных к передаче мест нет. Сначала разберите инцидент.',409);
            requireValue($places && !array_diff(array_column($places,'state'),['courier','received'])
                && in_array('courier',array_column($places,'state'),true),
                'Сначала подтвердите погрузку всех мест в лаборатории.',409);
        } else moveLogisticsShipments($db,$user,$current,'dispatch');
    }
    if ($status==='picked_up'&&!moveLogisticsShipments($db,$user,$current,'collect',$selected)) return $current['status'];
    if ($status==='completed') {
        $done=moveLogisticsShipments($db,$user,$current,$current['kind']==='pickup'?'accept':'deliver',$selected);
        if (!empty($current['fitting_id'])) {
            requireValue($done,'Подтвердите весь комплект примерки.',409);
            fittingTripCompleted($db,$user,$current,$input);
        } elseif ($current['receipt_required']??false) {
            requireValue(is_array($selected)&&count($selected)>0,'Отметьте фактически вручённые места.');
            $order=visibleOrder($db,$user,$current['order_id']);
            $mapped=query($db,'SELECT item_id::text FROM delivery_items WHERE lab_id=? AND request_id=? AND order_id=?
                AND released_at IS NULL AND shipment_id=ANY(?::uuid[])',
                [$lab,$current['id'],$order['id'],'{'.implode(',',$selected).'}'])->fetchAll(PDO::FETCH_COLUMN);
            requireValue(count($mapped)===count($selected),'Проверьте состав упаковки.',409);
            recordHandoff($db,$user,$order,['item_ids'=>$mapped,'recipient'=>$input['recipient']??null,'handed_on'=>journalToday()]);
        }
        if (!$done) return $current['status'];
    }
    query($db,'UPDATE logistics_requests SET status=? WHERE lab_id=? AND id=?',[$status,$lab,$current['id']]);
    if (empty($current['fitting_id'])&&$current['kind']==='delivery'&&$current['order_id']&&in_array($status,['on_way','completed','canceled'],true)) {
        $order=visibleOrder($db,$user,$current['order_id']);
        if ($current['position_delivery']) {
            advancePositionDelivery($db,$user,$order,$current,$status);
        } elseif ($order['planned_production']) {
            requireValue($status==='canceled','Отмените эту заявку и создайте доставку по проверенным позициям.',409);
            syncPositionDeliveryDraft($db,$order,$current);
        } elseif ($order['warranty']||(!$order['handover_mode']&&in_array($order['status'],['ready','transferred'],true))) {
            if ($status==='canceled') {
                if (in_array($order['status'],['ready','transferred'],true)) {
                    restoreDeliveryDraft($db,$order,$current);
                }
            } else {
                $next=$status==='on_way'?'transferred':'delivered';
                if (!$order['warranty']&&$status==='completed'&&$order['status']==='ready') {
                    // A visit scheduled before production finished can have
                    // departed before QC. Closing it still records both steps.
                    productionStatus($db,$user,$order,'transferred');
                    $order['status']='transferred';
                }
                if ($order['status']!==$next) {
                    requireValue(in_array($next,STAGES[$order['status']],true),'Статус заказа не позволяет завершить этот этап доставки.',409);
                    productionStatus($db,$user,$order,$next);
                }
            }
        }
    }
    recordLogisticsEvent($db,$user,$current['id'],$status,$note);
    return $status;
}
