<?php
declare(strict_types=1);
require_once __DIR__.'/office-scans.php';
require_once __DIR__.'/incoming-scans.php';

const OFFICE_CONFLICT='Черновик уже изменили, удалили или оформили в другой вкладке. Ваш ввод остался в форме.';

function officeDraftScope(PDO $db,array $user): array {
    manageClinic($user);
    requireValue(!journalPilot($db,$user),'В этой лаборатории черновики открываются из журнала.',403);
    return [$user['lab_id'],$user['id']];
}

function officeRepeatReview(PDO $db,array $user,array $data): array {
    officeDraftScope($db,$user);
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(empty($order['handover_mode'])&&$order['status']!=='canceled',
        'Выберите обычный наряд без отмены.',409);
    return compositionReview($db,$user,$order,false);
}

function officeRepeatItem(array $item): array {
    $item['reason']=null;
    if (!$item['catalog_item_id']) {
        // Historical manual entries have a unit, but no price snapshot.
        $item['kind']=match($item['original_unit']) {
            'шт.'=>'single','зв.'=>'bridge','компл.'=>'set','усл.'=>'service',default=>'',
        };
        $item['current_material']='';
        $item['implant_hidden']=true;
    } else {
        $kind=$item['kind']??'';
        $current=$item['journal_kind'];
        $item['reason']=match(true) {
            !$item['active']=>'Работа в архиве. Выберите замену в действующем прайсе.',
            $item['original_unit']!==$item['unit']=>'В прайсе изменилась единица расчёта. Выберите работу заново.',
            $kind!==''&&$kind!=='ask'&&$current!==$kind&&
                !($current==='ask'&&in_array($kind,['single','bridge','model'],true))=>'В прайсе изменился вид конструкции. Выберите работу заново.',
            default=>null,
        };
        // With an undecided historic type, leave the choice to the operator.
        $item['kind']=$current==='ask'?($kind==='ask'?'':$kind):($current??'');
    }
    $item['options']=array_values(array_filter(repeatOptions($item),
        fn($field)=>$field!=='work_content'||in_array($item['kind'],['kit','repair'],true)));
    if ($item['teeth']!==''&&$item['kind']!=='model') $item['options'][]='teeth';
    return $item;
}

// Start an independent, private draft. Do not copy the header, files, patient
// reference, receiving state, historical prices or one-off exceptions.
function repeatOfficeComposition(PDO $db,array $user,array $data): array {
    $review=officeRepeatReview($db,$user,$data);
    $ids=draftList($data['item_ids']??null,20);
    requireValue($ids&&count(array_unique($ids))===count($ids),'Выберите изделия без повторов.');
    checkRepeatSelection($review,$data,$ids);
    $selected=array_values(array_filter($review['items'],fn($item)=>in_array($item['id'],$ids,true)));
    requireValue(count($selected)===count($ids),'Состав наряда изменился. Проверьте выбранные изделия.',409);
    $body=['clinic'=>$review['clinic'],'priority'=>'normal','source'=>'digital','samples'=>['mode'=>'pending'],'rows'=>[]];
    if (!empty($review['branch']['active'])) $body['branch']=$review['branch']['id'];
    if ($data['keep_doctor']&&!empty($review['doctor']['active'])) $body['doctor_id']=$review['doctor']['id'];
    $catalog=[];
    $previous=null;
    foreach ($selected as $item) {
        requireValue(!$item['reason'],'Работа недоступна. Обновите состав и выберите другую позицию.',409);
        $fields=draftList($data['parameters'][$item['id']]??null,5);
        requireValue(!array_diff($fields,$item['options'])&&count(array_unique($fields))===count($fields),
            'Выберите доступные параметры изделия.');
        $row=['count'=>(string)$item['quantity'],
            'basis'=>$item['journal_kind']==='ask'||!$item['catalog_item_id']?$item['kind']:''];
        if ($id=$item['catalog_item_id']) {
            $row['catalog_id']=$id;
            $catalog[]=$id;
        } else {
            $row['name']=$item['name'];
            $row['price']='';
        }
        foreach (array_intersect($item['options'],$fields) as $field) $row[$field]=$item[$field];
        // A row of crowns is stored as individual units. Restore one editable
        // line only for adjacent, matching crowns with explicitly selected teeth.
        $group=$id&&$item['kind']==='single'&&$row['count']==='1'&&isset($row['teeth'])&&
            preg_match('/^[1-4][1-8]$/D',$row['teeth'])?array_diff_key($row,['teeth'=>true]):null;
        $last=count($body['rows'])-1;
        if ($group!==null&&$group===$previous&&!in_array($row['teeth'],explode(' ',$body['rows'][$last]['teeth']),true)) {
            $body['rows'][$last]['teeth'].=' '.$row['teeth'];
            $body['rows'][$last]['count']=(string)((int)$body['rows'][$last]['count']+1);
        } else {
            $row['key']=query($db,'SELECT gen_random_uuid()')->fetchColumn();
            $body['rows'][]=$row;
        }
        $previous=$group;
    }
    $rates=portalRates($db,$user['lab_id'],$body['clinic'],$body['doctor_id']??null,$catalog);
    foreach ($body['rows'] as &$row) if (isset($row['catalog_id'])) {
        $rate=$rates[$row['catalog_id']];
        $quote=officeQuote($rate['item'],$rate);
        $row['shown_price']=$quote['price'];
        $row['shown_revision']=$quote['entry_revision'];
    }
    unset($row);
    return saveOfficeDraft($db,$user,['body'=>$body]);
}

// Read-only suggestions. Neither search terms nor the original assignment
// belong in URLs, order history, messages, customer documents or a shared list.
function entrySearchScope(PDO $db,array $user,bool $journal): string {
    if (!$journal) return officeDraftScope($db,$user)[0];
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    return $user['lab_id'];
}

function officeDoctorSearch(PDO $db,array $user,array $params,bool $journal=false): array {
    $lab=entrySearchScope($db,$user,$journal);
    $q=str_replace('ё','е',mb_strtolower(text($params,'q','Фамилия врача',100,true)));
    $words=preg_split('/\s+/u',$q,5,PREG_SPLIT_NO_EMPTY);
    requireValue((bool)$words,'Укажите фамилию врача или клинику.');
    // All parts must describe the same doctor and clinic. A clinic alone
    // is already selectable from the local list in the ordinary form.
    $target=$journal?"concat_ws(' ',d.name,d.specialty,c.name,c.inn)":"d.name";
    $match=implode(' AND ',array_fill(0,count($words),"strpos(replace(dental_fold($target),'ё','е'),?)>0"));
    return query($db,"SELECT d.id,d.name,d.specialty,c.id AS clinic_id,c.name AS clinic,c.inn
        FROM clinic_doctors d JOIN clinics c ON c.lab_id=d.lab_id AND c.id=d.clinic_id
        WHERE d.lab_id=? AND d.active AND $match
        ORDER BY nullif(strpos(replace(dental_fold(d.name),'ё','е'),?),0),d.name,c.name,d.id LIMIT 30",
        [$lab,...$words,$q])->fetchAll();
}

function officeAssignmentPreview(PDO $db,array $user,array $params,bool $journal=false): array {
    require_once __DIR__.'/scan-assignment.php';
    entrySearchScope($db,$user,$journal);
    [$lab,$clinic]=clinicScope($db,$user,id($params['clinic']??null));
    $doctor=portalDoctor($db,$user,$clinic,$params);
    $result=scanAssignment($db,$lab,text($params,'assignment','Задание врача',4000,true),$journal);
    $ids=[];
    foreach ($result['works'] as $work) if ($work['item']) $ids[]=$work['item']['id'];
    if (!$ids) return $result;
    // Use the price picker's clinic tariff and plan revision. A price
    // in the pasted text is never a quote. Registration rechecks the tariff.
    $sql=catalogPriceQuery(false,false,true);
    $rows=query($db,"$sql WHERE i.lab_id=? AND i.active AND i.id=ANY(?::uuid[])",
        [$clinic,$lab,'{'.implode(',',$ids).'}'])->fetchAll();
    $catalog=array_column($rows,null,'id');
    $rates=portalRates($db,$lab,$clinic,$doctor,$ids);
    $grant=officeDiscountGrant($db,$user);
    foreach ($result['works'] as &$work) {
        if (!$work['item']) continue;
        $item=$catalog[$work['item']['id']]??null;
        requireValue($item!==null&&array_intersect_key($item,$work['item'])==$work['item'],
            'Прайс изменился. Проверьте задание ещё раз.',409);
        $work['item']=officeQuote($item,$rates[$item['id']])+$grant;
    }
    unset($work);
    return $result;
}

// Re-read the current clinic tariff and work template. The browser never supplies a trusted price or route.
function officeDraftCatalog(PDO $db,string $lab,string $clinic,string $id): array {
    $sql=catalogPriceQuery(false,false,true);
    $item=query($db,"$sql WHERE i.lab_id=? AND i.id=?",[$clinic,$lab,$id])->fetch();
    requireValue((bool)$item,'Позиция прайса недоступна.',404);
    return $item;
}

function readOfficeDraft(PDO $db,array $user,array $params): array {
    $scope=officeDraftScope($db,$user);
    if (!isset($params['draft'])) {
        $count=(int)query($db,"SELECT count(*) FROM office_drafts WHERE lab_id=? AND author_id=? AND body->>'clinic_batch' IS NULL",$scope)->fetchColumn();
        if (($params['count_only']??null)==='1') return ['count'=>$count];
        $page=max(1,min((int)($params['page']??1),(int)ceil($count/20)));
        $offset=($page-1)*20;
        $rows=query($db,"SELECT d.draft_id,d.revision,d.updated_at,c.name AS clinic,t.name AS doctor,
            d.body#>>'{rows,0,name}' AS work,jsonb_array_length(d.body->'rows') AS work_count,
            CASE WHEN d.body->>'source'='digital' AND d.body->>'source_url' IS NOT NULL THEN
                CASE WHEN d.body->>'link_expired'='true' THEN 'expired'
                    WHEN COALESCE((d.body->>'file_count')::int,0)>0 AND
                        (SELECT count(*) FROM office_draft_scans s WHERE s.lab_id=d.lab_id AND s.author_id=d.author_id
                            AND s.draft_id=d.draft_id AND s.clinic_id=c.id)=(d.body->>'file_count')::int THEN 'attached'
                    ELSE 'download' END
            END AS link_state
            FROM office_drafts d JOIN clinics c ON c.lab_id=d.lab_id AND c.id=(d.body->>'clinic')::uuid
            LEFT JOIN clinic_doctors t ON t.lab_id=c.lab_id AND t.clinic_id=c.id AND t.id=NULLIF(d.body->>'doctor_id','')::uuid
            WHERE d.lab_id=? AND d.author_id=? AND d.body->>'clinic_batch' IS NULL ORDER BY d.updated_at DESC,d.draft_id LIMIT 20 OFFSET $offset",$scope)->fetchAll();
        return ['page'=>$page,'count'=>$count,'rows'=>$rows];
    }
    $row=query($db,"SELECT d.draft_id,d.revision,d.updated_at,d.body,
        (SELECT COALESCE(json_agg(json_build_object('key',s.scan_key,'id',s.id,'name',s.title||'.'||s.format,
            'size',s.bytes,'sha256',CASE WHEN l.viewer_enabled THEN s.sha256 END)),'[]')
        FROM office_draft_scans s WHERE s.lab_id=d.lab_id AND s.author_id=d.author_id AND s.draft_id=d.draft_id
            AND s.clinic_id=(d.body->>'clinic')::uuid) AS scans
        FROM office_drafts d JOIN labs l ON l.id=d.lab_id
        WHERE d.lab_id=? AND d.author_id=? AND d.draft_id=? AND d.body->>'clinic_batch' IS NULL",
        [...$scope,id($params['draft'])])->fetch();
    requireValue((bool)$row,'Черновик недоступен. Возможно, по нему уже создали наряд.',404);
    $body=json_decode($row['body'],false,12,JSON_THROW_ON_ERROR);
    $row['body']=$body;
    $row['scans']=json_decode($row['scans'],true,5,JSON_THROW_ON_ERROR);
    $active=[];
    foreach ($body->rows as $item) {
        if (isset($item->one_time)) owner($user);
        if (!isset($item->catalog_id)) continue;
        $item->catalog=officeDraftCatalog($db,$scope[0],$body->clinic,$item->catalog_id);
        if ($item->catalog['active']) $active[]=$item->catalog_id;
    }
    $rates=portalRates($db,$scope[0],$body->clinic,($body->doctor_id??'')?:null,$active);
    $grant=officeDiscountGrant($db,$user);
    foreach ($body->rows as $item) if (isset($item->catalog_id,$rates[$item->catalog_id]))
        $item->catalog=officeQuote($item->catalog,$rates[$item->catalog_id])+$grant;
    return $row;
}

function officeDraftStrings(array $raw,array $keys): array {
    $out=array_intersect_key($raw,array_flip($keys));
    foreach ($out as $value) requireValue(is_string($value)&&mb_strlen($value)<=500,'Проверьте поля черновика.');
    return $out;
}

function officeDraftBody(PDO $db,array $user,mixed $raw): string {
    requireValue(is_array($raw),'Проверьте черновик.');
    $scope=clinicScope($db,$user,id($raw['clinic']??null));
    $body=officeDraftStrings($raw,['clinic','branch','doctor_id','doctor','due','priority','title','reference','source','pickup']);
    $assignment=text($raw,'assignment','Задание врача',4000);
    if ($assignment!=='') $body['assignment']=$assignment;
    if (isset($raw['adjustment'])) $body['adjustment']=officeAdjustment($raw['adjustment']);
    requireValue(in_array($body['source']??null,['digital','physical'],true)&&
        in_array($body['priority']??null,['normal','urgent'],true),'Проверьте источник и приоритет.');
    $url=scanLink($raw);
    requireValue(is_bool($raw['link_expired']??false),'Проверьте состояние ссылки на сканы.');
    if ($url!=='') {
        requireValue($body['source']==='digital'&&empty($body['pickup']),'Ссылку можно добавить только к цифровому наряду.');
        $body['source_url']=$url;
        if (!empty($raw['link_expired'])) $body['link_expired']=true;
    } else requireValue(empty($raw['link_expired']),'Укажите ссылку на сканы.');
    foreach (['branch'=>'clinic_branches','doctor_id'=>'clinic_doctors','pickup'=>'logistics_requests'] as $field=>$table)
        if (!empty($body[$field])) requireValue((bool)query($db,"SELECT 1 FROM $table WHERE lab_id=? AND clinic_id=? AND id=?",
            [...$scope,id($body[$field])])->fetchColumn(),'Связь с другой клиникой недопустима.');
    if (!empty($raw['manual'])) $body['manual']=true;
    if (($raw['scan_issue']??false)===true) $body['scan_issue']=true;
    // The form contains only opaque keys. Accept file contents through the checked upload path.
    $count=$raw['file_count']??0;
    requireValue(is_int($count)&&$count>=0&&$count<=20,'К наряду можно приложить до 20 сканов.');
    if (isset($raw['scan_keys'])) {
        $keys=array_map('id',draftList($raw['scan_keys'],20));
        requireValue(count(array_unique($keys))===count($keys)&&count($keys)<=$count,'Проверьте список сканов.');
        $body['scan_keys']=$keys;
    }
    if ($count) {
        $body['file_count']=$count;
        $body['selection']=id($raw['selection']??null);
    }
    $rows=$raw['rows']??null;
    requireValue(is_array($rows)&&array_is_list($rows)&&count($rows)<=20,'Проверьте список работ.');
    $body['rows']=[];
    $keys=[];
    foreach ($rows as $row) {
        requireValue(is_array($row),'Проверьте строку работы.');
        $key=id($row['key']??null);
        requireValue(!isset($keys[$key]),'Одна строка повторяется в черновике.');
        $keys[$key]=true;
        $line=officeDraftStrings($row,['key','teeth','count','basis','name','price','material','shade','implant_system','work_content']);
        if (($row['manual_count']??false)===true) $line['manual_count']=true;
        $prices=journalOneTimePrices($user,$row,true);
        if ($prices) {
            requireValue(isset($row['catalog_id']),'Разовая цена доступна для работы из прайса.');
            $line['one_time']=array_values($prices);
        }
        requireValue(in_array($line['basis']??'',['','single','bridge','set','service','model'],true),'Проверьте единицу расчёта.');
        if (isset($row['catalog_id'])) {
            $line['catalog_id']=id($row['catalog_id']);
            $catalog=officeDraftCatalog($db,$scope[0],$scope[1],$line['catalog_id']);
            $line['name']=$catalog['name'];
            requireValue(is_int($row['shown_price']??null)&&is_string($row['shown_revision']??null),'Проверьте тариф работы.');
            $line['shown_price']=$row['shown_price'];
            $line['shown_revision']=$row['shown_revision'];
        }
        $body['rows'][]=$line;
    }
    $plan=$raw['samples']??[];
    requireValue(is_array($plan)&&is_array($plan['mapping']??[]),'Проверьте передачу слепков.');
    $sample=officeDraftStrings($plan,['mode','received_from','contact','window_from','window_to','visit_date','address','branch']);
    requireValue(in_array($sample['mode']??'',['pending','here','collect','existing'],true),'Выберите способ получения слепков.');
    if (isset($sample['branch'])) requireValue($sample['branch']===($body['branch']??null),'Проверьте филиал.');
    if (isset($plan['revision'])) {
        requireValue(is_int($plan['revision']),'Проверьте версию филиала.');
        $sample['revision']=$plan['revision'];
    }
    if (isset($plan['shipment_count'])) $sample['shipment_count']=countValue($plan['shipment_count'],20);
    if (isset($plan['shipment_contents'])) $sample['shipment_contents']=draftList($plan['shipment_contents'],20);
    foreach ($plan['mapping']??[] as $key=>$list) $sample['mapping'][$key]=draftList($list,20);
    foreach (draftList($plan['shipment_ids']??[],20) as $shipment) {
        requireValue((bool)query($db,'SELECT 1 FROM logistics_shipments s JOIN logistics_requests r
            ON r.lab_id=s.lab_id AND r.id=s.request_id WHERE s.lab_id=? AND r.clinic_id=? AND s.id=?',
            [...$scope,id($shipment)])->fetchColumn(),'Проверьте клинику выбранного образца.');
        $sample['shipment_ids'][]=$shipment;
    }
    // A previous confirmation that the courier can come is never replayed on resume.
    $body['samples']=$sample;
    return json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}

function saveOfficeDraft(PDO $db,array $user,array $data): array {
    $scope=officeDraftScope($db,$user);
    $body=officeDraftBody($db,$user,$data['body']??null);
    if (!isset($data['draft_id'])&&!isset($data['revision']))
        return query($db,'INSERT INTO office_drafts(body,lab_id,author_id) VALUES (?,?,?)
            RETURNING draft_id,revision,updated_at',[$body,...$scope])->fetch();
    $prior=query($db,'SELECT body FROM office_drafts WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=? FOR UPDATE',
        [...$scope,id($data['draft_id']??null),id($data['revision']??null)])->fetchColumn();
    requireValue((bool)$prior,OFFICE_CONFLICT,409);
    $before=json_decode($prior,true,12,JSON_THROW_ON_ERROR);
    requireValue(empty($before['clinic_batch']),OFFICE_CONFLICT,409);
    $after=json_decode($body,true,12,JSON_THROW_ON_ERROR);
    if (array_column($before['rows'],'one_time')) owner($user);
    if (isset($before['adjustment'])) {
        requireValue(array_key_exists('adjustment',$data['body']),'Откройте черновик в обновлённой версии Dental.',409);
        requireValue($before['clinic']===$after['clinic']||!isset($after['adjustment']),
            'Для другой клиники согласуйте скидку или надбавку заново.',409);
    }
    if (isset($before['source_url'])) {
        requireValue(array_key_exists('source_url',$data['body']),'Откройте черновик в обновлённой версии Dental.',409);
        requireValue($before['clinic']===$after['clinic']||!isset($after['source_url']),
            'При смене клиники уберите ссылку предыдущей клиники.',409);
        requireValue(empty($before['link_expired'])||!empty($after['link_expired'])||$before['source_url']!==($after['source_url']??''),
            'Срок действия этой ссылки истёк. Вставьте новую ссылку.');
    }
    syncOfficeScans($db,[...$scope,$data['draft_id']],$before,$after);
    $row=query($db,'UPDATE office_drafts SET body=?,revision=gen_random_uuid(),updated_at=now()
        WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=? RETURNING draft_id,revision,updated_at',
        [$body,...$scope,id($data['draft_id']??null),id($data['revision']??null)])->fetch();
    requireValue((bool)$row,OFFICE_CONFLICT,409);
    return $row;
}

function clearOfficeDraft(PDO $db,array $user,array $data,?array $order=null): array {
    $scope=officeDraftScope($db,$user);
    $row=query($db,"DELETE FROM office_drafts WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=? AND body->>'clinic_batch' IS NULL
        RETURNING body->>'clinic' AS clinic,body->>'pickup' AS pickup,body->>'scan_issue' AS scan_issue,body->>'selection' AS selection",
        [...$scope,id($data['draft_id']??null),id($data['revision']??null)])->fetch();
    requireValue((bool)$row,OFFICE_CONFLICT,409);
    if (($order['accept_now']??false)===true)
        requireValue($row['scan_issue']!=='true','Сначала проверьте список сканов или сохраните заявку без приёмки.',409);
    if ($order!==null) requireValue(($row['pickup']??'')===($order['pickup']??'')
        &&$row['clinic']===($order['clinic']??null),'Черновик относится к другой клинике или заявке на забор.',409);
    return ['cleared'=>true]+($order===null&&$row['selection']?['selection'=>$row['selection']]:[]);
}
