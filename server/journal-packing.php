<?php
declare(strict_types=1);

// The selection always consists of explicit ids, never the current filter.
// Re-read every order in the user's lab both for preview and under the write lock.
function journalBatch(PDO $db,array $user,mixed $ids,bool $papers=false): array {
    requireValue(is_array($ids)&&array_is_list($ids)&&$ids&&count($ids)<=60,'Выберите от 1 до 60 нарядов.');
    $ids=array_map('id',$ids);
    requireValue(count(array_unique($ids))===count($ids),'Наряд выбран дважды.');
    $rows=[];
    foreach ($ids as $id) {
        $o=visibleOrder($db,$user,$id);
        $scope=[$user['lab_id'],$id];
        $branch=$o['branch_snapshot']?json_decode($o['branch_snapshot'],true,8,JSON_THROW_ON_ERROR):[];
        $mode=$o['handover_mode'];
        $row=['id'=>$id,'number'=>$o['number'],'clinic'=>$o['clinic'],'doctor'=>$o['doctor'],'branch'=>$branch['name']??'',
            'case_code'=>$o['case_code'],'due_on'=>$o['due_on'],'status'=>$o['status'],'mode'=>$mode,
            'partial'=>$o['allow_partial_handoff']];
        if ($papers) {
            $row['paper']=null;
            if (in_array($o['status'],WORK_ORDER_STATUSES,true)) {
                $issued=query($db,"SELECT number,revision,snapshot FROM dental_current_documents
                    WHERE lab_id=? AND order_id=? AND kind='work_order'",$scope)->fetch();
                $snapshot=workOrderPreview($db,$o)['snapshot'];
                if ($issued) {
                    $saved=json_decode($issued['snapshot'],true,32,JSON_THROW_ON_ERROR);
                    $snapshot['instructions']=$saved['instructions']??'';
                }
                $row['paper']=$snapshot;
                $row['issued']=$issued?['number'=>$issued['number'],'revision'=>$issued['revision']]:null;
            }
            $rows[]=$row;
            continue;
        }
        $items=query($db,"SELECT i.id::text AS id,i.name,i.teeth,i.shade,i.quantity,i.unit,i.input_kind,i.quality_checked_at,
            i.canceled_at,h.handoff_id,d.request_id,p.list_id,
            dental_cad_blocked(i.lab_id,i.order_id,i.id) AS cad_blocked,
            EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id
                AND t.item_id=i.id AND t.finished_at IS NULL) AS pending,
            EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id AND f.order_id=i.order_id
                AND f.item_id=i.id) AS fitting
            FROM order_items i LEFT JOIN order_handoff_items h ON h.lab_id=i.lab_id AND h.order_id=i.order_id AND h.item_id=i.id
            LEFT JOIN delivery_items d ON d.lab_id=i.lab_id AND d.order_id=i.order_id AND d.item_id=i.id AND d.released_at IS NULL
            LEFT JOIN dental_pickup_places p ON p.lab_id=i.lab_id AND p.order_id=i.order_id AND p.item_id=i.id
            WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",$scope)->fetchAll();
        $orderBlock=match(true) {
            $o['status']==='canceled'=>'Наряд отменён',
            in_array($o['status'],['delivered','closed'],true)=>'Выдача завершена',
            !$mode||!$o['planned_production']=>'Индивидуальная выдача из карточки',
            $o['production_paused_at']!==null=>'Производство на паузе',
            !in_array($o['status'],['production','quality','ready'],true)
                &&!($mode==='delivery'&&$o['status']==='transferred')=>'Не готов к выдаче',
            default=>null,
        };
        if ($mode==='delivery') {
            $point=resultPoint($o);
            $branch=$point??$branch;
            $row['branch']=$branch['name']??'';
            $row['custom_point']=$point&&!isset($point['id']);
            $row['address']=$branch['address']??'';
            $row['contact']=branchContact($branch);
            $row['branch_id']=$branch['id']??null;
            if (!$orderBlock&&!$row['custom_point']) {
                try {
                    $current=selectClinicBranch($db,$user['lab_id'],$o['clinic_id'],$branch['id']??null);
                    if (!$current||documentVersion($current,0)!==documentVersion($branch,0))
                        $orderBlock='Сверьте реквизиты филиала в карточке';
                } catch (RequestError $e) { $orderBlock='Сверьте доступность филиала в карточке'; }
            }
        }
        foreach ($items as &$i) {
            $i['block']=match(true) {
                $i['canceled_at']!==null=>'Изделие отменено',
                $i['handoff_id']!==null=>'Уже вручено',
                $i['request_id']!==null=>'Доставка оформлена',
                $i['list_id']!==null=>'Уже собрано',
                $orderBlock!==null=>$orderBlock,
                $i['fitting']=>'Открыта примерка',
                $i['pending']=>'Операции не завершены',
                !$i['quality_checked_at']=>'Ожидает ОТК',
                $o['source']==='digital'&&$i['cad_blocked']&&!in_array($i['input_kind'],['physical','none'],true)=>'Проверьте версию скана',
                default=>null,
            };
        }
        unset($i);
        if (!$row['partial']&&array_filter(array_column($items,'block'))) {
            foreach ($items as &$i) $i['block']??='Нужен полный комплект';
            unset($i);
        }
        $rows[]=$row+['items'=>$items];
    }
    return ['orders'=>$rows,'version'=>documentVersion($rows,0),'today'=>journalToday()];
}

function packingItems(mixed $ids): array {
    requireValue(is_array($ids)&&array_is_list($ids)&&$ids&&count($ids)<=1200,'Отметьте изделия для сборки.');
    foreach ($ids as $id) requireValue(is_string($id)&&preg_match('/^[1-9][0-9]{0,18}$/D',$id),'Проверьте изделие.');
    requireValue(count(array_unique($ids))===count($ids),'Изделие выбрано дважды.');
    return $ids;
}

function preparePacking(PDO $db,array $user,array $data,bool $save): array {
    $source=journalBatch($db,$user,$data['orders']??null);
    requireValue(($data['version']??null)===$source['version'],'Состав или готовность изменились. Обновите список.',409);
    $selected=packingItems($data['items']??null);
    $windows=$data['windows']??[];
    requireValue(is_array($windows),'Укажите интервалы доставки.');
    $plan=[]; $excluded=[]; $places=0;
    foreach ($source['orders'] as $row) {
        $id=$row['id'];
        $items=[];
        foreach ($row['items'] as $item) {
            if (!in_array($item['id'],$selected,true)) {
                $excluded[]=['order'=>$row['number'],'id'=>$item['id'],'name'=>$item['name'],'teeth'=>$item['teeth'],
                    'reason'=>$item['block']??'Не выбрано'];
                continue;
            }
            requireValue(!$item['block'],'Наряд № '.$row['number'].' · '.$item['block'],409);
            $items[]=$item;
        }
        if (!$items) continue;
        requireValue($row['partial']||count($items)===count($row['items']),'Наряд № '.$row['number'].' можно передать только целиком.');
        $row['items']=$items;
        $places+=count($items);
        if ($row['mode']==='delivery') {
            $window=$windows[$id]??null;
            requireValue(is_array($window),'Укажите время доставки.');
            [$day,$from,$to]=visitWindow($window);
            requireValue($day>=$source['today'],'Дата доставки уже прошла.');
            $contact=text($window,'contact','Контакт',200,true);
            requireValue(!$row['custom_point']||$contact===$row['contact'],'Сверьте контакт с согласованной точкой выдачи.',409);
            $row['contact']=$contact;
            $row['window']=['visit_date'=>$day,'window_from'=>$from,'window_to'=>$to];
            unset($windows[$id]);
        }
        $plan[]=$row;
    }
    requireValue(!$windows&&$places===count($selected),'Проверьте состав сборки и выбранные окна доставки.');
    $preview=['rows'=>$plan,'excluded'=>$excluded,'count'=>count($plan),'items'=>$places,'places'=>$places];
    $hash=documentVersion([$source['version'],$preview],0);
    if (!$save) return $preview+['preview_hash'=>$hash];
    requireValue(($data['checked']??false)===true,'Подтвердите состав упаковки.');
    requireValue(($data['preview_hash']??null)===$hash,'Состав сборки изменился. Откройте предпросмотр заново.',409);
    $lab=$user['lab_id'];
    $list=query($db,'INSERT INTO packing_lists(lab_id,number,author_id)
        SELECT ?,COALESCE(max(number),0)+1,? FROM packing_lists WHERE lab_id=? RETURNING id,number',
        [$lab,$user['id'],$lab])->fetch();
    $position=0;
    foreach ($plan as $row) {
        $request=null; $labels=[];
        if ($row['mode']==='delivery') {
            // Use the ordinary delivery workflow. One actual carrier label per item.
            $request=logisticsWrite($db,$user,'logistics-new',$row['window']+['kind'=>'delivery','order_id'=>$row['id'],
                'branch'=>$row['branch_id'],'contact'=>$row['contact'],'item_ids'=>array_column($row['items'],'id')])['id'];
            $labels=query($db,'SELECT item_id,shipment_id FROM delivery_items WHERE lab_id=? AND request_id=? AND order_id=?',
                [$lab,$request,$row['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($row['items'] as $i) {
            $label=$labels[$i['id']]??null;
            requireValue(!$request||$label,'Не удалось сопоставить место с изделием.',409);
            query($db,'INSERT INTO packing_places(lab_id,list_id,position,order_id,item_id,checked_at,request_id,id)
                VALUES (?,?,?,?,?,?,?,COALESCE(?::uuid,gen_random_uuid()))',
                [$lab,$list['id'],++$position,$row['id'],$i['id'],$i['quality_checked_at'],$request,$label]);
        }
    }
    return $list;
}

function readPacking(PDO $db,array $user,array $params): array {
    $lab=$user['lab_id'];
    if (!isset($params['id'])) {
        $page=min(100000,max(1,(int)($params['page']??1)));
        $offset=($page-1)*20;
        $rows=query($db,"SELECT b.id,b.number,b.created_at,u.name AS author,count(*) AS places,count(DISTINCT p.order_id) AS orders
            FROM packing_lists b JOIN packing_places p ON p.lab_id=b.lab_id AND p.list_id=b.id
            JOIN users u ON u.id=b.author_id WHERE b.lab_id=? GROUP BY b.id,b.number,b.created_at,u.name
            ORDER BY b.number DESC LIMIT 21 OFFSET $offset",[$lab])->fetchAll();
        return ['rows'=>array_slice($rows,0,20),'more'=>count($rows)>20];
    }
    $scope=[$lab,id($params['id'])];
    $list=query($db,'SELECT b.id,b.number,b.created_at,u.name AS author FROM packing_lists b
        JOIN users u ON u.id=b.author_id WHERE b.lab_id=? AND b.id=?',$scope)->fetch();
    requireValue((bool)$list,'Лист сборки не найден.',404);
    $rows=query($db,"SELECT p.id,p.position,p.order_id,p.item_id::text AS item_id,p.request_id,o.number,c.name AS clinic,
        COALESCE(r.branch_snapshot->>'name',o.result_destination#>>'{point,name}',o.branch_snapshot->>'name') AS branch,
        r.address,i.name,i.teeth,i.shade,r.visit_date,r.window_from,r.window_to,
        CASE WHEN h.handoff_id IS NOT NULL AND (p.request_id IS NULL OR d.released_at IS NULL)
                 AND p.removed_at IS NULL AND p.checked_at=i.quality_checked_at THEN 'handed'
            WHEN p.removed_at IS NOT NULL THEN 'removed'
            WHEN p.request_id IS NOT NULL AND (d.released_at IS NOT NULL OR r.status='canceled') THEN 'canceled'
            WHEN o.status='canceled' OR i.canceled_at IS NOT NULL OR i.quality_checked_at IS DISTINCT FROM p.checked_at THEN 'obsolete'
            WHEN p.request_id IS NULL THEN 'pickup'
            WHEN EXISTS(SELECT 1 FROM shipment_incidents x WHERE x.lab_id=p.lab_id AND x.shipment_id=p.id AND x.closed_at IS NULL) THEN 'incident'
            WHEN s.state='courier' THEN 'courier' WHEN s.state='origin' AND r.status IN ('new','scheduled') THEN 'delivery'
            ELSE 'review' END AS state
        FROM packing_places p JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        JOIN order_items i ON i.lab_id=p.lab_id AND i.order_id=o.id AND i.id=p.item_id
        LEFT JOIN logistics_requests r ON r.lab_id=p.lab_id AND r.id=p.request_id
        LEFT JOIN logistics_shipments s ON s.lab_id=p.lab_id AND s.id=p.id AND s.request_id=p.request_id
        LEFT JOIN delivery_items d ON d.lab_id=p.lab_id AND d.request_id=p.request_id AND d.shipment_id=p.id AND d.item_id=i.id
        LEFT JOIN order_handoff_items h ON h.lab_id=p.lab_id AND h.order_id=p.order_id AND h.item_id=p.item_id
        WHERE p.lab_id=? AND p.list_id=? ORDER BY p.position",$scope)->fetchAll();
    return $list+['rows'=>$rows];
}

function unpackPickupPlace(PDO $db,array $user,array $data): array {
    requireValue(($data['checked']??false)===true,'Подтвердите разбор места в лаборатории.');
    $place=id($data['place']??null);
    $removed=query($db,'UPDATE packing_places p SET removed_at=clock_timestamp(),removed_by=?
        FROM dental_pickup_places a WHERE p.lab_id=a.lab_id AND p.id=a.id AND a.lab_id=? AND a.id=? AND a.list_id=?
        RETURNING p.id',[$user['id'],$user['lab_id'],$place,id($data['list']??null)])->fetchColumn();
    requireValue((bool)$removed,'Место уже разобрано, передано или недоступно.',409);
    return ['id'=>$place];
}

function checkPickupPlaces(PDO $db,array $order,array $data): void {
    $ids=packingItems($data['item_ids']??null);
    $places=query($db,'SELECT id,item_id FROM dental_pickup_places WHERE lab_id=? AND order_id=?',
        [$order['lab_id'],$order['id']])->fetchAll();
    $actual=[];
    foreach ($places as $p) if (in_array((string)$p['item_id'],$ids,true)) $actual[]=$p['id'];
    $checked=$data['place_ids']??[];
    requireValue(is_array($checked)&&array_is_list($checked),'Проверьте места.');
    $checked=array_map('id',$checked);
    sort($actual); sort($checked);
    requireValue($actual===$checked,'Сверьте места в листе сборки и отметьте каждое перед выдачей.',409);
}
