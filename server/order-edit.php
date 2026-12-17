<?php
declare(strict_types=1);

require_once __DIR__.'/order-edit-production.php';

// Both the card and the write path use the same permission and dependency checks.
// The write path runs after the workspace lock and never trusts flags from the UI.
function orderEditState(PDO $db,array $user,array $order): array {
    $scope=[$user['lab_id'],$order['id']];
    $status=$order['status'];
    $owner=$user['role']==='owner';
    $reason=match (true) {
        $status==='canceled'=>'Отменённый наряд недоступен для правок.',
        in_array($status,['transferred','delivered','closed'],true)=>
            'Наряд уже передан. Для изменения суммы используйте корректировку счёта, для переделки оформите рекламацию.',
        $order['warranty']=>'Состав гарантийной переделки определяется рекламацией.',
        $status==='ready'&&!$owner=>'Готовый наряд может изменить только владелец лаборатории.',
        default=>'',
    };
    if ($reason) return [['allowed'=>false,'reason'=>$reason],[]];
    $flags=query($db,"SELECT
        EXISTS(SELECT 1 FROM order_handoffs h WHERE h.lab_id=o.lab_id AND h.order_id=o.id) AS handed,
        EXISTS(SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
            AND l.kind='delivery' AND l.status<>'canceled') AS delivery,
        EXISTS(SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
            AND l.requested_doctor_id IS NOT NULL AND l.status<>'canceled') AS doctor_pickup,
        (EXISTS(SELECT 1 FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind<>'work_order')
         OR EXISTS(SELECT 1 FROM dental_current_coverage c WHERE c.lab_id=o.lab_id AND c.order_id=o.id)
         OR EXISTS(SELECT 1 FROM order_charges c WHERE c.lab_id=o.lab_id AND c.order_id=o.id)
         OR EXISTS(SELECT 1 FROM payments p WHERE p.lab_id=o.lab_id AND p.order_id=o.id)) AS billed,
        EXISTS(SELECT 1 FROM documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id) AS issued,
        (EXISTS(SELECT 1 FROM operations p WHERE p.lab_id=o.lab_id AND p.order_id=o.id AND p.production_task_id IS NULL)
         OR EXISTS(SELECT 1 FROM operation_timers t WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.ended_at IS NULL)) AS manual_work,
        (SELECT max(e.id) FROM order_edit_events e WHERE e.lab_id=o.lab_id AND e.order_id=o.id) AS revision,
        (SELECT max(p.id) FROM order_price_events p WHERE p.lab_id=o.lab_id AND p.order_id=o.id) AS quote
        FROM orders o WHERE o.lab_id=? AND o.id=?",$scope)->fetch();
    if ($flags['handed']) return [['allowed'=>false,'reason'=>'Часть изделий уже выдана. Для переделки оформите рекламацию.'],[]];
    $items=query($db,"SELECT i.*,c.shade_rule,c.material_rule,c.implant_required,c.implant_hidden,
        COALESCE(i.entry_kind,i.price_snapshot->>'kind','') AS kind,
        EXISTS(SELECT 1 FROM sample_items s WHERE s.lab_id=i.lab_id AND s.item_id=i.id AND s.replaced_at IS NULL) AS has_sample,
        EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id AND f.item_id=i.id) AS fitting
        FROM order_items i LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id=? AND i.canceled_at IS NULL ORDER BY i.id",$scope)->fetchAll();
    $items=array_column($items,null,'id');
    $rules=orderEditTaskRules($db,$order,$items);
    $pending=$status==='waiting'&&openClarification($db,$scope);
    $fixed=match (true) {
        $flags['billed']=>'Есть начисление, оплата или документ. Состав и сумма зафиксированы.',
        $flags['delivery']=>'По наряду оформлена доставка. Состав зафиксирован.',
        $pending=>'Сначала дождитесь ответа врача или отзовите запрос.',
        default=>'',
    };
    $structure=$fixed?:match(true) {
        $order['handover_mode']=>'В журнале состав связан с приёмкой и выдачей.',
        $flags['manual_work']=>'По наряду есть ручные операции. Состав и количество зафиксированы.',
        default=>'',
    };
    $add=$structure?:($order['source']==='physical'&&officePhysicalOrder($order)?
        'Для добавления работы нужно указать связанный слепок.':'');
    $doctorReason=$fixed?:match(true) {
        $flags['issued']=>'Врач указан в выпущенных документах.',
        $flags['doctor_pickup']=>'Врач указан в заявке на забор.',
        default=>'',
    };
    foreach ($items as $id=>$item) {
        $lock=&$rules[$id];
        $line=$fixed?:($item['fitting']?'Сначала завершите примерку.':'');
        $lock['fields_reason']=$line?:$lock['fields_reason'];
        $lock['remove_reason']=$line?:($structure?:($lock['remove_reason']?:($item['has_sample']?'К позиции привязан слепок.':'')));
        $lock['quantity_reason']=$line?:($structure?:$lock['quantity_reason']);
        if (!$lock['quantity_reason']&&$item['kind']==='model') $lock['quantity_reason']='Модель учитывается по одной.';
        $lock['name_reason']=$item['catalog_item_id']?'Название задано в прайсе.':'';
        $lock['price_reason']=$fixed?:($item['no_charge']?'Согласована работа без оплаты.':'');
        unset($lock);
    }
    $identity=array_intersect_key($order,array_flip(['lab_id','id','clinic_id','doctor','doctor_id','title','due_on',
        'priority','status','total','source','handover_mode','planned_production','production_paused_at','quality_checked_at']));
    ksort($identity);
    $version=hash('sha256',json_encode([$identity,$flags,$items,$rules,$pending],JSON_THROW_ON_ERROR));
    foreach ($rules as &$rule) unset($rule['version']);
    unset($rule);
    $note=$fixed?:'При смене врача цены уже добавленных работ сохранятся.';
    return [['allowed'=>true,'reason'=>'','version'=>$version,'items'=>$rules,'can_price'=>$owner&&!$fixed,
        'confirm'=>in_array($status,['modeling','production','quality','ready'],true),
        'can_add'=>!$add,'add_reason'=>$add,'can_manual'=>!$add,'doctor_reason'=>$doctorReason,
        'financial_note'=>$note],$items];
}

function attachOrderEdits(PDO $db,array $user,array &$order): void {
    [$edit]=orderEditState($db,$user,$order);
    if ($edit['allowed']) {
        $edit['doctors']=$edit['doctor_reason']?[]:query($db,'SELECT id,name FROM clinic_doctors
            WHERE lab_id=? AND clinic_id=? AND active ORDER BY name,id',[$user['lab_id'],$order['clinic_id']])->fetchAll();
    }
    $order['edit']=$edit;
    $history=query($db,'SELECT e.id,e.created_at,e.reason,e.changes,u.name AS author FROM order_edit_events e
        JOIN users u ON u.lab_id=e.lab_id AND u.id=e.author_id WHERE e.lab_id=? AND e.order_id=? ORDER BY e.id DESC',
        [$user['lab_id'],$order['id']])->fetchAll();
    foreach ($history as &$entry) $entry['changes']=json_decode($entry['changes'],true,8,JSON_THROW_ON_ERROR);
    $order['edit_history']=$history;
}

function orderEditChange(array &$changes,string $label,string $before,string $after): void {
    if ($before!==$after) $changes[]=compact('label','before','after');
}

function orderEditAmount(int $cents): string {
    return number_format($cents/100,2,',',' ').' ₽';
}

function orderEditLabel(array $row): string {
    return implode(' · ',array_filter([$row['name'],$row['teeth'],$row['material'],$row['shade'],
        $row['implant_system'],$row['work_content'],$row['quantity'].' '.$row['unit'],
        orderEditAmount($row['unit_price']*$row['quantity']+$row['price_adjustment'])], 'strlen'));
}

function orderEditAllow(string $reason): void {
    requireValue($reason==='',$reason,409);
}

function editOrder(PDO $db,array $user,array $order,array $data): array {
    manageClinic($user);
    [$edit,$before]=orderEditState($db,$user,$order);
    requireValue($edit['allowed'],$edit['reason'],$order['status']==='ready'?403:409);
    requireValue(($data['version']??null)===$edit['version'],'Наряд уже изменился. Обновите карточку и сверьте правки.',409);
    requireValue(!$edit['confirm']||($data['confirmed']??false)===true,'Подтвердите изменения для текущего этапа.',409);
    $scope=[$user['lab_id'],$order['id']];
    $reason=text($data,'reason','Причина изменения',300,true);
    $title=text($data,'title','Название',160,true);
    $priority=text($data,'priority','Приоритет',20,true);
    $due=optionalDate($data,'due_on','Срок');
    requireValue($due!==null&&in_array($priority,['normal','urgent'],true),'Укажите срок и приоритет.');
    $doctorId=$data['doctor_id']??'';
    $doctor=$order['doctor'];
    if ($doctorId!==($order['doctor_id']??'')||($doctorId===''&&($data['doctor']??'')!==$doctor)) {
        orderEditAllow($edit['doctor_reason']);
        [$doctorId,$doctor]=orderDoctor($db,$scope[0],$order['clinic_id'],$data);
    }
    $doctorId=$doctorId?:null;
    $changes=[];
    orderEditChange($changes,'Название',$order['title'],$title);
    orderEditChange($changes,'Срок',$order['due_on'],$due);
    orderEditChange($changes,'Приоритет',$order['priority']==='urgent'?'Срочный':'Обычный',$priority==='urgent'?'Срочный':'Обычный');
    if ($doctorId!==$order['doctor_id']||$doctor!==$order['doctor'])
        $changes[]=['label'=>'Врач','before'=>$order['doctor'],'after'=>$doctor];
    $input=$data['items']??null;
    requireValue(is_array($input)&&array_is_list($input)&&count($input)>=1&&count($input)<=20,'Добавьте от 1 до 20 работ.');
    $fields=['name'=>['Конструкция',120],'teeth'=>['Зубы FDI',100],'material'=>['Материал',80],
        'shade'=>['Оттенок',40],'implant_system'=>['Система импланта',100],'work_content'=>['Состав работы',300]];
    $planned=[];
    $seen=[];
    $new=[];
    $financial=false;
    $composition=false;
    $technical=[];
    $complete=!in_array($order['status'],['new','waiting'],true);
    foreach ($input as $index=>$raw) {
        requireValue(is_array($raw),'Проверьте работы наряда.');
        $position='Работа № '.($index+1);
        $count=countValue($raw['quantity']??null,100);
        if (!isset($raw['id'])) {
            orderEditAllow($edit['add_reason']);
            if (isset($raw['catalog_id'])) {
                $catalog=id($raw['catalog_id']);
                $rates=portalRates($db,$scope[0],$order['clinic_id'],$doctorId,[$catalog]);
                $quote=$rates[$catalog];
                $units=entryUnits([$raw],false,false,$rates);
                $kind=$quote['item']['journal_kind']==='ask'?$raw['unit_mode']:$quote['item']['journal_kind'];
                $rate=$quote['rate'];
                $rate['kind']=$kind;
                if ($complete) workFieldValues($quote['item'],$kind,$raw,true,$index+1);
            } else {
                $units=entryUnits([$raw],false,false,[]);
                $kind=$raw['unit_mode'];
                $rate=null;
            }
            if ($complete&&in_array($kind,['single','bridge'],true))
                requireValue(count(portalTeeth(text($raw,'teeth','Зубы FDI',100)))===$count,'Сверьте количество и номера зубов.');
            foreach ($units as $unit) {
                $line=orderLine($db,$user,$order['clinic_id'],$unit,$rate?array_replace($quote['item'],['price'=>$quote['display']]):null);
                if ($rate) $line[5]=$rate['price'];
                if ($complete) requireValue($line[5]>0,'Укажите цену новой работы.');
                $row=array_combine(['name','teeth','material','shade','quantity','unit_price','catalog_item_id','sku','unit','pricing_source'],$line);
                $row+=['implant_system'=>text($unit,'implant_system','Система импланта',100),
                    'work_content'=>text($unit,'work_content','Состав работы',300),'rate'=>$rate,'price_adjustment'=>0];
                $new[]=['row'=>$row,'line'=>$line,'kind'=>in_array($kind,['single','bridge','model'],true)?$kind:null];
                $planned[]=$row;
                $changes[]=['label'=>'Добавлена работа','before'=>'','after'=>orderEditLabel($row)];
            }
            $financial=$composition=true;
            continue;
        }
        $item=$raw['id'];
        requireValue((is_int($item)||is_string($item))&&isset($before[$item])&&!isset($seen[$item]),'Проверьте позицию наряда.',409);
        $seen[$item]=true;
        $row=$before[$item];
        $lock=$edit['items'][$item];
        foreach ($fields as $key=>[$label,$max]) {
            $next=text($raw,$key,$label,$max,$key==='name');
            if ($next===$row[$key]) continue;
            orderEditAllow($lock['fields_reason']);
            if ($key==='name'||$key==='material') orderEditAllow($lock[$key.'_reason']);
            if ($key==='teeth') portalTeeth($next);
            orderEditChange($changes,$position.' · '.$label,$row[$key],$next);
            $row[$key]=$next;
            $technical[$item]=true;
            if ($key==='teeth') $composition=true;
        }
        if ($count!==(int)$row['quantity']) {
            orderEditAllow($lock['quantity_reason']);
            orderEditChange($changes,$position.' · Количество',(string)$row['quantity'],(string)$count);
            $row['quantity']=$count;
            $financial=$composition=true;
        }
        if ($count!==(int)$before[$item]['quantity']||$row['teeth']!==$before[$item]['teeth']) {
            $teeth=portalTeeth($row['teeth']);
            if (in_array($row['kind'],['single','bridge'],true)) {
                requireValue((!$teeth&&!$complete)||count($teeth)===$count,'Количество не совпадает с номерами зубов.');
                requireValue($row['kind']!=='bridge'||$count>=2,'В мосте должно быть хотя бы два звена.');
            }
            if ($row['kind']==='model') requireValue(!$teeth&&$count===1,'Модель учитывается по одной, без номеров зубов.');
        }
        $row['rate']=json_decode($row['price_snapshot']??'null',true,32,JSON_THROW_ON_ERROR);
        $price=money($raw['price']??null);
        if ($price!==(int)$row['unit_price']) {
            requireValue($user['role']==='owner','Цену меняет владелец лаборатории.',403);
            orderEditAllow($lock['price_reason']);
            requireValue($price>0,'Укажите положительную цену. Бесплатную работу согласуйте отдельно.');
            orderEditChange($changes,$position.' · Цена за единицу',orderEditAmount($row['unit_price']),orderEditAmount($price));
            $row['unit_price']=$price;
            $row['price_adjustment']=0;
            $row['rate']=array_replace($row['rate']??[],['source'=>'override','price'=>$price]);
            unset($row['rate']['adjustment'],$row['rate']['applied_bp']);
            $financial=true;
        }
        $planned[]=$row;
    }
    $removed=array_diff_key($before,$seen);
    foreach ($removed as $item=>$row) {
        orderEditAllow($edit['items'][$item]['remove_reason']);
        $changes[]=['label'=>'Убрана работа','before'=>orderEditLabel($row),'after'=>''];
        $financial=$composition=true;
    }
    requireValue(count($planned)<=20,'В наряде может быть до 20 выдаваемых изделий.');
    if ($composition) {
        $conflict=toothConflict($db,$scope[0],$planned);
        requireValue(!$conflict,$conflict??'');
    }
    requireValue($changes!==[],'Измените хотя бы одно поле.');
    if ($financial) {
        $oldItems=array_sum(array_map(static fn(array $i)=>$i['quantity']*$i['unit_price']+$i['price_adjustment'],$before));
        $total=(int)$order['total']-$oldItems+portalAllocate($planned);
        requireValue($total>=0&&$total<=10000000000,'Проверьте итоговую стоимость.');
    } else $total=(int)$order['total'];
    $techs=[];
    foreach (orderEditTasks($db,$order) as $tasks)
        foreach ($tasks as $task) if ($task['technician_id']) $techs[$task['technician_id']]=true;
    $materials=[];
    $newIds=[];
    foreach ($removed as $item=>$row) {
        query($db,'UPDATE order_items SET canceled_at=now(),canceled_by=?,cancel_reason=? WHERE lab_id=? AND order_id=? AND id=?',
            [$user['id'],$reason,...$scope,$item]);
        $materials=[...$materials,...orderEditResizeTasks($db,$user,$order,$row,0)];
    }
    $recheck=false;
    foreach ($planned as $row) {
        if (!isset($row['id'])) {
            $entry=array_shift($new);
            $rate=$row['rate'];
            if ($rate) $rate['adjustment']=$row['price_adjustment'];
            $newIds[]=insertOrderLine($db,...[...$scope,$entry['line'],$rate?['rate'=>$rate]:null,
                $row['implant_system'],$row['work_content'],$entry['kind']]);
            continue;
        }
        $id=$row['id'];
        $old=$before[$id];
        $priceChanged=(int)$old['unit_price']!==(int)$row['unit_price'];
        if ($priceChanged) priceDecision($db,$user,$order['id'],(string)$id,$old['unit_price'],$row['unit_price'],false,$reason);
        $clearQuality=isset($technical[$id])&&$old['quality_checked_at']!==null;
        $recheck=$recheck||$clearQuality;
        if (isset($technical[$id])||$old['quantity']!==$row['quantity']||$priceChanged||
            $old['price_adjustment']!==$row['price_adjustment']) {
            query($db,'UPDATE order_items SET name=?,teeth=?,material=?,shade=?,implant_system=?,work_content=?,
                quantity=?,price_adjustment=?,price_snapshot=?,quality_checked_at=CASE WHEN ?::boolean THEN NULL ELSE quality_checked_at END,
                quality_checked_by=CASE WHEN ?::boolean THEN NULL ELSE quality_checked_by END
                WHERE lab_id=? AND order_id=? AND id=?',[
                    ...array_map(static fn(string $key)=>$row[$key],array_keys($fields)), $row['quantity'],$row['price_adjustment'],
                    $row['rate']===null?null:json_encode($row['rate'],JSON_THROW_ON_ERROR),(int)$clearQuality,(int)$clearQuality,...$scope,$id]);
        }
        if ($old['quantity']!==$row['quantity'])
            $materials=[...$materials,...orderEditResizeTasks($db,$user,$order,$old,$row['quantity'])];
    }
    orderEditChange($changes,'Итого',orderEditAmount($order['total']),orderEditAmount($total));
    query($db,'UPDATE orders SET title=?,doctor_id=?,doctor=?,due_on=?,priority=?,total=? WHERE lab_id=? AND id=?',
        [$title,$doctorId,$doctor,$due,$priority,$total,...$scope]);
    if ($order['due_on']!==$due||$order['doctor_id']!==$doctorId) {
        query($db,"DELETE FROM notifications WHERE lab_id=? AND reference_id=? AND target='order' AND type IN ('due','overdue')",$scope);
        scheduleOrderNotices($db,...$scope);
    }
    if ($complete&&$newIds) buildProductionPlan($db,$user,$order,onlyItems:$newIds);
    foreach (array_unique($materials) as $material) allocateProductionMaterial($db,$user,$material);
    if ($recheck||($newIds&&in_array($order['status'],['ready','quality'],true))) {
        query($db,'UPDATE orders SET quality_checked_at=NULL,quality_checked_by=NULL,delivery_draft=NULL WHERE lab_id=? AND id=?',$scope);
        if ($order['status']==='ready')
            query($db,'DELETE FROM billing_preparations WHERE lab_id=? AND order_id=?',$scope);
        if (in_array($order['status'],['ready','quality'],true))
            productionStatus($db,$user,$order,$newIds?'production':'quality');
    } elseif ($removed&&$order['status']==='production'&&$order['planned_production']) {
        advanceAfterOperation($db,$user,$order);
    }
    $event=query($db,'INSERT INTO order_edit_events(lab_id,order_id,author_id,reason,changes)
        VALUES (?,?,?,?,?) RETURNING id',[...$scope,$user['id'],$reason,json_encode($changes,JSON_THROW_ON_ERROR)])->fetchColumn();
    foreach (array_keys($techs) as $tech)
        notify($db,$scope[0],'order_edited','order-edited:'.$event,'production',$order['id'],'account',$tech,$user['id']);
    return ['id'=>$order['id'],'total'=>$total,'edit_id'=>$event];
}
