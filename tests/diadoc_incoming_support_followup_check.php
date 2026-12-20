<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function incoming_support_check(bool $result,string $failure): void {
    if (!$result) throw new RuntimeException($failure);
}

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
echo "Single transport VAT and PDF UPD evidence passed.\n";
