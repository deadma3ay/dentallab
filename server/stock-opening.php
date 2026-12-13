<?php
declare(strict_types=1);

// An isolated, owner-reviewed stock snapshot belongs to the same cut-off as its orders.
const OPENING_COLUMNS=[
    'type'=>'Тип','key'=>'Код','sku'=>'SKU','unit'=>'Единица','name'=>'Материал','qty'=>'Количество',
    'reserved'=>'Резерв','free'=>'Свободно','lot'=>'Партия','day'=>'Дата','expires'=>'Годен до','cost'=>'Цена за единицу',
    'hold'=>'Карантин','order'=>'Код наряда','operation'=>'Код операции','supplier'=>'Поставщик','ref'=>'Номер закупки',
    'received'=>'Уже получено',
];

function openingTemplate(string $format): string {
    $rows=[array_values(OPENING_COLUMNS)];
    $base=['sku'=>'QA-ZR','unit'=>'г'];
    foreach ([
        ['type'=>'Материал','key'=>'M-1','name'=>'Цирконий (тест)','qty'=>'5,25','reserved'=>'1,5','free'=>'3'],
        ['type'=>'Партия','key'=>'L-1','lot'=>'ZR-A','qty'=>'4,5','day'=>'2025-03-10','expires'=>'2090-10-31','cost'=>'120,50','hold'=>'Нет'],
        ['type'=>'Партия','key'=>'L-2','lot'=>'ZR-B','qty'=>'0,75','day'=>'2025-04-04','cost'=>'118','hold'=>'Да'],
        ['type'=>'Резерв','key'=>'R-1','order'=>'O-02','operation'=>'T-04','qty'=>'1,5'],
        ['type'=>'Закупка','key'=>'PO-1','supplier'=>'Учебный поставщик','ref'=>'З-013','qty'=>'3','received'=>'0,75','day'=>'2025-03-25'],
    ] as $r) $rows[]=array_map(fn($k)=>($r+$base)[$k]??'',array_keys(OPENING_COLUMNS));
    return trialTableFile($format,$rows);
}

function openingScope(PDO $db,array $user,array $params,bool $allowHistory=false): array {
    trialAccess($db,$user);
    $batch=countValue($params['batch']??null,999999);
    $row=query($db,'SELECT lab_id,number,source,organization,as_of,reverted_at FROM trial_import_batches WHERE lab_id=? AND number=?',
        [$user['lab_id'],$batch])->fetch();
    requireValue($row&&($allowHistory||!$row['reverted_at']),'Выберите действующую копию нарядов.',409);
    return $row;
}

function openingInfo(PDO $db,array $user,array $params): array {
    trialAccess($db,$user);
    if (isset($params['template'])) return ['file'=>base64_encode(openingTemplate(text($params,'template','Формат',4,true)))];
    $batch=openingScope($db,$user,$params,true);
    $history=query($db,'SELECT i.revision,i.file_sha256,i.created_at,u.name AS author,i.discarded_at,i.applied_at,
        a.name AS approved_by,d.name AS discarded_by FROM trial_stock_imports i JOIN users u ON u.id=i.author_id
        LEFT JOIN users a ON a.id=i.applied_by LEFT JOIN users d ON d.id=i.discarded_by
        WHERE i.lab_id=? AND i.batch_number=? ORDER BY i.revision DESC',[$user['lab_id'],$batch['number']])->fetchAll();
    $state=query($db,'SELECT snapshot,decision FROM trial_stock_imports WHERE lab_id=? AND batch_number=? AND discarded_at IS NULL',
        [$user['lab_id'],$batch['number']])->fetch();
    return ['history'=>$history,'columns'=>OPENING_COLUMNS,'batch'=>$batch,
        'snapshot'=>$state?json_decode($state['snapshot'],true,16,JSON_THROW_ON_ERROR):null,
        'decision'=>!empty($state['decision'])?json_decode($state['decision'],true,16,JSON_THROW_ON_ERROR):null];
}

function openingRecord(array $row,string $day,bool $excel): array {
    $type=match(mb_strtolower($row['type'])) {
        'материал'=>'material','партия'=>'lot','резерв'=>'reserve','закупка'=>'purchase',
        default=>throw new RequestError('Выберите тип «Материал», «Партия», «Резерв» или «Закупка».',422),
    };
    $fields=match($type) {
        'material'=>['name','reserved','free'],'lot'=>['lot','day','hold'],
        'reserve'=>['order','operation'],'purchase'=>['supplier','ref','received','day'],
    };
    $allowed=['type','key','sku','unit','qty',...$fields];
    if ($type==='lot') array_push($allowed,'expires','cost');
    foreach ($row as $k=>$v) requireValue($v===''||in_array($k,$allowed,true),'Лишнее поле «'.OPENING_COLUMNS[$k].'».');
    foreach (['key','sku','unit','qty',...$fields] as $k) requireValue($row[$k]!=='','Заполните «'.OPENING_COLUMNS[$k].'».');
    $r=['type'=>$type,'key'=>text($row,'key','Код',80,true),'sku'=>text($row,'sku','SKU',48,true),
        'unit'=>$row['unit'],'qty'=>milliQuantity($row['qty'],$type==='material')];
    requireValue(isset(STOCK_UNITS[$r['unit']]),'Неизвестная единица учёта. Используйте единицу склада Dental.');
    foreach ($fields as $k) {
        $r[$k]=match ($k) {
            'reserved','free','received'=>milliQuantity($row[$k],true),
            'day'=>trialDate($row[$k],'created',$excel),
            'hold'=>match(mb_strtolower($row[$k])) {
                'да'=>true,'нет'=>false,default=>throw new RequestError('Для карантина укажите «Да» или «Нет».',422)
            },
            default=>text($row,$k,OPENING_COLUMNS[$k],match($k){'name'=>120,'supplier'=>160,default=>80},true),
        };
    }
    if (isset($r['day'])) requireValue($r['day']<=$day,'Дата позже даты среза.');
    if ($type==='lot') {
        $r['expires']=trialDate($row['expires'],'due',$excel)?:null;
        $r['cost']=$row['cost']===''?null:trialMoney($row['cost'],'Цена за единицу');
        requireValue($r['cost']===null||$r['cost']<=1000000000,'Цена партии превышает лимит.');
    }
    if ($type==='purchase') requireValue($r['received']<$r['qty'],'Переносите только ещё не полученные полностью закупки.');
    return $r;
}

function openingSnapshot(PDO $db,array $batch,array $data): array {
    [$headers,$sheet,$hash]=trialSheet($data);
    $columns=$data['mapping']??null;
    requireValue(is_array($columns),'Сопоставьте столбцы.');
    $map=[];
    foreach (OPENING_COLUMNS as $key=>$name) {
        $index=array_search($columns[$key]??null,$headers,true);
        requireValue($index!==false&&!in_array($index,$map,true),'Проверьте столбец «'.$name.'».');
        $map[$key]=$index;
    }
    $scope=[$batch['lab_id'],$batch['number']];
    $report=json_decode(query($db,'SELECT report FROM trial_import_batches WHERE lab_id=? AND number=?',$scope)->fetchColumn(),
        true,16,JSON_THROW_ON_ERROR);
    $ops=[];
    foreach ($report['rows'] as $entry) {
        $op=$entry['values'];
        if ($op['type']==='operation'&&!isset($op['closed'])) $ops[$op['key']]=$op['order_key'];
    }
    $errors=$seen=$groups=$records=[];
    $fail=static function(int $line,string $message) use (&$errors) { $errors[]=['line'=>$line,'reason'=>$message]; };
    $unique=static function(string $key,int $line,string $label) use (&$seen) {
        requireValue(!isset($seen[$key]),$label.' уже есть в строке '.($seen[$key]??'').'.');
        $seen[$key]=$line;
    };
    foreach ($sheet as $line=>$cells) {
        try {
            $r=openingRecord(array_map(fn($i)=>$cells[$i]??'',$map),$batch['as_of'],$data['format']==='xlsx');
            $r['line']=$line;
            $sku=$r['sku'];
            $unique(json_encode([$r['type'],$r['key']]),$line,'Код записи');
            switch ($r['type']) {
                case 'material':
                    $unique('sku:'.mb_strtolower($sku),$line,'SKU');
                    $groups[$sku]=$r+['lots'=>[],'reserves'=>[],'purchases'=>[]];
                    break;
                case 'lot':
                    $unique(json_encode(['label',$sku,mb_strtolower($r['lot'])]),$line,'Номер партии этого материала');
                    break;
                case 'reserve':
                    requireValue(($ops[$r['operation']]??null)===$r['order'],'Нет открытой операции с этим кодом в указанном наряде.');
                    $unique(json_encode(['task',$r['operation'],$sku]),$line,'Резерв материала операции');
                    break;
                case 'purchase':
                    $unique(json_encode(['purchase-ref',$sku,mb_strtolower($r['supplier']),mb_strtolower($r['ref'])]),$line,'Строка закупки');
                    break;
            }
            if ($r['type']!=='material') $records[]=$r;
        } catch (RequestError $e) { $fail($line,$e->getMessage()); }
    }
    foreach ($records as $r) {
        $sku=$r['sku'];
        if (!isset($groups[$sku])) { $fail($r['line'],'Нет строки «Материал» для SKU '.$sku.'.'); continue; }
        if ($groups[$sku]['unit']!==$r['unit']) $fail($r['line'],'Единица отличается от строки материала '.$sku.'.');
        $groups[$sku][$r['type'].'s'][]=$r;
    }
    $fmt=static fn($n)=>rtrim(rtrim(number_format($n/1000,3,',',' '),'0'),',');
    foreach ($groups as &$g) {
        $qty=$blocked=$expected=0;
        foreach ($g['lots'] as $lot) {
            $qty+=$lot['qty'];
            if ($lot['hold']||($lot['expires']&&$lot['expires']<$batch['as_of'])) $blocked+=$lot['qty'];
        }
        foreach ($g['purchases'] as $p) $expected+=$p['qty']-$p['received'];
        $g['blocked']=$blocked;
        $g['expected']=$expected;
        $held=array_sum(array_column($g['reserves'],'qty'));
        foreach (['qty'=>$qty,'reserved'=>$held,'free'=>$qty-$blocked-$held] as $key=>$actual) {
            if ($g[$key]!==$actual) $fail($g['line'],OPENING_COLUMNS[$key].' · по строкам '.$fmt($actual).
                ', в ведомости '.$fmt($g[$key]).', разница '.$fmt(abs($actual-$g[$key])).' '.$g['unit'].'.');
        }
    }
    unset($g);
    $snapshot=['batch'=>$batch['number'],'hash'=>$hash,'mapping'=>$columns,'groups'=>array_values($groups),'errors'=>$errors];
    return $snapshot+['version'=>documentVersion($snapshot,0)];
}

function openingTarget(PDO $db,array $batch,array $group): ?array {
    $lab=$batch['lab_id'];
    $sku=$group['sku'];
    $rows=query($db,'SELECT id,name,sku,unit,stock,reserved,minimum,target FROM materials
        WHERE lab_id=? AND dental_fold(sku)=dental_fold(?)',[$lab,$sku])->fetchAll();
    requireValue(count($rows)<=1&&(!$rows||$rows[0]['sku']===$sku),'Уточните написание SKU. Есть совпадение без учёта регистра.',409);
    $material=$rows[0]??null;
    $used=query($db,'SELECT batch_number FROM stock_opening_materials WHERE lab_id=? AND
        (material_id=? OR (source=? AND organization=? AND external_key=?))',
        [$lab,$material['id']??null,$batch['source'],$batch['organization'],$group['key']])->fetchColumn();
    requireValue(!$used,'Начальный остаток уже принят по пакету № '.$used.'. Повторное зачисление запрещено.',409);
    if (!$material) return null;
    requireValue($material['unit']===$group['unit'],'У материала Dental другая единица. Сначала сверьте пересчёт.',409);
    $scope=[$lab,$material['id']];
    requireValue(!$material['stock']&&!$material['reserved']&&!query($db,"SELECT 1 FROM stock_movements WHERE lab_id=? AND material_id=?
        UNION ALL SELECT 1 FROM stock_lots WHERE lab_id=? AND material_id=?
        UNION ALL SELECT 1 FROM purchase_orders WHERE lab_id=? AND material_id=? AND (status IN ('ordered','received') OR batch_id IS NOT NULL)
        LIMIT 1",[...$scope,...$scope,...$scope])->fetchColumn(),
        'На складе есть движения, партии или закупки. Сверьте материал вручную, чтобы не удвоить остаток.',409);
    return $material;
}

// Show pending historical holds while the corresponding job is still being reviewed.
// No stock or assignments are modified by this lookup.
function openingForOrder(PDO $db,string $lab,array $card,array $routes): array {
    $record=query($db,'SELECT revision,snapshot FROM trial_stock_imports WHERE lab_id=? AND batch_number=?
        AND discarded_at IS NULL AND applied_at IS NULL',[$lab,$card['number']])->fetch();
    if (!$record) return [];
    $steps=[];
    foreach ($routes as $route) foreach ($route as $step) $steps[$step['origin']]=$step;
    $result=[];
    foreach (json_decode($record['snapshot'],true,16,JSON_THROW_ON_ERROR)['groups'] as $g) {
        foreach ($g['reserves'] as $r) {
            if ($r['order']!==$card['order']['key']) continue;
            $m=openingTarget($db,['lab_id'=>$lab]+$card,$g);
            $step=$steps[$r['operation']]??null;
            $norm=null;
            if ($m&&$step) foreach ([$step,...($step['extra_materials']??[])] as $s)
                if ($s['material_id']===$m['id']) $norm=$s['quantity'];
            requireValue($norm!==null,
                'Для операции '.$r['operation'].' нужен материал '.$g['sku'].' из складской ведомости. Проверьте шаблон.',409);
            requireValue($r['qty']<=$norm*$step['line_qty'],
                'Резерв операции '.$r['operation'].' больше нормы шаблона. Сверьте расход до переноса.',409);
            $result[]=['revision'=>$record['revision'],'sku'=>$g['sku'],'unit'=>$g['unit'],'qty'=>$r['qty'],'operation'=>$r['operation']];
        }
    }
    return $result;
}

function openingReview(PDO $db,array $batch,int $revision,array $snapshot): array {
    $lab=$batch['lab_id'];
    $today=journalToday();
    $items=$errors=$links=[];
    $transfers=query($db,"SELECT t.external_key,t.order_id,t.plan->'routes' AS routes FROM trial_work_transfers t
        WHERE t.lab_id=? AND t.batch_number=?",[$lab,$batch['number']])->fetchAll();
    foreach ($transfers as $tr) {
        foreach (json_decode($tr['routes'],true,12,JSON_THROW_ON_ERROR) as $route) foreach ($route as $step)
            $links[$tr['external_key']][$step['origin']]=[$tr['order_id'],$step['task_id']];
    }
    foreach ($snapshot['groups'] as $g) {
        $line=$g['line'];
        try {
            $material=openingTarget($db,$batch,$g);
            $queue=$material?productionMaterialQueue($db,$lab,$material['id']):[];
            $tasks=array_column($queue,null,'id');
            $blocked=0;
            $unknown=0;
            foreach ($g['lots'] as $lot) {
                if ($lot['hold']||($lot['expires']&&$lot['expires']<$today)) $blocked+=$lot['qty'];
                if ($lot['cost']===null) $unknown++;
            }
            $free=$g['qty']-$blocked-$g['reserved'];
            requireValue($free>=0,'С даты среза истёк срок годности. Доступного запаса недостаточно для прежних резервов.',409);
            $named=[];
            foreach ($g['reserves'] as $hold) {
                $line=$hold['line'];
                $ref=$links[$hold['order']][$hold['operation']]??null;
                requireValue((bool)$ref,'Сначала перенесите в журнал наряд '.$hold['order'].' с операцией '.$hold['operation'].'.',409);
                [$order,$id]=$ref;
                $task=$tasks[$id]??null;
                requireValue($task&&$task['order_id']===$order&&!$task['started_at']&&!$task['reserved_quantity']
                    &&$task['missing']>=$hold['qty']&&!isset($named[$id]),
                    'Этап закрыт, начат, уже обеспечен или изменились материал и норма. Сверьте резерв '.$hold['key'].'.',409);
                $named[$id]=$hold['qty'];
            }
            $allocations=[];
            $short=0;
            foreach ($queue as $task) {
                $held=$named[$task['id']]??0;
                $extra=min($free,(int)$task['missing']-$held);
                $free-=$extra;
                $short+=$task['missing']-$held-$extra;
                $allocations[]=$task+['held'=>$held,'extra'=>$extra];
            }
            $items[]=['key'=>$g['key'],'sku'=>$g['sku'],'name'=>$g['name'],'unit'=>$g['unit'],'material'=>$material,
                'qty'=>$g['qty'],'blocked'=>$blocked,'initial_reserved'=>$g['reserved'],'free'=>$free,
                'reserved'=>$g['qty']-$blocked-$free,'expected'=>$g['expected'],'unknown'=>$unknown,
                'allocations'=>$allocations,'short'=>$short];
        } catch (RequestError $e) { $errors[]=['line'=>$line,'reason'=>$g['sku'].' · '.$e->getMessage()]; }
    }
    $review=compact('revision','today','items','errors')+['batch'=>$batch['number'],'hash'=>$snapshot['version']];
    return $review+['version'=>documentVersion($review,0)];
}

function applyOpeningLot(PDO $db,array $user,string $material,array $lot,string $today,string $tag): array {
    $details=['label'=>$lot['lot'],'expires_on'=>$lot['expires'],'unit_cost'=>$lot['cost'],'batch_id'=>null];
    $movement=stockMovement($db,$user,$material,null,'opening',$lot['qty'],$tag.' · '.$lot['key'],$details)['movement'];
    $hold=$lot['hold']||($lot['expires']&&$lot['expires']<$today);
    $id=query($db,"UPDATE stock_lots l SET received_at=?::timestamp AT TIME ZONE dental_zone(l.lab_id),
        quarantined=?,review_revision=? FROM stock_movement_lots a
        WHERE l.lab_id=a.lab_id AND l.material_id=a.material_id AND l.id=a.lot_id
        AND a.lab_id=? AND a.material_id=? AND a.movement_id=? RETURNING l.id",
        [$lot['day'],$hold?'true':'false',(int)$hold,$user['lab_id'],$material,$movement])->fetchColumn();
    requireValue((bool)$id,'Партия не связалась с движением.',409);
    if ($hold) query($db,'INSERT INTO stock_lot_reviews(lab_id,material_id,lot_id,revision,quarantined,reason,author_id)
        VALUES (?,?,?,1,true,?,?)',[$user['lab_id'],$material,$id,
        $lot['hold']?'Карантин в исходной ведомости':'На дату переноса срок годности истёк',$user['id']]);
    return ['key'=>$lot['key'],'lot_id'=>$id,'movement_id'=>$movement];
}

function applyOpeningGroup(PDO $db,array $user,array $batch,int $revision,array $g,array $item,string $today): array {
    $lab=$user['lab_id'];
    $number=$batch['number'];
    $material=$item['material']['id']??query($db,'INSERT INTO materials(lab_id,sku,name,unit,minimum,target,block_expired)
        VALUES (?,?,?,?,0,0,true) RETURNING id',[$lab,$g['sku'],$g['name'],$g['unit']])->fetchColumn();
    query($db,'INSERT INTO stock_opening_materials(lab_id,material_id,batch_number,revision,source,organization,external_key)
        VALUES (?,?,?,?,?,?,?)',[$lab,$material,$number,$revision,$batch['source'],$batch['organization'],$g['key']]);
    $tag='Перенос № '.$number.' · '.$batch['as_of'];
    $lots=$purchases=[];
    foreach ($g['lots'] as $lot) $lots[]=applyOpeningLot($db,$user,$material,$lot,$today,$tag);
    foreach ($g['purchases'] as $p) {
        $id=query($db,"INSERT INTO purchase_orders(lab_id,material_id,quantity,received,supplier,status,legacy_reference,created_at)
            VALUES (?,?,?,?,?,'ordered',?,?::timestamp AT TIME ZONE dental_zone(?)) RETURNING id",
            [$lab,$material,$p['qty'],$p['received'],$p['supplier'],$p['ref'],$p['day'],$lab])->fetchColumn();
        $purchases[]=['key'=>$p['key'],'purchase_id'=>$id];
    }
    foreach ($item['allocations'] as $a) if ($a['held']) {
        $changed=query($db,'SELECT 1 FROM dental_production_demands WHERE lab_id=? AND id=? AND material_id=?
            AND reserved_quantity=0 AND started_at IS NULL AND finished_at IS NULL',
            [$lab,$a['id'],$material])->fetchColumn();
        requireValue((bool)$changed,'Изменилось задание. Повторите сверку.',409);
        adjustTaskHold($db,$lab,$a['id'],$material,(int)$a['held']);
        stockMovement($db,$user,$material,$a['order_id'],'reserve',$a['held'],$tag.' · резерв операции',null,$a['id'],true);
    }
    allocateProductionMaterial($db,$user,$material,false);
    $row=stockMaterial($db,$lab,$material);
    $actual=query($db,"SELECT COALESCE(sum(quantity-received),0) FROM purchase_orders
        WHERE lab_id=? AND material_id=? AND status='ordered'",[$lab,$material])->fetchColumn();
    requireValue((int)$actual===$item['expected']&&(int)$row['stock']===$item['qty']&&(int)$row['reserved']===$item['reserved']
        &&usableStock($row)-(int)$row['reserved']===$item['free'],'Расчёт склада изменился. Перенос отменён.',409);
    return ['material_id'=>$material,'lots'=>$lots,'purchases'=>$purchases];
}

function openingAction(PDO $db,array $user,string $action,array $data): array {
    $batch=openingScope($db,$user,$data);
    $scope=[$user['lab_id'],$batch['number']];
    $saved=query($db,'SELECT revision,snapshot,applied_at FROM trial_stock_imports WHERE lab_id=? AND batch_number=?
        AND discarded_at IS NULL',$scope)->fetch();
    if (in_array($action,['trial-stock-preview','trial-stock-save'],true)) {
        requireValue(!$saved,'В этом пакете уже есть ведомость. Откройте её для сверки.',409);
        $snapshot=openingSnapshot($db,$batch,$data);
        if ($action==='trial-stock-preview') return $snapshot;
        requireValue(!$snapshot['errors']&&$snapshot['groups']&&hash_equals($snapshot['version'],text($data,'version','Версия',64,true)),
            'Ведомость не прошла проверку или изменилась. Проверьте её заново.',409);
        $revision=query($db,'SELECT COALESCE(max(revision),0)+1 FROM trial_stock_imports WHERE lab_id=? AND batch_number=?',$scope)->fetchColumn();
        query($db,'INSERT INTO trial_stock_imports(lab_id,batch_number,revision,file_sha256,snapshot,author_id)
            VALUES (?,?,?,?,?,?)',[...$scope,$revision,$snapshot['hash'],json_encode($snapshot,JSON_THROW_ON_ERROR),$user['id']]);
        return ['revision'=>$revision];
    }
    $revision=countValue($data['revision']??null,999999);
    requireValue($saved&&!$saved['applied_at']&&(int)$saved['revision']===$revision,'Ведомость уже принята или заменена. Обновите страницу.',409);
    if ($action==='trial-stock-discard') {
        query($db,'UPDATE trial_stock_imports SET discarded_by=?,discarded_at=now() WHERE lab_id=? AND batch_number=? AND revision=?',
            [$user['id'],...$scope,$revision]);
        return ['ok'=>true];
    }
    $snapshot=json_decode($saved['snapshot'],true,16,JSON_THROW_ON_ERROR);
    $review=openingReview($db,$batch,$revision,$snapshot);
    if ($action==='trial-stock-review') return $review;
    requireValue($action==='trial-stock-apply','Неизвестное действие.',404);
    requireValue(($data['verified']??null)===true,'Подтвердите сверку партий, закупок и открытых резервов.');
    $reason=text($data,'reason','Основание переноса',300,true);
    requireValue(!$review['errors']&&hash_equals($review['version'],text($data,'version','Версия сверки',64,true)),
        'Остатки, задания или привязки изменились. Повторите сверку.',409);
    $decision=$review+['reason'=>$reason];
    foreach ($review['items'] as $i=>$item) {
        $decision['items'][$i]+=applyOpeningGroup($db,$user,$batch,$revision,$snapshot['groups'][$i],$item,$review['today']);
    }
    query($db,'UPDATE trial_stock_imports SET decision=?,applied_by=?,applied_at=now()
        WHERE lab_id=? AND batch_number=? AND revision=?',[json_encode($decision,JSON_THROW_ON_ERROR),$user['id'],...$scope,$revision]);
    return ['ok'=>true,'revision'=>$revision];
}
