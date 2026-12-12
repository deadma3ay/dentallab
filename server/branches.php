<?php
declare(strict_types=1);

function clinicBranches(PDO $db,array $user,array $params): array {
    $clinic=$user['clinic_id']??id($params['clinic']??null);
    $all=canManageClinic($user)&&($params['all']??'')==='1';
    return query($db,'SELECT id,name,address,contact,phone,opens_at,closes_at,courier_note,active,latitude,longitude,revision FROM clinic_branches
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
        return query($db,'UPDATE clinic_branches SET name=?,address=?,contact=?,phone=?,opens_at=?,closes_at=?,courier_note=?,
            latitude=?,longitude=?,revision=revision+1 WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id,revision',
            [...$values,$point['lat']??null,$point['lon']??null,$lab,$clinic,$branch])->fetch();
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
    return query($db,'UPDATE clinic_branches SET active=?,revision=revision+1 WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id,revision',
        [$data['active']?'true':'false',$user['lab_id'],$clinic,$branch])->fetch();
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
