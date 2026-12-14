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
$marked=client_invoice_text_markup('<контейнер> {контейнер} (примечание) {неизвестно} {дата рейса}');
if ($marked!=='&lt;контейнер&gt; <strong class="vitrine-invoice-token">{контейнер}</strong> (примечание) {неизвестно} <strong class="vitrine-invoice-token">{дата рейса}</strong>') {
    throw new RuntimeException('Template display must escape literal text and mark only supported substitutions.');
}
$claim=['draft_id'=>73];
$storage=['BC'=>120000,'BE'=>430000];

$stages=WORKSPACE_TRIP_STORAGE_PERIODS;
$calculation=['segments'=>[
    ['stage'=>$stages['BC'],'days'=>1,'rate'=>120000,'amount'=>120000],
    ['stage'=>$stages['BE'],'days'=>2,'rate'=>200000,'amount'=>400000],
]];
$overrides=['client:BE'=>[['days'=>2,'rate'=>215000]]];
[$parts,$days]=workspace_trip_storage_adjusted_parts($calculation,$overrides,'client');
if ($parts!==$storage || $days!==['BC'=>'1','BE'=>'2']
    || workspace_trip_storage_adjusted_total($calculation,$overrides,'client')!==[550000,$days]) {
    throw new RuntimeException('Client storage projection has the same total after edits and exposes both periods.');
}
$scope=['BF_SVH'=>'svh','BF_TERMINAL'=>'terminal'];
[$parts,$coverage]=trip_billing_storage_sources(['BF'=>550000,'BK'=>100000],$storage,$scope,['BF'=>$claim]);
if ($parts!==['BK'=>100000,'BF_SVH'=>120000,'BF_TERMINAL'=>430000]
    || $coverage!==['BF'=>$claim,'BF_SVH'=>$claim,'BF_TERMINAL'=>$claim]) {
    throw new RuntimeException('An old combined storage claim must cover both new billing sources.');
}
[$parts,$coverage]=trip_billing_storage_sources(['BF'=>550000],$storage,['BF'=>'old'],['BF_SVH'=>$claim]);
if ($parts!==['BF_SVH'=>120000,'BF_TERMINAL'=>430000] || $coverage!==['BF_SVH'=>$claim]) {
    throw new RuntimeException('Do not recombine storage after a period has been billed.');
}
[$parts]=trip_billing_storage_sources(['BF'=>550000],$storage,['BF'=>'old'],[]);
if ($parts!==['BF'=>550000]) throw new RuntimeException('The old combined source must remain available.');
[$storageParts]=workspace_trip_storage_adjusted_parts($calculation,[
    'client:BC'=>[['days'=>3,'rate'=>50000],['days'=>1,'rate'=>90000]],
    'client:BE'=>[['days'=>0,'rate'=>45000]],
],'client');
if ($storageParts!==['BC'=>240000,'BE'=>0]) {
    throw new RuntimeException('A saved zero-day period must not acquire a storage charge.');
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
