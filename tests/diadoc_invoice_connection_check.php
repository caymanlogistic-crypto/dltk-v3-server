<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function check_invoice_connection(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}

$invoiceEntity=['EntityId'=>str_repeat('a',32),'EntityType'=>'Attachment','Content'=>['Size'=>7]];
$registerEntity=['EntityId'=>str_repeat('b',32),'EntityType'=>'Attachment','AttachmentType'=>'Nonformalized',
    'ParentEntityId'=>$invoiceEntity['EntityId']];
$receiptEntity=['EntityId'=>str_repeat('c',32),'EntityType'=>'Attachment','AttachmentType'=>'InvoiceReceipt',
    'ParentEntityId'=>$invoiceEntity['EntityId'],'Content'=>['Size'=>7]];
$originals=static fn(array $entities,array $content): ?array=>diadoc_archive_originals(['Entities'=>$entities],
    static fn(int $index): ?string=>isset($content[$index]) ? hash('sha256',$content[$index]) : null);
$originalsBefore=$originals([$invoiceEntity,$registerEntity],['invoice','register']);
check_invoice_connection(count($originalsBefore)===2
    && $originalsBefore===$originals([$receiptEntity,$registerEntity,$invoiceEntity],['receipt','register','invoice']),
    'Reordered files and a new receipt preserve the archived originals');
check_invoice_connection($originalsBefore!==$originals([$invoiceEntity,$registerEntity],['invoice','changed register'])
    && $originalsBefore!==$originals([$invoiceEntity,['ParentEntityId'=>str_repeat('d',32)]+$registerEntity],['invoice','register'])
    && $originals([$invoiceEntity,$registerEntity],[1=>'register'])===null,
    'Embedded replacements without Size, changed links, and missing originals invalidate the old archive evidence');

$approvalInn='1234567890';
$invoiceForApproval=['approved_bucket'=>null,'approved_inn'=>null,'approved_revision'=>null,
    'recognition_revision'=>str_repeat('a',64),'resolved_register'=>[null,false],'revoked'=>false,'review_revoked'=>false];
check_invoice_connection(!diadoc_invoice_approval_current($invoiceForApproval,'carriers',$approvalInn),
    'A recognized invoice stays private until a supervisor confirms it');
$approval=$invoiceForApproval;
$approval['approved_bucket']='carriers';
$approval['approved_inn']=$approvalInn;
$approval['approved_revision']=diadoc_invoice_approval_revision($approval,'carriers',$approvalInn);
check_invoice_connection(diadoc_invoice_transfer_revision($approval['approved_revision'],null)===$approval['approved_revision']
    && diadoc_invoice_transfer_revision($approval['approved_revision'],'first')!==
        diadoc_invoice_transfer_revision($approval['approved_revision'],'second'),
    'A recalled invoice requires a fresh view before transfer');
check_invoice_connection(diadoc_invoice_approval_current($approval,'carriers',$approvalInn)
    && !diadoc_invoice_approval_current($approval,'terminals',$approvalInn)
    && !diadoc_invoice_approval_current($approval,'carriers','9876543210'),
    'Approval applies to the confirmed category and supplier');
$newRegister=['box_id'=>str_repeat('b',32),'message_id'=>str_repeat('c',32),
    'archive_version'=>str_repeat('d',64),'archive_member'=>2];
foreach ([['recognition_revision'=>str_repeat('e',64)],['resolved_register'=>[$newRegister,false]],
    ['resolved_register'=>[null,true]],['revoked'=>true],['review_revoked'=>true]] as $change) {
    check_invoice_connection(!diadoc_invoice_approval_current(array_replace($approval,$change),'carriers',$approvalInn),
        'Approval stops exposing a changed or revoked invoice');
}

$historical=['invoice_title'=>'Счёт на оплату № 1364 от 30 ноября 2026 г.','document_type'=>'Nonformalized',
    'provider_document_date'=>'2026-12-09','document_date'=>'2026-12-09'];
check_invoice_connection(diadoc_invoice_trip_date_hint($historical)===['invoiceDateHint'=>'2026-11-30',
    'invoiceDateToleranceDays'=>7],'Original invoice date and approved tolerance');
check_invoice_connection(diadoc_invoice_trip_date_hint(array_replace($historical,['invoice_title'=>'']))===[],
    'Never use the delivery date for an undated nonformalized invoice');
check_invoice_connection(diadoc_invoice_trip_date_hint(array_replace($historical,[
    'invoice_title'=>'Счёт №19483 от 10.12.26','provider_document_date'=>'10.12.2026','document_type'=>'ProformaInvoice',
]))['invoiceDateHint']==='2026-12-10','Short printed year agrees with structured invoice date');
check_invoice_connection(diadoc_invoice_trip_date_hint(array_replace($historical,['document_type'=>'ProformaInvoice']))===[],
    'Conflicting invoice dates do not supply a hint');
$xml='<Файл xmlns="urn:invoice"><Документ ДатаДок="15.12.2026"><СодСч><Табл>'
    .'<СведТовЦенПок НаимТов="Автоперевозка контейнера ABCD1234567 по счёту № 15"/>'
    .'<СведТовЦенПок НаимТов="Простой контейнера ABCD1234567 по заявке от 13.12.2026"/>'
    .'<СведТовЦенПок НаимТов="Перевозка EFGH2345678, дата перевозки 12.12.2026"/>'
    .'</Табл></СодСч><СведТовЦенПок НаимТов="Иной контейнер IJKL3456789"/></Документ></Файл>';
$xmlReading=diadoc_invoice_trip_file(['name'=>'invoice.xml','bytes'=>$xml],false,hrtime(true)+1_000_000_000);
check_invoice_connection($xmlReading['pairs']===[['container'=>'EFGH2345678','date'=>'2026-12-12']]
    && $xmlReading['undated']===['ABCD1234567','EFGH2345678'] && !$xmlReading['complete'],
    'Proforma XML reads only invoice lines and uses only explicitly stated transport dates');
check_invoice_connection(carrier_inbox_xml($xml)['lines']===[],
    'Proforma XML lines are enabled only in the Diadoc invoice recognition path');
$amountXml='<Файл><Документ><СодСч><ДенИзм><КодОКВ>643</КодОКВ></ДенИзм>'
    .'<СведТовЦенПок НаимТов="Автоперевозка контейнера ABCD1234567" ЦенаТов="91.16" СтТовБезНДС="91.16" СтТовУчНал="111.22"/>'
    .'<СведТовЦенПок НаимТов="Сверхнормативный простой контейнер ABCD1234567, дата подачи 12.12.2026" СтТовУчНал="7"/>'
    .'<ВсегоОпл СтТовУчНалВсего="118.22"/></СодСч></Документ></Файл>';
$amountReading=diadoc_invoice_trip_file(['name'=>'invoice.xml','bytes'=>$amountXml],false,hrtime(true)+1_000_000_000,11_822);
$items=$amountReading['services'];
check_invoice_connection(count($items)===2 && $items[0]['amountMinor']===11_122 && $items[0]['date']===null
    && $items[0]['fields']===['Y','CW','CX'] && $items[1]['amountMinor']===700
    && $items[1]['fields']===['DL','DM'] && $items[1]['date']==='2026-12-12',
    'Proforma gross amounts use ordinary transport and idle mappings, preserving explicit and missing service dates');
foreach ([str_replace('118.22','118.23',$amountXml),str_replace('643','840',$amountXml),
    str_replace('СтТовУчНал="7"','СтТовУчНал="-"',$amountXml),
    str_replace('СтТовУчНал="7"','Total="7"',$amountXml)] as $unconfirmedXml) {
    check_invoice_connection(diadoc_invoice_trip_xml_services($unconfirmedXml)===[],
        'Unbalanced, non-ruble or incomplete XML does not create rate evidence');
}
$unknownXml=str_replace('Автоперевозка контейнера ABCD1234567','123',$amountXml);
$unknown=diadoc_invoice_trip_xml_services($unknownXml)[0];
check_invoice_connection($unknown['label']==='123' && $unknown['amountMinor']===11_122 && $unknown['fields']===[],
    'An unknown description preserves the stated amount for manual review');
$invoiceCurrency=['archive_version'=>'a','document_type'=>'XmlProformaInvoice',
    'document_metadata'=>'[{"Key":"CurrencyCode","Value":"840"}]'];
$savedAmounts=['invoice_archive_version'=>'a','source_key'=>'invoice',
    'reading'=>wjson($amountReading+['serviceInvoiceTotal'=>11_822])];
$conflicting=diadoc_invoice_catalog_reading($invoiceCurrency,'invoice',$savedAmounts,[],null,false);
check_invoice_connection($conflicting['services']===[] && !isset($conflicting['serviceInvoiceTotal']) && $conflicting['pairs']!==[],
    'A saved XML reading keeps its trip evidence when a currency conflict blocks ruble comparisons');
$invoiceTotal=array_replace($invoiceCurrency,['document_metadata'=>'[{"Key":"TotalSum","Value":"118.23"}]']);
$conflicting=diadoc_invoice_catalog_reading($invoiceTotal,'invoice',$savedAmounts,[],null,false);
check_invoice_connection(!$conflicting['originalComplete'] && $conflicting['services']===[] && $conflicting['pairs']!==[],
    'A saved XML reading uses the current metadata total and keeps trip evidence when the amounts conflict');
$reconciled=diadoc_invoice_catalog_reading(array_replace($invoiceTotal,['document_metadata'=>'[{"Key":"TotalSum","Value":"118.22"}]']),
    'invoice',$savedAmounts,[],null,false);
check_invoice_connection(count($reconciled['services'])===2 && $reconciled['serviceInvoiceTotal']===11_822,
    'Corrected metadata restores XML amount evidence without waiting for another read of the archive');
$legacyXml='<Файл><СведТов НаимТов="Перевозка контейнера ABCD1234567"/></Файл>';
check_invoice_connection(diadoc_invoice_trip_file(['name'=>'invoice.xml','bytes'=>$legacyXml],
    false,hrtime(true)+1_000_000_000)['undated']===['ABCD1234567'],'The previous XML line format remains readable');
$trip=['id'=>1,'row'=>188,'container'=>'ABCD1234567','date'=>'2026-12-09','archived'=>false];
$oldReview=['services'=>[['tripResult'=>['state'=>'old_period']]],'pairResults'=>[['state'=>'not_found']]];
check_invoice_connection(diadoc_invoice_summary_can_hide(['archive'=>true],$oldReview),
    'A reviewed older invoice can be hidden from the summary');
foreach (['found','ambiguous','carrier_mismatch','carrier_unverified'] as $state) {
    check_invoice_connection(!diadoc_invoice_summary_can_hide(['archive'=>true],
        array_replace($oldReview,['undatedResults'=>['ABCD1234567'=>['state'=>$state]]])),
        'An invoice with a current trip candidate stays in the summary after review');
}
check_invoice_connection(!diadoc_invoice_summary_can_hide(['archive'=>true],['state'=>'pending'])
    && !diadoc_invoice_summary_can_hide(['archive'=>false],$oldReview),
    'An invoice without evidence or an original cannot be hidden');
check_invoice_connection(diadoc_invoice_summary_can_hide(['archive'=>true],['serviceReview'=>'revoked'],true)
    && !diadoc_invoice_summary_can_hide(['archive'=>false],['serviceReview'=>'revoked'],true)
    && !diadoc_invoice_summary_can_hide(['archive'=>true],['serviceReview'=>'revoked']),
    'Only an externally revoked invoice with an available original qualifies for the archive without trip evidence');
check_invoice_connection(!diadoc_invoice_summary_workflow_blocks_archive(['state'=>'revoked'],true)
    && diadoc_invoice_summary_workflow_blocks_archive(['state'=>'revoked'],false)
    && diadoc_invoice_summary_workflow_blocks_archive(['state'=>'revoke_pending'],true),
    'A completed external revocation can be archived without bypassing a pending workflow');
check_invoice_connection(diadoc_invoice_trip_result([$trip],'2026-12-09',null,false)===['state'=>'found','row'=>188],
    'Exact date and container show a current flight');
check_invoice_connection(diadoc_invoice_trip_result([$trip],'2026-11-30',null,true)===['state'=>'date_missing']
    && diadoc_invoice_trip_result([], '2026-11-25',null,true)===['state'=>'date_missing']
    && diadoc_invoice_trip_result([$trip],'2026-12-08',null,false)===['state'=>'old_period'],
    'Only an explicit service date proves the historical period. An early invoice date is only a search hint');
check_invoice_connection(diadoc_invoice_trip_result([$trip],'2026-12-04',null,true)===['state'=>'found','row'=>188],
    'A unique flight within the approved tolerance matches the invoice date');
check_invoice_connection(diadoc_invoice_trip_result([$trip],'2026-12-08','2026-12-10',false)===['state'=>'found','row'=>188],
    'A service period spanning the cutoff can match a current flight');
check_invoice_connection(diadoc_invoice_trip_result([$trip],'2026-12-16',null,false)===['state'=>'found','row'=>188]
    && diadoc_invoice_trip_result([$trip],'2026-12-17',null,false)['state']==='not_found','The tolerance is exactly seven days');
check_invoice_connection(diadoc_invoice_trip_result([$trip,array_replace($trip,['id'=>2,'row'=>189])],
    '2026-12-09',null,false)['state']==='ambiguous','Multiple current flights stay ambiguous');
check_invoice_connection(diadoc_invoice_trip_result([array_replace($trip,['archived'=>true])],
    '2026-12-09',null,false)['state']==='not_found','Archived flights never count as current');
$otherCarrier=array_replace($trip,['id'=>2,'row'=>189,'carrierIssue'=>'carrier_mismatch']);
check_invoice_connection(diadoc_invoice_trip_result([$otherCarrier],'2026-12-09',null,false)
    ===['state'=>'carrier_mismatch','row'=>189],'A matching container and date expose the carrier conflict');
check_invoice_connection(diadoc_invoice_trip_result([$otherCarrier,array_replace($trip,['date'=>'2026-12-16'])],
    '2026-12-09',null,false)===['state'=>'found','row'=>188],'The verified carrier takes priority within the date tolerance');
check_invoice_connection(diadoc_invoice_trip_result([$otherCarrier,array_replace($otherCarrier,['id'=>3,'row'=>190])],
    '2026-12-09',null,false)===['state'=>'ambiguous','row'=>null],'Multiple other carriers never select a trip');
check_invoice_connection(diadoc_invoice_trip_result([array_replace($otherCarrier,['carrierIssue'=>'carrier_unverified','row'=>null])],
    '2026-12-09',null,false)===['state'=>'carrier_unverified','row'=>null],'A missing INN is distinct and the hidden trip number stays hidden');
check_invoice_connection(diadoc_invoice_trip_result([$otherCarrier],'2026-12-17',null,false)['state']==='not_found',
    'A trip beyond the tolerance is not reported as a carrier conflict');

$title='~'.DIADOC_INVOICE_CONNECTION_TITLE.'~iu';
foreach (['Счет на оплату №1675','Счёт 352.pdf','  Счет_на_оплату_24.pdf','Счет№112','Счёт.pdf'] as $label) {
    check_invoice_connection(preg_match($title,$label)===1,'Payable bill title was excluded: '.$label);
}
foreach (['Счёт-фактура №1675','Счет фактура №1675','УПД №1675','Акт №3','Реестр 352.pdf'] as $label) {
    check_invoice_connection(preg_match($title,$label)===0,'Non-bill title was accepted: '.$label);
}
check_invoice_connection(DIADOC_INVOICE_CONNECTION_FROM==='2026-12-09','Invoice connection start date changed');
check_invoice_connection(str_contains(diadoc_invoice_connection_condition(),"d.document_date>='2026-12-09'"),
    'Invoice period is applied to the Diadoc document');

$roles=[
    [true,false,false,false,'carriers'],
    [false,true,false,false,'terminals'],
    [true,true,false,false,null],
    [true,true,true,false,'carriers'],
    [true,true,false,true,'terminals'],
    [true,true,true,true,null],
    [true,false,false,true,null],
    [false,true,true,false,null],
];
foreach ($roles as [$carrier,$terminal,$carrierLinked,$terminalLinked,$expected]) {
    check_invoice_connection(diadoc_invoice_connection_party($carrier,$terminal,$carrierLinked,$terminalLinked)===$expected,
        'Ambiguous document must use its recorded role or stay out of both queues');
}

$supplier='0100000001';
$terminal='0300000001';
$known=[[1=>['name'=>'Перевозчик']],[$supplier=>[1]]];
$directories=[$known,[$terminal=>[2=>'Терминал']],[]];
check_invoice_connection(diadoc_invoice_carrier_responsible([1,2],[1=>'Один сотрудник',2=>'Один сотрудник'])==='Один сотрудник'
    && diadoc_invoice_carrier_responsible([],[])===null
    && diadoc_invoice_carrier_responsible([1,2],[1=>'Первый',2=>'Второй'])===null
    && diadoc_invoice_carrier_responsible([1,2],[1=>'Первый'])===null,
    'Invoice responsibility uses the same unambiguous carrier assignment as the receiving scope');
$row=['seller_inn'=>$supplier,'seller_conflict'=>false,'sender_name'=>null,'box_id'=>'','partner'=>null];
$boxes=[];
check_invoice_connection(diadoc_invoice_catalog_party($row,$directories,$boxes)===['carriers',$supplier,'Перевозчик'],
    'Seller INN from the original selects the carrier');
$row['seller_inn']=$terminal;
check_invoice_connection(diadoc_invoice_catalog_party($row,$directories,$boxes)===['terminals',$terminal,'Терминал'],
    'Seller INN from the original selects the terminal');
$directories[1][$supplier]=[3=>'Та же организация'];
$row['seller_inn']=$supplier;
check_invoice_connection(diadoc_invoice_catalog_party($row,$directories,$boxes)[0]==='unclassified',
    'An organization in both directories needs review');
$row['seller_conflict']=true;
check_invoice_connection(diadoc_invoice_catalog_party($row,$directories,$boxes)[1]===null,
    'Conflicting sellers must not be assigned');
$row['seller_conflict']=false;
$row['seller_inn']=null;
check_invoice_connection(diadoc_invoice_catalog_party($row,$directories,$boxes)[0]==='unclassified',
    'A bill without a proven seller remains available');
check_invoice_connection(!str_contains(diadoc_invoice_catalog_query(),'records')
    && !str_contains(diadoc_invoice_catalog_query(),'carrier_invoice_diadoc_intake'),
    'Invoice catalogue must not use trip matches or reconciliations');
check_invoice_connection(!str_contains(diadoc_invoice_catalog_page_query(true,120),'FORCE INDEX')
    && !str_contains(diadoc_invoice_catalog_page_query(false,120),'FORCE INDEX'),
    'Active registry and inbox pages must let MySQL choose an index for eligible IDs');
check_invoice_connection(substr_count(diadoc_invoice_catalog_page_query(true,120,archivedRead:true),
    'FORCE INDEX (diadoc_document_type_date)')===1,
    'The archive keeps its date index only for eligible IDs');
check_invoice_connection(str_contains(diadoc_invoice_catalog_query(),'FORCE INDEX (diadoc_document_type_date)')
    && !str_contains(diadoc_invoice_catalog_query(point:true),'FORCE INDEX'),
    'Bulk scans retain their own plan and point or duplicate lookups use the optimizer');

$row['seller_inn']=$terminal;
$row['id']=71;
$exclusions=[DIADOC_INVOICE_EXCLUSION_PREFIX.'document:71'=>true];
check_invoice_connection(diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions)
    ===['unclassified',$terminal,'Терминал',['document'=>true,'inn'=>false]],'A single excluded invoice must remain accessible for review');
$row['id']=72;
check_invoice_connection(diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions)[0]==='terminals',
    'A single exclusion must not exclude another bill from the same supplier');
$exclusions[DIADOC_INVOICE_EXCLUSION_PREFIX.'inn:'.$terminal]=true;
check_invoice_connection(diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions)[3]===['document'=>false,'inn'=>true],
    'An excluded INN must cover another current or future bill');
$row['id']=71;
check_invoice_connection(diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions)[3]===['document'=>true,'inn'=>true],
    'Independent document and supplier decisions must be preserved');

$manualDirectories=$directories;
$manualId=$manualDirectories[0][1][$supplier][0];
$manualDirectories[0][0][$manualId]+=['active'=>true,'inn'=>$supplier];
$manualVersion=str_repeat('a',64);
$manualRow=array_replace($row,[
    'id'=>73,'seller_inn'=>'7777777777','archive_version'=>$manualVersion,
    'manual_carrier'=>wjson(['carrierId'=>$manualId,'archiveVersion'=>$manualVersion]),
]);
check_invoice_connection(diadoc_invoice_catalog_decision($manualRow,$manualDirectories,$boxes,[])
    ===['carriers',null,$manualDirectories[0][0][$manualId]['name'],['document'=>false,'inn'=>false,'manualCarrierId'=>$manualId]],
    'Manual carrier assignment changes the tab without proving the supplier INN');
check_invoice_connection(diadoc_invoice_catalog_decision(array_replace($manualRow,['archive_version'=>str_repeat('b',64)]),
    $manualDirectories,$boxes,[])[0]==='unclassified','A different archive has to be classified again');
check_invoice_connection(diadoc_invoice_catalog_decision($manualRow,$manualDirectories,$boxes,
    [DIADOC_INVOICE_EXCLUSION_PREFIX.'inn:'.$supplier=>true])[0]==='unclassified','An excluded carrier cannot be assigned');
check_invoice_connection(diadoc_invoice_catalog_decision(array_replace($manualRow,['seller_inn'=>$terminal]),
    $manualDirectories,$boxes,[])[0]==='terminals','Verified automatic category takes priority over manual assignment');
$archivedManual=['archive_version'=>$manualVersion,'archive_mark'=>wjson($manualVersion)];
check_invoice_connection(diadoc_invoice_catalog_matches_archive_version($archivedManual)
    && !diadoc_invoice_catalog_matches_archive_version(array_replace($archivedManual,['archive_version'=>str_repeat('f',64)]))
    && !diadoc_invoice_catalog_matches_archive_version(['archive_mark'=>wjson($manualVersion)]),
    'Only an archive mark for the current package blocks the carrier assignment');

check_invoice_connection(!str_contains(diadoc_invoice_catalog_query(),'manual_carrier')
    && str_contains(diadoc_invoice_catalog_query(manualAssignment:true),'manual_carrier'),
    'Non-registry consumers do not read manual carrier assignments');

$root=str_repeat('1',32);
$attachment=str_repeat('2',32);
$other=str_repeat('3',32);
$path=tempnam(sys_get_temp_dir(),'diadoc-invoices-');
if ($path===false) throw new RuntimeException('Cannot create archive fixture');
$zip=new ZipArchive();
$opened=false;
try {
    $opened=$zip->open($path,ZipArchive::OVERWRITE)===true;
    check_invoice_connection($opened,'Cannot open archive fixture');
    $zip->addFromString('diadoc-message.json',json_encode(['Entities'=>[
        ['EntityId'=>$root],['EntityId'=>$attachment,'ParentEntityId'=>$root],['EntityId'=>$other],
    ]],JSON_THROW_ON_ERROR));
    $zip->addFromString('001-bill.pdf','bill bytes');
    $zip->addFromString('002-register.xlsx','attached register');
    $zip->addFromString('003-other.pdf','other document');
    $zip->close();
    $opened=$zip->open($path,ZipArchive::RDONLY)===true;
    check_invoice_connection($opened,'Cannot read archive fixture');
    $members=diadoc_invoice_connection_members(['entity_id'=>$root],$zip);
    check_invoice_connection(array_values($members)===[
        [strlen('bill bytes'),'bill.pdf',true],[strlen('attached register'),'register.xlsx',false],
    ],'Only the original and its own attachments belong to the bill');
} finally {
    if ($opened) $zip->close();
    unlink($path);
}

$message=str_repeat('a',32);
$billId=str_repeat('b',32);
$registerId=str_repeat('c',32);
$updId=str_repeat('d',32);
$otherId=str_repeat('e',32);
$basis=static fn(string $id): array=>['EntityId'=>$id,'MessageId'=>$message];
$invoice=['message_id'=>$message,'entity_id'=>$billId,'document_type'=>'ProformaInvoice','document_number'=>'93',
    'document_date'=>'2026-12-10','invoice_title'=>'Счёт №93 от 10.12.2026'];
$manifest=['MessageId'=>$message,'Entities'=>[
    ['EntityId'=>$updId,'EntityType'=>'Attachment','AttachmentType'=>'UniversalTransferDocument',
        'DocumentInfo'=>['SubordinateDocumentIds'=>[$basis($billId),$basis($registerId)],'Metadata'=>[['Key'=>'SellerInn','Value'=>'1234567894']]]],
    ['EntityId'=>$billId,'EntityType'=>'Attachment','AttachmentType'=>'ProformaInvoice',
        'DocumentInfo'=>['InitialDocumentIds'=>[$basis($updId)]]],
    ['EntityId'=>$registerId,'EntityType'=>'Attachment','AttachmentType'=>'Nonformalized','FileName'=>'Реестр.pdf',
        'DocumentInfo'=>['InitialDocumentIds'=>[$basis($updId)]]],
    ['EntityId'=>$otherId,'EntityType'=>'Attachment','AttachmentType'=>'Nonformalized','FileName'=>'Реестр.pdf'],
]];
$related=static fn(array $source,string $inn='1234567894'): array=>diadoc_invoice_package_upd_register($invoice,$source,$inn,null);
check_invoice_connection($related($manifest)===[true,$registerId,false],
    'Mutual links to exactly one common UPD select the related register regardless of other matching filenames');
$ambiguous=$manifest;
$ambiguous['Entities'][0]['DocumentInfo']['SubordinateDocumentIds'][]=$basis($otherId);
$ambiguous['Entities'][3]['DocumentInfo']['InitialDocumentIds']=[$basis($updId)];
check_invoice_connection($related($ambiguous)===[true,null,true],'A single UPD with two potential registers is not assigned automatically');
$ambiguous['Entities'][3]['AttachmentType']='ProformaInvoice';
check_invoice_connection($related($ambiguous)===[true,null,true],'A single UPD with two payable invoices is not assigned automatically');
$oneWay=$manifest;
$oneWay['Entities'][2]['DocumentInfo']['InitialDocumentIds']=[];
check_invoice_connection($related($oneWay)===[true,null,false],'An unreciprocated link does not establish a register');
$otherMessage=$manifest;
$otherMessage['Entities'][0]['DocumentInfo']['SubordinateDocumentIds'][1]['MessageId']=str_repeat('f',32);
check_invoice_connection($related($otherMessage)===[true,null,false],'Only entities of the selected message can satisfy the UPD relationship');
$wrongTitle=$manifest;
$wrongTitle['Entities'][2]['DocumentInfo']['Title']='Реестр к счёту №94 от 10.12.2026';
check_invoice_connection($related($wrongTitle)===[true,null,false],'A different explicit reference blocks matching even with UPD links');
check_invoice_connection($related($manifest,'3333333330')===[true,null,false],'A different supplier INN blocks UPD linking');

$carriers=[];
foreach (range(70,21) as $id) $carriers[]=[['id'=>$id],null,'Барс',[]];
$carriers[]=[['id'=>71],null,'Якорь',[]];
$carriers[]=[['id'=>20],null,'Авангард',[]];
$carriers[]=[['id'=>19],null,'Грейс',[]];
[$pageOne,$nextBefore]=diadoc_invoice_catalog_carrier_page($carriers,PHP_INT_MAX);
[$pageTwo,$last]=diadoc_invoice_catalog_carrier_page($carriers,$nextBefore);
$id=static fn(array $item): int=>$item[0]['id'];
check_invoice_connection(array_map($id,$pageOne)===[20,...range(70,22)] && $nextBefore===22,
    'Carrier name is sorted globally with stable document order within a carrier');
check_invoice_connection(array_map($id,$pageTwo)===[21,19,71] && $last===null,
    'The next carrier page includes the remaining rows without gaps or duplicates');

$transportInvoice=<<<'TEXT'
Счет на оплату № 1658 от 30 ноября 2026 г.
Поставщик (Исполнитель): Общество с ограниченной ответственностью "Транспортный партнер", ИНН 7721774966
Покупатель (Заказчик): ООО "ДЛТК", ИНН 4025426990
Автотранспортные услуги согласно реестра № 251П за период
с 24 по 27 ноября 2026 года.
Всего к оплате: 13 800,00
TEXT;
$invoiceFacts=diadoc_transport_invoice_facts($transportInvoice);
check_invoice_connection($invoiceFacts===['registerNumber'=>'251П','from'=>'2026-11-24','to'=>'2026-11-27',
    'invoiceNumber'=>'1658','invoiceDate'=>'2026-11-30','seller'=>'ооотранспортныйпартнер','buyer'=>'ооодлтк',
    'sellerInn'=>'7721774966','totalMinor'=>1380000], 'Raw PDF verifies the printed reference, suffix, parties, period and exact total');
check_invoice_connection(diadoc_transport_invoice_facts($transportInvoice."\nРанее согласно реестра № 251")===null,
    'Multiple references require a manual breakdown');
foreach (['Реестр № 252П','В оплату включен Реестр № 252П','Услуги подтверждены реестром № 252П',
    'См. реестр перевозок № 252П'] as $extraReference) {
    check_invoice_connection(diadoc_transport_invoice_facts($transportInvoice."\n".$extraReference)===null,
        'A differently worded second register reference also requires a manual breakdown');
}
check_invoice_connection(diadoc_transport_invoice_period('Услуги согласно реестра № 253 за период с 30 ноября по 06 декабря 2026 года.')===
    ['registerNumber'=>'253','from'=>'2026-11-30','to'=>'2026-12-06'], 'A period may span different months');
$transportRows=[
    ['Заказчик',2=>'ООО «ДЛТК»'],
    ["Реестр перевозок №251 П ООО ''Транспортный партнер'' с 24.11.2026 по 27.11.2026"],
    ['№',3=>'Контейнер',20=>'Итоговая Сумма'],
    ['1',3=>'ABCD1234567',20=>'2400'],
    ['2',3=>'EFGH1234567',20=>'11400'],
    [20=>'13800'],
];
$sheet=static fn(array $rows): ?array=>diadoc_transport_sheet_facts([['name'=>'Лист_1','rows'=>$rows]]);
$transport=$sheet($transportRows);
check_invoice_connection($transport!==null && $transport['registerNumber']==='251П' && $transport['totalMinor']===1380000
    && $transport['rows']===2 && $transport['seller']===$invoiceFacts['seller'] && $transport['buyer']===$invoiceFacts['buyer'],
    'Spreadsheet header and sparse amount columns identify the same registry');
$wrongTotal=$transportRows;
$wrongTotal[4][20]='11400,01';
check_invoice_connection($sheet($wrongTotal)===null,'Sheet subtotal must match all lines to the kopeck');
$lateLine=[...$transportRows,['3',3=>'IJKL1234567',20=>'25']];
check_invoice_connection($sheet($lateLine)===null,'A stray charge beyond the total is not silently discarded');

$numberedRows=[
    ['Дата формирования реестра: 15.12.2026г'],
    ['Реестр','№ 55'],
    ['К счет-фактуре №ABC/26 на сумму: 1 800руб.'],
    ['Исполнитель: ООО «Перевозчик»'],
    ['Заказчик: ООО «Покупатель»'],
    ['Дата и время подачи контейнера',3=>'Номер контейнера',7=>'Ставка',
        9=>'Пробег, руб.',11=>'Простой, сверх нормы, руб',13=>'Перегруз, руб.',
        15=>'Экспедирование, руб.',16=>'Пломба, руб.',17=>'Доп. адреса, руб.',
        18=>'Итоговая стоимость перевозки, руб.'],
    ['07.12.2026 09:00:00',3=>'ABCD1234567',7=>'400',18=>'400'],
    ['08.12.2026 17:30:00',3=>'EFGH1234567',7=>'1200',11=>'200',18=>'1400'],
    [18=>'1800'],
    ['Должность',7=>'подпись'],
];
$numberedBook=static fn(array $rows): ?array=>diadoc_numbered_workbook_facts([['name'=>'Реестр № 1','rows'=>$rows]]);
$numbered=$numberedBook($numberedRows);
check_invoice_connection($numbered!==null && $numbered['registerNumber']==='55' && $numbered['invoiceNumber']==='ABC/26'
    && $numbered['invoiceDate']==='2026-12-15' && $numbered['totalMinor']===180000
    && $numbered['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-07'],['container'=>'EFGH1234567','date'=>'2026-12-08']]
    && array_column($numbered['services'],'amountMinor')===[40000,120000,20000],
    'A numbered workbook verifies its printed invoice, dated containers, rate, idle and total');
$missingDate=$numberedRows;
unset($missingDate[6][0]);
check_invoice_connection($numberedBook($missingDate)===null,'A missing date blocks a numbered workbook link');
$unbalanced=$numberedRows;
$unbalanced[7][11]='199,99';
check_invoice_connection($numberedBook($unbalanced)===null,'A numbered workbook must balance each trip');
check_invoice_connection($numberedBook([...$numberedRows,['Должность',7=>'20']])===null,
    'A signature block cannot hide an extra amount after the workbook total');

$datedRegister=[['name'=>'Реестр','rows'=>[
    ['№ п/п',2=>'Контейнер',3=>'Дата подачи'],
    ['1',2=>'ABCD1234567',3=>'02.12.2026'],
    ['2',2=>'EFGH1234567',3=>'03.12.2026'],
    ['3',2=>'IJKL1234567'],
]],['name'=>'Счёт','rows'=>[['Счёт от 10.12.2026']]]];
$trips=diadoc_invoice_trip_workbook($datedRegister);
check_invoice_connection($trips['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-02'],
    ['container'=>'EFGH1234567','date'=>'2026-12-03']] && !$trips['complete'] && $trips['missing']===1
    && $trips['dateField']==='дата подачи' && $trips['undated']===['IJKL1234567'],
    'Read pairs row by row and retain the container from a row with an unknown date');
$ambiguousDates=$datedRegister;
$ambiguousDates[0]['rows'][0][4]='Дата выгрузки';
check_invoice_connection(diadoc_invoice_trip_workbook($ambiguousDates)['pairs']===[],
    'Two different date columns need a defined interpretation');

$lastReading=['invoice_archive_version'=>'old','source_key'=>'invoice','reading'=>'{"state":"ready","source":"invoice","pairs":[]}'];
check_invoice_connection(diadoc_invoice_trip_display(['archive_version'=>'new'],'invoice',$lastReading)['state']==='pending',
    'A new archive invalidates the reading');
check_invoice_connection(diadoc_invoice_trip_display(['archive_version'=>'old'],'awaiting_register',$lastReading)['state']==='awaiting_register',
    'If the source register becomes unavailable, an old reading is not shown');

check_invoice_connection(diadoc_invoice_trip_text_lines('Автотранспортные услуги по заявке от 09.12.2026 по контейнеру ABCD1234567.',false,false)['pairs']===[],
    'An order date in the same service line must not become the trip date');
check_invoice_connection(diadoc_invoice_trip_text_lines('Дата доставки: 12.12.2026, контейнер ABCD1234567.',false,false)['pairs']===
    [['container'=>'ABCD1234567','date'=>'2026-12-12']],'Read an explicit transportation date from the same line');

$wrappedTransport=<<<'TEXT'
Счет на оплату № 1675 от 09 декабря 2026 г.
№ Товары (работы, услуги)                                  Цена           Сумма
1 Транспортные услуги по маршруту Электроугли — Чехов —   42 000,00       42 000,00
   Селятино, загрузка
   09.12.2026, контейнер VOLU4311140
Итого: 42 000,00
Всего к оплате: 42 000,00
TEXT;
$wrappedTrips=diadoc_invoice_trip_text_lines($wrappedTransport,false,false);
check_invoice_connection($wrappedTrips['pairs']===[['container'=>'VOLU4311140','date'=>'2026-12-09']] && $wrappedTrips['complete'],
    'A wrapped loading date belongs to the container in the same verified service position');
$contractDate=str_replace('загрузка','по заявке от',$wrappedTransport);
check_invoice_connection(diadoc_invoice_trip_text_lines($contractDate,false,false)['pairs']===[],
    'The same verified service total does not turn an order date into a loading date');

$registerWithTitle=[['name'=>'Реестр','rows'=>[['Контейнер'],['№ п/п','Дата подачи','Номер контейнера'],
    ['1','03.12.2026','ABCD1234567'],['2','','ABCD1234567']]]];
$repeated=diadoc_invoice_trip_workbook($registerWithTitle);
check_invoice_connection($repeated['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-03']]
    && $repeated['undated']===['ABCD1234567'] && $repeated['structuredRows'],
    'Read the full header below a title and retain a separate undated workbook row for a repeated container');
$displayXml=['name'=>'example.xml','bytes'=>'<Документ><Строка Текст="Контейнер ABCD1234567, дата доставки: 12.12.2026"/>'
    .'<Строка Текст="Заявка от 14.12.2026 по контейнеру EFGH1234567"/></Документ>'];
$xmlTrips=diadoc_invoice_trip_file($displayXml,false,PHP_INT_MAX);
check_invoice_connection($xmlTrips['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-12']]
    && in_array('EFGH1234567',$xmlTrips['undated'],true),'Read an explicit XML service date and keep the order container without a date');

$period=diadoc_package_invoice_register_reference("Перевозка по реестру с 09.12.2026 по\n10.12.2026");
check_invoice_connection($period===['from'=>'2026-12-09','to'=>'2026-12-10'],'Read a unique period wrapped over two lines');
check_invoice_connection(diadoc_package_invoice_register_reference('По реестру № 42 2026 г. и по реестру № 43 2026 г.')===null,
    'Two explicit register references require review');
foreach (['42-А','42/01','42ABC','42 АБ','42 ABC'] as $differentNumber) {
    check_invoice_connection(diadoc_package_invoice_register_reference('По реестру № '.$differentNumber.' 2026 г.')===null,
        'An unsupported register number is not truncated to a different number');
}
check_invoice_connection(diadoc_package_invoice_register_reference('По реестру № 0042П 2026 г.')===['number'=>'0042П','year'=>'2026'],
    'Preserve leading zeroes and an explicit suffix');
check_invoice_connection(diadoc_package_invoice_register_reference('По реестру с 09.12.2026 по 10.12.20260')===null,
    'A malformed period end must not be truncated to a valid date');
check_invoice_connection(diadoc_package_register_evaluate([],['bills'=>2,'registers'=>[['id'=>1]],'pending'=>false],PHP_INT_MAX)['reason']==='ambiguous_package',
    'A register shared by a multi-invoice message is never assigned by the package rule');
check_invoice_connection(diadoc_package_register_evaluate(['partner'=>'one'],['bills'=>1,'registers'=>[['partner'=>'two']],'pending'=>false],PHP_INT_MAX)['reason']==='package_sender_conflict',
    'A different sender in the package cannot be linked');
$registerBook=[['rows'=>[['Реестр №42 2026 г.'],['Дата','Контейнер','Ставка, руб'],['30.11.2026','ABCD1234567','1000'],['','ИТОГО','1000']]]];
check_invoice_connection(diadoc_package_workbook_register_facts($registerBook)===['number'=>'42','year'=>'2026','totalMinor'=>100000,'rows'=>1],
    'A registry number, period or year and reconciled monetary total come from the original');
$registerBook[0]['rows'][3][2]='1001';
check_invoice_connection(diadoc_package_workbook_register_facts($registerBook)===null,'The printed register total must equal the sum of its charges');
$charges=<<<'TEXT'
№ Товары (работы, услуги) Кол-во Ед. Цена Сумма
1 Автоперевозка ABCD1234567 1 шт 37 460,00 37 460,00
2 Простой ABCD1234567 1,5 шт 1 500,00 2 250,00
3 Платная дорога ABCD1234567 1 шт 700,00 700,00
Итого: 40 410,00
Всего к оплате: 40 410,00
TEXT;
$serviceRows=diadoc_carrier_invoice_services($charges);
check_invoice_connection(array_column($serviceRows,'fields')===[['Y','CW','CX'],['DL','DM'],[]]
    && array_column($serviceRows,'amountMinor')===[3746000,225000,70000],
    'Use the amount of the full additional service and keep other services for manual mapping');
check_invoice_connection(diadoc_carrier_invoice_services(str_replace('40 410,00','40 400,00',$charges))===[],
    'Do not suggest column mappings from a position table whose sum is inconsistent');
foreach (['Автоперевозка и простой','Транспортные услуги, включая платную дорогу','Простой ремонт кузова',
    'Автоперевозка и складское хранение','Транспортные услуги и погрузка','Транспортные услуги, включая экспедирование'] as $mixed) {
    check_invoice_connection(diadoc_carrier_service_mapping($mixed)['fields']===[],'A mixed amount or a different service requires review');
}
$register=['box_id'=>'box','message_id'=>'message','archive_version'=>'register-v1','archive_member'=>5];
$missingTrip=['container'=>'ABCD1234567','date'=>'2026-12-09','amountMinor'=>150000,'tripResult'=>['state'=>'not_found']];
check_invoice_connection(diadoc_invoice_carrier_trip_review_reason(['services'=>[$missingTrip]])==='trip_not_found',
    'A dated container absent from the new table has a specific trip review reason');
check_invoice_connection(diadoc_invoice_carrier_trip_review_reason(['services'=>[['date'=>null]+$missingTrip]])===null,
    'An undated service retains the general reason until the date can be checked');
$aggregate=['label'=>'Итого за рейс по реестру','fields'=>[],'registerTripTotalMinor'=>150000,
    'tripResult'=>['state'=>'found','row'=>7]]+$missingTrip;
$oldAggregate=['date'=>'2026-12-08','tripResult'=>['state'=>'old_period']]+$aggregate;
check_invoice_connection(diadoc_invoice_carrier_trip_review_reason(['source'=>'register','services'=>[$oldAggregate,$aggregate]])==='register_breakdown',
    'A registry with trip totals only asks for a monetary breakdown when its current trips are found');
check_invoice_connection(diadoc_invoice_carrier_trip_review_reason(['source'=>'register','services'=>[$aggregate,$missingTrip]])===null,
    'A separate missing trip prevents a registry breakdown label from masking the mixed review reasons');
check_invoice_connection(diadoc_invoice_carrier_trip_review_reason(['source'=>'invoice','services'=>[$aggregate]])===null,
    'Only an aggregate amount published in a register uses the registry breakdown reason');
check_invoice_connection(diadoc_invoice_carrier_trip_review_reason(['serviceReview'=>'revoked','services'=>[$missingTrip]])==='revoked',
    'The revoked reason takes precedence over all historical trip evidence');
$serviceReview=['invoice_archive_version'=>'invoice-v1','register_source'=>diadoc_invoice_service_register_source($register),
    'evidence'=>wjson(['lines'=>[['label'=>'Простой','amountMinor'=>150000,'fields'=>['DL','DM']]],
        'status'=>'recognized','note'=>'Проверен реестр','totalMinor'=>150000])];
$invoice=['archive_version'=>'invoice-v1','register_flags'=>0,'revoked'=>false];
$live=diadoc_invoice_service_display($invoice,[$register],[],$serviceReview);
check_invoice_connection($live['services'][0]['fields']===['DL','DM'] && $live['serviceReview']==='recognized',
    'Reviewed services are displayed for the same invoice and register versions');
check_invoice_connection(diadoc_invoice_service_display($invoice,[['archive_version'=>'register-v2']+$register],[],$serviceReview)===[],
    'A replaced register hides previous manual mappings');
check_invoice_connection(diadoc_invoice_service_display($invoice,[['archive_member'=>6]+$register],[],$serviceReview)===[],
    'Another register file in the same archive hides previous manual mappings');
$verifiedSource=['id'=>12,'register_scope'=>'verified_pdf']+$register;
$verifiedReview=['evidence'=>wjson(['registerDocumentId'=>$verifiedSource['id'],'status'=>'recognized','note'=>'Проверен PDF','totalMinor'=>150000,
    'lines'=>[['label'=>'Ставка за рейс','container'=>'ABCD1234567','date'=>'2026-12-10','amountMinor'=>150000,'fields'=>['Y','CW','CX']]]])]
    +$serviceReview;
$ocrReading=['state'=>'partial','pairs'=>[],'undated'=>['ABCD1234567'],'missing'=>1,'carrierRates'=>[['amountMinor'=>1]]];
$verifiedReading=diadoc_invoice_service_display($invoice,[$verifiedSource],$ocrReading,$verifiedReview);
check_invoice_connection($verifiedReading['state']==='ready' && $verifiedReading['source']==='register'
    && $verifiedReading['pairs']===[['container'=>'ABCD1234567','date'=>'2026-12-10']]
    && $verifiedReading['undated']===[] && !isset($verifiedReading['carrierRates']) && $verifiedReading['registerTotalChecked']
    && $verifiedReading['serviceInvoiceTotal']===150000,'The verified PDF uses the original manually checked rows even if OCR is partial');
check_invoice_connection(diadoc_invoice_service_display($invoice,[],$ocrReading,$verifiedReview)===$ocrReading,
    'An invalidated separate verified PDF cannot supply its previous amounts or dates');
$invoice['revoked']=true;
$history=diadoc_invoice_service_display($invoice,[$register],[],$serviceReview);
check_invoice_connection($history['services'][0]['fields']===[] && $history['serviceReview']==='revoked',
    'An accepted revocation retains service history without suggested fields');
$terminalHistory=diadoc_invoice_service_display($invoice,[],['services'=>[
    ['label'=>'Хранение','amountMinor'=>150000,'fields'=>['BF'],'fieldLabel'=>'Хранение'],
]],null);
check_invoice_connection($terminalHistory['services'][0]['label']==='Хранение'
    && $terminalHistory['services'][0]['fields']===[]
    && !isset($terminalHistory['services'][0]['fieldLabel'])
    && $terminalHistory['serviceReview']==='revoked',
    'An accepted terminal revocation hides both the suggested field and its label');
$terminalReading=['state'=>'recognized','services'=>[
    ['label'=>'Хранение','amountMinor'=>150000,'fields'=>['BF'],'fieldLabel'=>'Хранение'],
]];
check_invoice_connection(diadoc_invoice_catalog_terminal_service_summary(['revoked'=>false]+$invoice,$terminalReading)
    ===['serviceCount'=>1,'serviceMatchedCount'=>1,'serviceState'=>'recognized'],
    'An active terminal invoice includes mapped services in its list summary');
check_invoice_connection(diadoc_invoice_catalog_terminal_service_summary($invoice,$terminalReading)
    ===['serviceCount'=>1,'serviceMatchedCount'=>0,'serviceState'=>'recognized'],
    'A revoked terminal invoice keeps history in the list without advertising mappings');
$terminalReading['services'][]=['label'=>'Сбор','amountMinor'=>0,'fields'=>[]];
check_invoice_connection(diadoc_invoice_catalog_terminal_service_summary(['revoked'=>false]+$invoice,$terminalReading)['serviceMatchedCount']===2
    && diadoc_invoice_catalog_terminal_service_summary($invoice,$terminalReading)['serviceMatchedCount']===0,
    'Zero is recognised without a mapping, but revoked services are never counted as matching');
$oldLine=['label'=>'Транспортные услуги','amountMinor'=>4100000,'date'=>'2026-11-24','dateTo'=>null,
    'fields'=>['Y','CW','CX'],'container'=>null,'transportReference'=>'NEPU4510317','source'=>'invoice'];
$fromInvoice=['source'=>'invoice','serviceInvoiceTotal'=>4100000,'services'=>[$oldLine]];
check_invoice_connection(diadoc_invoice_original_covers_services($fromInvoice),'An old, individually priced transport reference is enough');
$fromInvoice['services'][0]['date']='2026-12-09';
check_invoice_connection(!diadoc_invoice_original_covers_services($fromInvoice),
    'A new service needs a real container when the printed code is only a waybill reference');
$fromInvoice['services'][0]['container']='NEPU4510317';
$fromInvoice['services'][0]['tripResult']=['state'=>'found','row'=>188];
$fromInvoice['services'][]=['label'=>'Сбор','amountMinor'=>0,'fields'=>[],'tripResult'=>['state'=>'found','row'=>188]];
$fromInvoice['services'][]=['label'=>'Доплата','amountMinor'=>4200,'fields'=>[],'tripResult'=>['state'=>'found','row'=>188]];
check_invoice_connection(diadoc_invoice_trip_matched_services($fromInvoice)
    ===['serviceCount'=>2,'tripCount'=>1,'rows'=>['services'=>[0,1]]],
    'The new-base column counts recognised lines, including zero, and distinct current flights');

$commerce=<<<'XML'
<КоммерческаяИнформация xmlns="urn:1C.ru:commerceml_2">
  <Документ><Номер>101</Номер><Дата>2026-12-10</Дата><ХозОперация>Счет на оплату</ХозОперация><Валюта>643</Валюта><Сумма>122.00</Сумма>
    <Контрагенты><Контрагент><Роль>Продавец</Роль><ИНН>222222222260</ИНН><Банк><ИНН>3333333330</ИНН></Банк></Контрагент></Контрагенты>
    <Налоги><Налог><УчтеноВСумме>true</УчтеноВСумме><Сумма>22.00</Сумма></Налог></Налоги>
    <Товары><Товар><Наименование>Перевозка контейнера TEST1234567</Наименование><Количество>1</Количество><ЦенаЗаЕдиницу>122.00</ЦенаЗаЕдиницу>
      <Сумма>122.00</Сумма></Товар></Товары>
  </Документ>
</КоммерческаяИнформация>
XML;
$commerceFacts=diadoc_original_invoice_xml($commerce);
$commerceLines=diadoc_invoice_trip_xml_services($commerce);
check_invoice_connection($commerceFacts['sellers']===['222222222260'] && str_contains($commerceFacts['heading'],'№ 101')
    && count($commerceLines)===1 && $commerceLines[0]['amountMinor']===12200
    && $commerceLines[0]['container']==='TEST1234567','The CommerceML original proves the seller, amount and container');
check_invoice_connection(diadoc_invoice_trip_xml_services(str_replace('>true<','>false<',$commerce))===[]
    && diadoc_invoice_presentation_xml(str_replace('Счет на оплату','Реализация товаров',$commerce))===null,
    'Unincluded tax and other CommerceML operations do not supply payable invoice positions');
check_invoice_connection(str_contains(diadoc_invoice_presentation_xml_html(diadoc_invoice_presentation_xml($commerce)),'122.00'),
    'A recognised CommerceML position appears in the standard XML preview');
check_invoice_connection(diadoc_package_invoice_register_reference("по реестру № ДЛ-1 от\n10.12.2026г.")===
    ['number'=>'ДЛ-1','date'=>'2026-12-10']
    && diadoc_package_invoice_register_reference('по реестру № 101 от 10.12.2026')===['number'=>'101','date'=>'2026-12-10']
    && diadoc_package_invoice_register_reference("по реестру за\nпериод с 09.12.2026г. по 10.12.2026г.")===
    ['from'=>'2026-12-09','to'=>'2026-12-10'],'An explicit register identity preserves both the number and the date or period');
check_invoice_connection(diadoc_invoice_register_attachment_name('Reestr_ot_10.12.2026.xlsx')
    && !diadoc_invoice_register_attachment_name('Reestr_other_10.12.2026.xlsx'),
    'Only the supported transliterated workbook filename is a register candidate');

echo "Diadoc bill titles, inclusive start, party scope, archive membership and carrier order passed.\n";
