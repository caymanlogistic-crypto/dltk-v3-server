<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIncomingInvoiceDecision.php';

function check_manual_invoice_export(bool $valid,string $label): void {
    if (!$valid) throw new RuntimeException($label);
}

$approved=[
    ['service'=>'Перевозка MSKU1234567','container'=>'MSKU1234567','recordId'=>91,'incomingMinor'=>12000],
    ['service'=>'Перевозка MSKU7654321','container'=>'MSKU7654321','recordId'=>92,'incomingMinor'=>12000],
];
$printed=[
    ['text'=>'Перевозка msku7654321','quantity'=>1.0,'grossMinor'=>12000,'netMinor'=>10000,'vatMinor'=>2000,'vatRate'=>'20%'],
    ['text'=>'перевозка MSKU1234567','quantity'=>2.0,'grossMinor'=>12000,'netMinor'=>10000,'vatMinor'=>2000,'vatRate'=>'20%'],
];
$linked=diadoc_incoming_invoice_export_pdf_lines($approved,[['accountingLines'=>$printed]],24000);
check_manual_invoice_export(array_column($linked??[],'tripId')===[91,92] && array_column($linked??[],'quantity')===[2.0,1.0],
    'Tie explicit tax and quantity to the confirmed trip and preserve snapshot order');
$ambiguous=$printed;
$ambiguous[0]['text']='Перевозка';
check_manual_invoice_export(diadoc_incoming_invoice_export_pdf_lines($approved,[['accountingLines'=>$ambiguous]],24000)===null,
    'The same description and value on two trips cannot identify a printed row without a container');
$conflict=$printed;
$conflict[0]['netMinor']=12000;
$conflict[0]['vatMinor']=0;
$conflict[0]['vatRate']='none';
check_manual_invoice_export(diadoc_incoming_invoice_export_pdf_lines($approved,
    [['accountingLines'=>$printed],['accountingLines'=>$conflict]],24000)===null,'Two closing files with different tax proofs need review');
check_manual_invoice_export(diadoc_incoming_invoice_export_pdf_lines($approved,
    [['accountingLines'=>[$printed[0]]]],24000)===null,'A partial proof does not fill the accounting snapshot');
check_manual_invoice_export(diadoc_incoming_invoice_export_pdf_lines($approved,[['accountingLines'=>$printed]],25000)===null,
    'A snapshot with an inconsistent total stays in review');
echo "Manual incoming invoice accounting line linkage checks passed.\n";
