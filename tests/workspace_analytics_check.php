<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceAnalytics.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceActivity.php';

if (workspace_analytics_status('УНВ','Сдан',false)!=='Сдан · исходный статус' ||
    workspace_analytics_status('УНВ','Сдан',true)!=='УНВ' ||
    workspace_analytics_status('УНВ','УНВ',false)!=='УНВ') {
    throw new RuntimeException('Analytics must preserve active status edits and recognize the original delivered status');
}
$trips=[
    ['done'=>true,'freight'=>250000,'terminal'=>null,'amounts'=>['X'=>1000000,'Y'=>750000,'DC'=>null,'DD'=>120000,'BF'=>20000]],
    ['done'=>true,'freight'=>null,'terminal'=>-25000,'amounts'=>['X'=>500000,'Y'=>null,'DC'=>200000,'DD'=>225000,'BF'=>0]],
    ['done'=>false,'freight'=>900000,'terminal'=>null,'amounts'=>['X'=>900000,'Y'=>0,'DC'=>null,'DD'=>null,'BF'=>null]],
];
$totals=workspace_analytics_totals($trips);
if ($totals['income']!==2100000 || $totals['cost']!==975000 || $totals['margin']!==1125000 ||
    $totals['freightCount']!==2 || $totals['terminalCount']!==1 || $totals['terminalCost']!==345000 || $totals['done']!==2) {
    throw new RuntimeException('Loading-day totals include known pairs regardless of status, while retaining known terminal expenses');
}
$carrierTrips=[];
foreach ($trips as $index=>$trip) {
    $carrierTrips[]=$trip+['id'=>$index+10,'row'=>$index+10,'date'=>'2026-12-07','archive'=>false,
        'values'=>['S'=>$index===2 ? '' : 'Тестовый перевозчик']];
}
$carriers=workspace_analytics_carriers($carrierTrips,null);
$carrierDetail=workspace_analytics_carriers($carrierTrips,'Тестовый перевозчик');
if ($carriers['rows'][0][0]['query']!==['primary'=>'Тестовый перевозчик'] ||
    $carriers['rows'][0][1]!==2 || $carriers['rows'][0][4]!==1 ||
    $carriers['rows'][0][7]!==workspace_analytics_money(250000) ||
    $carriers['rows'][0][8]!==workspace_analytics_rate(250000,1000000) ||
    $carriers['rows'][1][0]['query']!==['primary'=>''] ||
    $carriers['rows'][1][6]!==workspace_analytics_money(0) ||
    $carriers['footer'][8]!==workspace_analytics_rate(1150000,1900000) ||
    $carrierDetail['rows'][1][5]!==workspace_analytics_money(500000) || $carrierDetail['rows'][1][6]!==null ||
    array_slice($carrierDetail['footer'],5)!==array_slice($carriers['rows'][0],5,3)) {
    throw new RuntimeException('Carrier workload and margin must use the same cohort and preserve partial amounts in the trip list');
}
$record=['trip_date'=>wjson('07.12.26'),'placement'=>'2026-12-06','blank_values'=>null,'has_reference'=>false];
if (workspace_analytics_loading_group($record)!=='2026-12-06' ||
    workspace_analytics_loading_group(array_replace($record,['trip_date'=>null]))!=='2026-12-06' ||
    workspace_analytics_loading_group(array_replace($record,['placement'=>null]))!=='2026-12-07' ||
    workspace_analytics_loading_group(array_replace($record,['placement'=>'undated']))!==null ||
    workspace_analytics_loading_group(array_replace($record,['blank_values'=>wjson(['F'=>'07.12.26','tripIntentionalBlank'=>true])]))!==null ||
    workspace_analytics_loading_group(array_replace($record,['blank_values'=>wjson(['B'=>'Учебный клиент','tripIntentionalBlank'=>true])]))!=='2026-12-06') {
    throw new RuntimeException('Analytics must use the visible Vitrine day, including placements overriding F, and skip empty placeholders');
}
$start=new DateTimeImmutable('2026-12-07',new DateTimeZone('Europe/Moscow'));
$end=$start->modify('+6 days');
$undelivered=[$trips[2]+['date'=>'2026-12-08','values'=>['B'=>'Учебный клиент']]];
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
if (count($week['rows'])!==7 || $week['rows'][0][0]['query']!==['loadingDay'=>'2026-12-07'] ||
    $week['rows'][0][1]!==0 || $week['rows'][1][1]!==1 ||
    $week['rows'][1][3]!==workspace_analytics_money(900000) || $week['rows'][1][4]!==workspace_analytics_money(0) ||
    $week['footer'][1]!==1 || $week['footer'][5]!==workspace_analytics_money(900000) ||
    workspace_analytics_loading_week($start,$end,[],workspace_analytics_totals([]))['rows']!==[]) {
    throw new RuntimeException('The weekly table shows seven loading days and matching totals even with no delivered trips');
}
$logistTrips=array_map(static fn(array $trip): array=>array_replace($trip,['values'=>['AM'=>'Учебный логист']]),$carrierTrips);
$logists=workspace_analytics_business_table('logists',$logistTrips,null,null);
$logistCarriers=workspace_analytics_business_table('logists',$logistTrips,'Учебный логист',null);
$logistTotals=[3,2,workspace_analytics_money(1150000),workspace_analytics_money(575000),$carriers['footer'][8]];
if ($logists['headers']!==['Логист','Всего рейсов','С обеими ставками','Маржа перевозки',
        'Маржа на рассчитанный рейс','Маржа перевозки, %'] ||
    $logistCarriers['headers']!==['Перевозчик',...array_slice($logists['headers'],1)] ||
    array_slice($logists['rows'][0],1)!==$logistTotals || $logists['footer']!==['Итого',...$logistTotals] ||
    $logistCarriers['footer']!==$logists['footer'] ||
    workspace_analytics_business_metrics([$trips[1]],'freight')!==[1,0,null,null,null] ||
    workspace_analytics_money_totals([[null,0],[null,-50]],2)!==[null,workspace_analytics_money(-50)]) {
    throw new RuntimeException('Logist tables must show freight margin rate from the same paired rates as carriers');
}
$terminalTrip=static function(int $id,string $placement,?int $income,?int $expense): array {
    return ['id'=>$id,'row'=>$id,'date'=>'2026-12-07','archive'=>false,'done'=>false,'freight'=>null,
        'terminal'=>$income===null || $expense===null ? null : $income-$expense,
        'values'=>['E'=>$placement,'DC'=>'','DD'=>''],
        'amounts'=>['X'=>null,'Y'=>null,'DC'=>$income,'DD'=>$expense,'BF'=>null]];
};
$terminalTrips=[
    $terminalTrip(10,'Селятино (Д)',100000,70000),
    $terminalTrip(11,'Селятино (Д)',null,null),
    $terminalTrip(12,'Ворсино (Д)',0,null),
    $terminalTrip(13,'Селятино',200000,100000),
    $terminalTrip(14,'',300000,150000),
];
$terminalReport=workspace_analytics_terminal_table($terminalTrips,null);
$terminalSelected=workspace_analytics_terminal_table($terminalTrips,'Селятино (Д)');
if (array_column($terminalReport['rows'],5)!==['Рассчитано','Нет расчёта ТО','Нет суммы терминалу'] ||
    array_slice($terminalReport['rows'][1],6)!==[null,null,null] ||
    $terminalReport['rows'][2][6]!==workspace_analytics_money(0) ||
    $terminalReport['footer'][0]!=='Итого · рейсов: 3' || $terminalReport['footer'][5]!=='1 с обеими суммами' ||
    array_slice($terminalReport['footer'],6)!==array_map('workspace_analytics_money',[100000,70000,30000]) ||
    count($terminalSelected['rows'])!==2 || workspace_analytics_terminal_table($terminalTrips,'Селятино')['rows']!==[]) {
    throw new RuntimeException('Terminal economics must retain incomplete (Д) trips and total only eligible placements');
}
$unknownTerminal=['terminal'=>null,'amounts'=>['DC'=>null,'DD'=>null],'values'=>['DC'=>'','DD'=>'']];
foreach ([''=>'Постановка не указана','Учебный терминал'=>'Постановка без «(Д)»',
    'Учебный терминал (Д)'=>'Нет расчёта ТО'] as $label=>$expected) {
    $trip=$unknownTerminal;
    $trip['values']['E']=$label;
    if (workspace_analytics_terminal_status($trip)!==$expected) {
        throw new RuntimeException('Terminal rows must explain why charges are unavailable');
    }
}
if (workspace_margin_rule_minimum(7800050,['rubles'=>5000,'basis'=>1000])!==780005 ||
    workspace_margin_rule_minimum(7800051,['rubles'=>5000,'basis'=>1000])!==780006) {
    throw new RuntimeException('Analytics and active enforcement must use the same rounding for the minimum margin');
}
$marginRules=[
    ['starts'=>'2027-01-01','value'=>wjson(['rubles'=>7000,'basis'=>1200])],
    ['starts'=>'2026-11-01','value'=>wjson(['rubles'=>5000,'basis'=>1000])],
];
$atLimit=['X'=>'78 000,51','Y'=>'70 200,45'];
if (workspace_trip_margin_color($marginRules,'2026-12-08',$atLimit)!=='green' ||
    workspace_trip_margin_color($marginRules,'2026-12-08',['X'=>'78 000,51','Y'=>'70 200,46'])!=='red' ||
    workspace_trip_margin_color($marginRules,'2027-01-01',$atLimit)!=='red' ||
    workspace_trip_margin_color($marginRules,'2026-10-31',$atLimit)!=='' ||
    workspace_trip_margin_color($marginRules,'2026-12-08',['X'=>'78 000,51'])!=='') {
    throw new RuntimeException('Margin color must use the effective rule, precise boundary and complete amounts');
}
$individual=['clientId'=>15,'rubles'=>5000,'basis'=>1000,'cutoff'=>70000,'aboveBasis'=>1200,'aboveRubles'=>0];
$rules=[
    ['starts'=>'2027-01-01','value'=>wjson(['rubles'=>7000,'basis'=>900])],
    ['starts'=>'2026-12-01','value'=>wjson($individual)],
    $marginRules[1],
];
if (workspace_margin_rule_minimum(7000000,$individual)!==700000 ||
    workspace_margin_rule_minimum(7000001,$individual)!==840001 ||
    workspace_margin_rule_for_date($rules,'2027-01-01',15)['starts']!=='2026-12-01' ||
    workspace_margin_rule_for_date($rules,'2027-01-01',16)['starts']!=='2027-01-01' ||
    workspace_margin_rule_for_date($rules,'2026-11-30',15)['starts']!=='2026-11-01') {
    throw new RuntimeException('Applicable individual rule takes precedence, with date fallback and an inclusive lower tier');
}
$marginCases=[
    [['B'=>'12'],7000000,840000],
    [['C'=>'5 000'],8500000,500000],
    [[],7000000,0],
    [['C'=>'5 000','E'=>'70 000','F'=>'12'],7000000,500000],
    [['C'=>'5 000','E'=>'70 000','F'=>'12'],7000001,840001],
    [['B'=>'10','E'=>'70 000','G'=>'7 000'],7000001,700000],
    [['B'=>'10','E'=>'70 000'],7000001,0],
    [['E'=>'70 000','G'=>'7 000'],7000000,0],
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
echo "Owner analytics coverage, original status and margin rule passed\n";
