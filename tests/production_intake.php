<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','photos','operation-billing','operation-corrections','usage-corrections','workspace','journal','warranty','fittings','samples','logistics','logistics-shipments','route-calculations','stock','stock-lots','stock-audit',
    'catalog','procurement','production','production-pause','billing','production-reserve','position-delivery','cad','support','parties','work-order','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import','journal-draft','invoice-cancellation','invoice-corrections','document-edit','payment-transfers'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    global $db;
    $db->exec('SAVEPOINT qa');
    try { $fn(); } catch (RequestError $e) {
        $db->exec('ROLLBACK TO SAVEPOINT qa');
        checked($e->getCode()===$status,$e->getMessage());
        return;
    }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Учебная',false) RETURNING id")->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $user=function($role) use ($db,$lab) {
        return ['lab_id'=>$lab,'role'=>$role,'clinic_id'=>null,'id'=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
            VALUES (?,?,gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role,$role])->fetchColumn()];
    };
    $owner=$user('owner');
    $admin=$user('administrator');
    $tech=$user('technician');
    $buyer=['role'=>'clinic','clinic_id'=>$clinic]+$owner;
    $catalog=catalogWrite($db,$owner,'catalog-item',['sku'=>'CROWN','name'=>'Коронка','price'=>'4500','unit'=>'шт.'])['id'];
    $make=fn($items)=>createOrder($db,$owner,['title'=>'Пример','clinic'=>$clinic,'due_on'=>journalToday(),'source'=>'digital',
        'priority'=>'normal','items'=>$items])['id'];
    $manual=['name'=>'Дополнительная работа','price'=>'1000','quantity'=>1];
    $priced=['catalog_id'=>$catalog,'teeth'=>'11','quantity'=>1,'shade'=>'A2'];
    $work=['name'=>'Обработка','minutes'=>12,'technician_id'=>$tech['id']];
    $card=fn($order)=>readWorkspace($db,$owner,'order',['id'=>$order]);
    $view=fn($user,$params=[])=>readWorkspace($db,$user,'orders',$params+['status'=>'unplanned']);
    $status=fn($order,$value)=>applyChange($db,$owner,'status',['id'=>$order,'status'=>$value]);
    $plan=fn($order,$item)=>['order_id'=>$order,'item_id'=>(string)$item,'steps'=>[$work]];
    $source=fn($order)=>productionWrite($db,$owner,'production-source',['order_id'=>$order,'reference'=>'SCAN-QA']);
    $quality=fn($order,$line=null)=>productionWrite($db,$owner,'production-quality',['order_id'=>$order,'checked'=>true]+($line?['item_id'=>$line]:[]));
    $finish=fn($order,$task)=>productionWrite($db,$tech,'production-finish',['order_id'=>$order,'id'=>$task,'minutes'=>9]);

    $pending=$make([$priced,$manual]);
    $status($pending,'waiting');
    // The office needs to see a missing catalogue template before acceptance,
    // without accidentally starting production for the waiting request.
    $queue=$view($admin);
    checked($queue['count']===1&&$queue['rows'][0]['id']===$pending&&$queue['rows'][0]['needs_plan'],
        'waiting request with a missing catalogue template is visible');
    $waiting=$card($pending);
    checked($waiting['status']==='waiting'&&!$waiting['planned_production']&&empty($waiting['tasks']),
        'visibility in the planning filter does not start production');
    applyChange($db,$admin,'status',['id'=>$pending,'status'=>'accepted']);
    $snapshot=$card($pending);
    checked($snapshot['planned_production']&&!$snapshot['tasks']&&$snapshot['next']===['canceled'],'no template must still use planning');
    foreach (['modeling','production','quality','ready','transferred','delivered'] as $state)
        blocked(fn()=>$status($pending,$state),409);
    foreach (['operation','timer-start'] as $action)
        blocked(fn()=>applyChange($db,$owner,$action,['id'=>$pending]),409);
    blocked(fn()=>$quality($pending),409);
    blocked(fn()=>productionWrite($db,$owner,'production-plan',['order_id'=>$pending]),409);
    foreach ([$owner,$admin] as $operator) {
        $page=$view($operator,['q'=>'пример']);
        checked($page['count']===1&&$page['rows'][0]['needs_plan']&&$page['rows'][0]['id']===$pending,'missing route visible');
        checked(!$view($operator,['q'=>'несовпадение'])['count'],'search composed with filter');
    }
    blocked(fn()=>$view($buyer),403);
    checked(!array_key_exists('needs_plan',$view($buyer,['status'=>'all'])['rows'][0]),'no clinic routing filter');
    $lines=$snapshot['items'];
    $second=$plan($pending,$lines[1]['id']);
    blocked(fn()=>productionWrite($db,$admin,'production-plan-position',$second),403);
    saveProductionTemplate($db,$owner,['id'=>$catalog,'steps'=>[$work]]);
    checked($card($pending)['items'][0]['template_steps']===1,'new template discoverable');
    productionWrite($db,$owner,'production-plan',['order_id'=>$pending]);
    $first=$card($pending)['tasks'][0]['id'];
    $byTeam=fn($params)=>$view($admin,['status'=>'all']+$params);
    $activeWorkers=fn()=>$byTeam(['worker_options'=>'1']);
    $options=$activeWorkers();
    checked(count($options)===1&&$options[0]['name']==='technician'&&(int)$options[0]['orders']===1,'active staff only');
    $worker=$options[0]['worker'];
    $workload=fn()=>$byTeam(['workload'=>'1']);
    $load=$workload();
    checked(count($load)===1&&$load[0]['technician']&&$load[0]['worker']===$worker&&$load[0]['orders']===1
        &&$load[0]['assigned']===1&&$load[0]['remaining']===12&&!$load[0]['unknown'],'load before receiving the file');
    checked($view($owner,['workload'=>'1'])===$load&&!str_contains(json_encode($load),$tech['id']),'same safe projection');
    blocked(fn()=>$view($buyer,['workload'=>'1','status'=>'all']),403);
    blocked(fn()=>$view($tech,['workload'=>'1','status'=>'all']),403);
    $detail=fn($id)=>readWorkspace($db,$admin,'order',['id'=>$id]);
    $office=$detail($pending);
    $progress=$office['team_progress'][$first];
    checked(!$progress['source_ready']&&!isset($office['tasks'])&&!array_intersect(['labor_cost_hour','material_id','reserved_quantity',
        'assignee','rate','salary','billing_rate','equipment_cost_hour','crew'],array_keys($progress)),'safe admin projection');
    checked(!isset(readWorkspace($db,$buyer,'order',['id'=>$pending])['team_progress']),'clinic has no progress');
    foreach ([['worker_options'=>'1'],['worker'=>$worker],['assignment'=>'free']] as $params)
        blocked(fn()=>$view($buyer,['status'=>'all']+$params),403);
    blocked(fn()=>productionTasks($db,$admin,$pending),403);
    checked($byTeam(['assignment'=>'assigned','worker'=>$worker])['count']===1,'assigned before start');
    blocked(fn()=>$finish($pending,$first),409);
    $source($pending);
    $notifications=fn()=>array_values(array_filter(readNotifications($db,$tech,[])['rows'],fn($row)=>$row['type']==='scan_verified'));
    checked(count($notifications())===1&&$notifications()[0]['reference_id']===$pending,'manual verification notifies assignee');
    $notice=$notifications()[0]['id'];
    $source($pending);
    checked($notifications()[0]['id']===$notice,'duplicate reference does not notify twice');
    checked($detail($pending)['team_progress'][$first]['source_ready'],'admin sees source');
    $finish($pending,$first);
    checked(!$notifications(),'no more active tasks for this scan');
    checked(!$activeWorkers()&&!$byTeam(['worker'=>$worker])['count'],'completed history absent from open assignments');
    checked($workload()[0]['tasks']===0&&$workload()[0]['due']===null,'idle technician retained');
    checked($card($pending)['status']==='production'&&$view($admin)['count']===1,'unplanned item still blocks whole order');
    $quality($pending,$lines[0]['id']);
    blocked(fn()=>$quality($pending,$lines[1]['id']),409);
    blocked(fn()=>$status($pending,'quality'),409);
    productionWrite($db,$owner,'production-plan-position',$second);
    blocked(fn()=>productionWrite($db,$owner,'production-plan-position',$second),409);
    checked($view($admin)['count']===0&&count($card($pending)['tasks'])===2,'all lines planned once');
    $assigned=readWorkspace($db,$admin,'order',['id'=>$pending])['team'];
    $byState=array_column($assigned,'item_id','state');
    checked(count($assigned)===2&&$byState['done']===(string)$lines[0]['id']&&$byState['assigned']===(string)$lines[1]['id'],
        'identical operation names remain linked to the correct item');
    $finish($pending,$card($pending)['tasks'][1]['id']);
    checked($card($pending)['status']==='quality','not ready before QC');
    blocked(fn()=>$status($pending,'ready'),409);
    $quality($pending);
    $ready=$card($pending);
    checked($ready['status']==='ready'&&$ready['total']===550000&&count(array_filter(array_column($ready['items'],'quality_checked_at')))===2,'QC and amount');
    echo "Missing plans OK. Both roles, clinic privacy, later catalog, manual step, source, partial QC, remaining work and ready.\n";

    $mixed=$make([$priced,$manual]);
    $status($mixed,'accepted');
    checked(count($card($mixed)['tasks'])===1&&$view($admin)['count']===1,'mixed intake');
    $status($mixed,'canceled');
    checked(!$view($admin)['count'],'canceled hidden');
    $only=$make([$manual]);
    checked(!$view($admin)['count'],'manual lines are planned after intake');
    $status($only,'accepted');
    checked($card($only)['planned_production']&&$view($admin)['count']===1,'one-off work cannot skip');
    $status($only,'canceled');

    // Already accepted in the historical order-wide workflow. Keep its timer, stock and costs.
    $legacy=$make([$manual]);
    query($db,"UPDATE orders SET status='production' WHERE lab_id=? AND id=?",[$lab,$legacy]);
    $mid=stockWrite($db,$owner,'material',['name'=>'Склад','sku'=>'LEGACY','unit'=>'г'])['id'];
    stockWrite($db,$owner,'stock-receipt',['material'=>$mid,'quantity'=>'5','note'=>'QA']);
    stockWrite($db,$owner,'stock-reserve',['material'=>$mid,'quantity'=>'3','id'=>$legacy]);
    applyChange($db,$owner,'timer-start',['id'=>$legacy]);
    $start=$card($legacy)['timer']['started_at'];
    checked($byTeam(['assignment'=>'started'])['rows'][0]['id']===$legacy,'legacy timer active');
    applyChange($db,$owner,'timer-start',['id'=>$legacy]);
    checked($card($legacy)['timer']['started_at']===$start,'timer not duplicated');
    applyChange($db,$owner,'production-pause',['id'=>$legacy,'reason'=>'Проверка таймера']);
    $paused=$card($legacy)['timer'];
    checked($paused['paused'],'existing timer paused');
    checked(!$byTeam(['assignment'=>'started'])['count']&&$byTeam(['assignment'=>'paused'])['count']===1,'paused legacy timer');
    $legacyLoad=array_values(array_filter($workload(),fn($r)=>$r['tasks']));
    checked(count($legacyLoad)===1&&$legacyLoad[0]['paused']===1&&$legacyLoad[0]['unknown']===1,'timer has no norm');
    blocked(fn()=>applyChange($db,$owner,'operation',['id'=>$legacy,'name'=>'Финиш','rate'=>0,'included'=>true,'use_timer'=>true]),409);
    checked($card($legacy)['timer']['seconds']===$paused['seconds'],'existing timer remains paused');
    applyChange($db,$owner,'production-resume',['id'=>$legacy]);
    $status($legacy,'quality');
    blocked(fn()=>$status($legacy,'ready'),409);
    applyChange($db,$owner,'operation',['id'=>$legacy,'name'=>'Обработка','rate'=>'10','minutes'=>12,'material'=>$mid,'quantity'=>'0.25']);
    $workId=$card($legacy)['operations'][0]['id'];
    applyChange($db,$owner,'operation-time-correct',['id'=>$legacy,'operation_id'=>$workId,
        'previous_minutes'=>12,'minutes'=>7,'reason'=>'Уточнено по журналу']);
    $adjusted=$card($legacy);
    checked($adjusted['total']===107000&&$adjusted['operation_time_history'][0]['new_minutes']===7,'legacy manual correction');
    blocked(fn()=>$status($legacy,'ready'),409);
    applyChange($db,$owner,'operation',['id'=>$legacy,'name'=>'Финиш','rate'=>0,'included'=>true,'use_timer'=>true]);
    $db->exec('SAVEPOINT legacy_delivery_scenario');
    $branchId=query($db,"INSERT INTO clinic_branches(lab_id,clinic_id,name,address,contact,phone)
        VALUES (?,?,'Выдача','Тестовая улица, 9','Стойка','+79990001234') RETURNING id",[$lab,$clinic])->fetchColumn();
    $branch=selectClinicBranch($db,$lab,$clinic,$branchId);
    query($db,'UPDATE orders SET branch_snapshot=? WHERE lab_id=? AND id=?',
        [json_encode($branch,JSON_THROW_ON_ERROR),$lab,$legacy]);
    $status($legacy,'ready');
    $finished=$card($legacy);
    checked(!$finished['timer']&&count($finished['operations'])===2&&$finished['total']===107000,'legacy cost and work');
    checked(!count($finished['reserves'])&&stockMaterial($db,$lab,$mid)['stock']===4750,'legacy stock');
    checked($finished['delivery_draft']['address']===$branch['address']&&
        $finished['delivery_draft']['contact']===branchContact($branch),'legacy draft copies saved branch');
    query($db,'UPDATE orders SET delivery_draft=NULL WHERE lab_id=? AND id=?',[$lab,$legacy]);
    $readyRow=array_column(readWorkspace($db,$admin,'orders',['status'=>'attention'])['rows'],null,'id');
    checked(($readyRow[$legacy]['office_action']??null)==='delivery',
        'older ready orders appear in attention: '.($readyRow[$legacy]['office_action']??'missing'));
    checked($card($legacy)['delivery_draft']==$finished['delivery_draft'],'older ready orders also have a prefilled draft');
    $delivery=['order_id'=>$legacy,'kind'=>'delivery','visit_date'=>journalToday(),'window_from'=>'10:00','window_to'=>'11:00'];
    $visit=logisticsWrite($db,$admin,'logistics-new',$delivery)['id'];
    checked(!$card($legacy)['delivery_draft'],'draft consumed when visit saved');
    blocked(fn()=>logisticsWrite($db,$admin,'logistics-new',$delivery),409);
    logisticsWrite($db,$owner,'logistics-status',['id'=>$visit,'status'=>'canceled']);
    checked($card($legacy)['delivery_draft']['address']===$branch['address'],'canceled visit reopens draft');
    $visit=logisticsWrite($db,$admin,'logistics-new',$delivery)['id'];
    logisticsWrite($db,$owner,'logistics-status',['id'=>$visit,'status'=>'scheduled','courier'=>'Курьер'],false);
    logisticsWrite($db,$owner,'logistics-status',['id'=>$visit,'status'=>'on_way']);
    checked($card($legacy)['status']==='transferred','courier dispatch advances the order');
    logisticsWrite($db,$owner,'logistics-status',['id'=>$visit,'status'=>'completed']);
    checked($card($legacy)['status']==='delivered'&&$card($legacy)['total']===$finished['total'],'delivery advances order without editing price');
    $db->exec('ROLLBACK TO legacy_delivery_scenario');
    $status($legacy,'ready');
    echo "Legacy delivery draft, contact, cancellation, duplicate guard and order handoff OK.\n";
    echo "Existing jobs OK. Manual stock, actual work, pause, timer, correction, total and release.\n";
    $chain=$make([$manual]);
    $status($chain,'accepted');
    $route=$plan($chain,$card($chain)['items'][0]['id']);
    $route['steps'][]=['name'=>'Полировка','minutes'=>12,'assignee'=>'technician'];
    $route['steps'][]=['name'=>'Контроль','minutes'=>5];
    productionWrite($db,$owner,'production-plan-position',$route);
    $source($chain);
    $tasks=$card($chain)['tasks'];
    productionWrite($db,$tech,'production-start',['order_id'=>$chain,'id'=>$tasks[0]['id']]);
    $manualWorker=array_values(array_diff(array_column($activeWorkers(),'worker'),[$worker]));
    checked(count($manualWorker)===1,'do not merge same-name people');
    checked($byTeam(['assignment'=>'started','worker'=>$worker])['count']===1&&
        $byTeam(['assignment'=>'started','worker'=>$manualWorker[0]])['count']===0&&
        $byTeam(['assignment'=>'assigned','worker'=>$manualWorker[0]])['count']===1,'worker and status must match the same operation');
    checked($byTeam(['assignment'=>'free'])['count']===1&&$byTeam(['assignment'=>'scan'])['count']===0,'unclaimed steps');
    checked($detail($chain)['team_progress'][$tasks[1]['id']]['prior_open'],'previous operation pending');
    $current=$byTeam(['assignment'=>'started','worker'=>$worker])['rows'][0]['team'];
    checked(array_column($current,'prior_open')===[false,true,true]&&
        $current[0]['task_id']===$tasks[0]['id']&&$current[1]['step']==='Полировка','current step before future assignments');
    $idle=$user('technician');
    $other=query($db,"INSERT INTO labs(name) VALUES ('Вне группы') RETURNING id")->fetchColumn();
    query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'Private',gen_random_uuid()::text||'@example.test','!','technician')",[$other]);
    $people=$workload();
    checked(count($people)===4&&!in_array('Private',array_column($people,'name'),true),'own roster and open pools');
    $byWorker=fn()=>array_column(array_filter($workload(),fn($r)=>!!$r['worker']),null,'worker');
    $directory=$byWorker();
    $pool=array_values(array_filter($people,fn($r)=>!$r['worker']));
    checked($directory[$worker]['started']===1&&$directory[$manualWorker[0]]['assigned']===1
        &&!$directory[$manualWorker[0]]['technician']&&$pool[0]['pool']==='free'
        &&$pool[0]['remaining']===5&&$directory[md5('user:'.$idle['id'])]['tasks']===0,'namesakes and unclaimed task');
    query($db,'UPDATE labs SET journal_enabled=true WHERE id=?',[$lab]);
    $step=['order_id'=>$chain,'id'=>$tasks[0]['id']];
    productionWrite($db,$tech,'production-time-estimate',$step+['minutes'=>29,'reason'=>'Пересчёт','revision'=>0,'order_paused'=>false]);
    checked($byWorker()[$worker]['remaining']===29,'updated estimate');
    productionWrite($db,$tech,'production-task-pause',$step+['reason'=>'Ожидание']);
    $pausedLoad=$byWorker()[$worker];
    checked($pausedLoad['paused']===1&&!$pausedLoad['started']&&$pausedLoad['remaining']===29,'pause preserves estimate');
    query($db,"UPDATE users SET disabled_at=now() WHERE lab_id=? AND id=?",[$lab,$idle['id']]);
    checked(count($workload())===3,'exclude inactive technicians without work');
    query($db,'UPDATE labs SET journal_enabled=false WHERE id=?',[$lab]);
    $next=$make([$priced]);
    $status($next,'accepted');
    $secondNumber=$card($next)['number'];
    query($db,"UPDATE production_tasks SET agreed_due_on=(now() AT TIME ZONE dental_zone(lab_id))::date-1
        WHERE lab_id=? AND order_id=?",[$lab,$next]);
    $combined=$byWorker()[$worker];
    checked($combined['overdue']&&$combined['nearest']===$secondNumber&&$combined['remaining']===41
        &&$combined['orders']===2&&$combined['paused']===1&&$combined['assigned']===1
        &&$byTeam(['worker'=>$worker])['count']===$combined['orders'],'nearest task deadline and distinct orders');
    $status($next,'canceled');
    checked(!$byWorker()[$worker]['overdue']&&$byWorker()[$worker]['orders']===1,'exclude canceled assignment');
    echo "Deadlines OK. Two orders, one overdue step, exclusion on cancellation.\n";
    echo "Workload OK. Active, paused, revised time, timer, manual, unassigned, idle, namesakes, scope.\n";
    echo "Admin team OK. Privacy, timing, same names, open steps and dependencies.\n";
} finally { $db->rollBack(); }
