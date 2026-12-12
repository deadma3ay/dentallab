<?php
declare(strict_types=1);

// An interrupted response may have been committed. Compare the exact wire body
// before attempting delivery again, even if the driver no longer owns the visit.
function courierReceipt(PDO $db,array $user,array $params): array {
    requireValue($user['role']==='courier','Доступно курьеру.',403);
    $prior=query($db,'SELECT digest,result FROM requests WHERE user_id=? AND key=?',
        [$user['id'],id($params['key']??null)])->fetch();
    if (!$prior) return ['state'=>'missing'];
    requireValue(hash_equals($prior['digest'],text($params,'digest','Версия отметки',64,true)),
        'Ключ уже использован для другой отметки. Нужна сверка с лабораторией.',409);
    $result=json_decode($prior['result'],true,16,JSON_THROW_ON_ERROR);
    return ['state'=>isset($result['review'])?'review':'received'];
}

function recordedCourierAction(PDO $db,array $user,array $data): array {
    requireValue($user['role']==='courier','Доступно курьеру.',403);
    $mark=$data['offline'];
    requireValue(is_array($mark),'Проверьте сохранённую отметку.');
    $day=optionalDate($mark,'date','Дата рейса');
    $revision=$mark['revision']??null;
    $at=$mark['marked_at']??null;
    $synced=$mark['synced_at']??null;
    requireValue($day&&is_int($revision)&&$revision>0&&$revision<=2147483647&&is_int($at)&&is_int($synced)
        &&$at>=946684800000&&$at<4133980800000&&$synced>0,'Неверная дата или версия маршрута.');
    $step=text($data,'step','Действие',16,true);
    requireValue(in_array($step,['depart','arrive','deliver','collect','problem','delay','incident'],true),'Выберите действие.');
    $lab=$user['lab_id'];
    $driver=$user['id'];
    $visit=id($data['id']??null);
    $key=id($_SERVER['HTTP_X_REQUEST_ID']??null);
    $scope=[$lab,$driver,$day];
    // Access to a historical publication is sufficient for reporting a conflict,
    // never for changing custody. The normal live checks run under the same lab lock.
    $snapshot=query($db,"SELECT p->>'kind' AS kind,p->>'route_stop_id' AS stop_id,
        extract(epoch FROM v.created_at)*1000 AS created_ms,
        (SELECT max(revision) FROM courier_route_versions WHERE lab_id=v.lab_id
            AND courier_id=v.courier_id AND visit_date=v.visit_date) AS latest
        FROM courier_route_versions v CROSS JOIN LATERAL jsonb_array_elements(v.points) p
        WHERE v.lab_id=? AND v.courier_id=? AND v.visit_date=? AND v.revision=? AND p->>'id'=?",
        [...$scope,$revision,$visit])->fetch();
    requireValue((bool)$snapshot,'Точка отсутствует в вашей версии маршрута.',404);
    $details=[];
    if ($step==='incident') $details['incident_kind']=text($data,'incident_kind','Вид инцидента',12,true);
    if (isset($data['shipment_ids'])) {
        $ids=$data['shipment_ids'];
        requireValue(is_array($ids)&&array_is_list($ids)&&count($ids)>0&&count($ids)<=20,'Выберите фактически переданные места.');
        $details['shipment_ids']=array_map('id',$ids);
    }
    foreach (['recipient'=>140,'note'=>500,'minutes'=>4] as $field=>$limit)
        if (isset($data[$field])) $details[$field]=text($data,$field,'Сведения об отметке',$limit);
    $now=(int)floor(microtime(true)*1000);
    $conflict=match(true) {
        $now-$synced>43200000||$now-$at>43200000=>'Прошло более 12 часов. Сверьте факт передачи.',
        $synced<(int)$snapshot['created_ms']-1000||$synced>$now+60000||$at<$synced-60000||$at>$now+60000
            =>'Время на устройстве расходится со временем рейса.',
        dateInLab($at)!==dateInLab($now)=>'Дата отметки отличается от даты получения. Проверьте дату вручения.',
        (int)$snapshot['latest']!==$revision=>'Пока не было связи, маршрут переиздали.',
        ($data['route_stop_id']??null)!==$snapshot['stop_id']=>'Изменился состав остановки.',
        default=>null,
    };
    if (!$conflict) {
        $db->exec('SAVEPOINT courier_mark');
        try {
            $current=logisticsRecord($db,$user,$visit);
            requireValue($current['visit_date']===$day&&$current['route_position']!==null,
                'Визит перенесён или исключён из рейса.',409);
            if ($step==='deliver') {
                // A stale device cannot confirm delivery after a loss was investigated,
                // even if the package is back with the original courier.
                $selected=$details['shipment_ids']??[];
                $filter=$selected?' AND shipment_id=ANY(?::uuid[])':'';
                $args=[$lab,$visit,$synced];
                if ($selected) $args[]='{'.implode(',',$selected).'}';
                requireValue(!query($db,"SELECT 1 FROM shipment_incidents WHERE lab_id=? AND request_id=?
                    AND (closed_at IS NULL OR closed_at>=to_timestamp(?::numeric/1000)) $filter",$args)->fetchColumn(),
                    'После синхронизации был инцидент. Сверьте место и факт вручения.',409);
            }
            $result=courierAction($db,$user,$data);
        } catch (RequestError $e) {
            if (!in_array($e->getCode(),[404,409,422],true)) throw $e;
            // A handoff may have moved one shipment before business validation failed.
            $db->exec('ROLLBACK TO SAVEPOINT courier_mark');
            $conflict=$e->getCode()===404?'Точка больше не назначена курьеру.':$e->getMessage();
        }
        $db->exec('RELEASE SAVEPOINT courier_mark');
    }
    query($db,'INSERT INTO courier_marks(lab_id,courier_id,visit_date,revision,visit_id,request_key,step,marked_at,details,conflict)
        VALUES (?,?,?,?,?,?,?,to_timestamp(?::numeric/1000),?::jsonb,?)',
        [...$scope,$revision,$visit,$key,$step,$at,json_encode($details,JSON_THROW_ON_ERROR),$conflict]);
    if ($conflict) {
        notify($db,$lab,'courier_review','courier-review:'.$driver.':'.$key,'logistics',$visit);
        return ['id'=>$visit,'review'=>true];
    }
    return $result;
}

function dateInLab(int $milliseconds): string {
    return (new DateTimeImmutable('@'.intdiv($milliseconds,1000)))->setTimezone(new DateTimeZone('Asia/Yekaterinburg'))->format('Y-m-d');
}

function courierReviews(PDO $db,array $user,array $params): array {
    owner($user);
    $closed=($params['closed']??'')==='1';
    $rows=query($db,"SELECT m.request_key,m.courier_id,m.visit_id,m.visit_date,m.revision,m.marked_at,m.received_at,m.step,
        m.conflict,m.details,m.closed_at,m.resolution,u.name AS courier,c.name AS clinic,r.status,r.kind,r.courier AS assigned,
        r.visit_date AS current_date_label,reviewer.name AS reviewer
        FROM courier_marks m JOIN users u ON u.id=m.courier_id JOIN logistics_requests r ON r.lab_id=m.lab_id AND r.id=m.visit_id
        JOIN clinics c ON c.lab_id=r.lab_id AND c.id=r.clinic_id LEFT JOIN users reviewer ON reviewer.id=m.closed_by
        WHERE m.lab_id=? AND m.conflict IS NOT NULL AND m.closed_at IS ".($closed?'NOT NULL ORDER BY m.closed_at DESC':'NULL ORDER BY m.received_at')."
        LIMIT 50",[$user['lab_id']])->fetchAll();
    foreach ($rows as &$row) $row['details']=json_decode($row['details'],true,8,JSON_THROW_ON_ERROR);
    return $rows;
}

function closeCourierReview(PDO $db,array $user,array $data): array {
    owner($user);
    $note=text($data,'resolution','Результат сверки',500,true);
    $key=id($data['request_key']??null);
    $found=query($db,'UPDATE courier_marks SET closed_at=now(),closed_by=?,resolution=?
        WHERE lab_id=? AND courier_id=? AND request_key=? AND conflict IS NOT NULL AND closed_at IS NULL RETURNING visit_id',
        [$user['id'],$note,$user['lab_id'],id($data['courier_id']??null),$key])->fetchColumn();
    requireValue((bool)$found,'Разбор уже закрыт или недоступен. Обновите список.',409);
    return ['id'=>$found];
}
