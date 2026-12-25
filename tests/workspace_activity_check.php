<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/WorkspaceActivity.php';

function activity_expect(mixed $actual,mixed $expected): void {
    if ($actual !== $expected) throw new RuntimeException(var_export([$actual,$expected],true));
}

$start = 1800000000;
$second = static fn(int $s): string => dechex(1 << $s);
$now = $start+15;
$since = $start+3;
activity_expect(workspace_activity_time_rows(['minutes'=>[[$start,'7fff','70']]],$now,$since),
    [[$start,0x7f88,0x70]]);
activity_expect(workspace_activity_time_rows(['minutes'=>[
    [$start+60,'1','1'], [$start-420,'f','1'], [$start,$second(15),'0'],
]],$now,$since),[]);
activity_expect(workspace_activity_time_rows(['minutes'=>[
    [$start+60,'0','1'], [$start,'800000000000000','0'],
]],$start+61,$start),[[$start,1<<59,0],[$start+60,0,1]]);

foreach ([['userId'=>2,'minutes'=>[]], ['minutes'=>[[$start,'g','0']]]] as $bad) {
    try {
        workspace_activity_time_rows($bad,$now,$since);
        throw new RuntimeException('Invalid payload accepted');
    } catch (ApiError $error) {
        activity_expect($error->publicCode,'invalid_activity');
    }
}

$utc = new DateTimeImmutable('2026-12-02T22:00:00Z');
[$day,$from,$to] = workspace_activity_period(null,'day',$utc);
activity_expect($day->format('Y-m-d'),'2026-12-03');
activity_expect($from->getTimestamp(),(new DateTimeImmutable('2026-12-02T21:00:00Z'))->getTimestamp());
activity_expect($to->format('Y-m-d'),'2026-12-04');
[, $from,$to] = workspace_activity_period('2026-12-03','week',$utc);
activity_expect([$from->format('Y-m-d'),$to->format('Y-m-d')],['2026-11-30','2026-12-07']);
foreach (['2026-02-31','2026-12-04'] as $date) {
    try {
        workspace_activity_period($date,'day',$utc);
        throw new RuntimeException('Invalid date accepted');
    } catch (ApiError $error) {
        activity_expect($error->publicCode,'invalid_date');
    }
}
$fingerprint = hash('sha256',"first@example.test\nsecond@example.test");
$accounts = [
    21=>['name'=>'Сотрудник Тест','login'=>'second@example.test'],
    22=>['name'=>'Однофамилец Тест','login'=>'other@example.test'],
    23=>['name'=>'Однофамилец Тест','login'=>'different@example.test'],
    24=>['name'=>'Сотрудник Тест','login'=>'first@example.test'],
    25=>['name'=>'Сотрудник Тест','login'=>'third@example.test'],
];
activity_expect(workspace_activity_merged_accounts($accounts,$fingerprint),[21,24]);
activity_expect(workspace_activity_merged_accounts($accounts),[]);
$accounts[24]['login'] = 'another@example.test';
activity_expect(workspace_activity_merged_accounts($accounts,$fingerprint),[]);

activity_expect(workspace_activity_group(['directory_senior_manager'=>'Старший менеджер']),'managers');
activity_expect(workspace_activity_group(['directory_senior_logist'=>'Старший логист']),'logists');
activity_expect(workspace_activity_group(['dispatcher'=>'Диспетчер']),'dispatchers');
activity_expect(workspace_activity_account_visible(['name'=>'Сотрудник Тест','roles'=>[]]),false);
activity_expect(workspace_activity_account_visible(['name'=>'Сотрудник Тест','roles'=>['directory_analytics'=>'Аналитика']]),false);
activity_expect(workspace_activity_account_visible(['name'=>'Сотрудник Тест','roles'=>['manager'=>'Менеджер']]),true);


// 29 February in Moscow. The API has inclusive dates, unlike the exclusive SQL upper bound.
$leapNow=new DateTimeImmutable('2028-02-28T21:15:00Z');
$coverage='2027-10-12';
foreach ([
    ['month','2028-02-01','2028-02-29','2028-01-01'],
    ['twoMonths','2028-01-01','2028-02-29','2027-12-01'],
    ['quarter','2028-01-01','2028-02-29','2027-10-12'],
    ['week','2028-02-28','2028-03-05','2028-02-21'],
    ['day','2028-02-29','2028-02-29','2028-02-28'],
] as [$mode,$startKey,$endKey,$previous]) {
    [$selected,$from,$until,$report]=workspace_activity_period(null,$mode,$leapNow,$coverage);
    activity_expect([$report['analyticsPeriod'],$report['from'],$report['to'],$report['weeks']['previous'],
        $report['weeks']['next']],[$mode,$startKey,$endKey,$previous,null]);
    activity_expect($selected->format('Y-m-d'),'2028-02-29');
    activity_expect($from->format('Y-m-d H:i P'),$startKey.' 00:00 +03:00');
    activity_expect($until->modify('-1 second')->format('Y-m-d H:i:s P'),$endKey.' 23:59:59 +03:00');
}
[, , ,$past]=workspace_activity_period('2027-12-31','quarter',$leapNow,$coverage);
activity_expect([$past['from'],$past['to'],$past['weeks']['previous'],$past['weeks']['next']],
    [$coverage,'2027-12-31',null,'2028-01-01']);
[, , ,$range]=workspace_activity_period('2027-12-30','custom',$leapNow,$coverage,'2028-01-01');
activity_expect([$range['weeks']['previous'],$range['weeks']['previousTo'],$range['weeks']['next'],$range['weeks']['nextTo']],
    ['2027-12-27','2027-12-29','2028-01-02','2028-01-04']);
[, , ,$short]=workspace_activity_period(null,'day',$leapNow,'2028-02-12');
activity_expect([$short['presets']['month'],$short['presets']['twoMonths'],$short['presets']['quarter']],
    ['2028-02-29',null,null]);
[, , ,$empty]=workspace_activity_period(null,'day',$leapNow,null);
activity_expect([$empty['presets']['month'],$empty['presets']['twoMonths'],$empty['presets']['quarter']],[null,null,null]);
[, , ,$firstDay]=workspace_activity_period('2028-02-12','day',$leapNow,'2028-02-12');
activity_expect($firstDay['weeks'],['previous'=>null,'next'=>'2028-02-13']);
[, , ,$partialWeek]=workspace_activity_period('2028-02-14','week',$leapNow,'2028-02-12');
activity_expect($partialWeek['weeks'],['previous'=>'2028-02-07','next'=>'2028-02-21']);
[, , ,$firstWeek]=workspace_activity_period('2028-02-12','week',$leapNow,'2028-02-12');
activity_expect($firstWeek['weeks'],['previous'=>null,'next'=>'2028-02-14']);
[, , ,$limits]=workspace_activity_period('2028-02-12','custom',$leapNow,'2028-02-12','2028-02-29');
activity_expect(array_filter($limits['weeks']),[]);
foreach ([['2028-02-28','custom','2028-03-01','invalid_date'],['2028-02-26','custom','2028-02-25','analytics_range'],
    ['2027-10-05','twoMonths',null,'analytics_date'],['2028-02-29','bad',null,'analytics_period'],
    ['2028-03-01','month',null,'invalid_date']] as [$date,$mode,$last,$expectedCode]) {
    try {
        workspace_activity_period($date,$mode,$leapNow,$coverage,$last);
        throw new RuntimeException('Invalid activity period accepted');
    } catch (ApiError $error) {
        activity_expect($error->publicCode,$expectedCode);
    }
}
echo "Workspace activity checks passed.\n";
