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
foreach ([
    'погрузка 11.12.2026 или на следующий день', 'погрузка 11.12.2026, либо через два дня',
    'погрузка на следующей неделе', 'погрузка в начале месяца', 'погрузка на этой неделе',
    'погрузка через сутки', 'погрузка через неделю', 'погрузка в течение ближайшей недели', 'погрузка после выходных',
    'погрузка 11.12.2026, либо через сутки', 'погрузка 11.12.2026, либо через два рабочих дня',
    'погрузка 11.12.2026, выгрузка завтра и загрузка будет на следующей неделе',
    'погрузка 11.12.2026, выгрузка завтра и перенос погрузки на 13 декабря',
    'погрузка 11.12.2026, выгрузка завтра и перенесли срок загрузки на 13',
    'погрузка 11.12.2026, окно выгрузки 12.12.2026 и изменение срока погрузки на 13 декабря',
    'погрузка в декабре', 'маршрут: склад, на следующей неделе',
    'маршрут: склад, окно выгрузки, 11.12.2026', 'маршрут: склад, срок доставки, 11.12.2026',
    'маршрут: склад, выгрузка на терминале, 11.12.2026', 'маршрут: склад, дата не указана',
] as $uncertainDate) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, $uncertainDate";
    billing_history_check(trip_billing_history_loading_date($iso['Товары'][0]['Содержание'],'X')==='',
        'An unresolved or non-loading date must not become a loading date: '.$uncertainDate);
    billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'A unique container cannot confirm an alternative or unloading date');
    billing_history_check(!$match([$iso],$byBox,$byDate),'An alternative or unloading date cannot select a trip');
}
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата погрузки 11.12.2026, окно выгрузки 14:00–15:00";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An explicit loading date remains valid alongside an unloading clock window');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата погрузки 11.12.2026; срок оплаты: через два дня";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A separately labelled payment term does not make the loading date uncertain');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата погрузки 11.12.2026, выгрузка завтра";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A separately labelled unloading day does not change an explicit loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, окно выгрузки 12.12.2026 14:00–15:00";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A date inside an explicitly labelled unloading clause is not a second loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, срок оплаты до 17.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A dated payment deadline does not change the confirmed loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, окно выгрузки, 12.12.2026 14:00–15:00";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'Punctuation after an unloading label does not make it an anonymous date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, окно выгрузки перенесено на 13 декабря";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A rescheduled unloading window does not change the exact loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, окно выгрузки с 12.12.2026 по 13.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A separately labelled unloading interval does not change the exact loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, окно выгрузки перенесено с 12.12.2026 на 13.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'Two dates of a rescheduled unloading do not change the exact loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, окно выгрузки в 14:00 12.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A clock before a separately labelled unloading date is still part of the unloading');
$iso['Товары'][0]['Содержание'].='; возможна погрузка на следующей неделе';
billing_history_check(!$match([$iso],$byBox,$byDate),'A reference to unloading cannot hide a separate loading alternative');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: склад — терминал, 11.12.2026";
billing_history_check(!$match([$iso],$byBox,$byDate),'A date at the end of a route is not an explicit loading date');
billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'An unlabelled date cannot use the undated fallback');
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
    '11.12.2026, перенос на 12-е', '11.12.2026, срок загрузки перенесён на 12 число',
    '11.12.2026, перенос: на 12-е.', '11.12.2026, перенесли погрузку на 12-е.', '11.12.2026, возможно 12 число',
    '11.12.2026, интервал погрузки с 11 по 12', '11.12.2026, окно загрузки 11–12',
    '11.12.2026, с 11 по 12', '11.12.2026, возможная погрузка (11—12)',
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
foreach ([
    '11–12 декабря', 'с 11 декабря до 12 декабря', '11/12–12/12', '11 / 12 – 12 / 12',
    'ул. 8 Марта, д. 4, 11–12 декабря', 'ул. 8 Марта, д. 4/6, 11/12–12/12',
    "ул. 8 Марта, д. 4\n11–12 декабря", '12-е декабря', '12-е', '11/12/2026',
    'перенос: на 12-е.', 'доставка 12-го', 'доставка 12-го числа',
    'погрузка 11–12', 'погрузка с 11 по 12', 'ул. Тестовая, д. 4, погрузка 11–12',
    "погрузка:\n с 11 по 12", 'загрузка ориентировочно с 11 по 12', 'погрузка с понедельника по вторник',
    'погрузка (11–12)', 'погрузка запланирована с 11 по 12', 'интервал по погрузке: 11–12',
    'ул. Тестовая, д. 4/6, 11–12', 'с 11 по 12',
    'ул. 8 Марта, д. 4/6; (11–12)', 'ул. 8 Марта, д. 4/6: с 11 по 12', 'согласовали погрузку с 11 по 12',
    'период перевозки с 11 по 12', 'погрузка и вывоз с 11 по 12', 'погр. 11–12',
    'период автоперевозки 11–12', 'ориентир перевозки 11—12', 'погрузка и вывоз на 12',
] as $fragment) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: склад, $fragment";
    billing_history_check(trip_billing_history_loading_date($iso['Товары'][0]['Содержание'],'X')==='',
        'An unmarked partial date or range is uncertain: '.$fragment);
    billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'A unique container cannot confirm an unmarked range');
    billing_history_check(!$match([$iso],$byBox,$byDate),'An unmarked range cannot identify one of multiple trips');
}
foreach (['ул. 8 Марта, д. 4','улица 8 Марта, д. 4/6','ул. 9 Мая, дом 11 / 12, корп. 1/2',
    'в районе 12-го километра','ул. Тестовая, д. 11–12','заказ № 11-12','заявка №11/12','серия 11–12',
    'заказ № 2026/12/09','заказ № 2026 / 12 / 09','заявка № 14-99-26','ул. Тестовая, д. 4-6-26',
    'заявка № 2026/12/09 на вывоз контейнера','ул. 8 Марта, д. 4/6/2'] as $address) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: склад, $address";
    billing_history_check($match([$iso],[$box=>[10]],$byDate)===$expected,'An address without a loading date keeps the undated fallback');
    $iso['Товары'][0]['Содержание'].=', дата погрузки 11.12.2026';
    billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An address can accompany an explicit loading date');
}
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, перенос контейнера со склада";
billing_history_check($match([$iso],[$box=>[10]],$byDate)===$expected,'Moving a container is not a rescheduled loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A loading label without punctuation can identify a precise date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погр. 11.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'Abbreviated loading marker can identify a precise date');
foreach (['дата доставки 11.12.2026', 'доставка 11.12.2026', 'дата автодоставки 11.12.2026',
    'дата вывоза 11.12.2026', 'маршрут: склад, дата доставки, 11.12.2026',
    'маршрут: склад — терминал, дата заявки, 11.12.2026', 'маршрут: склад, дата неизвестного назначения, 11.12.2026',
    'маршрут: склад, дата: 11.12.2026', 'маршрут: склад, накладная от, 11.12.2026',
    'маршрут: склад — терминал, заявка №147 от, 11.12.2026', 'маршрут: склад, накладная №147 от, 11.12.2026',
    'маршрут: склад, транспортная заявка от, 11.12.2026', 'маршрут: склад, по заявке от, 11.12.2026',
    'дата заказа, маршрут: склад, 11.12.2026', 'маршрут: склад, дата заявки 9.12.2026',
    'маршрут: склад, 9.12.2026', 'маршрут: склад, 9.12.26', 'маршрут: склад, 11.1.2026',
    'маршрут: склад, 2026/12/09', 'маршрут: склад, 9 / 12 / 2026',
    'маршрут: склад, 09-12-2026', 'маршрут: склад, дата заявки 09122026',
    'маршрут: склад, дата согласования уточняется', 'маршрут: склад, датой заявки',
    'маршрут: склад, декабрь 2026', 'маршрут: склад, в декабре 2026',
    'маршрут: склад, заявка № 14-99-26 от 9.12.2026', 'маршрут: склад, заказ № 2026/12/09 от 09/12/2026',
    'маршрут: склад, ул. Тестовая, д. 4 — 11.12.2026', 'маршрут: склад, заказ №147 — 11.12.2026',
    'маршрут: склад, заказ №147-11.12.2026', 'маршрут: склад, д. 4 / 11.12.2026',
    'маршрут: склад, заказ №147 / 11122026', 'маршрут: склад, д. 4 / 11.12',
    'маршрут: склад, д. 4 / 11 декабря', 'маршрут: склад, заказ №147 / 11/12',
    'маршрут: склад, заказ №147 / 11-е число', 'маршрут: склад, заказ №147 / 11 число',
    'маршрут: склад, заказ №147 / 11 по 12', "маршрут: склад, заказ №147 / 11 –\n12",
    'маршрут: склад, заказ №147 / 11 (по 12)',
    'дата погрузки 11.12.2026, маршрут: склад, д. 4 / 12.12',
    'дата погрузки 11.12.2026, маршрут: склад, д. 4 / 12-е',
    "дата погрузки 11.12.2026, маршрут: склад, дом 4 / 12 –\n13",
    'дата погрузки 11.12.2026, маршрут: склад, д. 4 — 12122026',
    'дата погрузки 11.12.2026, маршрут: склад, ул. Тестовая, д. 4 — 12.12.2026'] as $otherDate) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, $otherDate";
    billing_history_check(!$match([$iso],$byBox,$byDate),'A non-loading date cannot identify a trip');
    billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'A non-loading date cannot use the undated fallback');
}
foreach (['по маршруту склад — терминал','до терминала','до терминала № 11–12',
    'по маршруту 11 — 12 декабря','ориентировочно'] as $index=>$suffix) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, погрузка 11.12.2026, $suffix";
    billing_history_check($match([$iso],$byBox,$byDate)===($index<3?$expected:[]),
        'A route continuation is not the same as a second date or approximate loading date: '.$suffix);
}
foreach (['20-футового контейнера','1 контейнера'] as $quantity) {
    $iso['Товары'][0]['Содержание']="Автоперевозка $quantity $box";
    billing_history_check($match([$iso],[$box=>[10]],$byDate)===$expected,'Size and quantity do not supply a date');
    $iso['Товары'][0]['Содержание'].=', погрузка 11.12.2026';
    billing_history_check($match([$iso],$byBox,$byDate)===$expected,'Size and quantity do not interfere with a precise loading date');
    $iso['Товары'][0]['Содержание'].=', заказ № 11–12; период перевозки с 11 по 12';
    billing_history_check(!$match([$iso],[$box=>[10]],$byDate),'A recognised order number does not hide a separate date range');
}
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата погрузки 11.12.2026, окно погрузки с 11:00 до 12:00";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'A clock window after an exact loading date does not make the date uncertain');
foreach (['11:00–12:00','(11:00–12:00)','до 12:00','предварительно 10:00','ориентировочно в 10:00',
    'предварительно в 10 часов'] as $timeWindow) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата погрузки 11.12.2026, $timeWindow";
    billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An unlabelled clock after a date is not a second date');
}
foreach (['дата заявки 10.12.2026','дата транспортной заявки 10.12.2026'] as $requestDate) {
    $iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, дата погрузки 11.12.2026, $requestDate";
    billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An explicitly labelled request date does not override the loading date');
}
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: склад, погрузка 11:00–12:00";
billing_history_check($match([$iso],[$box=>[10]],$byDate)===$expected,'A clock interval is not a loading date');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: ул. Тестовая, д. 4, дата погрузки 11.12.2026";
billing_history_check($match([$iso],$byBox,$byDate)===$expected,'An exact route date remains valid after an address number');
$iso['Товары'][0]['Содержание']="Автоперевозка контейнера $box, маршрут: ул. 8 Марта, дата погрузки 11.12.2026";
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
billing_history_check(trip_billing_history_loading_date("Хранение контейнера $box с 11 декабря до 12 декабря",'BF')===null,
    'Unmarked abbreviated dates are still valid for a storage period');
$storage=$invoice;
$storage['Товары'][0]['Содержание']="Хранение контейнера $box, дата загрузки 11.12.2026 (до 12 декабря)";
$storageTarget=$target;
$storageTarget[10]['amounts']=['BF'=>3416031];
billing_history_check(!trip_billing_history_links_for_invoices([$storage],$storageTarget,[$box=>[10]],$byDate,[$ruble=>true],null),
    'An explicit range in a storage invoice cannot confirm a loading date');
$storage['Товары'][0]['Содержание']="Хранение контейнера $box, погрузка с 11 по 12";
billing_history_check(!trip_billing_history_links_for_invoices([$storage],$storageTarget,[$box=>[10]],$byDate,[$ruble=>true],null),
    'A loading interval in a storage invoice is distinct from an ordinary storage period');
foreach (['интервал погрузки с 11 по 12','погрузка и вывоз с 11 по 12','погрузка на следующей неделе'] as $loadingInterval) {
    $storage['Товары'][0]['Содержание']="Хранение контейнера $box, $loadingInterval";
    billing_history_check(!trip_billing_history_links_for_invoices([$storage],$storageTarget,[$box=>[10]],$byDate,[$ruble=>true],null),
        'An explicit loading schedule prevents a storage invoice from using the undated fallback');
}
$storage['Товары'][0]['Содержание']="Хранение контейнера $box с 11 по 12";
billing_history_check(trip_billing_history_links_for_invoices([$storage],$storageTarget,[$box=>[10]],$byDate,[$ruble=>true],null)===$expected,
    'An ordinary short storage period is still usable with a unique trip');
$duplicateLine=$invoice;
$duplicateLine['Товары'][]=$invoice['Товары'][0];
billing_history_check(!$match([$duplicateLine],$byBox,$byDate),'Duplicate service lines on one invoice are ambiguous');
billing_history_check(trip_billing_days_to_invoice('2026-12-17',['2026-12-14'])===3,'Days are calculated from the recorded delivery');
billing_history_check(trip_billing_days_to_invoice('2026-12-17',[])===null,'Missing delivery history leaves a blank');
echo "Archived customer invoice matching and ambiguity checks passed.\n";
