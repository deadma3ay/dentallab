<?php
declare(strict_types=1);

function clinicDoctorScope(PDO $db,array $user,mixed $requested): array {
    $clinic=$requested===null?$user['clinic_id']:id($requested);
    requireValue($clinic!==null,'Выберите клинику.');
    requireValue(!$user['clinic_id']||$user['clinic_id']===$clinic,'Клиника не найдена.',404);
    $scope=[$user['lab_id'],$clinic];
    requireValue((bool)query($db,'SELECT 1 FROM clinics WHERE lab_id=? AND id=?',$scope)->fetchColumn(),'Клиника не найдена.',404);
    return $scope;
}

function clinicDoctors(PDO $db,array $user,array $params): array {
    $scope=clinicDoctorScope($db,$user,$params['clinic']??null);
    $all=$user['role']==='owner'&&($params['all']??'')==='1';
    return query($db,'SELECT id,name,specialty,active FROM clinic_doctors WHERE lab_id=? AND clinic_id=?'
        .($all?'':' AND active').' ORDER BY active DESC,name,specialty,id',$scope)->fetchAll();
}

function writeClinicDoctor(PDO $db,array $user,string $action,array $data): array {
    owner($user);
    $scope=clinicDoctorScope($db,$user,$data['clinic']??null);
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
