<?php
declare(strict_types=1);
require_once __DIR__.'/clinic-directory.php';

const PARTY_FIELDS = [
    'name'=>'Название',
    'legal_name'=>'Полное юридическое наименование',
    'inn'=>'ИНН',
    'kpp'=>'КПП',
    'ogrn'=>'ОГРН или ОГРНИП',
    'address'=>'Юридический адрес',
    'mailing_address'=>'Почтовый адрес',
    'delivery_address'=>'Адрес доставки',
    'bank_name'=>'Банк',
    'bik'=>'БИК',
    'bank_account'=>'Расчётный счёт',
    'correspondent_account'=>'Корреспондентский счёт',
    'phone'=>'Телефон',
    'email'=>'Электронная почта',
    'signer_position'=>'Должность подписанта',
    'signer_name'=>'ФИО подписанта',
    'signer_authority'=>'Основание полномочий',
];
const PARTY_DIGITS = ['inn'=>[10,12],'kpp'=>[9],'ogrn'=>[13,15],
    'bik'=>[9],'bank_account'=>[20],'correspondent_account'=>[20]];
const PARTY_LIMITS = ['name'=>100,'legal_name'=>160,'address'=>240,'mailing_address'=>240,'delivery_address'=>240,
    'bank_name'=>160,'phone'=>40,'email'=>254,'signer_position'=>100,'signer_name'=>160,'signer_authority'=>240];

function partyColumns(string $kind): string {
    return implode(',',array_keys(PARTY_FIELDS)) . ($kind==='lab'?',bank_details':',contact');
}

function partyValues(array $data,string $kind): array {
    $values = [];
    foreach (PARTY_FIELDS as $field=>$label) {
        $values[$field] = isset(PARTY_DIGITS[$field]) ? optionalDigits($data,$field,$label,PARTY_DIGITS[$field])
            : text($data,$field,$label,PARTY_LIMITS[$field],$field==='name');
    }
    requireValue($values['email']==='' || filter_var($values['email'],FILTER_VALIDATE_EMAIL)!==false,'Проверьте электронную почту.');
    if ($kind==='lab') $values['bank_details']=text($data,'bank_details','Дополнительные банковские сведения',500);
    else $values['contact']=text($data,'contact','Контакт',200);
    return $values;
}

function saveParty(PDO $db,array $user,string $kind,array $data): array {
    if ($kind==='supplier') supplyAccess($user,'purchaser');
    elseif ($kind==='clinic') manageClinic($user);
    else owner($user);
    $lab = $user['lab_id'];
    $isLab = $kind==='lab';
    $table = match($kind) { 'lab'=>'labs','supplier'=>'suppliers',default=>'clinics' };
    $columns = partyColumns($kind);
    $key = $isLab ? [$lab] : (isset($data['id']) ? [$lab,id($data['id'])] : []);
    $where = $isLab ? 'id=?' : 'lab_id=? AND id=?';
    if ($key) {
        $existing = query($db,"SELECT $columns FROM $table WHERE $where",$key)->fetch();
        requireValue((bool)$existing,'Карточка организации не найдена.',404);
        $data += $existing;
    }
    $values = partyValues($data,$kind);
    if ($kind==='clinic') checkClinicMatches($db,$user,$data,$values,$existing??null);
    if ($kind==='supplier'&&$key&&$existing['email']!==$values['email']) $values['auto_email']='false';
    if ($key) {
        $changes = implode(',',array_map(static fn(string $column): string => "$column=?",array_keys($values)));
        $record = query($db,"UPDATE $table SET $changes WHERE $where RETURNING id",[...array_values($values),...$key])->fetchColumn();
    } else {
        $values['lab_id']=$lab;
        $columns=implode(',',array_keys($values));
        $placeholders=implode(',',array_fill(0,count($values),'?'));
        $record=query($db,"INSERT INTO $table($columns) VALUES ($placeholders) RETURNING id",array_values($values))->fetchColumn();
    }
    return ['id'=>$record];
}
