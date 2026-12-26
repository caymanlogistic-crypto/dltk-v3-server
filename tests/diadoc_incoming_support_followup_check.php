<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceServiceRecognition.php';

function incoming_support_check(bool $result,string $failure): void {
    if (!$result) throw new RuntimeException($failure);
}

$box=str_repeat('b',32);
$registerLink=['MessageId'=>str_repeat('c',32),'EntityId'=>str_repeat('d',32)];
$linkedRegister=['DocumentInfo'=>['InitialDocumentIds'=>[$registerLink]]];
incoming_support_check(diadoc_invoice_register_review_link_snapshot(
    json_encode(['InitialDocumentIds'=>[array_map('strtoupper',$registerLink)]]),$linkedRegister,$box)
    && !diadoc_invoice_register_review_link_snapshot('{}',$linkedRegister,$box)
    && !diadoc_invoice_register_review_link_snapshot(
        json_encode(['LinkedDocumentIds'=>[$registerLink]]),['DocumentInfo'=>[]],$box)
    && !diadoc_invoice_register_review_link_snapshot(
        json_encode(['InitialDocumentIds'=>[['EntityId'=>$registerLink['EntityId']]]]),['DocumentInfo'=>[]],$box),
    'Only identical complete links from the current record and the archive can expose a register for review.');

$singleVat=<<<'TEXT'
№        Товары (работы, услуги)                          Кол-во     Ед.        Цена       Сумма
                                                                     изм.
1    Организация услуг по перевозке груза по маршруту А      1.000   24 590.16  24 590.16
     пункт А — пункт Б
     ABCD1234567
                                                                     Итого: 24 590.16
                                                                 Сумма НДС : 5 409.84
                                                             Всего к оплате: 30 000.00
Всего наименований 1 на сумму 30 000.00 руб
TEXT;
$parsed=diadoc_carrier_invoice_services($singleVat);
incoming_support_check(count($parsed)===1 && $parsed[0]['container']==='ABCD1234567'
    && $parsed[0]['amountMinor']===3000000 && $parsed[0]['type']==='transport' && $parsed[0]['date']===null,
    'Read the one printed transport position and its VAT-inclusive total.');
foreach ([
    str_replace('5 409.84','5 409.85',$singleVat),
    str_replace('1.000','2.000',$singleVat),
    str_replace('ABCD1234567',"ABCD1234567\n     EFGH7654321",$singleVat),
    str_replace('пункт А — пункт Б','пункт А — пункт Б, простой',$singleVat),
    $singleVat."\nВсего к оплате: 31 000.00",
] as $negative) {
    incoming_support_check(diadoc_carrier_invoice_services($negative)===[],'Reject conflicting invoice evidence.');
}

$pdfUpd=<<<'TEXT'
Универсальный    Счет-фактура № 101 от 12 декабря 2026 г.          (1)
                 Продавец:    Перевозчик                                 (2) Покупатель: Получатель (6)
Статус:    2     Адрес:    Москва                                     (2а) Адрес: Москва (6а)
                 ИНН/КПП продавца:   1111111111        (2б) ИНН/КПП покупателя: 2222222222/222222222 (6б)
                                                            Валюта: наименование, код Российский рубль, 643 (7)
                 Документ об отгрузке Универсальный передаточный документ, № 101 от 12.12.2026 (5а)
00-00000296    1 Услуги по перевозке грузов по     --      796 шт   1,000     60 000,00       60 000,00    без --      --       60 000,00 -- -- --
                 реестру с 09.12.2026 по                                                                акциза
                 10.12.2026
                 Всего к оплате (9)       60 000,00       Х      --       60 000,00
TEXT;
$facts=diadoc_invoice_support_pdf_upd_facts($pdfUpd);
incoming_support_check($facts!==null && $facts['number']==='101' && $facts['total']===6000000
    && $facts['function']==='ДОП' && $facts['accountingLines']===[['text'=>$facts['description'],
        'grossMinor'=>6000000,'netMinor'=>6000000,'vatMinor'=>0,'vatRate'=>'none','quantity'=>1.0]]
    && diadoc_package_invoice_register_reference($facts['description'])===['from'=>'2026-12-09','to'=>'2026-12-10'],
    'Read a printed status-two UPD and its registry reference.');
foreach ([
    str_replace('Статус:    2','Статус:    1',$pdfUpd),
    $pdfUpd."\nСтатус: 1",
    str_replace('№ 101 от 12.12.2026','№ 102 от 12.12.2026',$pdfUpd),
    str_replace('рубль, 643','рубль, 840',$pdfUpd),
    str_replace('Х      --       60 000,00','Х      --       60 001,00',$pdfUpd),
] as $negative) {
    incoming_support_check(diadoc_invoice_support_pdf_upd_facts($negative)===null,'Reject conflicting PDF UPD evidence.');
}
$wrongQuantity=diadoc_invoice_support_pdf_upd_facts(str_replace('шт   1,000','шт   2,000',$pdfUpd));
incoming_support_check($wrongQuantity!==null && $wrongQuantity['function']==='ДОП' && $wrongQuantity['accountingLines']===[],
    'The printed function can be proved without inventing inconsistent 1C quantities.');
incoming_support_check(diadoc_invoice_support_metadata_kind('Nonformalized','Электронный документ','УПД (статус 2) №101.pdf')==='upd'
    && diadoc_invoice_support_metadata_kind('Nonformalized','Акт №101','УПД №101.pdf')==='unknown',
    'Use the filename alongside the title and block contradictory types.');
incoming_support_check(!diadoc_invoice_support_known_nonclosing('Nonformalized','Документ',null)
    && diadoc_invoice_support_known_nonclosing('Nonformalized','Документ','Транспортная накладная №3.pdf')
    && diadoc_invoice_support_known_nonclosing('PowerOfAttorney','Документ',null),
    'A neutral linked label is not evidence that the file is outside the closing package.');

$firstPage=<<<'TEXT'
Счет на оплату № 77 от 12 декабря 2026 г.
Поставщик: ООО «Тест», ИНН 1234567894
Покупатель: ООО «Покупатель», ИНН 2222222223
TEXT;
incoming_support_check(diadoc_invoice_support_pdf_holder($firstPage,'1234567894')===null
    && (diadoc_invoice_support_multipage_holder($firstPage."\fВсего к оплате: 300,00\f",'1234567894')['total']??null)===30000,
    'Use a later page total only for one identifiable invoice.');
foreach ([
    $firstPage."\fСчет на оплату № 77 от 12 декабря 2026 г.\nВсего к оплате: 300,00",
    $firstPage."\fПокупатель: ООО «Другой», ИНН 5555555555\nВсего к оплате: 300,00",
    "Счет на оплату № 77 от 12 декабря 2026 г.\f".$firstPage."\nВсего к оплате: 300,00",
] as $negative) {
    incoming_support_check(diadoc_invoice_support_multipage_holder($negative,'1234567894')===null,
        'Continuation must not establish or change the invoice reference or the parties.');
}

$registry=<<<'TEXT'
Реестр №07 от 12.12.2026 к УПД (акту) №103 ООО «Тест» ИНН 1111111111
Заказчик: ООО «Покупатель» ИНН 2222222222
Товары (работы, услуги) Кол-во Цена Сумма Скидка НДС 22% Итого с НДС
1 300.00 0.00 54.10 300.00
2 Тестовая строка 120.00 0.00 21.64 120.00
420.00 0.00 75.74 420.00
Представитель исполнителя_______
TEXT;
$registry=str_replace("\r\n","\n",$registry);
$closing=['seller'=>'1111111111','buyer'=>'2222222222','number'=>'103','date'=>'2026-12-12','total'=>42000];
incoming_support_check(diadoc_package_pdf_closing_register_matches(str_replace("\n","\r\n",$registry),$closing)
    && diadoc_package_pdf_closing_register_matches(str_replace("\n1 300.00",
        "\nДата\nприема\nИтого с НДС,\nRUB\nномер\nуслуги\nраскреп\nление\f2 из 2\n1 300.00",$registry),$closing),
    'Identify a register by the printed UPD reference and the verified summary across PDF pages.');
foreach ([
    str_replace('№103','№104',$registry),
    str_replace('2222222222','2222222220',$registry),
    str_replace('1111111111','1111111111 ИНН 5555555555',$registry),
    str_replace('12.12.2026','13.12.2026',$registry),
    str_replace('54.10 300.00','54.10 301.00',$registry),
    str_replace('420.00 0.00','420.00 1.00',$registry),
    str_replace('75.74 420.00','555.00 420.00',$registry),
    str_replace('2 Тестовая','3 Тестовая',$registry),
    $registry."\n".$registry,
] as $negative) {
    incoming_support_check(!diadoc_package_pdf_closing_register_matches($negative,$closing),
        'Conflicting registry evidence must keep the original pending.');
}
echo "Single transport VAT and PDF UPD evidence passed.\n";
