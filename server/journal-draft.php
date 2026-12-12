<?php
declare(strict_types=1);

const DRAFT_CONFLICT='Черновик изменён или уже принят в другой вкладке. Ваш ввод остался в этой форме.';

function readJournalDraft(PDO $db,array $user): array {
    $row=query($db,'SELECT revision,updated_at,body FROM journal_drafts WHERE lab_id=? AND author_id=?',
        [$user['lab_id'],$user['id']])->fetch();
    if (!$row) return ['revision'=>null,'body'=>null];
    $row['body']=json_decode($row['body'],false,12,JSON_THROW_ON_ERROR);
    return $row;
}

function draftList(mixed $value,int $limit): array {
    requireValue(is_array($value)&&array_is_list($value)&&count($value)<=$limit&&
        count(array_filter($value,'is_string'))===count($value),'Проверьте состав черновика.');
    return $value;
}

function journalDraftBody(PDO $db,array $user,mixed $body): string {
    requireValue(is_array($body)&&isset($body['clinic']),'Выберите клинику.');
    $scope=clinicScope($db,$user,$body['clinic']);
    $body=array_intersect_key($body,array_flip(['clinic','doctor','branch','item','kind','teeth','shade',
        'due','note','mode','input','custom','plan','pickup']));
    foreach (['doctor','branch','kind','shade','due','note','mode','input','pickup'] as $field)
        requireValue(is_string($body[$field]??''),'Проверьте поля черновика.');
    foreach (['branch'=>'clinic_branches','doctor'=>'clinic_doctors','pickup'=>'logistics_requests'] as $field=>$table)
        if (!empty($body[$field])) requireValue((bool)query($db,"SELECT 1 FROM $table WHERE lab_id=? AND clinic_id=? AND id=?",
            [...$scope,id($body[$field])])->fetchColumn(),'Связь с другой клиникой недопустима.');
    if (isset($body['item'])) {
        $item=$body['item'];
        requireValue(is_array($item),'Проверьте выбранную работу.');
        $row=query($db,'SELECT id,name,sku FROM catalog_items WHERE lab_id=? AND id=?',
            [$scope[0],id($item['id']??null)])->fetch();
        requireValue((bool)$row,'Работа не найдена.',404);
        $body['item']=$row;
    }
    foreach (draftList($body['teeth']??[],32) as $tooth)
        requireValue((bool)preg_match('/^[1-4][1-8]$/D',$tooth),'Проверьте номера зубов.');
    $plan=$body['plan']??[];
    $custom=$body['custom']??[];
    requireValue(is_array($plan)&&is_array($custom)&&is_array($plan['mapping']??[]),'Проверьте образцы.');
    foreach ($custom as $value) requireValue(in_array($value,['physical','digital','both'],true),'Проверьте исходники.');
    $plan=array_intersect_key($plan,array_flip(['mode','received_from','contact','window_from','window_to','visit_date',
        'shipment_count','shipment_contents','shipment_ids','mapping']));
    foreach (['mode','received_from','contact','window_from','window_to','visit_date'] as $field)
        requireValue(is_string($plan[$field]??''),'Проверьте получение образцов.');
    if (isset($plan['shipment_count'])) countValue($plan['shipment_count'],20);
    draftList($plan['shipment_contents']??[],20);
    foreach ($plan['mapping']??[] as $list) draftList($list,20);
    foreach (draftList($plan['shipment_ids']??[],20) as $shipment)
        requireValue((bool)query($db,'SELECT 1 FROM logistics_shipments s JOIN logistics_requests r
            ON r.lab_id=s.lab_id AND r.id=s.request_id WHERE s.lab_id=? AND r.clinic_id=? AND s.id=?',
            [...$scope,id($shipment)])->fetchColumn(),'Проверьте клинику выбранного образца.');
    $body['plan']=(object)$plan;
    $body['custom']=(object)$custom;
    $json=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    requireValue(strlen($json)<=65536,'Черновик слишком большой.');
    return $json;
}

function saveJournalDraft(PDO $db,array $user,array $data): array {
    $body=journalDraftBody($db,$user,$data['body']??null);
    $args=[$body,$user['lab_id'],$user['id']];
    $row=($data['revision']??null)===null
        ?query($db,'INSERT INTO journal_drafts(body,lab_id,author_id) VALUES (?,?,?)
            ON CONFLICT DO NOTHING RETURNING revision,updated_at',$args)->fetch()
        :query($db,'UPDATE journal_drafts SET body=?,revision=gen_random_uuid(),updated_at=now()
            WHERE lab_id=? AND author_id=? AND revision=? RETURNING revision,updated_at',
            [...$args,id($data['revision'])])->fetch();
    requireValue((bool)$row,DRAFT_CONFLICT,409);
    return $row;
}

function clearJournalDraft(PDO $db,array $user,mixed $revision): array {
    $deleted=query($db,'DELETE FROM journal_drafts WHERE lab_id=? AND author_id=? AND revision=? RETURNING revision',
        [$user['lab_id'],$user['id'],id($revision)])->fetchColumn();
    requireValue((bool)$deleted,DRAFT_CONFLICT,409);
    return ['cleared'=>true];
}
