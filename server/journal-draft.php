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

// Copy only selected deliverables. All prices, dates, source files, custody,
// production, messages and accounting belong exclusively to the original order.
function repeatJournalComposition(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(!empty($order['handover_mode']),'Повтор доступен для нарядов журнала.',409);
    $ids=draftList($data['item_ids']??null,20);
    requireValue($ids&&count(array_unique($ids))===count($ids),'Выберите изделия без повторов.');
    requireValue(!readJournalDraft($db,$user)['revision'],'У вас уже есть черновик. Завершите его или удалите перед повтором.',409);
    $lab=$user['lab_id'];
    $clinic=$order['clinic_id'];
    $rows=query($db,"SELECT i.id::text AS id,i.catalog_item_id,i.teeth,i.shade,i.implant_system,i.material,i.input_kind,
        i.price_snapshot->>'kind' AS kind,i.price_snapshot->>'work_number' AS work_number,c.journal_kind,c.active
        FROM order_items i JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id",[$lab,$order['id']])->fetchAll();
    $works=[];
    $matched=0;
    foreach ($rows as $item) {
        if (!in_array($item['id'],$ids,true)) continue;
        $matched++;
        $kind=$item['kind'];
        requireValue($item['active']&&in_array($kind,['single','model','bridge'],true)
            &&in_array($item['journal_kind'],['ask',$kind],true),'Работа в архиве или конструкция изменилась. Выберите другую позицию.',409);
        $group=$item['work_number']??$item['catalog_item_id'];
        $input=$item['input_kind'];
        if (!isset($works[$group])) {
            $works[$group]=['key'=>query($db,'SELECT gen_random_uuid()')->fetchColumn(),
                'item'=>['id'=>$item['catalog_item_id']],'kind'=>$kind,'teeth'=>[],'input'=>$input,'custom'=>[],
                'shade'=>$item['shade'],'implant_system'=>$item['implant_system'],'material'=>$item['material']];
        }
        if ($works[$group]['input']!==$input) $works[$group]['input']='custom';
        if ($kind==='single') $works[$group]['custom']['Зуб '.$item['teeth']]=$input;
        if ($item['teeth']!=='') array_push($works[$group]['teeth'],...explode(' ',$item['teeth']));
    }
    requireValue($matched===count($ids),'Состав наряда изменился. Проверьте выбранные изделия.',409);
    $branch=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    $body=['clinic'=>$clinic,'works'=>array_values($works)];
    foreach (['branch'=>['clinic_branches',$branch['id']??null],'doctor'=>['clinic_doctors',$order['doctor_id']]] as $key=>[$table,$id]) {
        if ($id&&query($db,"SELECT 1 FROM $table WHERE lab_id=? AND clinic_id=? AND id=? AND active",[$lab,$clinic,$id])->fetchColumn())
            $body[$key]=$id;
    }
    return saveJournalDraft($db,$user,['body'=>$body]);
}

function draftList(mixed $value,int $limit): array {
    requireValue(is_array($value)&&array_is_list($value)&&count($value)<=$limit&&
        count(array_filter($value,'is_string'))===count($value),'Проверьте состав черновика.');
    return $value;
}

function journalDraftWork(PDO $db,string $lab,array $work): array {
    $work=array_intersect_key($work,array_flip(['key','item','kind','teeth','shade','material','implant_system','note','input','custom']));
    foreach (['kind','shade','material','implant_system','note','input','key'] as $field)
        requireValue(is_string($work[$field]??''),'Проверьте поля работы.');
    if (isset($work['item'])) {
        requireValue(is_array($work['item']),'Проверьте выбранную работу.');
        $row=query($db,'SELECT id,name,sku,unit,material,journal_kind,implant_required FROM catalog_items WHERE lab_id=? AND id=?',
            [$lab,id($work['item']['id']??null)])->fetch();
        requireValue((bool)$row,'Работа не найдена.',404);
        $work['item']=$row;
    }
    foreach (draftList($work['teeth']??[],32) as $tooth)
        requireValue((bool)preg_match('/^[1-4][1-8]$/D',$tooth),'Проверьте номера зубов.');
    $custom=$work['custom']??[];
    requireValue(is_array($custom),'Проверьте исходники.');
    foreach ($custom as $value) requireValue(in_array($value,['physical','digital','both'],true),'Проверьте исходники.');
    $work['custom']=(object)$custom;
    return $work;
}

function journalDraftBody(PDO $db,array $user,mixed $body): string {
    requireValue(is_array($body)&&isset($body['clinic']),'Выберите клинику.');
    $scope=clinicScope($db,$user,$body['clinic']);
    $raw=$body;
    $body=array_intersect_key($body,array_flip(['clinic','doctor','branch','due','mode','plan','pickup','reference','lead_id']));
    if (!empty($body['lead_id'])) {
        $body['lead_id']=id($body['lead_id']);
        requireValue((bool)query($db,"SELECT 1 FROM users WHERE lab_id=? AND role='technician' AND id=?",
            [$scope[0],$body['lead_id']])->fetchColumn(),'Техник недоступен.',404);
    } else unset($body['lead_id']);
    if (isset($body['reference'])) $body['reference']=text($body,'reference','Номер клиники',80);
    foreach (['doctor','branch','due','mode','pickup'] as $field)
        requireValue(is_string($body[$field]??''),'Проверьте поля черновика.');
    foreach (['branch'=>'clinic_branches','doctor'=>'clinic_doctors','pickup'=>'logistics_requests'] as $field=>$table)
        if (!empty($body[$field])) requireValue((bool)query($db,"SELECT 1 FROM $table WHERE lab_id=? AND clinic_id=? AND id=?",
            [...$scope,id($body[$field])])->fetchColumn(),'Связь с другой клиникой недопустима.');
    if (array_key_exists('works',$raw)) {
        $works=$raw['works'];
        requireValue(is_array($works)&&array_is_list($works)&&count($works)>0&&count($works)<=20,'Проверьте список работ.');
        $keys=[];
        foreach ($works as $work) {
            requireValue(is_array($work),'Проверьте работу.');
            $key=id($work['key']??null);
            requireValue(!isset($keys[$key]),'Одна строка повторяется в черновике.');
            $keys[$key]=true;
            $body['works'][]=journalDraftWork($db,$scope[0],$work);
        }
    } else {
        $body+=journalDraftWork($db,$scope[0],$raw);
    }
    $plan=$body['plan']??[];
    requireValue(is_array($plan)&&is_array($plan['mapping']??[]),'Проверьте образцы.');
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
