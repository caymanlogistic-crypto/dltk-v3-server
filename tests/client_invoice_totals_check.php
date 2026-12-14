<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/VitrineClipboard.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

$first=['price'=>'1 250,50','quantity'=>'2','vat'=>'22'];
$second=['price'=>'500','quantity'=>'1','vat'=>'22'];
$fraction=['price'=>'0,15','quantity'=>'0.1','vat'=>'none'];
$cases=[
    [[$first,$second],['net'=>'3 001','vat'=>'660,22','gross'=>'3 661,22']],
    [[$fraction],['net'=>'0,02','vat'=>'0','gross'=>'0,02']],
    [[['price'=>'0','quantity'=>'1','vat'=>'0']],['net'=>'0','vat'=>'0','gross'=>'0']],
    [[$first,['price'=>'','quantity'=>'1','vat'=>'22']],null],
    [[$first,['price'=>'10','quantity'=>'1','vat'=>'']],null],
    [[],null],
];
foreach ($cases as [$lines,$expected]) {
    if (client_invoice_totals($lines)!==$expected) throw new RuntimeException('Unexpected client invoice totals.');
}
$roundedPrice=['product'=>'fixture-product','text'=>'Перевозка','price'=>'36,89','quantity'=>'1','vat'=>'22'];
$roundingDetails=[
    'lines'=>[$roundedPrice],'tripSources'=>[['original'=>4500]],
    'seller'=>'fixture-seller','buyer'=>'fixture-buyer','contract'=>'fixture-contract','currency'=>'fixture-currency',
];
$record=['details'=>json_encode($roundingDetails,JSON_THROW_ON_ERROR),'onec_status'=>'ready'];
$resolved=trip_billing_details($record);
if (client_invoice_totals($resolved['lines'])!==['net'=>'36,89','vat'=>'8,11','gross'=>'45']
    || client_invoice_totals(trip_billing_details(array_replace($record,['onec_status'=>'saved']))['lines'])['gross']!=='45,01') {
    throw new RuntimeException('Pending preparation preserves the source total and leaves previously submitted results intact.');
}
$payload=trip_billing_demo_onec_payload('fixture-record','2026-01-01T10:00:00',$resolved);
if ($payload['СуммаВключаетНДС']!==false || (float)$payload['СуммаДокумента']!==45.0
    || $payload['Товары'][0]['Сумма']!==36.89 || $payload['Товары'][0]['СуммаНДС']!==8.11) {
    throw new RuntimeException('The 1C request must preserve the gross amount while submitting the net price and VAT separately.');
}
$sameQuantity=trip_billing_source_gross_line(array_replace($roundedPrice,['quantity'=>'01.000']),4500);
if (client_invoice_totals([$sameQuantity])['gross']!=='45') {
    throw new RuntimeException('An equivalent quantity must preserve the gross amount.');
}
$manual=trip_billing_source_gross_line(array_replace($roundedPrice,['price'=>'37']),4500);
if (isset($manual['sourceGross']) || client_invoice_totals([$manual])!==['net'=>'37','vat'=>'8,14','gross'=>'45,14']) {
    throw new RuntimeException('Changing the price must recalculate the total.');
}
$marked=client_invoice_text_markup('<контейнер> {контейнер} (примечание) {неизвестно} {дата рейса}');
if ($marked!=='&lt;контейнер&gt; <strong class="vitrine-invoice-token">{контейнер}</strong> (примечание) {неизвестно} <strong class="vitrine-invoice-token">{дата рейса}</strong>') {
    throw new RuntimeException('Template display must escape literal text and mark only supported substitutions.');
}
$mappings=['default'=>['X'=>'transport','BO'=>'delay','BS'=>'reroute','BT'=>'reroute'],'38'=>['BK'=>'handling']];
$clientFields=['delay'=>[],'reroute'=>['BT'],'seal'=>['DN']];
if (trip_billing_client_scope($mappings,38,$clientFields)!==['BK'=>'handling','X'=>'transport','BT'=>'reroute','DN'=>'seal']
    || trip_billing_client_scope($mappings,39,[])!==$mappings['default']) {
    throw new RuntimeException('An individual source override must only affect that client and keep unrelated charges.');
}
$baseLines=[
    ['product'=>'transport','text'=>'Текст из базового','vat'=>'22','included'=>true],
    ['product'=>'crane','text'=>'Кран из базового','vat'=>'22','included'=>false],
];
$individualLines=[
    ['product'=>'transport','text'=>'Текст клиента','vat'=>'20','included'=>false],
    ['product'=>'seal','text'=>'Пломба для клиента','vat'=>'22','included'=>true],
];
if (client_invoice_inherited_lines($individualLines,$baseLines)!==[...$individualLines,$baseLines[1]]
    || client_invoice_inherited_lines([],$baseLines)!==$baseLines
    || client_invoice_inherited_lines($individualLines,[])!==$individualLines) {
    throw new RuntimeException('Invoice services use the whole individual line or fall back to the base line by product.');
}
if (client_invoice_ordered_lines([...$individualLines,$baseLines[1]],['gone','crane','transport'])
    !==[$baseLines[1],...$individualLines]) {
    throw new RuntimeException('Individual ordering must include inherited lines and keep unmatched lines.');
}

$variants=[
    array_replace($baseLines[0],['text'=>'Первая услуга перевозки']),
    array_replace($baseLines[0],['text'=>'Вторая услуга перевозки']),
];
$changedCrane=array_replace($baseLines[1],['vat'=>'20']);
$changedLast=array_replace($variants[1],['text'=>'Уточнённая вторая услуга перевозки']);
$stored=[$variants[0],$baseLines[1],$variants[1]];
if (client_invoice_replace_billing_service_line($stored,$stored,$changedCrane)!==[$variants[0],$changedCrane,$variants[1]]
    || client_invoice_replace_billing_service_line($stored,$stored,$changedLast)!==[$variants[0],$baseLines[1],$changedLast]
    || client_invoice_replace_billing_service_line([$baseLines[1]],$stored,$changedLast)!==[$baseLines[1],$variants[0],$changedLast]) {
    throw new RuntimeException('Editing a billing service must preserve duplicate rows and use the last effective variant.');
}
echo "Client invoice totals, template markup, and sources checks passed.\n";
