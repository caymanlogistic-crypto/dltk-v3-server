<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocCarrierWorkbookServices.php';

function check_workbook_services(bool $matched,string $message): void {
    if (!$matched) throw new RuntimeException($message);
}

$standard=[['name'=>'Реестр','rows'=>[
    ['Реестр пример'],
    ['№',2=>'№ контейнера',3=>'Дата доставки КТК',4=>'Ставка',5=>'Вес сверх норматива',6=>'Простой',7=>'Итоговая сумма'],
    ['1',2=>'ABCD1234567',3=>'01.12.2026',4=>'30 000',5=>'10',7=>'30 000'],
    ['2',2=>'EFGH1234567',3=>'02.12.2026',6=>'1,5ч * 1 200руб/ч = 1 800руб',7=>'1 800'],
    [7=>'31 800'],
    ['Принял'],
]]];
$read=diadoc_carrier_extended_workbook_services($standard,3180000);
check_workbook_services(array_column($read,'amountMinor')===[3000000,180000]
    && $read[0]['fields']===['Y','CW','CX'] && $read[1]['fields']===['DL','DM']
    && $read[1]['container']==='EFGH1234567' && $read[1]['date']==='2026-12-02',
    'Read separate base and idle charges, but not weight');
check_workbook_services(diadoc_carrier_extended_workbook_services($standard,3180001)===[],'Invoice total must agree');

$bad=$standard;
$bad[0]['rows'][3][6]='1,5ч * 1 200руб/ч = 2 000руб';
$bad[0]['rows'][3][7]='2 000';
$bad[0]['rows'][4][7]='32 000';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,3200000)===[],'Idle formula must agree too');
$bad=$standard;
$bad[0]['rows'][2][7]='31 800';
$bad[0]['rows'][3][7]='0';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,3180000)===[],'Check each row, not just the grand total');
check_workbook_services(diadoc_carrier_extended_workbook_services([$standard[0],$standard[0]])===[],'Two matching tables are ambiguous');

$vat=[['name'=>'Реестр','rows'=>[
    ['Реестр к счёту'],
    ['№ п/п','Контейнер','Дата подачи','согл.став','Пробег',6=>'Простой',8=>'Перегруз',10=>'экспедирование',
        11=>'Дополнительные расходы',12=>'СУММА',13=>'НДС 5%',14=>'СУММА С НДС'],
    [4=>'км',5=>'сумма',6=>'час',7=>'сумма',8=>'тн',9=>'сумма'],
    ['1','ABCD1234567','01.12.2026','1000','90','0','1.5','150','10','0',12=>'1150',13=>'57,50',14=>'1207,50'],
    [11=>'Сумма',12=>'1150'],[11=>'НДС 5%',12=>'57,50'],[11=>'Итого',12=>'1207,50'],
]]];
$read=diadoc_carrier_extended_workbook_services($vat,120750);
check_workbook_services(array_column($read,'amountMinor')===[105000,15750],
    'Separate gross charges using the explicit VAT rate and check the declared gross row');
$bad=$vat;
$bad[0]['rows'][5][12]='58,50';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,120750)===[],'Reject inconsistent declared VAT subtotal');

$road=[['name'=>'Лист1','rows'=>[
    ['Реестр'],
    ['', 'Номер авто', 'Тип КТК', '№ контейнера', 'Маршрут', 'Ставка на авто', 'км за МКАД', 'цена', 'Итого',
        'преегруз, т.', 'цена', 'Итого', 'простой', 'цена', 'И того', 'второй адрес', 'штрафы', 'платная дорога',
        'опасник', 'эксп.', 'ИТОГО'],
    ['09.12.2026','А100АА','40','ABCD1234567','Маршрут','40000','20','130','2600',null,'2000',0,null,'1500',0,20=>'42600'],
    [5=>0,7=>'130',8=>0,10=>'2000',11=>0,13=>'1500',14=>0,20=>0],
    [4=>'ИТОГО',20=>'42600'],
]]];
$read=diadoc_carrier_extended_workbook_services($road,4260000);
check_workbook_services(array_column($read,'amountMinor')===[4000000,260000]
    && $read[1]['label']==='Пробег за МКАД' && $read[1]['fields']===[] && $read[1]['type']==='review',
    'Use the monetary group total; omit the zero template row, retain the unmapped service');
$preview=diadoc_carrier_rate_proposals(['services'=>$read]);
check_workbook_services($preview['carrierRates']===[['container'=>'ABCD1234567','date'=>'2026-12-09',
    'baseMinor'=>4000000,'extraMinor'=>260000,'amountMinor'=>4260000,'fields'=>['Y','CW','CX'],'sourceRows'=>[0,1]]]
    && array_column($preview['services'],'amountMinor')===[4000000,260000]
    && array_column($preview['services'],'fields')===[[],[]], 'Propose one rate and preserve the original amounts');
$base=$read[0];
$extra=$read[1];
$idle=diadoc_carrier_service_item('Простой',90000,$base['container'],$base['date'],'register');
$preview=diadoc_carrier_rate_proposals(['services'=>[$base,$extra,$idle]]);
check_workbook_services($preview['carrierRates'][0]['amountMinor']===4260000 && $preview['services'][2]===$idle,
    'Idle remains a separate charge');
check_workbook_services(diadoc_carrier_rate_proposals($preview)===$preview,'A second projection has the same result');
foreach ([
    [$base,$base,$extra],
    [$base,array_replace($extra,['date'=>'2026-12-10'])],
    [$base,array_replace($extra,['container'=>'EFGH1234567'])],
    [$base,array_replace($extra,['dateTo'=>'2026-12-10'])],
    [$base,array_replace($extra,['amountMinor'=>null])],
    [$base,array_replace($extra,['label'=>'Плановый пробег'])],
    [$base,array_replace($base,['date'=>null]),array_replace($extra,['date'=>null])],
    [$base,array_replace($base,['date'=>null]),$extra],
    [$base,array_replace($base,['dateTo'=>'2026-12-10']),$extra],
] as $unclear) {
    check_workbook_services(!isset(diadoc_carrier_rate_proposals(['services'=>$unclear])['carrierRates']),
        'Ambiguous, missing or unrelated positions are never combined');
}
check_workbook_services(isset(diadoc_carrier_rate_proposals(['services'=>[
    $base,array_replace($base,['date'=>'2026-12-11','dateTo'=>'2026-12-12']),$extra,
]])['carrierRates']),'An unrelated date range does not block the rate');
$revoked=['services'=>$read,'serviceReview'=>'revoked'];
check_workbook_services(diadoc_carrier_rate_proposals($revoked)===$revoked,'Revoked history stays unchanged');
$bad=$road;
$bad[0]['rows'][2][6]='21';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,4260000)===[],'Kilometers times tariff must equal the surcharge');
$bad=$road;
$bad[0]['rows'][2][3]='';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,4260000)===[],'Do not silently skip a billed row without a container');

$tripTotal=[['rows'=>[
    ['Реестр перевозок от 10.12.2026 г.'],
    [6=>'100'],
    ['Дата погрузки КТК','№ контейнера','Ставка КТК','Стоимость пробега','Сумма за простой','Перегруз, руб','Итого'],
    ['10.12.2026','TEST1234567','','0','0','0','100'],
]]];
$totalOnly=diadoc_carrier_extended_workbook_services($tripTotal,10000);
check_workbook_services(count($totalOnly)===1 && $totalOnly[0]['amountMinor']===10000
    && $totalOnly[0]['fields']===[] && diadoc_carrier_extended_workbook_services($tripTotal,10001)===[],
    'The workbook must balance and an aggregate amount has no inferred base-rate field');

$flat=[['name'=>'Лист1','rows'=>[
    ['Реестр №9 2026 г.'],
    ['Дата','а/м','Адрес выгрузки','Контейнер','Тип КТК','Ставка, руб'],
    ['30.11.2026','Тестовый автомобиль','Первый адрес','ABCD1234567','40','1700'],
    ['04.12.2026','Тестовый автомобиль','Второй адрес','EFGH7654321','40','2300'],
    [4=>'ИТОГО',5=>'4000'],
]],['name'=>'Лист2','rows'=>[]]];
$flatReading=diadoc_carrier_flat_rate_workbook($flat,400000);
check_workbook_services($flatReading!==null && $flatReading['complete'] && $flatReading['missing']===0
    && $flatReading['pairs']===[['container'=>'ABCD1234567','date'=>'2026-11-30'],['container'=>'EFGH7654321','date'=>'2026-12-04']]
    && array_column($flatReading['services'],'amountMinor')===[170000,230000],
    'Read the exact layout with one dated rate per container and a verified invoice total');
check_workbook_services(diadoc_carrier_flat_rate_workbook($flat,400001)===null,'A different invoice total blocks the layout');
$bad=$flat;
$bad[0]['rows'][2][0]='';
check_workbook_services(diadoc_carrier_flat_rate_workbook($bad,400000)===null,'Do not fill an empty trip date from the invoice');
$bad=$flat;
$bad[0]['rows'][3][6]='1000';
check_workbook_services(diadoc_carrier_flat_rate_workbook($bad,400000)===null,'Reject a rate with an unlabelled extra amount');
$bad=$flat;
$bad[0]['rows'][3][0]='30.11.2026';
$bad[0]['rows'][3][3]='ABCD1234567';
check_workbook_services(diadoc_carrier_flat_rate_workbook($bad,400000)===null,'Two rates for one dated container require review');

$numberedTransport=[['rows'=>[
    1=>['Реестр № 12 от 17.12.2026.'],
    3=>[1=>'Дата',4=>'Контейнер',10=>'ставка',11=>'Перегруз,т',12=>'Перегруз руб/тонн',13=>'РУБ.',
        14=>'Простой на погр/выгр',15=>'Стоимость руб/час',16=>'РУБ.',17=>'КМ за МКАД',18=>'Стоимость руб. км',
        19=>'РУБ.',20=>'Итого к выставлению'],
    4=>['1',1=>'08.12.2026 10:30:00',4=>'TEST1234567',10=>'1234,50',17=>'140',20=>'1234,50'],
    6=>[1=>'Перевозчик',10=>'Подпись'],
]]];
$numberedFacts=diadoc_chasovskikh_workbook_facts($numberedTransport,123450);
check_workbook_services($numberedFacts!==null && $numberedFacts['number']==='12' && $numberedFacts['date']==='2026-12-17'
    && $numberedFacts['services'][0]['date']==='2026-12-08' && $numberedFacts['services'][0]['amountMinor']===123450,
    'Use the actual service date and payable line amount, even when only the invoice provides the grand total');
check_workbook_services(diadoc_chasovskikh_workbook_facts($numberedTransport,123451)===null,'Reject even a kopeck difference');
$numberedTransport[0]['rows'][4][19]='99,00';
check_workbook_services(diadoc_chasovskikh_workbook_facts($numberedTransport,123450)===null,
    'Leave an explicitly charged amount outside the declared row total for review');

echo "Carrier service workbook columns, VAT, row totals and report totals passed.\n";
