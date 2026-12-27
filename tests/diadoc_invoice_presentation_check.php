<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoicePresentation.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function check_invoice_presentation(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$priorReceipt=['state'=>'approved','decision_package'=>'{"primarySignaturePending":true}'];
$state=diadoc_incoming_invoice_display_state($priorReceipt,$decisionPackage);
check_invoice_presentation($state==='approved'
    && diadoc_incoming_invoice_signature_label('diadoc',$state,$decisionPackage)==='Ожидает основной подписи УПД в Диадоке',
    'The list retains the approval decision and explains the pending primary signature');
check_invoice_presentation(diadoc_incoming_invoice_signature_label('diadoc','approved',
    json_decode($priorReceipt['decision_package'],true))==='Ожидает основной подписи УПД в Диадоке',
    'The detail uses the same primary signature label as the list');
check_invoice_presentation(diadoc_incoming_invoice_signature_label('diadoc','approved')==='На подписании'
    && diadoc_incoming_invoice_signature_label('diadoc','accepted',$decisionPackage)==='Подписан'
    && diadoc_incoming_invoice_signature_label('manual','approved',$decisionPackage)===null,
    'The waiting marker cannot change ordinary approval, completed signatures or manual uploads');

$message=str_repeat('a',32);
$billId=str_repeat('b',32);
$box=str_repeat('f',32);
$actId=str_repeat('c',32);
$registerId=str_repeat('d',32);
$ref=static fn(string $id): array=>['EntityId'=>$id,'MessageId'=>$message];
$entity=static fn(array $links=[]): array=>['EntityType'=>'Attachment','AttachmentType'=>'Nonformalized',
    'DocumentInfo'=>['DocumentDirection'=>'Inbound']+$links];
$entities=[$billId=>$entity(['SubordinateDocumentIds'=>[$ref($actId)]]),
    $actId=>$entity(['InitialDocumentIds'=>[$ref($billId)]]),$registerId=>$entity()];
check_invoice_presentation(diadoc_invoice_support_relation($entities,$billId,$actId,$message,$box)==='direct',
    'An act linked as a separate document is visible from its invoice');
$entities[$registerId]=$entity(['SubordinateDocumentIds'=>[$ref($billId),$ref($actId)]]);
$entities[$billId]=$entity(['InitialDocumentIds'=>[$ref($registerId)]]);
$entities[$actId]=$entity(['InitialDocumentIds'=>[$ref($registerId)]]);
check_invoice_presentation(diadoc_invoice_support_relation($entities,$billId,$actId,$message,$box)==='shared',
    'Reciprocal links identify an invoice and act under the same register');
$entities[$actId]['DocumentInfo']['InitialDocumentIds'][0]['MessageId']=str_repeat('e',32);
check_invoice_presentation(diadoc_invoice_support_relation($entities,$billId,$actId,$message,$box)===null,
    'An explicit foreign message cannot use the unlinked fallback');
$entities[$actId]=$entity(['RevocationStatus'=>'RevocationAccepted']);
check_invoice_presentation(!diadoc_invoice_support_entity($entities[$actId]),'A revoked act cannot be exposed');
$entities[$registerId]['FileName']='Реестр.xlsx';
$secondBill=str_repeat('e',32);
$entities[$secondBill]=['AttachmentType'=>'ProformaInvoice']+$entity(['InitialDocumentIds'=>[$ref($registerId)]]);
check_invoice_presentation(!diadoc_invoice_support_single_bill($entities,$billId,[$actId=>'Акт']),
    'Two bills in a shared package make an UPD with equal amounts ambiguous');

$updXml='<Файл><Документ Функция="СЧФДОП"><СвСчФакт НомерДок="75" ДатаДок="17.12.2026">'
    .'<СвПрод><Орг ИННЮЛ="1234567890"/></СвПрод><СвПокуп><Орг ИННЮЛ="0987654321"/></СвПокуп><ДенИзм КодОКВ="643"/>'
    .'</СвСчФакт><ТаблСчФакт><СведТов НаимТов="Услуга &lt;script&gt;" СтТовУчНал="113500.00"/>'
    .'<ВсегоОпл СтТовУчНалВсего="113500.00"/></ТаблСчФакт></Документ></Файл>';
$upd=diadoc_invoice_support_upd($updXml);
$updView=diadoc_invoice_presentation_xml_html($upd,upd:true);
check_invoice_presentation(diadoc_invoice_support_upd_facts($upd)['total']===11350000
    && str_contains($updView,'Номер УПД') && str_contains($updView,'&lt;script&gt;') && !str_contains($updView,'<script>'),
    'The linked formal UPD retains its fields and escapes XML values in the invoice preview');
$badUpd=diadoc_invoice_support_upd(str_replace('СтТовУчНал="113500.00"','СтТовУчНал="113499.99"',$updXml));
check_invoice_presentation(diadoc_invoice_support_upd_facts($badUpd)===null,'The issued UPD must balance to the kopeck');

$actText="Акт №75 от 17.12.2026\r\nИсполнитель: Учебный перевозчик ИНН 1234567890\r\n"
    ."Заказчик: Учебная компания ИНН 0987654321\r\nИтого: 113500.00\r\n";
check_invoice_presentation(diadoc_invoice_support_act_text_facts($actText)['total']===11350000,
    'Act facts accept an exact printed total on CRLF text without an explicit currency');
check_invoice_presentation(diadoc_invoice_support_act_text_facts($actText."Валюта документа: RUB\r\n")['total']===11350000
    && diadoc_invoice_support_act_text_facts($actText."Валюта документа: USD\r\n")===null,
    'An explicit foreign currency cannot link to the invoice by matching numeric amounts');

$config=tempnam(sys_get_temp_dir(),'diadoc-test-config-');
$outer=tempnam(sys_get_temp_dir(),'diadoc-test-outer-');
$book=tempnam(sys_get_temp_dir(),'diadoc-test-book-');
if ($config===false || $outer===false || $book===false) throw new RuntimeException('Cannot create temporary fixtures');
$oldConfig=getenv('DLTK_CONFIG_FILE');
try {
    $dir=str_replace('\\','/',dirname($config));
    file_put_contents($config,"[workspace]\nAPP_URL=http://127.0.0.1\nWS_URL=ws://127.0.0.1\nDB_NAME=fixture\nDB_USER=fixture\nDB_PASSWORD=\nPRIVATE_DIR=\"$dir\"\n");
    putenv('DLTK_CONFIG_FILE='.$config);

    $xml='<Файл><Документ><СодСч НомерДок="001"><СвПрод><Орг НаимОрг="Учебный" ИННЮЛ="0000000000"/></СвПрод>'
        .'<Табл><СведТовЦенПок НомСтр="1" НаимТов="&lt;script&gt;содержимое&lt;/script&gt;" СтТовУчНал="15.20"/></Табл>'
        .'<ВсегоОпл СтТовУчНалВсего="15.20"/></СодСч></Документ></Файл>';
    $pdf="%PDF-1.4\n% fixture";
    $xlsx=new ZipArchive();
    check_invoice_presentation($xlsx->open($book,ZipArchive::OVERWRITE)===true,'Create workbook fixture');
    $xlsx->addFromString('xl/workbook.xml','<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        .'<sheets><sheet name="Первый" r:id="main"/><sheet name="Внешний" r:id="remote"/><sheet name="Второй" r:id="next"/></sheets></workbook>');
    $xlsx->addFromString('xl/_rels/workbook.xml.rels','<Relationships>'
        .'<Relationship Id="main" Type="x/worksheet" Target="worksheets/sheet1.xml"/>'
        .'<Relationship Id="remote" Type="x/worksheet" TargetMode="External" Target="https://example.test/worksheet.xml"/>'
        .'<Relationship Id="next" Type="x/worksheet" Target="/xl/worksheets/sheet2.xml"/></Relationships>');
    $xlsx->addFromString('xl/worksheets/sheet1.xml','<worksheet><sheetData><row r="1">'
        .'<c r="A1" t="inlineStr"><is><t>&lt;em&gt;строка&lt;/em&gt;</t></is></c><c r="B1"><f>HYPERLINK("https://example.test")</f><v>42</v></c>'
        .'</row><row r="501"><c r="A501"><v>99</v></c></row></sheetData></worksheet>');
    $xlsx->addFromString('xl/worksheets/sheet2.xml','<worksheet><sheetData><row r="1"><c r="A1"><v>10</v></c></row></sheetData></worksheet>');
    $xlsx->close();

    $zip=new ZipArchive();
    check_invoice_presentation($zip->open($outer,ZipArchive::OVERWRITE)===true,'Create archive fixture');
    foreach (['invoice.xml'=>$xml,'document.xml'=>'<Файл><Документ><СвСчФакт /></Документ></Файл>',
        'doc-type.xml'=>'<!DOCTYPE ProformaInvoice SYSTEM "https://example.test/xml"><ProformaInvoice/>','attachment.pdf'=>$pdf,
        'forged.pdf'=>'<html>read me</html>','bad.xlsx'=>"PK\x03\x04junk",'valid.xlsx'=>file_get_contents($book),
        'bad.xls'=>"\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\0",504),'technical.sig'=>'signed'] as $name=>$value) {
        $zip->addFromString($name,$value);
    }
    $zip->close();
    check_invoice_presentation($zip->open($outer,ZipArchive::RDONLY)===true,'Open archive fixture');
    $bundle=$outer.'-mixed.zip';
    $metadata=['box_id'=>str_repeat('c',32),'message_id'=>str_repeat('d',32),
        'archive_version'=>bin2hex(random_bytes(32)),'entity_id'=>str_repeat('a',32)];
    $entries=[['EntityId'=>$metadata['entity_id']],['EntityId'=>str_repeat('b',32),'ParentEntityId'=>$metadata['entity_id']]];
    $mixed=new ZipArchive();
    $indexFile=diadoc_invoice_presentation_index_path($metadata);
    try {
        check_invoice_presentation($mixed->open($bundle,ZipArchive::CREATE|ZipArchive::EXCL)===true,'Create paired originals');
        $mixed->addFromString('diadoc-message.json',json_encode(['Entities'=>$entries],JSON_THROW_ON_ERROR));
        $mixed->addFromString('001-invoice.xml',$xml);
        $mixed->addFromString('002-proof.pdf',$pdf);
        $mixed->close();
        check_invoice_presentation($mixed->open($bundle,ZipArchive::RDONLY)===true,'Open the two documents');
        check_invoice_presentation(diadoc_invoice_presentation_archive_single($metadata,$mixed)===null,'Two originals');
        DiadocPdfIndex::reading(static function() use ($mixed,$metadata,$indexFile): void {
            check_invoice_presentation(diadoc_invoice_presentation_prime($metadata,$mixed)==='unavailable'
                && !file_exists($indexFile),'Pending child prevents single XML preview from being cached');
        });
        check_invoice_presentation(diadoc_invoice_presentation_prime($metadata,$mixed)==='indexed'
            && diadoc_invoice_presentation_index_read($indexFile)===null,'New pass sees the whole package');
        $mixed->close();
    } finally {
        unset($mixed);
        if (is_file($indexFile)) unlink($indexFile);
        if (is_file($bundle)) unlink($bundle);
    }

    $kinds=[];
    for ($i=0;$i<$zip->numFiles;$i++) {
        $entry=$zip->statIndex($i);
        $kind=diadoc_invoice_presentation_kind($zip,$i,[$entry['size'],$entry['name'],false]);
        if ($kind!==null) $kinds[$entry['name']]=$kind;
    }
    $zip->close();
    check_invoice_presentation(array_keys($kinds)===['invoice.xml','attachment.pdf','valid.xlsx'],
        'Only verified human-readable members appear');
    check_invoice_presentation($kinds['invoice.xml']['title']==='Счёт на оплату №001','Formal invoice has a readable title and leading zeros');
    $invoice=diadoc_invoice_presentation_xml_html($kinds['invoice.xml']['invoice']);
    check_invoice_presentation(str_contains($invoice,'&lt;script&gt;') && !str_contains($invoice,'<script>') && str_contains($invoice,'15.20'),
        'Formal XML values are escaped and totals are visible');

    $truncated=false;
    $sheets=diadoc_invoice_presentation_xlsx(file_get_contents($book),$truncated);
    $rendered=diadoc_invoice_presentation_sheets($sheets,$truncated);
    check_invoice_presentation(array_column($sheets,'name')===['Первый','Второй'] && $sheets[0]['rows'][1][1]==='42'
        && !str_contains($rendered,'HYPERLINK') && str_contains($rendered,'&lt;em&gt;') && $truncated,
        'XLSX uses cached data, ignores external sheets and reports a skipped row beyond the preview limit');
    check_invoice_presentation(diadoc_invoice_presentation_name('84e7bf73-0854-4a5f-bfb7-d8d988a05d04.pdf',false,2)==='Приложение 2',
        'Generated filenames have useful labels');

    $sst=[pack('V2vC',1,1,3,0).'A',"\x01".mb_convert_encoding('БВ','UTF-16LE','UTF-8')];
    check_invoice_presentation(diadoc_invoice_presentation_biff_shared($sst)===['AБВ']
        && diadoc_invoice_presentation_biff_rk(0xfffffff6)===-3.0,'BIFF8 continues strings and reads signed cell values');
    echo "Invoice preview member checks, XML escaping, XLSX limits and BIFF8 decoding passed.\n";
} finally {
    putenv($oldConfig===false ? 'DLTK_CONFIG_FILE' : 'DLTK_CONFIG_FILE='.$oldConfig);
    unlink($book);
    unlink($outer);
    unlink($config);
}
