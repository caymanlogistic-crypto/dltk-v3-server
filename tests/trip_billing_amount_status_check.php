<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

function billing_payment_expect(array $expected,array $invoices,array $rows,string $scenario): void {
    if (trip_billing_paid_minor($invoices,$rows)!==$expected) throw new RuntimeException($scenario);
}

$ref='49126000-0000-4600-8000-000000000001';
$other='49126000-0000-4600-8000-000000000002';
$seller='49126000-0000-4600-8000-000000000003';
$currency='49126000-0000-4600-8000-000000000004';
$invoices=[$ref=>compact('seller','currency'),$other=>compact('seller','currency')];
$line=static fn(?string $ref,string $sum,int $number=1): array=>[
    'СчетНаОплату_Key'=>$ref,'СуммаПлатежа'=>$sum,'LineNumber'=>$number,
];
$bank=static fn(array $lines,array $overrides=[],string $resource='receipts'): array=>[
    'resource'=>$resource,'payload'=>json_encode($overrides+[
        'Posted'=>true,'DeletionMark'=>false,'ВидОперации'=>'ОплатаПокупателя',
        'Организация_Key'=>$seller,'ВалютаДокумента_Key'=>$currency,'РасшифровкаПлатежа'=>$lines,
    ]+($resource==='debits' ? ['НеПодтвержденоВыпискойБанка'=>false] : []),JSON_THROW_ON_ERROR),
];
$first=$bank([$line(strtoupper($ref),'12.25'),$line($other,'90',2),$line(null,'12',3)]);
$second=$bank([$line($ref,'8.00')],['НеПодтвержденоВыпискойБанка'=>false]);
$refund=$bank([$line($ref,'1.25')],[],'debits');
billing_payment_expect([$ref=>1900,$other=>9000],$invoices,[$first,$second,$refund],'Exact allocations less refunds');
billing_payment_expect([],$invoices,[
    $bank([$line($ref,'12')],['НеПодтвержденоВыпискойБанка'=>true]),
    $bank([$line($ref,'12')],['НеПодтвержденоВыпискойБанка'=>null]),
    $bank([$line($ref,'12')],['ВидОперации'=>'ПрочееПоступление']),
    $bank([$line($ref,'12')],['ВидОперации'=>null]),
    $bank([$line($ref,'12')],['Posted'=>false]),
    $bank([$line($ref,'12')],['DeletionMark'=>true]),
    $bank([$line(null,'12')],['НазначениеПлатежа'=>$ref]),
],'Unconfirmed bank evidence');
billing_payment_expect([$other=>9000],$invoices,[$first,$bank([$line($ref,'12')],['ВалютаДокумента_Key'=>$other])],
    'Different currency cannot certify payment');
billing_payment_expect([$other=>9000],$invoices,[$first,$bank([$line($ref,'12')],['Организация_Key'=>$other])],
    'Different seller cannot certify payment');
billing_payment_expect([],$invoices,[$first,$bank([$line($ref,'12'),$line($other,'10')])],'Duplicate payment line');
billing_payment_expect([],$invoices,[$first,$bank([$line($ref,'12')+['СчетНаОплатуПокупателю_Key'=>$other]])],
    'Conflicting invoice references');
echo "Trip billing payment allocation checks passed.\n";
