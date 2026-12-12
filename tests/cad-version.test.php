<?php
declare(strict_types=1);
require __DIR__.'/../server/core.php';
require __DIR__.'/../server/cad.php';
require __DIR__.'/../server/notifications.php';

function checkCad(bool $condition,string $case): void {
    if (!$condition) throw new RuntimeException($case);
}

function expectCadError(int $status,callable $call): void {
    try { $call(); }
    catch(RequestError $failure) {
        checkCad($failure->getCode()===$status,'Unexpected CAD error status');
        return;
    }
    throw new RuntimeException('Expected CAD request to be denied');
}

$db=db();
$db->beginTransaction();
try {
    $lab=query($db,"INSERT INTO labs(name) VALUES ('CAD QA') RETURNING id")->fetchColumn();
    $clinics=[];
    foreach(['CAD QA clinic','Other CAD QA clinic'] as $name)
        $clinics[]=query($db,'INSERT INTO clinics(lab_id,name) VALUES (?,?) RETURNING id',[$lab,$name])->fetchColumn();
    $accounts=[];
    foreach(['owner','clinic','technician'] as $role) {
        $clinic=$role==='clinic'?$clinics[1]:null;
        $user=query($db,'INSERT INTO users(lab_id,clinic_id,name,email,password_hash,role) VALUES (?,?,?,?,?,?) RETURNING id',
            [$lab,$clinic,'CAD QA '.$role,'cad-qa-'.bin2hex(random_bytes(6)).'@example.test','unusable-fixture-password',$role])->fetchColumn();
        $accounts[$role]=['lab_id'=>$lab,'id'=>$user,'role'=>$role,'clinic_id'=>$clinic];
    }
    $id=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,due_on,source,priority,status,total,digital_source_ref)
        VALUES (?,?,1,'CAD QA order','2030-01-01','digital','normal','accepted',0,'fixture reference') RETURNING id",
        [$lab,$clinics[0]])->fetchColumn();
    $line=query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price)
        VALUES (?,?,'CAD QA line','','','',1,0) RETURNING id",[$lab,$id])->fetchColumn();
    $owner=$accounts['owner'];
    $technician=$accounts['technician'];
    $order=cadOrder($db,$owner,$id);
    checkCad(digitalSourceReady($db,$order),'Manual reference should open an order without versions');
    expectCadError(404,fn()=>readCadFiles($db,$technician,['order'=>$id]));
    expectCadError(404,fn()=>readCadFiles($db,$accounts['clinic'],['order'=>$id]));
    query($db,"INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,planned_minutes,technician_id)
        VALUES (?,?,?,0,'CAD QA task',10,?)",[$lab,$id,$line,$technician['id']]);
    $series=query($db,"INSERT INTO cad_series(lab_id,order_id,title,format,current_version)
        VALUES (?,?,'mesh','stl',1) RETURNING id",[$lab,$id])->fetchColumn();
    $digest=hash('sha256','synthetic-version-one');
    $one=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,1,100,?,?) RETURNING id',[$lab,$series,$digest,$owner['id']])->fetchColumn();
    checkCad(cadDuplicate($db,$lab,$series,$digest)['id']===$one,'Duplicate hash should point at the first version');
    checkCad(!digitalSourceReady($db,$order),'An unapproved upload supersedes the manual reference');
    expectCadError(404,fn()=>cadVersion($db,$technician,$one));
    decideCadVersion($db,$owner,['id'=>$one,'decision'=>'approved']);
    checkCad(digitalSourceReady($db,$order),'Approval should reopen the task');
    checkCad(cadVersion($db,$technician,$one)['version']===1,'Assigned technician should see the approved version');
    query($db,'UPDATE production_tasks SET started_at=now() WHERE lab_id=? AND order_id=?',[$lab,$id]);
    $two=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,2,101,?,?) RETURNING id',[$lab,$series,hash('sha256','synthetic-version-two'),$owner['id']])->fetchColumn();
    query($db,'UPDATE cad_series SET current_version=2 WHERE lab_id=? AND id=?',[$lab,$series]);
    checkCad(!digitalSourceReady($db,$order),'The old approval must not apply to a new version');
    expectCadError(404,fn()=>cadVersion($db,$technician,$one));
    expectCadError(409,fn()=>decideCadVersion($db,$owner,['id'=>$one,'decision'=>'approved']));
    expectCadError(422,fn()=>decideCadVersion($db,$owner,['id'=>$two,'decision'=>'approved']));
    decideCadVersion($db,$owner,['id'=>$two,'decision'=>'approved','existing_work_confirmed'=>true,'note'=>'Предыдущая операция проверена']);
    checkCad(digitalSourceReady($db,$order),'The new approval should reopen the task');
    checkCad(cadVersion($db,$technician,$two)['version']===2,'Assigned technician should see only the current version');
    checkCad(count(readCadFiles($db,$technician,['order'=>$id])['files'])===1,'Technician must not see the older version');
    $three=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,3,101,?,?) RETURNING id',[$lab,$series,hash('sha256','synthetic-version-three'),$owner['id']])->fetchColumn();
    query($db,'UPDATE cad_series SET current_version=3 WHERE lab_id=? AND id=?',[$lab,$series]);
    checkCad(!digitalSourceReady($db,$order),'An undecided revision should keep the gate closed');
    decideCadVersion($db,$owner,['id'=>$three,'decision'=>'rejected','note'=>'QA возврат к согласованной версии']);
    checkCad(digitalSourceReady($db,$order),'Rejecting a revision should restore the reviewed source');
    checkCad(cadVersion($db,$technician,$two)['version']===2,'Technician should retain the reviewed source');
    expectCadError(404,fn()=>cadVersion($db,$technician,$three));
    $secondSeries=query($db,"INSERT INTO cad_series(lab_id,order_id,title,format,current_version)
        VALUES (?,?,'new mesh','stl',1) RETURNING id",[$lab,$id])->fetchColumn();
    $firstRejected=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,1,100,?,?) RETURNING id',[$lab,$secondSeries,hash('sha256','new-series-rejected'),$owner['id']])->fetchColumn();
    decideCadVersion($db,$owner,['id'=>$firstRejected,'decision'=>'rejected','note'=>'QA первая версия отклонена']);
    checkCad(!digitalSourceReady($db,$order),'A rejected first version does not supply an approved source');
    echo "OK: scoped CAD versions, rejection fallback, technician access, and work-review confirmation\n";
} finally {
    $db->rollBack();
}
