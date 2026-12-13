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

// Read the same allowlist for the dialog and for the write inside the lab lock.
// No case codes, free text notes, attachments or financial snapshots leave the source.
function journalRepeatReview(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(!empty($order['handover_mode'])&&$order['status']!=='canceled',
        'Повтор доступен для неотменённых нарядов журнала.',409);
    $lab=$user['lab_id'];
    $clinic=$order['clinic_id'];
    $branch=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    $review=['id'=>$order['id'],'clinic'=>$clinic,'clinic_name'=>$order['clinic']];
    foreach (['branch'=>['clinic_branches',$branch['id']??null],'doctor'=>['clinic_doctors',$order['doctor_id']]] as $key=>[$table,$id]) {
        $review[$key]=$id?(query($db,"SELECT id,name,active FROM $table WHERE lab_id=? AND clinic_id=? AND id=?",
            [$lab,$clinic,$id])->fetch()?:null):null;
    }
    $rows=query($db,"SELECT i.id::text AS id,i.name,i.catalog_item_id,i.teeth,i.shade,i.implant_system,i.material,i.input_kind,i.quantity,i.unit AS original_unit,i.work_content,
        i.price_snapshot->>'kind' AS kind,i.price_snapshot->>'work_number' AS work_number,c.journal_kind,c.active,
        c.name AS current_name,c.material AS current_material,c.implant_required,c.implant_hidden,c.shade_rule,c.material_rule,c.unit,c.sku
        FROM order_items i LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id",[$lab,$order['id']])->fetchAll();
    $review['items']=[];
    foreach ($rows as $item) {
        $kind=$item['kind'];
        $item['reason']=match (true) {
            !$item['active']=>'Работа в архиве или отсутствует в каталоге',
            !in_array($kind,['single','model','bridge','repair','kit'],true)||!in_array($item['journal_kind'],['ask',$kind],true)
                =>'Изменился вид конструкции',
            in_array($kind,['kit','repair'],true)&&$item['original_unit']!==$item['unit']=>'Изменилась единица тарифа',
            !$item['input_kind']=>'Не указан вид исходника',
            default=>null,
        };
        $review['items'][]=$item;
    }
    $review['version']=hash('sha256',json_encode([$lab,$user['id'],$review],JSON_THROW_ON_ERROR));
    return $review;
}

function repeatJournalComposition(PDO $db,array $user,array $data): array {
    $review=journalRepeatReview($db,$user,$data);
    $ids=draftList($data['item_ids']??null,20);
    requireValue($ids&&count(array_unique($ids))===count($ids),'Выберите изделия без повторов.');
    requireValue(!readJournalDraft($db,$user)['revision'],'У вас уже есть черновик. Завершите его или удалите перед повтором.',409);
    $explicit=(bool)array_intersect(['version','parameters','keep_doctor'],array_keys($data));
    if ($explicit) {
        requireValue(is_string($data['version']??null)&&hash_equals($review['version'],$data['version']),
            'Изменились наряд, врач, филиал или каталог. Обновите состав и проверьте выбор.',409);
        requireValue(is_bool($data['keep_doctor']??null)&&is_array($data['parameters']??null)
            &&count($data['parameters'])===count($ids),'Проверьте параметры повтора.');
    }
    $works=[];
    $matched=0;
    foreach ($review['items'] as $item) {
        if (!in_array($item['id'],$ids,true)) continue;
        $matched++;
        requireValue(!$item['reason'],'Работа недоступна. Обновите состав и выберите другую позицию.',409);
        $kind=$item['kind'];
        $values=['shade'=>'','implant_system'=>'','material'=>'','work_content'=>''];
        $rules=workFieldRules($item,$kind);
        $available=array_keys(array_filter($values,fn($key)=>($item[$key]??'')!==''&&($rules[$key]??null)!=='hidden'&&
            ($key!=='material'||$item['current_material']===''),ARRAY_FILTER_USE_KEY));
        // Older clients submit only item_ids. A reviewed selection always specifies every item.
        $fields=$explicit?draftList($data['parameters'][$item['id']]??null,4):array_diff($available,['work_content']);
        requireValue(!array_diff($fields,$available)&&count(array_unique($fields))===count($fields),
            'Выберите доступные параметры изделия.');
        foreach ($fields as $field) $values[$field]=$item[$field];
        $group=json_encode([$item['catalog_item_id'],$kind,$item['work_number'],
            $kind==='single'?null:$item['id'],$values],JSON_THROW_ON_ERROR);
        $input=$item['input_kind'];
        if (!isset($works[$group])) {
            $works[$group]=['key'=>query($db,'SELECT gen_random_uuid()')->fetchColumn(),
                'item'=>['id'=>$item['catalog_item_id']],'kind'=>$kind,'teeth'=>[],'input'=>$input,'custom'=>[]]+$values;
            if (in_array($kind,['repair','kit'],true)) $works[$group]['quantity']=(string)$item['quantity'];
        }
        if ($works[$group]['input']!==$input) $works[$group]['input']='custom';
        if ($kind==='single') $works[$group]['custom']['Зуб '.$item['teeth']]=$input;
        if ($item['teeth']!=='') array_push($works[$group]['teeth'],...explode(' ',$item['teeth']));
    }
    requireValue($matched===count($ids),'Состав наряда изменился. Проверьте выбранные изделия.',409);
    $body=['clinic'=>$review['clinic'],'works'=>array_values($works)];
    if (!empty($review['branch']['active'])) $body['branch']=$review['branch']['id'];
    if (!empty($review['doctor']['active'])&&(!$explicit||$data['keep_doctor'])) $body['doctor']=$review['doctor']['id'];
    return saveJournalDraft($db,$user,['body'=>$body]);
}

function draftList(mixed $value,int $limit): array {
    requireValue(is_array($value)&&array_is_list($value)&&count($value)<=$limit&&
        count(array_filter($value,'is_string'))===count($value),'Проверьте состав черновика.');
    return $value;
}

function journalDraftWork(PDO $db,string $lab,array $work): array {
    $requiresImplant=($work['requires_implant']??false)===true;
    $work=array_intersect_key($work,array_flip(['key','item','kind','teeth','fdi_entry','shade','material','implant_system','note','input','custom','quantity','work_content','no_input_reason']));
    // Keep an unfinished edit private to the draft. Only the validated list
    // of individual numbers can become part of a production order.
    if (isset($work['fdi_entry'])) $work['fdi_entry']=text($work,'fdi_entry','Номера FDI',129);
    if (array_key_exists('quantity',$work)) {
        $qty=$work['quantity'];
        requireValue((is_int($qty)||is_string($qty))&&preg_match('/^[0-9]{0,3}$/D',(string)$qty),'Проверьте количество по тарифу.');
        $work['quantity']=(string)$qty;
    }
    $work['work_content']=text($work,'work_content','Состав работы',300);
    if (isset($work['no_input_reason'])) $work['no_input_reason']=text($work,'no_input_reason','Основание работы без исходника',240);
    if ($requiresImplant) $work['requires_implant']=true;
    foreach (['kind','shade','material','implant_system','note','input','key'] as $field)
        requireValue(is_string($work[$field]??''),'Проверьте поля работы.');
    if (isset($work['item'])) {
        requireValue(is_array($work['item']),'Проверьте выбранную работу.');
        $row=query($db,'SELECT id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule FROM catalog_items WHERE lab_id=? AND id=?',
            [$lab,id($work['item']['id']??null)])->fetch();
        requireValue((bool)$row,'Работа не найдена.',404);
        $work['item']=$row;
    }
    foreach (draftList($work['teeth']??[],32) as $tooth)
        requireValue((bool)preg_match('/^[1-4][1-8]$/D',$tooth),'Проверьте номера зубов.');
    $custom=$work['custom']??[];
    requireValue(is_array($custom),'Проверьте исходники.');
    foreach ($custom as $value) requireValue(in_array($value,['physical','digital','both','none'],true),'Проверьте исходники.');
    $work['custom']=(object)$custom;
    return $work;
}

function journalDraftBody(PDO $db,array $user,mixed $body): string {
    requireValue(is_array($body)&&isset($body['clinic']),'Выберите клинику.');
    $scope=clinicScope($db,$user,$body['clinic']);
    $raw=$body;
    $body=array_intersect_key($body,array_flip(['incoming_id','clinic','doctor','branch','due','mode','plan','pickup','reference','lead_id']));
    if (isset($raw['incoming_id'])) {
        $receipt=checkScanDraft($db,$user,$raw);
        requireValue(($raw['incoming_revision']??null)===$receipt['revision'],
            'Черновик составлен по прежней версии задания врача. Обновите страницу для сверки.',409);
        $body['incoming_revision']=$receipt['revision'];
    }
    if (($body['mode']??null)==='delivery'&&isset($raw['delivery_to']))
        $body['delivery_to']=draftDestination($db,$scope,$raw['delivery_to']);
    if (isset($raw['project_id'])) {
        $body['project_id']=id($raw['project_id']);
        requireValue((bool)query($db,"SELECT 1 FROM dental_projects WHERE lab_id=? AND clinic_id=? AND id=? AND state='approved'",
            [...$scope,$body['project_id']])->fetchColumn(),'Проверьте проект и клинику.',409);
    }
    if (!empty($body['lead_id'])) {
        $body['lead_id']=id($body['lead_id']);
        requireValue((bool)query($db,"SELECT 1 FROM users WHERE lab_id=? AND role='technician' AND id=?",
            [$scope[0],$body['lead_id']])->fetchColumn(),'Техник недоступен.',404);
    } else unset($body['lead_id']);
    if (isset($body['reference'])) $body['reference']=text($body,'reference','Номер клиники',80);
    if (!empty($raw['available_at'])) {
        $input=text($raw,'available_at','Готовность исходников',16,true);
        $at=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$input,LabClock::zone());
        requireValue($at&&$at->format('Y-m-d\TH:i')===$input,'Проверьте время готовности исходников.');
        $body['available_at']=$input;
    }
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

function clearJournalDraft(PDO $db,array $user,mixed $revision,bool $accepting=false,?string $incoming=null): array {
    $deleted=query($db,'DELETE FROM journal_drafts WHERE lab_id=? AND author_id=? AND revision=? RETURNING body',
        [$user['lab_id'],$user['id'],id($revision)])->fetchColumn();
    requireValue((bool)$deleted,DRAFT_CONFLICT,409);
    if ($accepting) {
        // Within the acceptance transaction. Reject stale clients trying to
        // submit the previous selection while the author is editing a number.
        $draft=json_decode($deleted,true,32,JSON_THROW_ON_ERROR);
        requireValue(($draft['incoming_id']??null)===$incoming,'Исходник черновика изменился. Откройте его заново.',409);
        if ($incoming) {
            $current=query($db,'SELECT revision FROM scan_messages WHERE lab_id=? AND id=? AND order_id IS NULL',
                [$user['lab_id'],$incoming])->fetchColumn();
            requireValue($current&&($draft['incoming_revision']??null)===$current,
                'Черновик составлен по прежней версии задания врача. Обновите страницу для сверки.',409);
        }
        foreach ($draft['works']??[$draft] as $work)
            requireValue(!isset($work['fdi_entry']),'Сначала исправьте номера FDI в черновике.',409);
    }
    return ['cleared'=>true];
}
