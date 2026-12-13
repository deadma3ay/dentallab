<?php
declare(strict_types=1);

// All notices are internal. Deliver to a role, including when one login owns
// more than one profile. Superseded assignments must not contribute to unread.
function notifyDentalTechnician(PDO $db,string $lab,string $project,string $tech,int $revision): void {
    notify($db,$lab,'project_review',"project-review:$project:$revision",'dental_project',$project,'account',$tech);
}

function notifyDentalResult(PDO $db,string $lab,string $project): void {
    $row=query($db,'SELECT created_by,state,creator_enabled FROM dental_current_reviews WHERE lab_id=? AND id=?',
        [$lab,$project])->fetch();
    requireValue((bool)$row,'Проект изменился. Откройте актуальную сверку.',409);
    $type=$row['state']==='approved'?'project_approved':'project_rejected';
    notify($db,$lab,$type,'project-result:'.$project,'dental_project',$project,'account',$row['created_by']);
    if (!$row['creator_enabled']) notify($db,$lab,$type,'project-result:'.$project,'dental_project',$project,'owners');
}

function recheckDentalRecipients(PDO $db,string $lab,string $member): void {
    $rows=query($db,"SELECT r.* FROM dental_current_reviews r WHERE lab_id=? AND (
        (state='pending' AND NOT technician_enabled AND (technician_id=? OR technician_login=?))
        OR (state<>'pending' AND NOT creator_enabled AND (created_by=? OR creator_login=?)
            AND NOT EXISTS (SELECT 1 FROM dental_projects d WHERE d.lab_id=r.lab_id AND d.clinic_id=r.clinic_id
                AND d.guid=r.guid AND d.order_id IS NOT NULL AND d.revision>=r.revision)))",
        [$lab,$member,$member,$member,$member])->fetchAll();
    foreach ($rows as $row) {
        if ($row['state']!=='pending') {
            notifyDentalResult($db,$lab,$row['id']);
            continue;
        }
        $key=implode(':',['project-transfer',$row['id'],$row['assignment_revision'],$row['tech_access'],$row['tech_login_access']]);
        notify($db,$lab,'project_transfer',$key,'dental_project',$row['id'],'owners');
    }
}

function dentalNoticeFilter(string $role): string {
    $scope=match ($role) {
        'technician'=>"notifications.type='project_review' AND r.technician_enabled AND r.technician_id=notifications.user_id
            AND r.state='pending' AND notifications.event_key='project-review:'||r.id||':'||r.assignment_revision",
        'owner','administrator'=>"(notifications.type IN ('project_approved','project_rejected') AND r.state<>'pending'
            AND (r.created_by=notifications.user_id".($role==='owner'?' OR NOT r.creator_enabled':'')."))".
            ($role==='owner'?" OR (notifications.type='project_transfer' AND r.state='pending' AND NOT r.technician_enabled
                AND notifications.event_key='project-transfer:'||r.id||':'||r.assignment_revision||':'||r.tech_access||':'||r.tech_login_access)":""),
        default=>'false'
    };
    return " AND (target<>'dental_project' OR EXISTS (SELECT 1 FROM dental_current_reviews r
        WHERE r.lab_id=notifications.lab_id AND r.id=notifications.reference_id AND ($scope)))";
}

function transferDentalProject(PDO $db,array $user,array $data): array {
    requireValue(journalEnabled($db,$user),'Недоступно.',403);
    $lab=$user['lab_id'];
    $project=id($data['id']??null);
    $tech=id($data['technician_id']??null);
    $reason=text($data,'reason','Основание передачи',300,true);
    $row=query($db,"SELECT * FROM dental_current_reviews WHERE lab_id=? AND id=? AND state='pending'",
        [$lab,$project])->fetch();
    requireValue((bool)$row,'Сверка недоступна или уже завершена.',409);
    requireValue(($data['assignment_revision']??null)===$row['assignment_revision'],'Ответственный изменился. Обновите сверку.',409);
    requireValue($tech!==$row['technician_id']&&in_array($tech,array_column(journalLeadOptions($db,$lab),'id'),true),
        'Выберите другого действующего техника.',409);
    $revision=$row['assignment_revision']+1;
    query($db,'INSERT INTO dental_project_transfers(lab_id,project_id,revision,previous_id,technician_id,author_id,reason)
        VALUES(?,?,?,?,?,?,?)',[$lab,$project,$revision,$row['technician_id'],$tech,$user['id'],$reason]);
    query($db,'UPDATE dental_projects SET technician_id=?,assignment_revision=? WHERE lab_id=? AND id=?',
        [$tech,$revision,$lab,$project]);
    notifyDentalTechnician($db,$lab,$project,$tech,$revision);
    return ['id'=>$project,'assignment_revision'=>$revision];
}

function dentalTransferHistory(PDO $db,string $lab,array $projects): array {
    if (!$projects) return [];
    $byProject=[];
    $changes=query($db,'SELECT h.project_id,h.revision,h.reason,h.changed_at,a.name AS author,u.name AS previous,t.name AS technician
        FROM dental_project_transfers h JOIN users u ON u.lab_id=h.lab_id AND u.id=h.previous_id
        JOIN users t ON t.lab_id=h.lab_id AND t.id=h.technician_id JOIN users a ON a.lab_id=h.lab_id AND a.id=h.author_id
        WHERE h.lab_id=? AND h.project_id=ANY(?::uuid[]) ORDER BY h.revision DESC',
        [$lab,'{'.implode(',',$projects).'}'])->fetchAll();
    foreach ($changes as $change) $byProject[$change['project_id']][]=$change;
    return $byProject;
}

function projectDraftState(PDO $db,array $user,array $project): array {
    $saved=readJournalDraft($db,$user,['project'=>$project['id']]);
    if (!$saved['draft_id']) $saved=readJournalDraft($db,$user);
    $body=json_decode(json_encode($saved['body']??[],JSON_THROW_ON_ERROR),true,16,JSON_THROW_ON_ERROR);
    $state=['revision'=>$saved['revision'],'draft_id'=>$saved['draft_id'],'mode'=>'free'];
    if (!$body) return [$state,[]];
    if (($body['project_id']??null)===$project['id']) return [['mode'=>'same']+$state,$body];
    $busy=($body['clinic']??null)!==$project['clinic_id']||!empty($body['project_id'])||!empty($body['pickup'])||!empty($body['incoming_id'])||
        !empty($body['plan'])||!isset($body['works']);
    foreach ($body['works']??[] as $work) {
        if (!empty($work['item'])||!empty($work['teeth'])||!empty($work['custom'])||
            ($work['input']??'digital')!=='digital'||($work['kind']??'single')!=='single') $busy=true;
        foreach (['note','shade','implant_system','material','work_content','fdi_entry','no_input_reason'] as $name)
            if (($work[$name]??'')!=='') $busy=true;
    }
    return [['mode'=>$busy?'busy':'compatible']+$state,$body];
}

function openDentalProject(PDO $db,array $user,array $data): array {
    requireValue(journalEnabled($db,$user),'Недоступно.',403);
    $lab=$user['lab_id'];
    $project=id($data['id']??null);
    $row=query($db,"SELECT p.id,p.clinic_id,p.mapping FROM dental_projects p
        JOIN dental_current_reviews r ON r.lab_id=p.lab_id AND r.id=p.id
        WHERE p.lab_id=? AND p.id=? AND p.state='approved' AND p.mapping IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM dental_projects d WHERE d.lab_id=p.lab_id AND d.clinic_id=p.clinic_id
                AND d.guid=p.guid AND d.order_id IS NOT NULL)",[$lab,$project])->fetch();
    requireValue((bool)$row,'Наряд уже принят или версия изменилась. Обновите сверку.',409);
    [$state,$body]=projectDraftState($db,$user,$row);
    if ($state['mode']==='same') return ['revision'=>$state['revision'],'draft_id'=>$state['draft_id']];
    $separate=($data['separate']??false)===true;
    if ($separate) {
        $state=['mode'=>'free','revision'=>null];
        $body=[];
    }
    requireValue($state['mode']!=='busy','У вас есть незавершённый черновик. Продолжите его перед переносом проекта.',409);
    requireValue(array_key_exists('draft_revision',$data)&&$data['draft_revision']===$state['revision'],
        'Черновик изменился. Проверьте его перед заполнением.',409);
    $items=array_column(dentalProjectItems($db,$lab),null,'id');
    $works=[];
    foreach (json_decode($row['mapping'],true,12,JSON_THROW_ON_ERROR) as $mapped) {
        $item=$mapped['item'];
        requireValue(($items[$item['id']]??null)==$item,'Шаблон изменился. Нужна повторная сверка.',409);
        $works[]=['key'=>query($db,'SELECT gen_random_uuid()')->fetchColumn(),'input'=>'digital','custom'=>[],
            'implant_system'=>'','note'=>'','material'=>$item['material']!==''?$item['material']:$mapped['material']]+$mapped;
    }
    $body['clinic']=$row['clinic_id'];
    $body['project_id']=$project;
    $body['works']=$works;
    return saveJournalDraft($db,$user,['body'=>$body,'revision'=>$state['revision'],'separate'=>$separate]);
}
