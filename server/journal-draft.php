<?php
declare(strict_types=1);

const DRAFT_CONFLICT='Черновик изменён или уже принят в другой вкладке. Ваш ввод остался в этой форме.';

function listJournalDrafts(PDO $db,array $user,array $params): array {
    $scope=[$user['lab_id'],$user['id']];
    $count=(int)query($db,'SELECT count(*) FROM journal_drafts WHERE lab_id=? AND author_id=?',$scope)->fetchColumn();
    if (($params['count_only']??null)==='1') return ['count'=>$count];
    $page=max(1,min((int)($params['page']??1),(int)ceil($count/20)));
    $offset=($page-1)*20;
    // Keep case notes, attachments, contact details and pricing out of the switcher.
    $rows=query($db,"SELECT d.draft_id,d.revision,d.updated_at,c.name AS clinic,t.name AS doctor,b.name AS branch,
        COALESCE(d.body#>'{works,0,teeth}',d.body->'teeth','[]'::jsonb) AS teeth,
        d.body->>'incoming_id' AS incoming,d.body->>'pickup' AS pickup,d.body->>'project_id' AS project,
        COALESCE(d.body#>>'{works,0,item,name}',d.body#>>'{item,name}') AS work,
        COALESCE(jsonb_array_length(d.body->'works'),1) AS work_count
        FROM journal_drafts d JOIN clinics c ON c.lab_id=d.lab_id AND c.id=(d.body->>'clinic')::uuid
        LEFT JOIN clinic_doctors t ON t.lab_id=d.lab_id AND t.clinic_id=c.id AND t.id=NULLIF(d.body->>'doctor','')::uuid
        LEFT JOIN clinic_branches b ON b.lab_id=d.lab_id AND b.clinic_id=c.id AND b.id=NULLIF(d.body->>'branch','')::uuid
        WHERE d.lab_id=? AND d.author_id=? ORDER BY d.updated_at DESC,d.draft_id LIMIT 20 OFFSET $offset",$scope)->fetchAll();
    foreach ($rows as $index=>$row) $rows[$index]['teeth']=json_decode($row['teeth'],true,4,JSON_THROW_ON_ERROR);
    return ['rows'=>$rows,'page'=>$page,'count'=>$count];
}

function readJournalDraft(PDO $db,array $user,array $params=[]): array {
    $scope=[$user['lab_id'],$user['id']];
    $filters=['draft'=>'draft_id','revision'=>'revision','incoming'=>"body->>'incoming_id'",
        'pickup'=>"body->>'pickup'",'project'=>"body->>'project_id'"];
    $keys=array_keys(array_intersect_key($params,$filters+['fresh'=>true]));
    requireValue(count($keys)<=1,'Укажите один черновик.');
    $empty=['draft_id'=>null,'revision'=>null,'body'=>null];
    if (isset($params['fresh'])) return $empty;
    $where='';
    if ($keys) {
        $key=$keys[0];
        $where=' AND '.$filters[$key].'=?';
        $scope[]=id($params[$key]);
    }
    // Unscoped reads resume the latest personal draft for older clients.
    $row=query($db,'SELECT draft_id,revision,updated_at,body FROM journal_drafts WHERE lab_id=? AND author_id=?'.$where.
        ' ORDER BY updated_at DESC,draft_id LIMIT 1',$scope)->fetch();
    if (isset($params['draft'])) requireValue((bool)$row,'Черновик недоступен. Возможно, он уже принят или удалён.',404);
    if (!$row) return $empty;
    $row['body']=json_decode($row['body'],false,12,JSON_THROW_ON_ERROR);
    return $row;
}

// Read the same allowlist for the dialog and for the write inside the lab lock.
// No case codes, free text notes, attachments or financial snapshots leave the source.
function journalRepeatReview(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(!empty($order['handover_mode'])&&$order['status']!=='canceled',
        'Повтор доступен для неотменённых нарядов журнала.',409);
    return compositionReview($db,$user,$order,true);
}

function compositionReview(PDO $db,array $user,array $order,bool $journal): array {
    $lab=$user['lab_id'];
    $clinic=$order['clinic_id'];
    $branch=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
    $review=['id'=>$order['id'],'clinic'=>$clinic,'clinic_name'=>$order['clinic']];
    foreach (['branch'=>['clinic_branches',$branch['id']??null],'doctor'=>['clinic_doctors',$order['doctor_id']]] as $key=>[$table,$id]) {
        $review[$key]=$id?(query($db,"SELECT id,name,active FROM $table WHERE lab_id=? AND clinic_id=? AND id=?",
            [$lab,$clinic,$id])->fetch()?:null):null;
    }
    $rows=query($db,"SELECT i.id::text AS id,i.name,i.catalog_item_id,i.teeth,i.shade,i.implant_system,i.material,i.input_kind,i.quantity,i.unit AS original_unit,i.work_content,
        COALESCE(i.entry_kind,i.price_snapshot->>'kind') AS kind,i.price_snapshot->>'work_number' AS work_number,c.journal_kind,c.active,
        c.name AS current_name,c.material AS current_material,c.implant_required,c.implant_hidden,c.shade_rule,c.material_rule,c.unit,c.sku
        FROM order_items i LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id",[$lab,$order['id']])->fetchAll();
    $review['items']=[];
    foreach ($rows as $item) {
        if (!$journal) {
            $review['items'][]=officeRepeatItem($item);
            continue;
        }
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

function checkRepeatSelection(array $review,array $data,array $ids): void {
    requireValue(is_string($data['version']??null)&&hash_equals($review['version'],$data['version']),
        'Изменились наряд, врач, филиал или каталог. Обновите состав и проверьте выбор.',409);
    requireValue(is_bool($data['keep_doctor']??null)&&is_array($data['parameters']??null)
        &&count($data['parameters'])===count($ids),'Проверьте параметры повтора.');
}

function repeatOptions(array $item): array {
    $rules=workFieldRules($item,$item['kind']);
    return array_values(array_filter(['shade','implant_system','material','work_content'],
        fn($key)=>($item[$key]??'')!==''&&($rules[$key]??null)!=='hidden'&&
            ($key!=='material'||$item['current_material']==='')));
}

function repeatJournalComposition(PDO $db,array $user,array $data): array {
    $review=journalRepeatReview($db,$user,$data);
    $ids=draftList($data['item_ids']??null,20);
    requireValue($ids&&count(array_unique($ids))===count($ids),'Выберите изделия без повторов.');
    $separate=($data['separate']??false)===true;
    requireValue($separate||!readJournalDraft($db,$user)['revision'],'У вас уже есть черновик. Обновите страницу для отдельного повтора.',409);
    $explicit=(bool)array_intersect(['version','parameters','keep_doctor'],array_keys($data));
    if ($explicit) checkRepeatSelection($review,$data,$ids);
    $works=[];
    $matched=0;
    foreach ($review['items'] as $item) {
        if (!in_array($item['id'],$ids,true)) continue;
        $matched++;
        requireValue(!$item['reason'],'Работа недоступна. Обновите состав и выберите другую позицию.',409);
        $kind=$item['kind'];
        $values=['shade'=>'','implant_system'=>'','material'=>'','work_content'=>''];
        $available=repeatOptions($item);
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
    return saveJournalDraft($db,$user,['body'=>$body,'separate'=>$separate]);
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
    if (isset($raw['assignment'])) $body['assignment']=text($raw,'assignment','Задание врача',4000);
    if (isset($raw['title'])) $body['title']=text($raw,'title','Название заказа',160);
    if (isset($raw['priority'])) {
        requireValue(in_array($raw['priority'],['normal','urgent'],true),'Выберите приоритет.');
        $body['priority']=$raw['priority'];
    }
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
            $clean=journalDraftWork($db,$scope[0],$work);
            $prices=journalOneTimePrices($user,$work);
            if ($prices) $clean['one_time']=array_values($prices);
            $body['works'][]=$clean;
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

// Attach to the saved revision only. This command never accepts a replacement
// draft from the browser, and never changes the recipient of an existing case.
function attachJournalScan(PDO $db,array $user,array $data): array {
    $link=$data['attach_incoming'];
    requireValue(is_array($link)&&is_bool($link['replace']??null)&&!array_key_exists('body',$data)
        &&isset($data['draft_id'],$data['revision']),'Проверьте черновик и комплект.');
    $draft=id($data['draft_id']);
    $revision=id($data['revision']);
    $prior=readJournalDraft($db,$user,['revision'=>$revision]);
    requireValue($prior['draft_id']===$draft,DRAFT_CONFLICT,409);
    $body=json_decode(json_encode($prior['body'],JSON_THROW_ON_ERROR),true,16,JSON_THROW_ON_ERROR);
    requireValue(empty($body['incoming_id'])&&empty($body['project_id'])&&empty($body['pickup']),
        'У черновика уже есть источник.',409);
    $row=incomingScans($db,$user,['id'=>id($link['id']??null)]);
    checkScanRevision($row,$link['revision']??null);
    requireValue($row['ready'],'Проверьте входящий комплект и задание врача.',409);
    requireValue(!readJournalDraft($db,$user,['incoming'=>$row['id']])['draft_id'],
        'Комплект уже в другом черновике. Откройте его из списка черновиков.',409);
    foreach (['branch','doctor'] as $field)
        if (empty($body[$field])&&$row[$field.'_id']) $body[$field]=$row[$field.'_id'];
    $body['incoming_id']=$row['id'];
    $body['incoming_revision']=$row['revision'];
    if ($link['replace']) {
        requireValue(($link['proposal_version']??null)===$row['proposal_version']&&$row['proposal']['works'],
            'Данные задания или прайса изменились. Сверьте комплект ещё раз.',409);
        $body['works']=[];
        foreach ($row['proposal']['works'] as $work)
            $body['works'][]=['key'=>query($db,'SELECT gen_random_uuid()')->fetchColumn(),'input'=>'digital']+$work;
        $body['plan']=[];
    }
    if (empty($body['due'])&&$row['proposal']['due']) $body['due']=$row['proposal']['due'];
    // Revalidate clinic, branch, doctor, files, catalog and the entire saved form.
    $json=journalDraftBody($db,$user,$body);
    $saved=query($db,'UPDATE journal_drafts SET body=?,revision=gen_random_uuid(),updated_at=now()
        WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=? RETURNING draft_id,revision,updated_at',
        [$json,$user['lab_id'],$user['id'],$draft,$revision])->fetch();
    requireValue((bool)$saved,DRAFT_CONFLICT,409);
    return $saved;
}

function saveJournalDraft(PDO $db,array $user,array $data): array {
    if (isset($data['attach_incoming'])) return attachJournalScan($db,$user,$data);
    $body=journalDraftBody($db,$user,$data['body']??null);
    $args=[$body,$user['lab_id'],$user['id']];
    $draftId=isset($data['draft_id'])?id($data['draft_id']):null;
    if (!isset($data['revision'])) {
        // Legacy null revisions must still fail closed if another tab already saved.
        requireValue(!$draftId&&(($data['separate']??false)===true||!readJournalDraft($db,$user)['revision']),DRAFT_CONFLICT,409);
        $row=query($db,'INSERT INTO journal_drafts(body,lab_id,author_id) VALUES (?,?,?)
            ON CONFLICT DO NOTHING RETURNING draft_id,revision,updated_at',$args)->fetch();
    } else {
        $revision=id($data['revision']);
        $prior=readJournalDraft($db,$user,['revision'=>$revision]);
        requireValue($prior['body']&&(!$draftId||$prior['draft_id']===$draftId),DRAFT_CONFLICT,409);
        $fields=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        requireValue(($prior['body']->incoming_id??null)===($fields['incoming_id']??null),DRAFT_CONFLICT,409);
        foreach (['project_id'=>'project','pickup'=>'pickup'] as $field=>$filter) {
            if (empty($fields[$field])||$fields[$field]===($prior['body']->$field??null)) continue;
            $other=readJournalDraft($db,$user,[$filter=>$fields[$field]]);
            requireValue(!$other['draft_id'],'Источник уже открыт в другом черновике. Откройте его из списка черновиков.',409);
        }
        $row=query($db,'UPDATE journal_drafts SET body=?,revision=gen_random_uuid(),updated_at=now()
            WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=? RETURNING draft_id,revision,updated_at',
            [...$args,$prior['draft_id'],$revision])->fetch();
    }
    requireValue((bool)$row,DRAFT_CONFLICT,409);
    return $row;
}

function clearJournalDraft(PDO $db,array $user,mixed $revision,bool $accepting=false,?string $incoming=null,
        mixed $draftId=null,mixed $clinic=null,mixed $submitted=null): array {
    $deleted=query($db,'DELETE FROM journal_drafts WHERE lab_id=? AND author_id=? AND revision=?
        AND draft_id=COALESCE(?::uuid,draft_id) RETURNING body',
        [$user['lab_id'],$user['id'],id($revision),$draftId===null?null:id($draftId)])->fetchColumn();
    requireValue((bool)$deleted,DRAFT_CONFLICT,409);
    if ($accepting) {
        // Within the acceptance transaction. Reject stale clients trying to
        // submit the previous selection while the author is editing a number.
        $draft=json_decode($deleted,true,32,JSON_THROW_ON_ERROR);
        requireValue(($draft['clinic']??null)===$clinic,'Клиника черновика изменилась. Откройте его заново.',409);
        requireValue(($draft['incoming_id']??null)===$incoming,'Исходник черновика изменился. Откройте его заново.',409);
        if ($incoming) {
            $current=query($db,'SELECT revision FROM scan_messages WHERE lab_id=? AND id=? AND order_id IS NULL',
                [$user['lab_id'],$incoming])->fetchColumn();
            requireValue($current&&($draft['incoming_revision']??null)===$current,
                'Черновик составлен по прежней версии задания врача. Обновите страницу для сверки.',409);
        }
        $index=0;
        foreach ($draft['works']??[$draft] as $work) {
            requireValue(!isset($work['fdi_entry']),'Сначала исправьте номера FDI в черновике.',409);
            if (isset($work['one_time'])) {
                $saved=journalOneTimePrices($user,$work);
                $line=is_array($submitted)?($submitted[$index]??null):null;
                requireValue(is_array($line)&&($line['catalog_id']??null)===($work['item']['id']??null)&&
                    journalOneTimePrices($user,$line)===$saved,'Черновик содержит другие разовые цены. Обновите страницу.',409);
            }
            if (isset($work['item'])) ++$index;
        }
    }
    return ['cleared'=>true];
}
