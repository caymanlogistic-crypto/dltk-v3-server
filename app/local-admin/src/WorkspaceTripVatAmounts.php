<?php
declare(strict_types=1);

const WORKSPACE_EXPENSE_VAT_OPTIONS = [
    'none'=>'Без НДС',
    '0'=>'0%',
    '5'=>'5%',
    '7'=>'7%',
    '10'=>'10%',
    '20'=>'20%',
    '22'=>'22%',
];

function workspace_expense_vat_rate(mixed $value): ?string {
    return is_string($value) && array_key_exists($value,WORKSPACE_EXPENSE_VAT_OPTIONS) ? $value : null;
}

function workspace_trip_gross_to_net_minor(int $amount,int $rate): int {
    $factor=100+$rate;
    $net=intdiv(abs($amount)*100+intdiv($factor,2),$factor);
    return $amount<0 ? -$net : $net;
}
