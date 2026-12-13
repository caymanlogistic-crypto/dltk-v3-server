<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

function check_invoice_connection(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}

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

echo "Diadoc bill titles, inclusive start, party scope, archive membership and carrier order passed.\n";
