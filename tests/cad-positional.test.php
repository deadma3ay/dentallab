<?php
declare(strict_types=1);
foreach(['core','cad','notifications','production','production-reserve','production-pause','workspace','position-delivery',
    'logistics','logistics-shipments','stock','branches','courier','operation-billing','route-inputs','route-calculations',
    'courier-stops','delivery-point'] as $module) require_once __DIR__.'/../server/'.$module.'.php';

function assertCadPosition(bool $ok,string $description): void {
    if (!$ok) throw new RuntimeException($description);
}

function denyCadPosition(int $status,callable $call): void {
    try { $call(); }
    catch(RequestError $failure) {
        assertCadPosition($failure->getCode()===$status,'Unexpected status '.$failure->getCode().' '.$failure->getMessage());
        return;
    }
    throw new RuntimeException('Request was unexpectedly allowed.');
}

$db=db();
$db->beginTransaction();
try {
    $lab=query($db,"INSERT INTO labs(name) VALUES ('QA CAD позиции') RETURNING id")->fetchColumn();
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA клиника') RETURNING id",[$lab])->fetchColumn();
    $people=[];
    foreach(['owner','technician','courier','controller'] as $role) {
        $id=query($db,'INSERT INTO users(lab_id,name,email,password_hash,role) VALUES (?,?,?,?,?) RETURNING id',
            [$lab,'CAD '.$role,'cad-qa-'.bin2hex(random_bytes(6)).'@example.test','unusable-fixture-password',$role])->fetchColumn();
        $people[$role]=['id'=>$id,'lab_id'=>$lab,'role'=>$role,'clinic_id'=>null,'name'=>'CAD '.$role];
    }
    $owner=$people['owner'];
    $technician=$people['technician'];
    $controller=$people['controller'];
    $order=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,due_on,source,priority,status,total,planned_production)
        VALUES (?,?,1,'QA CAD','2038-12-01','digital','normal','accepted',0,true) RETURNING id",[$lab,$clinic])->fetchColumn();
    $items=[];
    $tasks=[];
    foreach(['Отгружена','Повторный контроль','Текущая операция'] as $index=>$title) {
        $items[$index]=query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price)
            VALUES (?,?,?,'','','',1,0) RETURNING id",[$lab,$order,$title])->fetchColumn();
        $tasks[$index]=query($db,"INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,assignee,planned_minutes,technician_id)
            VALUES (?,?,?,0,'QA операция','CAD техник',10,?) RETURNING id",
            [$lab,$order,$items[$index],$index===2?$technician['id']:null])->fetchColumn();
    }
    $series=query($db,"INSERT INTO cad_series(lab_id,order_id,title,format,current_version)
        VALUES (?,?,'QA исходник','stl',1) RETURNING id",[$lab,$order])->fetchColumn();
    $one=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,1,100,?,?) RETURNING id',[$lab,$series,hash('sha256','cad-review-one'),$owner['id']])->fetchColumn();
    decideCadVersion($db,$owner,['id'=>$one,'decision'=>'approved']);
    denyCadPosition(404,fn()=>cadVersion($db,$controller,$one));
    foreach([0,2] as $index) productionWrite($db,$owner,'production-start',['order_id'=>$order,'id'=>$tasks[$index]]);
    foreach([0,1] as $index) {
        productionWrite($db,$owner,'production-finish',['order_id'=>$order,'id'=>$tasks[$index],'minutes'=>10]);
        productionWrite($db,$owner,'production-quality',['order_id'=>$order,'item_id'=>$items[$index],'checked'=>true]);
    }
    $visit=logisticsWrite($db,$owner,'logistics-new',['order_id'=>$order,'item_ids'=>[$items[0]],'kind'=>'delivery',
        'address'=>'QA адрес','contact'=>'QA контакт','visit_date'=>'2038-12-01','window_from'=>'10:00','window_to'=>'12:00'])['id'];
    logisticsWrite($db,$owner,'logistics-status',['id'=>$visit,'status'=>'scheduled','courier_id'=>$people['courier']['id']]);
    foreach(['on_way','completed'] as $status) logisticsWrite($db,$owner,'logistics-status',['id'=>$visit,'status'=>$status]);
    $initial=productionTasks($db,$owner,$order);
    foreach($initial as $task) assertCadPosition($task['source_snapshot']['versions'][0]['id']===$one,'Source was not pinned.');

    $two=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,2,101,?,?) RETURNING id',[$lab,$series,hash('sha256','cad-review-two'),$owner['id']])->fetchColumn();
    query($db,'UPDATE cad_series SET current_version=2 WHERE lab_id=? AND id=?',[$lab,$series]);
    assertCadPosition(cadVersion($db,$technician,$one)['version']===1,'Active operation lost its approved source.');
    denyCadPosition(404,fn()=>cadVersion($db,$technician,$two));
    $approval=['id'=>$two,'decision'=>'approved','note'=>'QA сверка','existing_work_confirmed'=>true];
    denyCadPosition(422,fn()=>decideCadVersion($db,$owner,$approval));
    denyCadPosition(409,fn()=>decideCadVersion($db,$owner,$approval+['item_ids'=>[$items[0]]]));
    decideCadVersion($db,$owner,$approval+['item_ids'=>[$items[1]]]);
    $pending=qualityQueue($db,$controller,['item'=>$items[1]]);
    assertCadPosition($pending['review_source']['versions'][0]['id']===$two,'Missing version for the unit requiring reinspection.');
    assertCadPosition(cadVersion($db,$controller,$two)['version']===2,'Controller lost the revised source.');
    denyCadPosition(404,fn()=>cadVersion($db,$controller,$one));
    denyCadPosition(404,fn()=>qualityQueue($db,$controller,['item'=>$items[0]]));
    denyCadPosition(404,fn()=>qualityQueue($db,$controller,['item'=>$items[2]]));
    $readback=array_column(cadReviewPositions($db,visibleOrder($db,$owner,$order)),null,'id');
    assertCadPosition($readback[$items[0]]['assigned_delivery']&&$readback[$items[0]]['quality_checked_at']!==null,
        'Delivered item was reopened.');
    assertCadPosition($readback[$items[1]]['quality_checked_at']===null,'Changed item requires a new quality check.');
    assertCadPosition(logisticsRecord($db,$owner,$visit)['status']==='completed','Delivery history was altered.');
    foreach([$one,$two,$one] as $index=>$file) {
        $current=query($db,'SELECT id FROM dental_item_cad_versions(?,?,?)',[$lab,$order,$items[$index]])->fetchColumn();
        assertCadPosition($current===$file,'Incorrect per-item approved version.');
    }
    $status=productionTasks($db,$technician,$order)[0];
    assertCadPosition($status['source_ready']&&$status['source_snapshot']['versions'][0]['id']===$one,'Running task was repinned.');
    denyCadPosition(404,fn()=>cadVersion($db,$technician,$two));
    $result=['order_id'=>$order,'id'=>$tasks[2],'minutes'=>10];
    productionWrite($db,$technician,'production-finish',$result);
    denyCadPosition(409,fn()=>productionWrite($db,$technician,'production-finish',$result));
    productionWrite($db,$owner,'production-quality',['order_id'=>$order,'item_id'=>$items[1],'checked'=>true]);
    denyCadPosition(404,fn()=>cadVersion($db,$controller,$two));
    assertCadPosition(cadVersion($db,$controller,$one)['version']===1,'Second task uses a different approved version.');
    echo "OK: controller has source access only for pending units, including a revised legacy unit.\n";
    $operations=(int)query($db,'SELECT count(*) FROM operations WHERE lab_id=? AND order_id=?',[$lab,$order])->fetchColumn();
    assertCadPosition($operations===3,'Source revision or completion replay duplicated an operation.');
    echo "OK: pinned CAD versions, selected quality reopening, delivery history, technician scope and operation replay\n";
} finally {
    $db->rollBack();
}
