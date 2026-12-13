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

echo "Diadoc bill titles, inclusive start, party scope and archive membership passed.\n";
