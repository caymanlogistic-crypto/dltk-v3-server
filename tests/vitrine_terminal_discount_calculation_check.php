<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';

function terminal_discount_check(mixed $actual,mixed $expected,string $scenario): void {
    if ($actual!==$expected) throw new RuntimeException($scenario);
}

$makeRate=static fn(string $mode,string $condition): array=>[
    'section'=>'Терминалы','service'=>'Терминальная обработка по приему груженого контейнерного поезда в режиме '.$mode,
    'condition'=>$condition,'unit'=>'₽','mode'=>'Общий','rates'=>[20=>30000.0,40=>40000.0],
    'from'=>'2026-11-01','rateKey'=>$mode.'-'.$condition,
];
$transit=$makeRate('ВТТ','Основная ставка');
$customs=$makeRate('ГТД','Основная ставка');
$parallel=$makeRate('ВТТ','Отдельное условие');
$transitKey=workspace_terminal_tariff_discount_key($transit,'Общий',40);
$customsKey=workspace_terminal_tariff_discount_key($customs,'Общий',40);
$parallelKey=workspace_terminal_tariff_discount_key($parallel,'Общий',40);
$history=[42=>[
    $transitKey=>['2026-12-03'=>500,'2026-12-05'=>10000,'2026-12-06'=>null],
    $customsKey=>['2026-12-03'=>1000],
    $parallelKey=>['2026-12-03'=>500],
]];
$forDate=static fn(string $date): Closure=>static fn(array $row): ?array=>
    workspace_terminal_tariff_discount_quote($row,42,40,$history,$date);
$quotes=static fn(string $date,string $mode): array=>
    workspace_trip_charge_options([$transit,$customs],'BK',40,$mode,$forDate($date))['prices'];

terminal_discount_check($quotes('2026-12-02','ВТТ')[0]['minor'],4000000,'Before discount: full price');
$discounted=$quotes('2026-12-03','ВТТ')[0];
terminal_discount_check($discounted['minor'],3800000,'5 percent only affects the terminal');
terminal_discount_check($discounted['discount']['baseMinor'],4000000,'Retain full price for the customer');
terminal_discount_check($quotes('2026-12-03','ГТД')[0]['minor'],3600000,'Only match rules for the selected mode');
terminal_discount_check($quotes('2026-12-05','ВТТ')[0]['minor'],0,'100 percent is a genuine zero rate');
terminal_discount_check($quotes('2026-12-06','ВТТ')[0]['minor'],4000000,'Removal returns the price list rate');
terminal_discount_check(workspace_terminal_tariff_discount_quote($transit,42,20,$history,'2026-12-03'),null,
    'The discount applies only to its container size');
$duplicates=workspace_trip_charge_options([$transit,$parallel],'BK',40,'ВТТ',$forDate('2026-12-03'))['prices'];
terminal_discount_check(count($duplicates),2,'Identical discounted prices do not mix distinct rate origins');

$tariffs=workspace_trip_quick_tariff_services([$transit,$customs],['BK'=>true],40,'ВТТ',$forDate('2026-12-03'));
$preview=$tariffs[$transit['rateKey']];
terminal_discount_check([$preview['value'],$preview['discountedValue']],['40 000','38 000'],
    'Read-only tariffs keep base and discounted rates separate');
$processing=['train'=>['base'=>'38 000','factor'=>'1','from'=>$discounted['from'],'discount'=>$discounted['discount']]];
terminal_discount_check(workspace_trip_services_amounts($processing)['BK'],'38 000','Terminal total uses the discounted charge once');
terminal_discount_check(workspace_trip_services_client_amount(['BK'=>'38 000'],['segments'=>[]],[],$processing,230000),
    '42 300','The client pays the full rate plus their commission');
$fullyDiscounted=$quotes('2026-12-05','ВТТ')[0];
$processing['train']['base']='0';
$processing['train']['discount']=$fullyDiscounted['discount'];
terminal_discount_check(workspace_trip_services_client_amount(['BK'=>'0'],['segments'=>[]],[],$processing,230000),
    '42 300','A fully discounted terminal charge does not zero the client amount');
$repriced=workspace_trip_services_repriced($processing,['train'=>$quotes('2026-12-06','ВТТ')[0]]);
terminal_discount_check([$repriced['train']['base'],isset($repriced['train']['discount'])],['40 000',false],
    'Repricing after removal also clears discount provenance');
$manual=['train'=>['base'=>'38 000','factor'=>'1','from'=>null,'modified'=>['base'=>true]]];
terminal_discount_check(workspace_trip_services_repriced($manual,['train'=>$fullyDiscounted]),$manual,
    'Manual charges remain untouched by the discount');
terminal_discount_check(workspace_trip_services_client_amount(['BK'=>'38 000'],['segments'=>[]],[],$manual,230000),
    '40 300','Manual amounts are treated exactly as entered');

echo "Terminal discount calculation checks passed.\n";
