<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierRegisters.php';

function check_inbox(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}
$old=['id'=>1,'row'=>86,'date'=>'2026-12-08','container'=>'ABCU1234567','archived'=>true];
$current=['id'=>2,'row'=>188,'date'=>'2026-12-09','container'=>'DEGU1234567','archived'=>false];
$sameOtherCarrier=['id'=>3,'row'=>189,'date'=>'2026-12-09','container'=>$old['container'],'archived'=>false];
$index=[7=>[$old['container']=>[$old],$current['container']=>[$current]],8=>[$old['container']=>[$sameOtherCarrier]]];
$lineOld=['container'=>$old['container'],'date'=>'2026-12-08'];
$lineCurrent=['container'=>$current['container'],'date'=>'2026-12-09'];
$oldMatch=carrier_inbox_matches([$lineOld],[7],$index);
check_inbox($oldMatch['allOld'] && $oldMatch['lines'][0]['trips']===[ $old ],'Only old uniquely matched document is hidden');
check_inbox(!carrier_inbox_matches([$lineCurrent],[7],$index)['allOld'],'The cutoff includes 9 December');
check_inbox(!carrier_inbox_matches([$lineOld,$lineCurrent],[7],$index)['allOld'],'Mixed periods stay visible');
$unknown=carrier_inbox_matches([['container'=>$old['container'],'date'=>null]],[7],$index);
check_inbox(!$unknown['allOld'] && !$unknown['lines'][0]['unique'],'Undated observations are manual and stay visible');
check_inbox(carrier_inbox_matches([], [7],$index)['allOld']===false,'Unread files stay visible');
check_inbox(!carrier_inbox_matches([$lineOld],[7,8],$index)['allOld'],'Ambiguous matches stay visible');
check_inbox(carrier_inbox_matches([['container'=>$old['container'],'date'=>'2026-12-22']],[7],$index)['lines'][0]['unique'],'14 days are inclusive');
check_inbox(!carrier_inbox_matches([['container'=>$old['container'],'date'=>'2026-12-23']],[7],$index)['lines'][0]['trips'],'The fifteenth day is outside the window');
$xml='<Файл><ТаблСчФакт><СведТов НаимТов="Перевозка" Контейнер="DEGU1234567" ДатаРейса="09.12.2026"/></ТаблСчФакт></Файл>';
$extracted=carrier_inbox_trip_lines(carrier_inbox_xml($xml)['lines']);
check_inbox($extracted===[ $lineCurrent ],'XML service evidence has its own date and container');
check_inbox(carrier_inbox_trip_lines(carrier_inbox_text_trip_lines("Счет DEGU1234567 от 09.12.2026\nРейс ABCU1234567\n"))
    ===[['container'=>$old['container'],'date'=>null]],'The invoice date does not become a trip date');
$pdf="ИНН 1111111111 (банк)\nПоставщик Тест ИНН\n    (Исполнитель): 123456789012 адрес\nПокупатель ИНН 2222222222";
check_inbox(carrier_inbox_pdf_seller($pdf)==='123456789012','Only the identified seller block supplies INN');
$continuation="2  Транспортные услуги по маршруту: тест\n    дата выгрузки 08.12.2026\n    Контейнер ABCU1234567\n"
    ."3  Транспортные услуги по маршруту: тест\n    Контейнер DEGU1234567\n    Итого: 123";
check_inbox(carrier_inbox_position_trips($continuation)===[ $lineOld ],'An explicit continuation date cannot cross the numbered position');
echo "Carrier received inbox matching and cutoff passed.\n";
