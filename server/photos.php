<?php
declare(strict_types=1);

function normalizedPhoto(array $data,string $field='image'): string {
    requireValue(function_exists('imagecreatefromstring'),'Обработка фото временно недоступна.',503);
    $encoded=text($data,$field,'Фото',1000000,true);
    $bytes=base64_decode($encoded,true);
    requireValue(is_string($bytes)&&strlen($bytes)<=750000,'Проверьте размер фото.');
    $dimensions=@getimagesizefromstring($bytes);
    requireValue($dimensions&&in_array($dimensions[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)
        &&$dimensions[0]<=3000&&$dimensions[1]<=3000&&$dimensions[0]*$dimensions[1]<=6000000,
        'Приложите изображение JPEG или PNG до 3000 пикселей по стороне.');
    $photo=@imagecreatefromstring($bytes);
    requireValue((bool)$photo,'Не удалось прочитать изображение.');
    ob_start();
    $written=imagejpeg($photo,null,82);
    $normalized=ob_get_clean();
    requireValue($written&&is_string($normalized)&&strlen($normalized)<=750000,'Не удалось сохранить фото нужного размера.');
    return base64_encode($normalized);
}

function streamPrivatePhoto(string $encoded,string $filename): never {
    $bytes=base64_decode($encoded,true);
    requireValue(is_string($bytes),'Фото не найдено.',404);
    header('Content-Type: image/jpeg');
    header('Content-Disposition: inline; filename="'.$filename.'"');
    header('Content-Length: '.strlen($bytes));
    echo $bytes;
    exit;
}

function chatMessageContent(array $data): array {
    $body=text($data,'body','Сообщение',3000);
    $photos=$data['photos']??[];
    requireValue(is_array($photos)&&array_is_list($photos)&&count($photos)<=3,'Приложите до трёх фотографий.');
    requireValue($body!==''||$photos!==[],'Введите сообщение или приложите фото.');
    return [$body,array_map(static fn(mixed $photo): string=>normalizedPhoto(['image'=>$photo]),$photos)];
}

function chatPhotoField(bool $clinicChat): string {
    return $clinicChat?'clinic_message_id':'order_message_id';
}

function insertChatPhotos(PDO $db,string $lab,mixed $message,array $photos,bool $clinicChat): void {
    $field=chatPhotoField($clinicChat);
    foreach($photos as $position=>$photo) {
        query($db,"INSERT INTO chat_photos(lab_id,$field,position,jpeg_base64) VALUES (?,?,?,?)",[$lab,$message,$position,$photo]);
    }
}

function chatPhotoSql(bool $clinicChat): string {
    $field=chatPhotoField($clinicChat);
    return "COALESCE((SELECT json_agg(p.id ORDER BY p.position) FROM chat_photos p
        WHERE p.lab_id=m.lab_id AND p.$field=m.id),'[]'::json) AS photos";
}

function decodeChatPhotos(array $rows): array {
    foreach($rows as &$row) $row['photos']=json_decode($row['photos'],true,8,JSON_THROW_ON_ERROR);
    unset($row);
    return $rows;
}

function streamChatPhoto(PDO $db,array $user,array $params): never {
    $scope=[$user['lab_id'],id($params['id']??null)];
    $filter='';
    if ($user['clinic_id']) {
        $filter=' AND COALESCE(o.clinic_id,c.clinic_id)=?';
        $scope[]=$user['clinic_id'];
    }
    if ($doctor=$user['clinic_doctor_id']??null) {
        $filter.=' AND o.doctor_id=?';
        $scope[]=$doctor;
    }
    $photo=query($db,"SELECT p.jpeg_base64 FROM chat_photos p
        LEFT JOIN messages m ON m.lab_id=p.lab_id AND m.id=p.order_message_id
        LEFT JOIN orders o ON o.lab_id=m.lab_id AND o.id=m.order_id
        LEFT JOIN clinic_messages c ON c.lab_id=p.lab_id AND c.id=p.clinic_message_id
        WHERE p.lab_id=? AND p.id=? $filter",$scope)->fetchColumn();
    requireValue(is_string($photo),'Фото не найдено.',404);
    streamPrivatePhoto($photo,'chat-photo.jpg');
}
