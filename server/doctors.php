<?php
declare(strict_types=1);

function clinicDoctors(PDO $db,array $user,array $params): array {
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $all=canManageClinic($user)&&($params['all']??'')==='1';
    if ($doctor=$user['clinic_doctor_id']??null) {
        return query($db,'SELECT id,name,specialty,active FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=?',
            [...$scope,$doctor])->fetchAll();
    }
    return query($db,'SELECT id,name,specialty,active FROM clinic_doctors WHERE lab_id=? AND clinic_id=?'
        .($all?'':' AND active').' ORDER BY active DESC,name,specialty,id',$scope)->fetchAll();
}

function writeClinicDoctor(PDO $db,array $user,string $action,array $data): array {
    manageClinic($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    if ($action==='clinic-doctor-active') {
        requireValue(is_bool($data['active']??null),'Укажите состояние врача.');
        $doctor=query($db,'UPDATE clinic_doctors SET active=? WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id',
            [$data['active']?'true':'false',...$scope,id($data['id']??null)])->fetchColumn();
    } else {
        $values=[text($data,'name','ФИО врача',100,true),text($data,'specialty','Специальность',120)];
        $doctor=($data['id']??'')===''?
            query($db,'INSERT INTO clinic_doctors(lab_id,clinic_id,name,specialty) VALUES (?,?,?,?) RETURNING id',
                [...$scope,...$values])->fetchColumn():
            query($db,'UPDATE clinic_doctors SET name=?,specialty=? WHERE lab_id=? AND clinic_id=? AND id=? RETURNING id',
                [...$values,...$scope,id($data['id'])])->fetchColumn();
    }
    requireValue(is_string($doctor),'Врач не найден.',404);
    return ['id'=>$doctor];
}

function orderDoctor(PDO $db,string $lab,string $clinic,array $data): array {
    if (($data['doctor_id']??'')==='') return [null,text($data,'doctor','Врач',100)];
    $doctor=query($db,'SELECT id,name FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=? AND active',
        [$lab,$clinic,id($data['doctor_id'])])->fetch();
    requireValue((bool)$doctor,'Врач недоступен для этой клиники.',404);
    return [$doctor['id'],$doctor['name']];
}

function clinicDoctorAccess(PDO $db,array $scope,mixed $value): ?string {
    if ($value===null||$value===''||$value==='clinic') return null;
    return orderDoctor($db,$scope[0],$scope[1],['doctor_id'=>$value])[0];
}

function doctorDocumentVisibility(string $doc='d'): string {
    return "EXISTS (SELECT 1 FROM orders assigned
        WHERE assigned.lab_id=$doc.lab_id AND assigned.id=$doc.order_id AND assigned.doctor_id=?
        AND ($doc.kind='work_order' OR $doc.handoff_id IS NOT NULL OR NOT EXISTS (
            SELECT 1 FROM period_invoice_orders billed
            JOIN orders member ON member.lab_id=billed.lab_id AND member.id=billed.order_id
            WHERE billed.lab_id=$doc.lab_id AND billed.anchor_order_id=$doc.order_id
            AND (($doc.cancelled_at IS NULL AND billed.retired_by IS NULL) OR billed.retired_by=$doc.id)
            AND member.doctor_id IS DISTINCT FROM assigned.doctor_id)))";
}

function doctorRoute(array $user,string $method,string $action): void {
    if (empty($user['clinic_doctor_id'])) return;
    $allowed=$method==='GET'?
        ['dashboard','orders','order','clinic-branches','clinic-doctors','catalog','documents','document','pdf','order-documents',
            'correction-pdf','warranty-claims','warranty-photo','inbox','chat-photo','notifications','logistics','logistics-item',
            'cad-files','cad-download','fittings']:
        ['new-order','order-catalog','message','order-clarification-answer','warranty-report','warranty-photo-add','logistics-new',
            'notification-read','notification-read-all','notification-settings','cad-upload','fitting-move','fitting-feedback'];
    requireValue(in_array($action,$allowed,true),'В кабинете врача доступны только его заказы и связанные данные.',403);
}
