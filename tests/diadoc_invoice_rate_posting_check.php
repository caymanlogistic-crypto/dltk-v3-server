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
assert_rate_posting(!$input['messages'] && $input['reference']['date']==='2026-12-10','Short invoice date and verified total');
assert_rate_posting(count($input['groups'])===2,'Zero amounts and already combined components do not produce charges');
assert_rate_posting($input['groups'][0]['incomingMinor']===103500 && $input['groups'][0]['trip']===199,'Base rate includes distance once');
assert_rate_posting($input['groups'][1]['old'] && $input['groups'][1]['trip']===null,'Older charge stays visible outside new trips');
$duplicate=diadoc_rate_input($document,array_replace($row,['box_id'=>'second']),$reading,false);
assert_rate_posting($duplicate['identity']===$input['identity'],'Second copy across mailboxes has the same financial identity');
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
