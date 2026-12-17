<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceImport.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceServiceRecognition.php';

function check_terminal(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$line=['service'=>'Обработка','container'=>'TSTU4100001','serviceDate'=>'2026-12-01',
    'serviceKey'=>'BK','actualMinor'=>1_200_000];
$trip=['container'=>'TSTU4100001','tripDate'=>'2026-12-15','row'=>501,'expectedMinor'=>1_200_000,
    'serviceAmounts'=>['BK'=>1_200_000]];

check_terminal(terminal_invoice_trip_matches($trip,$line,true),'The matching window must include its fourteenth day');
check_terminal(!terminal_invoice_trip_matches(array_replace($trip,['tripDate'=>'2026-12-16']),$line,true),'The fifteenth day must require a different trip');
$undated=array_replace($line,['serviceDate'=>null]);
check_terminal(!terminal_invoice_trip_matches($trip,$undated,true) && terminal_invoice_trip_matches($trip,$undated,false),
    'A missing service date allows an explicit association, but does not yield an automatic suggestion');

$comparison=terminal_invoice_comparison(['total_minor'=>1_200_000],[$line],[1=>42],[42=>$trip]);
check_terminal($comparison['status']==='matched' && $comparison['differenceMinor']===0,'Exact cents must match');
$anotherLine=array_replace($line,['actualMinor'=>1_100_000,'container'=>'TSTU4100002']);
$checked=terminal_invoice_comparison(['total_minor'=>2_300_000],[$line,$anotherLine],
    [1=>42,2=>43],[42=>array_replace($trip,['serviceAmounts'=>['BK'=>1_100_000]]),43=>array_replace($trip,['row'=>502])]);
check_terminal($checked['status']==='mismatch' && $checked['differenceMinor']===0,
    'Opposite differences must not allow the full invoice to pass');
$missing=terminal_invoice_comparison(['total_minor'=>1_200_000],[$line],[1=>42],
    [42=>array_replace($trip,['serviceAmounts'=>[]])]);
check_terminal($missing['status']==='needs_review' && $missing['expectedMinor']===null,'Missing expected amount is not a zero');

$xml='<Файл><ТаблСчФакт><СведТов НаимТов="Обработка" Контейнер="TSTU4100001" ДатаУслуги="2026-12-01" СтТовУчНал="12000.00"/>'
    .'<СведТов НаимТов="Хранение" Контейнер="TSTU4100002" ДатаУслуги="2026-12-02" СтТовУчНал="9000.00"/></ТаблСчФакт></Файл>';
$lines=terminal_invoice_import_position_evidence([$xml,'application/xml','']);
check_terminal(count($lines)===2,'XML items must remain separate');
check_terminal(terminal_invoice_import_position_matches($lines[0],$line['container'],$line['serviceDate'],$line['service'],$line['actualMinor']),
    'The amount, date and container must be verified within the original XML element');
check_terminal(!terminal_invoice_import_position_matches($lines[1],$line['container'],$line['serviceDate'],$line['service'],900_000),
    'Amounts from another original item must not be used');
check_terminal(!terminal_invoice_import_position_matches($lines[0],$line['container'],'2026-12-02',$line['service'],$line['actualMinor']),
    'An entered service date must appear on the original item');

$pdf="Счет № Т-1\n № Товары            Цена            Сумма\n"
    ." 1 Обработка                  12 000,00       12 000,00\n"
    ."   контейнер TSTU4100001 от 01.12.2026\n"
    ." 2 Хранение                    9 000,00        9 000,00\n"
    ."   контейнер TSTU4100002 от 02.12.2026\n"
    ." Итого: 21 000,00\n";
$lines=terminal_invoice_import_position_evidence(['','application/pdf',$pdf]);
check_terminal(count($lines)===2 && terminal_invoice_import_position_matches($lines[0],$line['container'],$line['serviceDate'],
    $line['service'],$line['actualMinor']),'An explicit PDF continuation belongs to its own numbered item');
check_terminal(!terminal_invoice_import_position_matches($lines[1],$line['container'],$line['serviceDate'],$line['service'],900_000),
    'Another numbered PDF item cannot supply an amount');

$recognition=<<<'TEXT'
Реестр от 10.12.2026
Заказчик: ООО Тест ИНН 7700000001 КПП 770001001
Тип счета: Дополнительные услуги
Контейнер   Артикул   Оказана   Кол-во   Цена   НДС   Сумма
TSTU4100001  40  Груженый  18.11.2026  01.12.2026  1.6.1.  Оформление заявки «платный слот»   01.12.2026  1  1 281,00  22  1 281,00
TSTU4100002  40  Груженый  22.11.2026  02.12.2026  1.6.2.  Дополнительный сбор за неиспользование автовизита  02.12.2026  1  0,00  22  0,00
Итого 1 281,00
Артикул услуги   Описание услуги   Кол-во   Цена   НДС   Сумма
1.6.1.  Оформление заявки «платный слот»  1  1 281,00  22  1 281,00
1.6.2.  Дополнительный сбор за неиспользование автовизита  1  0,00  22  0,00
Итого 1 281,00
TEXT;
$mapped=terminal_invoice_recognition_registry(str_replace("\n","\r\n",$recognition),'7700000002','7700000001',128_100);
check_terminal($mapped!==null && count($mapped)===2 && $mapped[0]['article']==='1.6.1' && $mapped[0]['mapping']['field']==='DO'
    && $mapped[1]['mapping']===null && $mapped[1]['actualMinor']===0,
    'Known paid slots and unconfirmed no-shows stay separate, including the zero amount and CRLF text');
check_terminal(terminal_invoice_recognition_registry($recognition,'7700000002','7700000001',128_101)===null
    && terminal_invoice_recognition_registry($recognition,'7700000002','7700000003',128_100)===null,
    'A register with a different buyer or total is never the source of a service breakdown');
$numericDescription=str_replace('Оформление заявки «платный слот»','123',$recognition);
$numericRows=terminal_invoice_recognition_registry($numericDescription,'7700000002','7700000001',128_100);
check_terminal($numericRows!==null && $numericRows[0]['service']==='123' && $numericRows[0]['mapping']===null
    && $numericRows[0]['actualMinor']===128_100 && $numericRows[1]['actualMinor']===0,
    'A numeric-only service description remains text and leaves the invoice available for review');
$party='Комплекс услуг СВХ за вторую и последующие ТП в одном транспортном средстве';
check_terminal(terminal_invoice_service_mapping($party,'5030092745','3.4.2')['field']==='BI'
    && terminal_invoice_service_mapping($party,'5030092746','3.4.2')===null,
    'Supplier-specific article evidence cannot classify another supplier’s abbreviation');
$rail='Комплексная услуга по приему груженого универсального контейнера по железной дороге';
check_terminal(terminal_invoice_service_mapping($rail,'7700000002')['operation']===null
    && terminal_invoice_service_mapping($rail.' в составе контейнерного поезда','7700000002')['displayField']==='CO',
    'Generic railway reception and explicitly named container train retain different granularity');

$train='Комплексная услуга по приему контейнера по железной дороге в составе контейнерного поезда';
$wagon='Комплексная услуга по приему контейнера по железной дороге в повагонной отправке';
check_terminal(terminal_invoice_service_mapping($wagon,'7700000002')['operation']==='wagon',
    'The registry can describe a wagon dispatch in the prepositional case');
$book=[['rows'=>[
    ['Реестр от 10.12.2026'],
    ['Заказчик: ООО Тест ИНН 7700000001'],
    ['Номер контейнера','Артикул услуги','Описание услуги','Оказана','Кол-во','Цена, руб','Ставка НДС, %','Сумма, руб'],
    ['TEST1234567','2.1.1.',$train,'10.12.2026','1.00','100','22','100'],
    [6=>'Итого'],
]]];
$excel=terminal_invoice_registry_workbook_keys($book,'7700000002','7700000001',10000);
$parsed=['container'=>'TEST1234567','article'=>'2.1.1','serviceFrom'=>'2026-12-10','serviceTo'=>'2026-12-10',
    'quantity'=>'1','unitMinor'=>10000,'actualMinor'=>10000,'vatPercent'=>22,'service'=>$train,
    'mapping'=>terminal_invoice_service_mapping($train,'7700000002')];
check_terminal($excel!==null && $excel===terminal_invoice_registry_comparison_keys([$parsed]),'Equal quantities compare exactly');
$parsed['quantity']='1.00000000000000001';
check_terminal(terminal_invoice_registry_comparison_keys([$parsed])===null,'Rounding cannot turn a quantity mismatch into equivalence');
$book[0]['rows'][4]=['','2.1.1.',$train,'10.12.2026','1','10','22','10'];
check_terminal(terminal_invoice_registry_workbook_keys($book,'7700000002','7700000001',10000)===null,
    'An extra charge without a container prevents equivalence');

$storage=[
    1=>[2=>'Приложение к УПД №Т-001 от 10.12.2026'],
    2=>[0=>'Номер контейнера',4=>'Дата закрытия таможенного транзита (размещение на СВХ)',
        6=>'Дата выпуска груза в свободное обращение',18=>'Услуга (НДС 22% в том числе), руб'],
    3=>[18=>'Ставка за хранение груженого контейнера на складе'],
    4=>[0=>'TEST1234567',4=>'08.12.2026',6=>'10.12.2026',12=>'999',18=>'6 100,00'],
    5=>[18=>'6 100,00'],
];
$upd=['totalMinor'=>610000,'items'=>[['service'=>'Хранение груженого КТК TEST1234567']]];
$storageLines=terminal_invoice_lubertsy_workbook($storage,'Т-001','2026-12-10',$upd);
check_terminal(array_column($storageLines??[],'actualMinor')===[610000] && $storageLines[0]['mapping']['field']==='BF'
    && $storageLines[0]['serviceFrom']==='2026-12-08' && $storageLines[0]['serviceTo']==='2026-12-10',
    'Storage uses the final gross column and preserves the documented service interval');
$storage[4][0]='TEST0000000';
check_terminal(terminal_invoice_lubertsy_workbook($storage,'Т-001','2026-12-10',$upd)===null,
    'An equal amount for a different container cannot establish a matching register');

echo "Terminal invoice matching and bounded original evidence checks passed.\n";
