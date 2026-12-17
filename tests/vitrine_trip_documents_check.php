<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';

function trip_documents_check(mixed $actual,mixed $expected,string $scenario): void {
    if ($actual!==$expected) throw new RuntimeException($scenario);
}

$foreign=workspace_fleet_legacy_trip_documents(
    "AB 0000001, выдан 01.02.2020, код органа 123, идентификационный номер 1000000A001AA1\n"
    ."Дата рождения: 03.04.1980\nНомер ВУ: 1AB 0000002\nДата выдачи ВУ:\n05.06.2021-05.06.2041"
);
trip_documents_check($foreign['values'],[
    'J'=>'AB 0000001','N'=>'','O'=>'01.02.2020','P'=>'03.04.1980',
    'K'=>'1AB 0000002','L'=>'05.06.2021','M'=>'05.06.2041',
],'Foreign passport and two licence dates map to their own fields.');
trip_documents_check($foreign['additional'],[
    'Код органа'=>'123','Идентификационный номер'=>'1000000A001AA1',
],'Explicitly labelled additional passport information is retained.');
trip_documents_check($foreign['remaining'],'','Fully recognised data leaves no duplicate source text.');

$oneLetterPassport=workspace_fleet_legacy_trip_documents(
    "Паспорт серия n, номер 00000017 выдан Учебным отделом, 01.02.2020"
);
trip_documents_check([$oneLetterPassport['values']['J'],$oneLetterPassport['values']['N'],
    $oneLetterPassport['values']['O'],$oneLetterPassport['remaining']],
    ['N00000017','Учебным отделом','01.02.2020',''],'One-letter passport is mapped without dropping leading zeros.');
foreach (['000000009'=>'000000009','0000000010'=>'00 00 000010','ab 0000011'=>'AB 0000011',
    'n-00000017'=>'N00000017','N0000017'=>null,'N000000017'=>null] as $input=>$expected) {
    trip_documents_check(workspace_fleet_passport_format((string)$input),$expected,'Passport format: '.$input);
}

$passportInputCases=['TJK000000137'=>'000000137','tjk - 000000137'=>'000000137',
    'TJK00000137'=>null,'TJK0000000137'=>null,'TJK00000013A'=>null,'ABC000000137'=>null];
foreach ($passportInputCases as $input=>$expected) {
    trip_documents_check(workspace_fleet_passport_format($input,allowCountryCode:true),$expected,'Passport entry: '.$input);
}
trip_documents_check(workspace_fleet_passport_format('TJK000000137'),null,'Reading historical formats does not strip a stored prefix.');
$previous=array_fill_keys(array_values(workspace_fleet_document_fields()),null);
$saved=workspace_fleet_validate_documents($previous,['J'=>'TJK000000137'],passportInputName:'G');
trip_documents_check($saved['passport_number'],'000000137','New driver saves only the number with leading zeros.');

$domestic=workspace_fleet_legacy_trip_documents('00 00 000003 выдан Учебным отделом, дата выдачи 7.8.2020 · ВУ 0000 000004, выдано 09.10.2021');
trip_documents_check([$domestic['values']['J'],$domestic['values']['N'],$domestic['values']['O'],
    $domestic['values']['L'],$domestic['remaining']],
    ['00 00 000003','Учебным отделом','07.08.2020','09.10.2021',''],'Domestic format and one-digit dates.');

$unclear='Не указан вид документа 123456789, уточнить дату 31.02.2020';
$unparsed=workspace_fleet_legacy_trip_documents($unclear);
trip_documents_check(array_filter($unparsed['values']),[],'Ambiguous values are left out of document fields.');
trip_documents_check($unparsed['remaining'],$unclear,'Ambiguous legacy text remains visible.');

$range=workspace_fleet_legacy_trip_documents('Номер ВУ: 0000 000009, дата выдачи ВУ: 05.06.2041-05.06.2021');
trip_documents_check([$range['values']['L'],$range['values']['M']],['',''],'Reversed licence dates are left unassigned.');
trip_documents_check($range['remaining'],'дата выдачи ВУ: 05.06.2041-05.06.2021','The ambiguous range is retained.');

$expiry=workspace_fleet_legacy_trip_documents('Паспорт AB 0000001 выдан Учебным отделом, дата окончания 07.08.2030');
trip_documents_check([$expiry['values']['N'],$expiry['values']['O']],['',''],'An expiry date cannot become a passport issue date.');
trip_documents_check($expiry['remaining'],'выдан Учебным отделом, дата окончания 07.08.2030','The unmapped passport text is retained.');

foreach (['Дата рождения: 03.04.1980XYZ','Дата выдачи ВУ: 05.06.2021.99'] as $invalid) {
    $parsed=workspace_fleet_legacy_trip_documents($invalid);
    trip_documents_check(array_filter($parsed['values']),[],'Partial date tokens cannot populate structured fields.');
    trip_documents_check($parsed['remaining'],$invalid,'The incomplete date token is retained.');
}
$code=workspace_fleet_legacy_trip_documents('Паспорт AB 0000001, код органа 123.45');
trip_documents_check([$code['additional'],$code['remaining']],[[],'код органа 123.45'],'A partial authority code is retained only in the source.');
trip_documents_check(workspace_fleet_legacy_trip_documents('Паспорт AB 0000001, 0')['remaining'],'0','A zero remainder remains visible.');

$explicit=workspace_fleet_legacy_trip_documents("Паспорт серия AB, номер 0000001 выдан 01.02.2020\nНомер В.У.: 1AB 0000002\nВ.У. действует до 05.06.2041");
trip_documents_check([$explicit['values']['J'],$explicit['values']['M'],$explicit['remaining']],
    ['AB 0000001','05.06.2041',''],'Lettered series and abbreviated licence expiry.');
$after=workspace_fleet_legacy_trip_documents("Паспорт AB 0000001 выдан Учебным отделом\n07.08.2030 — дата окончания");
trip_documents_check($after['values']['O'],'','A date described as expiry afterwards cannot become the issue date.');
trip_documents_check($after['remaining'],"выдан Учебным отделом\n07.08.2030 — дата окончания",'Unmapped expiry on the next line is retained.');
$short=workspace_fleet_legacy_trip_documents('Паспорт AB 0000001, код органа 123 - 45');
trip_documents_check([$short['additional'],$short['remaining']],[[],'код органа 123 - 45'],'Incomplete split code is left intact.');

foreach (['05.06.2041 — дата окончания','05.06.2041 — срок действия',
    'Дата выдачи ВУ: 05.06.2021 - 05.06.2041.99'] as $invalid) {
    $parsed=workspace_fleet_legacy_trip_documents("Номер ВУ: 0000 000009\n".$invalid);
    trip_documents_check([$parsed['values']['L'],$parsed['values']['M']],['',''],'An ambiguous or damaged licence date is unassigned.');
    trip_documents_check($parsed['remaining'],$invalid,'The full licence date remains visible.');
}
$unlabelledRange=workspace_fleet_legacy_trip_documents("Номер ВУ: 0000 000009\n05.06.2021 - 05.06.2041");
trip_documents_check([$unlabelledRange['values']['L'],$unlabelledRange['values']['M'],$unlabelledRange['remaining']],
    ['05.06.2021','05.06.2041',''],'A complete range directly following a licence number is supported.');

echo "Trip document checks passed.\n";
