<?php
declare(strict_types=1);

function readOrderConstructions(PDO $db,array $user,array $params): array {
    manageClinic($user);
    $order=visibleOrder($db,$user,$params['id']??null);
    $rows=query($db,'SELECT design,parts,imported_at FROM order_constructions WHERE lab_id=? AND order_id=?
        ORDER BY imported_at DESC,design',[$user['lab_id'],$order['id']])->fetchAll();
    foreach ($rows as &$row) $row['parts']=json_decode($row['parts'],true,5,JSON_THROW_ON_ERROR);
    return $rows;
}

function importOrderConstruction(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue(in_array($order['status'],['production','quality','ready','transferred','delivered','closed'],true),
        'Загрузите конструкцию после начала работ по наряду.',409);
    $design=id($data['design']??null);
    $parts=$data['parts']??null;
    requireValue(is_array($parts)&&array_is_list($parts)&&count($parts)>=1&&count($parts)<=100,
        'В конструкции должно быть от 1 до 100 деталей.');
    $clean=[];
    foreach ($parts as $part) {
        requireValue(is_array($part),'Проверьте состав детали.');
        $teeth=$part['teeth']??null;
        requireValue(is_array($teeth)&&array_is_list($teeth)&&count($teeth)<=32,'Проверьте номера зубов.');
        foreach ($teeth as $tooth)
            requireValue(is_string($tooth)&&preg_match('/^[1-4][1-8]$/D',$tooth)===1,'Проверьте номера зубов.');
        $clean[]=['material'=>text($part,'material','Материал exocad',120),'type'=>text($part,'type','Тип детали',80),
            'teeth'=>array_values(array_unique($teeth))];
    }
    $scope=[$user['lab_id'],$order['id'],$design];
    $json=json_encode($clean,JSON_THROW_ON_ERROR);
    $saved=query($db,'INSERT INTO order_constructions(lab_id,order_id,design,parts,author_id) VALUES (?,?,?,?,?)
        ON CONFLICT(lab_id,order_id,design) DO NOTHING RETURNING design',[...$scope,$json,$user['id']])->fetchColumn();
    if (!$saved) requireValue((bool)query($db,'SELECT 1 FROM order_constructions WHERE lab_id=? AND order_id=? AND design=? AND parts=?::jsonb',
        [...$scope,$json])->fetchColumn(),'Эта версия конструкции уже сохранена с другим составом.',409);
    return ['id'=>$design];
}

function removeOrderConstruction(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    $design=id($data['design']??null);
    $imported=text($data,'imported_at','Дата импорта',64,true);
    $result=query($db,'DELETE FROM order_constructions WHERE lab_id=? AND order_id=? AND design=?
        AND imported_at::text=? RETURNING design',[$user['lab_id'],$order['id'],$design,$imported])->fetchColumn();
    requireValue((bool)$result,'Конструкция изменилась или уже удалена. Обновите список.',409);
    return ['id'=>$design];
}
