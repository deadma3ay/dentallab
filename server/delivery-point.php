<?php
declare(strict_types=1);

// The ordering branch still owns the samples and fittings. Only the outbound
// shipment of the finished work can use this independent, agreed destination.
function agreedDestination(PDO $db,array $user,string $clinic,?string $origin,string $mode,array $data): ?array {
    if (!isset($data['delivery_to'])) {
        requireValue($mode!=='delivery'||$origin,'Выберите филиал или согласованную точку доставки.');
        return null;
    }
    $to=$data['delivery_to'];
    requireValue(canManageClinic($user),'Согласовать точку выдачи может сотрудник лаборатории.',403);
    requireValue($mode==='delivery'&&is_array($to)&&($to['confirmed']??null)===true,
        'Подтвердите согласование точки доставки с клиникой.');
    if (($to['kind']??null)==='branch') {
        $id=id($to['id']??null);
        requireValue($id!==$origin&&!array_diff(array_keys($to),['kind','id','revision','confirmed']),
            'Выберите другой филиал этой клиники.');
        $revision=query($db,'SELECT revision FROM clinic_branches WHERE lab_id=? AND clinic_id=? AND id=? AND active FOR SHARE',
            [$user['lab_id'],$clinic,$id])->fetchColumn();
        $point=selectClinicBranch($db,$user['lab_id'],$clinic,$id);
        requireValue(($to['revision']??null)===$revision,'Филиал доставки изменился. Обновите адрес и повторите согласование.',409);
    } else {
        requireValue(($to['kind']??null)==='custom'&&!array_diff(array_keys($to),['kind','address','contact','confirmed']),
            'Проверьте согласованную точку.');
        $point=['name'=>'Согласованная точка','address'=>text($to,'address','Адрес доставки',240,true),
            'contact'=>text($to,'contact','Контакт получателя',200,true),'phone'=>''];
    }
    return ['point'=>$point,'confirmed_by'=>$user['id'],'confirmed_at'=>gmdate('c')];
}

function saveDeliveryPoint(PDO $db,string $lab,string $order,?array $destination): void {
    if ($destination) query($db,'UPDATE orders SET result_destination=? WHERE lab_id=? AND id=?',
        [json_encode($destination,JSON_THROW_ON_ERROR),$lab,$order]);
}

function resultPoint(array $order): ?array {
    if (empty($order['result_destination'])) return null;
    return json_decode($order['result_destination'],true,8,JSON_THROW_ON_ERROR)['point'];
}

function draftDestination(PDO $db,array $scope,mixed $to): array {
    requireValue(is_array($to)&&in_array($to['kind']??null,['branch','custom'],true),'Проверьте точку доставки.');
    if ($to['kind']==='custom') return ['kind'=>'custom','address'=>text($to,'address','Адрес доставки',240),
        'contact'=>text($to,'contact','Контакт получателя',200)];
    if (empty($to['id'])) return ['kind'=>'branch'];
    $id=id($to['id']);
    requireValue(is_int($to['revision']??null)&&query($db,'SELECT 1 FROM clinic_branches WHERE lab_id=? AND clinic_id=? AND id=?',
        [...$scope,$id])->fetchColumn(),'Проверьте филиал доставки.');
    return ['kind'=>'branch','id'=>$id,'revision'=>$to['revision']];
}
