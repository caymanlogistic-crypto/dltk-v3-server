<?php
declare(strict_types=1);

require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function check_historical_upd(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function historical_test_inn(string $prefix): string {
    for ($i=0;$i<=9;$i++) {
        if (diadoc_original_invoice_inn_checksum($prefix.$i)) return $prefix.$i;
    }
    throw new RuntimeException('Invalid synthetic INN prefix');
}

$sellerInn=historical_test_inn('120000001');
$buyerInn=historical_test_inn('120000002');
$otherInn=historical_test_inn('120000003');
$box=str_repeat('a',32);
$partner=str_repeat('b',32);
$message=str_repeat('c',32);
$paper=str_repeat('d',32);
$upd=str_repeat('e',32);
$buyerTitle=str_repeat('f',32);
$invoice=['box_id'=>$box,'partner'=>$partner,'message_id'=>$message,'entity_id'=>$paper,'seller_inn'=>$sellerInn,
    'invoice_title'=>'Счет на оплату №47/2 от 6 декабря 2026 г.','document_type'=>'Nonformalized',
    'provider_title'=>'invoice-47_2.pdf','archive_pending'=>0,'revoked'=>false,'archive_version'=>str_repeat('f',64)];
$signed=static fn(int $index,string $id,string $author): array=>['TitleIndex'=>$index,'TitleEntityId'=>$id,
    'Author'=>['BoxId'=>$author],'AuthorSignatureStatus'=>'SenderSignatureCheckedAndValid'];
$document=static fn(string $id,string $kind,array $extra): array=>['EntityType'=>'Attachment','AttachmentType'=>$kind,'EntityId'=>$id,
    'DocumentInfo'=>['DocumentType'=>$kind,'DocumentDirection'=>'Inbound','EntityId'=>$id,'MessageId'=>$message,
        'CounteragentBoxId'=>$partner,'InitialDocumentIds'=>[],'SubordinateDocumentIds'=>[],'IsDeleted'=>false,
        'IsTest'=>false,'RevocationStatus'=>'RevocationStatusNone','SenderSignatureStatus'=>'SenderSignatureCheckedAndValid']+$extra];
$signature=static fn(string $id,string $parent,string $boxId): array=>['EntityType'=>'Signature','EntityId'=>str_repeat($id,32),
    'ParentEntityId'=>$parent,'SignerBoxId'=>$boxId];
$metadata=['DocumentStatus'=>'InboundWithRecipientSignature','InvoiceAmendmentFlags'=>0,'DocumentFunction'=>'СЧФДОП',
    'Currency'=>643,'Total'=>'12200.00','Vat'=>'2200.00'];
$entities=[
    $document($paper,'Nonformalized',['TitleDocflows'=>[$signed(0,$paper,$partner)]]),$signature('1',$paper,$partner),
    $document($upd,'UniversalTransferDocument',['TitleDocflows'=>[$signed(0,$upd,$partner),$signed(1,$buyerTitle,$box)],
        'UniversalTransferDocumentMetadata'=>$metadata,'RecipientResponseStatus'=>'WithRecipientSignature',
        'DocumentNumber'=>'47/2','DocumentDate'=>'06.12.2026']),$signature('2',$upd,$partner),
    ['EntityType'=>'Attachment','AttachmentType'=>'UniversalTransferDocumentBuyerTitle','EntityId'=>$buyerTitle,'ParentEntityId'=>$upd],
    $signature('3',$buyerTitle,$box),
];
$manifest=['MessageId'=>$message,'FromBoxId'=>$partner,'ToBoxId'=>$box,'IsDeleted'=>false,'IsTest'=>false,'IsDraft'=>false,'Entities'=>$entities];
$proof=diadoc_historical_upd_manifest($manifest,$invoice);
check_historical_upd($proof!==null && $proof['members']===['paper'=>[1,2],'seller'=>[3,4],'buyer'=>[5,6]],'unique signed pair');
$variants=[
    [2=>['DocumentInfo'=>['RevocationStatus'=>'RevocationAccepted']]],
    [2=>['DocumentInfo'=>['UniversalTransferDocumentMetadata'=>['InvoiceAmendmentFlags'=>1]]]],
    [2=>['DocumentInfo'=>['TitleDocflows'=>[1=>['AuthorSignatureStatus'=>'WaitingForSenderSignature']]]]],
    [3=>['SignerBoxId'=>$box]],
    [4=>['ParentEntityId'=>$paper]],
    [5=>['SignerBoxId'=>$partner]],
    [6=>['EntityId'=>str_repeat('4',32)]+$entities[0]],
    [6=>$signature('4',$upd,$partner)],
];
foreach ($variants as $variant) {
    $changed=array_replace_recursive($manifest,['Entities'=>$variant]);
    check_historical_upd(diadoc_historical_upd_manifest($changed,$invoice)===null,'unsafe package');
}
$unsigned=$manifest;
array_pop($unsigned['Entities']);
array_pop($unsigned['Entities']);
check_historical_upd(diadoc_historical_upd_manifest($unsigned,$invoice)===null,'no buyer title');
check_historical_upd(!diadoc_historical_upd_candidate(array_replace($invoice,['invoice_title'=>'Счет №47/2 от 9 декабря 2026 г.']),'invoice'),
    'a current invoice never enters historical checking');
check_historical_upd(!diadoc_historical_upd_candidate($invoice,'package'),'a known package register takes precedence');

$pdfText=<<<TEXT
Счет на оплату № 47/2 от 6 декабря 2026 г.
Поставщик      ООО "Синтетический перевозчик", ИНН $sellerInn, КПП 120001001, Город А
Покупатель     ООО "Синтетический покупатель", ИНН $buyerInn, КПП 120002001, Город Б
№                  Товар (Услуга)                   Код         Кол-во      Ед.           Цена           Сумма
1                       2                           3             4            5            6            7
1    Автоперевозка AAAU1234567, BBBU1234568 1234567                 2 шт                6 100,00         12 200,00
                                                                         2                              12 200

                                                                        Итого:                            12 200,00
                                                         В том числе НДС 22%:                              2 200,00
                                                               Всего к оплате:                            12 200,00

Всего наименований 1, на сумму 12 200,00 руб.
TEXT;
$pdf=diadoc_historical_upd_pdf_facts($pdfText);
check_historical_upd($pdf!==null && $pdf['gross']===1220000 && $pdf['vat']===220000,'printed quantity, amounts, and VAT');
check_historical_upd(diadoc_historical_upd_pdf_facts(str_replace('2 200,00','2 201,00',$pdfText))===null,'printed tax');
check_historical_upd(diadoc_historical_upd_pdf_facts(str_replace('BBBU1234568','AAAU1234567',$pdfText))===null,'duplicate printed container');
check_historical_upd(diadoc_historical_upd_pdf_facts(str_replace('2 шт','3 шт',$pdfText))===null,'printed quantity');
check_historical_upd(diadoc_historical_upd_pdf_facts(str_replace('12 200,00 руб.','12 200,00 евро',$pdfText))===null,'foreign currency');
$xmlSeller=<<<XML
<Файл ВерсФорм="5.03" ИдФайл="synthetic-seller"><Документ КНД="1115131" Функция="СЧФДОП" ДатаИнфПр="07.12.2026" ВремИнфПр="14.01.05">
<СвСчФакт НомерДок="47/2" ДатаДок="06.12.2026">
<СвПрод><ИдСв><СвЮЛУч ИННЮЛ="$sellerInn" КПП="120001001"/></ИдСв></СвПрод>
<СвПокуп><ИдСв><СвЮЛУч ИННЮЛ="$buyerInn" КПП="120002001"/></ИдСв></СвПокуп>
<ДенИзм КодОКВ="643" НаимОКВ="Российский рубль" КурсВал="1.00"/></СвСчФакт>
<ТаблСчФакт><СведТов НаимТов="Автоперевозка AAAU1234567, BBBU1234568" КолТов="2" ОКЕИ_Тов="796" НалСт="22%"
ЦенаТов="5000.00" СтТовБезНДС="10000.00" СтТовУчНал="12200.00"><ДопСведТов КодТов="1234567"/><СумНал><СумНал>2200.00</СумНал></СумНал></СведТов>
<ВсегоОпл СтТовБезНДСВсего="10000.00" СтТовУчНалВсего="12200.00"><СумНалВсего><СумНал>2200.00</СумНал></СумНалВсего></ВсегоОпл></ТаблСчФакт>
<СвПродПер><СвПер ДатаПер="06.12.2026"/></СвПродПер></Документ></Файл>
XML;
$signatureBytes='detached synthetic signature';
$embedded=base64_encode($signatureBytes);
$xmlBuyer=<<<XML
<Файл ВерсФорм="5.03"><Документ КНД="1115132">
<ИдИнфПрод ИдФайлИнфПр="synthetic-seller" ДатаФайлИнфПр="07.12.2026" ВремФайлИнфПр="14.01.05"><ЭП>$embedded</ЭП></ИдИнфПрод>
<СодФХЖ4 Функция="СЧФДОП" ДатаДокИнфПр="06.12.2026"><СвПрин ДатаПрин="06.12.2026"><КодСодОпер КодИтога="1"/></СвПрин></СодФХЖ4>
</Документ></Файл>
XML;
$confirm=static function(string $sellerText,string $buyerText) use ($proof,$pdf,$signatureBytes): ?string {
    $seller=diadoc_historical_upd_xml($sellerText);
    $buyer=diadoc_historical_upd_xml($buyerText);
    return $seller!==null && $buyer!==null ? diadoc_historical_upd_confirm($proof,$pdf,$seller,$buyer,$signatureBytes) : null;
};
check_historical_upd($confirm($xmlSeller,$xmlBuyer)==='2026-12-06','manifest and XML agree');
foreach ([$sellerInn=>$otherInn,$buyerInn=>$otherInn,'НомерДок="47/2"'=>'НомерДок="48/2"','НалСт="22%"'=>'НалСт="20%"',
    '2200.00'=>'2100.00','BBBU1234568'=>'BBBU1234569','КолТов="2"'=>'КолТов="3"','ДатаПер="06.12.2026"'=>'ДатаПер="10.12.2026"',
    'КПП="120002001"'=>'КПП="120003001"','СтТовУчНалВсего="12200.00"'=>'СтТовУчНалВсего="12201.00"'] as $from=>$to) {
    $mutated=str_replace((string)$from,$to,$xmlSeller);
    check_historical_upd($mutated!==$xmlSeller && $confirm($mutated,$xmlBuyer)===null,'seller conflict '.(string)$from);
}
foreach (['ДатаПрин="06.12.2026"'=>'ДатаПрин="07.12.2026"','14.01.05'=>'14.11.05',$embedded=>base64_encode('other signature'),
    'synthetic-seller'=>'other-file','КодИтога="1"'=>'КодИтога="2"'] as $from=>$to) {
    $mutated=str_replace($from,$to,$xmlBuyer);
    check_historical_upd($mutated!==$xmlBuyer && $confirm($xmlSeller,$mutated)===null,'buyer title conflict');
}

$reading=['state'=>'partial','source'=>'invoice','pairs'=>[],'undated'=>$pdf['containers'],'serviceInvoiceTotal'=>1220000,
    'services'=>[['label'=>'Автоперевозка AAAU1234567, BBBU1234568','type'=>'review','date'=>null,'container'=>null,
        'fields'=>[],'amountMinor'=>1220000,'source'=>'invoice']]];
$cache=['invoice_archive_version'=>$invoice['archive_version'],'source_key'=>'invoice','reading'=>wjson($reading)];
check_historical_upd(diadoc_invoice_trip_display($invoice,'invoice',$cache)===$reading,'read legacy cache without proof');
$cache['reading']=wjson($reading+['historicalUpd'=>['date'=>'2026-12-06','containers'=>$pdf['containers'],
    'reference'=>array_reverse($pdf['reference'],true),'sellerInn'=>$sellerInn,'invoiceEntity'=>$paper]]);
$display=diadoc_invoice_trip_display($invoice,'invoice',$cache);
$dated=diadoc_invoice_trip_evidence($display,false,[]);
check_historical_upd($display['state']==='ready' && $display['undated']===[] && $display['pairs']===[]
    && $dated['services'][0]['tripResult']===['state'=>'old_period'] && $dated['services'][0]['amountMinor']===1220000,
    'historical service date preserves the one undivided line and produces no trip');
foreach ([['archive_pending'=>1],['revoked'=>true],['seller_inn'=>$otherInn],['entity_id'=>$upd],['provider_title'=>'invoice.xml'],
    ['invoice_title'=>'Счет на оплату №47/3 от 6 декабря 2026 г.'],['invoice_title'=>'Счет на оплату №47/2 от 7 декабря 2026 г.']] as $change) {
    check_historical_upd(diadoc_invoice_trip_display(array_replace($invoice,$change),'invoice',$cache)===$reading,
        'a pending or revoked document falls back to original evidence');
}
check_historical_upd(diadoc_invoice_trip_display(array_replace($invoice,['archive_version'=>str_repeat('e',64)]),'invoice',$cache)['state']==='pending',
    'proof cannot outlive its archive version');
$archivePath=tempnam(sys_get_temp_dir(),'diadoc-historical-');
if ($archivePath===false) throw new RuntimeException('Test archive path unavailable');
$archive=new ZipArchive();
try {
    check_historical_upd($archive->open($archivePath,ZipArchive::OVERWRITE)===true,'test archive opens');
    $archive->addFromString('diadoc-message.json',wjson($manifest));
    $archive->addFromString('003-seller.xml',$xmlSeller);
    $archive->addFromString('005-buyer.xml',$xmlBuyer);
    check_historical_upd($archive->close() && $archive->open($archivePath)===true,'test archive opens with proof');
    $version=diadoc_archive_content_version($manifest,['003-seller.xml'=>hash('sha256',$xmlSeller),'005-buyer.xml'=>hash('sha256',$xmlBuyer)]);
    $deadline=hrtime(true)+2_000_000_000;
    check_historical_upd(diadoc_historical_upd_current_archive($archive,$manifest,$version,$deadline),'current archive content proof');
    $archive->addFromString('003-seller.xml',str_replace('ДатаПер="06.12.2026"','ДатаПер="05.12.2026"',$xmlSeller));
    $archive->addFromString('005-buyer.xml',str_replace('ДатаПрин="06.12.2026"','ДатаПрин="05.12.2026"',$xmlBuyer));
    check_historical_upd($archive->close() && $archive->open($archivePath)===true,'tampered archive reopens');
    check_historical_upd(!diadoc_historical_upd_current_archive($archive,$manifest,$version,$deadline),'both title dates changed under the same stored version');
} finally {
    $archive->close();
    unlink($archivePath);
}
echo "Historical Diadoc UPD dating, signatures, independent originals, and cache checks passed.\n";
