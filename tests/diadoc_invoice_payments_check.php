<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function expect_invoice_balance(bool $ok,string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}

$ref='12345678-1000-4321-8222-000000000001';
$other='12345678-1000-4321-8222-000000000002';
$key=diadoc_invoice_payment_key('Т-5','2026-12-10','0123456789',120001);
$requests=[$key=>['id'=>7,'date'=>'2026-12-10','minor'=>120001]];
$invoice=['ref'=>$ref,'number'=>'т-5','invoice_date'=>'2026-12-10','total'=>'1200.01','inn'=>'0123456789',
    'buyer'=>'own','currency'=>'rub','posted'=>'true'];
$part=['ref'=>$ref,'amount'=>'200.02','buyer'=>'own','currency'=>'rub','document'=>'bank-1','line'=>'1'];
$rest=['line'=>2,'amount'=>'999.99']+$part;
$cases=[
    'confirmed full'=>[[$invoice],[$part,$rest],[7=>0]],
    'several payments'=>[[$invoice],[$part,['document'=>'bank-2','amount'=>500]+$part],[7=>49999]],
    'partial to kopeck'=>[[$invoice],[['amount'=>'1200.00']+$part],[7=>1]],
    'unpaid'=>[[$invoice],[],[]],
    'ambiguous'=>[[$invoice,['ref'=>$other]+$invoice],[$part,$rest],[]],
    'not posted'=>[[['posted'=>'false']+$invoice],[$part],[]],
    'wrong date'=>[[['invoice_date'=>'2026-12-11']+$invoice],[$part],[]],
    'wrong party'=>[[['inn'=>'1111111111']+$invoice],[$part],[]],
    'amount conflict'=>[[['total'=>'1200.02']+$invoice],[$part],[]],
    'wrong invoice'=>[[$invoice],[['ref'=>$other]+$part],[]],
    'wrong currency'=>[[$invoice],[$part,['currency'=>'usd']+$rest],[]],
    'wrong organization'=>[[$invoice],[['buyer'=>'other']+$part],[]],
    'duplicate with different reference'=>[[$invoice],[$part,['ref'=>$other]+$part],[]],
    'duplicate outside page first'=>[[$invoice],[['ref'=>$other]+$part,$part],[]],
    'missing bank document'=>[[$invoice],[['document'=>null]+$part],[]],
    'duplicate payment line'=>[[$invoice],[$part,$part],[]],
    'missing line'=>[[$invoice],[['line'=>null]+$part],[]],
    'overpaid'=>[[$invoice],[['amount'=>'1300.00']+$part],[]],
    'negative'=>[[$invoice],[$part,['amount'=>-12]+$rest],[]],
    'payment split between two invoices'=>[[$invoice],[$part,['ref'=>$other]+$rest],[7=>99999]],
];
foreach ($cases as $name=>[$sources,$lines,$expected]) {
    expect_invoice_balance(diadoc_invoice_balances($requests,$sources,$lines)===$expected,$name);
}
$syncLine=['resource'=>'debits','outcome'=>'ok','inserted'=>0,'updated'=>0,'hidden'=>0];
$progress=['resource'=>'bankAccounts','outcome'=>'running'];
expect_invoice_balance(diadoc_invoice_payment_cache_unchanged([$syncLine,$progress]),'unchanged while fetching unrelated data');
expect_invoice_balance(!diadoc_invoice_payment_cache_unchanged([['outcome'=>'running']+$syncLine]),'active debit writer');
expect_invoice_balance(!diadoc_invoice_payment_cache_unchanged([$syncLine]),'uncertain sync boundary');
foreach (['inserted','updated','hidden'] as $field) {
    expect_invoice_balance(!diadoc_invoice_payment_cache_unchanged([[$field=>1]+$syncLine,$progress]),'changed '.$field);
}
$checks=[];
foreach (['incoming','debits','statements','counterparties','organizations','currencies'] as $name) {
    $checks[]=['resource'=>$name,'outcome'=>'ok'];
}
expect_invoice_balance(diadoc_invoice_payment_cache_ready([...$checks,['resource'=>'bankAccounts','outcome'=>'references_missing']]),'unrelated missing bank references');
foreach (array_keys($checks) as $index) {
    $failed=$checks;
    $failed[$index]['outcome']='timeout';
    expect_invoice_balance(!diadoc_invoice_payment_cache_ready($failed),'stale source '.$index);
}
expect_invoice_balance(!diadoc_invoice_payment_cache_ready([]),'missing sync result');
$stub=['id'=>9,'current_recognition'=>1,'document_metadata'=>'[{"Key":"TotalSum","Value":"450.23"}]',
    'invoice_title'=>'','document_type'=>'Other','document_number'=>'','document_date'=>'2026-12-01',
    'seller_conflict'=>0,'seller_inn'=>null];
$documents=[
    ['id'=>1,'documentStatuses'=>['invoice'=>'Доступен']],
    ['id'=>2,'documentStatuses'=>['invoice'=>'Доступен'],'invoiceAmountMinor'=>45024],
    ['id'=>3,'documentStatuses'=>['invoice'=>'Доступен'],'invoiceAmountConflict'=>true],
    ['id'=>4,'documentStatuses'=>['invoice'=>'Обновляется']],
    ['id'=>5,'documentStatuses'=>['invoice'=>'Аннулирован']],
    ['id'=>6,'documentStatuses'=>['invoice'=>'Доступен'],'invoiceAmountMinor'=>30001],
    ['id'=>7,'documentStatuses'=>['invoice'=>'Доступен']],
];
$selected=array_map(static fn(array $item): array => [array_replace($stub,['id'=>$item['id']])],$documents);
$selected[5][0]['document_metadata']=null;
$selected[6][0]['proforma_metadata']='{"Currency":"EUR"}';
diadoc_invoice_list_amounts($documents,$selected,[]);
expect_invoice_balance(array_column($documents,'invoiceAmountMinor','id')===[1=>45023,6=>30001],
    'Ruble amounts are visible with a verified amount. Conflicting, updating, cancelled and explicitly foreign amounts are excluded.');
expect_invoice_balance(!array_column($documents,'invoiceBalanceMinor'),'A visible invoice amount alone never proves payment.');
expect_invoice_balance(!array_column($documents,'invoiceAmountConflict'),'Internal amount conflict is not exposed.');

echo "Invoice allocation and import checks passed.\n";
