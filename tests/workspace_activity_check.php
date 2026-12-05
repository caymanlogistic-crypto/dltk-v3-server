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

echo "Workspace activity checks passed.\n";
