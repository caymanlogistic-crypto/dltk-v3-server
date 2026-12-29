<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripEtrn.php';

function expect_draft(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$f=[
    'number'=>'QA-ETRN-1','container'=>'TEST0000123','waybillDate'=>'2026-12-13','orderNumber'=>'QA-ORDER-1','orderDate'=>'2026-12-13',
    'consignor'=>'Учебный отправитель','consignorInn'=>'7707083893','consignorKpp'=>'770701001','consignorEdo'=>'2BM-EXAMPLE-001',
    'carrier'=>'Учебный перевозчик','carrierInn'=>'7721581040','carrierKpp'=>'772101001','carrierEdo'=>'2BM-EXAMPLE-002',
    'consignee'=>'Учебный получатель','consigneeInn'=>'7707083893','consigneeKpp'=>'770701001','consigneeEdo'=>'2BM-EXAMPLE-003',
    'consignorPhone'=>'+79990000001','carrierPhone'=>'+79990000002','consigneePhone'=>'+79990000003','customerPhone'=>'+79990000004',
    'forwarder'=>'Нет','customer'=>'Учебный заказчик','customerInn'=>'7707083893','customerKpp'=>'770701001',
    'customerEdo'=>'2BM-EXAMPLE-004','customerContract'=>'ДЛ-107 от 15.11.2026',
    'origin'=>'Московская область, Электроугли','originZip'=>'142455','originRegion'=>'50',
    'originCity'=>'Электроугли','originStreet'=>'Носовихинское шоссе','originBuilding'=>'1',
    'destination'=>'Московская область, Ногинск','destinationZip'=>'142400','destinationRegion'=>'50',
    'destinationCity'=>'Ногинск','destinationStreet'=>'Учебная','destinationBuilding'=>'1',
    'driver'=>'Учебный Водитель Тестович','driverPhone'=>'+79990000005',
    'driverLicenseSeries'=>'АБ','driverLicenseNumber'=>'00000001','driverLicenseDate'=>'2020-01-01',
    'vehicle'=>'Т974ВК997','vehicleOwnership'=>'1','vehicleType'=>'Тягач','vehicleModel'=>'FAW','vehicleMaxWeight'=>'18.5','vehicleCapacity'=>'13.5',
    'trailer'=>'УА485777','trailerOwnership'=>'1','trailerType'=>'Полуприцеп','trailerModel'=>'Грюнвальд','trailerMaxWeight'=>'34.5','trailerCapacity'=>'23',
    'loadingPlan'=>'2026-12-13T10:00','loadingArrival'=>'2026-12-13T10:03','loadingDeparture'=>'2026-12-13T10:48','loadingPlaces'=>'1',
    'loadingTimezone'=>'+03:00','loaderMode'=>'1','loadingOwnerMode'=>'3','loadingOwnerReason'=>'Не установлен в учебном примере',
    'gross'=>'14530','net'=>'13500','cargoPlaces'=>'227','cargoName'=>'Учебный груз','cargoCondition'=>'Новое','package'=>'Контейнер',
    'mark'=>'Учебная маркировка','containerCode'=>'1W','directives'=>'Учебная проверка черновика','redirectPhone'=>'+79990000006',
    'weightMethod'=>'01','signer'=>'Учебный Пользователь Тестович','signerPosition'=>'Менеджер',
];
$schema=getenv('DLTK_ETRN_USER_XSD');
$driverInn='123456789047';
$licenseFields=['driverLicenseSeries','driverLicenseNumber','driverLicenseDate'];
$withInn=['driverInn'=>$driverInn]+$f;
$driverXml=new SimpleXMLElement(workspace_trip_etrn_diadoc_xml($withInn));
$driver=$driverXml->xpath('//Drivers/DriverInfo')[0];
expect_draft((string)$driver['Inn']===$driverInn && !isset($driver['LicenseNumber'])
    && !array_intersect($licenseFields,workspace_trip_etrn_diadoc_required($withInn)),'A valid individual INN identifies the driver without a licence');
$licenceXml=new SimpleXMLElement(workspace_trip_etrn_diadoc_xml($f));
$driver=$licenceXml->xpath('//Drivers/DriverInfo')[0];
expect_draft(!isset($driver['Inn']) && isset($driver['LicenseSeries'],$driver['LicenseNumber'],$driver['LicenseDate'])
    && !array_diff($licenseFields,workspace_trip_etrn_diadoc_required($f)),'An empty INN requires and uses the complete licence');
foreach (['123456789057','123456789048','000000000000','1234567ABC47','7707083893'] as $invalidInn) {
    try {
        workspace_trip_etrn_diadoc_xml(['driverInn'=>$invalidInn]+$f);
        throw new RuntimeException('Invalid driver INN reached the XML');
    } catch (ApiError $error) {
        expect_draft(($error->details['field']??null)==='driverInn' && str_contains($error->publicMessage,'данные ВУ'),
            'Invalid driver INN names the field and the alternative');
    }
}
$legacyXml=str_replace($driverInn,'123456789048',workspace_trip_etrn_diadoc_xml($withInn));
try {
    workspace_trip_etrn_diadoc_generate(static fn()=>throw new RuntimeException('An invalid legacy XML reached Diadoc'),
        '11111111-2222-4333-8444-555555555555',$legacyXml,true);
    throw new RuntimeException('Invalid legacy driver INN accepted');
} catch (ApiError $error) {
    expect_draft(($error->details['field']??null)==='driverInn','An unsent legacy draft must pass the driver INN check before Diadoc');
}
foreach (['Нет','Да'] as $forwarder) {
    $f['forwarder']=$forwarder;
    foreach (workspace_trip_etrn_diadoc_required($f) as $name) {
        expect_draft(($f[$name]??'')!=='','The fixture must cover '.$name);
    }
    $xml=workspace_trip_etrn_diadoc_xml($f);
    $document=new DOMDocument();
    expect_draft($document->loadXML($xml),'Valid XML');
    $xpath=new DOMXPath($document);
    expect_draft($xpath->evaluate('string(//ItemDescription/@CargoSpaceQuantity)')==='227','Cargo line count');
    expect_draft($xpath->evaluate('string(//LoadingInfo/@NumberOfPlaces)')==='1','Total count at loading');
    expect_draft($xpath->evaluate('string(//DriverInfo/@LicenseSeries)')==='АБ','A letter license series is passed without modification');
    expect_draft($xpath->evaluate('string(//Client/OrganizationDetails/@FnsParticipantId)')===
        ($forwarder==='Да' ? $f['customerEdo'] : ''),'The customer ID belongs to an active forwarding customer');
    expect_draft($xpath->evaluate('count(//Signers/Signer)')===1.0,'Unsigned title signer details');
    if ($schema) expect_draft($document->schemaValidate($schema),'Published UserDataXsd validates the result');
}

$rentedVehicles=array_replace($f,['vehicleOwnership'=>'3','trailerOwnership'=>'4']);
$ground=[
    'document'=>['DocumentName'=>'Учебный договор','DocumentNumber'=>'QA-RENT-1','DocumentDate'=>'15.06.2024'],
    'parties'=>[['Inn'=>'7701234567']],
];
$ownershipGrounds=[
    'vehicle'=>['carrierInn'=>$f['carrierInn'],'plate'=>$f['vehicle'],'ownership'=>'3','leasingGrounds'=>[$ground]],
    'trailer'=>['carrierInn'=>$f['carrierInn'],'plate'=>$f['trailer'],'ownership'=>'4','leasingGrounds'=>[$ground]],
];
$document=new DOMDocument();
expect_draft($document->loadXML(workspace_trip_etrn_diadoc_xml($rentedVehicles,$ownershipGrounds)),'Rental XML');
$xpath=new DOMXPath($document);
expect_draft($xpath->evaluate('string(//Vehicle/LeasingOrRentGrounds/LeasingOrRentGround/@DocumentNumber)')==='QA-RENT-1'
    && $xpath->evaluate('string(//Trailer/LeasingOrRentGrounds/LeasingOrRentGround/PartiesRequisites/PartiesRequisite/@Inn)')==='7701234567',
    'Rental and lease documents are attached to the matching equipment');
if ($schema) expect_draft($document->schemaValidate($schema),'Published UserDataXsd validates the rental documents');
try {
    workspace_trip_etrn_diadoc_xml(array_replace($rentedVehicles,['vehicle'=>'Т975ВК997']),$ownershipGrounds);
    throw new RuntimeException('Unexpected acceptance of a different tractor');
} catch (ApiError $error) {
    expect_draft($error->publicCode==='etrn_field' && ($error->details['field']??null)==='vehicleOwnership',
        'Changing the tractor invalidates the signed rental basis');
}
$differentCarrier=array_replace($rentedVehicles,['carrierInn'=>'7701234567']);
expect_draft($differentCarrier['carrierInn']!==$f['carrierInn'],'Distinct test carrier');
expect_draft(workspace_trip_etrn_matching_ownership_grounds($differentCarrier,$ownershipGrounds)===[],
    'A different carrier cannot reuse the rental basis for either unchanged plate');
try {
    workspace_trip_etrn_diadoc_xml($differentCarrier,$ownershipGrounds);
    throw new RuntimeException('Unexpected acceptance of a different carrier rental basis');
} catch (ApiError $error) {
    expect_draft($error->publicCode==='etrn_field' && ($error->details['field']??null)==='vehicleOwnership',
        'Changing the carrier invalidates the signed rental basis before generating XML');
}

$withoutPhones=array_replace($f,array_fill_keys(WORKSPACE_ETRN_PHONE_FIELDS,WORKSPACE_ETRN_PHONE_NOT_SPECIFIED),[
    'loaderMode'=>'2','loaderName'=>'Учебный исполнитель','loaderInn'=>'7707083893',
    'loadingOwnerMode'=>'2','loadingOwnerName'=>'Учебный владелец','loadingOwnerInn'=>'7721581040',
]);
$garCode='00000000-0000-4000-8000-000000000001';
$municipalSettlementAddress='142324, Московская обл, г Чехов, деревня Люторецкое, тер Промзона Люторецкое, влд 1а стр 1';
$municipalSettlementGar=[
    'FiasId'=>$garCode,'ZipCode'=>'142324','RegionCode'=>'50',
    'MunicipalDistrict'=>['Abbreviation'=>'м.о.','Name'=>'Чехов'],
    'Settlement'=>['Abbreviation'=>'д.','Name'=>'Люторецкое'],
    'PlanningStructure'=>['Abbreviation'=>'тер.','Name'=>'Промзона Люторецкое'],
    'Garhouse'=>['Abbreviation'=>'влд','Number'=>'1а','AddAbbreviation1'=>'стр','AddNumber1'=>'1'],
];
expect_draft(workspace_trip_etrn_gar_response_code($municipalSettlementAddress,$municipalSettlementGar)===$garCode,
    'A matching municipal district can explain a city label when GAR identifies the separate settlement');
foreach ([
    ['г Чехов','г Серпухов'],['г Чехов','Чехов'],['деревня Люторецкое, ',''],
    ['деревня Люторецкое','деревня Другая'],['тер Промзона Люторецкое','тер Складская'],
    ['влд 1а','д 1а'],['влд 1а','влд 2а'],['стр 1','стр 2'],['142324','142325'],['Московская обл','Московская обл, г Москва'],
] as [$from,$to]) {
    expect_draft(workspace_trip_etrn_gar_response_code(str_replace($from,$to,$municipalSettlementAddress),$municipalSettlementGar)==='',
        'The municipal alias does not accept a missing or conflicting address component: '.$from.' → '.$to);
}
expect_draft(workspace_trip_etrn_gar_response_code($municipalSettlementAddress,
    ['Settlement'=>[]]+$municipalSettlementGar)===''
    && workspace_trip_etrn_gar_response_code($municipalSettlementAddress,
        ['City'=>['Abbreviation'=>'г.','Name'=>'Другой город']]+$municipalSettlementGar)==='',
    'The municipal alias requires a separate settlement and does not stand in for an explicit GAR city');

$mixedAddress=array_replace($f,[
    'origin'=>'','destination'=>'','destinationAddressCode'=>$garCode,'destinationZip'=>'','destinationBuilding'=>'',
]);
$mixedDocument=new DOMDocument();
expect_draft($mixedDocument->loadXML(workspace_trip_etrn_diadoc_xml($mixedAddress)),'Mixed address XML');
$mixedXpath=new DOMXPath($mixedDocument);
expect_draft($mixedXpath->evaluate('string(//DeliveryAddres/AddressLogisticsWaybill/AddressCode)')===$garCode
    && $mixedXpath->evaluate('count(//ActualLoadingAddress/AddressLogisticsWaybill/RussianAddress)')===1.0
    && !in_array('destinationZip',workspace_trip_etrn_diadoc_required($mixedAddress),true)
    && in_array('originZip',workspace_trip_etrn_diadoc_required($mixedAddress),true),
    'Older inputs without address lines retain the GAR code and structured-address alternatives');
if ($schema) expect_draft($mixedDocument->schemaValidate($schema),'Published UserDataXsd allows mixed GAR and structured addresses');

$textAddress=$f;
$routeText=[
    'origin'=>'Московская область, д. Валищево, тер. промпарка «Валищево», д. 4 стр. 2',
    'destination'=>'г. Ногинск, склад «Учебный & Партнёры», д. 15',
];
foreach ($routeText as $side=>$address) {
    $textAddress[$side]=$address;
    foreach (WORKSPACE_ETRN_ADDRESS_PARTS as $part) $textAddress[$side.$part]='';
}
$textAddress['originZip']='ошибочный индекс из неполного разбора';
$textDocument=new DOMDocument();
expect_draft($textDocument->loadXML(workspace_trip_etrn_diadoc_xml($textAddress)),'Text address XML');
$textXpath=new DOMXPath($textDocument);
foreach (['origin'=>'ActualLoadingAddress','destination'=>'DeliveryAddres'] as $side=>$tag) {
    $addressNode='//'.$tag.'/AddressLogisticsWaybill/ForeignAddress';
    expect_draft($textXpath->evaluate('string('.$addressNode.'/@Country)')==='643'
        && $textXpath->evaluate('string('.$addressNode.'/@Address)')===$routeText[$side],
        'The whole '.$side.' address is encoded once, including quotes and ampersands');
    expect_draft(!in_array($side.'Zip',workspace_trip_etrn_diadoc_required($textAddress),true)
        && $textXpath->evaluate('count(//'.$tag.'/@Comment)')===0.0,'Text parts are neither sent nor required');
}
if ($schema) expect_draft($textDocument->schemaValidate($schema),'Published UserDataXsd allows Russian free-text addresses');
$fullAddresses=array_replace($f,$routeText,['originAddressCode'=>$garCode,'destinationAddressCode'=>$garCode]);
expect_draft(workspace_trip_etrn_address_modes($fullAddresses)===['origin'=>'code','destination'=>'code'],
    'Existing address evidence still enters readiness separately from the XML format');
$fullAddressDocument=new DOMDocument();
expect_draft($fullAddressDocument->loadXML(workspace_trip_etrn_diadoc_xml($fullAddresses)),'Full route XML');
$fullAddressXpath=new DOMXPath($fullAddressDocument);
foreach (['origin'=>'ActualLoadingAddress','destination'=>'DeliveryAddres'] as $side=>$tag) {
    $addressNode='//'.$tag.'/AddressLogisticsWaybill';
    expect_draft($fullAddressXpath->evaluate('count('.$addressNode.'/*)')===1.0
        && $fullAddressXpath->evaluate('string('.$addressNode.'/ForeignAddress/@Country)')==='643'
        && $fullAddressXpath->evaluate('string('.$addressNode.'/ForeignAddress/@Address)')===$routeText[$side]
        && $fullAddressXpath->evaluate('count(//'.$tag.'/@Comment)')===0.0,
        'A complete '.$side.' route is sent as one address line even with a GAR code and full structured address');
}
if ($schema) expect_draft($fullAddressDocument->schemaValidate($schema),'Published UserDataXsd allows text for both addresses');
$routeOnlyFields=array_fill_keys(array_keys(array_intersect_key($textAddress,array_flip([
    'origin','destination','originZip','originRegion','originCity','originStreet','originBuilding',
    'destinationZip','destinationRegion','destinationCity','destinationStreet','destinationBuilding',
]))),[]);
$routeReadiness=static fn(array $values): int=>workspace_trip_etrn_readiness(
    array_map(static fn(string $value): array=>['value'=>$value],array_intersect_key($values,$routeOnlyFields)),$values
);
expect_draft($routeReadiness($textAddress)===100,
    'Both full address lines cover their structured parts and count towards draft availability');
foreach (['','порожний','г. Тест, ул. Складская, д. 1 +79990000001',"г. Тест, д. 1\nг. Тест, д. 2"] as $invalidLine) {
    $invalidAddress=array_replace($textAddress,['destination'=>$invalidLine]);
    expect_draft(workspace_trip_etrn_address_mode($invalidAddress,'destination')==='structured'
        && $routeReadiness($invalidAddress)<100,
        'A blank address, transport note, contact or multiple lines do not count as one textual delivery address');
}

$phoneDocument=new DOMDocument();
expect_draft($phoneDocument->loadXML(workspace_trip_etrn_diadoc_xml($withoutPhones)),'Valid XML with phone defaults');
$phoneXpath=new DOMXPath($phoneDocument);
expect_draft($phoneXpath->evaluate('count(//Phone[text()="Не указан"])')===8.0
    && $phoneXpath->evaluate('string(//ReaddressDetails/Phones/Phone)')===WORKSPACE_ETRN_PHONE_NOT_SPECIFIED,
    'UserDataXml keeps the mandatory readdressing contact without a number');
if ($schema) expect_draft($phoneDocument->schemaValidate($schema),'Published UserDataXsd allows the phone defaults');

$box='00000000-0000-4000-8000-000000000001';
$draft='00000000-0000-4000-8000-000000000002';
$entity='00000000-0000-4000-8000-000000000003';
$stored=['phase'=>'linked','diadoc_box_id'=>$box,'diadoc_message_id'=>$draft,'diadoc_entity_id'=>$entity,
    'updated_at'=>'2026-12-13 12:00:00'];
expect_draft(workspace_trip_etrn_stage($stored)['label']==='Черновик · Т1',
    'A confirmed Diadoc draft retains its draft status after reopening');
$konturStored=['phase'=>'linked','document_id'=>$box,'title_id'=>$draft,'transportation_id'=>$box,
    'provider_snapshot'=>null,'document_input'=>wjson(['draftProvider'=>'kontur']),'updated_at'=>'2026-12-13 12:00:00',
    'mirror'=>['state'=>'new','titles'=>[],'updatedAt'=>'2026-12-13T12:00:00Z']];
expect_draft(workspace_trip_etrn_kontur_saved($konturStored)
    && workspace_trip_etrn_stage($konturStored)['label']==='Черновик · Т1',
    'An active draft retains its draft status with synced data');
$signedKontur=['mirror'=>['state'=>'on-the-way','titles'=>[],'updatedAt'=>'2026-12-13T12:05:00Z']]+$konturStored;
expect_draft(workspace_trip_etrn_stage($signedKontur)['label']==='Ждём получателя · Т3',
    'A signed Logistics draft follows the synced stage');
$fileId='ON_TRNACLGROT_0_'.$f['consignorEdo'].'_0_20261213_'.$draft;
$generated='<Файл ИдФайл="'.$fileId.'" ВерсФорм="5.01"><Документ КНД="1110339"><СодИнфГО><СвГО>'
    .'<РекИдентГО><ИдСв><СвЮЛУч ИННЮЛ="'.$f['consignorInn'].'"/></ИдСв></РекИдентГО></СвГО></СодИнфГО></Документ></Файл>';
$submission=workspace_trip_etrn_kontur_submission($generated,$f['consignorEdo'],$f['consignorInn'],$entity);
expect_draft($submission['filename']==='ON_TRNACLGROT_0_'.$f['consignorEdo'].'_0_20261213_'.$entity.'.xml'
    && str_contains($submission['xml'],$entity) && !str_contains($submission['xml'],$draft),
    'A Logistics upload uses the same operation ID in its XML and multipart filename');
try {
    workspace_trip_etrn_kontur_submission($generated,'2BM-OTHERBOX',$f['consignorInn'],$entity);
    throw new RuntimeException('An XML for a different sender was accepted');
} catch (ApiError $error) {
    expect_draft($error->publicCode==='etrn_kontur_title','Logistics XML must contain the exact sender FNS ID');
}
expect_draft(workspace_trip_etrn_kontur_parse_saved(['transportationId'=>$box,'draftId'=>$draft,'draftAction'=>'SavedDraft'])
    ===['transportation'=>$box,'draft'=>$draft],'Storage response must retain the exact Logistics IDs');
try {
    workspace_trip_etrn_kontur_parse_saved(['transportationId'=>$box,'draftId'=>$draft,'draftAction'=>'ApprovedForSignature']);
    throw new RuntimeException('A different Logistics action was accepted as storage');
} catch (IntegrationServiceError $error) {
    expect_draft($error->kind==='response','Never show successful storage for a different operation');
}
expect_draft(!workspace_trip_etrn_diadoc_is_linked(['diadoc_entity_id'=>null]+$stored)
    && !workspace_trip_etrn_diadoc_is_linked(['phase'=>'pending']+$stored)
    && !workspace_trip_etrn_diadoc_is_linked(['phase'=>'discarded']+$stored),
    'A partial, pending or rolled-back binding cannot be shown as a created Diadoc draft');
$organization=['Inn'=>$f['consignorInn'],'Boxes'=>[['BoxIdGuid'=>$box]]];
expect_draft(workspace_trip_etrn_diadoc_box([$organization],$f['consignorInn'])===$box,'Select the box of the exact company');
try {
    workspace_trip_etrn_diadoc_box([$organization,['Inn'=>$f['consignorInn'],'Boxes'=>[['BoxIdGuid'=>$draft]]]],$f['consignorInn']);
    throw new RuntimeException('An ambiguous issuer box was accepted');
} catch (ApiError $error) {
    expect_draft($error->publicCode==='etrn_box','Refuse ambiguous issuer box');
}

$observer=['inn'=>'7700000017','kpp'=>'770001001','participantId'=>'2ab-qaobserver','operatorCode'=>'2AB'];
$observerOrg=['Inn'=>$observer['inn'],'Kpp'=>$observer['kpp'],'FnsParticipantId'=>strtoupper($observer['participantId']),
    'IsActive'=>true,'IsTest'=>false,'Boxes'=>[['BoxIdGuid'=>$box]]];
$otherObserverOrg=['FnsParticipantId'=>'2AB-ANOTHER-OBSERVER','Boxes'=>[['BoxIdGuid'=>$draft]]]+$observerOrg;
$observerLookup=static fn(array $organizations,array $params): callable=>
    static function(string $path,array $query) use ($organizations,$params): array {
        expect_draft($path==='/GetOrganizationsByInnKpp' && $query===$params,'Use read-only lookup with exact tax details');
        return ['Organizations'=>$organizations];
    };
$tax=['inn'=>$observer['inn'],'kpp'=>$observer['kpp']];
$withObservers=workspace_trip_etrn_diadoc_observers($observerLookup([$otherObserverOrg,$observerOrg],$tax),$xml,[$observer,$observer]);
expect_draft($document->loadXML($withObservers),'Valid draft XML with observers');
$xpath=new DOMXPath($document);
expect_draft($xpath->evaluate('count(/*/OtherRecipientIds/OtherRecipientId)')===1.0
    && $xpath->evaluate('string(/*/OtherRecipientIds/OtherRecipientId)')===$observerOrg['FnsParticipantId'],
    'Pick the exact recipient among duplicate INN, KPP and operator; serialize the canonical FNS participant ID once');
if ($schema) expect_draft($document->schemaValidate($schema),'Published UserDataXsd validates the result with observers');
foreach ([
    [[$otherObserverOrg],$observer],
    [[$otherObserverOrg,$observerOrg],['operatorCode'=>'2BM']+$observer],
    [[['Kpp'=>'770009001']+$observerOrg,$otherObserverOrg],$observer],
    [[['Inn'=>'7700000099']+$observerOrg,$otherObserverOrg],$observer],
    [[['IsActive'=>false]+$observerOrg,$otherObserverOrg],$observer],
    [[['IsTest'=>true]+$observerOrg,$otherObserverOrg],$observer],
    [[['Boxes'=>[['BoxIdGuid'=>$box],['BoxIdGuid'=>$draft]]]+$observerOrg],$observer],
    [[['FnsParticipantId'=>'2AB-'.str_repeat('A',43)]+$observerOrg],array_diff_key($observer,['participantId'=>true])],
    [[$otherObserverOrg,$observerOrg],array_diff_key($observer,['participantId'=>true])],
    [[['Boxes'=>$observerOrg['Boxes']]+$otherObserverOrg,$observerOrg],array_diff_key($observer,['participantId'=>true])],
] as [$candidates,$details]) {
    try {
        workspace_trip_etrn_diadoc_observers($observerLookup($candidates,$tax),$xml,[$details]);
        throw new RuntimeException('An unverified observer box was accepted');
    } catch (ApiError $error) {
        expect_draft($error->publicCode==='etrn_observer','Refuse uncertain or conflicting observer identities');
    }
}
try {
    workspace_trip_etrn_diadoc_observers(
        static fn(): never=>throw new RuntimeException('An unavailable directory entry must not query Diadoc'),
        $xml,[['unavailable'=>true]]);
    throw new RuntimeException('An unavailable directory entry was silently dropped');
} catch (ApiError $error) {
    expect_draft($error->publicCode==='etrn_observer','Refuse to silently omit the observer from an unavailable entry');
}
$namedObserver=['label'=>'Учебный филиал']+$observer;
$observerError=static function(callable $lookup,array $details,int $status=422) use ($xml): string {
    try {
        workspace_trip_etrn_diadoc_observers($lookup,$xml,[$details]);
        throw new RuntimeException('An observer with unresolved details was accepted');
    } catch (ApiError $error) {
        expect_draft($error->publicCode==='etrn_observer' && $error->httpStatus===$status
            && str_contains($error->publicMessage,$details['label']),'Identify the observer and preserve the error type');
        return $error->publicMessage;
    }
};
foreach ([
    [[],['inn'=>''],'ИНН'],
    [[],['participantId'=>''],'не нашёл'],
    [[$otherObserverOrg],[],'ID ЭДО'],
    [[$observerOrg],['operatorCode'=>'2BM'],'оператора'],
    [[['IsActive'=>false]+$observerOrg,$otherObserverOrg],[],'неактивные'],
    [[['Boxes'=>[]]+$observerOrg],[],'не подтвердил ящик'],
    [[$observerOrg,$otherObserverOrg],['participantId'=>''],'несколько'],
] as [$candidates,$overrides,$expected]) {
    $diagnostic=$observerError($observerLookup($candidates,$tax),$overrides+$namedObserver);
    expect_draft(str_contains($diagnostic,$expected),'Distinguish observer lookup failures: '.$expected);
}
$differentBranch=['Kpp'=>'770009001']+$observerOrg;
$byParticipant=static fn(array $organization): callable=>
    static function(string $path,array $query) use ($tax,$organization,$observer): array {
        if ($path==='/GetOrganizationsByInnKpp' && $query===$tax) return ['Organizations'=>[]];
        expect_draft($path==='/GetOrganization' && $query===['fnsParticipantId'=>$observer['participantId']],
            'Only look up the saved ID after no tax match');
        return $organization;
    };
$diagnostic=$observerError($byParticipant($differentBranch),$namedObserver);
expect_draft(str_contains($diagnostic,'Проверьте КПП') && str_contains($diagnostic,$observer['kpp'])
    && str_contains($diagnostic,$differentBranch['Kpp']),'Show both branch codes without rerouting the title');
foreach ([['Inn'=>'7700000099'],['FnsParticipantId'=>'2AB-OTHER'],['IsActive'=>false],['IsActive'=>null],
    ['IsTest'=>true],['Kpp'=>'unexpected'],['Kpp'=>$observer['kpp']]] as $override) {
    $diagnostic=$observerError($byParticipant($override+$differentBranch),$namedObserver);
    expect_draft(str_contains($diagnostic,'не нашёл') && !str_contains($diagnostic,$differentBranch['Kpp']),
        'Withhold a branch correction for unconfirmed identities');
}
$diagnostic=$observerError(static fn()=>throw new IntegrationServiceError('upstream','private',500),$namedObserver,503);
expect_draft(str_contains($diagnostic,'Диадоке') && !str_contains($diagnostic,'private'),'Safe observer service failure');
foreach (['organization'=>'Контур.Логистике','sender'=>'отправителя в Диадоке','generate'=>'Диадок','save'=>'Контур.Логистика'] as $stage=>$text) {
    $error=workspace_trip_etrn_kontur_draft_error($stage,new IntegrationServiceError('credentials','private',400,'raw'));
    expect_draft(str_contains($error->publicMessage,$text) && !preg_match('/private|raw|Черновик сохранён|доступ/',$error->publicMessage),
        'Describe only the failed stage even when HTTP 400 has kind credentials');
}
$driverRejection=json_encode(['Message'=>'Location: /Файл/Документ/СодИнфГО/СвВодит/@ИННФЛ, Message: private validator payload'],
    JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
$providerError=new IntegrationServiceError('credentials','private',400,$driverRejection);
$draftError=workspace_trip_etrn_kontur_draft_error('generate',$providerError);
expect_draft($draftError->httpStatus===422 && ($draftError->details['field']??null)==='driverInn'
    && str_contains($draftError->publicMessage,WORKSPACE_ETRN_DRIVER_INN_INVALID) && !str_contains($draftError->publicMessage,'private'),
    'Diadoc rejection names the driver INN, preserves the focus target and withholds the vendor payload');
expect_draft(str_contains(workspace_trip_etrn_signing_problem($providerError,'generate'),WORKSPACE_ETRN_DRIVER_INN_INVALID),
    'The signing path reports the same reason');
$legacyObserver=['inn'=>$observer['inn'],'operator'=>''];
expect_draft(str_contains(workspace_trip_etrn_diadoc_observers(
    $observerLookup([$observerOrg],['inn'=>$observer['inn']]),$xml,[$legacyObserver]),$observerOrg['FnsParticipantId']),
    'An INN-only observer with a single box is still supported');

$attachment=['EntityType'=>'Attachment','EntityId'=>$entity,
    'DocumentInfo'=>['TypeNamedId'=>'LogisticsWaybill','Function'=>'reception','Version'=>'kl_trn_mt_05_01']];
$message=['MessageId'=>$draft,'FromBoxId'=>$box,'MessageType'=>'Draft','Entities'=>[$attachment]];
expect_draft(workspace_trip_etrn_diadoc_attachment($message,$box,$draft,$entity)===['message'=>$draft,'entity'=>$entity,'removed'=>false],
    'Verify the draft, its owner and the exact title');
expect_draft(workspace_trip_etrn_diadoc_attachment($message,$entity,$draft,$entity)===null,'Refuse draft of another box');
expect_draft(workspace_trip_etrn_diadoc_attachment(['MessageType'=>'Letter']+$message,$box)===null,'Refuse sent title');
expect_draft(workspace_trip_etrn_diadoc_attachment(['DraftIsTransformedToMessageIdList'=>[$entity]]+$message,$box)===null,
    'A replaced or sent draft is never treated as deletion');
expect_draft(workspace_trip_etrn_diadoc_attachment(['DraftIsRecycled'=>true]+$message,$box)['removed'],'Confirm recycling');
expect_draft(workspace_trip_etrn_diadoc_attachment(['Entities'=>[$attachment,['EntityType'=>2]]]+$message,$box)===null,'Refuse a signature entity');
$body=workspace_trip_etrn_diadoc_post_body($box,base64_encode($xml),$entity);
expect_draft($body['FromBoxId']===$box && $body['IsDraft']===true && !isset($body['ToBoxId']) && !isset($body['DelaySend']),
    'Creation has only the draft flag and the exact own box');
expect_draft(array_keys($body['DocumentAttachments'][0]['SignedContent'])===['Content'],'Signature is absent');
expect_draft($body['StrictDraftValidation']===true,'Keep full format validation for a complete draft');

$partial=$f;
foreach (['waybillDate','orderNumber','orderDate','gross','customerInn','loadingArrival','loadingDeparture','loadingTimezone',
    'driverLicenseSeries','driverLicenseNumber','driverLicenseDate','signer','signerPosition','consignorPhone'] as $name) {
    unset($partial[$name]);
}
$partialDocument=new DOMDocument();
expect_draft($partialDocument->loadXML(workspace_trip_etrn_diadoc_xml($partial)),'Generate XML for an incomplete draft');
$partialXPath=new DOMXPath($partialDocument);
expect_draft($partialXPath->evaluate('count(/*/@Date|/*/@OrderDate|//LoadingInfo/@ActualArrivalDateTime|
    //LoadingInfo/@StatedArrivalDateTime|//DriverInfo/@LicenseDate|//Signers|//PlannedMass/@GrossWeight|
    //Client/OrganizationDetails/@OrgType)')===0.0,
    'Do not manufacture dates, weights, time zones or signers for a draft');
expect_draft($partialXPath->evaluate('string(//ItemDescription/@Name)')===$f['cargoName']
    && $partialXPath->evaluate('string(//PlannedMass/@NetWeight)')===$partial['net'],'Keep the available cargo data');
$partialBody=workspace_trip_etrn_diadoc_post_body($box,base64_encode($partialDocument->saveXML()),$entity,true);
expect_draft($partialBody['StrictDraftValidation']===false && $partialBody['IsDraft']===true
    && !isset($partialBody['ToBoxId']) && !isset($partialBody['DelaySend'])
    && array_keys($partialBody['DocumentAttachments'][0]['SignedContent'])===['Content'],
    'Skip strict validation only for an unsigned draft in the sender box');
$manualSources=['loaderInn'=>'current-loader','loadingOwnerName'=>'current-owner'];
[$inactive, , , $pending]=workspace_trip_etrn_effective_fields(['loaderMode'=>'2','loadingOwnerMode'=>'2','origin'=>'Терминал'],
    $manualSources,[],['pairConfirmation'=>$manualSources],['loaderMode'=>'1','loadingOwnerMode'=>'3']);
expect_draft($pending===$manualSources && !workspace_trip_etrn_pair_active('loaderInn',$inactive)
    && !workspace_trip_etrn_pair_active('loadingOwnerName',$inactive),'Unselected loading parties keep the pending confirmation without blocking the draft');
[$active, , , $pending]=workspace_trip_etrn_effective_fields(['loaderMode'=>'1','loadingOwnerMode'=>'3','origin'=>'Терминал'],
    $manualSources,[],['pairConfirmation'=>$pending],['loaderMode'=>'2','loadingOwnerMode'=>'2']);
expect_draft(isset($pending['loaderInn'],$pending['loadingOwnerName']) && workspace_trip_etrn_pair_active('loaderInn',$active)
    && workspace_trip_etrn_pair_active('loadingOwnerName',$active),'Switching back requires the original confirmation again');

$ready=$f;
$ready['customerContract']='ДЛ-107 от 15.11.2026';
$contractXml=new DOMDocument();
foreach ([''=>'Отсутствуют','  '=>'Отсутствуют','Беречь от влаги'=>'Беречь от влаги'] as $entry=>$expected) {
    $data=new SimpleXMLElement(workspace_trip_etrn_diadoc_xml(array_replace($ready,['directives'=>$entry])));
    expect_draft((string)$data->xpath('//ConsignorDirectives')[0]['TransportationDirectives']===$expected,
        'Fill absent directions and preserve entered directions');
}
foreach (['',' УкНормПрвз=""'] as $legacyAttribute) {
    $legacyDirectives='<Файл><Документ><УказГО СвПломба="54"'.$legacyAttribute.'/></Документ></Файл>';
    $defaultDirectives='<Файл><Документ><УказГО СвПломба="54" УкНормПрвз="Отсутствуют"/></Документ></Файл>';
    $canonical=workspace_trip_etrn_kontur_business_xml($legacyDirectives,completeMissingDirectives:true);
    expect_draft($canonical===workspace_trip_etrn_kontur_business_xml($defaultDirectives),
        'A saved empty directions attribute can be completed during signing');
    expect_draft($canonical!==workspace_trip_etrn_kontur_business_xml(str_replace('СвПломба="54"','СвПломба="45"',$defaultDirectives))
        && $canonical!==workspace_trip_etrn_kontur_business_xml(str_replace('Отсутствуют','Беречь от влаги',$defaultDirectives)),
        'Preserve the checks for explicit directions and neighboring attributes');
}
expect_draft($contractXml->loadXML(workspace_trip_etrn_diadoc_xml($ready)),'Generate T1 with numbered contract');
$contract=new DOMXPath($contractXml);
expect_draft($contract->evaluate('string(//ForwardingContract/@DocumentNumber)')==='ДЛ-107'
    && $contract->evaluate('string(//ForwardingContract/@DocumentDate)')==='15.11.2026',
    'Transmit the contract number and date as separate attributes');
foreach (['','ДЛ-107','от 15.11.2026','ДЛ-107 от 31.11.2026'] as $invalidContract) {
    $incomplete=array_replace($ready,['forwarder'=>'Да','customerContract'=>$invalidContract]);
    expect_draft(workspace_trip_etrn_contract_issue($invalidContract)!==null,'Explain missing forwarding contract details');
    try {
        workspace_trip_etrn_diadoc_xml($incomplete);
        throw new RuntimeException('An incomplete forwarding contract reached XML creation');
    } catch (ApiError $error) {
        expect_draft($error->httpStatus===422 && ($error->details['field']??null)==='customerContract',
            'Reject incomplete forwarding contracts before calling Diadoc');
    }
}
$badOption=['id'=>'mirror-incomplete','label'=>'QA-107 от 15.11.2026','preferred'=>false,'complete'=>false,
    'issue'=>'В договоре заказчика из 1С нет номера и даты.'];
$contractForm=['canChooseContract'=>true,'contractChoices'=>[$badOption],'fields'=>(object)[]];
$typedContract=['forwarder'=>'Да','customerContract'=>$badOption['label']];
try {
    workspace_trip_etrn_contract_selection($contractForm,$typedContract,['id'=>$badOption['id']],[]);
    throw new RuntimeException('An incomplete contract from 1C was selected based on its description');
} catch (ApiError $error) {
    expect_draft($error->publicMessage===$badOption['issue'],'Reject a defective record with the specific 1C issue');
}
expect_draft(workspace_trip_etrn_contract_selection($contractForm,$typedContract,null,[],true)===null,
    'A manually entered complete contract remains usable when 1C has no complete candidates');
$facts=workspace_trip_etrn_kontur_loading_facts(['loadingPlan'=>'2026-12-22T13:00','loadingTimezone'=>'+03:00'],
    '<Файл><Документ><СвПогруз ФДатВрПриб="22.12.2026T10:07:25+00:00" НалКоорТочВрФПогр="1" '
    .'ФДатВрУбыт="22.12.2026T10:41:08+00:00" НалКоорТочВрФУбыт="1"/></Документ></Файл>');
expect_draft($facts['loadingArrival']==='2026-12-22T13:07:25' && $facts['loadingDeparture']==='2026-12-22T13:41:08',
    'Preserve the documented actual times and their precision when converting to the loading time zone');
expect_draft(!array_key_exists('loadingArrival',workspace_trip_etrn_kontur_loading_facts(['loadingPlan'=>'2026-12-22T13:00'],
    '<Файл><Документ><СвПогруз ЗаявПогр="22.12.2026T13:00:00+03:00"/></Документ></Файл>')),
    'Do not substitute the planning slot for an actual time');
$formal='<Файл><Документ КНД="1110339" ДатИнфГО="22.12.2026"><СвТрН><Груз Масс="8"/></СвТрН>'
    .'<Подписант СтатПодп="2"><СвДовер ИдентДовер="1185ce14-919d-4238-87cb-fbaf35f607a5" ДатаДовер="15.11.2026"/></Подписант>'
    .'</Документ></Файл>';
workspace_trip_etrn_kontur_check_signer_xml($formal,['fullId'=>['RegistrationNumber'=>'1185ce14-919d-4238-87cb-fbaf35f607a5']]);
expect_draft(workspace_trip_etrn_kontur_business_xml($formal)
    ===workspace_trip_etrn_kontur_business_xml(str_replace('22.12.2026','23.12.2026',$formal)),
    'An updated title-generation timestamp does not change the business content');
expect_draft(workspace_trip_etrn_kontur_business_xml($formal)
    !==workspace_trip_etrn_kontur_business_xml(str_replace('Масс="8"','Масс="9"',$formal)),
    'A change to the payload still invalidates the consent');
$oldContract='<Файл><Документ><ДогУслПер НаимДок="ДЛ-107 от 15.11.2026"/></Документ></Файл>';
$splitContract=str_replace('/>',' НомерДок="ДЛ-107" ДатаДок="15.11.2026"/>',$oldContract);
expect_draft(workspace_trip_etrn_kontur_business_xml($oldContract)===workspace_trip_etrn_kontur_business_xml($splitContract)
    && workspace_trip_etrn_kontur_business_xml($oldContract)
        !==workspace_trip_etrn_kontur_business_xml(str_replace('НомерДок="ДЛ-107"','НомерДок="ДЛ-108"',$splitContract)),
    'Only identical derived details may complete a legacy contract');
$draftMarkup='<Файл><Документ Масса="55"><СвПогруз/></Документ></Файл>';
$completeMarkup='<Файл><Документ Масса="55"><СвПогруз ЗаявПогр="22.12.2026T13:00:00+03:00" НалКоорТочВрЗаяв="1" '
    .'ФДатВрПриб="22.12.2026T10:07:25+00:00" НалКоорТочВрФПогр="1" '
    .'ФДатВрУбыт="22.12.2026T14:41:08+03:00" НалКоорТочВрФУбыт="1"/></Документ></Файл>';
$editedTimes=['loadingPlan'=>'2026-12-22T13:00','loadingArrival'=>'2026-12-22T13:07:25','loadingDeparture'=>'2026-12-22T14:41:08'];
workspace_trip_etrn_kontur_check_edited_times($completeMarkup,$editedTimes,'+03:00');
expect_draft(workspace_trip_etrn_kontur_business_xml($draftMarkup,$editedTimes)
    ===workspace_trip_etrn_kontur_business_xml($completeMarkup,$editedTimes),'Only entered dates are excluded from draft comparison.');
expect_draft(workspace_trip_etrn_kontur_business_xml($draftMarkup,$editedTimes)
    !==workspace_trip_etrn_kontur_business_xml(str_replace('Масса="55"','Масса="60"',$completeMarkup),$editedTimes),
    'Generated cargo edits remain detectable.');
try {
    workspace_trip_etrn_kontur_check_edited_times($completeMarkup,['loadingPlan'=>'2026-12-22T13:30'],'+03:00');
    throw new LogicException('A different generated submission time must fail.');
} catch (ApiError $error) {
    expect_draft($error->httpStatus===409 && $error->details['field']==='loadingPlan','The generated time must match what was confirmed.');
}


echo "Diadoc T1 XML checks passed.\n";
