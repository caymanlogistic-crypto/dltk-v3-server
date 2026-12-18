<?php
declare(strict_types=1);

require_once __DIR__.'/VitrineClipboard.php';

const WORKSPACE_TRIP_CALCULATED_NET_COLUMN='NET';

function workspace_trip_calculated_net_column(): array {
    return ['letter'=>WORKSPACE_TRIP_CALCULATED_NET_COLUMN,'label'=>'Вычисленное нетто, кг',
        'width'=>150,'alignRight'=>true,'filter'=>false,'readOnly'=>'Расчётное значение',
        'help'=>'При пустом фактическом нетто: вес J минус 3 700 кг для 40 футов или 2 350 кг для 20 футов.'];
}

function workspace_trip_calculated_net(string $type,string $gross,string $actualWeights): ?array {
    $actual=trim(explode('/',$actualWeights,2)[0]);
    if (!in_array($actual,['','—','–','-'],true)) return null;
    $tare=match (trim($type)) {'40'=>3700,'20'=>2350,default=>null};
    $hundredths=workspace_trip_loaded_gross_hundredths($gross);
    if ($tare===null || $hundredths===null || $hundredths<=$tare*100) return null;
    return ['kg'=>workspace_trip_weight_decimal($hundredths-$tare*100),'tare'=>$tare];
}

function workspace_trip_loaded_gross_hundredths(string $gross): ?int {
    $normalized=vitrine_grouped_decimal_input($gross,2);
    if ($normalized===null || $normalized==='') return null;
    [$whole,$fraction]=array_pad(explode(',',str_replace(' ','',$normalized),2),2,'');
    if (strlen($whole)>5) return null;
    $hundredths=(int)$whole*100+(int)str_pad($fraction,2,'0');
    [$minimum,$maximum]=vitrine_compact_integer_bounds('weight');
    return $hundredths<$minimum*100 || $hundredths>$maximum*100 ? null : $hundredths;
}

function workspace_trip_weight_decimal(int $hundredths): string {
    $decimal=rtrim(str_pad((string)($hundredths%100),2,'0',STR_PAD_LEFT),'0');
    return (string)intdiv($hundredths,100).($decimal==='' ? '' : '.'.$decimal);
}

function workspace_trip_actual_net(string $weights): string {
    $net=vitrine_grouped_decimal_input(explode('/',$weights,2)[0],3)??'';
    return str_replace([' ', ','],['','.'],$net);
}

function workspace_trip_actual_gross(string $weights): string {
    $gross=vitrine_grouped_decimal_input(explode('/',$weights,2)[1]??'',3)??'';
    return str_replace([' ', ','],['','.'],$gross);
}

function workspace_trip_gross_when_missing(string $actualWeights,string $gross): string {
    $actual=trim(explode('/',$actualWeights,2)[1]??'');
    if (!in_array($actual,['','—','–','-'],true)) return '';
    $hundredths=workspace_trip_loaded_gross_hundredths($gross);
    return $hundredths===null ? '' : workspace_trip_weight_decimal($hundredths);
}
