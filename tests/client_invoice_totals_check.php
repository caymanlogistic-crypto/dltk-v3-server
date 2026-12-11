<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/VitrineClipboard.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceClientInvoices.php';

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
$row=['id'=>1,'revision'=>2,'created_at'=>'2026-12-01 10:00:00',
    'details'=>json_encode(['buyer'=>'buyer','seller'=>'seller','currency'=>'currency','lines'=>[
        ['price'=>'','quantity'=>'1','vat'=>'22'],
        ['price'=>'10','quantity'=>'1','vat'=>''],
    ]],JSON_THROW_ON_ERROR)];
$draft=client_invoice_draft_projection($row);
if ($draft['totals']!==null || $draft['missing']!==['Цена в строке 1','НДС в строке 2']) {
    throw new RuntimeException('Draft readiness must match the missing amounts and taxes.');
}
echo "Client invoice totals checks passed.\n";
