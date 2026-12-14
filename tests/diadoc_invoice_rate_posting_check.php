<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function assert_rate_posting(bool $passed,string $message): void {
    if (!$passed) throw new RuntimeException($message);
}

$document=['archive'=>true,'needsRegister'=>false,'sellerInn'=>'1234567890'];
$row=['document_type'=>'Nonformalized','invoice_title'=>'Счёт № QA-31 от 10.12.26','box_id'=>'first'];
$active=['state'=>'found','row'=>199];
$services=[
    ['label'=>'Перевозка','type'=>'part_of_carrier_rate','amountMinor'=>100000,'fields'=>[],'tripResult'=>$active],
    ['label'=>'Выезд за МКАД','type'=>'part_of_carrier_rate','amountMinor'=>3500,'fields'=>[],'tripResult'=>$active],
    ['label'=>'Простой','amountMinor'=>2000,'fields'=>['DL','DM'],'tripResult'=>['state'=>'old_period']],
    ['label'=>'Услуга без начисления','amountMinor'=>0],
];
$reading=[
    'services'=>$services,'serviceInvoiceTotal'=>105500,
    'carrierRates'=>[['amountMinor'=>103500,'fields'=>['Y','CW','CX'],'tripResult'=>$active,'sourceRows'=>[0,1]]],
];
$input=diadoc_rate_input($document,$row,$reading,false);
assert_rate_posting(diadoc_rate_fully_matched(['state'=>'matched','lines'=>[['differenceMinor'=>0,'issue'=>null]]]),
    'Only all matched invoice amounts get the green marker');
assert_rate_posting(!diadoc_rate_fully_matched(['state'=>'matched','lines'=>[
    ['differenceMinor'=>0,'issue'=>null],['differenceMinor'=>null,'issue'=>'Рейс до 09.12.2026.'],
]]),'Older positions keep the invoice from showing full correspondence');
assert_rate_posting(!$input['messages'] && $input['reference']['date']==='2026-12-10','Short invoice date and verified total');
assert_rate_posting(count($input['groups'])===2,'Zero amounts and already combined components do not produce charges');
assert_rate_posting($input['groups'][0]['incomingMinor']===103500 && $input['groups'][0]['trip']===199,'Base rate includes distance once');
assert_rate_posting($input['groups'][1]['old'] && $input['groups'][1]['trip']===null,'Older charge stays visible outside new trips');
$duplicate=diadoc_rate_input($document,array_replace($row,['box_id'=>'second']),$reading,false);
assert_rate_posting($duplicate['identity']===$input['identity'],'Second copy across mailboxes has the same financial identity');
$rubles=['document_metadata'=>'[{"Key":"Currency","Value":643}]'];
$foreign=['document_metadata'=>'[{"Key":"CurrencyCode","Value":840}]'];
assert_rate_posting(diadoc_rate_currency_metadata($rubles)===true && diadoc_rate_currency_metadata($foreign)===false,
    'Read numeric currency codes from the standard metadata list.');
assert_rate_posting(diadoc_rate_currency_metadata($rubles+['proforma_metadata'=>'{"Currency":"USD"}'])===false,
    'A conflicting explicit currency must block posting.');
assert_rate_posting(diadoc_rate_currency_text("Валюта документа: USD\nИтого: 38 200,00")===false
    && diadoc_rate_currency_text("Итого к оплате: 38 200,00руб.")===true
    && diadoc_rate_currency_text("Валюта: 643\nИтого: 100")===true
    && diadoc_rate_currency_text("Итого 1 800\nСумма 1800 ₽")===true
    && diadoc_rate_currency_text("Всего наименований 1, на сумму 35 000 руб.")===true
    && diadoc_rate_currency_text("Тридцать восемь тысяч двести рублей 00 копеек")===true
    && diadoc_rate_currency_text("Итого: 100")===null,
    'Read the declared or printed currency without mistaking a three-digit total for a currency code.');
assert_rate_posting((bool)diadoc_rate_input($document,$row+$foreign,$reading,false)['messages']
    && (bool)diadoc_rate_input($document,$row+['rate_currency'=>null],$reading,false)['messages']
    && (bool)diadoc_rate_input($document,$row+['rate_currency'=>true,'rate_duplicate'=>true],$reading,false)['messages']
    && !diadoc_rate_input($document,$row+['rate_currency'=>true],$reading,false)['messages'],
    'Unknown currency, foreign currency and conflicting originals require review in the posting card.');
$reading['carrierRates'][0]['sourceRows']=[0,0];
assert_rate_posting((bool)diadoc_rate_input($document,$row,$reading,false)['messages'],'Duplicated or missing rate parts block posting');
$formal=['document_type'=>'ProformaInvoice','document_number'=>'QA-31','provider_document_date'=>'10.12.2026',
    'document_date'=>'2026-12-11']+$row;
assert_rate_posting(diadoc_rate_reference($formal)['date']==='2026-12-10','The accounting date comes from the actual invoice');
assert_rate_posting(diadoc_rate_reference(array_replace($formal,['provider_document_date'=>'09.12.2026']))===null,
    'Disagreeing document dates block posting');
$existing=['transport'=>['number'=>'ignored','amount'=>9999],'DO'=>['number'=>'QA-1','amount'=>128100],
    'DN'=>['number'=>'QA-2','amount'=>200000]];
assert_rate_posting(diadoc_rate_terminal_written($existing)===['QA-1 / QA-2',328100],
    'Unrelated transport expenses are excluded from terminal fact');
echo "Diadoc posting reference, financial identity, rate components, period and terminal amounts passed.\n";
