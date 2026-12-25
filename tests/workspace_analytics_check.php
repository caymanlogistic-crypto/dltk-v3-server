<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceAnalyticsAccess.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceAnalytics.php';

if (array_map('workspace_analytics_money',[null,0,49,50,-49,-50,1234567,-1234567])!==
    [null,'0 ₽','0 ₽','1 ₽','0 ₽','-1 ₽','12 346 ₽','-12 346 ₽']) {
    throw new RuntimeException('Analytics money is displayed in whole rubles with symmetric rounding and no negative zero');
}

$logist='directory_senior_logist';
$manager='directory_senior_manager';
$grants=array_fill_keys([
    workspace_analytics_grant_key('freight','clients',$logist),
    workspace_analytics_grant_key('terminal','clients',$manager),
    workspace_analytics_grant_key('terminal','summary',$manager),
    workspace_analytics_grant_key('freight','exceptions',$logist),
],true);
if (workspace_analytics_scoped_tabs([$logist],$grants)!==['freight'=>['clients'],'terminal'=>[]] ||
    workspace_analytics_scoped_tabs([$manager],$grants)!==['freight'=>[],'terminal'=>['summary','clients']] ||
    workspace_analytics_scoped_tabs([$logist,$manager],$grants)!==['freight'=>['clients'],'terminal'=>['summary','clients']] ||
    workspace_analytics_scoped_tabs(['manager'],$grants)!==['freight'=>[],'terminal'=>[]]) {
    throw new RuntimeException('Report access must be scoped by role, direction and visible report');
}

if (workspace_analytics_unload_address(['values'=>['K'=>'Учебная улица, 10']])!=='Учебная улица, 10' ||
    workspace_analytics_unload_address(['tripUnloadPoints'=>[
        ['address'=>'Первая улица, 10','redirected'=>false],
        ['address'=>'Вторая улица, 20','redirected'=>true],
    ]])!=='Первая улица, 10, ПЕРАДР Вторая улица, 20' ||
    workspace_analytics_unload_address(['values'=>['K'=>'']])!=='') {
    throw new RuntimeException('Trip cards must preserve single addresses and join multiple stops in route order');
}

$clients=workspace_analytics_table('Рейсы',['Рейс','Клиент'],[
    [1,'ХАИР'],[2,'Юг'],[3,'Горенье БТ'],[4,'ХАР'],[5,'ХАИР'],[6,null],
    [7,'Альфа'],[8,workspace_analytics_drill('  хар  ',['primary'=>'ХАР'])],
    [9,workspace_analytics_drill('Клиент не указан',['primary'=>''])],
    [10,workspace_analytics_drill('Клиент не указан',['primary'=>'Учебный менеджер','secondary'=>''])],
],'',[],['Итого']);
if (array_column($clients['rows'],0)!==[3,4,8,1,5,7,2,6,9,10] || $clients['footer']!==['Итого','']) {
    throw new RuntimeException('Client priority, alphabetical remainder, stable trip order and totals must be preserved');
}
$ranking=workspace_analytics_table('Клиенты',['Клиент','Рейсы'],[
    ['Горенье БТ',2],['ХАИР',5],['ХАР',5],['База',7],['Альфа',5],
],'',[1],['Итого',24],clientCountColumn:1);
if (array_column($ranking['rows'],0)!==['База','ХАР','ХАИР','Альфа','Горенье БТ'] ||
    $ranking['footer']!==['Итого',24]) {
    throw new RuntimeException('Client rankings must sort by trip count first and preserve ties and totals');
}
$chronologicalRows=[[1,'ХАР'],[2,'Горенье БТ']];
if (workspace_analytics_table('Попытки',['Рейс','Клиент'],$chronologicalRows,'',[],[],sortByClient:false)['rows']!==$chronologicalRows) {
    throw new RuntimeException('Attempt timestamps must take priority over the shared client order');
}
$emptyAttempts=workspace_analytics_expense_attempts([],[],null,'2026-12-11');
if (array_slice($emptyAttempts['headers'],2,3)!==['Клиент','Перевозчик','Сотрудник'] ||
    $emptyAttempts['columnKeys']!==['c0','c1','c2','c8','c3','c4','c5','c6','c7'] ||
    $emptyAttempts['numericColumns']!==[5,7,8] || $emptyAttempts['footer']!==['Итого · рейсов: 0','','','','',0,'','','']) {
    throw new RuntimeException('Expense attempts must align the carrier, stable width keys and total');
}
require_once __DIR__.'/../app/local-admin/src/WorkspaceActivity.php';

if (workspace_analytics_status('УНВ','Сдан',false)!=='Сдан · исходный статус' ||
    workspace_analytics_status('УНВ','Сдан',true)!=='УНВ' ||
    workspace_analytics_status('УНВ','УНВ',false)!=='УНВ') {
    throw new RuntimeException('Analytics must preserve active status edits and recognize the original delivered status');
}
foreach ([
    [['raw_status'=>' Отменен  '],true],
    [['raw_status'=>'Отменён'],true],
    [['raw_status'=>'Отмена'],true],
    [['raw_status'=>'отмена загрузки'],false],
    [['raw_status'=>1],false],
    [['raw_status'=>'Отмена','status_edited'=>true,'edited_status'=>1],false],
    [['raw_status'=>'Сдан','status_edited'=>1,'edited_status'=>'Сдан','selected_status'=>'Отмена'],true],
    [['raw_status'=>'Сдан','status_edited'=>1,'edited_status'=>'Отменён'],true],
    [['raw_status'=>'Отмена','status_edited'=>1,'edited_status'=>'В пути','selected_status'=>'В пути'],false],
    [['raw_status'=>'Отмена','status_edited'=>1,'edited_status'=>''],false],
    [['raw_status'=>'В пути','status_edited'=>0,'edited_status'=>'Отмена','selected_status'=>'Отмена'],false],
    [['raw_status'=>null],false],
] as [$candidate,$cancelled]) {
    if (workspace_analytics_trip_cancelled($candidate)!==$cancelled) {
        throw new RuntimeException('Analytics must exclude cancelled trips using their effective status');
    }
}
$trips=[
    ['done'=>true,'freight'=>250000,'freightRatesPresent'=>true,'terminal'=>null,'amounts'=>['X'=>1000000,'Y'=>750000,'DC'=>null,'DD'=>120000,'BF'=>20000]],
    ['done'=>true,'freight'=>null,'freightRatesPresent'=>false,'terminal'=>-25000,'amounts'=>['X'=>500000,'Y'=>null,'DC'=>200000,'DD'=>225000,'BF'=>0]],
    ['done'=>false,'freight'=>900000,'freightRatesPresent'=>true,'terminal'=>null,'amounts'=>['X'=>900000,'Y'=>0,'DC'=>null,'DD'=>null,'BF'=>null]],
];
$net=workspace_analytics_trip_economics(['X'=>'122 000','Y'=>'60 000','DC'=>'61 000','DD'=>'36 600','BF'=>'1 220'],'20');
$legacy=workspace_analytics_trip_economics(['X'=>'122 000','Y'=>'60 000'],null);
$noVat=workspace_analytics_trip_economics(['X'=>'122 000','Y'=>'60 000','DC'=>'0','DD'=>'0'],'none');
if ($net['amounts']!==['X'=>10000000,'Y'=>5000000,'DC'=>5000000,'DD'=>3000000,'BF'=>100000] ||
    $net['freight']!==5000000 || $net['terminal']!==2000000 || $net['expenseVatPending'] ||
    !$legacy['expenseVatPending'] || $legacy['freight']!==null || $legacy['amounts']['Y']!==null ||
    $noVat['freight']!==4000000 || $noVat['terminal']!==0 ||
    workspace_analytics_pending_expense_vat_note([$net,$legacy,$noVat])!=='Рейсов с расходом, ожидающим подтверждения НДС: 1.') {
    throw new RuntimeException('Analytics economics must use saved freight VAT and the terminal tariff VAT basis independently');
}
$netTotals=workspace_analytics_totals([$net+['done'=>true],$legacy+['done'=>true]]);
if ($netTotals['income']!==10000000 || $netTotals['cost']!==5000000 || $netTotals['margin']!==5000000 ||
    $netTotals['freightCount']!==1 || $netTotals['terminal']!==2000000 ||
    count(workspace_analytics_freight_trips([$net,$legacy]))!==2 || $netTotals['done']!==2) {
    throw new RuntimeException('The incompletely confirmed freight trip must contribute no money to paired report totals');
}
$totals=workspace_analytics_totals($trips);
if ($totals['income']!==1900000 || $totals['cost']!==750000 || $totals['margin']!==1150000 ||
    $totals['freightCount']!==2 || $totals['terminalCount']!==1 || $totals['terminalCost']!==225000 || $totals['done']!==2) {
    throw new RuntimeException('Freight totals include complete freight pairs only and keep terminal amounts separate');
}
$carrierTrips=[];
foreach ($trips as $index=>$trip) {
    $carrierTrips[]=$trip+['id'=>$index+10,'row'=>$index+10,'date'=>'2026-12-07','archive'=>false,
        'values'=>['S'=>$index===2 ? '' : 'Тестовый перевозчик']];
}
$eligibleFreight=workspace_analytics_freight_trips($carrierTrips);
$carriers=workspace_analytics_carriers($eligibleFreight,null);
$carrierDetail=workspace_analytics_carriers($eligibleFreight,'Тестовый перевозчик');
if (array_column($eligibleFreight,'id')!==[10,12] ||
    workspace_analytics_freight_trips([$carrierTrips[1]])!==[] ||
    $carriers['rows'][0][0]['query']!==['primary'=>'Тестовый перевозчик'] ||
    $carriers['rows'][0][1]!==1 ||
    $carriers['rows'][0][2]!==workspace_analytics_rate(1,2) ||
    $carriers['rows'][0][5]!==workspace_analytics_money(250000) ||
    $carriers['rows'][0][6]!==workspace_analytics_rate(250000,1000000) ||
    $carriers['rows'][1][0]['query']!==['primary'=>''] ||
    $carriers['rows'][1][4]!==workspace_analytics_money(0) ||
    $carriers['footer'][6]!==workspace_analytics_rate(1150000,1900000) ||
    count($carrierDetail['rows'])!==1 ||
    array_slice($carrierDetail['footer'],5)!==array_slice($carriers['rows'][0],3,3)) {
    throw new RuntimeException('Carrier workload and margin include only paired rates and preserve explicit zero');
}
if (workspace_analytics_event_time('2026-12-07 20:59:59')->format('Y-m-d H:i:s')!=='2026-12-07 23:59:59' ||
    workspace_analytics_event_time('2026-12-07 21:00:00')->format('Y-m-d H:i:s')!=='2026-12-08 00:00:00') {
    throw new RuntimeException('The event day changes at midnight Moscow time');
}
$recentException=$carrierTrips[0]+['lastEdit'=>['created_at'=>'2026-12-07 21:00:00','actor_name'=>'Автор'],
    'limit'=>900000,'minimum'=>100000,'gap'=>0,'ruleDate'=>null];
$olderException=$carrierTrips[2]+['lastEdit'=>['created_at'=>'2026-12-07 20:59:59','actor_name'=>'Автор'],
    'limit'=>850000,'minimum'=>50000,'gap'=>0,'ruleDate'=>null];
$recentException['values']['B']='ХАР';
$olderException['values']['B']='Горенье БТ';
$exceptions=workspace_analytics_exception_table([$recentException,$olderException],'2026-12-08');
if (($exceptions['rows'][0][0]['today']??false)!==true || isset($exceptions['rows'][1][0]['today']) ||
    $exceptions['rows'][0][2]!=='ХАР' || $exceptions['rows'][0][11]!=='08.12.2026 00:00' ||
    $exceptions['rows'][1][11]!=='07.12.2026 23:59') {
    throw new RuntimeException('Exception rows preserve event order and mark today by the audit date');
}
unset($olderException['values']['S']);
$withoutCarrier=workspace_analytics_exception_table([$olderException],'2026-12-08');
if (array_slice($exceptions['headers'],2,3)!==['Клиент','Перевозчик','Лимит'] ||
    $exceptions['rows'][0][3]!=='Тестовый перевозчик' || $exceptions['rows'][1][3]!=='' ||
    $withoutCarrier['rows'][0][3]!==null || $exceptions['numericColumns']!==[4,5,6,7,8] ||
    $exceptions['footer'][3]!=='' || $exceptions['footer'][4]!==workspace_analytics_money(1750000) ||
    array_slice($exceptions['columnKeys'],2,3)!==['c2','c11','c3']) {
    throw new RuntimeException('The exception carrier follows the client and preserves totals and existing width preferences');
}
$managerTrip=$carrierTrips[0];
$managerTrip['values']['AL']='Тестовый менеджер';
$managerTrip['values']['B']='Тестовый клиент';
$managerMissingCarrier=$managerTrip;
unset($managerMissingCarrier['values']['S']);
$managerRows=workspace_analytics_business_table('managers',[$managerTrip,$managerMissingCarrier],
    'Тестовый менеджер','Тестовый клиент');
$managerClients=workspace_analytics_business_table('managers',[$managerTrip],'Тестовый менеджер',null);
$clientDetail=workspace_analytics_business_table('clients',[$managerTrip],'Тестовый клиент',null);
if ($managerRows['headers']!==['Рейс','Загрузка','Контейнер','Клиент','Перевозчик','Статус','Доход','Расход','Маржа'] ||
    $managerRows['columnKeys']!==['c0','c1','c2','c3','c8','c4','c5','c6','c7'] ||
    $managerRows['rows'][0][4]!=='Тестовый перевозчик' || $managerRows['rows'][1][4]!==null ||
    $managerRows['numericColumns']!==[6,7,8] || $managerRows['footer'][4]!=='' ||
    $managerRows['footer'][6]!==workspace_analytics_money(2*$managerTrip['amounts']['X']) ||
    isset($managerClients['columnKeys']) || isset($clientDetail['columnKeys']) ||
    in_array('Перевозчик',$managerClients['headers'],true) || in_array('Перевозчик',$clientDetail['headers'],true)) {
    throw new RuntimeException('Manager drill-down uses the projected carrier and preserves widths and totals');
}
$managerShape=workspace_analytics_column_shape($managerRows['headers'],$managerRows['columnKeys']);
$mainShape=workspace_analytics_column_shape(['Поле','Значение'],['c0','c1']);
$otherShape=workspace_analytics_column_shape(['Рейс','Время'],['c0','c1']);
$firstOrder=workspace_analytics_order_directory_key('freight','managers','appendix-settlements',$mainShape);
$secondOrder=workspace_analytics_order_directory_key('freight','managers','appendix-settlements',$otherShape);
if (workspace_analytics_order_directory_key('freight','managers','secondary',$managerShape)!=='analytics_freight_managers_secondary_order' ||
    $firstOrder===$secondOrder || strlen(workspace_catalog_preferences_key(['directoryKey'=>$firstOrder],PHP_INT_MAX))>100) {
    throw new RuntimeException('Analytics order isolates table shapes and keeps legacy and bounded preference keys');
}
$record=['trip_date'=>wjson('10.12.26'),'placement'=>'2026-12-09','blank_values'=>null,'has_reference'=>false];
if (workspace_analytics_loading_group($record)!=='2026-12-09' ||
    workspace_analytics_loading_group(array_replace($record,['trip_date'=>null]))!=='2026-12-09' ||
    workspace_analytics_loading_group(array_replace($record,['placement'=>null]))!=='2026-12-10' ||
    workspace_analytics_loading_group(array_replace($record,['placement'=>'2026-12-08']))!==null ||
    workspace_analytics_loading_group(array_replace($record,['placement'=>null,'trip_date'=>wjson('08.12.26')]))!==null ||
    workspace_analytics_loading_group(array_replace($record,['trip_date'=>wjson('08.12.26')]))!=='2026-12-09' ||
    workspace_analytics_loading_group(array_replace($record,['placement'=>'undated']))!==null ||
    workspace_analytics_loading_group(array_replace($record,['blank_values'=>wjson(['F'=>'10.12.26','tripIntentionalBlank'=>true])]))!==null ||
    workspace_analytics_loading_group(array_replace($record,['blank_values'=>wjson(['B'=>'Учебный клиент','tripIntentionalBlank'=>true])]))!=='2026-12-09') {
    throw new RuntimeException('Analytics must use the visible Vitrine day, including placements overriding F, and skip empty placeholders');
}
$start=new DateTimeImmutable('2026-12-07',new DateTimeZone('Europe/Moscow'));
$end=$start->modify('+6 days');
$wednesday=$start->modify('+2 days');
if (workspace_analytics_day_cell($wednesday,'2026-12-09',['activityDate'=>'2026-12-09'])!==
        ['text'=>'09.12.2026 · Ср · СЕГОДНЯ','query'=>['activityDate'=>'2026-12-09'],'emphasized'=>true] ||
    workspace_analytics_day_cell($wednesday,'2026-12-10',null)!==['text'=>'09.12.2026 · Ср']) {
    throw new RuntimeException('Calendar lists must use Moscow today and share the short label format');
}
$undelivered=[$trips[2]+['date'=>'2026-12-10','values'=>['B'=>'Учебный клиент']]];
$transfer=['id'=>34,'record_id'=>21,'row_num'=>12,'actor_name'=>'Учебный автор',
    'created_at'=>'2026-12-06 21:15:00','previous_logist'=>'Первый логист','new_logist'=>'Второй логист'];
$historicalTransfer=array_replace($transfer,['id'=>35,'record_id'=>null]);
$transfers=workspace_analytics_logist_transfer_table([$transfer,$historicalTransfer]);
if ($transfers['rows'][0]!==['07.12.2026 00:15','Учебный автор',
        workspace_analytics_drill('№12',['report'=>'trip','trip'=>'21','transfer'=>'34']),'Первый логист','Второй логист'] ||
    $transfers['rows'][1][2]!==workspace_analytics_drill('№12',['primary'=>'35']) ||
    $transfers['footer'][0]!=='Итого · переназначений: 2') {
    throw new RuntimeException('Transfer rows must preserve the audit actor, Moscow time and selected event in the trip link');
}
$week=workspace_analytics_loading_week($start,$end,$undelivered,workspace_analytics_totals($undelivered));
if (count($week['rows'])!==5 || $week['rows'][0][0]['query']!==['loadingDay'=>'2026-12-09'] ||
    !str_starts_with($week['rows'][0][0]['text'],'09.12.2026 · Ср') ||
    !str_starts_with($week['rows'][4][0]['text'],'13.12.2026 · Вс') ||
    array_slice($week['rows'][0],1,3)!==[0,0,0] || array_slice($week['rows'][1],1,3)!==[1,0,1] ||
    $week['rows'][1][4]!==workspace_analytics_money(900000) || $week['rows'][1][5]!==workspace_analytics_money(0) ||
    $week['footer'][1]!==1 || $week['footer'][6]!==workspace_analytics_money(900000) ||
    workspace_analytics_loading_week($start,$end,[],workspace_analytics_totals([]))['footer']!==
        ['Итого за неделю',0,0,0,null,null,null]) {
    throw new RuntimeException('The first reporting week starts on 9 December and reconciles even with no delivered trips');
}
$tripsByClient=[];
foreach (['ХАР','ХАИР'," горенье БТ ",'ХАР Логистика',null,'ХАР'] as $index=>$client) {
    $tripsByClient[]=$trips[2]+['date'=>$index===5 ? '2026-12-10' : '2026-12-09','values'=>['B'=>$client]];
}
$splitWeek=workspace_analytics_loading_week($start,$end,$tripsByClient,workspace_analytics_totals($tripsByClient));
if (array_slice($splitWeek['headers'],1,3)!==['Рейсов','ХАР + Горенье','Остальные'] ||
    $splitWeek['numericColumns']!==[1,2,3,4,5,6] ||
    $splitWeek['columnKeys']!==['c0','c1','c6','c7','c3','c4','c5'] ||
    array_slice($splitWeek['rows'][0],1,3)!==[5,2,3] ||
    array_slice($splitWeek['rows'][1],1,3)!==[1,1,0] ||
    array_slice($splitWeek['footer'],1,3)!==[6,3,3]) {
    throw new RuntimeException('Freight summary must classify exact normalized names and count trips for each day and the week');
}
$splitWeekShape=workspace_analytics_column_shape($splitWeek['headers'],$splitWeek['columnKeys']);
$legacySplitHeaders=['Загрузка','Рейсов','ХАР+ХАИР+ГОРИНЬЕ','Остальные','Доход','Расход','Маржа'];
if ($splitWeekShape!==workspace_analytics_column_shape($legacySplitHeaders,$splitWeek['columnKeys'])) {
    throw new RuntimeException('Renaming the freight summary group must preserve saved column order');
}
$logistTrips=array_map(static fn(array $trip): array=>array_replace($trip,['values'=>['AM'=>'Учебный логист']]),$eligibleFreight);
$logists=workspace_analytics_business_table('logists',$logistTrips,null,null);
$logistCarriers=workspace_analytics_business_table('logists',$logistTrips,'Учебный логист',null);
$logistTotals=[2,workspace_analytics_money(1150000),workspace_analytics_money(575000),$carriers['footer'][6]];
if ($logists['headers']!==['Логист','Рейсы','Маржа',
        'Маржа / рейс','Маржа, %'] ||
    $logistCarriers['headers']!==['Перевозчик',...array_slice($logists['headers'],1)] ||
    array_slice($logists['rows'][0],1)!==$logistTotals || $logists['footer']!==['Итого',...$logistTotals] ||
    $logistCarriers['footer']!==$logists['footer'] ||
    workspace_analytics_business_metrics([],'freight')!==[0,null,null,null] ||
    workspace_analytics_money_totals([[null,0],[null,-50]],2)!==[null,workspace_analytics_money(-50)]) {
    throw new RuntimeException('Logist tables must show freight margin rate from the same paired rates as carriers');
}
$terminalTrip=static function(int $id,string $placement,?int $income,?int $expense): array {
    return ['id'=>$id,'row'=>$id,'date'=>'2026-12-09','archive'=>false,'done'=>false,'freight'=>null,
        'terminal'=>$income===null || $expense===null ? null : $income-$expense,
        'values'=>['E'=>$placement,'DC'=>'','DD'=>'','B'=>'Клиент','AL'=>'Менеджер','AM'=>'Логист'],
        'amounts'=>['X'=>null,'Y'=>null,'DC'=>$income,'DD'=>$expense,'BF'=>null]];
};
$terminalTrips=[
    $terminalTrip(10,'Селятино (Д)',100000,70000),
    $terminalTrip(11,'Селятино (Д)',null,null),
    $terminalTrip(12,'Ворсино (Д)',20000,null),
    $terminalTrip(13,'Селятино',200000,100000),
    $terminalTrip(14,'',300000,150000),
    $terminalTrip(15,'Ворсино (Д)',0,0),
    $terminalTrip(16,'Ворсино (Д)',null,20000),
    $terminalTrip(17,'Селятино (Д)',50000,60000),
    array_replace($terminalTrip(18,'Ворсино (Д)',2595000,2595000),['date'=>'2026-12-09']),
];
$eligible=workspace_analytics_terminal_trips($terminalTrips);
$terminalReport=workspace_analytics_terminal_table('Рейсы',$eligible);
$terminalSelected=workspace_analytics_business_table('terminals',$eligible,'Селятино (Д)',null,true);
if (array_column($eligible,'id')!==[10,17] ||
    array_slice($terminalReport['rows'][1],5)!==array_map('workspace_analytics_money',[50000,60000,-10000]) ||
    $terminalReport['footer'][0]!=='Итого · рейсов: 2' ||
    array_slice($terminalReport['footer'],5)!==array_map('workspace_analytics_money',[150000,130000,20000]) ||
    count($terminalSelected['rows'])!==2 ||
    workspace_analytics_business_table('terminals',$eligible,'Ворсино (Д)',null,true)['rows']!==[] ||
    workspace_analytics_business_table('terminals',$eligible,'Селятино',null,true)['rows']!==[]) {
    throw new RuntimeException('Terminal economics must exclude zero margins and retain losses');
}
$commonTrip=$eligible[0];
$commonTrip['freight']=250000;
$commonTrip['amounts']['X']=1000000;
$commonTrip['amounts']['Y']=750000;
$eligible[0]=$commonTrip;
$storageTrip=$commonTrip;
$storageTrip['amounts']['BF']=10000;
$storageTrips=workspace_analytics_operations([$storageTrip],'storage',true);
$freightOperations=workspace_analytics_operations([$storageTrip],'storage',false);
if (array_slice($storageTrips['headers'],-4)!==['Клиенту','Терминалу','Маржа ТО','Хранение'] ||
    $storageTrips['rows'][0][0]['query']['view']!=='terminal' ||
    array_slice($storageTrips['footer'],-4)!==array_map('workspace_analytics_money',[100000,70000,30000,10000]) ||
    isset($freightOperations['options']['storage']) || $freightOperations['selectedOption']!=='upcoming') {
    throw new RuntimeException('Only terminal operations may show storage and open terminal expenses');
}
if (array_keys(workspace_analytics_invoice_groups(false))!==['transport','idle'] ||
    array_keys(workspace_analytics_invoice_groups(true))!==['terminal']) {
    throw new RuntimeException('Settlements must stay within the direction of their trip card');
}
$terminalWeek=workspace_analytics_loading_week($start,$end,$eligible,workspace_analytics_totals($eligible),true);
$freightWeek=workspace_analytics_loading_week($start,$end,$eligible,workspace_analytics_totals($eligible));
$expectedTerminalMoney=array_map('workspace_analytics_money',[150000,130000,20000]);
if (count($terminalWeek['rows'])!==1 || $terminalWeek['rows'][0][0]['query']!==['loadingDay'=>'2026-12-09'] ||
    $terminalWeek['headers'][2]!=='Клиентов' || $terminalWeek['footer'][2]!==1 ||
    isset($terminalWeek['columnKeys']) || array_slice($terminalWeek['footer'],3)!==$expectedTerminalMoney ||
    array_slice($freightWeek['footer'],4)!==array_map('workspace_analytics_money',[1000000,750000,250000])) {
    throw new RuntimeException('The same trip must contribute distinct money to the freight and terminal summaries');
}
foreach (['clients','terminals','managers'] as $report) {
    $grouped=workspace_analytics_business_table($report,$eligible,null,null,true);
    if ($grouped['footer']!==['Итого',2,...$expectedTerminalMoney,workspace_analytics_rate(20000,150000)]) {
        throw new RuntimeException('Every terminal breakdown must reconcile to the terminal week with paired margin');
    }
}
$managerSample=array_values($eligible);
unset($managerSample[1]['values']['AL']);
$managerGroups=workspace_analytics_business_table('managers',$managerSample,null,null,true);
$byManager=workspace_analytics_business_table('managers',$managerSample,'Менеджер',null,true);
$managerTrips=workspace_analytics_business_table('managers',$managerSample,'Менеджер','Клиент',true);
if ($managerGroups['headers'][0]!=='Менеджер' ||
    array_column(array_column($managerGroups['rows'],0),'text')!==['Менеджер','Менеджер не указан'] ||
    $byManager['headers'][0]!=='Клиент' || $byManager['rows'][0][0]['query']['secondary']!=='Клиент' ||
    $managerTrips['rows'][0][0]['query']['view']!=='terminal' || count($managerTrips['rows'])!==1) {
    throw new RuntimeException('Terminal managers use AL and open their client and terminal trip card');
}
if (workspace_margin_rule_minimum(7800050,['rubles'=>5000,'basis'=>1000])!==780005 ||
    workspace_margin_rule_minimum(7800051,['rubles'=>5000,'basis'=>1000])!==780006) {
    throw new RuntimeException('Analytics and active enforcement must use the same rounding for the minimum margin');
}
$marginRules=[
    ['starts'=>'2027-01-01','value'=>wjson(['rubles'=>7000,'basis'=>1200])],
    ['starts'=>'2026-11-01','value'=>wjson(['rubles'=>5000,'basis'=>1000])],
];
$atLimit=['X'=>'95 160,62','Y'=>'84 240,54','tripExpenseVatRate'=>'20'];
if (workspace_trip_margin_color($marginRules,'2026-12-08',$atLimit)!=='green' ||
    workspace_trip_margin_color($marginRules,'2026-12-08',array_replace($atLimit,['Y'=>'84 240,55']))!=='red' ||
    workspace_trip_margin_color($marginRules,'2027-01-01',$atLimit)!=='red' ||
    workspace_trip_margin_color($marginRules,'2026-10-31',$atLimit)!=='' ||
    workspace_trip_margin_color($marginRules,'2026-12-08',['X'=>'95 160,62'])!=='' ||
    workspace_trip_margin_color($marginRules,'2026-12-08',['X'=>'95 160,62','Y'=>'84 240,54'])!=='') {
    throw new RuntimeException('Margin color must use the effective rule, precise net boundary and saved VAT rate');
}
$individual=['clientId'=>15,'rubles'=>5000,'basis'=>1000,'cutoff'=>70000,'aboveBasis'=>1200,'aboveRubles'=>0];
$rules=[
    ['starts'=>'2027-01-01','value'=>wjson(['rubles'=>7000,'basis'=>900])],
    ['starts'=>'2026-12-01','value'=>wjson($individual)],
    $marginRules[1],
];
if (workspace_margin_rule_minimum(6999999,$individual)!==700000 ||
    workspace_margin_rule_minimum(7000000,$individual)!==700000 ||
    workspace_margin_rule_minimum(7000001,$individual)!==840001 ||
    workspace_trip_margin_color($rules,'2026-12-08',['X'=>'85 400','Y'=>'75 600','tripExpenseVatRate'=>'20'],15)!=='green' ||
    workspace_trip_margin_color($rules,'2026-12-08',['X'=>'85 400','Y'=>'75 600,01','tripExpenseVatRate'=>'20'],15)!=='red' ||
    workspace_trip_margin_color($rules,'2026-12-08',['X'=>'85 401','Y'=>'75 600','tripExpenseVatRate'=>'20'],15)!=='red' ||
    workspace_margin_rule_for_date($rules,'2027-01-01',15)['starts']!=='2026-12-01' ||
    workspace_margin_rule_for_date($rules,'2027-01-01',16)['starts']!=='2027-01-01' ||
    workspace_margin_rule_for_date($rules,'2026-11-30',15)['starts']!=='2026-11-01') {
    throw new RuntimeException('Effective individual rule takes precedence and an exact net cutoff uses the first tier');
}
$marginCases=[
    [['B'=>'12'],7000000,840000],
    [['C'=>'5 000'],8500000,500000],
    [[],7000000,0],
    [['C'=>'5 000','E'=>'70 000','F'=>'12'],6999999,500000],
    [['C'=>'5 000','E'=>'70 000','F'=>'12'],7000000,500000],
    [['C'=>'5 000','E'=>'70 000','F'=>'12'],7000001,840001],
    [['B'=>'10','E'=>'70 000','G'=>'7 000'],7000001,700000],
    [['B'=>'10','E'=>'70 000'],7000001,0],
    [['E'=>'70 000','G'=>'7 000'],6999999,0],
    [['E'=>'70 000','G'=>'7 000'],7000000,0],
    [['E'=>'70 000','G'=>'7 000'],7000001,700000],
];
foreach ($marginCases as [$values,$income,$expected]) {
    $profile=workspace_margin_rule_profile($values);
    if (workspace_margin_rule_minimum($income,$profile)!==$expected ||
        workspace_margin_rule_profile(workspace_margin_rule_values('2026-12-08',$profile))!==$profile) {
        throw new RuntimeException('Each optional margin tier must keep its threshold through the directory format.');
    }
}
foreach (['2026-11-30'=>'2026-11-01','2026-12-01'=>'2026-12-01','2026-12-02'=>'2026-12-01'] as $date=>$starts) {
    if (workspace_margin_rule_for_date($rules,$date,15)['starts']!==$starts) {
        throw new RuntimeException('The individual rule begins on its effective date.');
    }
}
require_once __DIR__.'/../app/local-admin/src/WorkspaceCatalogDirectory.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDirectoryExcel.php';
$exportLabels=WORKSPACE_MARGIN_RULE_LABELS;
$olderLabels=array_replace($exportLabels,['B'=>'До границы, %','C'=>'До границы, минимум ₽',
    'F'=>'Свыше границы, %','G'=>'Свыше границы, минимум ₽']);
foreach ([$exportLabels,$olderLabels] as $headers) {
    [$positions]=workspace_directory_excel_header($exportLabels,[1=>array_values($headers)],'margin-rules',[]);
    if (array_keys($positions)!==array_values($exportLabels)) {
        throw new RuntimeException('Current and older tier headings must import the same margin columns.');
    }
}
[$legacyPositions]=workspace_directory_excel_header($exportLabels,
    [1=>['Дата начала','Минимум, %','Минимум, ₽']],'margin-rules',[]);
if (array_keys($legacyPositions)!==[$exportLabels['A'],$exportLabels['B'],$exportLabels['C']]) {
    throw new RuntimeException('Single-tier margin workbooks must still import.');
}
try {
    workspace_margin_rule_profile(['G'=>'7 000']);
    throw new RuntimeException('An upper tier requires an income cutoff.');
} catch (ApiError $error) {
    if ($error->publicCode!=='invalid_margin_cutoff') throw $error;
}
try {
    workspace_trip_expense_require_income(['X'=>'']);
    throw new RuntimeException('An expense requires a numeric income');
} catch (ApiError $error) {
    if ($error->publicCode!=='expense_income_required') throw $error;
}
$charges=['train'=>['base'=>'38000','factor'=>'1','discount'=>['baseMinor'=>4000000]]];
$items=workspace_trip_services_client_items(['BK'=>'38000','BJ'=>'0','BG'=>'1500'],['segments'=>[]],
    ['client:BE'=>[['days'=>2,'rate'=>250000]]],$charges,230000,[]);
if ($items!==['BF'=>500000,'BG'=>150000,'BJ'=>0,'BK'=>4230000] ||
    workspace_trip_services_client_items(['BK'=>'38000'],null,[],$charges,230000,[])!==null) {
    throw new RuntimeException('Client itemization must use storage overrides, explicit zero, discount and commission');
}
foreach (['2026-12-07','2026-12-10','2026-12-13'] as $date) {
    [$from,$to]=workspace_analytics_week(new DateTimeImmutable($date,new DateTimeZone('Europe/Moscow')));
    if ($from->format('Y-m-d')!=='2026-12-07' || $to->format('Y-m-d')!=='2026-12-13') {
        throw new RuntimeException('Any selected day must cover the whole Monday–Sunday week');
    }
}
[$from,$to]=workspace_analytics_week(new DateTimeImmutable('2027-01-01',new DateTimeZone('Europe/Moscow')));
if ($from->format('Y-m-d')!=='2026-12-28' || $to->format('Y-m-d')!=='2027-01-03') {
    throw new RuntimeException('The week must continue through Sunday across a year boundary');
}
if (workspace_analytics_adjacent_weeks($start)!==['previous'=>'2026-11-30','next'=>'2026-12-14'] ||
    workspace_analytics_adjacent_weeks($from)!==['previous'=>'2026-12-21','next'=>'2027-01-04']) {
    throw new RuntimeException('Week navigation must move between calendar Mondays');
}
[$firstWeek]=workspace_analytics_week(new DateTimeImmutable('2000-01-01',new DateTimeZone('Europe/Moscow')));
[$lastWeek]=workspace_analytics_week(new DateTimeImmutable('2099-12-31',new DateTimeZone('Europe/Moscow')));
if (workspace_analytics_adjacent_weeks($firstWeek)!==['previous'=>null,'next'=>'2000-01-03'] ||
    workspace_analytics_adjacent_weeks($firstWeek->modify('+1 week'))['previous']!=='2000-01-01' ||
    workspace_analytics_adjacent_weeks($lastWeek)['next']!==null) {
    throw new RuntimeException('Week navigation must stay within the report date range');
}
$periodToday=new DateTimeImmutable('2026-12-25',workspace_activity_moscow());
$firstLoading='2026-12-09';
$firstMonth=workspace_analytics_period(['analyticsPeriod'=>'month'],$periodToday,null,$firstLoading);
if ($firstMonth['from']!==$firstLoading || $firstMonth['to']!=='2026-12-25' ||
    $firstMonth['presets']!==['week'=>'2026-12-25','month'=>'2026-12-25','twoMonths'=>null,'quarter'=>null] ||
    $firstMonth['weeks']!==['previous'=>null,'next'=>null] ||
    workspace_analytics_period([],$periodToday,null,null)['presets']['month']!==null) {
    throw new RuntimeException('Calendar periods need coverage of their first month and stop today in Moscow');
}
$january=$periodToday->modify('2027-01-03');
$twoMonths=workspace_analytics_period(['analyticsPeriod'=>'twoMonths'],$january,null,$firstLoading);
if ($twoMonths['from']!==$firstLoading || $twoMonths['to']!=='2027-01-03' ||
    $twoMonths['presets']['twoMonths']!=='2027-01-03' || $twoMonths['presets']['quarter']!=='2027-01-03' ||
    workspace_analytics_period(['analyticsPeriod'=>'quarter'],$january,null,$firstLoading)['from']!=='2027-01-01') {
    throw new RuntimeException('January includes December for the two-month preset and starts a fresh calendar quarter');
}
$leapToday=new DateTimeImmutable('2028-03-31',workspace_activity_moscow());
foreach ([
    ['month','2028-03-31','2028-03-01','2028-03-31','2028-02-01','2028-02-29'],
    ['quarter','2028-03-31','2028-01-01','2028-03-31','2027-10-01','2027-12-31'],
    ['twoMonths','2028-01-31','2027-12-01','2028-01-31','2027-10-01','2027-11-30'],
    ['custom','2028-03-01','2028-03-01','2028-03-02','2028-02-28','2028-02-29'],
    ['custom','2028-01-01','2028-01-01','2028-01-01','2027-12-31','2027-12-31'],
] as [$mode,$anchor,$startDate,$endDate,$previousDate,$previousEnd]) {
    $request=['analyticsPeriod'=>$mode,'date'=>$anchor,'analyticsTo'=>$endDate];
    $window=workspace_analytics_period($request,$leapToday,null,$firstLoading);
    $previous=workspace_analytics_period(['analyticsPeriod'=>$mode,'date'=>$window['weeks']['previous'],
        'analyticsTo'=>$window['weeks']['previousTo']??null],$leapToday,null,$firstLoading);
    $returned=workspace_analytics_period(['analyticsPeriod'=>$mode,'date'=>$previous['weeks']['next'],
        'analyticsTo'=>$previous['weeks']['nextTo']??null],$leapToday,null,$firstLoading);
    if ([$window['from'],$window['to'],$previous['from'],$previous['to'],$returned['from'],$returned['to']]!==
        [$startDate,$endDate,$previousDate,$previousEnd,$startDate,$endDate]) {
        throw new RuntimeException('Calendar arrows must round-trip without date overflow: '.$mode.' '.$anchor);
    }
}
foreach ([
    ['analyticsPeriod'=>'twoMonths'],['analyticsPeriod'=>'quarter'],['analyticsPeriod'=>'halfYear'],
    ['analyticsPeriod'=>'custom','date'=>'2026-12-10','analyticsTo'=>'2026-12-09'],
    ['analyticsPeriod'=>'custom','date'=>'2026-12-10'],
    ['analyticsPeriod'=>'custom','analyticsTo'=>'2026-12-25'],
    ['analyticsPeriod'=>'custom','date'=>'2027-02-29','analyticsTo'=>'2027-03-01'],
    ['analyticsPeriod'=>'custom','date'=>'2026-12-10','analyticsTo'=>['2026-12-11']],
] as $invalidPeriod) {
    try {
        workspace_analytics_period($invalidPeriod,$periodToday,null,$firstLoading);
        throw new RuntimeException('Invalid period must be rejected');
    } catch (ApiError $error) {
        if ($error->httpStatus!==422) throw $error;
    }
}
$switchQuery=['analyticsPeriod'=>'quarter','date'=>'2026-12-25','analyticsFrom'=>'2026-10-01','analyticsTo'=>'2026-12-25'];
$switched=workspace_analytics_period_for_report($switchQuery,$periodToday,null,$firstLoading,
    workspace_analytics_period($switchQuery,$periodToday));
if ($switched['analyticsPeriod']!=='custom' || $switched['from']!=='2026-10-01' || $switched['to']!=='2026-12-25') {
    throw new RuntimeException('Switching to a newer report keeps the displayed calendar range');
}
$partial=workspace_analytics_period(['analyticsPeriod'=>'month','date'=>'2026-12-31'],
    $periodToday->modify('2027-01-03'),null,$firstLoading);
if ($partial['from']!==$firstLoading || $partial['to']!=='2026-12-31' || $partial['weeks']['next']!=='2027-01-01') {
    throw new RuntimeException('The first month becomes complete at midnight on 1 January');
}
$unavailable=workspace_analytics_period(['analyticsPeriod'=>'custom','date'=>'2000-01-01','analyticsTo'=>'2099-12-31'],
    $periodToday,null,null);
if (array_filter($unavailable['weeks']) || $unavailable['presets']['month']!==null) {
    throw new RuntimeException('Custom navigation cannot leave the supported date range even without source coverage');
}
// Keep the full week at either edge, but the adjacent week must intersect the available dates.
foreach ([
    ['2026-12-09','2026-12-07','2026-12-13',null,'2026-12-14'],
    ['2026-12-14','2026-12-14','2026-12-20','2026-12-07','2026-12-21'],
    ['2026-12-21','2026-12-21','2026-12-27','2026-12-14',null],
    ['2026-12-28','2026-12-28','2027-01-03','2026-12-21',null],
] as [$date,$first,$last,$prev,$next]) {
    $result=workspace_analytics_period(['date'=>$date],$periodToday,null,$firstLoading);
    if ($result['from']!==$first || $result['to']!==$last ||
        $result['weeks']!==['previous'=>$prev,'next'=>$next]) {
        throw new RuntimeException('Adjacent weeks must stay within the coverage, including partial weeks: '.$date);
    }
}
// №149: neither endpoint of a shifted custom window may leave visible dates.
foreach ([
    ['2026-12-09','2026-12-25',null,null,null,null],
    ['2026-12-10','2026-12-11',null,null,'2026-12-12','2026-12-13'],
    ['2026-12-11','2026-12-12','2026-12-09','2026-12-10','2026-12-13','2026-12-14'],
    ['2026-12-22','2026-12-23','2026-12-20','2026-12-21','2026-12-24','2026-12-25'],
    ['2026-12-23','2026-12-24','2026-12-21','2026-12-22',null,null],
    ['2026-12-26','2026-12-27',null,null,null,null],
    ['2026-10-01','2026-12-25',null,null,null,null],
] as [$first,$last,$prev,$prevEnd,$next,$nextEnd]) {
    $result=workspace_analytics_period(['date'=>$first,'analyticsPeriod'=>'custom','analyticsTo'=>$last],
        $periodToday,null,$firstLoading);
    if ($result['from']!==$first || $result['to']!==$last ||
        $result['weeks']!==['previous'=>$prev,'previousTo'=>$prevEnd,'next'=>$next,'nextTo'=>$nextEnd]) {
        throw new RuntimeException('Adjacent custom ranges must fit inside the whole available history: '.$first.' / '.$last);
    }
}
$otherPeriod=workspace_analytics_diadoc_reviews([],'2026-12-25',weekly:false)['detail'];
if (str_contains($otherPeriod['note'],'Неделя') || str_contains($otherPeriod['emptyMessage'],'недел')) {
    throw new RuntimeException('Diadoc report notes must match the selected date range');
}
$carrierPeriod=workspace_analytics_carriers($eligibleFreight,null,false);
if ($carrierPeriod['footer'][0]!=='Итого за период' || array_slice($carrierPeriod['footer'],1)!==array_slice($carriers['footer'],1)
    || $carrierPeriod['rows']!==$carriers['rows'] || str_contains($carrierPeriod['note'],'недел')) {
    throw new RuntimeException('Carrier metrics and drilldowns must use the entire selected period');
}
$activity=workspace_analytics_activity_table('Время работы',['Сотрудник','Отдел'],
    [['Сотрудник 1','Логистика',30,20,10,2],['Сотрудник 2','Логистика',10,0,10,0]],'',2);
if ($activity['footer']!==['Итого','',40,20,20,2] || $activity['durationColumns']!==[2,3,4]) {
    throw new RuntimeException('Activity table totals must separate viewing time, active time and operations');
}
if (workspace_analytics_department([WORKSPACE_INTERNATIONAL_SENIOR_MANAGER])!=='Международные перевозки' ||
    workspace_analytics_department(['unknown-role'])!=='Отдел не назначен') {
    throw new RuntimeException('Employees with the international manager role must have their own analytics department');
}
$person=static fn(int $id,int $n): array=>['userId'=>$id,'name'=>'Одинаковое имя','totalSeconds'=>$n*10,
    'readingSeconds'=>$n*3,'activeSeconds'=>$n*7,'operations'=>$n];
$people=workspace_analytics_activity_accounts([$person(8,3),$person(4,4),$person(3,5),$person(9,8)],[4],[3,8]);
$grouped=workspace_analytics_activity_groups(['Отдел логистики'=>[$people[0]],'Диспетчеры'=>[$people[1]]],'','Сотрудники · день');
if (array_column($people,'userId')!==[3,9] || $people[0]['sourceIds']!==[8,3] ||
    $grouped['title']!=='Сотрудники · день' ||
    $grouped['rowGroups'][0]['footer']!==['Итого · сотрудников: 1',80,24,56,8] ||
    $grouped['footer']!==['Общий итог · сотрудников: 2',160,48,112,16] ||
    workspace_analytics_department(['logist','dispatcher'])!=='Диспетчеры') {
    throw new RuntimeException('Activity must exclude and merge only configured IDs and count dispatcher accounts once');
}
$future=workspace_trip_today()->modify('monday next week');
$futureWeek=workspace_analytics_activity_week($future,$future->modify('+6 days'),0,[],[])['detail'];
if (workspace_analytics_activity_hours([3,8],$future,$future->modify('+1 day'),0)!==[]) {
    throw new RuntimeException('An employee drill-down forwards account IDs as lists even when no activity is recorded');
}
if (count($futureWeek['rows'])!==7 || $futureWeek['rows'][0][0]['query']!==['activityDate'=>$future->format('Y-m-d')] ||
    $futureWeek['rows'][6][1]!==null || $futureWeek['footer']!==['Итого за неделю',null,null,null,null,null]) {
    throw new RuntimeException('An empty activity week must keep days selectable and show unknown totals');
}
$groups=[['title'=>'Отдел','count'=>3,'footer'=>['Итого',100]]];
if (workspace_analytics_activity_page_groups($groups,0,2)!==[['title'=>'Отдел','count'=>2]] ||
    workspace_analytics_activity_page_groups($groups,2,2)!==[['title'=>'Отдел','count'=>1,'footer'=>['Итого',100]]]) {
    throw new RuntimeException('A department subtotal must follow its final employee across pages');
}
$diadocFixture=require __DIR__.'/fixtures/diadoc_analytics_decisions.php';
$diadocDecisions=$diadocFixture(new DateTimeImmutable('2026-12-15',workspace_activity_moscow()));
$diadocDate=['document_date'=>'2026-12-09','transferred_at'=>'2026-12-14 21:00:00.000000'];
$diadocWeek=workspace_analytics_diadoc_reviews([
    ['state'=>'revoked']+$diadocDate+$diadocDecisions[1],
    $diadocDate+$diadocDecisions[0],
],'2026-12-15');
$diadocMenu=workspace_analytics_diadoc_reviews([
    ['state'=>'revoked']+$diadocDate+$diadocDecisions[1],
    array_replace($diadocDate,['transferred_at'=>'2026-12-14 08:00:00'])+$diadocDecisions[0],
], '2026-12-15',includeDetail:false);
if ($diadocMenu!==['count'=>2,'todayCount'=>1] ||
    workspace_analytics_diadoc_reviews([],'2026-12-15',includeDetail:false)!==['count'=>0,'todayCount'=>0]) {
    throw new RuntimeException('The navigation badge counts visible invoices by Moscow transfer day without building the detail table');
}
$diadocRows=$diadocWeek['detail']['rows'];
$diadocHeaders=$diadocWeek['detail']['headers'];
$diadocColumns=$diadocWeek['detail']['columnKeys'];
$diadocOldHeaders=array_replace($diadocHeaders,[0=>'Дата счёта']);
if ($diadocWeek['detail']['footer']!==[['text'=>'Итого · счетов: 2','statusTone'=>'positive'],'','','','','+299,97 ₽'] ||
    $diadocWeek['todayCount']!==2 ||
    $diadocHeaders!==['Передан','Счёт','Поставщик','Категория','Статус','Разница по счёту'] ||
    workspace_analytics_column_shape($diadocHeaders,$diadocColumns)!==workspace_analytics_column_shape($diadocOldHeaders,$diadocColumns) ||
    array_column($diadocRows,3)!==['Терминал','Перевозчик'] ||
    array_column(array_column($diadocRows,1),'text')!==['УЧ-43','УЧ-42'] ||
    $diadocRows[1][1]['query']!==['primary'=>'10042'] ||
    $diadocWeek['detail']['signedDifferenceColumns']!==[5] ||
    array_column($diadocRows,5)!==['−0,03 ₽','+300 ₽'] ||
    [$diadocRows[0][4]['text'],$diadocRows[0][4]['statusTone']]!==['Аннулирован','positive'] ||
    [$diadocRows[1][4]['text'],$diadocRows[1][4]['statusTone']]!==['Согласован с расхождениями','negative'] ||
    $diadocRows[1][0]!=='15.12.2026' ||
    workspace_analytics_diadoc_reviews([],'2026-12-15')['detail']['rows']!==[]) {
    throw new RuntimeException('Diadoc must show the Moscow transfer day independently of the invoice date, status and total');
}
$diadocNegative=$diadocDate+$diadocDecisions[1];
$diadocPositive=$diadocNegative;
$diadocPositive['document_id']=10048;
$diadocPositive['comparison']['lines'][0]['incomingMinor']=999997;
$diadocPositive['comparison']['lines'][0]['differenceMinor']=-3;
$diadocNegativeFooter=workspace_analytics_diadoc_reviews([$diadocNegative],'2026-12-15')['detail']['footer'];
$diadocZeroFooter=workspace_analytics_diadoc_reviews([$diadocNegative,$diadocPositive],'2026-12-15')['detail']['footer'];
if ($diadocNegativeFooter[0]['statusTone']!=='negative' || $diadocNegativeFooter[5]!=='−0,03 ₽' ||
    $diadocZeroFooter[0]['statusTone']!==null || $diadocZeroFooter[5]!=='0 ₽') {
    throw new RuntimeException('The weekly difference footer uses the exact signed total and a neutral tone for zero');
}
$diadocPanelInvoice=$diadocDate+$diadocDecisions[0];
$diadocPanelInvoice['comparison']['lines'][]=[
    'trip'=>106,'recordId'=>200106,'service'=>'Доставка · другой перевозчик','key'=>'transport','compareOnly'=>true,
    'issue'=>'ИНН перевозчика не совпадает','incomingMinor'=>400000,'baseMinor'=>100000,'differenceMinor'=>300000,
];
$diadocPanel=workspace_analytics_diadoc_reviews([$diadocPanelInvoice],'2026-12-15',null,10042)['detail'];
$otherDiadocPanel=workspace_analytics_diadoc_reviews([$diadocDate+$diadocDecisions[0]],'2026-12-15',null,10043)['detail'];
if ($diadocPanel['title']!=='Услуги по счёту УЧ-42' ||
    $diadocPanel['headers']!==['Услуга','Рейс','По счёту','По рейсу','Разница'] ||
    array_column(array_column($diadocPanel['rows'],0),'text')!==
        ['Итого по реестру','Перевозка','Перевозка','Простой','Перевозка','Доставка · другой перевозчик'] ||
    array_column($diadocPanel['rows'],4)!==['+300 ₽','+300 ₽','−503 ₽','+503 ₽',null,null] ||
    array_slice($diadocPanel['rows'][5],1)!==[null,'4 000 ₽',null,null] ||
    $diadocPanel['footer'][4]!=='+300 ₽' || $otherDiadocPanel['rows']!==[] ||
    $otherDiadocPanel['emptyMessage']!=='Счёт недоступен в отчёте за эту неделю.') {
    throw new RuntimeException('Diadoc drill-down must show the selected invoice services, sharing the verified invoice total');
}
echo "Owner analytics coverage, original status, margin rule and Diadoc approvals passed\n";
