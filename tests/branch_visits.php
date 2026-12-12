<?php
declare(strict_types=1);
// No external calls. Every synthetic row and the rehearsal migration roll back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','logistics','logistics-shipments','courier','notifications','route-calculations','branches','route-inputs','courier-stops','courier-marks','route-sheet','fittings'] as $name)
    require_once 'server/'.$name.'.php';
function checkBranch(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected state at line '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
}
function rejectBranch(PDO $db,int $status,callable $call): void {
    $db->exec('SAVEPOINT qa_review');
    try { $call(); } catch (RequestError $e) {
        $db->exec('ROLLBACK TO SAVEPOINT qa_review');
        if ($e->getCode()!==$status) throw $e;
        return;
    }
    throw new RuntimeException('Unexpectedly allowed');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Branch QA',true) RETURNING id")->fetchColumn();
    $account=fn($role)=>['role'=>$role,'lab_id'=>$lab,'clinic_id'=>null,'id'=>query($db,
        "INSERT INTO users(lab_id,name,email,password_hash,role) VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",
        [$lab,$role])->fetchColumn()];
    $owner=$account('owner');
    $driver=$account('courier')+['name'=>'QA'];
    $other=$account('courier');
    $admin=$account('administrator');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Clinic') RETURNING id",[$lab])->fetchColumn();
    $today=(new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
    $data=['clinic'=>$clinic,'name'=>'Центральный','address'=>'Тестовая, 1','contact'=>'Стойка','phone'=>'100',
        'opens_at'=>'08:00','closes_at'=>'19:00','courier_note'=>'Первый вход','latitude'=>'56.84','longitude'=>'60.63'];
    $created=saveClinicBranch($db,$owner,$data);
    $branch=$created['id'];
    $original=selectClinicBranch($db,$lab,$clinic,$branch);
    $insert=function($kind,$status) use($db,$lab,$clinic,$original,$driver,$today) {
        $id=query($db,"INSERT INTO logistics_requests(lab_id,clinic_id,kind,address,contact,visit_date,window_from,window_to,
            comment,status,courier_id,courier,branch_snapshot,strict_handoff)
            VALUES (?,?,?,?,?,?,'12:00','13:00',?,?,?,'QA',?,true) RETURNING id",
            [$lab,$clinic,$kind,$original['address'],branchContact($original),$today,$original['courier_note'],$status,
              $driver['id'],json_encode($original,JSON_THROW_ON_ERROR)])->fetchColumn();
        createLogisticsShipments($db,$lab,$id,$kind,['shipment_count'=>1]);
        return $id;
    };
    $pickup=$insert('pickup','scheduled');
    $delivery=$insert('delivery','scheduled');
    $scope=['date'=>$today,'courier'=>$driver['id']];
    $read=fn($id)=>logisticsRead($db,$owner,'logistics-item',['id'=>$id]);
    $latest=fn()=>courierRoute($db,$driver,['date'=>$today]);
    $old=courierRoute($db,$owner,$scope);
    $plan=$scope+['validator'=>$old['validator'],'points'=>[$pickup,$delivery],'groups'=>[[$pickup,$delivery]]];
    checkBranch(publishCourierRoute($db,$owner,$plan)['revision']===1);
    $stop=$latest()['points'][0]['route_stop_id'];
    checkBranch($stop&&$latest()['points'][1]['route_stop_id']===$stop);
    $done=$insert('pickup','completed');
    $draft=$insert('pickup','scheduled');
    query($db,"UPDATE logistics_requests SET address='Другая точка' WHERE lab_id=? AND id=?",[$lab,$draft]);
    $separate=array_column(courierRoute($db,$owner,$scope)['points'],null,'id')[$draft];
    checkBranch(!$separate['branch_check']&&$separate['point']===null);
    $move=['address'=>'Новая, 2','contact'=>'Второй этаж','phone'=>'200']+$data;
    $moved=saveClinicBranch($db,$admin,$created+$move);
    $list=fn()=>logisticsRead($db,$owner,'logistics',['check_branch'=>$branch]);
    checkBranch(count($list())===3&&!$read($done)['branch_check']&&$read($done)['address']==='Тестовая, 1');
    checkBranch((int)clinicBranches($db,$owner,['clinic'=>$clinic,'all'=>'1'])[0]['visits_to_check']===3);
    checkBranch($latest()['points'][0]['actions']===[]&&$latest()['points'][0]['address']==='Тестовая, 1');
    $paper=routeSheetData($db,$driver,$scope)['points'][0];
    checkBranch(str_contains($paper['address'],'приостановлен')&&$paper['contact']===''&&$paper['comment']==='');
    checkBranch(routeSheetData($db,$owner,$scope+['version'=>1])['points'][0]['address']==='Тестовая, 1');
    $snap=routingInputSnapshot($db,$owner,$scope);
    checkBranch(in_array('branch_check',array_column($snap['issues'],'code'),true)&&!$snap['ready']);
    $route=courierRoute($db,$owner,$scope);
    rejectBranch($db,409,fn()=>publishCourierRoute($db,$owner,$scope+['validator'=>$route['validator'],
        'points'=>array_column($route['points'],'id')]));
    $depart=['id'=>$pickup,'step'=>'depart','route_stop_id'=>$stop];
    rejectBranch($db,409,fn()=>courierAction($db,$driver,$depart));
    rejectBranch($db,409,fn()=>logisticsWrite($db,$owner,'logistics-shipment-dispatch',['id'=>$delivery]));
    $review=fn($id)=>['id'=>$id,'version'=>$read($id)['branch_change']['version'],
        'decision'=>'update','contact'=>'Второй этаж · 200','comment'=>'Новая дверь','reason'=>'Подтвердила клиника'];
    $stale=$review($pickup);
    rejectBranch($db,403,fn()=>confirmVisitBranch($db,$admin,$stale));
    rejectBranch($db,422,fn()=>confirmVisitBranch($db,$owner,['reason'=>' ']+$stale));
    checkBranch($stale['version']!==''&&$read($pickup)['branch_change']['current']['latitude']===null);
    $updated=saveClinicBranch($db,$owner,['courier_note'=>'Новая дверь','latitude'=>'','longitude'=>'']+$moved+$move);
    rejectBranch($db,409,fn()=>confirmVisitBranch($db,$owner,$stale));
    $first=$review($pickup);
    $second=$review($delivery);
    checkBranch(confirmVisitBranch($db,$owner,$first)['revision']===2);
    rejectBranch($db,409,fn()=>confirmVisitBranch($db,$owner,$first));
    rejectBranch($db,409,fn()=>confirmVisitBranch($db,$owner,$second));
    $actual=$latest()['points'];
    checkBranch(count($actual)===2&&$actual[0]['address']==='Новая, 2'&&$actual[0]['contact']==='Второй этаж · 200'
        &&$actual[0]['route_stop_id']===null&&$actual[1]['route_stop_id']===null&&$actual[1]['branch_check']);
    checkBranch($read($pickup)['branch']['latitude']===null&&count($list())===2);
    $keep=['decision'=>'keep']+$review($delivery);
    checkBranch(confirmVisitBranch($db,$owner,$keep)['revision']===3);
    checkBranch(!$read($delivery)['branch_check']&&$read($delivery)['address']==='Тестовая, 1');
    $history=query($db,"SELECT points->0->>'address' FROM courier_route_versions
        WHERE lab_id=? AND courier_id=? ORDER BY revision",[$lab,$driver['id']])->fetchAll(PDO::FETCH_COLUMN);
    checkBranch($history===['Тестовая, 1','Новая, 2','Новая, 2']);
    $_SERVER['HTTP_X_REQUEST_ID']=query($db,'SELECT gen_random_uuid()')->fetchColumn();
    $now=(int)floor(microtime(true)*1000);
    $result=recordedCourierAction($db,$driver,$depart+['offline'=>['revision'=>1,'date'=>$today,'marked_at'=>$now,'synced_at'=>$now]]);
    checkBranch($result['review']&&$read($pickup)['status']==='scheduled');
    $solo=['id'=>$pickup,'step'=>'depart'];
    rejectBranch($db,409,fn()=>courierAction($db,$driver,$solo));
    checkBranch(courierAction($db,$driver,$solo+['route_revision'=>3])['status']==='on_way');
    $third=saveClinicBranch($db,$owner,['address'=>'Третья, 3']+$updated+$move);
    rejectBranch($db,409,fn()=>confirmVisitBranch($db,$owner,$review($pickup)));
    checkBranch($latest()['points'][0]['actions']===['problem']&&count($list())===3);
    checkBranch(confirmVisitBranch($db,$owner,['decision'=>'keep']+$review($pickup))['revision']===4);
    checkBranch($read($pickup)['address']==='Новая, 2'&&!$read($pickup)['branch_check']);
    $new=$insert('return','new');
    checkBranch($read($new)['branch_check']&&confirmVisitBranch($db,$owner,$review($new))['revision']===null);
    checkBranch($latest()['published']['revision']===4);
    $snapshot=selectClinicBranch($db,$lab,$clinic,$branch);
    $order=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
        handover_mode,branch_snapshot) VALUES (?,?,1,'QA','DL-1234567890AB','QA','digital','normal','accepted',
        current_date+3,450000,'self',?) RETURNING *",[$lab,$clinic,json_encode($snapshot,JSON_THROW_ON_ERROR)])->fetch();
    $fit=query($db,"INSERT INTO order_fittings(lab_id,order_id,visit_date,window_from,window_to,mode,address,contact)
        VALUES (?,?,?,'12:00','13:00','delivery','Отдельная точка','Секретарь') RETURNING *",
        [$lab,$order['id'],$today])->fetch();
    $window=[$today,'12:00','13:00'];
    $out=fittingTrip($db,$owner,$order,$fit,false,$window);
    checkBranch(!$read($out)['branch_check']&&$read($out)['address']==='Отдельная точка');
    $fourth=saveClinicBranch($db,$owner,['address'=>'Четвёртая, 4']+$third+$move);
    confirmVisitBranch($db,$owner,$review($out));
    $confirmed=query($db,'SELECT * FROM order_fittings WHERE lab_id=? AND id=?',[$lab,$fit['id']])->fetch();
    checkBranch($confirmed['revision']===2&&$confirmed['address']==='Четвёртая, 4');
    $back=fittingTrip($db,$owner,$order,$confirmed,true,$window);
    checkBranch(!$read($back)['branch_check']&&$read($back)['address']==='Четвёртая, 4'
        &&$read($back)['contact']===$confirmed['contact']);
    checkBranch(query($db,"SELECT branch_snapshot->>'address' FROM orders WHERE lab_id=? AND id=?",
        [$lab,$order['id']])->fetchColumn()==='Третья, 3');
    $archived=archiveClinicBranch($db,$owner,$fourth+['clinic'=>$clinic,'active'=>false]);
    $choice=$review($back);
    rejectBranch($db,409,fn()=>confirmVisitBranch($db,$owner,$choice));
    confirmVisitBranch($db,$owner,['decision'=>'keep']+$choice);
    checkBranch(!$read($back)['branch_check']);
    rescheduleVisit($db,$owner,['id'=>$back,'visit_date'=>$today,'window_from'=>'15:00','window_to'=>'16:00','note'=>'Новое окно']);
    checkBranch($read($back)['branch_check']);
    echo "Fitting OK. Separate point, confirmed location and return, frozen order, archive and expiry of the time-slot exception.\n";
    echo "Branch OK. Combined stop split, published 1..4, stale/old offline blocked, unpublished and closed visits preserved, in-transit address frozen.\n";
} finally {
    $db->rollBack();
}
