<?php
declare(strict_types=1);

// Old laboratories, CLI fixtures and pure calendar calculations retain their original reference.
const PRODUCTION_ZONE='Asia/Yekaterinburg';

final class LabClock {
    private static ?DateTimeZone $zone=null;

    // PHP request scope. Jobs processing multiple laboratories pass the zone explicitly.
    public static function select(string $name): void {
        self::$zone=new DateTimeZone($name);
    }
    public static function zone(): DateTimeZone {
        return self::$zone??=new DateTimeZone(PRODUCTION_ZONE);
    }
    public static function forLab(PDO $db,string $lab): DateTimeZone {
        $zone=query($db,'SELECT time_zone FROM labs WHERE id=?',[$lab])->fetchColumn();
        requireValue(is_string($zone),'Лаборатория не найдена.',404);
        return new DateTimeZone($zone);
    }
}

// One choice per Russian civil time zone. Use IANA names, never a browser offset.
const LAB_ZONES=[
    'Europe/Kaliningrad'=>'Калининград','Europe/Moscow'=>'Москва','Europe/Samara'=>'Самара',
    'Asia/Yekaterinburg'=>'Екатеринбург','Asia/Omsk'=>'Омск','Asia/Krasnoyarsk'=>'Красноярск',
    'Asia/Irkutsk'=>'Иркутск','Asia/Yakutsk'=>'Якутск','Asia/Vladivostok'=>'Владивосток',
    'Asia/Magadan'=>'Магадан','Asia/Kamchatka'=>'Камчатка',
];

function labZoneChoices(): array {
    $choices=[];
    foreach (LAB_ZONES as $zone=>$city) {
        $local=new DateTimeImmutable('now',new DateTimeZone($zone));
        $choices[]=[$zone,$city.' (UTC+'.intdiv($local->getOffset(),3600) .')'];
    }
    return $choices;
}

function labZoneLock(PDO $db,string $lab): ?string {
    // Changing the wall clock would shift past service days, report boundaries or dispatch windows.
    $row=query($db,"SELECT CASE
        WHEN EXISTS(SELECT 1 FROM orders WHERE lab_id=l.id) THEN 'оформлены наряды'
        WHEN EXISTS(SELECT 1 FROM logistics_requests WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM courier_shift_inputs WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM route_calculations WHERE lab_id=l.id)
          OR l.route_day_enabled THEN 'началось планирование рейсов'
        WHEN EXISTS(SELECT 1 FROM stock_movements WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM purchase_orders WHERE lab_id=l.id) THEN 'есть движения материалов или закупки'
        WHEN EXISTS(SELECT 1 FROM clinic_advances WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM finance_period_events WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM clinic_openings WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM trial_import_batches WHERE lab_id=l.id)
          OR EXISTS(SELECT 1 FROM trial_stock_imports WHERE lab_id=l.id) THEN 'внесены расчёты или остатки'
        END AS reason FROM labs l WHERE id=?",[$lab])->fetch();
    return $row['reason']??null;
}

function saveLabStart(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $name=text($data,'name','Название лаборатории',100,true);
    $zone=text($data,'timezone','Часовой пояс',64,true);
    requireValue(isset(LAB_ZONES[$zone]),'Выберите часовой пояс из списка.');
    $old=query($db,'SELECT name,time_zone,zone_revision FROM labs WHERE id=? FOR UPDATE',[$lab])->fetch();
    requireValue($old['zone_revision']===($data['zone_revision']??null)&&$old['name']===($data['initial_name']??null),
        'Название или часовой пояс изменились. Обновите страницу.',409);
    $revision=$old['zone_revision'];
    if ($old['time_zone']!==$zone) {
        $lock=labZoneLock($db,$lab);
        requireValue(!$lock,'Часовой пояс сохранён для истории. Уже '.$lock.'. Обновите страницу.',409);
        ++$revision;
        query($db,'INSERT INTO lab_zone_changes(lab_id,revision,previous_zone,time_zone,author_id) VALUES (?,?,?,?,?)',
            [$lab,$revision,$old['time_zone'],$zone,$user['id']]);
    }
    query($db,'UPDATE labs SET name=?,time_zone=?,zone_revision=? WHERE id=?',[$name,$zone,$revision,$lab]);
    return ['name'=>$name,'timezone'=>$zone,'zone_revision'=>$revision];
}
