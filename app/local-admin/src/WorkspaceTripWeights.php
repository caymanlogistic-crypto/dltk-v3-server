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
    if ($actual!=='' && $actual!=='—') return null;
    $tare=match (trim($type)) {'40'=>3700,'20'=>2350,default=>null};
    $normalized=vitrine_grouped_decimal_input($gross,2);
    if ($tare===null || $normalized===null || $normalized==='') return null;
    [$whole,$fraction]=array_pad(explode(',',str_replace(' ','',$normalized),2),2,'');
    if (strlen($whole)>5) return null;
    $hundredths=(int)$whole*100+(int)str_pad($fraction,2,'0');
    [$minimum,$maximum]=vitrine_compact_integer_bounds('weight');
    if ($hundredths<$minimum*100 || $hundredths>$maximum*100 || $hundredths<=$tare*100) return null;
    $net=$hundredths-$tare*100;
    $decimal=rtrim(str_pad((string)($net%100),2,'0',STR_PAD_LEFT),'0');
    return ['kg'=>(string)intdiv($net,100).($decimal==='' ? '' : '.'.$decimal),'tare'=>$tare];
}
