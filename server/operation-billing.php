<?php
declare(strict_types=1);

const OPERATION_BILLING_UNITS = ['minute'=>'мин','hour'=>'ч','piece'=>'шт.','gram'=>'г','ml'=>'мл','fixed'=>'операция'];
const OPERATION_AMOUNT_FIELDS = 'billing_unit,billing_quantity,billing_amount';

function operationBillingUnit(array $data): string {
    $unit=$data['billing_unit']??'minute';
    requireValue(is_string($unit)&&isset(OPERATION_BILLING_UNITS[$unit]),'Выберите единицу тарифа.');
    return $unit;
}

function operationBillingAmount(string $unit,int $minutes,int $quantity,int $rate,bool $included): int {
    if ($included) return 0;
    [$quantity,$scale]=match($unit) {
        'minute'=>[$minutes,1],
        'hour'=>[$minutes,60],
        'fixed'=>[1,1],
        default=>[$quantity,1000],
    };
    return intdiv($quantity,$scale)*$rate+intdiv(($quantity%$scale)*$rate+intdiv($scale,2),$scale);
}

function operationAmount(array $operation): int {
    return $operation['included']?0:(int)($operation['billing_amount']??$operation['minutes']*$operation['rate']);
}

function operationQuantityLabel(array $operation): string {
    $unit=$operation['billing_unit']??'minute';
    $minutes=(int)$operation['minutes'];
    return match($unit) {
        'minute'=>$minutes.' мин',
        'hour'=>intdiv($minutes,60).' ч '.($minutes%60).' мин',
        'fixed'=>'1 операция',
        default=>rtrim(rtrim(number_format((int)$operation['billing_quantity']/1000,3,',',' '),'0'),',')
            .' '.OPERATION_BILLING_UNITS[$unit],
    };
}
