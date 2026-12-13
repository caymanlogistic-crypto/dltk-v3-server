<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoicePresentation.php';

function check_invoice_presentation(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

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
