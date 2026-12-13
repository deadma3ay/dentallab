<?php
declare(strict_types=1);

function reserveRuleSettings(PDO $db,string $lab): array {
    $policy=query($db,'SELECT h.revision,h.reviewer_id,h.allowance,l.journal_enabled FROM dental_reserve_authority h
        JOIN labs l ON l.id=h.lab_id WHERE h.lab_id=?',[$lab])->fetch();
    $policy['options']=$policy['journal_enabled']?journalLeadOptions($db,$lab):[];
    $policy['history']=query($db,"SELECT p.revision,p.allowance,p.changed_at,u.name AS author,root.name AS reviewer
        FROM production_reserve_rules p JOIN users u ON u.lab_id=p.lab_id AND u.id=p.changed_by
        LEFT JOIN users t ON t.lab_id=p.lab_id AND t.id=p.reviewer_id
        LEFT JOIN users root ON root.lab_id=t.lab_id AND root.id=COALESCE(t.login_user_id,t.id)
        WHERE p.lab_id=? ORDER BY p.revision DESC LIMIT 10",[$lab])->fetchAll();
    return ['reserve_rule'=>$policy];
}

function saveReserveRule(PDO $db,array $user,array $data,int $allowance): void {
    $lab=$user['lab_id'];
    $policy=query($db,'SELECT h.*,l.journal_enabled FROM dental_reserve_authority h
        JOIN labs l ON l.id=h.lab_id WHERE h.lab_id=?',[$lab])->fetch();
    $revision=$data['revision']??null;
    $explicit=array_key_exists('reviewer_id',$data);
    requireValue(($revision===null&&!$explicit&&!$policy['reviewer_id'])||$revision===$policy['revision'],
        'Правило резерва изменилось. Обновите настройки и проверьте назначение.',409);
    $reviewer=$explicit?$data['reviewer_id']:$policy['reviewer_id'];
    $member=$login=null;
    if ($reviewer!==null) {
        $reviewer=id($reviewer);
        requireValue($policy['journal_enabled'],'Назначение старшего доступно в журнале.',409);
        $access=query($db,"SELECT t.auth_revision AS member,root.auth_revision AS login
            FROM users t JOIN users root ON root.lab_id=t.lab_id AND root.id=COALESCE(t.login_user_id,t.id)
            WHERE t.lab_id=? AND t.id=? AND t.role='technician' AND t.disabled_at IS NULL AND root.disabled_at IS NULL",
            [$lab,$reviewer])->fetch();
        requireValue((bool)$access,'Старший техник недоступен. Выберите действующего сотрудника.',404);
        $member=$access['member'];
        $login=$access['login'];
    }
    if ($policy['allowance']===$allowance&&$policy['reviewer_id']===$reviewer) return;
    query($db,'INSERT INTO production_reserve_rules(lab_id,revision,allowance,reviewer_id,member_revision,login_revision,changed_by)
        VALUES(?,?,?,?,?,?,?)',[$lab,$policy['revision']+1,$allowance,$reviewer,$member,$login,$user['id']]);
    query($db,'UPDATE labs SET production_reserve_allowance=? WHERE id=?',[$allowance,$lab]);
    if ($reviewer!==null) routeExtraReserve($db,$lab);
}

function routeExtraReserve(PDO $db,string $lab,?string $request=null): void {
    query($db,"INSERT INTO notifications(lab_id,user_id,type,event_key,target,reference_id)
        SELECT lab_id,reviewer_id,'reserve_review','reserve-review:'||request_id||':'||rule_revision,'production',order_id
        FROM dental_reserve_inbox WHERE lab_id=? AND (?::uuid IS NULL OR request_id=?)
        ON CONFLICT(lab_id,user_id,event_key) DO NOTHING",[$lab,$request,$request]);
}

function reserveReviewInbox(PDO $db,array $user,array $params): array {
    if ($user['role']!=='technician') return [];
    $scope=[$user['lab_id'],$user['id']];
    $filter='';
    if (!empty($params['order'])) {
        $filter=' AND order_id=?';
        $scope[]=id($params['order']);
    }
    $offset=10*(min(100000,max(1,(int)($params['reserve_page']??1)))-1);
    // Limit data to the technical decision. No other operations or party information.
    $row=query($db,"WITH incoming AS (
        SELECT request_id,quantity,reason,requested_at,rule_revision,material_revision,required_quantity,
            reserved_quantity,authorized_quantity,norm,allowance_at_request,production_paused_at IS NOT NULL AS paused,
            number,priority,due_on,operation,item_name,teeth,requester,material,sku,unit
        FROM dental_reserve_inbox WHERE lab_id=? AND reviewer_id=? $filter
    ), selection AS (
        SELECT *,row_number() OVER seq AS pos FROM incoming
        WINDOW seq AS (ORDER BY (priority='urgent') DESC,due_on,requested_at,request_id)
        ORDER BY pos LIMIT 10 OFFSET least($offset,(SELECT greatest(0,(count(*)-1)/10*10) FROM incoming))
    ) SELECT (SELECT count(*) FROM incoming) AS count,jsonb_agg(to_jsonb(s)-'pos' ORDER BY pos) AS rows FROM selection s",
        $scope)->fetch();
    return $row['count']?['reserve_inbox'=>['count'=>$row['count'],'page'=>1+intdiv(min($offset,$row['count']-1),10),
        'rows'=>json_decode($row['rows'],true,8,JSON_THROW_ON_ERROR)]]:[];
}

function checkReserveAuthority(PDO $db,array $user,array $data): void {
    requireValue($user['role']==='technician','Действие доступно старшему технику.',403);
    $revision=query($db,'SELECT revision FROM dental_reserve_authority WHERE lab_id=? AND reviewer_id=?',
        [$user['lab_id'],$user['id']])->fetchColumn();
    requireValue($revision!==false,'Согласование материалов вам не назначено.',403);
    requireValue(($data['rule_revision']??null)===$revision,'Ответственный или допуск изменились. Обновите запросы.',409);
}

function reviewExtraReserve(PDO $db,array $user,array $data): array {
    checkReserveAuthority($db,$user,$data);
    $row=query($db,'SELECT d.*,v.production_paused_at FROM dental_reserve_inbox v
        JOIN dental_production_demands d ON d.lab_id=v.lab_id AND d.order_id=v.order_id AND d.id=v.task_id AND d.material_id=v.material_id
        WHERE v.lab_id=? AND v.reviewer_id=? AND v.request_id=?',
        [$user['lab_id'],$user['id'],id($data['request_id']??null)])->fetch();
    requireValue((bool)$row,'Запрос уже рассмотрен или недоступен. Обновите список.',409);
    $payload=array_intersect_key($data,array_flip(['request_id','material_revision','decision','note','rule_revision']));
    return changeProductionReserve($db,$user,['id'=>$row['order_id'],'production_paused_at'=>$row['production_paused_at']],
        $row,'production-reserve-senior',$payload);
}
