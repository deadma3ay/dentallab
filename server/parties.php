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

const INVOICE_BANK_FIELDS=['bank_name','bik','bank_account','correspondent_account'];

function labBankVersion(string $lab,array $seller): string {
    // Include the recipient as well. Do not apply a bank form to a different legal entity.
    $values=[$lab];
    foreach (['name','legal_name','inn','kpp',...INVOICE_BANK_FIELDS] as $key) $values[]=$seller[$key]??'';
    return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
}

function invoiceBankMissing(array $seller): array {
    $missing=[];
    foreach (INVOICE_BANK_FIELDS as $key) {
        $value=trim((string)($seller[$key]??''));
        if ($value===''||isset(PARTY_DIGITS[$key])&&(!ctype_digit($value)||!in_array(strlen($value),PARTY_DIGITS[$key],true)))
            $missing[$key]=PARTY_FIELDS[$key];
    }
    return $missing;
}

function invoiceBankNotice(array $user,array $seller): array {
    $missing=invoiceBankMissing($seller);
    if (!$missing) return [];
    return ['bank_check'=>['missing'=>array_values($missing),
        'version'=>$user['role']==='owner'?labBankVersion($user['lab_id'],$seller):null]];
}

function requireInvoiceBank(array $seller): void {
    $missing=invoiceBankMissing($seller);
    requireValue(!$missing,'Для выпуска счёта заполните банковские реквизиты лаборатории. Проверьте поля «'.
        implode('», «',$missing).'». Обновите предпросмотр.',409);
}

function saveInvoiceBank(PDO $db,array $user,array $data): array {
    owner($user);
    $bank=['bank_version'=>text($data,'bank_version','Версия реквизитов',64,true)];
    foreach (INVOICE_BANK_FIELDS as $key) {
        $bank[$key]=isset(PARTY_DIGITS[$key])?optionalDigits($data,$key,PARTY_FIELDS[$key],PARTY_DIGITS[$key]):
            text($data,$key,PARTY_FIELDS[$key],PARTY_LIMITS[$key],true);
    }
    requireInvoiceBank($bank);
    saveParty($db,$user,'lab',$bank);
    return ['ok'=>true];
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
        if ($isLab&&isset($data['bank_version'])) requireValue(labBankVersion($lab,$existing)===$data['bank_version'],
            'Получатель или банковские реквизиты уже изменились. Обновите данные и проверьте их ещё раз.',409);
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
    return ['id'=>$record]+($isLab?['bank_version'=>labBankVersion($lab,$values)]:[]);
}
