<?php
declare(strict_types=1);

// writeWorkspace serializes changes to rules and orders on the same lab row.
function clinicIntakeRule(PDO $db,array $scope): ?array {
    return query($db,'SELECT r.*,u.role,u.disabled_at FROM clinic_intake_rules r
        JOIN users u ON u.lab_id=r.lab_id AND u.id=r.author_id
        WHERE r.lab_id=? AND r.clinic_id=? ORDER BY r.revision DESC LIMIT 1',$scope)->fetch()?:null;
}

function changeIntakeRule(PDO $db,array $user,array $data): array {
    owner($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $terms=clinicAccrualRule($db,...$scope);
    $previous=clinicIntakeRule($db,$scope);
    $revision=$previous['revision']??0;
    $mode=$data['mode']??null;
    requireValue(in_array($mode,['manual','self','delivery'],true),'Выберите порядок приёмки.');
    requireValue(($data['revision']??null)===$revision,'Правило изменилось. Обновите список клиник.',409);
    if ($mode!=='manual') {
        requireValue(($data['confirmed']??false)===true,'Подтвердите автоматическую приёмку.');
        requireValue($terms['accrual_revision']>0&&$terms['accrual_basis']!=='review'&&
            ($data['accrual']??null)===$terms['accrual_revision']&&($data['partial']??null)===$terms['allow_partial_handoff'],
            'Сверьте основание начисления и условия выдачи в карточке клиники.',409);
    }
    query($db,'INSERT INTO clinic_intake_rules(lab_id,clinic_id,revision,mode,accrual_revision,partial_handoff,author_id)
        VALUES (?,?,?,?,?,?,?)',[...$scope,$revision+1,$mode,$terms['accrual_revision'],(int)$terms['allow_partial_handoff'],$user['id']]);
    return ['revision'=>$revision+1];
}

function portalDecision(PDO $db,array $scope): ?array {
    $row=query($db,'SELECT revision,outcome,collection FROM portal_intake_decisions
        WHERE lab_id=? AND order_id=?',$scope)->fetch();
    if (!$row) return null;
    $row['collection']=json_decode($row['collection']??'null',true,4,JSON_THROW_ON_ERROR);
    return $row;
}

// Whitelist a window and a count. Never accept shipment IDs, courier identity,
// proof of receipt or an arbitrary destination from the clinic.
function portalCollection(array $data,array $order): ?array {
    if (!isset($data['collection'])) return null;
    $c=$data['collection'];
    requireValue(is_array($c)&&$order['source']==='physical'&&$order['branch_snapshot']&&empty($data['pickup']),
        'Для забора слепка выберите филиал и физический заказ.');
    [$day,$from,$to]=visitWindow($c);
    requireValue($day>=journalToday()&&$day<=$order['due_on'],'Проверьте дату забора и срок заказа.');
    $branch=json_decode($order['branch_snapshot'],true,8,JSON_THROW_ON_ERROR);
    $contact=text($c,'contact','Контакт',200)?:branchContact($branch);
    requireValue($contact!=='','Укажите контакт на точке.');
    return ['visit_date'=>$day,'window_from'=>$from,'window_to'=>$to,'contact'=>$contact,
        'shipment_count'=>countValue($c['shipment_count']??1,20)];
}

function collectionExpired(array $c): bool {
    return $c['visit_date'].' '.$c['window_to']<=(new DateTimeImmutable('now',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d H:i');
}

function acceptPortalCollection(PDO $db,array $user,array $order,array $collection,array $data): void {
    $scope=[$order['lab_id'],$order['id']];
    $count=query($db,'SELECT count(*) FROM order_items WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
    $defer=($data['defer_collection']??false)===true;
    if (!$defer) {
        requireValue(!collectionExpired($collection),'Окно забора прошло. Отложите привязку и согласуйте новый визит.',409);
        requireValue(!query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=? AND kind='pickup'
            AND status<>'canceled'",$scope)->fetchColumn(),'У заказа уже есть забор. Проверьте визит.',409);
    }
    configureJournalInputs($db,$user,$order['id'],array_fill(0,$count,'physical'),
        $defer?['mode'=>'pending']:['mode'=>'collect']+$collection);
}

function portalReviewReason(PDO $db,array $order,array $intake,array $rule,?array $basket,array $data,?array $collection): ?string {
    if ($rule['accrual_revision']!==$intake['accrual_revision']||$rule['partial_handoff']!==$intake['allow_partial_handoff']
        ||$intake['accrual_basis']==='review'||!$intake['requires_handover']) return 'terms';
    if (!$basket||empty($data['basket_version'])||!$intake['priced']||$intake['extra_operations']) return 'price';
    foreach ($basket['lines'] as $line) {
        $kind=$line['rate']['kind']??null;
        if (in_array($kind,['repair','kit'],true)) {
            if (($line['work_content']??'')===''&&($line['raw'][1]??'')==='') return 'composition';
        } elseif (!in_array($kind,['single','bridge','model'],true)) return 'composition';
    }
    if (!empty($intake['tooth_conflict'])) return 'composition';
    if ($intake['missing']||$intake['pending']) return 'parameters';
    if ($intake['missing_plans']) return 'plan';
    if ($order['due_on']<journalToday()||$order['priority']==='urgent') return 'deadline';
    if ($rule['mode']==='delivery'&&!$order['branch_snapshot']) return 'branch';
    if ($order['source']==='physical'&&(!$collection||collectionExpired($collection))) return 'collection';
    if (trim($order['case_code'])!==''&&query($db,'SELECT 1 FROM orders WHERE lab_id=? AND id<>? AND lower(trim(case_code))=lower(trim(?))',
        [$order['lab_id'],$order['id'],$order['case_code']])->fetchColumn()) return 'duplicate';
    return null;
}

function processPortalSubmission(PDO $db,array $user,string $id,array $data,?array $basket): bool {
    $lab=$user['lab_id'];
    $clinic=$user['clinic_id'];
    $rule=clinicIntakeRule($db,[$lab,$clinic]);
    $automatic=($rule['mode']??'manual')!=='manual';
    if (!$automatic&&!isset($data['collection'])) return false;
    $order=visibleOrder($db,$user,$id);
    $collection=portalCollection($data,$order);
    $scope=[$lab,$id];
    query($db,"INSERT INTO portal_intake_decisions(lab_id,order_id,clinic_id,revision,outcome,collection)
        VALUES (?,?,?,?,'manual',?)",[...$scope,$clinic,$rule['revision']??null,$collection?json_encode($collection,JSON_THROW_ON_ERROR):null]);
    if (!$automatic) return false;
    $reason='personal';
    if (!empty($user['clinic_doctor_id'])&&$rule['role']==='owner'&&$rule['disabled_at']===null) {
        // Only this one transition for the newly inserted order is delegated.
        // The policy author is resolved in this lab, never taken from the payload.
        $actor=['lab_id'=>$lab,'id'=>$rule['author_id'],'role'=>$rule['role'],'clinic_id'=>null,'clinic_doctor_id'=>null,
            'automatic_intake'=>true];
        $intake=portalIntake($db,$actor,$order);
        $reason=$intake?portalReviewReason($db,$order,$intake,$rule,$basket,$data,$collection):'terms';
        if (!$reason) {
            $db->exec('SAVEPOINT portal_registration');
            try {
                applyChange($db,$actor,'status',['id'=>$id,'status'=>'accepted','handover_mode'=>$rule['mode'],
                    'intake_version'=>$intake['version']]);
                $reason='accepted';
            } catch (RequestError $e) {
                if (!in_array($e->getCode(),[409,422],true)) throw $e;
                $db->exec('ROLLBACK TO SAVEPOINT portal_registration');
                $reason='review';
            }
            $db->exec('RELEASE SAVEPOINT portal_registration');
        }
    }
    query($db,'UPDATE portal_intake_decisions SET outcome=? WHERE lab_id=? AND order_id=?',[$reason,...$scope]);
    return $reason==='accepted';
}
