<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','staff','photos','operation-billing','operation-corrections','usage-corrections','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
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
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Проверка CAD',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $worker=['role'=>'technician','id'=>$tech]+$owner;
    $doctor=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Врач') RETURNING id",[$lab,$clinic])->fetchColumn();
    $item=query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price) VALUES (?,'Коронка','QA','шт.',450000) RETURNING id",[$lab])->fetchColumn();
    saveProductionTemplate($db,$owner,['id'=>$item,'steps'=>[['name'=>'Каркас','minutes'=>10,'technician_id'=>$tech]]]);
    $day=journalToday();
    $scope=['clinic'=>$clinic,'catalog_id'=>$item,'doctor_id'=>$doctor];
    $quote=fn()=>journalRate($db,$owner,$scope);
    saveJournalPolicy($db,$owner,['clinic'=>$clinic,'allow_partial_handoff'=>true]);
    $read=fn($order)=>visibleOrder($db,$owner,$order);
    $card=fn($id)=>journalRows($db,$owner,['id'=>$id]);
    $tasks=fn($id)=>productionTasks($db,$owner,$id);
    $finish=fn($id,$task)=>productionWrite($db,$owner,'production-finish',['order_id'=>$id,'id'=>$task['id'],'minutes'=>'10']);
    $qc=fn($id,$task=null)=>productionWrite($db,$owner,'production-quality',['order_id'=>$id,'checked'=>true]+
        ($task?['item_id'=>(string)$task['item_id']]:[]));
    $deliver=fn($id,$parts)=>journalHandoff($db,$owner,['id'=>$id,'recipient'=>'QA','item_ids'=>$parts,'handed_on'=>$day]);
    $admin=['role'=>'administrator','id'=>$newUser('administrator')]+$owner;
    $control=['role'=>'controller','id'=>$newUser('controller')]+$owner;
    $make=fn()=>applyChange($db,$owner,'journal-create',$scope+['version'=>$quote()['version'],'kind'=>'single',
        'shade'=>'A2','teeth'=>['11','12','13'],'input_kinds'=>['digital','digital','digital'],'due_on'=>$day,'handover_mode'=>'self'])['id'];
    $start=fn($id,$t)=>productionWrite($db,$owner,'production-start',['order_id'=>$id,'id'=>$t['id']]);
    $file=function($order,$n) use ($db,$lab,$owner) {
        $series=query($db,"INSERT INTO cad_series(lab_id,order_id,title,format,current_version) VALUES (?,?,'Замена','stl',?)
            ON CONFLICT(lab_id,order_id,lower(title),format) DO UPDATE SET current_version=excluded.current_version RETURNING id",
            [$lab,$order,$n])->fetchColumn();
        return query($db,"INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
            VALUES (?,?,?,100,?,?) RETURNING id",[$lab,$series,$n,hash('sha256',$order.':'.$n),$owner['id']])->fetchColumn();
    };
    $review=fn($id)=>cadVersion($db,$owner,$id)['scoped_at'];
    $select=fn($id,$items)=>['id'=>$id,'item_ids'=>$items,'confirmed'=>true,'note'=>'Выбранный участок'];
    $approve=fn($id,$items)=>['id'=>$id,'decision'=>'approved','item_ids'=>$items,'existing_work_confirmed'=>true,
        'scoped_at'=>$review($id),'note'=>'Требуется повторный контроль'];
    $reject=fn($id)=>decideCadVersion($db,$owner,['id'=>$id,'decision'=>'rejected','scoped_at'=>$review($id),'note'=>'Оставить исходник']);
    $o=$make();
    [$a,$b,$c]=array_column($card($o)['items'],'id');
    $initial=$file($o,1);
    blocked(fn()=>scopeCadReview($db,$owner,$select($initial,[$a])),409);
    decideCadVersion($db,$owner,['id'=>$initial,'decision'=>'approved']);
    [$ta,$tb,$tc]=$tasks($o);
    $start($o,$tb);
    $otherWorker=['role'=>'technician','id'=>$newUser('technician')]+$owner;
    $offer=productionShift($db,$owner,$read($o),$tb['id'],['decision'=>'offer','revision'=>0,
        'to_id'=>$otherWorker['id'],'note'=>'Сверить файл']);
    $pending=$file($o,2);
    $files=fn($user)=>readCadFiles($db,$user,['order'=>$o]);
    $clinicUser=['role'=>'clinic','clinic_id'=>$clinic]+$owner;
    checked($files($owner)['files'][0]['can_scope']&&!$files($admin)['files'][0]['can_scope'],'Scoped action restricted');
    $stale=$approve($pending,[$b]);
    blocked(fn()=>$finish($o,$tb),409);
    blocked(fn()=>$start($o,$ta),409);
    $scopeB=$select($pending,[$b]);
    blocked(fn()=>scopeCadReview($db,$admin,$scopeB),403);
    blocked(fn()=>scopeCadReview($db,$owner,$select($pending,[$a,$a])),409);
    blocked(fn()=>scopeCadReview($db,$owner,$select($pending,["999999"])),409);
    blocked(fn()=>scopeCadReview($db,$owner,['confirmed'=>false]+$scopeB),422);
    checked(applyChange($db,$owner,'cad-scope',$scopeB)['paused']===1,'Only running 12 paused');
    $fileRow=$files($owner)['files'][0];
    checked($fileRow['scope_names']===['Коронка · 12']&&$fileRow['scoped_at']===$review($pending)
        &&$fileRow['review_items']===[$b]&&!$fileRow['can_scope'],'Owner receives fixed selection and revision');
    checked(!isset($files($clinicUser)['files'][0]['scope_note']),'Internal scope rationale leaked to clinic');
    checked(!isset($files($worker)['files'][0]['scope_note']),'Internal scope rationale leaked to technician');
    blocked(fn()=>scopeCadReview($db,$owner,$scopeB),409);
    blocked(fn()=>decideCadVersion($db,$owner,$stale),409);
    blocked(fn()=>decideCadVersion($db,$owner,$approve($pending,[$a])),409);
    checked(array_column($tasks($o),'scan_ready')===[true,false,true],'Only 12 on hold');
    $pause=$tasks($o)[1]['pauses'][0];
    $resume=fn()=>productionWrite($db,$owner,'production-task-resume',
        ['id'=>$tb['id'],'order_id'=>$o,'last_pause_id'=>$pause['id']]);
    blocked($resume,409);
    blocked(fn()=>productionShift($db,$otherWorker,$read($o),$tb['id'],['decision'=>'accept','offer'=>$offer['offer']]),409);
    productionShift($db,$owner,$read($o),$tb['id'],['decision'=>'withdraw','offer'=>$offer['offer']]);
    $finish($o,$ta);
    $finish($o,$tc);
    checked(qualityQueue($db,$control,[])['total']===2,'Two independent checks');
    $qc($o,$ta);
    $row=$card($o);
    checked($row['command']==='files'&&$row['available_count']===1&&$row['pending_quality']
        &&$row['can_handoff_independent']&&$row['cad_blocked_count']===1,'Independent alternatives');
    $list=journalRows($db,$owner,['filter'=>'attention'])['rows'][0];
    checked($list['command']===$row['command']&&$list['available_count']===1&&$list['id']===$o,'List and card disagree');
    checked(array_column($row['items'],'cad_blocked')===[false,true,false],'Per-item hold in journal');
    checked(journalRows($db,$admin,['id'=>$o])['command']==='handoff','Admin may hand over 11');
    checked($deliver($o,[$a])['charged']===450000,'11 handed over on previous revision');
    blocked(fn()=>$deliver($o,[$b]),409);
    $reject($pending);
    checked($card($o)['scan_state']==='verified','Previously approved version still covers the work');
    checked($tasks($o)[1]['task_paused_at']!==null,'Never silently resume a technician');
    $resume();
    $finish($o,$tb);
    $qc($o,$tb);
    $qc($o,$tc);
    checked($card($o)['status']==='ready','QC after rejection');
    echo "PASS 11 handed over and 13 checked while 12 paused. Rejection, explicit resume and QC, stale scope and wrong roles.\n";
    $p=$file($o,3);
    blocked(fn()=>scopeCadReview($db,$owner,$select($p,[$a])),409);
    scopeCadReview($db,$owner,$select($p,[$b]));
    $packed=journalBatch($db,$admin,[$o])['orders'][0]['items'];
    $delivery=['handover_mode'=>'delivery']+$read($o);
    checked(array_column(orderDeliveryChoices($delivery,orderPositionDelivery($db,$delivery)),'id')===[$c],'Only 13 for delivery');
    checked(deliverySelection($db,$delivery,['item_ids'=>[$c]])===[$c],'13 available to courier');
    blocked(fn()=>deliverySelection($db,$delivery,['item_ids'=>[$b]]),409);
    checked($packed[0]['block']&&$packed[1]['block']&&!$packed[2]['block'],'Packing excludes delivered and held');
    blocked(fn()=>$deliver($o,[$c,$b]),409);
    checked($deliver($o,[$c])['charged']===450000,'13 independent handoff');
    decideCadVersion($db,$owner,$approve($p,[$b]));
    $row=$card($o);
    checked(array_map('boolval',array_column($row['items'],'quality_checked_at'))===[true,false,true],'Only 12 needs new QC');
    foreach ([$a=>$initial,$b=>$p,$c=>$initial] as $i=>$v)
        checked(query($db,'SELECT id FROM dental_item_cad_versions(?,?,?)',[$lab,$o,$i])->fetchColumn()===$v,'Per-item CAD version');
    $qc($o,$tb);
    $deliver($o,[$b]);
    checked($card($o)['charged']===1350000&&$card($o)['command']==='payment','Expected three charges for 13500');
    journalPayment($db,$owner,['id'=>$o,'amount'=>'13500','received_on'=>$day,'reference'=>'QA-'.bin2hex(random_bytes(5))]);
    checked($card($o)['command']==='documents','All paid, open documents');
    checked(journalRows($db,$admin,['id'=>$o])['command']==='open','No disclosure of balance');
    echo "PASS scoped v3, blocked mixed handoff, separate packing, two protected handoffs, recheck only 12. Three charges, 13500 total, paid, documents.\n";
    saveJournalPolicy($db,$owner,['clinic'=>$clinic,'allow_partial_handoff'=>false]);
    $full=$make();
    $base=$file($full,1);
    decideCadVersion($db,$owner,['id'=>$base,'decision'=>'approved']);
    foreach($tasks($full) as $t) $finish($full,$t);
    $qc($full);
    $new=$file($full,2);
    [$x,$y,$z]=array_column($card($full)['items'],'id');
    scopeCadReview($db,$owner,$select($new,[$y]));
    $row=$card($full);
    checked(!$row['can_handoff_independent']&&$row['available_count']===2,'Full kit required');
    blocked(fn()=>$deliver($full,[$x]),422);
    blocked(fn()=>$deliver($full,[$x,$y,$z]),409);
    $reject($new);
    checked($deliver($full,[$x,$y,$z])['charged']===1350000,'All delivered on original');
    echo "PASS full-kit agreement, partial and held handoff rejected, original version retained.\n";

    $job=$make();
    $scanNotices=fn()=>array_values(array_filter(readNotifications($db,$worker,[])['rows'],
        fn($r)=>$r['type']==='scan_verified'&&$r['reference_id']===$job));
    $state=fn($actor,$state)=>readWorkspace($db,$actor,'orders',['scan_state'=>$state]);
    $checkState=function($state) use ($db,$owner,$admin,$job,$card) {
        checked($card($job)['scan_state']===$state,'journal state '.$state);
        foreach ([$owner,$admin] as $actor) {
            $current=readWorkspace($db,$actor,'order',['id'=>$job]);
            checked($current['scan_state']===$state,'card state '.$state);
            $filter=['scan_state'=>$state,'worker'=>$current['team'][0]['worker'],'assignment'=>'assigned'];
            $list=readWorkspace($db,$actor,'orders',$filter);
            $queue=journalRows($db,$actor,$filter+['filter'=>'all','anchor'=>$job]);
            foreach ([$list,$queue] as $page) {
                checked($page['count']===1&&$page['rows'][0]['id']===$job&&$page['rows'][0]['scan_state']===$state,
                    'combined filter and count '.$state);
            }
        }
    };
    $checkState('missing');
    blocked(fn()=>$state($clinicUser,'review'),403);
    blocked(fn()=>$state($admin,'unknown'),422);
    $bad=$file($job,1);
    $checkState('review');
    $reject($bad);
    $checkState('replace');
    checked(!$scanNotices(),'never notify on first rejection');
    foreach ([$owner,$admin] as $actor) {
        $blocked=journalRows($db,$actor,['id'=>$job]);
        checked($blocked['command']==='files'&&$blocked['next_action']==='Заменить скан'&&$blocked['responsible']==='Клиника',
            'no request to re-approve a rejected file');
        checked(array_values($blocked['team_progress'])[0]['cad_needs_replacement'],'office sees replacement');
    }
    $firstTask=$tasks($job)[0];
    checked(!$firstTask['source_ready']&&$firstTask['cad_needs_replacement'],'blocked after rejection');
    blocked(fn()=>$start($job,$firstTask),409);
    $corrected=$file($job,2);
    $checkState('review');
    checked(!$state($admin,'replace')['count'],'stale replacement action');
    decideCadVersion($db,$owner,['id'=>$corrected,'decision'=>'approved']);
    $checkState('verified');
    checked($tasks($job)[0]['source_ready'],'approved correction opens the step');
    checked(count($scanNotices())===1,'one notification for three items');
    $notice=$scanNotices()[0]['id'];
    writeNotifications($db,$worker,'notification-read',['id'=>$notice]);
    $again=$file($job,3);
    checked(!$scanNotices(),'hide notice during review');
    $reject($again);
    checked($scanNotices()[0]['id']===$notice&&$scanNotices()[0]['read_at'],'fallback does not re-alert');
    $next=$file($job,4);
    decideCadVersion($db,$owner,['id'=>$next,'decision'=>'approved']);
    checked(count($scanNotices())===1&&!$scanNotices()[0]['read_at']&&$scanNotices()[0]['id']!==$notice,
        'new approval supersedes previous notification');
    blocked(fn()=>writeNotifications($db,$worker,'notification-read',['id'=>$notice]),404);
    foreach ($tasks($job) as $step) $finish($job,$step);
    checked(!$scanNotices(),'source alerts retire when no tasks remain');
    echo "PASS Missing scan, rejection, replacement, approval, safety gate, fallback and combined filters.\n";
} finally {
    $db->rollBack();
}
