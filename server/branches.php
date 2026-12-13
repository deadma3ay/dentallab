<?php
declare(strict_types=1);

function clinicBranches(PDO $db,array $user,array $params): array {
    $clinic=$user['clinic_id']??id($params['clinic']??null);
    $all=canManageClinic($user)&&($params['all']??'')==='1';
    $checks=$all?',(SELECT count(*) FROM dental_branch_visit_checks v WHERE v.lab_id=b.lab_id AND v.branch_id=b.id) AS visits_to_check':'';
    if (canManageClinic($user)&&($params['suggest_handover']??'')==='1') {
        $checks.=", (SELECT o.handover_mode FROM orders o WHERE o.lab_id=b.lab_id AND o.clinic_id=b.clinic_id
            AND o.branch_snapshot->>'id'=b.id::text AND o.status IN ('closed','delivered')
            AND o.handover_mode IS NOT NULL AND o.result_destination IS NULL AND NOT o.warranty
            ORDER BY o.number DESC LIMIT 1) AS previous_mode";
    }
    return query($db,'SELECT id,name,address,contact,phone,opens_at,closes_at,courier_note,active,latitude,longitude,revision'.$checks.' FROM clinic_branches b
        WHERE lab_id=? AND clinic_id=?' . ($all?'':' AND active') . ' ORDER BY active DESC,name,id',
        [$user['lab_id'],$clinic])->fetchAll();
}

function lockClinicBranch(PDO $db,string $lab,string $clinic,string $branch,array $data): array {
    $previous=query($db,'SELECT address,latitude,longitude,revision FROM clinic_branches
        WHERE lab_id=? AND clinic_id=? AND id=? FOR UPDATE',[$lab,$clinic,$branch])->fetch();
    requireValue((bool)$previous,'Филиал не найден.',404);
    requireValue(is_int($data['revision']??null)&&$data['revision']===(int)$previous['revision'],
        'Филиал уже изменён. Сравните актуальные данные со своими правками.',409);
    return $previous;
}

function saveClinicBranch(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $lab=$user['lab_id'];
    $clinic=id($data['clinic']??null);
    requireValue((bool)query($db,'SELECT 1 FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetchColumn(),'Клиника не найдена.',404);
    $name=text($data,'name','Филиал',100,true);
    $address=text($data,'address','Адрес филиала',240,true);
    $contact=text($data,'contact','Контакт',140);
    $phone=text($data,'phone','Телефон',40);
    $from=text($data,'opens_at','Начало работы',5);
    $to=text($data,'closes_at','Конец работы',5);
    $time='/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';
    requireValue(($from===''&&$to==='')||(preg_match($time,$from)===1&&preg_match($time,$to)===1&&$from<$to),
        'Укажите начало и конец работы филиала.');
    $values=[$name,$address,$contact,$phone,$from?:null,$to?:null,text($data,'courier_note','Комментарий для курьера',500)];
    $point=routeCoordinatePair($data);
    $branch=($data['id']??'')===''?null:id($data['id']);
    if ($branch) {
        $previous=lockClinicBranch($db,$lab,$clinic,$branch,$data);
        $oldPoint=storedRoutePoint($previous['latitude'],$previous['longitude']);
        if (!array_key_exists('latitude',$data)&&!array_key_exists('longitude',$data)) $point=$oldPoint;
        if ($previous['address']!==$address&&$point===$oldPoint) $point=null;
        $saved=query($db,'UPDATE clinic_branches SET name=?,address=?,contact=?,phone=?,opens_at=?,closes_at=?,courier_note=?,
            latitude=?,longitude=?,revision=revision+1 WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id,revision',
            [...$values,$point['lat']??null,$point['lon']??null,$lab,$clinic,$branch])->fetch();
        return flagBranchVisits($db,$lab,$saved);
    } else {
        return query($db,'INSERT INTO clinic_branches(name,address,contact,phone,opens_at,closes_at,courier_note,latitude,longitude,lab_id,clinic_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?) RETURNING id,revision',[...$values,$point['lat']??null,$point['lon']??null,$lab,$clinic])->fetch();
    }
}

function archiveClinicBranch(PDO $db,array $user,array $data): array {
    manageClinic($user);
    requireValue(is_bool($data['active']??null),'Укажите состояние филиала.');
    $clinic=id($data['clinic']??null);
    $branch=id($data['id']??null);
    lockClinicBranch($db,$user['lab_id'],$clinic,$branch,$data);
    $saved=query($db,'UPDATE clinic_branches SET active=?,revision=revision+1 WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id,revision',
        [$data['active']?'true':'false',$user['lab_id'],$clinic,$branch])->fetch();
    return flagBranchVisits($db,$user['lab_id'],$saved);
}

function flagBranchVisits(PDO $db,string $lab,array $saved): array {
    $pending=query($db,'SELECT r.id,r.visit_date,r.courier_id,r.route_position FROM dental_branch_visit_checks v
        JOIN logistics_requests r ON r.lab_id=v.lab_id AND r.id=v.request_id
        WHERE v.lab_id=? AND v.branch_id=?',[$lab,$saved['id']])->fetchAll();
    foreach ($pending as $visit) {
        $key='branch-check:'.$visit['id'].':'.$saved['revision'];
        notify($db,$lab,'branch_check',$key,'logistics',$visit['id'],'clinic_staff');
        notify($db,$lab,'branch_check',$key,'logistics',$visit['id'],'dispatchers');
        if ($visit['courier_id']&&$visit['route_position']!==null)
            notify($db,$lab,'branch_hold',$key,'route',$visit['courier_id'],'account',$visit['courier_id'],null,$visit['visit_date']);
    }
    return $saved;
}

function selectClinicBranch(PDO $db,string $lab,string $clinic,mixed $branch): ?array {
    if ($branch===null||$branch==='') {
        requireValue(!query($db,'SELECT 1 FROM clinic_branches WHERE lab_id=? AND clinic_id=? AND active LIMIT 1',[$lab,$clinic])->fetchColumn(),
            'Выберите филиал клиники.');
        return null;
    }
    $result=query($db,'SELECT id,name,address,contact,phone,opens_at,closes_at,courier_note,latitude,longitude FROM clinic_branches
        WHERE lab_id=? AND clinic_id=? AND id=? AND active',[$lab,$clinic,id($branch)])->fetch();
    requireValue((bool)$result,'Филиал недоступен для этой клиники.',404);
    return $result;
}

function branchContact(array $branch): string {
    return implode(' · ',array_filter([$branch['contact']??'',$branch['phone']??'']));
}

// Keep the order and prior published versions intact. Only the reviewed visit
// may take the current branch details. An exception expires with its time slot.
function visitBranchChange(PDO $db,array $visit): array {
    $branch=query($db,'SELECT b.id,b.name,b.address,b.contact,b.phone,b.courier_note,b.opens_at,b.closes_at,b.latitude,b.longitude,
        b.active,b.revision,v.confirmation FROM dental_branch_visit_checks v
        JOIN clinic_branches b ON b.lab_id=v.lab_id AND b.clinic_id=v.clinic_id AND b.id=v.branch_id
        WHERE v.lab_id=? AND v.request_id=?',[$visit['lab_id'],$visit['id']])->fetch();
    requireValue((bool)$branch,'Данные уже сверены. Обновите заявку.',409);
    $latest=null;
    if ($visit['route_position']!==null&&$visit['courier_id']) {
        $latest=query($db,'SELECT max(revision) FROM courier_route_versions WHERE lab_id=? AND courier_id=? AND visit_date=?',
            [$visit['lab_id'],$visit['courier_id'],$visit['visit_date']])->fetchColumn();
    }
    $version=hash('sha256',json_encode([$branch,$latest,$visit['id'],$visit['address'],$visit['contact'],$visit['comment'],
        $visit['route_latitude'],$visit['route_longitude'],$visit['route_confirmed_at'],$visit['fitting_status'],
        $visit['status'],$visit['courier_id'],$visit['courier'],$visit['route_position'],$visit['route_stop_id'],$visit['arrived_at']],
        JSON_THROW_ON_ERROR));
    $blocked=match(true) {
        !$branch['active']=>'Филиал в архиве. Согласуйте прежнюю точку или отмените визит.',
        $visit['status']==='on_way'=>'Курьер уже в пути. Свяжитесь с ним. Если точка изменилась, отметьте неудачный визит и назначьте новый выезд.',
        $branch['opens_at']&&($visit['window_from']<$branch['opens_at']||$visit['window_to']>$branch['closes_at'])
            =>'Окно визита выходит за часы работы. Перенесите визит или согласуйте исключение с клиникой.',
        default=>null,
    };
    return ['current'=>$branch,'contact'=>branchContact($branch),'version'=>$version,'published'=>$latest,'blocked'=>$blocked];
}

function confirmVisitBranch(PDO $db,array $user,array $data): array {
    routePlanner($user);
    $lab=$user['lab_id'];
    $visit=logisticsRecord($db,$user,id($data['id']??null));
    $change=visitBranchChange($db,$visit);
    requireValue(hash_equals($change['version'],text($data,'version','Версия заявки',64,true)),
        'Визит, филиал или маршрут изменились. Обновите заявку и повторите сверку.',409);
    $mode=$data['decision']??null;
    requireValue(in_array($mode,['update','keep'],true),'Выберите решение по визиту.');
    $note=text($data,'reason','Основание решения',350,true);
    $branch=$change['current'];
    $confirmation=$branch['confirmation'];
    unset($branch['confirmation'],$branch['revision'],$branch['active']);
    $moved=false;
    if ($mode==='update') {
        requireValue($change['blocked']===null,$change['blocked']??'',409);
        $contact=text($data,'contact','Контакт на точке',200,true);
        $comment=text($data,'comment','Комментарий для курьера',500);
        $moved=$branch['address']!==$visit['address'];
        $clearPoint=$moved?',route_latitude=NULL,route_longitude=NULL,route_confirmed_at=NULL,route_confirmed_by=NULL':'';
        query($db,'UPDATE logistics_requests SET address=?,contact=?,comment=?,branch_snapshot=?,branch_confirmation=?'
            .$clearPoint.' WHERE lab_id=? AND id=?',
            [$branch['address'],$contact,$comment,json_encode($branch,JSON_THROW_ON_ERROR),$confirmation,$lab,$visit['id']]);
        $event='branch_updated';
        $message=$visit['address'].' → '.$branch['address'].' · '.$note;
        if ($visit['fitting_id']&&$visit['kind']==='delivery') {
            $f=query($db,"UPDATE order_fittings SET address=?,contact=?,revision=revision+1
                WHERE lab_id=? AND order_id=? AND id=? AND status IN ('planned','packed') RETURNING *",
                [$branch['address'],$contact,$lab,$visit['order_id'],$visit['fitting_id']])->fetch();
            requireValue((bool)$f,'Примерка уже передана врачу. Обновите заявку.',409);
            fittingEvent($db,$user,$f,'location',$branch['address']);
        }
    } else {
        query($db,'UPDATE logistics_requests SET branch_confirmation=? WHERE lab_id=? AND id=?',
            [$confirmation,$lab,$visit['id']]);
        $event='branch_confirmed';
        $message=$visit['address'].' · '.$note;
    }
    recordLogisticsEvent($db,$user,$visit['id'],$event,$message);
    $revision=null;
    if ($change['published']!==null) {
        // Republish only the already assigned, published points. Never publish a
        // draft by accident. Separate a moved stop and invalidate old ETAs.
        $plan=courierRoute($db,$user,['date'=>$visit['visit_date'],'courier'=>$visit['courier_id']],[]);
        $points=$plan['points'];
        requireValue(count($points)<=100&&in_array($visit['id'],array_column($points,'id'),true),
            'Состав маршрута изменился. Обновите заявку.',409);
        $positions=$stops=[];
        foreach ($points as $row) {
            $positions[$row['id']]=$row['route_position'];
            if ($row['route_stop_id']&&(!$moved||$row['route_stop_id']!==$visit['route_stop_id']))
                $stops[$row['id']]=[$row['route_stop_id'],$row['route_stop_from'],$row['route_stop_to']];
        }
        $revision=saveCourierRouteVersion($db,$user,$plan,$points,$positions,$stops,[]);
    }
    return ['id'=>$visit['id'],'revision'=>$revision];
}
