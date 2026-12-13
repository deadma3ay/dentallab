<?php
declare(strict_types=1);
// No mail or worker. Exercise actual notification visibility under a rollback.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','workspace','journal','notifications','staff','clarifications','receipt-allocation'] as $name) require_once 'server/'.$name.'.php';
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
    $queue=fn($person,$wait='active',$extra=[])=>journalRows($db,$person,['wait'=>$wait]+$extra);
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
    $list=$queue($owner,'stock');
    checkWait($list['has_waits']&&$list['count']===1&&$list['rows'][0]['wait']['total']===2&&
        $list['rows'][0]['wait']['lead']==='storekeeper'&&!$list['rows'][0]['wait']['mine'],'One order for two materials');
    checkWait(!$queue($owner,'mine')['count']&&!$queue($owner,'overdue')['count']&&!$queue($owner,'cad')['count'],'Early backup');
    checkWait(!isset($queue($other)['has_waits'])&&!$queue($other)['count'],'Wrong lab');
    $office=$queue($admin);
    checkWait(!str_contains(json_encode($office),'M1')&&!str_contains(json_encode($office),$a)&&
        !isset($office['debt'])&&!isset($office['rows'][0]['balance']),'Material or money disclosed');
    foreach (orderWaitHistory($db,[$lab,$order],false) as $hidden)
        checkWait(!isset($hidden['source_id'])&&!isset($hidden['detail'])&&!isset($hidden['current_detail']),'Hidden stock');
    rejectRule(fn()=>$queue($owner,'other'));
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
    $progress=$history()[0];
    checkWait($progress['source_id']===$a&&$progress['detail']==='M1 · не хватает 2,5 г'&&
        $progress['current_detail']==='M1 · не хватает 1,5 г','Historical and actual shortage');
    $lateList=$queue($owner,'mine');
    checkWait($lateList['count']===1&&$lateList['rows'][0]['wait']['overdue']&&$lateList['rows'][0]['wait']['mine']&&
        $lateList['rows'][0]['wait']['elapsed']>=11&&$queue($owner,'overdue')['count']===1,'Backup after deadline');
    writeNotifications($db,$owner,'notification-read',['id'=>$alert[0]['id']]);
    $sync();
    checkWait(!$rows($owner),'Already read');
    query($db,'UPDATE production_tasks SET reserved_quantity=required_quantity WHERE lab_id=?',[$lab]);
    $sync();
    checkWait(!$rows($store)&&!readNotifications($db,$owner,[])['total'],'Closed material');
    checkWait(!$queue($owner)['count']&&!isset($queue($owner)['has_waits'])&&!isset($history()[0]['current_detail']),'Closed removed');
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
    checkWait($queue($admin,'mine')['count']===1&&$queue($owner,'mine')['count']===1&&
        $queue($admin,'cad')['rows'][0]['wait']['lead']==='owner','CAD, backup and lead');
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
    checkWait(!$queue($admin,'mine')['count']&&!$queue($owner)['count'],'Revoked assignment visible');
    $rule('cad',$owner,$admin,2);
    $sync();
    query($db,"UPDATE orders SET status='canceled' WHERE id=?",[$order]);
    $sync();
    $late();
    checkWait(!$rows($admin)&&!$rows($owner),'Canceled');
    checkWait(!$queue($owner)['count'],'Canceled wait');
    // Both the limit and the anchor must use the same order as the filtered count.
    query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,due_on,source,priority,status,total)
        SELECT ?,?,n,'Проверка',current_date+CASE WHEN n=2 THEN 14 ELSE 1 END,'digital','normal','production',900000
        FROM generate_series(2,39) n",[$lab,$clinic]);
    query($db,"INSERT INTO order_waits(lab_id,order_id,kind,source_id,revision,detail,opened_at,deadline)
        SELECT lab_id,id,'cad',gen_random_uuid(),3,'Проверка срока',now()-interval '30 minutes',
            now()+CASE WHEN number=2 THEN interval '-10 minutes' ELSE interval '10 minutes' END
        FROM orders WHERE lab_id=? AND number BETWEEN 2 AND 37",[$lab]);
    $start=$queue($owner,'active');
    $end=$queue($owner,'mine',['page'=>2]);
    checkWait($start['count']===36&&count($start['rows'])===30&&count($end['rows'])===6,'Page counts');
    checkWait($start['rows'][0]['number']===2&&$queue($admin,'mine')['count']===1,'Overdue before later deadline');
    checkWait($start['rows'][29]['next_id']===$end['rows'][0]['id']&&
        $queue($owner,'active',['anchor'=>$end['rows'][0]['id']])['page']===2,'Anchor and next order');
    checkWait($queue($owner,'cad',['q'=>'3'])['rows'][0]['number']===3,'Exact order number');
    checkWait($queue($owner,'active',['filter'=>'debt'])['count']===0,'Debt and waits');
    echo "PASS 36 waits, two pages, exact search, owner, backup, late priority and neighbours.\n";
    echo "PASS journal waits on one order, two materials, privacy, 2.5 to 1.5, escalation, CAD, revocation and closure.\n";
    echo "Wait rules OK. Two materials, 3 demands, partial and second shortage, late/read once, CAD version and no approval, off, roles, cancellation.\n";
} finally {
    $db->rollBack();
}
