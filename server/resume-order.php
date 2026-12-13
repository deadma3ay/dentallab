<?php
declare(strict_types=1);

// Trial imports themselves never issue orders. Only a separate owner decision may
// transfer a fully identified, unbilled case, inside the workspace transaction.
function resumeBlock(array $order,array $rows): ?string {
    if ($order['closed']||$order['delivered']) return 'Наряд уже закрыт или передан. Он останется в архиве.';
    if ($order['charged']||$order['paid']||$order['paid_on']||array_intersect(['handoff','document'],array_column($rows,'type')))
        return 'Есть документы, передача или расчёты. Сначала нужна отдельная финансовая сверка.';
    if (!is_int($order['price']??null)||!in_array('item',array_column($rows,'type'),true))
        return 'Нужна расширенная копия с изделиями и согласованной стоимостью.';
    $open=$visits=[];
    foreach ($rows as $row) {
        if ($row['type']==='operation'&&empty($row['closed'])) {
            if (!isset($row['item_key'])) return 'Сначала разберите общую операцию по наряду. Нельзя дублировать её по изделиям.';
            $open[$row['item_key']]=true;
        }
        if ($row['type']==='fitting'&&!isset($row['closed'])) {
            if (!isset($row['item_key'])||isset($visits[$row['item_key']]))
                return 'Согласуйте одну ближайшую примерку на каждое изделие и укажите его код.';
            $visits[$row['item_key']]=true;
        }
    }
    foreach ($rows as $row) if ($row['type']==='item'&&!isset($open[$row['key']]))
        return 'Для каждого изделия нужен незаконченный этап. Готовые изделия требуют отдельной сверки выдачи.';
    return null;
}

function resumeCard(PDO $db,array $user,array $params): array {
    trialAccess($db,$user);
    $card=trialOrderCard($db,$user,$params);
    requireValue(!$card['live'],'Наряд уже перенесён. Откройте его по ссылке из архива.',409);
    requireValue(!$card['blocked'],$card['blocked']??'',409);
    $linked=committedPayers($db,$user['lab_id'],$card['source'],$card['organization'])[$card['order']['payer']]??null;
    requireValue(!$linked||!$card['clinic_id']||$linked===$card['clinic_id'],'Этот код плательщика уже привязан к другой клинике.',409);
    if ($linked) $card['clinic_id']=$linked;
    return $card;
}

function resumeOptions(PDO $db,array $user,array $params): array {
    $card=resumeCard($db,$user,$params);
    $scope=[$user['lab_id']];
    $catalog=query($db,"SELECT id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule,production_template FROM catalog_items
        WHERE lab_id=? AND active AND production_template<>'[]'::jsonb ORDER BY name,id",$scope)->fetchAll();
    foreach ($catalog as &$item) {
        $item['steps']=array_column(json_decode($item['production_template'],true,8,JSON_THROW_ON_ERROR),'name');
        unset($item['production_template']);
    }
    return ['today'=>journalToday(),'clinic_id'=>$card['clinic_id'],'catalog'=>$catalog,
        'clinics'=>query($db,'SELECT id,name,inn FROM clinics WHERE lab_id=? ORDER BY name,id',$scope)->fetchAll(),
        'doctors'=>query($db,'SELECT id,clinic_id,name FROM clinic_doctors WHERE lab_id=? AND active ORDER BY name,id',$scope)->fetchAll(),
        'branches'=>query($db,'SELECT id,clinic_id,name,address FROM clinic_branches WHERE lab_id=? AND active ORDER BY name,id',$scope)->fetchAll(),
        'technicians'=>query($db,"SELECT id,name FROM users WHERE lab_id=? AND role='technician' AND disabled_at IS NULL ORDER BY name,id",$scope)->fetchAll()];
}

// Office read model deliberately omits rates, statement numbers and amounts.
function resumeHistory(PDO $db,array $scope): ?array {
    $record=query($db,"SELECT t.batch_number,t.external_key,t.prior_case,t.approved_at,t.plan->'history' AS history,
        a.legacy_number,b.as_of FROM trial_work_transfers t
        JOIN trial_archive_orders a ON a.lab_id=t.lab_id AND a.batch_number=t.batch_number AND a.external_key=t.external_key
        JOIN trial_import_batches b ON b.lab_id=t.lab_id AND b.number=t.batch_number
        WHERE t.lab_id=? AND t.order_id=?",$scope)->fetch();
    if (!$record) return null;
    $record['history']=json_decode($record['history'],true,8,JSON_THROW_ON_ERROR);
    return $record;
}

function resumeRoutes(PDO $db,string $lab,array $lines,array $works,array $items,array $operations,string $due): array {
    $routes=$stock=$used=$checkpoints=[];
    foreach ($lines as $i=>$line) {
        $item=$items[$i];
        $template=json_decode(query($db,'SELECT production_template FROM catalog_items WHERE lab_id=? AND id=? AND active',
            [$lab,$line['catalog_id']])->fetchColumn()?:'[]',true,8,JSON_THROW_ON_ERROR);
        $mapping=$works[$i]['steps']??null;
        requireValue(is_array($mapping)&&array_is_list($mapping)&&count($mapping)===count($template),
            'Сопоставьте каждый этап текущего шаблона с операцией исходного наряда.',409);
        $steps=[];
        $last=journalToday();
        foreach ($template as $n=>$step) {
            $choice=$mapping[$n];
            requireValue(is_array($choice),'Проверьте этапы.');
            $key=text($choice,'key','Код операции',80,true);
            $op=$operations[$key]??null;
            requireValue($op&&($op['item_key']??null)===$item['key']&&!isset($used[$key]),
                'Операцию можно выбрать только один раз и только для своего изделия.');
            $used[$key]=true;
            requireValue($op['quantity']===$line['quantity']&&$op['unit']===$item['unit'],
                'Количество и единица операции '.$key.' должны совпасть с изделием. Проверьте нормы.');
            if (!empty($op['closed'])) {
                requireValue(!$steps,'Завершённый этап нельзя ставить после незаконченного. Проверьте порядок операций.');
                continue;
            }
            requireValue(($step['work_basis']??null)!=='order',
                'Общая подготовка наряда требует отдельной сверки. Привяжите к изделиям только индивидуальные открытые операции.',409);
            $person=query($db,"SELECT id,name FROM users WHERE lab_id=? AND id=? AND role='technician' AND disabled_at IS NULL",
                [$lab,id($choice['technician_id']??null)])->fetch();
            requireValue((bool)$person,'Выберите действующего техника своей лаборатории.',409);
            $day=optionalDate($choice,'due_on','Срок операции');
            requireValue($day&&$day>=$last&&$day<=$due,'Укажите сроки операций по порядку, от сегодняшнего дня до сдачи.');
            $last=$day;
            $step['assignee']=$person['name'];
            $step['technician_id']=$person['id'];
            $step['due_on']=$day;
            $step['origin']=$key;
            $step['line_qty']=$line['quantity'];
            $checkpoints[$key]=[$i,count($steps),$day];
            $steps[]=$step;
            foreach ([$step,...($step['extra_materials']??[])] as $supply) {
                $m=$supply['material_id'];
                if (!$m) continue;
                if (!isset($stock[$m])) {
                    $material=stockMaterial($db,$lab,$m);
                    $stock[$m]=array_intersect_key($material,array_flip(['name','sku','unit']))+
                        ['required'=>0,'free'=>max(0,usableStock($material)-(int)$material['reserved'])];
                }
                $stock[$m]['required']+=$supply['quantity']*$line['quantity'];
            }
        }
        requireValue($steps!==[],'Для каждого изделия укажите оставшиеся этапы.');
        $routes[]=$steps;
    }
    foreach ($operations as $op) if (empty($op['closed']))
        requireValue(isset($used[$op['key']]),'Операция '.$op['key'].' не назначена. Проверьте шаблон и соответствия.');
    return [$routes,$stock,$checkpoints];
}

function resumeVisits(array $rows,mixed $visits,array $checkpoints,array $operations,string $due): array {
    requireValue(is_array($visits)&&array_is_list($visits)&&count($visits)===count($rows),'Сверьте все примерки.');
    $result=[];
    foreach ($rows as $index=>$row) {
        $visit=$visits[$index];
        requireValue(is_array($visit)&&($visit['key']??null)===$row['key'],'Проверьте код примерки.');
        $key=text($visit,'operation','Этап перед примеркой',80,true);
        requireValue(isset($checkpoints[$key])&&$operations[$key]['item_key']===$row['item_key'],'Укажите незаконченный этап этого изделия.');
        [$item,$position,$earliest]=$checkpoints[$key];
        [$day,$from,$to]=fittingDates($visit);
        requireValue($day>=$earliest&&$day<=$due,'Примерка должна быть между выбранным этапом и сдачей.');
        $mode=$visit['mode']??null;
        requireValue(in_array($mode,['self','digital'],true),'Выберите самовывоз или цифровую примерку.');
        $result[]=['key'=>$row['key'],'item'=>$item,'position'=>$position,'operation'=>$key,'mode'=>$mode,
            'visit_date'=>$day,'window_from'=>$from,'window_to'=>$to,
            'address'=>text($visit,'address','Адрес примерки',350,$mode==='self'),
            'contact'=>text($visit,'contact','Контакт',200,true)];
    }
    return $result;
}

function resumeWork(PDO $db,array $user,array $data,bool $confirm): array {
    $card=resumeCard($db,$user,$data);
    $old=$card['order'];
    [$lab,$clinic]=clinicScope($db,$user,$data['clinic']??null);
    requireValue(!$card['clinic_id']||$clinic===$card['clinic_id'],'У этого плательщика уже есть связь с другой клиникой.',409);
    $ref=journalReference($db,$user,['clinic'=>$clinic,'reference'=>$old['number']]);
    requireNewClinicWork($db,[$lab,$clinic],$ref['reference'],$old['case']);
    requireValue(!$ref['matches']&&!query($db,"SELECT 1 FROM orders o LEFT JOIN trial_work_transfers t
        ON t.lab_id=o.lab_id AND t.order_id=o.id WHERE o.lab_id=? AND o.clinic_id=?
        AND (dental_fold(t.prior_case)=dental_fold(?) OR dental_fold(o.case_code)=dental_fold(?)) LIMIT 1",[$lab,$clinic,$old['case'],$old['case']])->fetchColumn(),
        'Такой номер или код случая уже есть у клиники. Проверьте возможный дубль в журнале.',409);
    [$doctor,$doctorName]=orderDoctor($db,$lab,$clinic,$data);
    requireValue((bool)$doctor,'Выберите врача клиники.');
    $branch=selectClinicBranch($db,$lab,$clinic,$data['branch']??null);
    $mode=$data['handover_mode']??null;
    requireValue($mode==='self'||($mode==='delivery'&&$branch),'Укажите способ выдачи. Для доставки нужен филиал.');
    $due=optionalDate($data,'due_on','Срок наряда');
    requireValue($due&&$due>=journalToday(),'Согласуйте текущий срок наряда.');
    $byType=$history=[];
    foreach ($card['rows'] as $row) {
        if ($row['type']!=='fitting'||!isset($row['closed'])) $byType[$row['type']][]=$row;
        if ($row['type']==='package'||!empty($row['closed']))
            $history[]=array_intersect_key($row,array_flip(['type','name','key','item_key','technician','closed','holder']));
    }
    $items=$byType['item'];
    $works=$data['works']??null;
    requireValue(is_array($works)&&array_is_list($works)&&count($works)===count($items)&&count($works)<=20,
        'Сопоставьте все изделия в порядке исходного наряда. Максимум 20 изделий.');
    $scope=['clinic'=>$clinic,'doctor_id'=>$doctor];
    $composition=[];
    foreach ($items as $i=>$item) {
        $w=$works[$i];
        requireValue(is_array($w)&&($w['key']??null)===$item['key'],'Проверьте код изделия.');
        $rate=journalRate($db,$user,$scope+['catalog_id'=>$w['catalog_id']??null]);
        $composition[]=['catalog_id'=>$rate['catalog_id'],'version'=>$rate['version'],'quantity'=>$item['quantity']]+
            array_intersect_key($w,array_flip(['kind','teeth','source','shade','implant_system','work_content','note','material','no_charge_reason']));
    }
    [$first,$title,$lines,$units,$inputs]=journalComposition($db,$user,$scope+['works'=>$composition],$mode,$items);
    requireValue(count($lines)===count($items),'Отдельные коронки должны иметь свои коды изделий. Разделите исходные строки.');
    $total=$current=0;
    $summary=[];
    foreach ($items as $i=>$item) {
        $quote=$units[$i]['rate'];
        // Some archives price a bridge as a single piece, not per tooth.
        requireValue($item['quantity']===$lines[$i]['quantity']||
            ($quote['kind']==='bridge'&&$item['quantity']===1&&$item['unit']!=='зв.'),
            'Количество изделия '.$item['key'].' не совпадает с составом.');
        $lines[$i]['quantity']=$item['quantity'];
        $total+=$item['quantity']*$item['price'];
        if (!$quote['current_price']) $current=null;
        elseif ($current!==null) $current+=$item['quantity']*$quote['current_price'];
        $summary[]=['key'=>$item['key'],'catalog'=>$quote['name'],'current'=>$quote['current_price'],'price'=>$quote['price'],
            'no_charge_reason'=>$units[$i]['no_charge_reason'],
            'quantity'=>$item['quantity'],'unit'=>$item['unit'],'teeth'=>$lines[$i]['teeth']];
    }
    requireValue($total===$old['price']&&$total<=10000000000,'Сумма изделий не совпадает с нарядом или превышает лимит.');
    $operations=array_column($byType['operation'],null,'key');
    [$routes,$stock,$checkpoints]=resumeRoutes($db,$lab,$lines,$works,$items,$operations,$due);
    $visits=resumeVisits($byType['fitting']??[],$data['visits']??[],$checkpoints,$operations,$due);
    $opening=openingForOrder($db,$lab,$card,$routes);
    $reason=text($data,'reason','Основание переноса',300,true);
    $clinicName=query($db,'SELECT name,inn FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetch();
    $orderData=$scope+['title'=>mb_substr($old['name'],0,160),'source'=>array_diff($inputs,['physical'])?'digital':'physical',
        'branch'=>$branch['id']??null,'priority'=>'normal','items'=>$lines,'due_on'=>$due];
    $acceptance=['units'=>$units,'handover_mode'=>$mode,'allow_partial_handoff'=>$first['allow_partial_handoff']];
    $plan=compact('old','branch','doctorName','clinicName','reason','orderData','acceptance','inputs','routes','stock','visits','history','works','opening')
        +['batch'=>$card['number'],'source'=>$card['source'],'organization'=>$card['organization'],'rows'=>$card['rows']];
    $version=documentVersion($plan,$total);
    if (!$confirm) return compact('version','summary','current','total','stock','history','visits','routes','doctorName','clinicName','opening')
        +['accrual_basis'=>$first['accrual_basis']];
    requireValue(($data['verified']??null)===true,'Подтвердите сверку переноса, резервов и отсутствие старых начислений.');
    requireValue(hash_equals($version,text($data,'version','Версия сверки',64,true)),
        'Изменились условия переноса. Проверьте состав, сроки, тариф и доступный остаток заново.',409);

    $created=createOrder($db,$user,$orderData+['case_code'=>'DL-'.strtoupper(bin2hex(random_bytes(6)))],$acceptance);
    requireValue($created['total']===$total,'Стоимость заказа изменилась.',409);
    $id=$created['id'];
    $ids=[$lab,$id];
    configureJournalInputs($db,$user,$id,$inputs,['mode'=>'pending']);
    query($db,"UPDATE orders SET status='accepted',clinic_reference=? WHERE lab_id=? AND id=?",[$ref['reference'],...$ids]);
    addEvent($db,$user,$id,'accepted');
    query($db,"UPDATE order_items SET pricing_source='legacy' WHERE lab_id=? AND order_id=?",$ids);
    $itemIds=query($db,'SELECT id FROM order_items WHERE lab_id=? AND order_id=? ORDER BY id',$ids)->fetchAll(PDO::FETCH_COLUMN);
    foreach ($routes as $i=>$steps) {
        buildProductionPlan($db,$user,visibleOrder($db,$user,$id),true,(string)$itemIds[$i],$steps);
        foreach ($steps as $n=>$step) {
            $task=query($db,'UPDATE production_tasks SET agreed_due_on=? WHERE lab_id=? AND order_id=? AND item_id=? AND position=? RETURNING id',
                [$step['due_on'],...$ids,$itemIds[$i],$n])->fetchColumn();
            requireValue((bool)$task,'Не удалось связать этапы производства.',409);
            $plan['routes'][$i][$n]['task_id']=$task;
        }
    }
    foreach ($visits as $i=>$visit) {
        $task=$plan['routes'][$visit['item']][$visit['position']]['task_id'];
        $result=scheduleFitting($db,$user,visibleOrder($db,$user,$id),$visit+['checkpoints'=>[$task]]);
        $plan['visits'][$i]['fitting_id']=$result['id'];
    }
    query($db,'INSERT INTO trial_work_transfers(lab_id,batch_number,source,organization,external_key,payer_key,
        clinic_id,prior_case,order_id,approved_by,version,plan) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [$lab,$card['number'],$card['source'],$card['organization'],$old['key'],$old['payer'],$clinic,$old['case'],
            $id,$user['id'],$version,json_encode($plan,JSON_THROW_ON_ERROR)]);
    return $created;
}
