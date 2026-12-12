<?php
declare(strict_types=1);
// No mail or worker. Exercise actual notification visibility under a rollback.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','workspace','journal','notifications','staff'] as $name) require_once 'server/'.$name.'.php';
function checkWait(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function rejectRule(callable $fn): void {
    try { $fn(); } catch (RequestError $e) {checkWait($e->getCode()===422,$e->getMessage());return;}
    throw new RuntimeException('Unexpected access');
}

$db=db();
$db->beginTransaction();
try {
    $makeLab=fn()=>query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Ожидание',true) RETURNING id")->fetchColumn();
    $lab=$makeLab();
    $member=function($role,$scope=null,$root=null) use($db,$lab) {
        $scope??=$lab;
        return ['lab_id'=>$scope,'id'=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role,login_user_id)
            VALUES (?, ?, gen_random_uuid()::text||'@example.test','!',?,?) RETURNING id",
            [$scope,$role,$role,$root])->fetchColumn(),'role'=>$role,'clinic_id'=>null];
    };
    $owner=$member('owner');
    $admin=$member('administrator');
    $store=$member('storekeeper');
    $alt=$member('purchaser',null,$store['id']);
    $other=$member('owner',$makeLab());
    $rule=fn($kind,$lead,$backup,$revision=0)=>setWaitRule($db,$owner,[
        'kind'=>$kind,'enabled'=>true,'minutes'=>10,'revision'=>$revision,'lead_id'=>$lead['id'],'backup_id'=>$backup['id']]);
    rejectRule(fn()=>$rule('stock',$store,$alt));
    rejectRule(fn()=>$rule('cad',$store,$owner));
    rejectRule(fn()=>$rule('stock',$store,$other));
    $rule('stock',$store,$owner);
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'QA') RETURNING id",[$lab])->fetchColumn();
    $order=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,due_on,source,priority,status,total)
        VALUES (?,?,1,'QA',current_date+3,'digital','normal','production',900000) RETURNING id",[$lab,$clinic])->fetchColumn();
    $history=fn()=>orderWaitHistory($db,[$lab,$order]);
    $rows=fn($person)=>readNotifications($db,$person,['unread'=>'1'])['rows'];
    $sync=fn()=>syncOrderWaits($db,$lab);
    $late=function() use($db,$lab) {
        query($db,"UPDATE order_waits SET opened_at=now()-interval '11 minutes',deadline=now()-interval '1 minute'
            WHERE lab_id=? AND closed_at IS NULL",[$lab]);
        query($db,"UPDATE notifications n SET deliver_at=CASE WHEN n.type LIKE 'wait_backup_%' THEN w.deadline ELSE w.opened_at END
            FROM order_waits w WHERE n.wait_id=w.id AND w.lab_id=? AND w.closed_at IS NULL",[$lab]);
    };
    $item=query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price)
        VALUES (?,?,'Работа','11','Zr','A2',1,900000) RETURNING id",[$lab,$order])->fetchColumn();
    $material=fn($sku)=>query($db,"INSERT INTO materials(lab_id,sku,name,unit,minimum,target)
        VALUES (?,?,?,'г',0,0) RETURNING id",[$lab,$sku,$sku])->fetchColumn();
    $a=$material('M1');
    $b=$material('M2');
    foreach ([1,2] as $n) $task=query($db,"INSERT INTO production_tasks
        (lab_id,order_id,item_id,position,name,planned_minutes,material_id,required_quantity)
        VALUES (?,?,?,?,'CAD',12,?,1250) RETURNING id",[$lab,$order,$item,$n,$a])->fetchColumn();
    query($db,"INSERT INTO production_task_supplies(lab_id,order_id,task_id,material_id,ordinal,required_quantity)
        VALUES (?,?,?,?,1,800)",[$lab,$order,$task,$b]);
    $sync();
    $sync();
    $open=$history();
    checkWait(count($open)===2&&in_array('M1 · не хватает 2,5 г',array_column($open,'detail')),'Grouped stock');
    checkWait(!$rows($owner)&&!$rows($other)&&!$rows($alt),'Premature or wrong recipient');
    $early=query($db,"SELECT id FROM notifications WHERE lab_id=? AND type='wait_backup_stock' LIMIT 1",[$lab])->fetchColumn();
    try {
        writeNotifications($db,$owner,'notification-read',['id'=>$early]);
        throw new RuntimeException('Premature read');
    } catch (RequestError $e) { checkWait($e->getCode()===404,'Wrong denial'); }
    writeNotifications($db,$owner,'notification-read-all',[]);
    query($db,'UPDATE production_task_supplies SET reserved_quantity=800 WHERE lab_id=?',[$lab]);
    query($db,'UPDATE production_tasks SET reserved_quantity=500 WHERE lab_id=?',[$lab]);
    $sync();
    $late();
    $sync();
    $sync();
    $alert=$rows($owner);
    checkWait(count($alert)===1&&$alert[0]['type']==='wait_backup_stock'&&$alert[0]['reference_id']===$a,'One late shortage');
    checkWait(count($history())===2&&count($rows($store))===1,'Partial stock restarted clock');
    writeNotifications($db,$owner,'notification-read',['id'=>$alert[0]['id']]);
    $sync();
    checkWait(!$rows($owner),'Already read');
    query($db,'UPDATE production_tasks SET reserved_quantity=required_quantity WHERE lab_id=?',[$lab]);
    $sync();
    checkWait(!$rows($store)&&!readNotifications($db,$owner,[])['total'],'Closed material');
    query($db,'UPDATE production_tasks SET reserved_quantity=1000 WHERE lab_id=?',[$lab]);
    $sync();
    checkWait(count($history())===3,'Fresh episode');
    setWaitRule($db,$owner,['kind'=>'stock','revision'=>1,'enabled'=>false]);
    $sync();
    checkWait(!$rows($store),'Disabled');

    $rule('cad',$owner,$admin);
    $series=query($db,"INSERT INTO cad_series(lab_id,order_id,title,format) VALUES (?,?,'QA','stl') RETURNING id",[$lab,$order])->fetchColumn();
    $upload=function($version) use($db,$lab,$series,$owner) {
        $id=query($db,"INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
            VALUES (?,?,?,124,?,?) RETURNING id",[$lab,$series,$version,hash('sha256',(string)$version),$owner['id']])->fetchColumn();
        query($db,'UPDATE cad_series SET current_version=? WHERE id=?',[$version,$series]);
        return $id;
    };
    $upload(1);
    $sync();
    $current=$upload(2);
    $sync();
    $late();
    $sync();
    checkWait(count($rows($admin))===1&&$rows($admin)[0]['type']==='wait_backup_cad','Latest pending version only');
    checkWait($history()[0]['source_id']===$current&&$history()[0]['overdue'],'Active rule');
    checkWait(query($db,"SELECT count(*) FROM cad_versions WHERE series_id=? AND decision='pending'",[$series])->fetchColumn()==2,
        'No medical automation');
    query($db,"UPDATE cad_versions SET decision='approved' WHERE id=?",[$current]);
    $sync();
    checkWait(!$rows($admin)&&!$rows($owner),'Reviewed');
    $upload(3);
    $sync();
    foreach ([false,true] as $enabled) {
        officeAccessWrite($db,$owner,'staff-access',['id'=>$admin['id'],'enabled'=>$enabled]);
        $sync();
    }
    $late();
    checkWait(!$rows($admin)&&!$rows($owner),'Disabled role returns');
    $rule('cad',$owner,$admin,2);
    $sync();
    query($db,"UPDATE orders SET status='canceled' WHERE id=?",[$order]);
    $sync();
    $late();
    checkWait(!$rows($admin)&&!$rows($owner),'Canceled');
    echo "Wait rules OK. Two materials, 3 demands, partial and second shortage, late/read once, CAD version and no approval, off, roles, cancellation.\n";
} finally {
    $db->rollBack();
}
