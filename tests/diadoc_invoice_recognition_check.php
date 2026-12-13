<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceRecognition.php';

function check_recognition(bool $valid,string $reason): void {
    if (!$valid) throw new RuntimeException($reason);
}

$header="Счёт на оплату № 9685 от 9 декабря 2026 г.\n";
$invoice=diadoc_original_invoice_text("Банк: ИНН 1111111111\n".$header
    ."Поставщик (Исполнитель): Учебный перевозчик ИНН 222222222260\nАдрес: учебный\n"
    ."Покупатель (Заказчик): Учебный клиент ИНН 3333333330\nВсего к оплате: 100,00\n");
$facts=diadoc_original_invoice_facts('Nonformalized',['Title'=>'document.pdf'],$invoice);
check_recognition($facts['is_invoice'] && $facts['seller_inn']==='222222222260' && !$facts['seller_conflict'],
    'PDF bill heading and supplier role are recognized independently of the filename');
check_recognition(str_contains($facts['invoice_title'],'9685'),'The original heading becomes the invoice title');
check_recognition(diadoc_original_invoice_text($header."Поставщик: ИНН 222222222260    Покупатель: ИНН 3333333330\n")['sellers']
    ===['222222222260'],'Requisites in the next column do not become seller evidence');
check_recognition(diadoc_original_invoice_text($header."Поставщик: Учебная компания Покупатель: Учебный клиент ИНН 3333333330\n")['sellers']===[],
    'A buyer flattened onto the supplier line does not supply a missing seller INN');
check_recognition(diadoc_original_invoice_text($header."Поставщик: ИНН 222222222260 | Покупатель (Заказчик): ИНН 3333333330\n")['sellers']
    ===['222222222260'],'Explicit buyer labels delimit a seller on the same extracted line');
check_recognition(diadoc_original_invoice_text($header."Покупатель: Учебный клиент ИНН 3333333330\n")['sellers']===[],
    'The buyer alone cannot establish the seller');


$bankLayout=diadoc_original_invoice_text($header."Поставщик: Учебная компания ИНН 222222222260\n"
    ."Банковские поля после извлечения: ИНН 222222222261\nПокупатель: ИНН 3333333330\n");
check_recognition($bankLayout['sellers']===['222222222260'],
    'An invalid checksum in the extracted supplier block cannot put a valid supplier in conflict');
check_recognition(diadoc_original_invoice_text($header."Поставщик: ИНН 222222222261\n")['sellers']===[],
    'An invalid extracted INN cannot establish a supplier');


$layoutWithShipper=diadoc_original_invoice_text($header."Поставщик:\n"
    ."Учебная компания ИНН 222222222260\nГрузоотправитель:\n"
    ."Другие реквизиты ИНН 3333333330\nПокупатель:\n");
check_recognition($layoutWithShipper['sellers']===['222222222260'],
    'An explicit shipper section ends the supplier block even when both INNs are valid');

$conflict=diadoc_original_invoice_facts('Nonformalized',['Metadata'=>[['Key'=>'SellerInn','Value'=>'4444444444']]],$invoice);
check_recognition($conflict['is_invoice'] && $conflict['seller_conflict'] && $conflict['seller_inn']===null,
    'Contradictory verified roles are presented as a conflict');
$metadata=diadoc_original_invoice_facts('XmlProformaInvoice',['Metadata'=>[
    ['Key'=>'BuyerInn','Value'=>'3333333330'],['Key'=>'SellerInn','Value'=>'222222222260'],
]],diadoc_original_invoice_text(''));
check_recognition($metadata['is_invoice'] && $metadata['seller_inn']==='222222222260','Formal bills use SellerInn metadata');

$act=diadoc_original_invoice_text("Акт № 12\nк счёту за перевозку\n".$header."Поставщик ИНН 222222222260");
check_recognition(!diadoc_original_invoice_facts('Nonformalized',['Title'=>'Счёт на оплату 12.pdf'],$act)['is_invoice'],
    'The main heading of a different document prevails over a reference to a bill and a misleading filename');
check_recognition(!diadoc_original_invoice_facts('Invoice',['Title'=>'Счёт № 12'],$invoice)['is_invoice'],
    'An invoice for tax purposes is not displayed as a payable bill');

$payee=diadoc_original_invoice_text("ИНН 1234567894\nПолучатель: Учебная компания\nБанк получателя\n".$header
    ."Плательщик: Учебный клиент ИНН 3333333330");
check_recognition($payee['sellers']===['1234567894'],'An expressly identified bank payee is distinct from the payer');
check_recognition(diadoc_original_invoice_text("ИНН 1234567894\nБанк получателя\n".$header
    ."Плательщик: Учебный клиент ИНН 3333333330")['sellers']===[],'Unassigned bank details are ignored');


$bankHeader="Банк получателя\nИНН 1234567894\nПолучатель: Учебная компания\n".$header;
$reordered=diadoc_original_invoice_text($bankHeader
    ."ИНН 1234567894\nПоставщик: Учебная компания\nИНН 3333333330\nПокупатель: Учебный клиент\n");
$rawBank=$bankHeader."Поставщик: Учебная компания ИНН 1234567894\nПокупатель: Учебный клиент ИНН 3333333330\n";
check_recognition($reordered['sellers']===['3333333330'],'The layout reproduction places buyer evidence under the supplier label');
check_recognition(diadoc_original_invoice_merge_pdf_text($reordered,$rawBank,true)['sellers']===['1234567894'],
    'An independently matching bank payee confirms the supplier in raw PDF order');
check_recognition(diadoc_original_invoice_merge_pdf_text($reordered,str_replace("ИНН 1234567894\nПолучатель","ИНН 3333333330\nПолучатель",$rawBank),true)['sellers']
    ===['3333333330'],'Raw ordering cannot replace layout evidence when the bank payee disagrees');


$missingBankInn=str_replace("ИНН 1234567894\nПолучатель","Получатель",$rawBank);
check_recognition(diadoc_original_invoice_merge_pdf_text($reordered,$missingBankInn,true)['sellers']===['3333333330'],
    'An explicit raw supplier cannot corroborate itself when the bank header has no INN');
$withoutRawSupplier=$bankHeader."Покупатель: Учебный клиент ИНН 3333333330\n";
check_recognition(diadoc_original_invoice_merge_pdf_text($reordered,$withoutRawSupplier,true)['sellers']===['3333333330'],
    'The bank payee alone cannot replace a different explicitly extracted supplier');
$twoSellers=diadoc_original_invoice_text($bankHeader."Поставщик: ИНН 222222222260 и ИНН 3333333330\nПокупатель: Учебный клиент\n");
check_recognition(diadoc_original_invoice_merge_pdf_text($twoSellers,$rawBank,true)['sellers']===['222222222260','3333333330'],
    'Two valid supplier INNs in an explicit block stay in conflict');

$xml=diadoc_original_invoice_xml('<СчетНаОплату><Seller Inn="222222222260"/><Buyer Inn="3333333330"/></СчетНаОплату>');
check_recognition($xml['heading']!==null && $xml['sellers']===['222222222260'],'XML recognizes the original payable-bill form and its seller');

$compound="\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1";
$cell=static fn(string $text): string=>pack('vC',mb_strlen($text),1).mb_convert_encoding($text,'UTF-16LE','UTF-8');
$book=diadoc_original_invoice_xls($compound.$cell('Реестр к счёту № 9').$cell('СЧЕТ №  ').$cell('Всего к оплате:'));
check_recognition($book['heading']==='СЧЕТ №' && $book['sellers']===[],
    'A legacy workbook can contain an explicit bill sheet even if named as a register');
$register=diadoc_original_invoice_xls($compound.$cell('Реестр к счёту № 9').$cell('Всего к оплате:'));
check_recognition($register['heading']===null,'The bill reference in a register is not a standalone title');

$register=diadoc_invoice_register_reference("ООО Поставщик\n   Реестр к счёту № 000352 от 11 декабря 2026г.\nКонтейнер");
check_recognition($register===['number'=>'000352','date'=>'2026-12-11'],'The real register heading format preserves the invoice identifier and date');
check_recognition(diadoc_invoice_register_reference("Реестр к счёту № 000352 от 31.02.2026")===null,
    'Invalid register dates do not become attachment references');
check_recognition(diadoc_invoice_register_reference("Реестр к счёту № 352 от 11.12.2026\nРеестр к счёту № 353 от 11.12.2026")===null,
    'A register with more than one explicit reference is ambiguous');
check_recognition(diadoc_invoice_register_reference("Автотранспорт согласно прилагаемого реестра")===null,
    'A generic mention of an attachment is not a matching reference');
check_recognition(diadoc_invoice_document_reference(['document_type'=>'Nonformalized','document_number'=>'352',
    'document_date'=>'2026-12-12','invoice_title'=>'Счет на оплату № 352 от 11.12.2026'])===['number'=>'352','date'=>'2026-12-11'],
    'The printed invoice date is independent of the delivery date');
check_recognition(diadoc_invoice_document_reference(['document_type'=>'Nonformalized','document_number'=>'352',
    'document_date'=>'2026-12-12','invoice_title'=>'document.pdf'])===null,
    'Unstructured transport metadata alone does not establish a cross-message invoice reference');

check_recognition(diadoc_invoice_mentions_register("Перевозка согласно прилагаемого\nреестра за декабрь"),
    'An express register reference survives a wrapped invoice line');
check_recognition(!diadoc_invoice_mentions_register('Пять рейсов за декабрь. Итого 5000.'),
    'The number of services alone does not demand a register');
check_recognition(!diadoc_invoice_mentions_register('Реестр не прилагается к счёту.'),
    'A denial is not an express register reference');

$registerBook=[
    ['name'=>' Реестр ','rows'=>[['ИНН 1234567894'],['ООО Проверяемая компания','Реестр к счёту № 000352 от 11.12.2026'],['Итого','571557']]],
    ['name'=>'Счёт','rows'=>[['Счёт №000352 от 11.12.2026'],['Всего к оплате','544340']]],
];
check_recognition(diadoc_invoice_workbook_register_reference($registerBook)===
    ['number'=>'000352','date'=>'2026-12-11','total'=>57155700,'seller'=>'1234567894'],
    'Register evidence comes only from the register sheet including its gross total and supplier');
$ambiguousBook=$registerBook;
$ambiguousBook[0]['rows'][]=['Итого','544340'];
check_recognition(diadoc_invoice_workbook_register_reference($ambiguousBook)===null,'Conflicting register totals are not paired');
$unknownSeller=$registerBook;
$unknownSeller[0]['rows'][0]=['Без реквизитов'];
check_recognition(diadoc_invoice_workbook_register_reference($unknownSeller)===null,'A register without a proven seller cannot suppress another invoice');
check_recognition(diadoc_invoice_payable_total("Счёт на оплату №69 от 06.12.2026\nИтого: 544340\nВсего к оплате: 571 557.00")===57155700,
    'The amount payable is distinct from a subtotal');

$numberAndDate=diadoc_original_invoice_text("Счёт № 12345678901234567890\nСчёт на оплату №69 от 06.12.2026\nПоставщик: ИНН 1234567894");
check_recognition($numberAndDate['heading']==='Счёт на оплату №69 от 06.12.2026',
    'An explicit bill number and date take precedence over a bank account header');

$twoPrinted=diadoc_invoice_printed_references("Счёт №69 от 06.12.2026\nСчёт №70 от 06.12.2026");
check_recognition(count($twoPrinted)===2,'Two distinct printed invoices are not treated as one payable reference');

$scope=diadoc_original_invoice_candidate_condition();
check_recognition(str_contains($scope,"d.document_date>='2026-12-09'"),
    'Only the document date controls the period of the recognition queue');
check_recognition(str_contains($scope,'parent.box_id=d.box_id AND parent.message_id=d.message_id')
    && str_contains($scope,"parent.document_direction='Inbound' AND parent.document_date>='2026-12-09'")
    && str_contains($scope,"parent.document_type IN ('ProformaInvoice','XmlProformaInvoice')"),
    'Only an eligible payable bill in the same message suppresses its copy');
echo "Diadoc original invoice headings and seller evidence passed.\n";
