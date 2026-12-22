<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function assert_diadoc_hub_review(bool $actual,string $description): void {
    if (!$actual) throw new RuntimeException($description);
}

$item=['archive'=>true,'needsRegister'=>false,'hasRegister'=>true,'sellerInn'=>'7720000000',
    'invoiceNumber'=>'98','invoiceDate'=>'2026-12-14'];
$registryLines=[];
foreach ([['TKRU4621588','2026-12-07',2570000,null],['TSRU1406248','2026-12-10',2650000,263],
    ['RBGU4054800','2026-12-14',14550000,310]] as [$container,$date,$amount,$trip]) {
    $registryLines[]=['source'=>'register','label'=>'Итого за рейс по реестру','fields'=>[],
        'container'=>$container,'date'=>$date,'amountMinor'=>$amount,'registerTripTotalMinor'=>$amount,
        'tripResult'=>$trip===null ? ['state'=>'old_period'] : ['state'=>'found','row'=>$trip]];
}
$registry=['source'=>'register','services'=>$registryLines,'serviceInvoiceTotal'=>19770000,'registerTotalChecked'=>true];

$rateLine=static fn(int $trip,int $billed,?int $base): array=>
    ['trip'=>$trip,'key'=>'transport','incomingMinor'=>$billed,'baseMinor'=>$base,'issue'=>null];
$totals=static fn(array $lines,int $total,array $sums=[],array $rates=[],bool $terminal=false): ?array=>
    diadoc_invoice_hub_comparable_totals(['lines'=>$lines,'total'=>$total,'registryTripTotals'=>$sums],
        $rates,$item['sellerInn'],$terminal);
assert_diadoc_hub_review($totals([$rateLine(1,120,100),$rateLine(2,80,100)],200)===['invoiceMinor'=>200,'systemMinor'=>200],
    'Opposite line differences cancel in the full total');
assert_diadoc_hub_review($totals([$rateLine(1,120,100),$rateLine(2,90,100)],210,terminal:true)===['invoiceMinor'=>210,'systemMinor'=>200],
    'Terminal totals compare the full amounts on billed lines only');
$historical=['old'=>true,'date'=>'2026-12-07','trip'=>null,'issue'=>diadoc_rate_trip_status(['state'=>'old_period']),
    'incomingMinor'=>2570000,'baseMinor'=>null];
$registerTotal=['totalOnly'=>true,'needsBreakdown'=>true];
$registryAmounts=[$historical,$registerTotal+$rateLine(263,2650000,2650000),$registerTotal+$rateLine(310,14550000,14500000)];
$registryComparison=[$historical,$rateLine(263,2650000,null),$rateLine(310,14550000,null)];
assert_diadoc_hub_review($totals($registryComparison,19770000,$registryAmounts)===['invoiceMinor'=>17200000,'systemMinor'=>17150000],
    'Register totals replace their lines once and historical amounts are excluded from both compared amounts');
assert_diadoc_hub_review($totals($registryComparison,19770000,[...$registryAmounts,$registryAmounts[2]])===null,
    'Ambiguous register subtotals cannot support a financial warning');
$split=[['needsBreakdown'=>true]+$rateLine(263,2650000,2600000)];
assert_diadoc_hub_review($totals([$rateLine(263,2650000,null)],2650000,$split)===null,
    'A partially itemized register must not use a subtotal without the unassigned extras');
$freight=$rateLine(209,3756000,4931000);
$supplement=['key'=>'idle','supplement'=>'overweight','issue'=>'Нет суммы перевеса в рейсе']+$rateLine(209,1170000,null);
$rates=[209=>['values'=>['Y'=>'49310'],'carrierIdle'=>['carrierInn'=>$item['sellerInn'],'carrierId'=>4]]];
assert_diadoc_hub_review($totals([$freight,$supplement],4926000,rates:$rates)===['invoiceMinor'=>4926000,'systemMinor'=>4931000],
    'A known carrier trip total can cover freight plus the recognized supplement without filling its missing plan');
assert_diadoc_hub_review($totals([$supplement],1170000,rates:$rates)===null
    && $totals([$freight,['key'=>null]+$supplement],4926000,rates:$rates)===null
    && $totals([$freight,$supplement],4926000)===null,
    'An unknown or supplement-only charge and a missing trip total cannot produce a comparable amount');

$balanced=['lines'=>[$rateLine(1,100,100)],'total'=>100];
$unbalanced=['lines'=>[$rateLine(1,100,80)],'total'=>100];
$register=['source'=>'register','serviceInvoiceTotal'=>100,'services'=>[['amountMinor'=>100]],'registerTotalChecked'=>true];
assert_diadoc_hub_review(diadoc_invoice_hub_source_total($register)===100,'The registered total equals the service rows');
foreach ([['serviceInvoiceTotal'=>null],['serviceInvoiceTotal'=>101],['missing'=>1],
    ['registerTotalChecked'=>false],['services'=>[['amountMinor'=>null]]]] as $incomplete) {
    assert_diadoc_hub_review(diadoc_invoice_hub_source_total($incomplete+$register)===null,
        'An incomplete reading cannot provide the verified original amount');
}
foreach ([$balanced,$unbalanced] as $comparison) {
    foreach ([[100,false,true,false],[100,false,null,false],[100,true,false,false],[100,true,true,true],
        [100,true,null,true],[null,true,null,false],[101,true,true,false]] as [$sourceTotal,$amounts,$currency,$duplicate]) {
        assert_diadoc_hub_review(diadoc_invoice_hub_totals_differ($comparison,[],$item['sellerInn'],false,
            $sourceTotal,$amounts,$currency,$duplicate)===null,'Unverified or conflicting sources cannot assign a financial color');
    }
}
foreach ([true,null] as $currency) {
    assert_diadoc_hub_review(diadoc_invoice_hub_totals_differ($balanced,[],$item['sellerInn'],false,100,true,$currency,false)===false
        && diadoc_invoice_hub_totals_differ($unbalanced,[],$item['sellerInn'],false,100,true,$currency,false)===true,
        'Confirmed amounts remain comparable without a cached currency marker');
}

$present=static function(array $services,?bool $totals=null,array $extra=[]) use ($registry): array {
    $evidence=['services'=>$services]+$extra+$registry;
    $summary=diadoc_invoice_trip_hub_services($evidence);
    $review=diadoc_invoice_hub_trip_evidence($evidence);
    return diadoc_invoice_hub_trip_check($review,$summary['tripCount'],
        $summary['serviceCount']>$summary['identifiedServiceCount'],$totals);
};
$known=array_replace($registryLines[1],['label'=>'Ставка за рейс','source'=>'invoice','fields'=>['Y','CW','CX']]);
$unknown=array_replace($known,['label'=>'Переадресация','fields'=>[]]);
$idle=array_replace($known,['label'=>'Простой','fields'=>['DL','DM']]);
$displayCases=[
    [[$known],false,'Рейсов 1','matched'],
    [[$known],true,'Рейсов 1','different'],
    [[$idle],null,'Рейсов 1','review'],
    [[$registryLines[0]],null,'Старый период','review'],
    [$registryLines,true,'Рейсов 2','matched'],
    [[$known,$unknown],null,'НЕТ УСЛУГИ','different'],
    [[],null,'Рейсы не найдены','review'],
];
foreach ([
    'date_missing'=>'Нет даты рейса','date_review'=>'Даты расходятся','container_missing'=>'Нет номера контейнера',
    'not_found'=>'Рейс не найден · '.($known['container']),'ambiguous'=>'Найдено несколько рейсов',
    'carrier_mismatch'=>'ИНН перевозчика не совпадает','carrier_unverified'=>'НЕИЗВЕСТНЫЙ ИНН',
] as $state=>$label) {
    $unlinked=array_replace($known,['tripResult'=>['state'=>$state]]);
    $displayCases[]=[[$known,$unknown,$unlinked],true,$label,'review'];
}
foreach ($displayCases as [$services,$difference,$label,$color]) {
    $check=$present($services,$difference);
    assert_diadoc_hub_review($check['label']===$label && $check['color']===$color,'Hub trip column: '.$label.' / '.$color);
}
$laterUnlinked=array_replace($known,['tripResult'=>['state'=>'ambiguous']]);
$earlierUnlinked=array_replace($known,['tripResult'=>['state'=>'not_found']]);
assert_diadoc_hub_review($present([$earlierUnlinked,$laterUnlinked])['label']==='Рейс не найден · '.$known['container'],
    'The first precise reason has priority');
assert_diadoc_hub_review($present([],null,['pairs'=>[['container'=>$known['container']]],
    'pairResults'=>[['state'=>'not_found']]])['label']==='Рейс не найден · '.$known['container'],
    'The separately extracted register pair retains its original container');

echo "Diadoc hub trip labels and totals passed.\n";
