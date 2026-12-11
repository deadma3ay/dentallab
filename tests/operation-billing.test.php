<?php
declare(strict_types=1);
require __DIR__.'/../server/operation-billing.php';

$cases=[
    ['minute',20,0,3000,false,60000],
    ['hour',31,0,100,false,52],
    ['piece',5,2000,45000,false,90000],
    ['gram',5,2250,85000,false,191250],
    ['ml',5,125,1200,false,150],
    ['fixed',45,0,5000,false,5000],
    ['gram',5,2250,85000,true,0],
    ['gram',5,0,85000,false,0],
    ['ml',1,999999999999,1000000000,false,999999999999000000],
];
foreach($cases as [$unit,$minutes,$quantity,$rate,$included,$expected]) {
    if (operationBillingAmount($unit,$minutes,$quantity,$rate,$included)!==$expected)
        throw new RuntimeException('Wrong billed amount for '.$unit);
}
if (operationAmount(['included'=>false,'minutes'=>20,'rate'=>3000])!==60000
    || operationAmount(['included'=>false,'minutes'=>20,'rate'=>3000,'billing_amount'=>0])!==0
    || operationQuantityLabel(['billing_unit'=>'gram','minutes'=>5,'billing_quantity'=>2250])!=='2,25 г')
    throw new RuntimeException('Historical amount fallback or frozen pricing failed');
echo "OK: exact commercial operation rates, rounding and legacy rows\n";
