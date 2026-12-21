<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceEzz.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCatalogs.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceGridPreferences.php';

function ezz_defaults_assert(bool $passed,string $message): void {
    if (!$passed) throw new RuntimeException($message);
}

ezz_defaults_assert(workspace_ezz_preview_allowed(true,false)
    && !workspace_ezz_preview_allowed(false,false)
    && !workspace_ezz_preview_allowed(true,true)
    && !workspace_ezz_preview_allowed(false,true),
    'Preview on an accessible trip requires EZZ access and an offline transport.');

$palette=array_column(workspace_palette(),'fill','name');
foreach (['saving'=>'Жёлтый','draft'=>'Жёлтый','sending'=>'Оранжевый','sent'=>'Синий',
    'accepted'=>'Зелёный','rejected'=>'Красный','archived'=>'Серый'] as $state=>$name) {
    ezz_defaults_assert(workspace_ezz_status_color($state,entries:[])===$palette[$name],'Use the system palette for '.$state);
}
ezz_defaults_assert(workspace_ezz_status_color(null)===null,'Readiness has no background fill.');
foreach (['cancelled','no_carrier','no_date','no_container','offline','no_access'] as $blockingStatus) {
    ezz_defaults_assert(workspace_ezz_status_color($blockingStatus,entries:[])===$palette['Красный'],
        'Use the system red for '.$blockingStatus);
}
foreach (['prepare','preview','preparing','sending_now'] as $serviceMessage) {
    ezz_defaults_assert(workspace_ezz_status_color($serviceMessage,entries:[])===null,
        'Keep the service message neutral: '.$serviceMessage);
}
$editedStatuses=['sent'=>['name'=>'Ожидает подписи','color'=>$palette['Фиолетовый']],
    'accepted'=>['name'=>'Подписана','color'=>null],'archived'=>['name'=>'Архив','color'=>$palette['Бирюзовый']]];
ezz_defaults_assert(workspace_ezz_status_label('sent',$editedStatuses)==='Ожидает подписи'
    && workspace_ezz_status_color('sent',entries:$editedStatuses)===$palette['Фиолетовый']
    && workspace_ezz_status_color('archived',['status'=>'sent'],$editedStatuses)===$palette['Фиолетовый']
    && workspace_ezz_status_label('accepted',$editedStatuses)==='Подписана'
    && workspace_ezz_status_color('accepted',entries:$editedStatuses)===null
    && workspace_ezz_status_color('archived',['status'=>'accepted'],$editedStatuses)===null
    && workspace_ezz_status_color('archived',[],$editedStatuses)===$palette['Бирюзовый'],
    'Edited display values follow the status code in both live and archived views.');
foreach (['accepted','rejected','sent','draft','annulled','needs_review','observed','signature_error',
    'accepted_partial','revocation_pending'] as $state) {
    ezz_defaults_assert(
        workspace_ezz_status_color('archived',['status'=>$state,'externalSync'=>true],[])===
        workspace_ezz_status_color($state,entries:[]),
        'Use the same color for archived and current '.$state.' documents.');
}
ezz_defaults_assert(array_column(workspace_ezz_main_columns([['letter'=>'U'],['letter'=>'U2'],['letter'=>'V']]),'letter')
    ===['U','U2','EZS','V'],'Main view places EZZ directly after U2.');
$mainColumns=['U','U2','EZS','V'];
$legacyLayout=['order'=>['V','U2','U'],'pinned'=>['U2']];
$newLayout=workspace_prune_preference_columns($legacyLayout,$mainColumns,'vyvoz',true);
ezz_defaults_assert($newLayout===['order'=>['V','U2','EZS','U'],'pinned'=>['U2','EZS']]
    && workspace_prune_preference_columns($legacyLayout,$mainColumns,'vyvoz')===$legacyLayout
    && workspace_prune_preference_columns(['pinned'=>['U2'],'_ezzPinConfigured'=>true],$mainColumns,'vyvoz',true)['pinned']===['U2'],
    'Only Main inherits the new column placement; an explicit unpin stays saved.');
ezz_defaults_assert(workspace_ezz_archive_status(['status'=>'accepted'])==='accepted'
    && workspace_ezz_archive_status(['status'=>'rejected'])==='rejected'
    && workspace_ezz_archive_status(['status'=>'sent'])==='sent'
    && workspace_ezz_archive_status(['status'=>'draft'])==='archived'
    && workspace_ezz_archive_status([])==='archived',
    'Historical statuses reuse confirmed sent and terminal states. Older evidence retains the archive label.');

ezz_defaults_assert(workspace_trip_calculated_net('40','27 000','')===['kg'=>'23300','tare'=>3700]
    && workspace_trip_calculated_net('20','27 000,25','— / 25 000')===['kg'=>'24650.25','tare'=>2350],
    'Calculate the cargo net using the loaded container weight and the approved tare.');
ezz_defaults_assert(workspace_trip_gross_when_missing('20 000','24 000')==='24000'
    && workspace_trip_gross_when_missing('','29 600,25')==='29600.25'
    && workspace_trip_gross_when_missing('20 000 / 21 000','24 000')===''
    && workspace_trip_gross_when_missing('20 000 / неверно','24 000')==='',
    'Use J only if the actual cargo gross in AI is empty.');
ezz_defaults_assert(workspace_trip_actual_net('20 000 / —')==='20000'
    && workspace_trip_actual_gross('20 000 / —')===''
    && workspace_trip_gross_when_missing('20 000 / —','24 000')==='24000'
    && workspace_trip_actual_gross('неизвестно / 20 000')==='20000',
    'Preserve an independently valid actual weight in legacy pairs with an empty or malformed counterpart.');
foreach ([['40','27 000','20 000'],['20','27 000','20 000 / 21 000'],['45','27 000',''],
    ['40','',''],['40','3 700',''],['20','неизвестно',''],['40','50 001','']] as [$type,$gross,$actual]) {
    ezz_defaults_assert(workspace_trip_calculated_net($type,$gross,$actual)===null,
        'Do not replace actual net or calculate from unsupported or invalid source weights.');
}

$carrierInn='1234567890';
$otherInn='1234567891';
$carrierName='Общество с ограниченной ответственностью «Учебный перевозчик»';
$company=['inn'=>$carrierInn,'status'=>'ACTIVE','fullName'=>$carrierName];
ezz_defaults_assert(workspace_ezz_dadata_exact_name([$company],$carrierInn)===$carrierName
    && workspace_ezz_dadata_exact_name([$company],$otherInn)===''
    && workspace_ezz_dadata_exact_name([$company,$company],$carrierInn)===''
    && workspace_ezz_dadata_exact_name([array_replace($company,['status'=>'LIQUIDATED'])],$carrierInn)==='',
    'Only an unambiguous active result with the exact INN may fill the carrier directory.');
$found=['legalName'=>$carrierName,'legalNameDadata'=>['inn'=>$carrierInn,'value'=>$carrierName]];
ezz_defaults_assert(workspace_carrier_values(['B'=>$carrierInn],fleet:$found)['G']===$carrierName
    && workspace_carrier_values(['B'=>$otherInn],fleet:$found)['G']===''
    && workspace_carrier_values(['B'=>$otherInn],fleet:array_replace($found,['legalName'=>'Задано вручную']))['G']==='Задано вручную',
    'Invalidate the previously looked-up directory name after an INN change and preserve manually recorded names.');

$readyDraft=[
    'creator'=>'Отправитель','shipperName'=>'Отправитель','shipperInn'=>'1234567890',
    'shipperBox'=>'12345678-1234-1234-1234-123456789abc','shipperPhone'=>'+7 900 000 00 01',
    'carrierName'=>'Перевозчик','carrierInn'=>'2345678901',
    'carrierBox'=>'23456789-1234-1234-1234-123456789abc','carrierPhone'=>'Не указан',
    'number'=>'TEST_00001','date'=>'2026-12-16',
    'contractName'=>'Договор перевозки','contractNumber'=>'У-1','contractDate'=>'2026-01-12',
    'supplyAddress'=>'Погрузка','supplyTime'=>'2026-12-16T10:00',
    'points'=>[['address'=>'Погрузка','owner'=>'Площадка','ownerInn'=>'3456789012'],
        ['address'=>'Выгрузка','owner'=>'Прежнее значение','ownerInn'=>'4567890123']],
    'cargoName'=>'Комплектующие','cargoCondition'=>'Новое','cargoPackaging'=>'CN',
    'cargoPlaces'=>'1','cargoGross'=>'10','cargoVolume'=>'1','cargoLength'=>'1',
    'cargoWidth'=>'1','cargoHeight'=>'1','weighing'=>'01','distribution'=>'NotPossible',
    'divisibility'=>'Indivisible','vehicleType'=>'Тягач','vehicleWeight'=>'20','vehicleVolume'=>'67.7',
    'sanitary'=>'Отсутствуют','food'=>'Отсутствуют',
];
$groupedDraft=$readyDraft;
$groupedDraft['cargoGross']="24 000,250";
$groupedDraft['cargoNet']="20\u{00A0}000";
$groupedDraft['cargoPlaces']="1\u{202F}000";
$cleaned=workspace_ezz_clean_fields($groupedDraft,2);
ezz_defaults_assert($cleaned['cargoGross']==='24000.250' && $cleaned['cargoNet']==='20000' && $cleaned['cargoPlaces']==='1000'
    && !array_intersect_key(workspace_ezz_validate($cleaned),array_flip(['cargoGross','cargoNet','cargoPlaces'])),
    'Accept digit grouping from Vitrine manual entry and clipboard.');
$groupedDraft['cargoGross']='24 00';
ezz_defaults_assert(isset(workspace_ezz_validate(workspace_ezz_clean_fields($groupedDraft,2))['cargoGross']),
    'Reject malformed digit grouping instead of silently changing the weight.');
ezz_defaults_assert(workspace_ezz_source_text("Продукция\r\n\t комплектующие\nдля машин")==='Продукция комплектующие для машин'
    && workspace_ezz_source_text("Город\nул. Центральная, д. 1")==='Город ул. Центральная, д. 1',
    'Multiline descriptions and single known addresses retain their text as one line.');
$multiline=$readyDraft;
$multiline['cargoName']="Груз\nв упаковке";
$multiline['supplyAddress']="Город\nПлощадка";
$multiline['points'][1]['address']="Город\r\nУлица\tд. 1";
$cleaned=workspace_ezz_clean_fields($multiline,2);
ezz_defaults_assert($cleaned['cargoName']==='Груз в упаковке' && $cleaned['supplyAddress']==='Город Площадка'
    && $cleaned['points'][1]['address']==='Город Улица д. 1' && workspace_ezz_readiness($cleaned)===100,
    'Free-form route and cargo fields are normalized before validation.');
ezz_defaults_assert(workspace_ezz_readiness($readyDraft)===100,
    'A valid draft with no optional values is fully ready.');
ezz_defaults_assert(workspace_ezz_readiness(array_replace($readyDraft,['cargoNet'=>'11']))===99,
    'An invalid optional value prevents full readiness when supplied.');
ezz_defaults_assert(workspace_ezz_readiness(array_replace($readyDraft,['carrierPhone'=>'неверно']))===97,
    'An invalid required value does not count towards readiness.');
ezz_defaults_assert(!isset(workspace_ezz_validate(array_replace($readyDraft,['carrierPhone'=>'+7 900 000 00 02']))['carrierPhone'])
    && isset(workspace_ezz_validate(array_replace($readyDraft,['shipperPhone'=>'Не указан']))['shipperPhone']),
    'Saved carrier numbers remain valid; the explicit unspecified value applies only to the carrier.');
$titleXml=new DOMDocument();
$titleXml->loadXML(workspace_ezz_diadoc_xml(workspace_ezz_clean_fields($readyDraft,2)));
$titleXPath=new DOMXPath($titleXml);
ezz_defaults_assert($titleXPath->evaluate('string(//Carrier/OrganizationReference/Phones/Phone)')==='Не указан',
    'The carrier phone is represented by the agreed value in the locally generated title.');
ezz_defaults_assert($titleXPath->evaluate('string(//TransportContract/@DocumentName)')==='Договор перевозки',
    'An Application title has the contract name, number and date.');
ezz_defaults_assert($titleXPath->evaluate('string(//AddressPoint[@OperationAtPoint="Loading"]/OwnerOrganization/@Inn)')==='3456789012'
    && $titleXPath->evaluate('count(//AddressPoint[@OperationAtPoint="Unloading"]/OwnerOrganization)')===0.0,
    'The venue owner is emitted only for loading.');
$carrierReady=workspace_ezz_clean_fields($readyDraft+['recipientParticipant'=>'2BE-TEST-CARRIER'],2);
$carrierAddress=['ZipCode'=>'123456','Region'=>'77','Street'=>'Учебная','Building'=>'9','Block'=>'2',
    'Apartment'=>'Помещение 16-Н,офис 316','OtherInformation'=>'Вход со двора'];
$carrierOrganization=['OrganizationType'=>'Juridical','Inn'=>$carrierReady['carrierInn'],'Kpp'=>'123456789',
    'Ogrn'=>'1234567890123','FullName'=>'Перевозчик из Диадока','FnsParticipantId'=>$carrierReady['recipientParticipant'],
    'Address'=>['RussianAddress'=>$carrierAddress,'AddressCode'=>'test-address-code']];
$carrierTitle=new DOMDocument();
$carrierTitle->loadXML(workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$carrierOrganization));
$carrierXml=new DOMXPath($carrierTitle);
ezz_defaults_assert($carrierXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@Apartment)')==='пом. 16-Н, оф. 316'
    && $carrierXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@Street)')===$carrierAddress['Street']
    && $carrierXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@OtherInfo)')===$carrierAddress['OtherInformation']
    && $carrierXml->evaluate('string(//Carrier/OrganizationDetails/@Inn)')===$carrierReady['carrierInn']
    && $carrierXml->evaluate('string(//Carrier/OrganizationDetails/@FnsParticipantId)')===$carrierReady['recipientParticipant']
    && $carrierXml->evaluate('string(//Shipper/OrganizationReference/@BoxId)')===$carrierReady['shipperBox']
    && $carrierOrganization['Address']['RussianAddress']['Apartment']==='Помещение 16-Н,офис 316',
    'Only the carrier apartment text in the title is shortened, without changing its identifiers or source address.');
$baseline=workspace_ezz_diadoc_xml($carrierReady);
foreach (['пом. 16-Н, оф. 316','Помещение 123456789-Н,офис 316','Помещение 16-Н,офис 316, этаж 2'] as $apartment) {
    $other=$carrierOrganization;
    $other['Address']['RussianAddress']['Apartment']=$apartment;
    ezz_defaults_assert(workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$other)===$baseline,
        'Keep the original box reference when the address fits already or cannot be shortened without losing information.');
}
$mismatch=array_replace($carrierOrganization,['FnsParticipantId'=>'2BE-OTHER-CARRIER']);
ezz_defaults_assert(workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$mismatch)===$baseline,
    'Never switch to explicit details when the EDI participant differs.');
$gar=$carrierOrganization;
$gar['Address']['GarAddress']='provided-by-diadoc';
ezz_defaults_assert(workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$gar)===$baseline,
    'Leave the authoritative GAR address and ordinary box reference alone.');
$verifiedOrganization=$carrierOrganization;
$verifiedOrganization['Address']['RussianAddress']['Apartment']='8';
$legalIdentity=workspace_ezz_carrier_address_identity($carrierReady,$verifiedOrganization);
$companyDadata=['data'=>['inn'=>$legalIdentity['inn'],'kpp'=>$legalIdentity['kpp'],'type'=>'LEGAL','state'=>['status'=>'ACTIVE'],
    'address'=>['data'=>['country_iso_code'=>'RU','fias_level'=>'8','postal_code'=>'123457',
        'region_kladr_id'=>'7700000000000','city_with_type'=>'г Москва','street_with_type'=>'ул Новая',
        'house'=>'45','block_type'=>'стр','block'=>'2','flat_type'=>'оф','flat'=>'12']]]];
$companyAddress=workspace_ezz_dadata_carrier_address_fields(workspace_ezz_dadata_carrier_party([$companyDadata],$legalIdentity));
$companyTitle=new DOMDocument();
$companyTitle->loadXML(workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$verifiedOrganization,
    carrierAddress:$companyAddress,usesCarrierAddress:$usesCarrierAddress));
$companyXml=new DOMXPath($companyTitle);
ezz_defaults_assert($usesCarrierAddress && $companyXml->evaluate('string(//Carrier/OrganizationDetails/@OrgType)')==='2'
    && $companyXml->evaluate('string(//Carrier/OrganizationDetails/@Kpp)')===$legalIdentity['kpp']
    && $companyXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@ZipCode)')==='123457'
    && $companyXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@Block)')==='стр 2'
    && $companyXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@Apartment)')==='оф 12',
    'Use the complete address returned by DaData for the exact legal entity and subdivision.');
$wrongBranch=$companyDadata;
$wrongBranch['data']['kpp']='123456780';
$wrongRecipient=array_replace($verifiedOrganization,['FnsParticipantId'=>'2BE-OTHER-CARRIER']);
ezz_defaults_assert(workspace_ezz_dadata_carrier_party([$wrongBranch],$legalIdentity)===[]
    && workspace_ezz_dadata_carrier_party([$companyDadata,$companyDadata],$legalIdentity)===[]
    && workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$wrongRecipient,carrierAddress:$companyAddress)===$baseline,
    'An ambiguous address, a different branch or a different EDI participant cannot replace the address.');
$withoutApartment=$companyAddress;
unset($withoutApartment['Apartment']);
$legacyTitle=workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$carrierOrganization,
    carrierAddress:$withoutApartment,usesCarrierAddress:$usesCarrierAddress);
ezz_defaults_assert(!$usesCarrierAddress && $legacyTitle===workspace_ezz_diadoc_xml($carrierReady,carrierOrganization:$carrierOrganization),
    'Preserve the accepted legacy room-and-office correction when DaData lacks the premises.');
$entrepreneurData=array_replace($carrierReady,['carrierInn'=>'123456789012']);
$entrepreneurOrganization=array_replace($verifiedOrganization,['OrganizationType'=>'Individual','Inn'=>$entrepreneurData['carrierInn'],
    'Kpp'=>'','Ogrn'=>'123456789012345','FullName'=>'ИП Учебный']);
$entrepreneurIdentity=workspace_ezz_carrier_address_identity($entrepreneurData,$entrepreneurOrganization);
$entrepreneurDadata=$companyDadata;
$entrepreneurDadata['data']=array_replace($entrepreneurDadata['data'],['type'=>'INDIVIDUAL','inn'=>$entrepreneurIdentity['inn'],'kpp'=>null]);
$entrepreneurAddress=workspace_ezz_dadata_carrier_address_fields(workspace_ezz_dadata_carrier_party([$entrepreneurDadata],$entrepreneurIdentity));
$entrepreneurTitle=new DOMDocument();
$entrepreneurTitle->loadXML(workspace_ezz_diadoc_xml($entrepreneurData,carrierOrganization:$entrepreneurOrganization,
    carrierAddress:$entrepreneurAddress));
$entrepreneurXml=new DOMXPath($entrepreneurTitle);
ezz_defaults_assert($entrepreneurXml->evaluate('string(//Carrier/OrganizationDetails/@OrgType)')==='1'
    && $entrepreneurXml->evaluate('count(//Carrier/OrganizationDetails/@Kpp)')===0.0
    && $entrepreneurXml->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@Building)')==='45',
    'A full entrepreneur address is written in the individual format without a KPP.');
$cityOnly=$entrepreneurDadata;
$cityOnly['data']['address']['data']['fias_level']='4';
unset($cityOnly['data']['address']['data']['house'],$cityOnly['data']['address']['data']['street_with_type']);
ezz_defaults_assert(workspace_ezz_dadata_carrier_address_fields(workspace_ezz_dadata_carrier_party([$cityOnly],$entrepreneurIdentity))===[]
    && str_contains(workspace_ezz_diadoc_xml($entrepreneurData,carrierOrganization:$entrepreneurOrganization),
        '<Carrier><OrganizationReference'),
    'A six-digit city index alone must never replace an entrepreneur address.');
$holding=$companyDadata['data']['address']['data'];
$holding['house_type']='влд';
ezz_defaults_assert(workspace_ezz_dadata_carrier_address_fields($holding)['Building']==='влд 45',
    'Retain the distinction between an ordinary house and a holding.');
$plot=array_replace($holding,['fias_level'=>'75','house'=>null,'block'=>null,'flat'=>null,'stead'=>'17/2']);
ezz_defaults_assert(workspace_ezz_dadata_carrier_address_fields($plot)['Building']==='з/у 17/2',
    'Retain an explicitly registered land plot and its number.');
$onecAddressValue=['countryCode'=>'643','addressType'=>'Муниципальный','ZIPcode'=>'143903',
    'area'=>'Московская','areaType'=>'обл.','city'=>'Балашиха','cityType'=>'г.','locality'=>'Балашиха','localityType'=>'г.',
    'street'=>'Тестовая','streetType'=>'ул.','houseType'=>'Дом','houseNumber'=>'90',
    'buildings'=>[['type'=>'стр.','number'=>'1']],'apartments'=>[['type'=>'Квартира','number'=>'5']]];
$onecContact=['Тип'=>'Адрес','Вид_Key'=>INTEGRATION_ONEC_COUNTERPARTY_LEGAL_ADDRESS,
    'Значение'=>json_encode($onecAddressValue,JSON_THROW_ON_ERROR),'ЗначенияПолей'=><<<'XML'
    <КонтактнаяИнформация xmlns="http://www.v8.1c.ru/ssl/contactinfo" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
       <Состав xsi:type="Адрес"><Состав xsi:type="АдресРФ">
          <СубъектРФ>Московская обл.</СубъектРФ><Город>Балашиха г</Город>
          <ДопАдрЭл ТипАдрЭл="10100000" Значение="143903"/>
       </Состав></Состав>
    </КонтактнаяИнформация>
    XML];
$otherContact=array_replace($onecContact,['Вид_Key'=>'53f3fed7-8472-11e4-9ef0-3085a93ddca2']);
$onecParty=['ИНН'=>$entrepreneurIdentity['inn'],'КонтактнаяИнформация'=>[$otherContact,$onecContact]];
$region=['code'=>'50','name'=>'Московская обл','settlement'=>'Балашиха'];
$onecAddress=workspace_ezz_onec_carrier_address_fields([$onecParty],$entrepreneurIdentity,$region);
$onecTitle=new DOMDocument();
$onecTitle->loadXML(workspace_ezz_diadoc_xml($entrepreneurData,carrierOrganization:$entrepreneurOrganization,
    carrierAddress:$onecAddress,usesCarrierAddress:$usesCarrierAddress));
$onecXPath=new DOMXPath($onecTitle);
ezz_defaults_assert($usesCarrierAddress && $onecAddress['ZipCode']==='143903' && $onecAddress['Region']==='50'
    && $onecAddress['City']==='г. Балашиха' && !isset($onecAddress['Locality']) && $onecAddress['Building']==='90'
    && $onecAddress['Block']==='стр. 1' && $onecAddress['Apartment']==='5'
    && $onecXPath->evaluate('string(//Carrier/OrganizationDetails/Address/RussianAddress/@ZipCode)')==='143903',
    'Use the exact legal 1C address with building, index and matching DaData locality, even when DaData ends at city level.');
$blockedOnecParty=$onecParty+['dv_Заблокирован'=>true];
$activeOnecRecord=['ref_key'=>'00000000-0000-4000-8000-000000000001',
    'payload'=>json_encode($onecParty,JSON_THROW_ON_ERROR)];
$blockedOnecRecord=['ref_key'=>'00000000-0000-4000-8000-000000000002',
    'payload'=>json_encode($blockedOnecParty,JSON_THROW_ON_ERROR)];
$findOnecParties=static fn(array $rows): array=>workspace_contract_parties(
    'counterparties',$entrepreneurIdentity['inn'],rows:$rows,allowBlockedFallback:true);
ezz_defaults_assert(
    workspace_contract_parties('counterparties',$entrepreneurIdentity['inn'],rows:[$blockedOnecRecord])===[]
    && workspace_ezz_onec_carrier_address_fields(
        $findOnecParties([$blockedOnecRecord]),$entrepreneurIdentity,$region)===$onecAddress,
    'The EZZ legal address can use a blocked party while standard 1C selections still exclude it.');
ezz_defaults_assert(array_keys($findOnecParties([$blockedOnecRecord,$activeOnecRecord]))===[$activeOnecRecord['ref_key']]
    && workspace_ezz_onec_carrier_address_fields($findOnecParties([$blockedOnecRecord,
        array_replace($blockedOnecRecord,['ref_key'=>'00000000-0000-4000-8000-000000000003'])]),
        $entrepreneurIdentity,$region)===[],
    'An active party keeps priority and ambiguous blocked parties cannot supply the address.');
foreach (['ВАрхиве','DeletionMark','IsFolder'] as $inactive) {
    ezz_defaults_assert($findOnecParties([array_replace($blockedOnecRecord,[
        'payload'=>json_encode($blockedOnecParty+[$inactive=>true],JSON_THROW_ON_ERROR)])])===[],
        'Exclude non-operational 1C records even when the blocked fallback is enabled.');
}
$otherRegion=array_replace($region,['name'=>'Новгородская обл']);
$otherCity=array_replace($region,['settlement'=>'Другой город']);
$wrongOnecBranch=array_replace($onecParty,['ИНН'=>$legalIdentity['inn'],'КПП'=>'111111111']);
ezz_defaults_assert(workspace_ezz_onec_carrier_address_fields([$onecParty],$entrepreneurIdentity,$otherRegion)===[]
    && workspace_ezz_onec_carrier_address_fields([$onecParty],$entrepreneurIdentity,$otherCity)===[]
    && workspace_ezz_onec_carrier_address_fields([$wrongOnecBranch],$legalIdentity,$region)===[]
    && workspace_ezz_onec_carrier_address_fields([$onecParty,$onecParty],$entrepreneurIdentity,$region)===[]
    && workspace_ezz_onec_carrier_address_fields([
        array_replace($onecParty,['КонтактнаяИнформация'=>[$onecContact,$onecContact]])],$entrepreneurIdentity,$region)===[]
    && workspace_ezz_onec_carrier_address_fields([
        array_replace($onecParty,['КонтактнаяИнформация'=>[$otherContact]])],$entrepreneurIdentity,$region)===[],
    'Reject ambiguous counterparties and legal addresses, wrong branch, other contact kinds and conflicting geography.');
$withOnecRegion=$onecContact;
$withOnecRegion['Значение']=json_encode($onecAddressValue+['areaCode'=>'5000000000000'],JSON_THROW_ON_ERROR);
ezz_defaults_assert(workspace_ezz_onec_carrier_address_fields([
    array_replace($onecParty,['КонтактнаяИнформация'=>[$withOnecRegion]])],$entrepreneurIdentity,[])===$onecAddress,
    'A structured 1C region code corroborated by the 1C region name works without DaData geography.');
$noOwner=$readyDraft;
$noOwner['points'][0]=['address'=>'Погрузка'];
$ownerErrors=workspace_ezz_validate($noOwner);
ezz_defaults_assert(isset($ownerErrors['points.0.owner'],$ownerErrors['points.0.ownerInn'])
    && !isset($ownerErrors['points.0.time'],$ownerErrors['points.1.owner'],$ownerErrors['points.1.time'])
    && workspace_ezz_readiness($noOwner)<100,'Loading requires the venue owner and INN. Operation times are optional.');
$noContract=array_diff_key($readyDraft,array_fill_keys(WORKSPACE_EZZ_CARRIER_CONTRACT,true));
ezz_defaults_assert(workspace_ezz_readiness($noContract)<100
    && !array_diff(WORKSPACE_EZZ_CARRIER_CONTRACT,array_keys(workspace_ezz_validate($noContract))),
    'An Application cannot reach 100% without all required contract details.');
$sole=['id'=>'sole','preferred'=>false,'fields'=>['contractDate'=>'2026-03-27'],'expires'=>''];
$second=array_replace($sole,['id'=>'second']);
$expired=array_replace($second,['preferred'=>true,'expires'=>'2026-12-16']);
ezz_defaults_assert(workspace_ezz_pick_contract([$sole,$expired],'2026-12-17')===$sole
    && workspace_ezz_pick_contract([$sole,$second],'2026-12-17')===null
    && workspace_ezz_pick_contract([$sole+['ambiguous'=>true]],'2026-12-17')===null
    && workspace_ezz_pick_contract([$sole,array_replace($second,['preferred'=>true])],'2026-12-17')['id']==='second'
    && workspace_ezz_pick_contract([$sole],'2026-03-26')===null,
    'Only a dated, unambiguous contract or an existing valid preference is selected.');
$senderBox=$readyDraft['shipperBox'];
$archiveBox=$readyDraft['carrierBox'];
$recipient='2BM-archive-participant';
$archiveSource=['inn'=>$readyDraft['carrierInn'],'senderInn'=>$readyDraft['shipperInn'],
    'senderBox'=>$senderBox,'boxId'=>$archiveBox,'recipientParticipant'=>$recipient,'carrierKpps'=>['123456789'],
    'evidence'=>[
        ['documentId'=>1,'messageId'=>'11111111-1111-1111-1111-111111111111','archiveVersion'=>'v1'],
        ['documentId'=>2,'messageId'=>'22222222-2222-2222-2222-222222222222','archiveVersion'=>'v2'],
    ]];
$archiveData=$readyDraft;
$archiveData['carrierBox']='';
$archiveData['recipientParticipant']='';
$archivePayload=['SenderSignatureStatus'=>'SenderSignatureCheckedAndValid',
    'FileName'=>'ON_ZAKZVGO_'.$recipient.'_2BM-sender_20261218_test',
    'Participants'=>[
        ['Participant'=>['Type'=>'Sender','IsCurrentBox'=>true,'BoxId'=>$senderBox]],
        ['Participant'=>['Type'=>'Recipient','BoxId'=>$archiveBox]],
    ]];
$archiveDocs=[];
foreach ($archiveSource['evidence'] as $item) {
    $archiveDocs[$item['documentId']]=['message_id'=>$item['messageId'],'archive_version'=>$item['archiveVersion'],
        'box_id'=>$senderBox,'payload'=>json_encode($archivePayload+['MessageId'=>$item['messageId'],
            'CounteragentBoxId'=>$archiveBox],JSON_THROW_ON_ERROR)];
}
$archiveMap=[20=>$archiveSource];
ezz_defaults_assert(workspace_ezz_archive_carrier(20,$archiveData,$archiveMap,$archiveDocs,'123456789')
    ===['carrierBox'=>$archiveBox,'recipientParticipant'=>$recipient],
    'Two current signed originals support one matching box and participant.');
ezz_defaults_assert(workspace_ezz_archive_carrier(20,$archiveData,$archiveMap,$archiveDocs,'987654321')===[]
    && workspace_ezz_archive_carrier(20,array_replace($archiveData,['recipientParticipant'=>'2BM-other']),$archiveMap,$archiveDocs)===[]
    && workspace_ezz_archive_carrier(20,array_replace($archiveData,['carrierBox'=>$senderBox]),$archiveMap,$archiveDocs)===[]
    && workspace_ezz_archive_carrier(20,array_replace($archiveData,['shipperBox'=>$archiveBox]),$archiveMap,$archiveDocs)===[],
    'The proof is declined when the current legal or electronic identity differs.');
$staleDocs=$archiveDocs;
$staleDocs[2]['archive_version']='v3';
$revokedDocs=$archiveDocs;
$revokedPayload=json_decode($archiveDocs[2]['payload'],true,flags:JSON_THROW_ON_ERROR);
$revokedDocs[2]['payload']=json_encode($revokedPayload+['RevocationStatus'=>'RevocationAccepted'],JSON_THROW_ON_ERROR);
$wrongPartyDocs=$archiveDocs;
$wrongPartyDocs[2]['payload']=json_encode(array_replace($revokedPayload,['CounteragentBoxId'=>$senderBox]),JSON_THROW_ON_ERROR);
$missingVersion=$archiveMap;
unset($missingVersion[20]['evidence'][0]['archiveVersion']);
ezz_defaults_assert(workspace_ezz_archive_carrier(20,$archiveData,$archiveMap,$staleDocs)===[]
    && workspace_ezz_archive_carrier(20,$archiveData,$archiveMap,$revokedDocs)===[]
    && workspace_ezz_archive_carrier(20,$archiveData,$missingVersion,$archiveDocs)===[]
    && workspace_ezz_archive_carrier(20,$archiveData,$archiveMap,$wrongPartyDocs)===[]
    && workspace_ezz_archive_carrier(20,$archiveData,$archiveMap,[1=>$archiveDocs[1]])===[],
    'A changed, revoked or missing original invalidates the historical evidence.');
ezz_defaults_assert(workspace_ezz_duplicate_match('nepu4580443_00001','NEPU4580443_00001','NEPU4580443')==='number'
    && workspace_ezz_duplicate_match('NEPU4580443_00017','NEPU4580443_00001','NEPU4580443')==='container'
    && workspace_ezz_duplicate_match('NEPU45804430_00001','NEPU4580443_00001','NEPU4580443')===null,
    'Exact and container-only matches are distinguished, without prefix collisions.');
$longNumber=str_repeat('Я',WORKSPACE_EZZ_NUMBER_LENGTH);
ezz_defaults_assert(workspace_ezz_duplicate_match(str_repeat('я',WORKSPACE_EZZ_NUMBER_LENGTH),$longNumber,null)==='number'
    && workspace_ezz_duplicate_match(mb_substr($longNumber,0,255),$longNumber,null)===null,
    'Match the full title number including Cyrillic, without accepting a mirror prefix.');
$ezzBaseFields=['H','I','S','E','K','C','F','G','J','AI','AJ','AK','B','A','O','Q'];
$ezzGridLetters=array_column(workspace_ezz_columns(array_map(static fn(string $letter): array=>
    ['letter'=>$letter,'label'=>$letter],$ezzBaseFields)),'letter');
ezz_defaults_assert(array_slice($ezzGridLetters,0,count(WORKSPACE_EZZ_DEFAULT_COLUMNS))===WORKSPACE_EZZ_DEFAULT_COLUMNS
    && WORKSPACE_EZZ_DEFAULT_COLUMNS===['EZR','EZS','H','I','S','E','K','C','F','G','J','AI','AJ','AK','NET','B','A']
    && array_slice($ezzGridLetters,-2)===['O','Q'],
    'All EZZ sources follow the trip and EZZ status, and additional authorized fields remain in settings.');
ezz_defaults_assert(workspace_ezz_slot_start('с 08 до 12 - 12.12.26')==='2026-12-12T08:00'
    && workspace_ezz_slot_start('0812121226')==='2026-12-12T08:00'
    && workspace_ezz_slot_start('Слот?')==='' && workspace_ezz_slot_start('12–13/12/26')==='2026-12-12T00:00'
    && workspace_ezz_slot_start('30/11–01/12/26')==='2026-11-30T00:00'
    && workspace_ezz_slot_start('31/12/26–01/01/27')==='2026-12-31T00:00'
    && workspace_ezz_slot_start('с 09 до 21 - 31.02.26')==='',
    'Supply and loading use the start hour or midnight on the first day of a date range.');
ezz_defaults_assert(WORKSPACE_EZZ_CARGO_DEFAULTS===['cargoVolume'=>'67','cargoLength'=>'1','cargoWidth'=>'1',
    'cargoHeight'=>'1','weighing'=>'01','distribution'=>'NotPossible','divisibility'=>'Indivisible'],
    'The seven cargo defaults match the agreed values.');
ezz_defaults_assert(workspace_ezz_dadata_full_name([['name'=>'ООО «Пример»','fullName'=>'Общество с ограниченной ответственностью «Пример»']])
    ==='Общество с ограниченной ответственностью «Пример»'
    && workspace_ezz_dadata_full_name([['name'=>'ООО «Пример»']])===''
    && workspace_ezz_dadata_full_name([['fullName'=>'Первая'],['fullName'=>'Вторая']])==='',
    'DaData uses its full legal name and does not guess among conflicting suggestions.');
$terminal=[['values'=>['Площадка','Терминальная улица, д. 1',"5030091396/КПП\n503001001"]],
    ['values'=>['Другая запись','','5030092745']]];
ezz_defaults_assert(workspace_ezz_terminal_inn(' 5053042571/КПП503101001 ')==='5053042571'
    && workspace_ezz_terminal_inn('123456789012')==='123456789012'
    && workspace_ezz_terminal_inn('5030091396/5030092745')===''
    && workspace_ezz_loading_terminal_details($terminal)===['address'=>'Терминальная улица, д. 1','ownerInn'=>'5030091396'],
    'Only the INN paired with the selected terminal address is used; a different unpaired entry is ignored.');
$twoOwners=[...$terminal,['values'=>['Площадка','Терминальная улица, д. 1','5030092745']]];
$twoAddresses=[...$terminal,['values'=>['Площадка','Терминальная улица, д. 2','5030092745']]];
ezz_defaults_assert(workspace_ezz_loading_terminal_details($twoOwners)===['address'=>'Терминальная улица, д. 1','ownerInn'=>'']
    && workspace_ezz_loading_terminal_details($twoAddresses)===['address'=>'','ownerInn'=>'']
    && workspace_ezz_loading_terminal_details([['values'=>['Площадка','','5030091396']]])===['address'=>'','ownerInn'=>''],
    'Ambiguous or missing terminal data never selects a loading owner.');
ezz_defaults_assert(workspace_ezz_source_changes(['loading'=>'same'],['loading'=>'same','loadingOwner'=>'new'])===[]
    && isset(workspace_ezz_source_changes(['loadingOwner'=>'old'],['loadingOwner'=>'new'])['loadingOwner']),
    'Stored legacy versions remain readable and later changes of the loading owner require source review.');
$readyDraft['points'][]=['address'=>''];
ezz_defaults_assert(workspace_ezz_readiness($readyDraft)===97,
    'Each unloading point adds its required address to the readiness calculation.');

$defaults=workspace_ezz_vehicle_defaults();
ezz_defaults_assert($defaults===['vehicleType'=>'Тягач','other'=>'Отсутствуют','sanitary'=>'Отсутствуют','food'=>'Отсутствуют',
    'vehicleVolume'=>'67.7','vehicleWeight'=>'40'],
    'All vehicle and transport requirements use the approved fixed defaults independent of cargo and container type.');
$dimensions=workspace_container_type_dimensions('20',['length'=>'6.1','volume'=>'33.5']);
$choice=workspace_ezz_container_place_choices('ZZXU0945576','20','1',$dimensions)[0];
ezz_defaults_assert($choice['fields']['cargoLength']==='6.1',
    'Manual container dimensions still read the selected catalog type.');
$high=workspace_ezz_default_place_dimensions('40',workspace_container_type_dimensions('40'));
ezz_defaults_assert($high===['cargoLength'=>'12.192','cargoWidth'=>'2.438','cargoHeight'=>'2.896']
    && workspace_ezz_default_place_dimensions('40',[])===$high
    && workspace_ezz_default_place_dimensions('40',['highHeight'=>'2.9'])['cargoHeight']==='2.9'
    && workspace_ezz_default_place_dimensions('20',$dimensions)===['cargoLength'=>'1','cargoWidth'=>'1','cargoHeight'=>'1'],
    '40-foot High Cube is the default even when no subtype catalog is available; other types keep existing defaults.');
ezz_defaults_assert(workspace_ezz_source_changes(['cargo'=>'same'],['cargo'=>'same','vehicle'=>'new'])===[],
    'Drafts saved before vehicle defaults existed remain usable.');
ezz_defaults_assert(isset(workspace_ezz_source_changes(['vehicle'=>'old'],['vehicle'=>'new'])['vehicle']),
    'A change to source-backed vehicle requirements after opening is detected.');
$legacyPlace=['data'=>['cargoLength'=>'6.058','cargoWidth'=>'2.6'],'source'=>['revision'=>['container'=>'same'],
    'selections'=>['cargoLength'=>['id'=>'20-2.591','keys'=>['cargoLength']]]]];
$newStamp=['revision'=>['container'=>'same','containerCatalog'=>'updated'],
    'containerProfiles'=>['20-2.591'=>['cargoLength'=>'6.1','cargoWidth'=>'2.438']]];
ezz_defaults_assert(isset(workspace_ezz_saved_source_changes($legacyPlace,$newStamp)['containerCatalog']),
    'A legacy draft with an explicitly chosen dimension requires review when its catalog value changes.');
$legacyPlace['data']['cargoLength']='6.1';
ezz_defaults_assert(workspace_ezz_saved_source_changes($legacyPlace,$newStamp)===[],
    'A legacy draft retains dimensions that the operator edited independently.');

$highSource=['data'=>$high,'stamp'=>[],'context'=>['containerType'=>'40']];
$oldStandard=array_replace($high,['cargoHeight'=>'2.591']);
$explicitPlace=['data'=>$oldStandard,'source'=>['placeDefaults'=>$high,'selections'=>['cargoLength'=>['keys'=>WORKSPACE_EZZ_PLACE_DIMENSIONS]]]];
ezz_defaults_assert(workspace_ezz_review_errors($high,$explicitPlace,$highSource,['container'=>true],[])===[],
    'The reviewed default High Cube may retain identical length and width after an explicit standard selection.');
$manualStandard=['data'=>$oldStandard,'source'=>['placeDefaults'=>$high,'containerProfiles'=>['40-2.591'=>$oldStandard]]];
ezz_defaults_assert(workspace_ezz_review_errors($oldStandard,$manualStandard,$highSource,['container'=>true],[])===[],
    'A manual standard-height override is preserved even if it matches a catalog profile.');
$oldAuto=['data'=>$high,'source'=>['placeDefaults'=>$high]];
$small=workspace_ezz_default_place_dimensions('20',[]);
$smallSource=['data'=>$small,'stamp'=>[],'context'=>['containerType'=>'20']];
ezz_defaults_assert(count(workspace_ezz_review_errors($high,$oldAuto,$smallSource,['container'=>true],[]))===3
    && workspace_ezz_review_errors($small,$oldAuto,$smallSource,['container'=>true],[])===[],
    'Changing 40-foot source to 20-foot requires reviewing unchanged automatic dimensions.');

$ownValues=['shipperInn'=>'1234567890','shipperPhone'=>'+7 900 000 00 01','senderParticipant'=>'2BM-OLD'];
$ownAfter=array_replace($ownValues,['shipperPhone'=>'+7 900 000 00 02','senderParticipant'=>'2BM-NEW']);
$oldShipper=array_replace($ownValues,['shipperPhone'=>'+7 900 000 00 09']);
$newShipper=$ownAfter;
$review=workspace_ezz_review_errors($ownValues,['data'=>$ownValues,'source'=>['shipperFields'=>$oldShipper]],
    ['data'=>$ownAfter,'stamp'=>['shipperFields'=>$newShipper]],['shipper'=>true],[]);
ezz_defaults_assert(array_keys($review)===['senderParticipant'],
    'A new sender identifier requires review while the independent manual phone survives.');
$legacy=workspace_ezz_review_errors($ownValues,['data'=>$ownValues,'source'=>[]],
    ['data'=>$ownAfter,'stamp'=>['shipperFields'=>$newShipper]],['shipper'=>true],[]);
ezz_defaults_assert($legacy===[],'Legacy values of the same shipper survive source review.');

$sender='11111111-2222-4333-8444-555555555555';
$recipient='22222222-3333-4444-8555-666666666666';
$message='33333333-4444-4555-8666-777777777777';
$file='ON_ZAKZVGO_2AE-TEST-CARRIER_2BM-TEST-SENDER_0_20261214_33333333-4444-4555-8666-777777777777';
$xml='<Файл ИдФайл="'.$file.'"><Документ КНД="1110361"><СодИнфГО>'
    .'<СвГО><ИдСв><СвЮЛУч ИННЮЛ="1234567890" /></ИдСв></СвГО>'
    .'<СвПрв><ИдСв><СвЮЛУч ИННЮЛ="1234567891" /></ИдСв></СвПрв></СодИнфГО></Документ></Файл>';
$payload=['MessageId'=>$message,'SenderSignatureStatus'=>'SenderSignatureCheckedAndValid',
    'Content'=>['Data'=>base64_encode($xml)],'FileName'=>$file.'.xml','CounteragentBoxId'=>$recipient,
    'Participants'=>[['Participant'=>['Type'=>'Sender','IsCurrentBox'=>true,'BoxId'=>$sender]],
        ['Participant'=>['Type'=>'Recipient','BoxId'=>$recipient,'ParticipantId'=>'00000000-0000-0000-0000-000000000000']]]];
$inspect=static fn(array $p): ?array=>workspace_ezz_mirror_title(['message_id'=>$message,
    'payload'=>json_encode($p,JSON_THROW_ON_ERROR)],'1234567890',$sender);
$title=$inspect($payload);
ezz_defaults_assert($title!==null && $title['carrierBox']===$recipient && $title['recipientParticipant']==='2AE-TEST-CARRIER'
    && $title['senderParticipant']==='2BM-TEST-SENDER' && $title['carrierInn']==='1234567891',
    'A verified title supplies INN, routing box and actual FNS identifiers.');
foreach ([['SenderSignatureStatus'=>'SenderSignatureCheckedAndInvalid'],['IsTest'=>true],['CounteragentBoxId'=>$sender],
    ['Content'=>['Data'=>base64_encode('<Файл><Документ КНД="1110361" /></Файл>')]],
    ['Content'=>['Data'=>base64_encode('<!DOCTYPE Файл SYSTEM "example.xml">'.$xml)]]] as $change) {
    ezz_defaults_assert($inspect(array_replace($payload,$change))===null,'Invalid or mismatched XML must not supply a party.');
}
$boxIdentity=['edoId'=>'2BEExact-Stable','inn'=>'1234567890','kpp'=>'123456789',
    'sender'=>'e2c70a95-1bcb-4247-a441-9d0bcd61b499'];
$verifiedBox='71562a83-56b4-45ee-a325-c28cd47578a3';
$boxOrg=['FnsParticipantId'=>'2BEEXACT-STABLE','Inn'=>$boxIdentity['inn'],'Kpp'=>$boxIdentity['kpp'],
    'Boxes'=>[['BoxId'=>integration_diadoc_id($verifiedBox).'@diadoc.ru']]];
$expectedRequest=['/GetOrganization',['fnsParticipantId'=>$boxIdentity['edoId']]];
ezz_defaults_assert(workspace_ezz_find_carrier_box($boxIdentity,static function($path,$params) use($boxOrg,$expectedRequest) {
    ezz_defaults_assert([$path,$params]===$expectedRequest,'A carrier box lookup uses the identified EDI participant.');
    return $boxOrg;
})===$verifiedBox,'A unique matching box uses canonical GUID format.');
foreach ([['FnsParticipantId'=>'2BE-OTHER'],['Inn'=>'1234567891'],['Kpp'=>'123456788'],
    ['JoinedDiadocTreaty'=>false],['DisconnectionFromOperatorDate'=>'01.02.2026'],
    ['Boxes'=>[$boxOrg['Boxes'][0],['BoxId'=>'c17824ff164247b9b405bb15ad578148']]],
    ['Boxes'=>[['BoxId'=>$boxIdentity['sender']]]]] as $invalidBox) {
    ezz_defaults_assert(workspace_ezz_find_carrier_box($boxIdentity,static fn()=>array_replace($boxOrg,$invalidBox))==='',
        'Reject different identities and unsuitable boxes.');
}
foreach (['IsMyCounteragent'=>$verifiedBox,'NotInCounteragentList'=>''] as $status=>$expectedBox) {
    ezz_defaults_assert(workspace_ezz_find_carrier_box($boxIdentity,static function($path,$params) use($boxOrg,$status,$boxIdentity,$verifiedBox) {
        if ($path==='/GetOrganization') return $boxOrg+['Sociability'=>'CounteragentsOnly'];
        ezz_defaults_assert($path==='/V3/GetCounteragent' && $params===['myBoxId'=>integration_diadoc_id($boxIdentity['sender']),
            'counteragentBoxId'=>integration_diadoc_id($verifiedBox)],'Check the sender and recipient partnership for a restricted box.');
        return ['CurrentStatus'=>$status];
    })===$expectedBox,'A restricted box requires a current partnership.');
}
$storedBox=['boxId'=>$verifiedBox,'inn'=>$boxIdentity['inn'],'kpp'=>$boxIdentity['kpp'],
    'edoId'=>strtolower($boxIdentity['edoId'])];
$directoryIdentity=['B'=>$boxIdentity['inn'],'kpp'=>$boxIdentity['kpp'],'edoId'=>$boxIdentity['edoId']];
ezz_defaults_assert(workspace_ezz_configured_carrier_box(null,$storedBox,$directoryIdentity)===$verifiedBox
    && workspace_ezz_configured_carrier_box($verifiedBox,null,$directoryIdentity)===$verifiedBox
    && workspace_ezz_configured_carrier_box($boxIdentity['sender'],$storedBox,$directoryIdentity)===$boxIdentity['sender']
    && workspace_ezz_configured_carrier_box(null,$storedBox,array_replace($directoryIdentity,['edoId'=>'2BE-NEW']))==='',
    'Explicit legacy boxes take precedence. Verified boxes are separate and require the current identity.');
$verifiedSources=['carrierBoxVerified'=>true,'data'=>['carrierInn'=>$boxIdentity['inn'],
    'recipientParticipant'=>$boxIdentity['edoId'],'carrierBox'=>$verifiedBox]];
ezz_defaults_assert(workspace_ezz_verified_box_error($verifiedSources['data'],$verifiedSources)===null
    && workspace_ezz_verified_box_error(array_replace($verifiedSources['data'],['recipientParticipant'=>'']),$verifiedSources)===null
    && workspace_ezz_verified_box_error(array_replace($verifiedSources['data'],['carrierBox'=>$boxIdentity['sender'],
        'recipientParticipant'=>'2BE-OTHER']),$verifiedSources)===null
    && workspace_ezz_verified_box_error(array_replace($verifiedSources['data'],['recipientParticipant'=>'2BE-OTHER']),$verifiedSources)!==null
    && workspace_ezz_verified_box_error(array_replace($verifiedSources['data'],['carrierInn'=>'1234567891']),$verifiedSources)!==null,
    'Reject a verified box reused with a different participant or taxpayer.');

echo "EZZ defaults, party routing and XML safeguards passed.\n";
