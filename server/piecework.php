<?php
declare(strict_types=1);

function pieceworkDay(): string {
    return (new DateTimeImmutable('today',LabClock::zone()))->format('Y-m-d');
}

function workCode(PDO $db,string $lab,mixed $id): array {
    $row=query($db,'SELECT id,code,title,basis,dispatch FROM piecework_codes WHERE lab_id=? AND id=?',[$lab,id($id)])->fetch();
    requireValue((bool)$row,'Операция выработки не найдена.',404);
    return $row;
}

const TECHNICIAN_GRADES=['jun'=>'Jun','mid'=>'Mid','senior'=>'Senior'];

function productionRate(PDO $db,string $lab,string $code,?string $tech,string $day): array {
    requireValue($tech!==null,'Для сдельной работы нужен техник с действующим допуском.',409);
    $rate=query($db,"SELECT r.id,r.amount,r.allowed FROM piecework_rates r
        JOIN users u ON u.lab_id=r.lab_id AND u.id=r.technician_id AND u.role='technician' AND u.disabled_at IS NULL
        WHERE r.lab_id=? AND r.work_code_id=? AND r.technician_id=? AND r.valid_from<=? AND r.grade_rate_id IS NULL
        ORDER BY r.valid_from DESC,r.id DESC LIMIT 1",[$lab,$code,$tech,$day])->fetch();
    if ($rate) {
        requireValue($rate['allowed'],'Нет действующего допуска к этой операции. Обратитесь к владельцу.',409);
        return $rate;
    }
    $base=query($db,"SELECT r.* FROM users u JOIN piecework_grade_rates r ON r.lab_id=u.lab_id AND r.grade=u.technician_grade
        WHERE u.lab_id=? AND u.id=? AND u.role='technician' AND u.disabled_at IS NULL AND r.work_code_id=? AND r.valid_from<=?
        ORDER BY r.valid_from DESC,r.id DESC LIMIT 1",[$lab,$tech,$code,$day])->fetch();
    requireValue($base!==false,'Для этого этапа не задана ставка грейда или техника.',409);
    $saved=query($db,'INSERT INTO piecework_rates(lab_id,work_code_id,technician_id,category,allowed,amount,valid_from,author_id,grade_rate_id)
        VALUES (?,?,?,?,true,?,?,?,?) ON CONFLICT(lab_id,technician_id,grade_rate_id) WHERE grade_rate_id IS NOT NULL
        DO NOTHING RETURNING id',[$lab,$code,$tech,TECHNICIAN_GRADES[$base['grade']],$base['amount'],$base['valid_from'],$base['author_id'],$base['id']])->fetchColumn();
    $snapshot=$saved?:query($db,'SELECT id FROM piecework_rates WHERE lab_id=? AND technician_id=? AND grade_rate_id=?',
        [$lab,$tech,$base['id']])->fetchColumn();
    return ['id'=>$snapshot,'amount'=>$base['amount'],'allowed'=>true];
}

function pieceworkSettings(PDO $db,array $user): array {
    owner($user);
    $args=[$user['lab_id']];
    return ['enabled'=>true,'today'=>pieceworkDay(),
        'codes'=>query($db,'SELECT id,code,title,basis,dispatch FROM piecework_codes WHERE lab_id=? ORDER BY code',$args)->fetchAll(),
        'staff'=>query($db,"SELECT id,name,technician_grade FROM users WHERE lab_id=? AND role='technician' AND disabled_at IS NULL ORDER BY name,id",$args)->fetchAll(),
        'grade_rates'=>query($db,'SELECT id,work_code_id,grade,amount,valid_from FROM piecework_grade_rates WHERE lab_id=? ORDER BY valid_from DESC,id DESC',$args)->fetchAll(),
        'rates'=>query($db,"SELECT r.id,r.work_code_id,r.technician_id,u.name,c.code,r.category,r.allowed,r.valid_from,r.amount,
            a.name AS author,r.created_at FROM piecework_rates r JOIN users u ON u.id=r.technician_id AND u.lab_id=r.lab_id
            JOIN piecework_codes c ON c.lab_id=r.lab_id AND c.id=r.work_code_id JOIN users a ON a.id=r.author_id
            WHERE r.lab_id=? AND r.grade_rate_id IS NULL ORDER BY r.id DESC",$args)->fetchAll()];
}

// One basis per code. A batch operation heads the route and is physically
// created once. Its dependent items are blocked until it has been performed.
function normalizePiecework(PDO $db,array $user,array $step,int $position,int $count): array {
    if (empty($step['work_code_id'])) return [];
    $code=workCode($db,$user['lab_id'],$step['work_code_id']);
    if ($code['basis']==='order') {
        requireValue($position===0&&$count>1,'Подготовку на весь наряд поставьте первой, перед операциями по изделиям.');
        requireValue(($step['billing_included']??true)===true,'Подготовка на весь наряд должна входить в цену работы.');
    }
    if ($code['dispatch']==='scan') {
        requireValue(empty($step['technician_id'])&&empty($step['assignee']),'Для разбора по бирке оставьте исполнителя свободным.');
    } elseif (!empty($step['technician_id'])) {
        productionRate($db,$user['lab_id'],$code['id'],id($step['technician_id']),pieceworkDay());
    } else requireValue(empty($step['assignee']),'Назначьте техника с учётной записью.');
    return ['work_code_id'=>$code['id'],'work_basis'=>$code['basis']];
}

// Only eligible names for the current codes, never colleagues' pay.
function attachWorkCrew(PDO $db,array $user,array &$tasks): void {
    $codes=[];
    foreach ($tasks as $task) {
        if ($task['work_code_id']&&$task['technician_id']&&!$task['finished_at']) $codes[$task['work_code_id']]=true;
    }
    if (!$codes) return;
    $staff=[];
    $rows=query($db,"SELECT c.id AS work_code_id,u.id,u.name
        FROM piecework_codes c JOIN users u ON u.lab_id=c.lab_id AND u.role='technician' AND u.disabled_at IS NULL
        LEFT JOIN LATERAL (
          SELECT r.allowed FROM piecework_rates r WHERE r.lab_id=u.lab_id AND r.technician_id=u.id AND r.work_code_id=c.id
            AND r.grade_rate_id IS NULL AND r.valid_from<=? ORDER BY r.valid_from DESC,r.id DESC LIMIT 1
        ) personal ON true
        WHERE c.lab_id=? AND c.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))
        AND COALESCE(personal.allowed,EXISTS(SELECT 1 FROM piecework_grade_rates g WHERE g.lab_id=c.lab_id
            AND g.work_code_id=c.id AND g.grade=u.technician_grade AND g.valid_from<=?))
        ORDER BY u.name,u.id",[pieceworkDay(),$user['lab_id'],json_encode(array_keys($codes),JSON_THROW_ON_ERROR),pieceworkDay()]);
    foreach ($rows as $row) $staff[$row['work_code_id']][$row['id']]=['id'=>$row['id'],'name'=>$row['name']];
    foreach ($tasks as &$task) {
        if (!$task['work_code_id']||!$task['technician_id']||$task['finished_at']) continue;
        $people=$staff[$task['work_code_id']]??[];
        $task['no_admission']=!isset($people[$task['technician_id']]);
        unset($people[$task['technician_id']]);
        $task['crew']=array_values($people);
    }
}

function pieceworkShares(PDO $db,array $user,array $order,array $task,array $data): array {
    $lab=$user['lab_id'];
    $tech=$task['technician_id'];
    $code=$task['work_code_id'];
    $day=pieceworkDay();
    $main=productionRate($db,$lab,$code,$tech,$day);
    $parts=$data['contributors']??[];
    requireValue(is_array($parts)&&array_is_list($parts)&&count($parts)<=9,'Проверьте состав исполнителей.');
    $shares=[$tech=>['rate'=>$main,'bp'=>10000]];
    // Keep the accepted shares of previous shifts. Returning to the same
    // technician still produces one credit per person and one fee in total.
    $remaining=10000;
    if (!empty($task['shift_id'])) {
        $history=query($db,"SELECT s.from_id,s.share_bp,r.id,r.amount FROM production_shift_requests s
            JOIN piecework_rates r ON r.lab_id=s.lab_id AND r.technician_id=s.from_id AND r.id=s.rate_id
            WHERE s.lab_id=? AND s.task_id=? AND s.outcome='accepted' ORDER BY s.revision",[$lab,$task['id']]);
        foreach ($history as $shift) {
            $id=$shift['from_id'];
            $bp=(int)$shift['share_bp'];
            $remaining-=$bp;
            if ($id===$tech) continue;
            $shares[$id]=['rate'=>['id'=>$shift['id'],'amount'=>$shift['amount']],'bp'=>($shares[$id]['bp']??0)+$bp];
            $shares[$tech]['bp']-=$bp;
        }
        requireValue($remaining>0&&10000-$remaining===(int)$task['shift_allocated'],'Проверьте доли смен.',409);
    }
    foreach ($parts as $part) {
        requireValue(is_array($part),'Укажите долю соисполнителя.');
        $id=id($part['technician_id']??null);
        $bp=money($part['percent']??null);
        requireValue(!isset($shares[$id])&&$bp>0&&$bp<$remaining,
            'Не повторяйте техников. Суммарная доля соисполнителей должна быть меньше 100%.');
        $remaining-=$bp;
        $shares[$id]=['rate'=>productionRate($db,$lab,$code,$id,$day),'bp'=>$bp];
        $shares[$tech]['bp']-=$bp;
    }
    $units=match($task['work_basis']) {
        'link'=>(int)$task['item_quantity'],
        'set'=>$task['item_unit']==='компл.'?(int)$task['item_quantity']:1,
        default=>1,
    };
    // Round the weighted sum once, then give spare kopecks to the largest
    // remainders. Identical rates on a split task still pay exactly one fee.
    $remainders=[];
    foreach ($shares as $id=>&$part) {
        $raw=$part['bp']*(int)$part['rate']['amount'];
        $part['amount']=intdiv($raw,10000)*$units+intdiv(($raw%10000)*$units,10000);
        $remainders[$id]=(($raw%10000)*$units)%10000;
    }
    unset($part);
    $extra=intdiv(array_sum($remainders)+5000,10000);
    arsort($remainders);
    foreach (array_slice(array_keys($remainders),0,$extra) as $id) $shares[$id]['amount']++;
    return ['units'=>$units,'shares'=>$shares,'review'=>(bool)($order['warranty']||$task['rework_of']||$parts||!empty($task['shift_id'])),'day'=>$day];
}

function savePiecework(PDO $db,array $user,array $task,array $work): array {
    $scope=[$user['lab_id'],$task['order_id'],$task['id']];
    foreach ($work['shares'] as $tech=>$share) {
        $saved=query($db,"INSERT INTO piecework_credits(lab_id,order_id,task_id,technician_id,rate_id,units,share_bp,amount,
            completed_at,recorded_by,review_required)
            SELECT t.lab_id,t.order_id,t.id,?,?,?,?,?,t.finished_at,?,? FROM production_tasks t
            WHERE t.lab_id=? AND t.order_id=? AND t.id=? AND (t.finished_at AT TIME ZONE dental_zone(t.lab_id))::date=?
            RETURNING task_id",[$tech,$share['rate']['id'],$work['units'],$share['bp'],$share['amount'],$user['id'],
                $work['review']?'true':'false',...$scope,$work['day']])->fetchColumn();
        requireValue((bool)$saved,'Сменился день. Проверьте ставку заново.',409);
    }
    return ['amount'=>$work['shares'][$task['technician_id']]['amount'],'review'=>$work['review']];
}

// Production approval, statement inclusion, and the actual payout are three
// distinct events. A second quality check never moves an existing credit.
function includePiecework(PDO $db,array $scope): void {
    $rows=query($db,"SELECT p.task_id,p.technician_id,COALESCE(o.quality_checked_at,partial.closed_at) AS quality_checked_at FROM piecework_credits p
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN production_tasks t ON t.lab_id=p.lab_id AND t.id=p.task_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.id=t.item_id
        LEFT JOIN piecework_decisions d ON d.lab_id=p.lab_id AND d.task_id=p.task_id
        LEFT JOIN LATERAL (
          SELECT max(j.canceled_at) AS closed_at FROM order_items j WHERE j.lab_id=o.lab_id AND j.order_id=o.id
        ) partial ON o.status IN ('delivered','closed')
        WHERE p.lab_id=? AND p.order_id=? AND p.sheet_id IS NULL AND (NOT p.review_required OR d.accepted)
          AND COALESCE(o.quality_checked_at,partial.closed_at) IS NOT NULL
          AND o.status<>'canceled' AND i.canceled_at IS NULL AND i.quality_checked_at IS NOT NULL
        ORDER BY p.technician_id,p.task_id",$scope)->fetchAll();
    if (!$rows) return;
    $sheets=[];
    foreach ($rows as $row) {
        $tech=$row['technician_id'];
        $sheets[$tech]??=query($db,"INSERT INTO piecework_sheets(lab_id,technician_id,month_start)
            VALUES (?,?,date_trunc('month',now() AT TIME ZONE dental_zone(?))::date)
            ON CONFLICT(lab_id,technician_id,month_start) WHERE paid_at IS NULL
            DO UPDATE SET month_start=excluded.month_start RETURNING id",[$scope[0],$tech,$scope[0]])->fetchColumn();
        query($db,'UPDATE piecework_credits SET sheet_id=?,closed_at=?,included_at=clock_timestamp()
            WHERE lab_id=? AND order_id=? AND task_id=? AND technician_id=? AND sheet_id IS NULL',
            [$sheets[$tech],$row['quality_checked_at'],...$scope,$row['task_id'],$tech]);
    }
}

function pieceworkReport(PDO $db,array $user,array $params): array {
    $owner=$user['role']==='owner';
    requireValue($owner||$user['role']==='technician','Выработка недоступна.',403);
    $day=optionalDate($params,'day','Дата')??pieceworkDay();
    $basis=text($params,'basis','Дата отбора',12)?:'completed';
    $dateField=match($basis) {
        'completed'=>'p.completed_at','closed'=>'COALESCE(p.closed_at,o.quality_checked_at)','included'=>'p.included_at',
        default=>throw new RequestError('Выберите основание периода.',422),
    };
    $month=substr($day,0,7).'-01';
    $args=[$user['lab_id'],$month,$month];
    $where='';
    if (!$owner) {
        $where=' AND p.technician_id=?';
        $args[]=$user['id'];
    }
    $rows=query($db,"SELECT p.task_id,p.units,p.share_bp,p.amount,p.completed_at,p.included_at,
        ($dateField AT TIME ZONE dental_zone(p.lab_id))::date AS day,COALESCE(p.closed_at,o.quality_checked_at) AS closed_at,
        u.name AS technician,p.technician_id,r.amount AS rate,r.category,r.valid_from,r.id AS rate_id,
        c.code,c.title,c.basis,t.name AS operation,t.rework_of IS NOT NULL AS rework,o.warranty,
        i.teeth,i.name AS item_name,o.number,p.order_id,p.sheet_id,s.paid_at,
        d.reason,d.accepted,p.review_required,CASE
            WHEN s.paid_at IS NOT NULL THEN 'paid'
            WHEN p.sheet_id IS NOT NULL THEN 'included'
            WHEN i.canceled_at IS NOT NULL OR o.status='canceled' THEN 'canceled'
            WHEN d.accepted=false THEN 'rejected'
            WHEN p.review_required AND d.accepted IS NULL THEN 'review'
            ELSE 'pending' END AS state
        FROM piecework_credits p JOIN production_tasks t ON t.lab_id=p.lab_id AND t.order_id=p.order_id AND t.id=p.task_id
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN order_items i ON i.lab_id=p.lab_id AND i.id=t.item_id
        JOIN users u ON u.id=p.technician_id
        JOIN piecework_rates r ON r.lab_id=p.lab_id AND r.technician_id=p.technician_id AND r.id=p.rate_id
        JOIN piecework_codes c ON c.lab_id=p.lab_id AND c.id=r.work_code_id
        LEFT JOIN piecework_decisions d ON d.lab_id=p.lab_id AND d.task_id=p.task_id
        LEFT JOIN piecework_sheets s ON s.lab_id=p.lab_id AND s.id=p.sheet_id
        WHERE p.lab_id=? AND $dateField>=(?::date::timestamp AT TIME ZONE dental_zone(p.lab_id))
          AND $dateField<((?::date+interval '1 month') AT TIME ZONE dental_zone(p.lab_id)) $where
        ORDER BY p.completed_at DESC,p.task_id,u.name,p.technician_id",$args)->fetchAll();
    $sheets=query($db,"SELECT s.id,s.month_start,u.name AS technician,s.paid_at,s.reference,s.paid_amount,
        sum(p.amount)::bigint AS amount,count(*) AS entries,md5(string_agg(p.task_id::text||':'||p.amount,',' ORDER BY p.task_id)) AS version
        FROM piecework_sheets s JOIN users u ON u.id=s.technician_id
        JOIN piecework_credits p ON p.lab_id=s.lab_id AND p.sheet_id=s.id AND p.technician_id=s.technician_id
        WHERE s.lab_id=? AND s.month_start=? $where GROUP BY s.id,u.name ORDER BY s.id DESC",
        $owner?[$args[0],$month]:[$args[0],$month,$user['id']])->fetchAll();
    if (!$owner) {
        foreach ($sheets as &$sheet) unset($sheet['reference'],$sheet['version']);
        unset($sheet);
    }
    return ['day'=>$day,'basis'=>$basis,'rows'=>$rows,'sheets'=>$sheets];
}

function pieceworkWrite(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    if ($action==='piecework-grade') {
        $tech=id($data['technician_id']??null);
        $grade=text($data,'grade','Грейд',10);
        if ($grade==='none') $grade='';
        requireValue($grade===''||isset(TECHNICIAN_GRADES[$grade]),'Укажите грейд техника.');
        $saved=query($db,"UPDATE users SET technician_grade=? WHERE lab_id=? AND id=? AND role='technician'
            AND disabled_at IS NULL RETURNING id",[$grade===''?null:$grade,$lab,$tech])->fetchColumn();
        requireValue((bool)$saved,'Техник недоступен.',404);
        return ['id'=>$saved];
    }
    if ($action==='piecework-grade-rate') {
        $code=workCode($db,$lab,$data['work_code_id']??null);
        $grade=text($data,'grade','Грейд',10,true);
        requireValue(isset(TECHNICIAN_GRADES[$grade]),'Укажите грейд.');
        $day=optionalDate($data,'valid_from','Действует с');
        requireValue($day&&$day>=pieceworkDay(),'Задним числом менять ставку нельзя.');
        $scope=[$lab,$code['id'],$grade];
        $last=query($db,'SELECT COALESCE(max(id),0) FROM piecework_grade_rates WHERE lab_id=? AND work_code_id=? AND grade=?',$scope)->fetchColumn();
        requireValue((string)$last===(string)($data['revision']??0),'Ставка изменилась. Обновите список.',409);
        return ['id'=>query($db,'INSERT INTO piecework_grade_rates(lab_id,work_code_id,grade,amount,valid_from,author_id)
            VALUES (?,?,?,?,?,?) RETURNING id',[...$scope,money($data['amount']??null),$day,$user['id']])->fetchColumn()];
    }
    if ($action==='piecework-code') {
        $code=mb_strtoupper(text($data,'code','Код операции',32,true));
        $name=text($data,'title','Название',100,true);
        $basis=text($data,'basis','Единица',10,true);
        $dispatch=text($data,'dispatch','Порядок назначения',10,true);
        requireValue(preg_match('/^[А-ЯЁA-Z0-9][А-ЯЁA-Z0-9._-]{0,31}$/uD',$code)===1,'Используйте буквы, цифры, точку, дефис или подчёркивание.');
        requireValue(in_array($basis,['item','link','set','order'],true)&&in_array($dispatch,['scan','assign'],true),'Проверьте параметры операции.');
        $id=query($db,'INSERT INTO piecework_codes(lab_id,code,title,basis,dispatch,author_id) VALUES (?,?,?,?,?,?)
            ON CONFLICT(lab_id,code) DO NOTHING RETURNING id',[$lab,$code,$name,$basis,$dispatch,$user['id']])->fetchColumn();
        requireValue((bool)$id,'Этот код уже есть в справочнике.',409);
        return ['id'=>$id];
    }
    if ($action==='piecework-rate') {
        $code=workCode($db,$lab,$data['work_code_id']??null);
        $tech=id($data['technician_id']??null);
        $args=[$lab,$code['id'],$tech];
        $allowed=$data['allowed']??null;
        $amount=$allowed?money($data['amount']??null):0;
        $category=text($data,'category','Категория ставки',80,true);
        $date=optionalDate($data,'valid_from','Действует с');
        requireValue(is_bool($allowed)&&$date&&$date>=pieceworkDay(),'Проверьте допуск и дату. Задним числом менять ставку нельзя.');
        requireValue((bool)query($db,"SELECT 1 FROM users WHERE lab_id=? AND id=? AND role='technician' AND disabled_at IS NULL",
            [$lab,$tech])->fetchColumn(),'Техник недоступен.',404);
        $last=query($db,'SELECT COALESCE(max(id),0) FROM piecework_rates WHERE lab_id=? AND work_code_id=? AND technician_id=? AND grade_rate_id IS NULL',$args)->fetchColumn();
        requireValue((string)$last===(string)($data['revision']??0),'Ставка изменилась. Обновите список.',409);
        $id=query($db,'INSERT INTO piecework_rates(lab_id,work_code_id,technician_id,amount,allowed,category,valid_from,author_id)
            VALUES (?,?,?,?,?,?,?,?) RETURNING id',[...$args,$amount,$allowed?'true':'false',$category,$date,$user['id']])->fetchColumn();
        return ['id'=>$id];
    }
    if ($action==='piecework-review') {
        $task=id($data['task_id']??null);
        $accepted=$data['accepted']??null;
        $reason=text($data,'reason','Основание решения',400,true);
        requireValue(is_bool($accepted),'Укажите решение по оплате.');
        $order=query($db,"SELECT p.order_id FROM piecework_credits p JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
            JOIN production_tasks t ON t.lab_id=p.lab_id AND t.id=p.task_id JOIN order_items i ON i.id=t.item_id
            WHERE p.lab_id=? AND p.task_id=? AND p.review_required AND p.sheet_id IS NULL AND i.canceled_at IS NULL
            AND o.status<>'canceled' LIMIT 1",[$lab,$task])->fetchColumn();
        requireValue((bool)$order,'Операция недоступна для подтверждения.',409);
        $saved=query($db,'INSERT INTO piecework_decisions(lab_id,order_id,task_id,author_id,accepted,reason)
            VALUES (?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING task_id',
            [$lab,$order,$task,$user['id'],$accepted?'true':'false',$reason])->fetchColumn();
        requireValue((bool)$saved,'Решение уже принято.',409);
        if ($accepted) includePiecework($db,[$lab,$order]);
        return ['id'=>$task];
    }
    if ($action==='piecework-paid') {
        $sheet=text($data,'id','Ведомость',19,true);
        requireValue(ctype_digit($sheet)&&($data['verified']??null)===true,'Подтвердите фактическую выплату.');
        $version=text($data,'version','Версия ведомости',32,true);
        $reference=text($data,'reference','Основание выплаты',100,true);
        requireValue(!query($db,'SELECT 1 FROM piecework_sheets WHERE lab_id=? AND lower(reference)=lower(?)',
            [$lab,$reference])->fetchColumn(),'Выплата с таким номером уже зарегистрирована.',409);
        $id=query($db,"UPDATE piecework_sheets s SET paid_at=clock_timestamp(),paid_by=?,reference=?,paid_amount=x.total
            FROM (SELECT p.sheet_id,sum(p.amount)::bigint AS total,
                md5(string_agg(p.task_id::text||':'||p.amount,',' ORDER BY p.task_id)) AS version
                FROM piecework_credits p WHERE p.lab_id=? AND p.sheet_id::text=? GROUP BY p.sheet_id) x
            WHERE s.lab_id=? AND s.id=x.sheet_id AND s.paid_at IS NULL AND x.version=? RETURNING s.id",
            [$user['id'],$reference,$lab,$sheet,$lab,$version])->fetchColumn();
        requireValue((bool)$id,'Ведомость изменилась или уже выплачена. Проверьте сумму.',409);
        return ['id'=>$id];
    }
    throw new RequestError('Действие недоступно.',404);
}
