<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

function billing_history_check(bool $ok,string $scenario): void {
    if (!$ok) throw new RuntimeException($scenario);
}

$box='QABC1234567';
$buyer='42000000-0000-4600-8000-000000000001';
$seller='42000000-0000-4600-8000-000000000002';
$contract='42000000-0000-4600-8000-000000000003';
$ref='42000000-0000-4600-8000-000000000004';
$ruble='42000000-0000-4600-8000-000000000007';
$invoice=['Ref_Key'=>$ref,'Контрагент_Key'=>$buyer,'Организация_Key'=>$seller,'ДоговорКонтрагента_Key'=>$contract,
    'ВалютаДокумента_Key'=>$ruble,'Date'=>'2026-12-17T10:00:00','Number'=>'QA-4242','СуммаВключаетНДС'=>false,'Posted'=>true,'DeletionMark'=>false,
    'Комментарий'=>'','Товары'=>[['Содержание'=>"Автоперевозка контейнера $box, дата загрузки 11.12.2026",
        'Сумма'=>28000.25,'СуммаНДС'=>6160.06]]];
$expected=[10=>[$ref=>['number'=>'QA-4242','date'=>'2026-12-17']]];
$target=[10=>['buyer'=>$buyer,'seller'=>$seller,'box'=>$box,'date'=>'2026-12-11','amounts'=>['X'=>3416031]]];
$byDate=[$box=>['2026-12-11'=>[10],'2026-12-01'=>[12]]];
$byBox=[$box=>[10,12]];
$match=static fn(array $invoices,array $boxes,array $dates,?string $group=null): array=>
    trip_billing_history_links_for_invoices($invoices,$target,$boxes,$dates,[$ruble=>true],$group);
billing_history_check($match([$invoice],$byBox,$byDate)===$expected,'Dated service identifies the correct occurrence');
billing_history_check(!$match([$invoice],$byBox,$byDate,'terminal'),'Transport lines cannot appear on the terminal tab');
$duplicates=[$box=>['2026-12-11'=>[10,12]]];
billing_history_check(!$match([$invoice],$byBox,$duplicates),'Two dates with one container cannot be resolved by amount');
$unresolved=[$box=>['2026-12-11'=>[10],''=>[12]]];
billing_history_check(!$match([$invoice],$byBox,$unresolved),'A repeated container without a single loading date keeps the link unresolved');
foreach (['11.12.2026–12.12.2026','11–12.12.2026','2026-12-11 / 2026-12-12','31.11.2026',''] as $uncertain) {
    billing_history_check(workspace_trip_single_date_key($uncertain)===null,'The historical index requires a single loading date');
}
billing_history_check(workspace_trip_date_key('11.12.2026–12.12.2026')==='2026-12-11','The display can still group ranges by the first day');
foreach (['11.12.2026','11.12.26','2026-12-11','111226',46367] as $single) {
    billing_history_check(workspace_trip_single_date_key($single)==='2026-12-11','Previously supported single dates still match');
}
$undated=$invoice;
$undated['Товары'][0]['Содержание']="Автоперевозка контейнера $box";
billing_history_check(!$match([$undated],$byBox,$byDate),'Archived occurrence counts for undated service');
billing_history_check($match([$undated],[$box=>[10]],$byDate)===$expected,'Unique undated occurrence and matching gross');
billing_history_check(!$match([$undated],[$box=>[10]],[$box=>[''=>[10]]]),'Date changed to a range between reads');
billing_history_check(!$match([$undated],[$box=>[10]],[$box=>['2026-12-12'=>[10]]]),'Exact date changed between reads');
$other=$invoice;
$other['Ref_Key']='42000000-0000-4600-8000-000000000005';
billing_history_check(!$match([$invoice,$other],$byBox,$byDate),'Two invoices for the same service are ambiguous');
foreach ([
    ['Контрагент_Key'=>$contract],
    ['ВалютаДокумента_Key'=>$contract],
    ['Организация_Key'=>$contract],
    ['Posted'=>false],
    ['DeletionMark'=>true],
    ['Комментарий'=>'ЛК ДЛТК · ТЕСТ · backup'],
    ['СуммаВключаетНДС'=>true],
    ['Date'=>'2026-12-10T00:00:00'],
] as $change) {
    billing_history_check(!$match([array_replace($invoice,$change)],$byBox,$byDate),'Reject the mismatched invoice');
}
$badDate=$invoice;
$badDate['Товары'][0]['Содержание'].=', дата загрузки 12.12.2026';
billing_history_check(!$match([$badDate],[$box=>[10]],$byDate),'Conflicting explicit dates do not use the undated fallback');
$iso=$invoice;
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки 2026-12-12";
billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'A different ISO loading date disqualifies even a unique container');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки 2026-12-11";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An exact ISO loading date resolves repeated containers');
foreach ([
    '11.12.2026–12.12.2026', '2026-12-11 / 2026-12-12', '11.12.2026 по 12.12.2026',
    '11.12.2026, 12.12.2026', '11.12.2026; 12.12.2026', '11.12.2026–12.12', '11.12.2026–12',
    '11.12.2026 до 12.12', "11.12.2026 –\n12.12", "11.12.2026\r\nдо\r\n12.12",
    '11.12.2026‑12.12', '10.12 до 11.12.2026', '10.12, 11.12.2026', "11.12.2026\n12.12",
    '11.12.2026 (до 12.12)', '11.12.2026 до «12»',
    '11.12.2026 (до 12 декабря)', '11.12.2026 (до 12/12)', '11.12.2026 [вплоть до 12 декабря]',
    '11.12.2026 (не позднее 12 декабря)', '11.12.2026 (– 12 декабря)',
    '11.12.2026, до 12 декабря', '11.12.2026, (до 12 декабря)', "11.12.2026,\nдо 12 декабря",
    '11.12.2026; до 12/12', '11.12.2026: не позже 12 декабря', '11.12.2026 … 12 декабря',
    '11.12.2026 либо 12 декабря', '11.12.2026, ориентировочно до 12 декабря',
    '11.12.2026, предварительно по 12 дек.', '11.12.2026, при переносе 12/12',
    '11.12.2026, ожидается до 12 декабря', '11.12.2026, возможен перенос на 12 / 12',
    '11.12.2026, перенос на 12-е декабря', '11.12.2026, доставка ранее 12-го декабря',
    '11.12.2026, адрес доставки: ул. 8 Марта, д. 4; возможен перенос на 12-е декабря',
    "11.12.2026, адрес доставки: ул. 8 Марта, д. 4\nПеренос возможен на 12 / 12",
] as $range) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки $range";
    billing_history_check(!$match([$iso],$byBox,$byDate),'A loading date range must not select a trip: '.$range);
    billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'An explicit interval cannot use the unique-container fallback');
}

foreach (['12.12.2026–13.12.2026','12–13.12.2026','12.12.2026–13.12','12.12.2026 по маршруту'] as $range) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: склад, $range";
    billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'An unresolved transport date cannot use the undated fallback');
}
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: ул. Тестовая, д. 4, 11.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An exact route date remains valid after an address number');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: ул. 8 Марта, 11.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'The exact date still works after a street name containing a month');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки 11.12.2026, доставка до склада";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'Range words inside a separate description are not adjacent to the loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки 11.12.2026, адрес доставки: ул. 8 Марта, д. 4";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A named street after the explicit loading date belongs to the address');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки 11.12.2026, адрес: 8 Марта, д. 4";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A labelled address may omit the word street');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: склад, 11.12 до 12.12";
billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'A route with two shortened dates does not use the undated fallback');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата загрузки:\n11.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A single exact loading date may wrap to the next line');
billing_history_check(trip_billing_history_loading_date("Хранение контейнера $box с 11.12.2026 до 12.12",'BF')===null,
    'A period of storage without a loading marker remains a storage period');
$storage=$invoice;
$storage['Товары'][0]['Содержание']="Хранение контейнера $box, дата загрузки 11.12.2026 (до 12 декабря)";
$storageTarget=$target;
$storageTarget[10]['amounts']=['BF'=>3416031];
billing_history_check(!trip_billing_history_links_for_invoices([$storage],$storageTarget,[$box=>[10]],$byDate,[$ruble=>true],null),
    'An explicit range in a storage invoice cannot confirm a loading date');
$duplicateLine=$invoice;
$duplicateLine['Товары'][]=$invoice['Товары'][0];
billing_history_check(!$match([$duplicateLine],$byBox,$byDate),'Duplicate service lines on one invoice are ambiguous');
billing_history_check(trip_billing_days_to_invoice('2026-12-17',['2026-12-14'])===3,'Days are calculated from the recorded delivery');
billing_history_check(trip_billing_days_to_invoice('2026-12-17',[])===null,'Missing delivery history leaves a blank');
echo "Archived customer invoice matching and ambiguity checks passed.\n";
