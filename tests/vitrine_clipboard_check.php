<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/local-admin/src/VitrineClipboard.php';
require dirname(__DIR__).'/app/local-admin/src/WorkspaceFleet.php';
require dirname(__DIR__).'/app/local-admin/src/WorkspaceFleetDetails.php';
require dirname(__DIR__).'/app/local-admin/src/bootstrap.php';
require dirname(__DIR__).'/app/local-admin/src/WorkspaceTripFormula.php';
require dirname(__DIR__).'/app/local-admin/src/WorkspaceCatalogs.php';
require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceInternationalDates.php';
require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceTripDates.php';
require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceVitrine.php';
require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceVitrineTripCopy.php';
require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceColumnFilters.php';
$checks = 0;
function verify(bool $condition, string $name): void {
    global $checks;
    if (!$condition) throw new RuntimeException($name);
    $checks++;
}
function sample(mixed $value, string $format = ''): array {
    $key = is_bool($value) ? 'boolValue' : (is_int($value) || is_float($value) ? 'numberValue' : 'stringValue');
    return ['effectiveValue'=>[$key=>$value], 'effectiveFormat'=>['numberFormat'=>['type'=>$format]]];
}

verify(vitrine_clipboard_kind(sample('79161234567', 'DATE'), 'Q') === 'text', 'A phone string with DATE decoration is still text');
verify(vitrine_clipboard_kind(sample('вывоз до 23:59 02.11', 'NUMBER'), 'D') === 'text', 'Mixed textual contents remain text');
verify(vitrine_clipboard_kind(sample(10, 'DATE'), 'F') === 'date', 'Numeric date serial uses its actual date format');
verify(vitrine_clipboard_kind(sample(10, 'TEXT'), 'J') === 'number', 'A numeric value remains numeric');
verify(vitrine_clipboard_kind(sample(false), 'T') === 'boolean', 'FALSE is not empty');
verify(vitrine_clipboard_kind(['effectiveFormat'=>['numberFormat'=>['type'=>'DATE']]], 'F') === 'date', 'Empty explicitly formatted date');
verify(vitrine_clipboard_kind(['effectiveFormat'=>['numberFormat'=>['type'=>'TIME']]], 'G') === 'time', 'Empty explicitly formatted time');
verify(vitrine_clipboard_kind([], 'B') === 'text', 'Unknown empty cell uses text');
verify(vitrine_clipboard_kind(['effectiveValue'=>['errorValue'=>['type'=>'N_A']]], 'Y') === 'text', 'Formula error is not a numeric format contract');
verify(vitrine_clipboard_kind(sample('anything'), 'A') === 'status', 'A belongs to the explicit local status catalog');

foreach ([
    ['835','08:35'], ['08:35','08:35'], ['08002000','08:00–20:00'], ['8-20','08:00–20:00'],
    ['с 8:05 до 20:40','08:05–20:40'], ['22:30 - 06:00','22:30–06:00'], ['', ''],
    ['24:00–20:00',null], ['08:60–20:00',null], ['08:00–20',null], ['08:00–',null],
] as [$raw,$expected]) {
    verify(vitrine_compact_input($raw,'time-range')===$expected,'Loading time or period normalizes '.$raw);
}
verify(vitrine_trip_compact_inputs([['letter'=>'G','label'=>'Время']])['G']==='time-range',
    'Only the trip loading-time field receives the range editor');

$clientCopy=vitrine_trip_client_copy_text([
    'kinds'=>array_fill_keys(['C','F','G','J','O','S'],'text'),
    'values'=>['F'=>'07.12.26','G'=>'0900','C'=>'с 08 до 12 - 05.12.26','J'=>'15000.25',
        'L'=>'Restricted contact','S'=>'Carrier name'],
], [
    'Автотранспорт'=>['Перевозчик'=>'Carrier name','Машина'=>'TEST TRACTOR / TEST TRAILER','Марка тягача'=>' TEST BRAND ',
        'Марка полуприцепа'=>'TEST TRAILER BRAND'],
    'Водитель'=>['ФИО'=>'Test Driver','Телефоны'=>'+7 000 000 00 04','Дата рождения'=>' 03.04.1988 '],
    'Водительское удостоверение'=>['Серия и номер ВУ'=>'12  34 567890'],
]);
verify($clientCopy===implode("\n",[
    'Постановка:','с 08 до 12 - 05.12.26','','15 000,25','Дата и время доставки: 07.12.26 09:00',
    '','','Машина: TEST TRACTOR / TEST TRAILER','Марка тягача: TEST BRAND','',
    'Водитель','ФИО: Test Driver','Телефоны: +7 000 000 00 04','Дата рождения: 03.04.1988',
    '','Водительское удостоверение','Серия и номер ВУ: 12  34 567890',
]), 'Client trip copy formats authorized values and excludes carrier and inaccessible contact');

$visibleVehicle=['kinds'=>['O'=>'text']];
$emptyOptionalFields=[
    'Автотранспорт'=>['Машина'=>'TEST TRACTOR','Марка тягача'=>' '],
    'Водитель'=>['ФИО'=>'Test Driver','Телефоны'=>'','Дата рождения'=>' '],
];
verify(vitrine_trip_client_copy_text($visibleVehicle,$emptyOptionalFields)==="Машина: TEST TRACTOR\n\nВодитель\nФИО: Test Driver\nТелефоны: —",
    'Client trip copy omits blank tractor brand and birth date while preserving existing placeholders');
verify(vitrine_trip_client_copy_text(['kinds'=>[]],[
    'Автотранспорт'=>['Машина'=>'TEST TRACTOR','Марка тягача'=>'TEST BRAND'],
    'Водитель'=>['ФИО'=>'Test Driver'],
])==="Водитель\nФИО: Test Driver", 'Client trip copy omits unavailable transport and document data');

$unloadContact=['id'=>1,'contact_name'=>'Диспетчер','phone'=>'+79990006001','phone_extension'=>null,'email'=>'',
    'original'=>'Диспетчер: +7 (999) 000 60 01, доб. 041; пропуск у КПП'];
verify(workspace_unload_contact_extension_value($unloadContact)==='041'
    && workspace_unload_primary($unloadContact)===$unloadContact['original'], 'Legacy extensions are shown and preserve their source');
$unloadContact['phone_extension']='007';
$unloadTrip=workspace_trip_unload_view([['pointId'=>1,'redirected'=>false]],
    [1=>$unloadContact+['address'=>'Учебная улица, 60']], [1=>['+7 (999) 000 60 02 доб. 0007']]);
verify(str_contains($unloadTrip['contact'],'доб. 007; пропуск у КПП') && str_contains($unloadTrip['contact'],'доб. 0007')
    && !str_contains($unloadTrip['contact'],'доб. 041'), 'Trip contacts retain the new extensions, source note and leading zeroes');
verify(workspace_unload_contact_preview($unloadTrip['contact'])===['label'=>'+7 (999) 000 60 01','count'=>'+1 конт.'],
    'A phone extension does not add a telephone to the compact count');
$unloadContact['phone_extension']='';
verify(workspace_unload_primary($unloadContact)==='Диспетчер: +7 (999) 000 60 01; пропуск у КПП'
    && workspace_unload_contact_extension_value($unloadContact)==='', 'Clearing a legacy extension preserves the other contact text');
$unloadContact['original']='Диспетчер: +7 (999) 000 60 01 (доб. 0); пропуск у КПП';
$unloadContact['phone_extension']=null;
verify(workspace_unload_contact_extension_value($unloadContact)==='0','An imported extension in parentheses can be a single zero');
$unloadContact['phone_extension']='007';
verify(workspace_unload_primary($unloadContact)==='Диспетчер: +7 (999) 000 60 01 доб. 007; пропуск у КПП',
    'Replacing an imported parenthesized extension does not duplicate it');

$containerRule=['typeColor'=>null,'threshold'=>24000,'warningColor'=>null];
foreach (['24001','24 001',"24\u{00A0}001","24\u{202F}001"] as $threshold) {
    $updatedRule=workspace_container_type_input(['C'=>$threshold],$containerRule);
    verify($updatedRule['threshold']===24001,'Container threshold preserves every digit');
}
verify(workspace_container_type_input(['C'=>''],$containerRule)['threshold']===null,'Container threshold can be cleared');
verify(workspace_trip_day_draft_date(-202611171)==='2026-11-17'
    && workspace_trip_day_draft_date(-202611172)==='2026-11-17','Both trip drafts inherit the calendar group date');
verify(workspace_trip_day_draft_date(-2026111710000)==='2026-11-17','A newly vacated gap carries its calendar date');
foreach ([-202611173,-202602291,-41,-1,202611171] as $row) {
    verify(workspace_trip_day_draft_date($row)===null,'Other and invalid draft numbers do not map to a group date');
}

foreach ([
    [['F'=>'17.11.26'],'18.11.26',false,'2026-11-17','2026-11-17'],
    [['F'=>'17.11.26'],'',false,'2026-11-17','2026-11-17'],
    [['F'=>''],'18.11.26',false,'undated','undated'],
    [['F'=>'neither date nor empty'],'18.11.26',false,'ambiguous','ambiguous'],
    [['F'=>'31.12-01.01.00'],'18.11.26',false,'1999-12-31','1999-12-31'],
    [['F'=>'17.11.26'],'2026-11-17',false,'2026-11-17',null],
    [['F'=>'','tripClipboardDay'=>'2026-11-17'],'18.11.26',false,'2026-11-17','2026-11-17'],
    [['F'=>'18.11.26','tripClipboardDay'=>'2026-11-17'],'18.11.26',true,'2026-11-18',null],
    [['F'=>'17.11.26'],'18.11.26',true,'2026-11-18',null],
] as [$values,$date,$move,$day,$storedPlacement]) {
    workspace_trip_update_loading_date($values,$date,$move);
    verify($values['F']===$date && ($values['tripClipboardDay']??null)===$storedPlacement
        && workspace_trip_display_group($values['F'],$values['tripClipboardDay']??null)===$day,
        'Only an explicit trip move changes the placement group when writing F');
}

foreach ([
    [['F'=>'','tripClipboardDay'=>'2026-12-12'],'2026-12-12'],
    [['F'=>'11.12.26','tripClipboardDay'=>'2026-12-12'],'2026-12-12'],
    [['F'=>'11–12/12/26'],'2026-12-11'],
    [['F'=>'31.12-01.01.00','tripClipboardDay'=>'1999-12-31'],'1999-12-31'],
    [['F'=>'11.12.26','tripClipboardDay'=>'undated'],null],
    [['F'=>'11.12.26','tripClipboardDay'=>'ambiguous'],null],
] as [$values,$date]) {
    verify(workspace_margin_trip_group_date($values)===$date,'The margin rule follows the calendar group');
}

$slotOrder=workspace_trip_slot_claim([101,102],1,[3=>103],false);
verify($slotOrder===['day-slots-v1:4',101,102,-1,-2,103],'Saving the third draft keeps two real gaps');
verify(workspace_trip_slot_projection($slotOrder,[102,103])===['before'=>[[1,1],[1,2]],'next'=>4],
    'Removing a record from the view preserves the identities of the surrounding gaps');
verify(workspace_trip_slot_projection($slotOrder,[103])===['before'=>[[0,1],[0,2]],'next'=>4],
    'A filtered view projects gaps without returning any occupied hidden or archived record IDs');
$active=[102,103];
$fullOrder=workspace_trip_slot_order($slotOrder,$active);
verify(workspace_trip_slot_claim($fullOrder,4,[3=>104],false)===null,'Concurrent second writes cannot consume the same draft twice');
verify(workspace_trip_slot_claim($fullOrder,4,[1=>104],false)===['day-slots-v1:4',101,102,104,-2,103],
    'Filling a gap retains the slot of an archived record and every neighboring entry');
verify(workspace_trip_slot_insert($slotOrder,$active,[104],103,false)===['day-slots-v1:4',101,102,-1,-2,104,103],
    'Shift paste inserts before its actual target without filling a day gap');
verify(workspace_trip_slot_insert($slotOrder,$active,[104,105],102,true)===['day-slots-v1:4',101,102,104,105,-1,-2,103],
    'A container series after a saved trip leaves the following gaps and trips in order');
$containerClaim=workspace_trip_slot_claim($fullOrder,4,[1=>104],true);
verify(workspace_trip_slot_insert($containerClaim,[102,104,103],[105,106],104,true)
    ===['day-slots-v1:4',101,102,104,105,106,-2,103],
    'A container series fills only the chosen gap and inserts immediately after it');
verify(workspace_trip_release_positions($slotOrder,[101,102,103],[103])
    ===[['day-slots-v1:4',101,102,-1,-2,-10000,'vacated-slots-v1:10001'],[103=>10000]],
    'A sparse day releases the exact removed position without changing the existing tail');
[$releasedOrder,$releasedRows]=workspace_trip_release_positions([], [101,102,103], [102]);
verify($releasedOrder===['day-slots-v1:1',101,-10000,103,'vacated-slots-v1:10001'] && $releasedRows===[102=>10000],
    'Removal within a compact day preserves its adjacent records and its original tail keys');
verify(workspace_trip_slot_projection($releasedOrder,[101,103])===['before'=>[[1,10000]],'next'=>1],
    'A released position is visible without sending the archived record ID');
verify(workspace_trip_restore_position($releasedOrder,10000,102)===['day-slots-v1:1',101,102,103,'vacated-slots-v1:10001'],
    'Restoring returns the archived record to its former position');
$claimedOrder=workspace_trip_slot_claim(workspace_trip_slot_order($releasedOrder,[101,103]),1,[10000=>104],false,10001);
verify(workspace_trip_restore_position($claimedOrder,10000,102)===null,
    'Restoring rejects a former position occupied by a new record');
verify(workspace_trip_slot_claim(workspace_trip_slot_order($claimedOrder,[101,103,104]),1,[10000=>105],false,10001)===null,
    'A repeated claim on a named vacated position cannot overwrite its occupant');
[$releasedAgain]=workspace_trip_release_positions($claimedOrder,[101,103,104],[104]);
verify($releasedAgain===['day-slots-v1:1',101,-10001,103,'vacated-slots-v1:10002'],
    'Later releases never reuse an occupied position key or advance the existing tail');
verify(workspace_trip_slot_claim(workspace_trip_slot_order($releasedOrder,[101,103]),1,[1=>104],false,10001)
    ===['day-slots-v1:2',101,-10000,103,104,'vacated-slots-v1:10001'], 'The original first tail slot can still be claimed');
verify(workspace_trip_drop_in_slot($slotOrder,[101,102,103],101,2)
    ===['day-slots-v1:4',102,-1,101,103],
    'Dropping in a middle gap closes the old place and preserves every other gap');
verify(workspace_trip_drop_in_slot([], [101,102], 101,1)
    ===['day-slots-v1:2',102,101],
    'Dropping in the first tail slot closes the original occupied place');
verify(workspace_trip_drop_in_slot($slotOrder,[101,102,103],104,3)===null,
    'Dropping on an occupied slot conflicts instead of appending');
verify(workspace_trip_slot_move($slotOrder,[101,102,103],103,101,false)===['day-slots-v1:4',103,101,102,-1,-2],
    'Moving a record leaves the relative order of all other records and gaps intact');
verify(workspace_trip_slot_move($slotOrder,[101,102,103],103,102,true)===['day-slots-v1:4',101,102,103,-1,-2],
    'A move across gaps can change physical placement while the record order stays the same');
verify(workspace_trip_remove_positions($slotOrder,[101,102,103],[101,103])===['day-slots-v1:4',102,-1,-2],
    'Explicit removal closes selected places and preserves the original gaps and tail');
verify(workspace_trip_remove_positions($releasedOrder,[101,103],[101])===['day-slots-v1:1',-10000,103,'vacated-slots-v1:10001'],
    'Explicit removal preserves a preexisting archive vacancy and its next identifier');
verify(workspace_trip_remove_positions([], [101], [101])===[],
    'Removing the last compact record introduces no saved positions');

foreach (['29.02.2024', '2024-02-29', '17.11.2026'] as $value) verify(vitrine_clipboard_accepts($value, 'date'), 'Valid date '.$value);
foreach (['29.02.2025', '31.04.2026', '2026-13-01', '17.11', '45200'] as $value) verify(!vitrine_clipboard_accepts($value, 'date'), 'Invalid date '.$value);
verify(vitrine_clipboard_accepts('2026-11-17T09:05:59', 'datetime'), 'ISO datetime');
verify(vitrine_clipboard_accepts('17.11.2026 9:05', 'datetime'), 'Local datetime');
verify(!vitrine_clipboard_accepts('29.02.2025 09:00', 'datetime'), 'Datetime validates calendar date');
verify(!vitrine_clipboard_accepts('17.11.2026 24:00', 'datetime'), 'Datetime validates clock');
verify(vitrine_clipboard_accepts('0:00', 'time'), 'Midnight');
verify(!vitrine_clipboard_accepts('12:60', 'time'), 'Invalid minute');
foreach (['0', '-1234,50', '1 234.50', "12\u{00A0}345", '82 500 ₽', '12,5%', '1.2e-3'] as $value) verify(vitrine_clipboard_accepts($value, 'number'), 'Valid numeric display '.$value);
foreach (['1 23', '12,34.5', '=1+2', 'текст', '17.11.2026'] as $value) verify(!vitrine_clipboard_accepts($value, 'number'), 'Invalid numeric display '.$value);
verify(vitrine_clipboard_accepts('false', 'boolean'), 'Boolean names');
verify(!vitrine_clipboard_accepts('0', 'boolean'), 'No implicit boolean conversion');
verify(vitrine_clipboard_accepts('  В   ПУТИ ', 'status', ['в пути', 'сдан']), 'Status normalized lookup');
verify(!vitrine_clipboard_accepts('сдал', 'status', ['сдан']), 'No guessed status aliases');
verify(!vitrine_clipboard_accepts('unknown', 'status'), 'Status needs actual catalog');
verify(vitrine_clipboard_accepts('А', 'text', ['А','Б']), 'Exact enum entry');
verify(!vitrine_clipboard_accepts('а', 'text', ['А','Б']), 'Enum does not silently rewrite case');
verify(vitrine_clipboard_accepts("<text>\n79161234567", 'text'), 'Plain text is retained as text');
verify(!vitrine_clipboard_accepts(str_repeat('я',20001), 'text'), 'Length limit');
foreach (['status','text','number','date','datetime','time','slot','boolean'] as $kind) verify(vitrine_clipboard_accepts('', $kind), 'Empty is allowed for '.$kind);
foreach (['800'=>'08:00','0800'=>'08:00','930'=>'09:30','2359'=>'23:59','0000'=>'00:00','8:00'=>'08:00','08:00:30'=>'08:00:30',''=>''] as $input=>$expected) verify(vitrine_time_input((string)$input)===$expected,'Time entry normalizes '.(string)$input);
foreach (['2400','1260','999','08','8','abcd'] as $input) verify(vitrine_time_input($input)===null,'Invalid time entry rejected '.$input);
foreach ([
    'Слот?'=>'Слот?',
    ' слот ? '=>'Слот?',
    '08–09/12/26'=>'08–09/12/26',
    '08/12/26 - 09/12/26'=>'08–09/12/26',
    '30/11–01/12/26'=>'30/11–01/12/26',
    '31/12/26–01/01/27'=>'31/12/26–01/01/27',
    '31/12-01/01/27'=>'31/12/26–01/01/27',
    '28–29/02/28'=>'28–29/02/28',
    '0012251026'=>'с 00 до 12 - 25.10.26',
    'с 00 до 12 - 25.10.26'=>'с 00 до 12 - 25.10.26',
    'с 00 до 12 - 25.10.2026'=>'с 00 до 12 - 25.10.26',
    '0823290228'=>'с 08 до 23 - 29.02.28',
    '0012290200'=>'с 00 до 12 - 29.02.00',
    ''=>'',
] as $input=>$expected) {
    verify(vitrine_slot_input((string)$input)===$expected,'Slot normalizes '.(string)$input);
    verify(vitrine_clipboard_accepts((string)$input,'slot'),'Slot accepts '.(string)$input);
}
foreach (['001225102','001225102026','2412251026','0024251026','0012310426','0012290227','слот? 12',
    '08–10/12/26','09–08/12/26','08–08/12/26','29/02–01/03/27','31/11–01/12/26','31/12–01/01/00'] as $input) {
    verify(vitrine_slot_input((string)$input)===null,'Invalid slot rejected '.$input);
    verify(!vitrine_clipboard_accepts((string)$input,'slot'),'Invalid slot paste rejected '.$input);
}
foreach (['09-13 18.06','7-2 4.6','23-01 29.02'] as $input) {
    verify(vitrine_legacy_slot_interval($input),'A previously saved yearless slot can be recognized');
    verify(!vitrine_clipboard_accepts($input,'slot'),'A yearless interval still needs a verified copy source');
}
foreach (['24-01 17.12','07-11 00.02','08-12 31.04','09-12 1.13','09-13 18.06.26','09-13 18.06 extra','09-13  18.06'] as $input) {
    verify(!vitrine_legacy_slot_interval($input),'Impossible or nonhistorical short slot rejected');
}
$moscowMidnight = new DateTimeImmutable('2026-11-24T21:00:00Z');
verify(!vitrine_date_in_window('14.11.26',10,60,$moscowMidnight),'Trip date 11 days ago is rejected');
verify(vitrine_date_in_window('15.11.26',10,60,$moscowMidnight),'Trip date 10 days ago is allowed');
verify(vitrine_date_in_window('25.11.26',10,60,$moscowMidnight),'Trip date today is allowed');
verify(vitrine_date_in_window('24.01.27',10,60,$moscowMidnight),'Trip date 60 days ahead across New Year is allowed');
verify(!vitrine_date_in_window('25.01.27',10,60,$moscowMidnight),'Trip date 61 days ahead is rejected');
verify(vitrine_date_in_window('',10,60,$moscowMidnight),'Clearing a trip date is allowed');
foreach (['251026'=>'25.10.26','25.10.26'=>'25.10.26','25.10.2026'=>'25.10.26',
    '2026-10-25'=>'25.10.26','290200'=>'29.02.00',''=>''] as $input=>$expected) {
    verify(vitrine_compact_input((string)$input,'date')===$expected,'Compact date normalizes '.$input);
}
foreach (['310426','290225','2510','25.10.1999','25.10.26 09:00'] as $input) {
    verify(vitrine_compact_input($input,'date')===null,'Compact date rejects '.$input);
}
foreach (['29022028','29.02.2028','2028-02-29'] as $input) {
    verify(vitrine_compact_input($input,'documentDate')==='29.02.2028','Full date normalizes '.$input);
}
foreach (['29.02.2026','31.02.2026','01.01.1900','2028-13-01','undated'] as $input) {
    verify(vitrine_compact_input($input,'documentDate')===null,'Full date rejects '.$input);
}
verify(vitrine_compact_display('legacy date','documentDate')==='legacy date','An untouched legacy date remains readable');
foreach (['0830'=>'08:30','800'=>'08:00','8:00'=>'08:00','23:59'=>'23:59',''=>''] as $input=>$expected) {
    verify(vitrine_compact_input((string)$input,'time')===$expected,'Compact time normalizes '.$input);
}
verify(workspace_expense_vat_gross('1 234,56','gross','22')==='1 234,56','Gross expense preserves pasted kopecks');
verify(workspace_expense_vat_gross('1 234,56','net','22')==='1 506,16','Expense from net rounds to kopecks');
verify(workspace_expense_vat_amounts(150616,'gross','22')['net']===123456,'Expense from gross rounds to kopecks');
verify(workspace_expense_vat_needs_review('50 000',null) && !workspace_expense_vat_needs_review('',null)
    && !workspace_expense_vat_needs_review('0',null) && !workspace_expense_vat_needs_review('50 000','0')
    && !workspace_expense_vat_needs_review('50 000','none'),'Only recorded expenses without a saved VAT rate need review');
verify(workspace_expense_vat_rate('none')==='none' && workspace_expense_vat_rate('0')==='0'
    && workspace_expense_vat_rate('15')===null,'No VAT, zero-rated VAT and unsupported rates stay distinct');
verify(workspace_trip_income_net_minor('122 000')===10000000 && workspace_trip_income_net_minor('1 234,56')===101193,
    'Gross freight income always uses 22% and rounds to kopecks');
verify(workspace_trip_expense_net_minor('60 000','20')===5000000 &&
    workspace_trip_expense_net_minor('60 000','none')===6000000 && workspace_trip_expense_net_minor('60 000','0')===6000000 &&
    workspace_trip_expense_net_minor('60 000',null)===null,'Freight expense uses only its saved VAT rate');
verify(workspace_trip_margin(['X'=>'122 000','Y'=>'60 000','tripExpenseVatRate'=>'20'])==='50 000' &&
    workspace_trip_margin(['X'=>'122 000','Y'=>'60 000'])==='', 'Trip margin uses both net amounts and omits unresolved legacy expenses');
foreach ([''=>'','0'=>'0','0,49'=>'0','0,50'=>'1','0,51'=>'1','-0,49'=>'0','-0,50'=>'-1',
    '-0,51'=>'-1','1 234,49'=>'1 234','1 234,50'=>'1 235','-1 234,50'=>'-1 235'] as $exact=>$shown) {
    verify(workspace_trip_margin_display((string)$exact)===$shown, "Trip margin display rounds $exact to whole rubles");
}
foreach (['24:00','12:60','08','08:00:15'] as $input) {
    verify(vitrine_compact_input($input,'time')===null,'Compact time rejects '.$input);
}
foreach (['BICU6658782','bicu 665878-2'] as $input) {
    verify(vitrine_container_input($input)==='BICU6658782','ISO example normalizes '.$input);
}
foreach (['BICU6658783','BICJ6658782','БICU6658782','BICU665878','BICU66587822','---'] as $input) {
    verify(vitrine_container_input($input)===null,'Invalid freight container rejected '.$input);
}
foreach (['25990'=>'25 990','25 990'=>'25 990',"25\u{202F}990"=>'25 990','0000'=>'0',''=>''] as $input=>$expected) {
    verify(vitrine_compact_input((string)$input,'weight')===$expected,'Weight formats '.$input);
}
foreach (['25.5','25,5','25кг','-25','+25','1 00'] as $input) {
    verify(vitrine_compact_input($input,'weight')===null,'Non-integer weight rejected '.$input);
}
foreach ([
    '25 273,5'=>'25 273,5',
    '26327.9'=>'26 327,9',
    "5\u{00A0}560.89"=>'5 560,89',
    '5 071,30'=>'5 071,3',
    '24500'=>'24 500',
    ''=>'',
] as $input=>$expected) {
    verify(vitrine_compact_input((string)$input,'decimal-weight')===$expected,'Decimal weight formats '.$input);
}
foreach (['5 071,355','5 071 / 5 560','1,000.00'] as $input) {
    verify(vitrine_compact_input($input,'decimal-weight')===null,'Invalid decimal weight rejected '.$input);
}
foreach ([
    ['20853,925/ 21951,5','20 853,925 / 21 951,5'],
    ['21951,5 / 20853,925','21 951,5 / 20 853,925'],
    ['20853.925','20 853,925'],
    [' / 21951.50','— / 21 951,5'],
    ['20853,925 /','20 853,925'],
    ['— / 21951,5','— / 21 951,5'],
    ['20853,9251 / 21951,5',null],
    ['20853 / 21951 / 23000',null],
    ['',''],
] as [$raw,$expected]) {
    verify(vitrine_compact_input($raw,'cargo-weights')===$expected,'Cargo weights normalize '.$raw);
}
verify(vitrine_trip_weight_paste('vyvoz','J') && !vitrine_trip_weight_paste('vyvoz','AI')
    && !vitrine_trip_weight_paste('vyvoz','AJ'),'Cargo weights preserve decimals and the slash when pasted');
foreach ([
    ['10 125 460,66','10 125 460,66'],
    ["10\u{00A0}125\u{202F}460.6",'10 125 460,60'],
    ["\u{00A0}2150,08\u{202F}",'2 150,08'],
    ['1234567','1 234 567'],
    ['1234567,00','1 234 567'],
    ['',''],
    ['10 125 460,666',null],
    ['10125 460,66',null],
    ['1,234.50',null],
    ['-1 250,50',null],
] as [$raw,$expected]) {
    verify(vitrine_compact_input($raw,'cargo-value')===$expected,'Cargo value keeps exact kopecks '.$raw);
}
foreach ([['1 000',true],['999,99',false],['99 999 998,99',true],['99 999 999',true],['99 999 999,01',false]] as [$raw,$accepted]) {
    verify(vitrine_cargo_value_in_range($raw)===$accepted,'Cargo value respects inclusive ruble limits '.$raw);
}
verify(vitrine_trip_weight_paste_value('Вес: 12 500,5 кг')==='125005','Weight paste preserves every digit');
verify(vitrine_trip_weight_paste_value('- 003,05 кг')==='00305','Weight paste retains leading zeroes in storage');
verify(vitrine_trip_weight_paste_value('')==='','An empty pasted weight can clear the cell');
try {
    vitrine_trip_weight_paste_value('кг');
    verify(false,'Pasted letters cannot clear a weight');
} catch (ApiError $error) {
    verify($error->publicCode==='invalid_weight','Pasted letters cannot clear a weight');
}
try {
    vitrine_trip_weight_paste_value('20853,925/21951,5');
    verify(false,'The vehicle weight does not concatenate a cargo-weight pair');
} catch (ApiError $error) {
    verify($error->publicCode==='invalid_weight','The vehicle weight rejects a cargo-weight pair');
}
foreach ([''=>'', '0'=>'0','999'=>'999','1 000'=>'1 000','50 000'=>'50 000','50 001'=>'50 001'] as $input=>$expected) {
    $formatted = vitrine_compact_input((string)$input,'weight');
    verify($formatted===$expected,'Weights stay formatted for existing rows '.$input);
    verify(vitrine_weight_in_range($formatted)===in_array($expected,['','1 000','50 000'],true),'Weight range boundary '.$input);
}
foreach ([
    ['а123аа77','аа1234197','А 123 АА 77 / АА1234 197','A123AA77','AA1234197'],
    ['ав1234‑7','а1234в7','АВ 1234-7 / А 1234 В-7','AB12347','A1234B7'],
    ['007авк19','01anm01','007 ABK 19 / 01 ANM 01','007ABK19','01ANM01'],
] as [$tractor,$trailer,$display,$tractorKey,$trailerKey]) {
    verify(workspace_fleet_trip_vehicle_label($tractor,$trailer)===$display,'Vehicle and trailer format '.$display);
    verify(workspace_fleet_trip_vehicle_key($display)===$tractorKey,'Trip keeps tractor lookup key '.$display);
    verify(workspace_fleet_trailer_profile_key($trailer)===$trailerKey,'Profile matches trailer '.$display);
    verify(workspace_fleet_trailer_key($tractor)==='','Tractor remains visible '.$display);
}
verify(workspace_fleet_trailer_profile_key('АВ1234-7')==='AB12347'
    && workspace_fleet_trailer_key('АВ1234-7')==='','Belarusian trailer profile format does not hide a matching tractor entry');
verify(workspace_fleet_plate_format('1234ів7',true)==='1234 ІВ-7','Belarusian two-row trailer and letter І');
verify(workspace_fleet_trailer_profile_key("АІ-7\n1234")==='AI12347'
    && workspace_fleet_plate_format('АІ-7 1234',true)==='АІ 1234-7','Belarusian type 3 keeps its region after reading both lines');
verify(workspace_fleet_trailer_profile_key('ABCD')==='','Trailer requires letters, digits and region');
foreach ([
    '=20+35+20'=>'75',
    '=(30+40)+3*9333'=>'28069',
    '=1000+2*5-3'=>'1007',
    '=2999/3+1/3'=>'1000',
    '=2,5*(400-(-400))'=>'2000',
    '=5000/(−10+5)'=>'-1000',
    '=1/123456789*123456789*1000'=>'1000',
    '=1 234 567 + 8'=>'1234575',
    "=(1\u{00A0}234,50+1\u{202F}765,50)*2"=>'6000',
] as $formula=>$result) {
    verify(WorkspaceTripFormula::evaluate($formula)===$result,'Exact trip formula '.$formula);
}
foreach (['w','W','км','КМ','km','KM','Км','kM'] as $alias) {
    $formula='=20000+'.$alias.'*150';
    verify(WorkspaceTripFormula::usesDistance($formula)
        && WorkspaceTripFormula::evaluate($formula,300)==='65000'
        && WorkspaceTripFormula::evaluate($formula,400)==='80000','Live mileage formula '.$alias);
}
verify(WorkspaceTripFormula::evaluate('=29 110*км',47)==='1368170','Expense formula treats grouped digits as one number');
verify(!WorkspaceTripFormula::usesDistance('=20000+300*150'),'Numeric expense is independent of mileage');
verify(!WorkspaceTripFormula::usesDistance('=20000+WK*150'),'Only whole mileage aliases are recognized');
foreach ([
    '='=>'invalid_formula',
    '=2(2000)'=>'invalid_formula',
    '=29 11*2'=>'invalid_formula',
    '=29 1100*2'=>'invalid_formula',
    '=1 234  567'=>'invalid_formula',
    '=sum(2,3)'=>'invalid_formula',
    '=20000+W*150'=>'invalid_formula',
    '=2000/(1-1)'=>'formula_division',
    '=1999/2'=>'formula_fraction',
    '=10000000000000000*1000'=>'formula_overflow',
] as $formula=>$code) {
    $caught=null;
    try { WorkspaceTripFormula::evaluate($formula); } catch (ApiError $error) { $caught=$error->publicCode; }
    verify($caught===$code,'Trip formula validation '.$formula);
}
(static function (): void {
    $rows=[['rowIndex'=>-1,'tripDraft'=>true,'draftSlot'=>true]];
    $columns=[['letter'=>'J','label'=>'Вес (брутто)'],['letter'=>'W','label'=>'КМ'],['letter'=>'X','label'=>'Доход'],['letter'=>'AI','label'=>'Вес груза (нетто)']];
    $escape=static fn($value): string=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
    $columnClass=static fn(array $column): string=>'';
    ob_start();
    require dirname(__DIR__).'/app/local-admin/views/vitrine-rows.php';
    $html=ob_get_clean();
    preg_match_all('/<td data-edit-cell data-formula-input[^>]*data-column="([^"]+)"/',$html,$matches);
    verify($matches[1]===['J','W','X'],'A new trip exposes formula input for gross weight, mileage and income');
})();
$snapshot=[
    1=>['text'=>'\"22\": {escaped}', 'nested'=>[22=>['formattedValue'=>'wrong']]],
    22=>['formattedValue'=>'чек №2 {вложение}', 'nested'=>[['example'=>'}']]],
    26=>['formattedValue'=>''],
];
$blob=gzcompress(json_encode($snapshot,JSON_THROW_ON_ERROR));
verify(vitrine_filter_cell_metadata($blob,[22=>true,26=>true])===array_intersect_key(blob_json($blob),[22=>true,26=>true]),
    'Column filter projection preserves selected cells with nested braces and numeric keys');
verify(vitrine_filter_cell_metadata($blob,[27=>true])===[],'An absent projected column stays empty');
$demoGrid=['slug'=>'table-demo'];
verify(workspace_column_filter_matches($demoGrid,['A'=>"  Ёлка\u{00A0}№ 2 ",'B'=>false],
    ['A'=>['mode'=>'contains','value'=>'елка №'],'B'=>['mode'=>'equals','value'=>'FALSE']]),
    'Column filters combine normalized text and exact displayed values');
verify(!workspace_column_filter_matches($demoGrid,['A'=>'40','B'=>'filled'],
    ['A'=>['mode'=>'equals','value'=>'40'],'B'=>['mode'=>'equals','value'=>'']]),'Exact empty filters distinguish filled cells');
$alternatives=[
    'A'=>[['mode'=>'equals','value'=>'Казань'],['mode'=>'contains','value'=>'тул'],['mode'=>'equals','value'=>'']],
    'B'=>['mode'=>'equals','value'=>'40'],
];
verify(workspace_column_filter_matches($demoGrid,['A'=>'Казань','B'=>'40'],$alternatives),
    'The first exact condition can satisfy a column filter');
verify(workspace_column_filter_matches($demoGrid,['A'=>'Тула','B'=>'40'],$alternatives),
    'A text alternative matches while another column uses the legacy single condition');
verify(workspace_column_filter_matches($demoGrid,['B'=>'40'],$alternatives),
    'An empty value can be one of several alternatives');
verify(!workspace_column_filter_matches($demoGrid,['A'=>'Омск','B'=>'40'],$alternatives)
    && !workspace_column_filter_matches($demoGrid,['A'=>'Казань','B'=>'20'],$alternatives),
    'Every filtered column must have a matching condition');
(static function (): void {
    require_once dirname(__DIR__).'/app/local-admin/src/Workspace.php';
    $observerEdo=WORKSPACE_TRIP_OBSERVER_EDO_COLUMN;
    $settings=['order'=>['AH','AG','H'],'hidden'=>['AH'],'pinned'=>['H'],'widths'=>['AG'=>230]];
    verify(workspace_prune_preference_columns($settings,['H','AG',$observerEdo,'AH'],'vyvoz')===
        array_replace($settings,['order'=>['AH','AG',$observerEdo,'H']]),
        'The observer operator follows AG in a saved order without changing other preferences');
    $columns=[['letter'=>'AG'],['letter'=>$observerEdo,'tripObserverCatalog'=>1],['letter'=>'AH']];
    verify(array_column(workspace_trip_view_columns($columns,''),'letter')===['AG',$observerEdo,'AH'] &&
        array_column(workspace_trip_view_columns($columns,'terminal-expenses'),'letter')===['AG','AH'] &&
        array_column(workspace_trip_view_columns($columns,'counterparty-settlements'),'letter')===['AG','AH'],
        'The observer operator only expands the main trip view');
    $parties=[
        1=>['label'=>'A','operator'=>'Контур','active'=>true,'roles'=>['I'=>'Да','J'=>'Нет']],
        2=>['label'=>'B','operator'=>'','active'=>true,'roles'=>['I'=>'Да','J'=>'Да']],
        3=>['label'=>'C','operator'=>'Контур','active'=>true,'roles'=>['I'=>'Да','J'=>'Да']],
    ];
    verify(workspace_trip_ordered_party_ids('AE',['tripObserverIds'=>[3]],1)===[1] &&
        workspace_trip_ordered_party_ids('AE',['tripConsigneeIds'=>[3,2,1]],1)===[3,2,1],
        'AE keeps its own ordered list and the old primary reference as a fallback');
    verify(workspace_trip_ordered_party_operators([3,2,1],$parties)==='Контур · — · Контур' &&
        workspace_trip_ordered_party_operators([2],$parties)==='',
        'AF keeps missing and repeated operators in a list and a blank for a single missing operator');
    verify(workspace_trip_ordered_party_available('AE',$parties[1]) &&
        !workspace_trip_ordered_party_available('AG',$parties[1]),
        'The consignee and observer role constraints are independent');

    $currentTable=['id'=>1,'slug'=>'vyvoz','title'=>'Автовывоз'];
    $data=['table'=>$currentTable,'tripDateToday'=>'2026-12-03','tripGeneralDrafts'=>[]];
    $columns=array_map(static fn(string $letter): array=>['letter'=>$letter,'label'=>$letter],
        ['E','H','BK','BL','CO','CP']);
    $initialLayout=workspace_grid_initial_columns($columns,['settings'=>[
        'order'=>['H','E','BK','CP','BL','CO','Z'],'hidden'=>['CO','CP','Z'],'pinned'=>['BL','CO','Z'],
    ]]);
    $rows=[['rowIndex'=>41,'values'=>['BL'=>'100','CO'=>'—','CP'=>'—']]];
    $tripDraft=['baseHash'=>str_repeat('a',64)];
    $initialTripWindow=['start'=>0,'end'=>3,'length'=>3,'entries'=>[
        ['divider'=>['key'=>'2026-12-03','label'=>'3 декабря']],
        ['row'=>41,'day'=>'2026-12-03','ariaRow'=>2],
        ['draft'=>-2026120301,'draftLabel'=>1,'day'=>'2026-12-03','anchor'=>41,'ariaRow'=>3],
    ]];
    $catalogGrid=$directory=null;
    $columnFilters=$filterColumns=[];
    $showDraftRows=$canReorderCatalogRows=$loginArrival=false;
    $isAvtovyvoz=true;
    $tripClientCopy=true;
    $gridWidth=$defaultGridWidth='full';
    $tripView='terminal-expenses';
    $escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
    $columnClass=static fn(array $column): string=>'';
    ob_start();
    require dirname(__DIR__).'/app/local-admin/views/vitrine-table.php';
    $html=ob_get_clean();

    $document=new DOMDocument();
    $document->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath=new DOMXPath($document);
    verify((int)$xpath->evaluate('count(//table[@data-trip-client-copy])')===1,
        'Manager copy mode is exposed to the grid');
    $letters=static fn(string $query): array=>array_map(
        static fn(DOMAttr $column): string=>$column->value,iterator_to_array($xpath->query($query)));
    $visible=['BL','H','E','BK'];
    verify($letters('//thead//th[not(@hidden)]/@data-column')===$visible
        && $letters('//colgroup/col[not(@hidden)]/@data-column')===$visible,
        'The first terminal-expense frame filters and orders both headings and columns');
    foreach ([41,-2026120301,-1] as $row) {
        $selector='//tr[@data-row-number="'.$row.'"]/td';
        verify($letters($selector.'[not(@hidden)]/@data-column')===$visible
            && $letters($selector.'[@hidden]/@data-column')===['CO','CP'],
            'Initial rows and both kinds of drafts follow heading visibility and keep hidden cells available');
    }
    verify((int)$xpath->evaluate('count(//tbody/tr[@data-trip-date-divider or @data-virtual-spacer]/td[@colspan="5"])')===3,
        'Day divider and virtual spacers span the visible columns including the row number');
    verify((int)$xpath->evaluate('count(//tbody[@data-trip-drafts]/tr)')===0
        && (int)$xpath->evaluate('count(//template[@data-trip-day-draft-template]/tr)')===1,
        'Grouped mode mounts only the calendar drafts and provides a template for subsequent windows');
    $manifest=['rowIds'=>[42,41],'tripDateToday'=>'2026-12-03','tripDateGroups'=>[
        ['key'=>'undated','label'=>'','rowId'=>42,'count'=>1],
        ['key'=>'2026-12-03','label'=>'3 декабря','rowId'=>41,'count'=>1],
    ]];
    $window=workspace_trip_initial_window($manifest,true,0,null,320);
    verify($window['entries'][0]['row']===42 && isset($window['entries'][1]['divider']),
        'An existing undated trip remains visible without an undated divider');
    $monthly=['rowIds'=>[42,41,43,44],'tripDateToday'=>'2026-12-07','tripDateGroups'=>[
        ['key'=>'undated','label'=>'','rowId'=>42,'count'=>1],
        ['key'=>'2026-11-03','month'=>'2026-11','label'=>'НОЯБРЬ 26','rowId'=>41,'count'=>1],
        ['key'=>'2026-11-28','month'=>'2026-11','label'=>'НОЯБРЬ 26','rowId'=>43,'count'=>1],
        ['key'=>'2026-12-07','month'=>'2026-12','label'=>'ДЕКАБРЬ 26','rowId'=>44,'count'=>1],
    ]];
    $monthWindow=workspace_trip_initial_window($monthly,false,10,
        ['top'=>1,'row'=>'43','day'=>'2026-11-28','offset'=>4],320,groupByMonth:true);
    verify(array_column(array_column($monthWindow['entries'],'divider'),'label')===['НОЯБРЬ 26','ДЕКАБРЬ 26']
        && array_column($monthWindow['entries'],'row')===$monthly['rowIds'] && $monthWindow['top']===100,
        'Initial month view keeps each exact date, adds only one header per month and restores the row offset');
    $initialTripRows=[['divider'=>$monthly['tripDateGroups'][3]+['summary'=>'Устаревшие итоги']]];
    $monthData=$data;
    $data['tripDateToday']=$monthly['tripDateToday'];
    $visibleColspan=5;
    ob_start();
    require dirname(__DIR__).'/app/local-admin/views/vitrine-rows.php';
    $monthHtml=ob_get_clean();
    unset($initialTripRows);
    $data=$monthData;
    $document->loadHTML('<meta charset="utf-8"><table>'.$monthHtml.'</table>',LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath=new DOMXPath($document);
    verify($xpath->evaluate('string(//tr[@data-trip-today and not(@aria-hidden)]/td/span)')==='ДЕКАБРЬ 26'
        && (int)$xpath->evaluate('count(//span[@title] | //small)')===0,
        'The month divider renders only the accessible month and year, without a tooltip or stale summary');
    $vacatedDay=['rowIds'=>[],'tripDateToday'=>'2026-12-07','tripDateGroups'=>[
        ['key'=>'2026-12-07','label'=>'7 декабря','rowId'=>null,'count'=>0,'slots'=>['before'=>[[0,10000]],'next'=>1]],
    ]];
    $vacatedWindow=workspace_trip_initial_window($vacatedDay,true,0,null,640);
    $vacatedDrafts=array_slice($vacatedWindow['entries'],1);
    verify(array_column($vacatedDrafts,'draftLabel')===[10,...range(1,9)]
        && $vacatedDrafts[0]['draft']===-2026120710000,
        'Initial day view displays an ordinary unused number and keeps the original vacancy key');

    unset($data['tripDateToday']);
    $data['tripGeneralDrafts']=[-1,-2];
    $initialTripWindow['length']=4;
    ob_start();
    require dirname(__DIR__).'/app/local-admin/views/vitrine-table.php';
    $html=ob_get_clean();
    $document->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath=new DOMXPath($document);
    verify($xpath->evaluate('string(//tbody[@data-trip-drafts]/@data-initial-draft-keys)')==='[-1,-2]'
        && (int)$xpath->evaluate('count(//tbody[@data-trip-drafts]/tr[@data-row-number])')===1
        && (int)$xpath->evaluate('count(//tbody[@data-trip-drafts]/tr[@data-virtual-spacer])')===0,
        'A partial window sends all draft keys with one seed row');

    $tripViewFragment=true;
    ob_start();
    require dirname(__DIR__).'/app/local-admin/views/vitrine-table.php';
    $html=ob_get_clean();
    $document->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath=new DOMXPath($document);
    verify((int)$xpath->evaluate('count(//tbody[@data-trip-drafts]/tr[@data-row-number])')===2
        && (int)$xpath->evaluate('count(//tbody[@data-trip-drafts]/@data-initial-draft-keys)')===0,
        'View fragments retain all draft rows for older open tabs');
})();

require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceInternationalRegisters.php';
$internationalColumns=array_column(workspace_international_register_columns('main'),null,'letter');
$internationalColors=[];
foreach ($internationalColumns as $column) {
    if (isset($column['colorGroup'])) $internationalColors[$column['colorGroup']][]=$column['displayLetter'];
}
verify($internationalColors['yellow']===['AF','AG','AH'] &&
    $internationalColors['green']===['AI','AJ','AK','AL','AM','AN','AO','AP','AQ','AR','AS'] &&
    array_column(workspace_international_register_columns('req'),'colorGroup')===[],
    'Only the approved International main columns carry the green and yellow fills');
verify($internationalColumns['AC']['displayLetter']==='AB' &&
    $internationalColumns['AC']['label']==='ATA (ETA другим цветом/шрифтом)' &&
    !isset($internationalColumns['AC']['colorGroup']) &&
    $internationalColumns['AB']['displayLetter']==='AU' &&
    $internationalColumns['AB']['label']==='ETA' && $internationalColumns['AB']['colorGroup']==='blue' &&
    array_search('AC',array_keys($internationalColumns),true)<array_search('AB',array_keys($internationalColumns),true),
    'International keeps original actual and estimated arrival keys with the new display order');
$legacyMain=array_values($internationalColumns);
$layout=workspace_international_register_layout(['slug'=>'international','columns'=>array_reverse($legacyMain)]);
verify(count($layout['columns'])===47 && $layout['defaultHiddenColumns']===['Z','AB'] &&
    array_column($layout['columns'],'letter')===array_column($legacyMain,'letter') &&
    array_column(array_slice($layout['columns'],0,5),'displayLetter')===['A','B','C','D','E'] &&
    array_column(array_slice($layout['columns'],26,4),'letter')===['AA','AC','AD','AE'],
    'International main layout restores sheet order while keeping planned date fields available');
$requestLayout=workspace_international_register_layout(['slug'=>'international-requests',
    'columns'=>workspace_international_register_columns('req')]);
verify(array_column(array_slice($requestLayout['columns'],0,6),'letter')===['F','B','C','D','E','A'] &&
    array_column(array_slice($requestLayout['columns'],0,6),'displayLetter')===['A','B','C','D','E','F'] &&
    !isset($requestLayout['defaultHiddenColumns']),
    'International requests retain original storage keys behind the sheet order');
foreach (['C','D','H'] as $manualField) vitrine_require_manual_field($requestLayout,$manualField);
verify(workspace_international_request_staff_field('international-requests','C') &&
    workspace_international_request_staff_field('international-requests','D') &&
    !workspace_international_request_staff_field('international','D'),
    'Only Requests restrict the KAM and logistician to the named accounts');
verify(WORKSPACE_INTERNATIONAL_REQUEST_DERIVED_FIELDS===['F','U','V'],
    'The request reference and timestamps remain automatic while KAM is editable');
require_once dirname(__DIR__).'/app/local-admin/src/WorkspaceGridPreferences.php';
foreach ([$layout,$requestLayout] as $register) {
    $currentVersion=$register['columnOrderVersion'];
    $letters=array_column($register['columns'],'letter');
    $legacyDefaults=['settings'=>['order'=>array_reverse($letters),'pinned'=>[$letters[1]],
        'hidden'=>[$letters[0]],'widths'=>[$letters[0]=>211]],'version'=>4];
    $defaults=workspace_upgrade_grid_order($register,$legacyDefaults);
    $defaults['settings']+=['hidden'=>$register['defaultHiddenColumns']??[]];
    $personal=['settings'=>null,'version'=>0];
    $rendered=workspace_grid_initial_columns($register['columns'],
        workspace_effective_preferences($register,$personal,$defaults,false));
    verify(array_column($rendered['columns'],'letter')===$letters && !$rendered['pinned'] &&
        array_keys($rendered['hidden'])===($register['defaultHiddenColumns']??[]) &&
        $rendered['widths'][$letters[0]]===211,
        'International restores the sheet layout and retains system widths');
    $newDefaults=$legacyDefaults+['columnOrderVersion'=>$currentVersion];
    verify(workspace_upgrade_grid_order($register,$newDefaults)===$newDefaults,
        'International accepts system changes made after the reset');
}
verify($internationalColumns['W']['label']==='SD  / можно еще назвать - авто-вывоз ДЛТК' &&
    $internationalColumns['W']['editor']==='pickup' && $internationalColumns['X']['label']==='маршрут заявки' &&
    !isset($internationalColumns['X']['editor']),
    'International route and pickup occupy separate fields and keep their original keys');
verify(workspace_international_register_value('international','W','Да · Пример адреса')==='Да · Пример адреса' &&
    workspace_international_register_value('international','X','Маршрут через порт')==='Маршрут через порт',
    'International pickup validation does not normalize the separate route field');

echo 'PASS '.$checks." clipboard format, arithmetic and column filter checks\n";
