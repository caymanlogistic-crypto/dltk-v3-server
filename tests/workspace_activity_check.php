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
$seniorLogist = ['name'=>'Сотрудник Тест','roles'=>['directory_senior_logist'=>'Старший логист']];
$accounts = [
    11=>$seniorLogist,
    12=>$seniorLogist,
    13=>array_replace($seniorLogist,['name'=>'Другой Тест']),
    14=>array_replace($seniorLogist,['roles'=>['directory_senior_manager'=>'Старший менеджер']]),
    15=>array_replace($seniorLogist,['roles'=>$seniorLogist['roles']+['directory_analytics'=>'Аналитика']]),
];
activity_expect(workspace_activity_merged_accounts($accounts,'12, 11'),[12,11]);
activity_expect(workspace_activity_account_visible($seniorLogist),true);
activity_expect(workspace_activity_account_visible(['name'=>'Сотрудник Тест','roles'=>[]]),false);
activity_expect(workspace_activity_account_visible(['name'=>'Сотрудник Тест','roles'=>['head'=>'Руководитель']]),false);
foreach ([null,'11','11,11','11,13','11,14','11,15','11,16','11,999999999999999999999'] as $setting) {
    activity_expect(workspace_activity_merged_accounts($accounts,$setting),[]);
}

echo "Workspace activity checks passed.\n";
