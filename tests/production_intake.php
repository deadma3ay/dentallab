<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','photos','operation-billing','operation-corrections','usage-corrections','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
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
    checked($view($admin)['count']===0,'not accepted yet');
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
    blocked(fn()=>$finish($pending,$first),409);
    $source($pending);
    $finish($pending,$first);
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
    applyChange($db,$owner,'timer-start',['id'=>$legacy]);
    checked($card($legacy)['timer']['started_at']===$start,'timer not duplicated');
    applyChange($db,$owner,'production-pause',['id'=>$legacy,'reason'=>'Проверка таймера']);
    $paused=$card($legacy)['timer'];
    checked($paused['paused'],'existing timer paused');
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
    $status($legacy,'ready');
    $finished=$card($legacy);
    checked(!$finished['timer']&&count($finished['operations'])===2&&$finished['total']===107000,'legacy cost and work');
    checked(!count($finished['reserves'])&&stockMaterial($db,$lab,$mid)['stock']===4750,'legacy stock');
    echo "Existing jobs OK. Manual stock, actual work, pause, timer, correction, total and release.\n";
} finally { $db->rollBack(); }
