<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';

function storage_check(mixed $actual,mixed $expected,string $case): void {
    if ($actual!==$expected) {
        throw new RuntimeException($case.': expected '.json_encode($expected).', got '.json_encode($actual));
    }
}

function storage_rows(string $stage,int $free,array $intervals,string $mode='Общий'): array {
    $rows=[[
        'section'=>'Терминалы','mode'=>$mode,'rawRates'=>[40=>$free],
        'storage'=>['stage'=>$stage,'kind'=>'free_days'],
    ]];
    foreach ($intervals as [$first,$last,$value]) {
        $rows[]=[
            'section'=>'Терминалы','mode'=>$mode,'rawRates'=>[40=>$value],
            'storage'=>['stage'=>$stage,'kind'=>'daily_rate','dayFrom'=>$first,'dayTo'=>$last],
        ];
    }
    return $rows;
}

$before='before_clearance';
$after='after_clearance';
$first='2026-11-01';
$next='2026-11-05';
$prior=[
    ...storage_rows($before,2,[[3,4,100.25],[5,null,200]],'ВТТ'),
    ...storage_rows($after,2,[[3,null,300]],'ВТТ'),
    ...storage_rows($after,1,[[2,null,999]],'ГТД'),
];
$new=[
    ...storage_rows($before,1,[[2,3,400],[4,4,500.5],[5,null,600]],'ВТТ'),
    ...storage_rows($after,1,[[2,null,700]],'ВТТ'),
    ...storage_rows($after,1,[[2,null,999]],'ГТД'),
];
$irrelevant=storage_rows($before,0,[[1,null,1]],'ВТТ');
foreach ($irrelevant as $row) $new[]=array_replace($row,['section'=>'ОПАСКА']);
$rowsAt=static fn(string $date): array=>$date<$next ? $prior : $new;
$result=workspace_terminal_storage_calculate('2026-11-02','2026-11-06','2026-11-09',40,[$next,$first],$rowsAt,'ВТТ');
storage_check($result['total'],260075,'Tariff change while in storage');
storage_check(array_map(static fn(array $part): array=>[
    $part['stage'],$part['from'],$part['firstDay'],$part['lastDay'],$part['rate'],$part['edition'],
],$result['segments']),[
    [$before,'2026-11-02',1,2,0,$first],
    [$before,'2026-11-04',3,3,10025,$first],
    [$before,'2026-11-05',4,4,50050,$next],
    [$before,'2026-11-06',5,5,60000,$next],
    [$after,'2026-11-07',1,1,0,$next],
    [$after,'2026-11-08',2,3,70000,$next],
],'Rates, phase ordinals and edition days');

$result=workspace_terminal_storage_calculate('2026-11-04','2026-11-04','2026-11-06',40,[$first,$next],$rowsAt,'ВТТ');
storage_check($result['total'],70000,'Same-day release starts terminal storage on the following day');
storage_check(array_column($result['segments'],'firstDay'),[1,2],'New edition applies from the first storage day');
$ticketRows=static fn()=>[
    ...storage_rows($before,2,[[3,null,3782]]),
    ...storage_rows($after,2,[[3,null,3782]]),
];
$lyubertsy=workspace_terminal_storage_calculate('2026-12-09','2026-12-09','2026-12-11',40,[$first],$ticketRows);
storage_check(array_map(static fn(array $part): array=>[$part['stage'],$part['from'],$part['through'],
    $part['days'],$part['amount']],$lyubertsy['segments']),
    [[$after,'2026-12-10','2026-12-11',2,0]],'Ticket 104: two free days after a same-day release');
$orekhovo=workspace_terminal_storage_calculate('2026-12-09','2026-12-09','2026-12-11',40,[$first],$ticketRows,
    includeReleaseOnSameDay:true);
storage_check(array_column($orekhovo['segments'],'from'),['2026-12-09','2026-12-11'],
    'Orekhovo-Zuyevo retains same-day start');
storage_check($orekhovo['total'],378200,'Orekhovo-Zuyevo retains the paid third day');
$separate=workspace_terminal_storage_calculate('2026-12-09','2026-12-10','2026-12-12',40,[$first],$ticketRows,
    includeReleaseOnSameDay:true);
storage_check(array_map(static fn(array $part): array=>[$part['stage'],$part['from'],$part['through']],$separate['segments']),
    [[$before,'2026-12-09','2026-12-10'],[$after,'2026-12-11','2026-12-12']],
    'Separate closing and release dates never count release in both periods');
$sameDayDeparture=workspace_terminal_storage_calculate('2026-12-09','2026-12-09','2026-12-09',40,[$first],
    static fn()=>throw new RuntimeException('Unexpected tariff lookup'));
storage_check($sameDayDeparture,['total'=>0,'segments'=>[]],'A trip departing on its release day has no storage');
$catalog=['names'=>['орехово-зуево (д)'=>104,'орехово-зуево'=>105,'тлц люберцы (д)'=>106],
    'ids'=>[104=>104,105=>104,106=>106]];
storage_check(workspace_trip_storage_tariff_terminal([],['E'=>['catalogId'=>12,'id'=>105]],12,$catalog),104,
    'A linked unsuffixed catalog entry uses the tariff owner');
storage_check(workspace_trip_storage_includes_release_day($catalog,104),true,'The linked terminal family keeps its exception');
storage_check(workspace_trip_storage_includes_release_day($catalog,106),false,'The exception stays within the terminal family');
$sameEdition=static fn()=>storage_rows('after_clearance',2,[[3,3,300],[4,null,450]]);
$terminal=workspace_terminal_storage_calculate('2026-11-04','2026-11-04','2026-11-07',40,[$first],$sameEdition);
$customer=workspace_terminal_storage_calculate('2026-11-04','2026-11-04','2026-11-07',40,[$first],$sameEdition,clientFreeDays:0);
storage_check([$terminal['total'],$customer['total'],array_sum(array_column($customer['segments'],'days'))],
    [30000,90000,3],'Three actual days, one day payable, three days billable');
$storageQuote=['terminal'=>$terminal,'client'=>$customer,'editable'=>['terminal'=>true,'client'=>true]];
$amended=workspace_trip_storage_override_changes([
    'terminal:BE'=>[['days'=>2,'base'=>'500','from'=>$first]],
    'client:BE'=>[['days'=>4,'base'=>'300','from'=>$first]],
],[],$storageQuote);
storage_check($amended,[
    'client:BE'=>[['days'=>4,'rate'=>30000,'from'=>$first,'modified'=>['days'=>true]]],
    'terminal:BE'=>[['days'=>2,'rate'=>50000,'from'=>null,'modified'=>['days'=>true,'rate'=>true]]],
],'Preserve confirmed tariff dates and omit provenance on a manually changed rate');
storage_check(workspace_trip_storage_override_changes([
    'terminal:BE'=>[['days'=>1,'base'=>'300','from'=>$first]],
],[],$storageQuote),[],'Returning the draft to the tariff leaves storage automatic');
storage_check(workspace_trip_storage_adjusted_total($terminal,$amended),[100000,['BC'=>'0','BE'=>'2']],
    'Grid costs use terminal amendments and never include client charges');
storage_check(workspace_trip_services_client_amount(['BG'=>'125','CJ'=>'20,50'],$customer,$amended),
    '1 345,50','Client total uses customer storage and the same service amounts');
storage_check(workspace_trip_services_client_amount([],null,$amended),'—','Unavailable client amounts are shown as a dash');
storage_check(workspace_trip_storage_client_free_days(['F'=>'0']),0,'A zero-day client allowance remains valid');
$termsTariff=static fn()=>[
    ...storage_rows($before,2,[[3,null,100]]),...storage_rows($after,2,[[3,null,300]]),
];
$termsStorage=static fn(?int $svh,?int $terminal)=>workspace_terminal_storage_calculate(
    '2026-11-02','2026-11-05','2026-11-08',40,[$first],$termsTariff,clientFreeDays:$terminal,clientSvhFreeDays:$svh
);
storage_check(array_column([$termsStorage(null,null),$termsStorage(0,2),$termsStorage(1,0)],'total'),
    [50000,70000,120000],'SVH and post-release days use independent allowances');
storage_check(workspace_client_validate_requisites(['G'=>'00','H'=>'1000.25']),['G'=>'0','H'=>'1 000,25'],
    'Store an explicit zero for SVH and normalize commission in rubles');
$clientTerms=['H'=>'1 000'];
$processing=['train'=>['factor'=>'2']];
$manualCommission=workspace_trip_service_commission_changes(['train'=>'1 500'],[],$processing,$clientTerms,true);
storage_check($manualCommission,['train'=>150000],'Store the absolute commission as integer kopecks');
storage_check(workspace_trip_services_client_amount(['BK'=>'200'],$termsStorage(0,2),[],$processing,100000,[]),
    '2 900','Client pays the service commission per unit');
storage_check(workspace_trip_services_client_amount(['BK'=>'200'],$termsStorage(0,2),[],$processing,100000,$manualCommission),
    '2 400','Client total uses the overridden commission once');
storage_check(workspace_trip_service_commission_changes(['train'=>''],$manualCommission,$processing,$clientTerms,true),
    [],'Clearing commission restores the automatic amount');
storage_check(workspace_trip_service_commission_changes([],$manualCommission,['train'=>['factor'=>'0']],null,false),
    [],'Removing processing clears its saved commission');
$discountedProcessing=['train'=>['base'=>'41000','factor'=>'1','discount'=>['baseMinor'=>5125000]]];
$clientPrice=workspace_trip_service_client_price_changes(['train'=>'53 500,50'],[],$discountedProcessing,true);
storage_check($clientPrice,['train'=>5350050],'Store a fixed client processing price as integer kopecks');
$priceItems=workspace_trip_services_client_items(
    ['BK'=>'41 000','CN'=>'900'],$termsStorage(0,2),[],$discountedProcessing,100000,['train'=>225000],$clientPrice);
storage_check([$priceItems['BK'],$priceItems['CN']],[5350050,90000],
    'Fixed client processing price replaces the discounted charge and does not change other items');
$discountedProcessing['train']['base']='39000';
$priceItems=workspace_trip_services_client_items(
    ['BK'=>'39 000'],$termsStorage(0,2),[],$discountedProcessing,100000,[],$clientPrice);
storage_check($priceItems['BK'],5350050,'Changed terminal cost does not change the fixed client price');
storage_check(workspace_trip_service_client_price_changes(['train'=>''],$clientPrice,$discountedProcessing,true),[],
    'Clearing the fixed client price restores automatic calculation');
storage_check(workspace_trip_service_client_price_changes([],$clientPrice,['train'=>['factor'=>'0']],true),[],
    'Removing processing clears its saved client price');
$pendingServices=[
    'train'=>['base'=>'21 106','factor'=>'1'],
    'train:secondary'=>['base'=>'200','factor'=>'2'],
    'wagon'=>['base'=>'100','factor'=>'0'],
    'inspection-100'=>['base'=>'100','factor'=>'1'],
];
$agreed=['train'=>2450000,'train:secondary'=>90000,'wagon'=>10000,'inspection-100'=>20000,'train:removed'=>30000];
storage_check(workspace_trip_services_agreed_processing_amount($pendingServices,$agreed),2540000,
    'Pending BL sums active agreed processing prices without using other fees or multiplying agreed amounts');
storage_check(workspace_trip_services_agreed_processing_amount($pendingServices,['train'=>0]),0,
    'An agreed zero is a visible pending processing price');
storage_check(workspace_trip_services_agreed_processing_amount($pendingServices,[]),null,
    'Legacy processing without an agreed price has no pending amount');
storage_check(workspace_trip_services_agreed_processing_amount($pendingServices,['wagon'=>10000]),null,
    'An inactive processing price does not appear in pending BL');
storage_check(workspace_trip_services_client_amount(['BK'=>'21 106'],null,[],
    ['train'=>$pendingServices['train']],0,[],['train'=>2450000]),'—',
    'An agreed price never enters the full client total without calculated storage');

$inspection=['inspection-100'=>['factor'=>'1']];
workspace_trip_service_validate_variants([], $processing+$inspection);
workspace_trip_service_validate_variants([], $processing+['train:2'=>['factor'=>'1']]);
foreach ([
    $processing+['wagon'=>['factor'=>'1']],
    $inspection+['inspection-10-50'=>['factor'=>'1']],
] as $conflict) {
    workspace_trip_service_validate_variants($conflict,$conflict);
    try {
        workspace_trip_service_validate_variants([],$conflict);
        throw new RuntimeException('Expected conflicting service variants to be rejected.');
    } catch (ApiError $error) {
        storage_check($error->publicCode,'conflicting_terminal_services','Reject new conflicts and preserve existing ones');
    }
}
$reset=workspace_trip_storage_override_changes(['terminal:BE'=>null],$amended,$storageQuote);
storage_check(array_keys($reset),['client:BE'],'Restoring the terminal rate preserves the client entry');
storage_check(workspace_trip_storage_adjusted_total($terminal,$reset),[30000,['BC'=>'0','BE'=>'1']],
    'Restored terminal storage takes the current tariff');
foreach ([
    ['terminal:BE'=>[['days'=>1.5,'base'=>'1']]],
    ['terminal:BE'=>[['days'=>1,'base'=>'0']]],
    ['terminal:BE'=>[['days'=>36600,'base'=>'999999999999']]],
    ['terminal:BF'=>null],
] as $invalid) {
    try {
        workspace_trip_storage_override_changes($invalid,[],$storageQuote);
        throw new RuntimeException('Expected invalid storage charge.');
    } catch (ApiError $error) {
        storage_check($error->publicCode,'invalid_storage_charge','Reject invalid storage adjustments');
    }
}
try {
    workspace_trip_storage_override_changes(['client:BE'=>null],$amended,['editable'=>['terminal'=>true]]);
    throw new RuntimeException('Expected client storage to be protected.');
} catch (ApiError $error) {
    storage_check($error->publicCode,'forbidden','Terminal access does not allow a client amendment');
}
$customer=workspace_terminal_storage_calculate('2026-11-04','2026-11-04','2026-11-08',40,[$first],$sameEdition,clientFreeDays:3);
storage_check($customer['total'],45000,'A longer client allowance keeps the ordinal of the fourth day');
$customer=workspace_terminal_storage_calculate('2026-11-03','2026-11-03','2026-11-06',40,[$first,$next],$rowsAt,'ВТТ',0);
storage_check($customer['total'],170000,'During an edition change use the first paid rate of each day’s edition');
storage_check(workspace_client_validate_requisites(['F'=>'00']),['F'=>'0'],'An explicit free-day count of zero is retained');
storage_check(workspace_client_validate_requisites(['F'=>'']),['F'=>''],'Unset customer terms stay unset');
foreach (['-1','1.5','два'] as $input) {
    try {
        workspace_client_validate_requisites(['F'=>$input]);
        throw new RuntimeException('Expected a whole nonnegative free-day count.');
    } catch (ApiError $error) {
        storage_check($error->publicCode,'invalid_free_days','Reject invalid customer storage allowance');
    }
}
$result=workspace_terminal_storage_calculate('2026-11-04','2026-11-04','2026-11-06',40,[$first,$next],$rowsAt,'ГТД');
storage_check($result['total'],99900,'Apply the chosen mode instead of the other tariff block');
$defaultMode=workspace_trip_tariff_mode('');
$result=workspace_terminal_storage_calculate('2026-11-04','2026-11-04','2026-11-06',40,[$first,$next],$rowsAt,$defaultMode);
storage_check($result['total'],70000,'Blank trip mode applies VTT');
storage_check(workspace_trip_tariff_mode('гтд'),'ГТД','Explicit mode overrides trip default');
storage_check(workspace_trip_tariff_mode('ПНС'),'','An unknown value is not a blank trip mode');
storage_check(workspace_trip_storage_mode(''),'','Mode validation still permits a blank cell');
foreach ([''=>'storage_mode','ГТД'=>'storage_norm'] as $mode=>$expected) {
    try {
        workspace_terminal_storage_calculate('2026-11-02','2026-11-06','2026-11-09',40,[$first,$next],$rowsAt,$mode);
        throw new RuntimeException('Expected mode error');
    } catch (ApiError $error) {
        storage_check($error->publicCode,$expected,'Require a choice and never use the other block as fallback');
    }
}

$commonRows=storage_rows($before,2,[[3,null,55]]);
try {
    workspace_terminal_storage_calculate('2026-10-30','2026-11-02','2026-11-03',40,[$first],
        static fn()=>throw new RuntimeException('Do not look up storage rates before the first edition'));
    throw new RuntimeException('Expected error for storage before the first edition');
} catch (ApiError $error) {
    storage_check($error->publicCode,'storage_tariff_date','Distinguish a missing edition from a missing free period');
    storage_check($error->publicMessage,
        'Нет действующих тарифов на 30.10.2026. Первая редакция тарифов действует с 01.11.2026.',
        'Show the uncovered date and when the first edition starts');
}
$result=workspace_terminal_storage_calculate('2026-11-02','2026-11-04','2026-11-04',40,[$first],static fn()=>$commonRows);
storage_check($result['total'],5500,'Departure on release day and common rate');
$result=workspace_terminal_storage_calculate('2026-11-02','2026-11-04',null,40,[$first],static fn()=>$commonRows);
storage_check($result['total'],5500,'Charge storage before release while departure is blank');
storage_check(array_column($result['segments'],'stage'),[$before,$before],'No post-release charges without departure');
$result=workspace_terminal_storage_calculate('2026-11-04','2026-11-04',null,40,[$first],static fn()=>[]);
storage_check($result['segments'],[],'No SVH days when closing and release share a date');

foreach ([
    ['2026-09-31','2026-11-05','2026-11-07',40,'storage_date'],
    ['2026-11-06','2026-11-07','2026-11-05',40,'storage_date_order'],
    ['2026-11-02','2026-11-02','2026-11-03',45,'storage_norm'],
    ['2026-11-02','2026-11-04','2026-11-05',40,'storage_norm'],
] as [$closed,$released,$departed,$size,$expected]) {
    try {
        workspace_terminal_storage_calculate($closed,$released,$departed,$size,[$first],static fn()=>$commonRows);
        throw new RuntimeException('Expected error '.$expected);
    } catch (ApiError $error) {
        storage_check($error->publicCode,$expected,'Validation');
    }
}

foreach ([[[4,null,55]],[[3,4,55],[4,null,50]]] as $intervals) {
    try {
        workspace_terminal_storage_calculate('2026-11-01','2026-11-04','2026-11-04',40,[$first],
            static fn()=>storage_rows($before,2,$intervals));
        throw new RuntimeException('Expected error for missing or overlapping rate');
    } catch (ApiError $error) {
        storage_check($error->publicCode,'storage_rate','Missing or overlapping rate');
    }
}
storage_check(workspace_trip_storage_date(46328),'2026-11-02','Imported Excel date');
storage_check(workspace_trip_storage_date('02.11.26'),'2026-11-02','Grid date');
storage_check(workspace_trip_storage_date('31.09.26'),null,'Invalid date');
storage_check(workspace_trip_storage_date('02.11 — 04.11.26'),null,'Date ranges cannot be used for storage');

$directArrival=['AZ'=>'ГТД','BA'=>'','BB'=>'09.12.26','BD'=>'12.12.26'];
[$directClosed,$directReleased,$directMode]=workspace_trip_storage_window_dates($directArrival);
storage_check([$directClosed,$directReleased,$directMode],['2026-12-09','2026-12-09',true],
    'Direct GTD starts its only storage period on arrival');
storage_check(workspace_trip_storage_window_dates(array_replace($directArrival,['BA'=>'08.12.26'])),
    ['2026-12-08','2026-12-09',false],'GTD with a real closing date keeps the ordinary periods');
storage_check(workspace_trip_storage_window_dates(array_replace($directArrival,['BA'=>'invalid'])),
    [null,'2026-12-09',false],'An invalid closing date does not count as blank');
foreach (['ВТТ',''] as $tripMode) {
    storage_check(workspace_trip_storage_window_dates(array_replace($directArrival,['AZ'=>$tripMode])),
        [null,'2026-12-09',false],'VTT with a blank closing date still needs closing');
}
$directCharge=workspace_terminal_storage_calculate($directClosed,$directReleased,'2026-12-12',40,[$first],
    static fn()=>storage_rows($after,3,[[4,null,3700]],'ГТД'),'ГТД',includeReleaseOnSameDay:$directMode);
storage_check(array_map(static fn(array $segment): array=>[$segment['stage'],$segment['from'],$segment['amount']],
    $directCharge['segments']),[[$after,'2026-12-09',0],[$after,'2026-12-12',370000]],
    'Use the actual GTD tariff and include arrival in its free interval');
$visibleStorageFields=[];
foreach (['AZ','BA','BB','BC','BD','BE'] as $letter) $visibleStorageFields[$letter]=['letter'=>$letter];
$storageDateAccess=['BA'=>true,'BB'=>true,'BD'=>true];
storage_check(workspace_trip_services_days(['values'=>$directArrival],[],$storageDateAccess,$visibleStorageFields),
    ['BC'=>'0','BE'=>'4'],'Service pop-up shows the same actual days as the GTD storage calculation');
foreach (['12 345','0'] as $savedAmount) {
    $savedStorage=$directArrival+['BF'=>$savedAmount];
    $savedResult=['value'=>$savedAmount,'storedTerminalAmount'=>workspace_trip_amount_minor($savedAmount),
        'label'=>'Сумма хранения из исходной таблицы. Разбивка по дням недоступна.'];
    storage_check(workspace_trip_storage_result($savedStorage,[],12,true,true),
        $savedResult,'Preserve a saved direct GTD amount in the grid and expose it separately from calculated storage');
    storage_check(workspace_trip_storage_result($directArrival+['BF'=>'8 000'],[],12,true,true,storedStorageAmount:$savedAmount),
        $savedResult,'Prefer the saved amount to a projected amount in the dialog');
    storage_check(workspace_trip_services_days(['values'=>$savedStorage,'tripStoredStorageAmount'=>$savedAmount],
        [],$storageDateAccess,$visibleStorageFields),['BC'=>'','BE'=>''],'Historical GTD amount does not show estimated actual days');
}
unset($visibleStorageFields['AZ']);
storage_check(workspace_trip_services_days(['values'=>$directArrival],[],$storageDateAccess,$visibleStorageFields),
    ['BC'=>'','BE'=>''],'A hidden customs mode does not affect the service pop-up dates');
$svhColumns=workspace_trip_calculation_columns(12,[...WORKSPACE_TRIP_SVH_INPUTS,'BC','BE','BF']);
storage_check($svhColumns['BC']['field'],implode(' ',WORKSPACE_TRIP_SVH_INPUTS),'SVH is available without access to departure');
storage_check($svhColumns['BE']['field'],'','Terminal days require access to departure');
storage_check($svhColumns['BF']['field'],'','Total storage requires access to departure');
$inputs=['BF'=>'6 200','BG'=>'4 400','BM'=>'2','BN'=>'1 500','BP'=>'3','BQ'=>'2 500','BS'=>'500','BT'=>'30 000'];
$totals=['BL'=>'10 600','BO'=>'3 000','BR'=>'7 500','BU'=>'41 000','BV'=>'51 600'];
$columns=workspace_trip_calculation_columns(12,array_keys($inputs+$totals+WORKSPACE_TRIP_CALC_INPUTS));
workspace_trip_apply_totals($inputs,$columns);
storage_check(array_intersect_key($inputs,$totals),$totals,'Avtovyvoz subtotals and total');
storage_check(workspace_trip_calc_input('1000.5'),'1 000,50','Trip amount formatting');
$charge=static fn(string $service,float $amount,string $mode='Общий',string $condition=''): array=>[
    'section'=>'Терминалы','service'=>$service,'mode'=>$mode,'condition'=>$condition,'rates'=>[40=>$amount],'from'=>$first,
];
$charges=[
    $charge('Крановые операции на терминале, крановые КФК',3721),
    $charge('Крановая операция при перемещении контейнера в другой сток',2989),
    $charge('Стоимость услуг документального сопровождения, за 1 ДТ.',4819),
    $charge('Прибытие нескольких товарных партий в 1 транспортном средстве',5124),
    $charge('Организация досмотра, крановые операции и ПРР',28792,'Общий','осмотр и вытарка от 10% до 50%'),
    $charge('Организация досмотра, крановые операции и ПРР',65270,'Общий','осмотр и вытарка 100%'),
    $charge('Терминальная обработка по приему груженого контейнера в составе контейнерного поезда (в режиме ВТТ)',43554),
    $charge('Терминальная обработка на станции по приему груженого контейнера в составе контейнерного поезда (в режиме ГТД)',18300),
];
foreach (['BG'=>'3 721','BH'=>'4 819','BI'=>'5 124'] as $field=>$amount) {
    $rates=workspace_trip_charge_options($charges,$field,40,'ВТТ')['prices'];
    storage_check(array_column($rates,'amount'),[$amount],'Select the correct service for '.$field);
    storage_check($rates[0]['minor'],workspace_trip_amount_minor($amount),'Expose the exact cents for '.$field);
    storage_check($rates[0]['from'],$first,'Carry the effective date of the chosen tariff');
}
$inspection=workspace_trip_charge_options($charges,'BJ',40,'ВТТ')['prices'];
storage_check(array_column($inspection,'amount','option'),[
    'inspection-10-50'=>'28 792','inspection-100'=>'65 270',
],'Keep distinct inspection variants');
foreach (['ВТТ'=>'43 554','ГТД'=>'18 300'] as $mode=>$amount) {
    $rates=workspace_trip_charge_options($charges,'BK',40,$mode)['prices'];
    storage_check(array_column($rates,'amount','option'),['train'=>$amount],'Match TO to the selected customs mode');
}
storage_check(workspace_trip_charge_options($charges,'BG',45,'ВТТ')['prices'],[],
    'A missing size does not fall back to another price');
$previousQuery=$_GET;
$_GET=['tripView'=>'terminal-expenses'];
$tripColumns=array_map(static fn(string $letter): array=>['letter'=>$letter],['A','B','E','F','J','BB','BG']);
$expenses=workspace_trip_view_layout(['slug'=>'vyvoz','columns'=>$tripColumns,'defaultHiddenColumns'=>['AN']],'terminal-expenses');
storage_check(array_column($expenses['columns'],'letter'),['B','E','F','BB','BG','A','J'],
    'The expense view keeps its priority and includes other columns');
storage_check($expenses['defaultHiddenColumns'],['A','J'],'Other columns start hidden in the expense view');
$operationFields=['CO','CP','CQ','CR','CS','BG','CJ','CK','BH','CL','CM','BI','CN'];
$operationGrid=workspace_trip_view_layout(['slug'=>'vyvoz','columns'=>array_map(
    static fn(string $letter): array=>['letter'=>$letter],
    ['B','BF','BG','BH','BI','BJ','BK','BL','CJ','CK','CL','CM','CN','CO','CP','CQ','CR','CS','CT',
])],'terminal-expenses');
storage_check(array_column($operationGrid['columns'],'letter'),
    ['B','BF','BJ','CT','BL',...$operationFields,'BK'],'The expense subtotals precede the terminal total and operation details');
$savedOrder=['settings'=>['order'=>['B','BL','BF','BG','BJ','CP','BK','BH'],'hidden'=>['CP'],'widths'=>['BG'=>86]]];
$ordered=workspace_upgrade_grid_order($operationGrid,$savedOrder);
storage_check($ordered,['settings'=>['order'=>['B','BJ','CT','BL','BF',...$operationFields,'BK'],
    'hidden'=>['CP'],'widths'=>['BG'=>86]],'columnOrderVersion'=>2],
    'Upgrade old operation columns as a block while keeping unrelated layout choices');
$v1Order=['settings'=>['order'=>['B','BL','BK','CP','CO','BJ','CT'],'hidden'=>['BJ','CO']],
    'columnOrderVersion'=>1];
$v2Order=workspace_upgrade_grid_order($operationGrid,$v1Order);
storage_check($v2Order['settings'],['order'=>['B','BJ','CT','BL','BK','CP','CO'],'hidden'=>['CO']],
    'Add the subtotals without moving operation details in a current saved layout');
$ordered['settings']['order']=['B','CP','CO','BL'];
storage_check(workspace_upgrade_grid_order($operationGrid,$ordered),$ordered,
    'An order saved after the upgrade remains editable');
$legacyLayout=['settings'=>['order'=>['F','B','E','BB','BG'],'hidden'=>['E'],'widths'=>['F'=>78]],'version'=>5];
$expanded=workspace_upgrade_grid_preferences($expenses,$legacyLayout);
storage_check($expanded['settings'],['order'=>['F','B','E','BB','BG'],'hidden'=>['E','A','J'],'widths'=>['F'=>78]],
    'Expand an existing hidden list without losing custom order or width');
$currentLayout=['settings'=>['hidden'=>[]],'columnVisibilityVersion'=>1];
storage_check(workspace_upgrade_grid_preferences($expenses,$currentLayout),$currentLayout,
    'An explicitly visible set of all columns survives another read');
storage_check(workspace_upgrade_grid_preferences($expenses,['settings'=>['widths'=>['F'=>78]]]),
    ['settings'=>['widths'=>['F'=>78]]],'An omitted visibility override continues to inherit defaults');
$legacyPersonal=['settings'=>['order'=>['B','E','F','BB','BG'],'hidden'=>[],'widths'=>['F'=>78]]];
storage_check(workspace_upgrade_grid_preferences($expenses,$legacyPersonal,true),
    ['settings'=>['widths'=>['F'=>78]]],'An old personal baseline continues to inherit the system view');
storage_check(workspace_upgrade_grid_preferences($expenses,['settings'=>['hidden'=>[],'_layoutOverrides'=>true]],true),
    ['settings'=>['hidden'=>['A','J'],'_layoutOverrides'=>true]],'Preserve explicitly shown expense columns');
storage_check(workspace_merge_legacy_column_list(['E','F','B'],['B','J','E','F','A'],['A','J']),
    ['E','J','F','B','A'],'An old reorder keeps newly available columns in place');
storage_check(workspace_merge_legacy_column_list([],['B','J'],['A','J']),['J'],
    'An old unpin action keeps newly available columns pinned');
$legacyServices=workspace_trip_services_legacy(['BG'=>'3 721','BJ'=>'50 000','BK'=>'41 000'],
    ['BJ'=>'inspection-100']);
storage_check(array_keys($legacyServices),['crane','inspection-100','manual-BK'],
    'Previous amounts are preserved as separate manual entries');
storage_check(workspace_trip_service_minor(372100,'1,5'),558150,'Support fractional quantities');
storage_check(workspace_trip_service_minor(-1,'0,5'),-1,'Round half a kopek away from zero');
storage_check(workspace_trip_service_minor(100,'0'),null,'Reject a zero multiplier');
storage_check(workspace_trip_service_minor(WORKSPACE_TRIP_SERVICE_AMOUNT_LIMIT,'2'),null,'Reject overflow');
$unit=static fn(string $base,string $factor='1'): array=>['base'=>$base,'factor'=>$factor,'from'=>null];
$toReprice=[
    'train'=>['base'=>'300','factor'=>'2','from'=>$first,'modified'=>['factor'=>true]],
    'wagon'=>['base'=>'400','factor'=>'1','from'=>$first,'modified'=>['base'=>true]],
    'inspection-10-50'=>['base'=>'600','factor'=>'1','from'=>$first],
    'inspection-50-80'=>$unit('','3'),
    'manual-BJ'=>$unit('17'),
    'crane'=>$unit('15','0'),
];
$repriced=workspace_trip_services_repriced($toReprice,[
    'train'=>['amount'=>'100','from'=>$first],'wagon'=>['amount'=>'99','from'=>$first],
    'inspection-50-80'=>['amount'=>'980','from'=>$first],'crane'=>['amount'=>'50','from'=>$first],
]);
storage_check($repriced,array_replace($toReprice,[
    'train'=>['base'=>'100','factor'=>'2','from'=>$first,'modified'=>['factor'=>true]],
    'inspection-10-50'=>$unit(''),
    'inspection-50-80'=>['base'=>'980','factor'=>'3','from'=>$first],
]),'A mode change reprices automatic selections, preserves manual amounts and quantities, and handles missing rates');
$operationColumns=[];
foreach (WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS as $column=>$code) {
    $operationColumns[]=['letter'=>$column,'tripServiceOperation'=>$code,'tripService'=>true];
}
storage_check(workspace_trip_service_operation_amounts([
    'train'=>$unit('500'),'train:1'=>$unit('100','2'),'wagon'=>$unit('250','2'),
    'inspection-10-50'=>$unit('110'),'inspection-50-80'=>$unit('220','2'),
    'inspection-100'=>$unit('','1'),'manual-BJ'=>$unit('50'),
],$operationColumns),['CO'=>'700','CP'=>'500','CQ'=>'110','CR'=>'440'],
    'Categories remain separate, repeated entries combine, and totals with unknown treatment are not allocated');
$_GET=['tripServiceColumns'=>'1'];
storage_check(workspace_project_trip_api_columns($operationColumns),[],
    'Previously opened tabs receive only the columns they know');
$_GET=['tripServiceColumns'=>'1','tripOperationColumns'=>'1'];
storage_check(workspace_project_trip_api_columns($operationColumns),$operationColumns,
    'Current tabs receive all operation columns');
$mainGrid=['columns'=>[...$tripColumns,...$operationColumns],'defaultHiddenColumns'=>['AN','CO','CP','CQ','CR','CS'],
    'columnVisibilityVersion'=>1,'columnVisibilityNewHidden'=>array_column($operationColumns,'letter')];
storage_check(workspace_upgrade_grid_preferences($mainGrid,['settings'=>['hidden'=>['E']]])['settings']['hidden'],
    ['E','CO','CP','CQ','CR','CS'],'An old main layout gains the new columns hidden without changing its other columns');
storage_check(workspace_upgrade_grid_preferences($mainGrid,['settings'=>['hidden'=>[]],'columnVisibilityVersion'=>1])['settings']['hidden'],
    [],'The current main layout can explicitly show the operation columns');
$mainGrid['columnVisibilityVersion']=2;
$mainGrid['columnVisibilityAdditions']=[2=>['CT']];
storage_check(workspace_upgrade_grid_preferences($mainGrid,['settings'=>['hidden'=>['CP']],'columnVisibilityVersion'=>1])['settings']['hidden'],
    ['CP','CT'],'An existing main layout hides only the newly introduced subtotal');
$subtotal=[['letter'=>'CT','tripService'=>true,'tripServiceSubtotal'=>true]];
storage_check(workspace_project_trip_api_columns($subtotal),[],'Previously opened tabs omit the new subtotal column');
$_GET['tripServiceSubtotals']='1';
storage_check(workspace_project_trip_api_columns($subtotal),$subtotal,'Current tabs receive the subtotal column');
$settlementColumns=array_map(static fn(string $letter): array=>['letter'=>$letter],WORKSPACE_TRIP_SETTLEMENT_COLUMNS);
storage_check(workspace_project_trip_api_columns($settlementColumns),[],'Previously opened tabs omit settlement columns');
$_GET['tripInvoiceColumns']='1';
storage_check(array_column(workspace_project_trip_api_columns($settlementColumns),'letter'),['CU','CV','CW','CX'],
    'Tabs from the first invoice release keep the transport columns');
$_GET['tripInvoiceColumns']='2';
storage_check(array_column(workspace_project_trip_api_columns($settlementColumns),'letter'),
    ['CU','CV','CW','CX','CY','CZ','DA','DB'],'Tabs from the terminal invoice release keep both invoice groups');
$_GET['tripInvoiceColumns']='3';
storage_check(array_column(workspace_project_trip_api_columns($settlementColumns),'letter'),
    ['CU','CV','CW','CX','DC','DD','DE','CY','CZ','DA','DB'],'Previously open settlement tabs keep their column list');
$_GET['tripInvoiceColumns']='4';
storage_check(array_column(workspace_project_trip_api_columns($settlementColumns),'letter'),
    ['CU','CV','CW','CX','DF','DC','DD','DE','CY','CZ','DA','DB','DG'],'Tabs from the first reconciliation release keep their column list');
$_GET['tripInvoiceColumns']='5';
storage_check(array_column(workspace_project_trip_api_columns($settlementColumns),'letter'),
    ['CU','CV','CW','CX','DF','DC','DD','DE','CY','CZ','DA','DB','DH','DG'],
    'Tabs from the terminal invoice margin release still omit downtime invoices');
$_GET['tripInvoiceColumns']='6';
storage_check(array_column(workspace_project_trip_api_columns($settlementColumns),'letter'),
    ['CU','CV','CW','CX','DF','DC','DD','DE','CY','CZ','DA','DB','DH','DG','DI','DJ','DK','DL','DM'],
    'Current tabs receive the downtime action and all four invoice fields');
$_GET['tripView']='counterparty-settlements';
$settlementGrid=workspace_trip_view_layout(['slug'=>'vyvoz','columns'=>$settlementColumns],'counterparty-settlements');
storage_check($settlementGrid['defaultHiddenColumns'],['CU','CV','CW','CX','DC','DD','DE','CY','DA'],
    'The compact settlement layout keeps additional invoice and calculation fields available');
storage_check(array_intersect(['DJ','DK','DL','DM'],array_column($settlementGrid['columns'],'letter')),[],
    'Downtime invoice numbers and amounts stay in the dialog');
$settlementDefaults=workspace_trip_view_layout(['slug'=>'vyvoz','columns'=>[
    ...array_map(static fn(string $letter): array=>['letter'=>$letter],['A','B','E','F','H','I','X','Y','Z','BL']),...$settlementColumns,
]],'counterparty-settlements');
storage_check(array_values(array_diff(array_column($settlementDefaults['columns'],'letter'),$settlementDefaults['defaultHiddenColumns'])),
    ['B','E','F','H','I','X','Y','Z','DF','CZ','DB','DH','DG','DI'],
    'Default order places downtime after terminal reconciliation');
$savedBaseline=['columnOrderVersion'=>1,'settings'=>['hidden'=>['BL','A'],'widths'=>['B'=>190]]];
storage_check(workspace_upgrade_settlement_default_visibility($settlementDefaults,$savedBaseline)['settings'],
    ['hidden'=>$settlementDefaults['defaultHiddenColumns'],'widths'=>['B'=>190]],'Saved system baseline gains the new default visibility without losing widths');
$savedBaseline['settings']['hidden'][]='DB';
storage_check(workspace_upgrade_settlement_default_visibility($settlementDefaults,$savedBaseline),$savedBaseline,
    'Explicit system visibility differs from the baseline and stays in place');
$priorOrder=['CW','CX','CU','CV','CY','CZ','DA','DB'];
storage_check(workspace_upgrade_grid_order($settlementGrid,['settings'=>['order'=>$priorOrder]])['settings']['order'],
    ['CW','CX','DF','CU','CV','DC','DD','DE','CY','CZ','DA','DB','DH','DG','DI'],
    'Extend old column orders around the existing anchors');
$oldOrder=workspace_upgrade_grid_order($settlementGrid,['settings'=>['order'=>[]]])['settings']['order'];
storage_check(array_slice($oldOrder,array_search('DB',$oldOrder,true),4),['DB','DH','DG','DI'],
    'Supply terminal reconciliation and downtime to orders saved before invoices');
storage_check(workspace_upgrade_grid_order($settlementGrid,['columnOrderVersion'=>2,'settings'=>[
    'order'=>['DG','CZ','DB','DF'],'hidden'=>['CY'],'pinned'=>['DG']]])['settings'],
    ['order'=>['DG','DI','CZ','DB','DH','DF'],'hidden'=>['CY'],'pinned'=>['DG']],
    'Existing reconciliation layouts add margin and downtime without moving their configured columns');
$customOrder=['DC','DB','CU','DE','CX','DD','CY','CZ','CV','CW','DA'];
$upgraded=workspace_upgrade_grid_order($settlementGrid,['columnOrderVersion'=>1,'settings'=>[
    'order'=>$customOrder,'hidden'=>['CU','CV'],'widths'=>['CY'=>121],'pinned'=>['DB']]]);
storage_check($upgraded['settings'],['order'=>['DC','DB','DH','DG','DI','CU','DE','CX','DF','DD','CY','CZ','CV','CW','DA'],
    'hidden'=>['CU','CV'],'widths'=>['CY'=>121],'pinned'=>['DB']],'Personal order, visibility, widths and pins survive the settlement upgrade');
storage_check(workspace_trip_invoice_margin(['CV'=>'123,45','CX'=>'150,01'],['CV','CX']),'-26,56',
    'Actual transport margin uses exact kopecks and preserves negative values');
storage_check(workspace_trip_invoice_margin(['CZ'=>'0','DB'=>'-2,1'],['CZ','DB']),'2,10',
    'Actual terminal margin computes signed invoices and includes a recorded zero');
storage_check(workspace_trip_invoice_margin(['CZ'=>'0','DB'=>'0'],['CZ','DB']),'0',
    'Two zero invoices have a zero actual margin');
storage_check(workspace_trip_invoice_margin(['CZ'=>'33,45'],['CZ','DB']),'',
    'One missing invoice leaves the actual margin empty');
storage_check(workspace_trip_invoice_comparison(0,0,12345,12345)['state'],'matched',
    'Both matching sides reconcile, including zero');
storage_check(workspace_trip_invoice_comparison(0,0,12345,12346)['state'],'mismatch',
    'A mismatch of one kopeck is reported when both sides can be compared');
storage_check(workspace_trip_invoice_comparison(null,0,12345,12346)['state'],'pending',
    'A missing side keeps the icon neutral even when the other side differs');
storage_check(workspace_trip_invoice_comparison(0,0,12345,null)['state'],'pending',
    'One matching side is insufficient when the other comparison is unavailable');
storage_check(workspace_trip_terminal_total_values('9 876,54','9 999,01'),
    ['DC'=>'9 876,54','DD'=>'9 999,01','DE'=>'-122,47'],'Terminal margin uses exact kopecks and can be negative');
storage_check(workspace_trip_terminal_total_values('—','0'),
    ['DC'=>'','DD'=>'0','DE'=>''],'Unavailable client amount leaves margin empty and preserves zero expense');
storage_check(workspace_trip_terminal_total_values('0','0'),
    ['DC'=>'0','DD'=>'0','DE'=>'0'],'Zero income and expense have a zero margin');
$_GET=$previousQuery;
$values=workspace_trip_services_amounts([
    'crane'=>$unit('3 721','1,5'),'crane:1'=>$unit('100','2'),
    'crane:2'=>$unit('','1'),'crane:3'=>$unit('500','0'),'parties'=>$unit('','2'),
    'representative'=>$unit('50'),'kfk'=>$unit('25'),'telegram'=>$unit('100'),
    'move-crane'=>$unit('200'),'slot'=>$unit('250','2'),
]);
storage_check($values,['BG'=>'5 781,50','CJ'=>'50','CK'=>'25','CL'=>'100','CM'=>'200','CN'=>'500'],
    'Unpriced and unselected lines leave all priced amounts intact');
$values['BF']='400';
$fields=array_unique(array_merge(['BL','BU','BV','BO','BR','BS','BT','BM','BN','BP','BQ','BF','CT'],
    WORKSPACE_TRIP_SERVICE_FIELDS));
$calculated=workspace_trip_calculation_columns(null,$fields,true,true);
workspace_trip_apply_totals($values,$calculated,true);
storage_check($values['CT'],'6 656,50','The extra services subtotal includes only the eight additional services');
storage_check($values['BL'],'7 056,50','The terminal total includes storage and all service columns');
storage_check($values['BV'],'7 056,50','Final total includes added terminal charges exactly once');
$masked=workspace_trip_calculation_columns(null,array_values(array_diff($fields,['CJ'])),true,true);
storage_check($masked['CT']['field'],'','Extra services totals do not disclose a hidden source value');
storage_check($masked['BL']['field'],'','A hidden service field is not revealed through the total');
storage_check($masked['BV']['field'],'','A hidden service field is not revealed through the final total');

$manual=['cargo-forwarding'=>$unit('1 234,56'),'paid-slot'=>$unit('300'),'slot'=>$unit('900')];
$manualValues=workspace_trip_services_amounts($manual);
storage_check($manualValues,['DN'=>'1 234,56','DO'=>'300','CN'=>'900'],
    'Manual charges remain distinct from the existing slot cancellation');
workspace_trip_apply_totals($manualValues,$calculated,true);
storage_check([$manualValues['CT'],$manualValues['BL']],['2 434,56','2 434,56'],
    'Both manual rows enter the extras and terminal totals exactly once');
$withoutManual=workspace_trip_services_client_amount(['CN'=>'900'],$customer,[],$manual);
$withManual=workspace_trip_services_client_amount($manualValues,$customer,[],$manual);
storage_check(workspace_trip_amount_minor($withManual)-workspace_trip_amount_minor($withoutManual),153456,
    'The same manual amounts enter the client total with client storage');
$withoutACharge=workspace_trip_services_amounts(['paid-slot'=>$unit('0'),'slot'=>$unit('900')]);
storage_check($withoutACharge,['DO'=>'0','CN'=>'900'],'A zero charge is stored independently of the removed charge');
storage_check(workspace_trip_services_repriced($manual,['slot'=>['amount'=>'1000','from'=>$next]]),$manual,
    'Automatic tariff updates preserve the manual rows and charges');
$manualColumns=[['letter'=>'DN','tripService'=>true],['letter'=>'DO','tripService'=>true]];
$_GET=['tripServiceColumns'=>'1'];
storage_check(workspace_project_trip_api_columns($manualColumns),[],'Older open grids omit the manual amount columns');
$_GET['tripManualServiceColumns']='1';
storage_check(workspace_project_trip_api_columns($manualColumns),$manualColumns,'Updated grids can show both manual amount columns');
$_GET=$previousQuery;

$_GET=$previousQuery;
$storageAccess=['BA'=>true,'BB'=>true,'BD'=>true];
$existingDates=['BA'=>'06.11.26','BB'=>'09.11.26','BD'=>'10.11.26'];
$dateRow=['values'=>$existingDates,'edits'=>[
    'BA'=>['active'=>true,'revision'=>3],
    'BB'=>['active'=>true,'revision'=>2],
    'BD'=>['active'=>true,'revision'=>6],
]];
storage_check(array_column(workspace_trip_services_date_fields($dateRow,$storageAccess),'modified'),
    [false,false,false],'Existing date versions alone do not mark the popup fields');
$dateRow['tripServiceDateEdits']=['BB'=>2,'BD'=>5];
storage_check(array_column(workspace_trip_services_date_fields($dateRow,$storageAccess),'modified'),
    [false,true,false],'Only the current revision saved from the popup is marked');
storage_check(array_keys(workspace_trip_services_date_fields($dateRow,['BA'=>false,'BD'=>false])),
    ['BA','BD'],'Date marks respect field visibility for read-only users');
$storageDayColumns=[['letter'=>'BC'],['letter'=>'BE']];
storage_check(workspace_trip_services_days(['values'=>$existingDates],[],$storageAccess,$storageDayColumns),
    ['BC'=>'4','BE'=>'1'],'The form displays actual calendar time including free days');
storage_check(workspace_trip_services_days(['values'=>$existingDates],[],['BA'=>true,'BB'=>true],$storageDayColumns),
    ['BC'=>'4'],'The form only discloses days that can be read from visible dates');
storage_check(workspace_trip_services_date_changes(['BA'=>'041126','BB'=>'','BD'=>'10.11.26'],$existingDates,$storageAccess),
    ['BA'=>'04.11.26','BB'=>''],'Normalize edits and preserve optional dates');
$invalidDateEdits=[
    [['BD'=>'081126'],['BD'=>true],'forbidden'],
    [['BB'=>'311126'],$storageAccess,'invalid_storage_dates'],
    [['BB'=>'101126'],['BA'=>true,'BB'=>false,'BD'=>true],'forbidden'],
];
if (WORKSPACE_ENFORCE_DATE_RESTRICTIONS) {
    $invalidDateEdits[]=[['BD'=>'081126'],$storageAccess,'invalid_storage_dates'];
    $invalidDateEdits[]=[['BD'=>'081126'],['BA'=>false,'BB'=>false,'BD'=>true],'invalid_storage_dates'];
} else {
    storage_check(workspace_trip_services_date_changes(['BD'=>'081126'],$existingDates,$storageAccess),
        ['BD'=>'08.11.26'],'An out-of-order departure can be saved while date restrictions are paused');
}
foreach ($invalidDateEdits as [$dates,$access,$error]) {
    try {
        workspace_trip_services_date_changes($dates,$existingDates,$access);
        throw new RuntimeException('Expected storage date validation to fail.');
    } catch (ApiError $caught) {
        storage_check($caught->publicCode,$error,'Reject invalid dates and writes without permission');
    }
}
$storageRow=['baseHash'=>'test','values'=>$existingDates,'edits'=>[]];
$version=workspace_trip_services_version($storageRow,[]);
foreach (['BA','BD'] as $field) {
    $changed=$storageRow;
    $changed['edits'][$field]=['revision'=>1];
    storage_check(workspace_trip_services_version($changed,[])!==$version,true,
        'The service snapshot detects concurrent edits to '.$field);
}
echo "Terminal storage checks passed.\n";
