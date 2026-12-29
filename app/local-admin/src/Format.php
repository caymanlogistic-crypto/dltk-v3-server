<?php
declare(strict_types=1);

function workspace_string(mixed $value): string {
    if (is_bool($value)) return $value ? 'TRUE' : 'FALSE';
    return (string)(visible_value($value)??'');
}

function workspace_inn_checksum_valid(string $inn): bool {
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) return false;
    $verify=static function(array $weights,int $digit) use ($inn): bool {
        $sum=0;
        foreach ($weights as $index=>$weight) $sum+=$weight*(int)$inn[$index];
        return $sum%11%10===(int)$inn[$digit];
    };
    return strlen($inn)===10 ? $verify([2,4,10,3,5,9,4,6,8],9)
        : $verify([7,2,4,10,3,5,9,4,6,8],10) && $verify([3,7,2,4,10,3,5,9,4,6,8],11);
}

function vitrine_status_key(string $name): string {
    return mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u',' ',$name)), 'UTF-8');
}

/** Display archived formatting only. No source service, workbook, or formula execution. */
function display_cell(array $cell): ?string {
    if(isset($cell['formattedValue']))return (string)$cell['formattedValue'];
    $value=cell_value($cell);
    if(is_bool($value))return $value?'TRUE':'FALSE';
    if(!is_int($value)&&!is_float($value))return null;
    $type=$cell['effectiveFormat']['numberFormat']['type']??'';
    if(!in_array($type,['DATE','DATE_TIME','TIME'],true)||$value<0||$value>2958465)return null;
    $stamp=(int)round(($value-25569)*86400);
    return gmdate($type==='TIME'?'H:i':($type==='DATE_TIME'?'d.m.Y H:i':'d.m.Y'),$stamp);
}
