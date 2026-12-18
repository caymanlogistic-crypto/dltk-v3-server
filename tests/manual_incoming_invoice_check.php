<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceManualInvoiceImport.php';

function manual_invoice_check(bool $valid,string $label): void {
    if (!$valid) throw new RuntimeException($label);
}

$seller='Поставщик: Учебный перевозчик ИНН 222222222260';
$buyer='Покупатель: Учебный клиент ИНН/КПП 3333333330/333333001';
$cost='Всего к оплате: 1 200,50';
$invoice=manual_invoice_page_document("Счёт № 100 от 09.12.2026\n$seller\n$buyer\n$cost");
$actText="| Акт № 23 от 9 декабря 2026 г.\nИсполнитель: Учебный перевозчик, ИНН 222222222260\n"
    ."Заказчик: Учебный клиент, ИНН 3333333330\nОснование: счёт на оплату № 100 от 09.12.2026\nИтого: 1 200,50";
$act=manual_invoice_page_document($actText);
$rubleInvoice=manual_invoice_page_document("Счёт № 100 от 09.12.2026\n$seller\n$buyer\n$cost\nВалюта: RUB");
$foreignInvoice=manual_invoice_page_document("Счёт № 100 от 09.12.2026\n$seller\n$buyer\n$cost\nВалюта: USD");
$foreignAct=manual_invoice_page_document($actText."\nВалюта: USD");
manual_invoice_check($rubleInvoice['currencyRubles']===true && $foreignInvoice['currencyRubles']===false
    && $foreignAct['currencyRubles']===false && manual_invoice_document_linked($rubleInvoice,$foreignAct)
    && $foreignAct['totalMinor']===$rubleInvoice['totalMinor'],'A USD act can match explicit bill reference, parties and digits');
manual_invoice_check($invoice!==null && $invoice['kind']==='invoice' && $invoice['totalMinor']===120050
    && $invoice['date']==='2026-12-09' && $invoice['buyerKpp']==='333333001','Invoice fields');
manual_invoice_check($act!==null && $act['kind']==='act' && $act['number']==='23','Act fields');
manual_invoice_check(manual_invoice_package_evidence([$invoice,$act,$act])['closing']===[$act],
    'Two copies of the same closing document create one identity');
manual_invoice_check(manual_invoice_closing_key($act)===manual_invoice_closing_key($act+['identity'=>'another scan'])
    && manual_invoice_closing_key($act)!==manual_invoice_closing_key(array_replace($act,['buyerInn'=>'4444444444'])),
    'A repeated closing document is recognized across scans and scoped to the buyer');
manual_invoice_check(manual_invoice_is_local(['box_id'=>MANUAL_INVOICE_BOX])
    && !manual_invoice_is_local(['box_id'=>'bad','payload'=>['LocalUpload'=>true]]),'Only the reserved local box identifies a manual file');
foreach ([
    [[$invoice],'manual_closing_required'],
    [[$foreignInvoice,$act],'manual_invoice_currency'],
    [[$rubleInvoice,$foreignAct],'manual_invoice_currency'],
    [[$rubleInvoice,$act,$foreignAct],'manual_invoice_currency'],
    [[array_replace($invoice,['needsRegister'=>true]),$act],'manual_register_required'],
    [[$invoice,array_replace($act,['totalMinor'=>120051])],'manual_closing_mismatch'],
    [[$invoice,array_replace($act,['sellerInn'=>null])],'manual_closing_mismatch'],
    [[$invoice,array_replace($act,['invoiceRefs'=>[]])],'manual_closing_unlinked'],
    [[$invoice,array_replace($act,['invoiceRefs'=>['101/2026-12-09']])],'manual_closing_unlinked'],
    [[$invoice,array_replace($invoice,['number'=>'101']),$act],'manual_invoice_required'],
] as [$docs,$expected]) {
    try {
        manual_invoice_package_evidence($docs);
        throw new RuntimeException('Unexpected acceptance of '.$expected);
    } catch (ApiError $error) {
        manual_invoice_check($error->publicCode===$expected,'Expected '.$expected.', got '.$error->publicCode);
    }
}
$withoutVat=manual_invoice_accounting_lines("1   Учебная перевозка   2 шт   600,25   Без НДС    1 200,50",120050);
manual_invoice_check($withoutVat===[['text'=>'Учебная перевозка','quantity'=>2.0,'grossMinor'=>120050,
    'netMinor'=>120050,'vatMinor'=>0,'vatRate'=>'none']],'Explicit quantity, price, no-VAT and total are verified');
$withVat=manual_invoice_accounting_lines("1   Учебная перевозка   2 шт   100,00   200,00   22%   44,00   244,00",24400);
manual_invoice_check(count($withVat)===1 && $withVat[0]['vatMinor']===4400 && $withVat[0]['vatRate']==='22%','Explicit VAT is verified');
manual_invoice_check(manual_invoice_accounting_lines("1 Учебная перевозка 600,25 Без НДС 1 200,50",120050)===[],
    'Quantity cannot be inferred');
manual_invoice_check(manual_invoice_accounting_lines("1 Учебная перевозка 2 шт 100,00 200,00 22% 43,00 243,00",24300)===[],
    'Inconsistent VAT and arithmetic are rejected');
echo "Manual incoming invoice recognition checks passed.\n";
