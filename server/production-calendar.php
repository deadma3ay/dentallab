<?php
declare(strict_types=1);

const PRODUCTION_ZONE='Asia/Yekaterinburg';
const READINESS_DAYS=60;

function productionCalendar(PDO $db,string $lab): array {
    $row=query($db,'SELECT revision,configuration FROM production_calendars WHERE lab_id=?',[$lab])->fetch();
    return $row?['revision'=>$row['revision']]+json_decode($row['configuration'],true,12,JSON_THROW_ON_ERROR):
        ['revision'=>0,'enabled'=>false,'weekly'=>[],'closures'=>[],'roads'=>[],'qc'=>null];
}

function readProductionCalendar(PDO $db,array $user): array {
    owner($user);
    $lab=$user['lab_id'];
    return ['calendar'=>productionCalendar($db,$lab),
        'codes'=>query($db,'SELECT id,code,title,dispatch FROM piecework_codes WHERE lab_id=? ORDER BY code',[$lab])->fetchAll(),
        'staff'=>query($db,"SELECT id,name FROM users WHERE lab_id=? AND role='technician' AND disabled_at IS NULL
            ORDER BY name,id",[$lab])->fetchAll(),
        'branches'=>query($db,"SELECT b.id,b.revision,c.name AS clinic,b.name,b.address,b.opens_at,b.closes_at
            FROM clinic_branches b JOIN clinics c ON c.lab_id=b.lab_id AND c.id=b.clinic_id
            WHERE b.lab_id=? AND b.active ORDER BY c.name,b.name,b.id",[$lab])->fetchAll()];
}

function calendarRows(array $data,string $key,int $limit): array {
    $rows=$data[$key]??[];
    requireValue(is_array($rows)&&array_is_list($rows)&&count($rows)<=$limit&&
        count(array_filter($rows,'is_array'))===count($rows),'Проверьте строки календаря.');
    return $rows;
}

function calendarClock(array $data,string $key): string {
    $time=text($data,$key,'Время',5,true);
    requireValue((bool)preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time),'Укажите часы и минуты смены.');
    return $time;
}

function saveProductionCalendar(PDO $db,array $user,array $data): array {
    $current=readProductionCalendar($db,$user);
    $revision=$current['calendar']['revision'];
    requireValue(($data['revision']??null)===$revision,'Календарь уже изменился. Загрузите текущие смены.',409);
    $enabled=$data['enabled']??null;
    requireValue(is_bool($enabled),'Укажите, нужен ли прогноз.');
    $staff=array_column($current['staff'],'id');
    $branches=array_column($current['branches'],null,'id');
    $tech=function(array $row) use ($staff): string {
        $id=text($row,'tech','Техник',36);
        requireValue($id===''||in_array($id,$staff,true),'Проверьте действующих техников лаборатории.');
        return $id;
    };
    $weekly=$closures=$roads=$seen=[];
    foreach (calendarRows($data,'weekly',150) as $row) {
        $who=$tech($row);
        $days=$row['days']??null;
        $start=calendarClock($row,'start');
        $end=calendarClock($row,'end');
        requireValue($start<$end,'Начало смены должно быть раньше окончания.');
        requireValue(is_array($days)&&array_is_list($days)&&count($days)>0&&count($days)<=7,'Выберите дни смены.');
        foreach ($days as $day) {
            requireValue(is_int($day)&&$day>=1&&$day<=7,'Проверьте день недели.');
            foreach ($seen[$who][$day]??[] as [$a,$b])
                requireValue($b<=$start||$a>=$end,'У одного сотрудника или у лаборатории пересекаются смены.');
            $seen[$who][$day][]=[$start,$end];
        }
        $weekly[]=['tech'=>$who,'days'=>$days,'start'=>$start,'end'=>$end];
    }
    $rules=[];
    $codes=array_column($current['codes'],null,'id');
    foreach (calendarRows($data,'rules',200) as $rule) {
        $code=id($rule['code']??null);
        $auto=$rule['automatic']??null;
        requireValue(isset($codes[$code])&&!isset($rules[$code])&&is_bool($auto),'Проверьте правила операций.');
        requireValue(!$auto||$codes[$code]['dispatch']==='assign','Для разбора по бирке автоназначение недоступно.');
        $station=text($rule,'station','Оборудование',64);
        requireValue($auto||$station!=='','Укажите оборудование или включите автоназначение для операции.');
        $rules[$code]=['code'=>$code,'automatic'=>$auto,'station'=>$station];
    }
    requireValue(!($enabled||$rules)||isset($seen['']),'Для расчёта нужна хотя бы одна смена лаборатории.');
    foreach (calendarRows($data,'closures',150) as $row) {
        $from=optionalDate($row,'from','С');
        $until=optionalDate($row,'until','По');
        requireValue($from&&$until&&$until>=$from,'Проверьте даты выходных или отпуска.');
        $closures[]=['tech'=>$tech($row),'from'=>$from,'until'=>$until];
    }
    foreach (calendarRows($data,'roads',250) as $row) {
        $branch=id($row['branch']??null);
        requireValue(isset($branches[$branch])&&!isset($roads[$branch]),'Выберите разные действующие филиалы.');
        requireValue(($row['revision']??null)===$branches[$branch]['revision'],
            'Филиал изменился. Проверьте адрес и время в пути.',409);
        $roads[$branch]=['branch'=>$branch,'revision'=>$row['revision'],
            'outbound'=>countValue($row['outbound']??null,1440),'inbound'=>countValue($row['inbound']??null,1440)];
    }
    $qc=(!$enabled&&!$rules&&empty($data['qc']))?null:countValue($data['qc']??null,480);
    $config=['enabled'=>$enabled,'weekly'=>$weekly,'closures'=>$closures,'roads'=>array_values($roads),'qc'=>$qc,
        'rules'=>array_values($rules)];
    $result=query($db,'INSERT INTO production_calendars(lab_id,revision,configuration,changed_by)
        VALUES (?,1,?,?) ON CONFLICT(lab_id) DO UPDATE SET revision=production_calendars.revision+1,
        configuration=excluded.configuration,changed_by=excluded.changed_by,changed_at=now()
        WHERE production_calendars.revision=? RETURNING revision',
        [$user['lab_id'],json_encode($config,JSON_THROW_ON_ERROR),$user['id'],$revision])->fetchColumn();
    requireValue($result===$revision+1,'Смены изменились. Обновите календарь.',409);
    return ['revision'=>$result];
}
