<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierRegisters.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceRegisters.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocCarrierServices.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceTripReadings.php';

function check_pdf_carrier_services(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$layoutLine=static function(array $columns): string {
    $line='';
    foreach ($columns as $start=>$value) $line.=str_repeat(' ',$start-mb_strlen($line)).$value;
    return $line;
};
$numberedRegister=implode("\r\n",[
    'Реестр перевозок № АБВ-ГДЕ-ЖЗИ-12-123 от 10.12.2026',
    'Между ООО "Перевозчик" и ООО "Заказчик"',
    $layoutLine([80=>'Базовая',92=>'Км за',101=>'Ставка',112=>'Сумма',123=>'Простой,',137=>'Ставка',150=>'Сумма за',
        173=>'Ставка за',185=>'Сумма за',199=>'Иные доп.',232=>'Сумма всего,']),
    $layoutLine([0=>'№ п/п',9=>'КТК',21=>'№ КТК',38=>'Дата подачи',81=>'ставка',92=>'МКАД',100=>'км, руб.',
        111=>'км, руб.',134=>'час, руб.',151=>'простой,',163=>'Перегруз, т',176=>'перегруз,',
        185=>'тоннаж,',199=>'расходы,',215=>'Примечание',233=>'руб.']),
    $layoutLine([2=>'1',10=>'40',20=>'ABCD1234567',38=>'08.12.2026',82=>'12000',114=>'0',155=>'0',195=>'0',236=>'12 000,0']),
    $layoutLine([2=>'2',10=>'40',20=>'EFGH7654321',38=>'10.12.2026',82=>'30000',114=>'0',155=>'0',195=>'0',236=>'30 000,0']),
    $layoutLine([219=>'Итого, руб.',236=>'42 000,00']),
    $layoutLine([210=>'Всего к оплате, руб.',236=>'42 000,00']),
]);
$numbered=diadoc_package_numbered_pdf_register($numberedRegister);
check_pdf_carrier_services($numbered!==null && $numbered['number']==='АБВ-ГДЕ-ЖЗИ-12-123'
    && $numbered['date']==='2026-12-10' && $numbered['seller']==='оооперевозчик' && $numbered['buyer']==='ооозаказчик'
    && $numbered['totalMinor']===4200000 && array_column($numbered['services'],'amountMinor')===[1200000,3000000]
    && array_column($numbered['services'],'date')===['2026-12-08','2026-12-10']
    && $numbered['containers']===['ABCD1234567','EFGH7654321'],
    'A numbered truck register can prove the parties and each dated charge from the printed table');
foreach ([
    ['42 000,00','42 001,00'],
    ['30 000,0','30 100,0'],
    ['ABCD1234567','ABCD123456X'],
    ['08.12.2026','11.12.2026'],
    ['Реестр перевозок №','Таблица перевозок №'],
] as [$from,$to]) {
    check_pdf_carrier_services(diadoc_package_numbered_pdf_register(str_replace($from,$to,$numberedRegister))===null,
        'An incomplete or inconsistent numbered truck register cannot prove the services');
}

$datedTransportReference=<<<'TEXT'
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
  1 Оказание транспортных услуг на основании реестра № 07/30 от 27.11.2026 1,000 Рейс 41 000,00 41 000,00
    по маршруту Электроугли - Белый Раст, дата загрузки 24.11.26,
    дата разгрузки 25.11.26, груз - контейнер 40', ТРН №ZXRU1234567
Итого: 41 000,00
Всего наименований 1, на сумму 41 000,00 руб.
TEXT;
$referenceRows=diadoc_carrier_invoice_services($datedTransportReference);
check_pdf_carrier_services(count($referenceRows)===1 && $referenceRows[0]['date']==='2026-11-24'
    && $referenceRows[0]['transportReference']==='ZXRU1234567' && $referenceRows[0]['container']===null
    && $referenceRows[0]['fields']===['Y','CW','CX'] && $referenceRows[0]['amountMinor']===4100000,
    'Read the original transport invoice while preserving a waybill reference as a document number');

$vatRows=<<<'TEXT'
№
Наименование
товара
Единица
изме-
рения
Коли-
чество
Цена
Налоговая
ставка
Сумма НДС
Сумма
1
Организация автотранспортных услуг
ABCD1234567
усл
1
27 295.08
22%
6 004.92
33 300.00
2
Доставка контейнера за МКАД
ABCD1234567
км
35
114.75
22%
883.61
4 900.00
Итого:
31 311.47
Сумма НДС:
6 888.53
Всего к оплате:
38 200.00
Всего наименований 2 на сумму 38200.00
TEXT;
$rows=diadoc_carrier_invoice_services($vatRows);
$preview=diadoc_carrier_rate_proposals(['services'=>$rows]);
check_pdf_carrier_services(array_column($rows,'amountMinor')===[3330000,490000]
    && $preview['carrierRates'][0]['amountMinor']===3820000 && $preview['carrierRates'][0]['date']===null,
    'Read the grouped VAT layout and retain the missing service date');
$datedVat=str_replace('Организация автотранспортных услуг','Организация автотранспортных услуг дата перевозки 09.12.2026',$vatRows);
$datedRows=diadoc_carrier_invoice_services($datedVat);
check_pdf_carrier_services(array_column($datedRows,'date')===['2026-12-09',null]
    && !isset(diadoc_carrier_rate_proposals(['services'=>$datedRows])['carrierRates']),
    'An explicit date in the raw VAT layout cannot be paired with an undated surcharge');
$legacyRows=$datedRows;
$legacyRows[0]['date']=null;
check_pdf_carrier_services(!isset(diadoc_carrier_rate_proposals(['services'=>$legacyRows])['carrierRates']),
    'The text date prevents treating a legacy cached position as undated');
$wrongDateRows=$datedRows;
$wrongDateRows[0]['date']=$wrongDateRows[1]['date']='2026-12-10';
check_pdf_carrier_services(!isset(diadoc_carrier_rate_proposals(['services'=>$wrongDateRows])['carrierRates']),
    'An explicit date that conflicts with the stored date cannot generate a combined rate');
$sameDateVat=str_replace('Доставка контейнера за МКАД','Доставка контейнера за МКАД дата перевозки 09.12.2026',$datedVat);
$sameDateRates=diadoc_carrier_rate_proposals(['services'=>diadoc_carrier_invoice_services($sameDateVat)])['carrierRates']??[];
check_pdf_carrier_services(count($sameDateRates)===1 && $sameDateRates[0]['date']==='2026-12-09'
    && $sameDateRates[0]['amountMinor']===3820000,'The raw VAT layout combines explicitly matching dates');

check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace('114.75','114.70',$vatRows))===[],
    'Reject a unit price beyond rounding tolerance');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace('6 888.53','6 988.53',$vatRows))===[],
    'Reject inconsistent VAT totals');
$conflict=diadoc_carrier_service_item('Автоперевозка ABCD1234567 дата перевозки 09.12.2026 дата перевозки 10.12.2026',
    3330000,'ABCD1234567',null,'invoice');
check_pdf_carrier_services(!isset(diadoc_carrier_rate_proposals(['services'=>[$conflict,$rows[1]]])['carrierRates']),
    'Conflicting explicit dates are not treated as an undated position');

$wrapped=<<<'TEXT'
Счёт № 15 от 10 декабря 2026 г.
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
1   Транспортные услуги от 08.12.2026 по маршруту   1 шт    38 000,00    38 000,00
    Терминал — место выгрузки — терминал, контейнер
    ABCD1234567-40 ф
Итого: 38 000,00
Всего к оплате: 38 000,00
Всего наименований 1, на сумму 38 000,00 руб.
TEXT;
$rows=diadoc_carrier_invoice_services($wrapped);
check_pdf_carrier_services(count($rows)===1 && $rows[0]['amountMinor']===3800000 && $rows[0]['container']==='ABCD1234567'
    && $rows[0]['date']==='2026-12-08' && $rows[0]['fields']===['Y','CW','CX'], 'Wrapped position with explicit service date');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace('08.12.2026 по маршруту','08.12.2026 согласно договору',$wrapped))[0]['date']===null,
    'An arbitrary date is not a departure date');

$signedCarrierInvoice=<<<'TEXT'
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
1   услуга автопервозки контейнера ABCD1234567 (40) 10.11.2026 Терминал - склад  1 шт  20 000,00  20 000,00
2   ABCD1234567 простой 1 ч 40 мин                                             1 шт   2 000,00   2 000,00
3   услуга автоперевозки контейнера EFGH7654321 (40) 11.11.2026 Терминал - склад 1 шт  18 000,00  18 000,00
Итого: 40 000,00
Всего к оплате: 40 000,00
Всего наименований 1, на сумму 40 000,00 рублей
TEXT;
$signedRows=diadoc_carrier_invoice_services($signedCarrierInvoice,true);
check_pdf_carrier_services(array_column($signedRows,'type')===['transport','idle','transport']
    && array_column($signedRows,'amountMinor')===[2000000,200000,1800000]
    && array_column($signedRows,'container')===['ABCD1234567','ABCD1234567','EFGH7654321']
    && array_column($signedRows,'date')===['2026-11-10',null,'2026-11-11'],
    'A verified carrier can prove every charge despite a constant printed count of one');
check_pdf_carrier_services(diadoc_carrier_invoice_services($signedCarrierInvoice)===[],
    'An unconfirmed carrier invoice cannot bypass the declared count');
foreach ([
    ['3   услуга','4   услуга'],
    ['Всего наименований 1','Всего наименований 2'],
    ['Всего наименований 1','Всего наименований 3, на сумму 900 000,00 рублей'."\n".'Всего наименований 1'],
    ['40 000,00 рублей','40 000,00 рублей'."\n".'Всего наименований 5, на сумму 900 000,00 рублей'],
    ['Всего к оплате: 40 000,00','Всего к оплате: 40 001,00'],
    ['на сумму 40 000,00','на сумму 40 001,00'],
    ['2 000,00   2 000,00','2 000,00   2 100,00'],
    ['10.11.2026 Терминал','31.11.2026 Терминал'],
    ['10.11.2026 Терминал','10.11.2026 по 11.11.2026 Терминал'],
    ['10.11.2026 Терминал','10.11.2026 по 2026-11-11 Терминал'],
    ['простой 1 ч 40 мин','простой 0 мин'],
    ['простой 1 ч 40 мин','организация работ'],
] as [$from,$to]) {
    check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace($from,$to,$signedCarrierInvoice),true)===[],
        'The signed carrier format requires sequential and provable rows with matching totals');
}

$numberedRouteInvoice=<<<'TEXT'
Счёт на оплату № 4 от 12.12.2026
№ Артикул Товары (работы, услуги) Кол-во Ед. Цена Сумма
1      Автоперевозка контейнера ABCD1234567 11.12.2026г.      шт     45 000,00     45 000,00
       Терминал - Московская область, деревня Кучино.
Итого: 45 000,00
Всего к оплате: 45 000,00
TEXT;
$routeRows=diadoc_carrier_invoice_services($numberedRouteInvoice);
check_pdf_carrier_services(count($routeRows)===1 && $routeRows[0]['container']==='ABCD1234567' && $routeRows[0]['date']==='2026-12-11'
    && $routeRows[0]['amountMinor']===4500000 && $routeRows[0]['fields']===['Y','CW','CX'],
    'Read the single container date printed before the route without using the invoice date');
foreach ([
    'ABCD1234567',
    'ABCD1234567 11.12.2026г. по 12.12.26',
    'ABCD1234567 11.12.2026г. по 12 декабря',
    'ABCD1234567 11.12.2026г. – 12.12.2026г.',
    'ABCD1234567 по накладной от 11.12.2026г.',
    'ABCD1234567 11.12.2026г. ТРН',
    'ABCD1234567 EFGH7654321 11.12.2026г.',
    'ABCD1234567 11.12.2026г. EFGH7654321',
] as $replacement) {
    $negative=diadoc_carrier_invoice_services(str_replace('ABCD1234567 11.12.2026г.',$replacement,$numberedRouteInvoice));
    check_pdf_carrier_services(count($negative)===1 && $negative[0]['date']===null && $negative[0]['amountMinor']===4500000,
        'A header date, period, waybill date or another container cannot supply the position date');
}
$statedDate='Автоперевозка контейнера ABCD1234567 11.12.2026г. Терминал - склад, дата перевозки 10.12.2026';
check_pdf_carrier_services(diadoc_carrier_invoice_position_date($statedDate)==='2026-12-10',
    'A labelled service date keeps priority over the adjacent-date format');
$savedRoute=['state'=>'partial','services'=>[array_replace($routeRows[0],['date'=>null])],
    'pairs'=>[],'undated'=>['ABCD1234567'],'missing'=>0,'serviceInvoiceTotal'=>4500000];
$viewRoute=diadoc_carrier_invoice_dated_route_reading($savedRoute);
check_pdf_carrier_services($viewRoute['state']==='ready' && $viewRoute['services'][0]['date']==='2026-12-11'
    && $viewRoute['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-11']] && $viewRoute['undated']===[],
    'A cached invoice row exposes the same date as a fresh original in the overview and card');
$conflictingRoute=array_replace($savedRoute,['services'=>[array_replace($routeRows[0],['date'=>'2026-12-10'])]]);
check_pdf_carrier_services(diadoc_carrier_invoice_dated_route_reading($conflictingRoute)===$conflictingRoute,
    'An existing service date is not overwritten');
$firstTrip=['id'=>1,'row'=>329,'date'=>'2026-12-11','archived'=>false];
$nearbyTrip=['id'=>2,'row'=>330,'date'=>'2026-12-12','archived'=>false];
foreach ([
    '12/12/26','12/12/2026','12-12-2026','2026-12-12','12.12.2026','12 декабря 2026 г.','11.12.2026г.',
    'дата перевозки 12 декабря','12 декабря (уточнить)','12.12 (уточнить)','12/12, уточнить','дата перевозки: 12.12',
    'дата перевозки 12 декабря 26 г.','выгрузка с 12.12 по 13.12',
    'дата погрузки: 12 ДЕКАБРЯ','дата рейса: 12.12/12/12','12.12г. (уточнить)',
] as $otherDate) {
    $twoDates=str_replace('Московская область, деревня Кучино.','Московская область, деревня Кучино '.$otherDate.'.',$numberedRouteInvoice);
    $ambiguousRows=diadoc_carrier_invoice_services($twoDates);
    $ambiguousRoute=diadoc_carrier_invoice_dated_route_reading(array_replace($savedRoute,[
        'invoiceDateHint'=>'2026-12-12','services'=>$ambiguousRows,
    ]));
    foreach ([[$firstTrip],[$firstTrip,$nearbyTrip]] as $candidates) {
        $evidence=diadoc_invoice_trip_evidence($ambiguousRoute,false,['ABCD1234567'=>$candidates]);
        check_pdf_carrier_services($evidence['state']==='partial' && $evidence['pairs']===[] && empty($evidence['undatedResults'])
            && $evidence['services'][0]['date']===null && $evidence['services'][0]['tripResult']===['state'=>'date_review'],
            'An additional date must not select a trip: '.$otherDate);
    }
}
$routeNumbers='Автоперевозка контейнера ABCD1234567 11.12.2026г. Терминал - склад 20, д. 12/11, строение 53, цена 12.12 ₽';
foreach (['',', улица 12 декабря',', ул. 12 декабря',', проспект 12 декабря',', переулок имени 12 декабря'] as $street) {
    check_pdf_carrier_services(diadoc_carrier_invoice_position_date($routeNumbers.$street)==='2026-12-11',
        'An address number, a street name or a monetary amount does not compete with the date before the route');
}
$labelledWithPartial=$statedDate.', примечание 12 декабря';
check_pdf_carrier_services(diadoc_carrier_invoice_position_date($labelledWithPartial)==='2026-12-10',
    'A full explicitly labelled date retains priority when an incomplete date appears later');

$expedition='Транспортно-экспедиционные услуги Водитель. (Погрузка Терминал, 10.12.2026 - разгрузка Склад, 11.12.2026; Площадка, 11.12.2026), конт.:ABCD1234567';
$expeditionService=diadoc_carrier_invoice_described_service($expedition,3500000);
$expeditionReading=['state'=>'partial','pairs'=>[],'undated'=>['ABCD1234567'],'missing'=>0,
    'services'=>[array_replace($expeditionService,['date'=>null])],'serviceInvoiceTotal'=>3500000];
$expeditionView=diadoc_carrier_invoice_dated_route_reading($expeditionReading);
check_pdf_carrier_services($expeditionService['date']==='2026-12-11' && $expeditionView['undated']===[]
    && $expeditionView['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-11']]
    && $expeditionView['services'][0]['fields']===['Y','CW','CX']
    && diadoc_invoice_trip_evidence($expeditionView,false,['ABCD1234567'=>[$firstTrip]])['services'][0]['tripResult']['row']===329,
    'A single complete expedition charge uses the common drop-off date and normal trip rate');
foreach ([
    str_replace('Площадка, 11.12.2026','Площадка, 12.12.2026',$expedition),
    str_replace('Площадка, 11.12.2026','Площадка, 11.12',$expedition),
    $expedition.', дата рейса 11.12',
    $expedition.', подача 12/12',
    $expedition.', дата подачи 12-12',
] as $unclearExpedition) {
    $candidate=$expeditionReading;
    $candidate['services']=[diadoc_carrier_invoice_described_service($unclearExpedition,3500000)];
    $view=diadoc_carrier_invoice_dated_route_reading($candidate);
    check_pdf_carrier_services($view['state']==='partial' && $view['services'][0]['fields']===[]
        && diadoc_invoice_trip_evidence($view,false,['ABCD1234567'=>[$firstTrip]])['services'][0]['tripResult']['state']==='date_review',
        'Different or incomplete route dates do not use the invoice date or select an otherwise plausible trip');
}
foreach (['и доплата за простой',', в том числе погрузочно-разгрузочные работы',', включая платные дороги',
    '; дополнительно погрузочно-разгрузочные работы'] as $supplement) {
    $expeditionWithExtra=$expeditionReading;
    $expeditionWithExtra['services']=[diadoc_carrier_invoice_described_service($expedition.' '.$supplement,3500000)];
    check_pdf_carrier_services(diadoc_carrier_invoice_dated_route_reading($expeditionWithExtra)['services'][0]['fields']===[],
        'A charge that also includes a supplement is not promoted to a single trip rate');
}
$labelledDropoff='Транспортные услуги по маршруту: Склад - терминал, дата выгрузки 11.12.2026, контейнер ABCD1234567';
$dropoffReading=$expeditionReading;
$dropoffReading['services']=[diadoc_carrier_invoice_described_service($labelledDropoff,3500000)];
$dropoffView=diadoc_carrier_invoice_dated_route_reading($dropoffReading);
check_pdf_carrier_services($dropoffView['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-11']]
    && diadoc_invoice_trip_evidence($dropoffView,false,[])['services'][0]['tripResult']['state']==='not_found',
    'An explicit drop-off date still requires evidence of the matching trip');
$dropoffReading['services']=[diadoc_carrier_invoice_described_service(
    str_replace('контейнер ABCD1234567','ТРН № ABCD1234567',$labelledDropoff),3500000)];
$waybillDropoff=diadoc_carrier_invoice_dated_route_reading($dropoffReading);
check_pdf_carrier_services(diadoc_invoice_trip_evidence($waybillDropoff,false,['ABCD1234567'=>[$firstTrip]])
    ['services'][0]['tripResult']['state']==='date_review',
    'A waybill number shaped like a container cannot assign a route matched only by that number');

$rawVat=<<<'TEXT'
№
Товары (работы, услуги)
Кол-во
Ед.
Цена
Ставка НДС Сумма НДС
Сумма
1
Перевозка контейнера: ABCD1234567 [40 фут] по маршруту: Терминал —
точка выгрузки, 01.12.2026
1 шт
36 440,00
22%
6 571,15
36 440,00
2
Перевозка контейнера: DEFG7654321 [40 фут] по маршруту: Терминал —
точка выгрузки, 01.12.2026
1 шт
36 440,00
22%
6 571,15
36 440,00
Итого:
72 880,00
Всего к оплате:
72 880,00
Всего наименований 2, на сумму 72 880,00 RUB
TEXT;
$rawVat=str_replace("\r\n","\n",$rawVat);
$rows=diadoc_carrier_invoice_services($rawVat);
check_pdf_carrier_services(array_column($rows,'amountMinor')===[3644000,3644000] && array_column($rows,'date')===['2026-12-01','2026-12-01']
    && array_column($rows,'container')===['ABCD1234567','DEFG7654321'], 'Do not mistake VAT for price or collapse distinct positions');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace("\n2\nПеревозка","\n3\nПеревозка",$rawVat))===[],
    'A gap in position numbering is not safe to import');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace("Всего к оплате:\n72 880,00","Всего к оплате:\n72 890,00",$rawVat))===[],
    'Do not accept a payable total that conflicts with the earlier subtotal');

$origin=<<<'TEXT'
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
1 Транспортные услуги по маршруту: Терминал (27.11.2026) - г.
Город (02.12.2026); № контейнера: ABCD1234567;
Прицеп: ЕТ
1044 77
1 327 000,00 327 000,00
Итого: 327 000,00
Всего к оплате: 327 000,00
TEXT;
check_pdf_carrier_services(diadoc_carrier_invoice_services($origin)[0]['date']==='2026-11-27',
    'Use the explicit route origin date and keep the trailer number out of the amounts');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace('27.11.2026','14.12.2026',$origin))[0]['date']===null,
    'An impossible origin and destination order does not yield a departure date');

$loading=<<<'TEXT'
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
1 Транспортные услуги по маршруту Терминал — город —    Усл. 42 000,00   42 000,00
  терминал, загрузка
  09.12.2026, контейнер ABCD1234567
Итого: 42 000,00
Всего к оплате: 42 000,00
TEXT;
$row=diadoc_carrier_invoice_services($loading)[0];
check_pdf_carrier_services($row['container']==='ABCD1234567' && $row['date']==='2026-12-09' && $row['amountMinor']===4200000,
    'The amount of a same-price single service may be extracted when the quantity cell is separate or blank');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace('Усл. 42 000,00','Усл. 41 000,00',$loading))===[],
    'A missing quantity does not justify a differing price and amount');

$mileage=<<<'TEXT'
Счёт на оплату № 54872 от 25 ноября 2026 г.
№1 Артикул Товары (работы, услуги) Кол-во Ед. Цена Сумма
1 ABCD1234567 Каждый километр по плановому маршруту 2 002,17 км 92,00 184 199,64
2 ABCD1234567 Автоперевозка контейнера 1 шт 29 700,00 29 700,00
3 ABCD1234567 Простой 1,5 шт 1 500,00 2 250,00
Итого: 216 149,64
Всего к оплате: 216 149,64
TEXT;
$rows=diadoc_carrier_invoice_services($mileage);
check_pdf_carrier_services(array_column($rows,'amountMinor')===[18419964,2970000,225000]
    && array_column($rows,'fields')===[['Y','CW','CX'],['Y','CW','CX'],['DL','DM']]
    && array_column($rows,'date')===[null,null,null], 'Explicit positions and amounts, without copying the date from the invoice heading');
check_pdf_carrier_services(diadoc_carrier_invoice_services(str_replace('2 002,17 км','2 002,18 км',$mileage))===[],
    'Reject a mismatched quantity even when the overall sum still agrees');

$unbroken=<<<'TEXT'
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
1   Автоперевозка ABCD1234567   1 шт    313 610,00  313 610,00
DEFG7654321
Всего: 313 610,00
TEXT;
$rows=diadoc_carrier_invoice_services($unbroken);
check_pdf_carrier_services(count($rows)===1 && $rows[0]['container']===null && $rows[0]['amountMinor']===31361000
    && $rows[0]['fields']===[] && $rows[0]['type']==='review', 'A combined amount cannot produce a posting per container');
check_pdf_carrier_services(diadoc_carrier_invoice_services($unbroken."\n".$wrapped)===[], 'Multiple invoice tables are not one invoice');

$rawVat=<<<'TEXT'
№
Наименование товара
Единица изме-
рения
Коли-
чество Цена
Налоговая ставка Сумма НДС Сумма
1 Организация автотранспортных услуг
TEST1234567
усл 1 27 295.08 22% 6 004.92 33 300.00
2 Доставка контейнера за МКАД
TEST1234567
км 35 114.75 22% 883.61 4 900.00
Итого: 31 311.47
Сумма НДС: 6 888.53
Всего к оплате: 38 200.00
Всего наименований 2 на сумму 38 200.00
TEXT;
check_pdf_carrier_services(array_column(diadoc_carrier_invoice_services($rawVat),'amountMinor')===[3330000,490000]
    && diadoc_carrier_invoice_services(str_replace('22%','23%',$rawVat))===[],
    'Compact PDF text with wrapped VAT headers requires balanced net, tax and gross totals');
$codeTable=<<<'TEXT'
№ Товар (Услуга) Код Кол-во Ед. Цена Сумма
1 2 3 4 5 6 7
1 Автоперевозка TEST1234567, TEST1234568 00000000001 2 шт 47 000,00 94 000,00
2 94 000
Итого: 94 000,00
Всего наименований 1, на сумму 94 000,00 руб.
TEXT;
$aggregate=diadoc_carrier_invoice_services($codeTable);
check_pdf_carrier_services(count($aggregate)===1 && $aggregate[0]['amountMinor']===9400000
    && $aggregate[0]['container']===null && $aggregate[0]['fields']===[],
    'A product code and duplicate numeric footer preserve a single unallocated multi-container charge');
$historicAggregate=['pairs'=>[],'services'=>$aggregate,'invoiceDateHint'=>'2026-11-25'];
$historicEvidence=diadoc_invoice_trip_evidence($historicAggregate,false,[])['services'];
check_pdf_carrier_services(count($historicEvidence)===1 && $historicEvidence[0]['type']==='transport'
    && $historicEvidence[0]['fields']===['Y','CW','CX'] && $historicEvidence[0]['tripResult']===['state'=>'old_period']
    && $historicEvidence[0]['container']===null && $historicEvidence[0]['amountMinor']===9400000,
    'Old-period transport aggregates retain their kind and undivided amount without being assigned to a trip');
$activeAggregate=array_replace($historicAggregate,['invoiceDateHint'=>'2026-12-10']);
$activeEvidence=diadoc_invoice_trip_evidence($activeAggregate,false,[])['services'][0];
check_pdf_carrier_services($activeEvidence['fields']===[] && $activeEvidence['tripResult']['state']==='container_missing',
    'An active aggregate still requires breakdown and cannot supply a trip rate');
$historicAggregate['services'][0]['label'].=', включая простой';
check_pdf_carrier_services(diadoc_invoice_trip_evidence($historicAggregate,false,[])['services'][0]['fields']===[],
    'A historical line with several kinds of charges must remain an aggregate for review');

echo "Carrier PDF service positions, money boundaries, explicit dates, and aggregate protection passed.\n";
