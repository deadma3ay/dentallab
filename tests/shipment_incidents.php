<?php
declare(strict_types=1);
// No external calls. Every synthetic row and the rehearsal migration roll back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','logistics','logistics-shipments','courier','notifications','route-calculations'] as $name)
    require_once 'server/'.$name.'.php';
function checkIncident(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected incident or custody state');
}
function rejectIncident(PDO $db,int $status,callable $call): void {
    $db->exec('SAVEPOINT qa_incident');
    try { $call(); } catch (RequestError $e) {
        $db->exec('ROLLBACK TO SAVEPOINT qa_incident');
        if ($e->getCode()!==$status) throw $e;
        return;
    }
    throw new RuntimeException('Unexpectedly allowed');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Incident QA',true) RETURNING id")->fetchColumn();
    $account=fn($role)=>['role'=>$role,'lab_id'=>$lab,'clinic_id'=>null,'id'=>query($db,
        "INSERT INTO users(lab_id,name,email,password_hash,role) VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",
        [$lab,$role])->fetchColumn()];
    $owner=$account('owner');
    $driver=$account('courier');
    $other=$account('courier');
    $admin=$account('administrator');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Clinic') RETURNING id",[$lab])->fetchColumn();
    $visit=query($db,"INSERT INTO logistics_requests(lab_id,clinic_id,kind,address,contact,visit_date,window_from,window_to,
        comment,status,courier_id,courier,route_position) VALUES (?,?,'pickup','QA','QA',current_date,'12:00','13:00',
        '','picked_up',?,'QA',1) RETURNING *",[$lab,$clinic,$driver['id']])->fetch();
    $id=$visit['id'];
    createLogisticsShipments($db,$lab,$id,'pickup',['shipment_count'=>2]);
    $rows=fn()=>logisticsShipments($db,$lab,$id);
    [$a,$b]=array_column($rows(),'id');
    $data=['id'=>$id,'step'=>'incident','incident_kind'=>'lost','note'=>'Not at handoff','shipment_ids'=>[$b],'custody_revision'=>1];
    rejectIncident($db,409,fn()=>reportShipmentIncident($db,$owner,$visit,$data));
    moveLogisticsShipments($db,$driver,$visit,'collect',[$a,$b]);
    rejectIncident($db,409,fn()=>reportShipmentIncident($db,$other,$visit,$data));
    rejectIncident($db,422,fn()=>reportShipmentIncident($db,$owner,$visit,array_replace($data,['note'=>' '])));
    rejectIncident($db,422,fn()=>reportShipmentIncident($db,$owner,$visit,array_replace($data,['shipment_ids'=>[$a,$b]])));
    $incident=courierAction($db,$driver,$data)['incident_id'];
    rejectIncident($db,409,fn()=>reportShipmentIncident($db,$owner,$visit,$data));
    rejectIncident($db,409,fn()=>checkShipmentCourier($db,$owner,$visit,$other['id'],'Other'));
    rejectIncident($db,409,fn()=>moveLogisticsShipments($db,$owner,$visit,'accept',[$a,$b]));
    checkIncident(array_column($rows(),'state')===['courier','courier']);
    checkIncident($rows()[1]['incident']==='lost'&&$rows()[1]['holder_id']===$driver['id']);
    checkIncident((int)query($db,"SELECT count(*) FROM notifications WHERE lab_id=? AND type='shipment_lost'",[$lab])->fetchColumn()===2);
    checkIncident(!moveLogisticsShipments($db,$owner,$visit,'accept',[$a]));
    $close=['id'=>$id,'incident_id'=>$incident,'resolution'=>'Located, label verified','decision'=>'resume','confirmed'=>true];
    rejectIncident($db,403,fn()=>closeShipmentIncident($db,$admin,$close));
    rejectIncident($db,422,fn()=>closeShipmentIncident($db,$owner,array_replace($close,['confirmed'=>false])));
    closeShipmentIncident($db,$owner,$close);
    rejectIncident($db,409,fn()=>closeShipmentIncident($db,$owner,$close));
    rejectIncident($db,409,fn()=>reportShipmentIncident($db,$owner,$visit,$data));
    checkIncident($rows()[1]['state']==='courier'&&!$rows()[1]['incident']);
    $late=reportShipmentIncident($db,$admin,$visit,array_replace($data,['incident_kind'=>'damaged','custody_revision'=>3]));
    rejectIncident($db,409,fn()=>closeShipmentIncident($db,$owner,$close));
    closeShipmentIncident($db,$owner,array_replace($close,['incident_id'=>$late['incident_id'],'decision'=>'return']));
    checkIncident(logisticsRecord($db,$owner,$id)['status']==='completed');
    checkIncident(array_column($rows(),'state')===['received','received']);
    checkIncident(count(shipmentIncidentHistory($db,$visit))===2);
    checkIncident((int)query($db,'SELECT count(*) FROM logistics_shipment_events WHERE lab_id=?',[$lab])->fetchColumn()===4);
    echo "Incidents OK. Two holds, custody, role, stale reopen/close, partial receipt and actual return.\n";
} finally { $db->rollBack(); }
