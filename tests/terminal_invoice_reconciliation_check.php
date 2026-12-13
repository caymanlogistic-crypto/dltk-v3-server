<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceImport.php';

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

echo "Terminal invoice matching and bounded original evidence checks passed.\n";
