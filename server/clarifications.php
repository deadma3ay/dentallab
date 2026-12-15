<?php
declare(strict_types=1);
require_once __DIR__.'/work-fields.php';

// Only explicit catalogue rules create required fields. A manual line, the
// "ask" type or a title containing a product name cannot imply a diagnosis.
function missingIntakeFields(PDO $db,string $lab,array $orders): array {
    $in=implode(',',array_fill(0,count($orders),'?'));
    $items=query($db,"SELECT i.order_id,i.id::text AS item_id,i.name,i.quantity,i.teeth,i.entry_kind,i.shade,i.implant_system,i.material,c.implant_hidden,c.shade_rule,c.material_rule,
            CASE WHEN i.price_snapshot->>'request'='true' THEN i.price_snapshot->>'kind' ELSE COALESCE(i.entry_kind,c.journal_kind) END AS journal_kind,
            c.implant_required,row_number() OVER (PARTITION BY i.order_id ORDER BY i.id) AS position
        FROM order_items i LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id IN ($in) AND i.canceled_at IS NULL ORDER BY i.order_id,i.id",[$lab,...$orders]);
    $result=[];
    foreach ($items as $item) {
        $fields=[];
        $incompleteBridge=$item['entry_kind']==='bridge'&&trim($item['teeth'])!==''&&
            count(preg_split('/[ ,]+/',trim($item['teeth'])))<(int)$item['quantity'];
        if (in_array($item['journal_kind'],['single','bridge'],true)) {
            if (trim($item['teeth'])===''||$incompleteBridge) $fields[]='teeth';
        }
        foreach (workFieldRules($item,$item['journal_kind']??'ask') as $key=>$rule) {
            if ($rule==='required'&&trim($item[$key])==='') $fields[]=$key;
        }
        if ($fields) $result[$item['order_id']][]=['item_id'=>$item['item_id'],'name'=>$item['name'],
            'kind'=>$item['journal_kind'],'position'=>(int)$item['position'],'quantity'=>(int)$item['quantity'],'fields'=>$fields]
            +($incompleteBridge?['known_teeth'=>$item['teeth']]:[]);
    }
    return $result;
}

function attachIntakeFlags(PDO $db,string $lab,array &$rows): void {
    $ids=[];
    foreach ($rows as $row) {
        if (!$row['warranty']&&in_array($row['status'],['new','waiting'],true)) $ids[]=$row['id'];
    }
    if (!$ids) return;
    $in=implode(',',array_fill(0,count($ids),'?'));
    $states=query($db,"SELECT DISTINCT ON (order_id) order_id,state,requested_at FROM order_clarifications
        WHERE lab_id=? AND order_id IN ($in) ORDER BY order_id,requested_at DESC,id DESC",[$lab,...$ids])->fetchAll(PDO::FETCH_UNIQUE);
    $missing=missingIntakeFields($db,$lab,$ids);
    foreach ($rows as &$row) {
        $id=$row['id'];
        $last=$states[$id]??null;
        if ($last&&$last['state']==='waiting') $row['waiting_since']=$last['requested_at'];
        if ($last&&in_array($last['state'],['answered','recorded'],true)) $row['answer_received']=true;
        if (isset($missing[$id])) $row['missing_fields']=count($missing[$id]);
    }
    unset($row);
}

function clarificationHistory(PDO $db,array $scope,?string $recipient=null,bool $latest=false): array {
    $where=$recipient?' AND q.recipient_id=?':'';
    if ($recipient) $scope[]=$recipient;
    $history=query($db,"SELECT q.id,q.state,q.requested_at,q.question,q.required_fields,q.recipient_name,
            q.resolved_at,q.comment,q.answers,a.name AS author,r.name AS resolved_by
        FROM order_clarifications q JOIN users a ON a.id=q.requested_by AND a.lab_id=q.lab_id
        LEFT JOIN users r ON r.id=q.resolved_by AND r.lab_id=q.lab_id
        WHERE q.lab_id=? AND q.order_id=? $where ORDER BY q.requested_at DESC,q.id DESC".($latest?' LIMIT 1':''),$scope)->fetchAll();
    foreach ($history as &$row) {
        foreach (['required_fields','answers'] as $name) $row[$name]=json_decode($row[$name],true,8,JSON_THROW_ON_ERROR);
    }
    return $history;
}

function intakeRecipients(PDO $db,string $lab,array $order): array {
    // Prefer the assigned doctor's own portal. A shared account can be
    // selected only for an unassigned order or if it actually sent the order.
    return query($db,"SELECT u.id,u.name,u.clinic_doctor_id IS NOT NULL AS personal
        FROM users u
        WHERE u.lab_id=? AND u.clinic_id=? AND u.role='clinic' AND u.disabled_at IS NULL
          AND ".DOCTOR_WORKSPACE_ACTIVE."
          AND (u.clinic_doctor_id=? OR (u.clinic_doctor_id IS NULL AND (?::uuid IS NULL OR u.id=(
            SELECT e.author_id FROM order_events e WHERE e.lab_id=u.lab_id AND e.order_id=? AND e.status='new'
            ORDER BY e.id LIMIT 1))))
        ORDER BY personal DESC,u.name,u.id",[$lab,$order['clinic_id'],$order['doctor_id'],$order['doctor_id'],$order['id']])->fetchAll();
}

function intakeCheck(PDO $db,array $order,array $scope): array {
    $last=clarificationHistory($db,$scope,null,true)[0]??null;
    $missing=missingIntakeFields($db,$scope[0],[$scope[1]])[$scope[1]]??[];
    return ['pending'=>($last['state']??null)==='waiting','question'=>$last,'missing'=>$missing,
        'recipients'=>intakeRecipients($db,$scope[0],$order)];
}

// Ordinary orders can ask the same doctor without opting in to journal
// pricing, accrual or handover rules. Bind a reviewed question to this
// recipient list and the exact constructions/parameters the office saw.
function ordinaryInquiry(PDO $db,array $user,array $order): ?array {
    if (!canManageClinic($user)||$order['handover_mode']||$order['warranty']||
        !in_array($order['status'],['new','waiting'],true)) return null;
    $scope=[$user['lab_id'],$order['id']];
    $check=intakeCheck($db,$order,$scope);
    $items=query($db,'SELECT i.id,i.catalog_item_id,i.name,i.quantity,i.teeth,i.shade,i.material,i.implant_system,
        i.unit_price,i.no_charge,i.price_adjustment,i.work_content,c.production_revision,c.tariff_revision
        FROM order_items i LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id',$scope)->fetchAll();
    $check['tooth_conflict']=toothConflict($db,$scope[0],$items);
    $check['priced']=$items&&!array_filter($items,fn($row)=>!$row['unit_price']&&!$row['no_charge']);
    $check['version']=hash('sha256',json_encode(['ordinary',$scope,$order['clinic_id'],$order['doctor_id'],
        $order['source'],$order['status'],$items,$check],JSON_THROW_ON_ERROR));
    return $check;
}

function openClarification(PDO $db,array $scope): ?array {
    return query($db,"SELECT id,recipient_id,required_fields,requested_by FROM order_clarifications
        WHERE lab_id=? AND order_id=? AND state='waiting'",$scope)->fetch()?:null;
}

// Show the reply while the authorised full card, prices and next actions load.
// Only the latest reply to the specific watched request can be returned here.
function clarificationState(PDO $db,string $lab,array $params): array {
    $scope=[$lab,id($params['id']??null)];
    $waiting=openClarification($db,$scope);
    $result=['request_id'=>$waiting['id']??null];
    if (!$waiting&&isset($params['watch'])) {
        $last=clarificationHistory($db,$scope,null,true)[0]??null;
        if ($last&&$last['state']==='answered'&&$last['id']===id($params['watch'])) $result['answer']=$last;
    }
    return $result;
}

function closeClarificationNotices(PDO $db,string $lab,string $id): void {
    query($db,"UPDATE notifications SET read_at=now() WHERE lab_id=? AND event_key=? AND read_at IS NULL",
        [$lab,'clarification:'.$id]);
}

function withdrawClarification(PDO $db,array $user,array $order,string $id,string $reason): void {
    $lab=$user['lab_id'];
    $recipient=query($db,"UPDATE order_clarifications SET state='withdrawn',resolved_by=?,resolved_at=clock_timestamp(),comment=?
        WHERE lab_id=? AND order_id=? AND id=? AND state='waiting' RETURNING recipient_id",
        [$user['id'],$reason,$lab,$order['id'],$id])->fetchColumn();
    requireValue((bool)$recipient,'Запрос уже закрыт. Обновите заявку.',409);
    closeClarificationNotices($db,$lab,$id);
}

function setClarificationStatus(PDO $db,array $user,string $order,string $status): void {
    // Reopen the same application without repeating new-order alerts or
    // scheduling a second pair of due-date notifications.
    query($db,'UPDATE orders SET status=? WHERE lab_id=? AND id=?',[$status,$user['lab_id'],$order]);
    query($db,'INSERT INTO order_events(lab_id,order_id,author_id,status) VALUES (?,?,?,?)',
        [$user['lab_id'],$order,$user['id'],$status]);
}

function applyClarificationFields(PDO $db,array $scope,array $required,mixed $answers): array {
    requireValue(is_array($answers)&&array_is_list($answers)&&count($answers)===count($required),
        'Ответьте по каждой указанной позиции.');
    $updates=[];
    $kinds=[];
    $positions=[];
    foreach (query($db,"SELECT id,teeth,catalog_item_id,price_snapshot->>'kind' AS kind FROM order_items
        WHERE lab_id=? AND order_id=? AND canceled_at IS NULL ORDER BY id",$scope) as $existing) {
        $kinds[$existing['id']]=$existing['kind'];
        $positions[$existing['id']]=$existing;
    }
    foreach ($required as $i=>$line) {
        $values=$answers[$i]??null;
        $item=$line['item_id'];
        requireValue(is_array($values)&&($values['item_id']??null)===$item
            &&!array_diff(array_keys($values),['item_id',...$line['fields']]),
            'Позиции ответа не совпадают с запросом.');
        $row=['item_id'=>$item];
        $position=$line['position'];
        foreach ($line['fields'] as $name) {
            [$label,$max]=match($name) {
                'teeth'=>['Зубы FDI',100],'shade'=>['Оттенок',40],'material'=>['Материал',80],'implant_system'=>['Система импланта',100],
            };
            $value=text($values,$name,"$label · позиция $position",$max,true);
            if ($name==='teeth') {
                requireValue(preg_match('/^[1-4][1-8](?:[ ,]+[1-4][1-8])*$/D',$value)===1,
                    "Позиция $position. Укажите номера FDI через пробел или запятую.");
                $numbers=preg_split('/[ ,]+/',$value);
                requireValue(count($numbers)===count(array_unique($numbers)),
                    "Позиция $position. Номер зуба повторяется.");
                if (isset($line['known_teeth'])||in_array($kinds[$item]??null,['single','bridge'],true)) {
                    requireValue(count($numbers)===$line['quantity'],"Позиция $position. Число зубов не совпадает с тарифным количеством.");
                }
                requireValue($line['kind']==='bridge'?count($numbers)>=2:count($numbers)===$line['quantity'],
                    "Позиция $position. Проверьте количество зубов.");
                $value=implode(' ',$numbers);
                $positions[$item]['teeth']=$value;
            }
            $row[$name]=$value;
        }
        $updates[]=$row;
    }
    $conflict=toothConflict($db,$scope[0],array_values($positions));
    requireValue(!$conflict,$conflict??'');
    foreach ($updates as $row) {
        query($db,"UPDATE order_items SET teeth=COALESCE(?,teeth),shade=COALESCE(?,shade),
            implant_system=COALESCE(?,implant_system),material=COALESCE(?,material) WHERE lab_id=? AND order_id=? AND id=?",
            [$row['teeth']??null,$row['shade']??null,$row['implant_system']??null,$row['material']??null,...$scope,$row['item_id']]);
    }
    return $updates;
}

function writeClarification(PDO $db,array $user,array $order,string $action,array $data): array {
    $lab=$user['lab_id'];
    $scope=[$lab,$order['id']];
    $answer=$action==='order-clarification-answer';
    if ($answer) requireValue($user['role']==='clinic'&&$user['clinic_id']===$order['clinic_id'],'Нет доступа к запросу.',403);
    else manageClinic($user);
    requireValue((!$order['handover_mode']||isJournalRequest($db,$order))&&!$order['warranty']
        &&in_array($order['status'],['new','waiting'],true),'Эта заявка уже недоступна для уточнения.',409);
    $pending=openClarification($db,$scope);
    if ($answer||$action==='order-clarification-withdraw') {
        $id=id($data['request_id']??null);
        requireValue($pending&&$pending['id']===$id,'Запрос уже закрыт или заменён. Обновите заявку.',409);
        if (!$answer) {
            withdrawClarification($db,$user,$order,$id,text($data,'reason','Причина отзыва',500,true));
            setClarificationStatus($db,$user,$order['id'],'new');
            return ['ok'=>true];
        }
        requireValue($pending['recipient_id']===$user['id']&&in_array($user['id'],
            array_column(intakeRecipients($db,$lab,$order),'id'),true),'Запрос адресован другому получателю.',403);
        $required=missingIntakeFields($db,$lab,[$order['id']])[$order['id']]??[];
        requireValue(json_decode($pending['required_fields'],true,8,JSON_THROW_ON_ERROR)==$required,
            'Состав заявки изменился. Попросите лабораторию обновить запрос.',409);
        $comment=text($data,'comment','Ответ',1000,!$required);
        $values=applyClarificationFields($db,$scope,$required,$data['answers']??[]);
        query($db,"UPDATE order_clarifications SET resolved_by=?,resolved_at=clock_timestamp(),state='answered',
            answers=?,comment=? WHERE lab_id=? AND order_id=? AND id=?",
            [$user['id'],json_encode($values,JSON_THROW_ON_ERROR),$comment,...$scope,$id]);
        closeClarificationNotices($db,$lab,$id);
        setClarificationStatus($db,$user,$order['id'],'new');
        $recipient=query($db,"SELECT id FROM users WHERE lab_id=? AND id=? AND disabled_at IS NULL
            AND role IN ('owner','administrator')",[$lab,$pending['requested_by']])->fetchColumn();
        notify($db,$lab,'clarification_answer','clarification-answer:'.$id,'order',$order['id'],
            $recipient?'account':'owners',$recipient?:null);
        return ['ok'=>true];
    }

    $intake=portalIntake($db,$user,$order)??ordinaryInquiry($db,$user,$order);
    requireValue($intake&&!$pending&&($data['intake_version']??null)===$intake['version'],
        'Изменились параметры заявки, получатели или состояние запроса. Обновите заявку.',409);
    $required=$intake['missing'];
    $fields=json_encode($required,JSON_THROW_ON_ERROR);
    if ($action==='order-clarification-record') {
        requireValue($required&&($data['confirmed']??false)===true,'Подтвердите получение данных от врача.');
        $source=text($data,'source','Кто и как передал ответ',200,true);
        $values=applyClarificationFields($db,$scope,$required,$data['answers']??[]);
        query($db,"INSERT INTO order_clarifications(lab_id,order_id,requested_by,recipient_name,question,
            required_fields,state,resolved_by,resolved_at,answers) VALUES (?,?,?,?,'Данные получены от врача',?,'recorded',?,clock_timestamp(),?)",
            [...$scope,$user['id'],$source,$fields,$user['id'],json_encode($values,JSON_THROW_ON_ERROR)]);
        if ($order['status']==='waiting') setClarificationStatus($db,$user,$order['id'],'new');
        return ['ok'=>true];
    }

    $recipient=id($data['recipient_id']??null);
    $person=array_column($intake['recipients'],null,'id')[$recipient]??null;
    requireValue((bool)$person,'Выберите доступный кабинет врача или клиники.',403);
    $question=text($data,'question','Вопрос',1000,true);
    $request=query($db,"INSERT INTO order_clarifications(lab_id,order_id,requested_by,recipient_id,recipient_name,question,
        required_fields) VALUES (?,?,?,?,?,?,?) RETURNING id",
        [...$scope,$user['id'],$recipient,$person['name'],$question,$fields])->fetchColumn();
    setClarificationStatus($db,$user,$order['id'],'waiting');
    notify($db,$lab,'clarification_question','clarification:'.$request,'order',$order['id'],'account',$recipient);
    return ['id'=>$request];
}
