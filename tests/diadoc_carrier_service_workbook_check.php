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
$bad=$road;
$bad[0]['rows'][2][6]='21';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,4260000)===[],'Kilometers times tariff must equal the surcharge');
$bad=$road;
$bad[0]['rows'][2][3]='';
check_workbook_services(diadoc_carrier_extended_workbook_services($bad,4260000)===[],'Do not silently skip a billed row without a container');

echo "Carrier service workbook columns, VAT, row totals and report totals passed.\n";
