<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEzz.php';

function check_ezz_reply(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$title='ON_ZAKZVGO_TRAINING';
$xml=<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Файл ИдФайл="ON_ZAKZVPER_TRAINING">
  <Документ КНД="1110362">
    <ИдИнфГО ИдФайлИнфГО="ON_ZAKZVGO_TRAINING"/>
    <СодИнфПрв СодОпер="1">
      <СвВодит СерВУ="7700" НомВУ="187500" ДатаВыдВУ="15.06.2024">
        <Тлф>+79000001875</Тлф>
        <ФИО Фамилия="Учебный" Имя="Рейс" Отчество="Испытатель"/>
      </СвВодит>
      <СвТС>
        <ТС РегНомер="А187АА77" ТипВлад="1"><ПарТС Тип="Тягач" Марка="КамАЗ" Грузопод="20.00" Вместим="80.00"/></ТС>
        <Прицеп РегНомер="АА187577" ТипВлад="3">
          <ПарТС Тип="Полуприцеп" Марка="НЕФАЗ" Грузопод="25.00" Вместим="100.00"/>
          <ОснАрЛиз НаимДок="Договор аренды" НомерДок="Учебный" ДатаДок="15.06.2024">
            <ИдРекСост><ИННЮЛ>7701234567</ИННЮЛ></ИдРекСост>
          </ОснАрЛиз>
        </Прицеп>
      </СвТС>
      <РазмПлатРасчет КодОКВ="643" СтТовБезНДС="50000.00" НалСт="20/120" СтТовУчНал="60000.00"/>
    </СодИнфПрв>
  </Документ>
</Файл>
XML;
$reply=workspace_ezz_reply_parse($xml,$title);
check_ezz_reply($reply['state']==='accepted' && $reply['name']==='Учебный Рейс Испытатель','Expected one driver.');
check_ezz_reply($reply['license']==='7700187500' && $reply['phones']===['+79000001875'],'Expected driver identifiers.');
check_ezz_reply(workspace_ezz_reply_details($reply)['driverDetails']===['phones'=>['+79000001875'],
    'licenseSeries'=>'7700','licenseNumber'=>'187500','licenseDate'=>'15.06.2024'],'Retain the driver license fields for T1.');
$withoutDate=workspace_ezz_reply_parse(str_replace(' ДатаВыдВУ="15.06.2024"','',$xml),$title);
check_ezz_reply($withoutDate['driverDetails']['licenseDate']==='','A signed reply can omit the license date.');
check_ezz_reply(workspace_ezz_driver_license('аб 123456')==='АБ123456'
    && workspace_ezz_driver_license('АБ-123456')!==workspace_ezz_driver_license('ВГ 123456'),
    'Preserve the letters of the driver-license series.');
check_ezz_reply($reply['tractor']==='А187АА77' && $reply['trailer']==='АА187577','Expected vehicle and trailer.');
check_ezz_reply($reply['transport']===[
    'tractor'=>['plate'=>'А187АА77','ownership'=>'1','brand'=>'КамАЗ','type'=>'Тягач','weight'=>'20.00','volume'=>'80.00'],
    'trailer'=>['plate'=>'АА187577','ownership'=>'3','leasingGrounds'=>[
        ['document'=>['Id'=>'','DocumentName'=>'Договор аренды','DocumentNumber'=>'Учебный','DocumentDate'=>'15.06.2024'],
            'parties'=>[['Inn'=>'7701234567']]],
    ],'brand'=>'НЕФАЗ','type'=>'Полуприцеп','weight'=>'25.00','volume'=>'100.00'],
],'Preserve signed tractor and trailer properties independently.');
$invalidTransport=str_replace(['ТипВлад="3"','Грузопод="25.00"'],['ТипВлад="9"','Грузопод="-25.00"'],$xml);
$invalidDetails=workspace_ezz_reply_parse($invalidTransport,$title)['transport']['trailer'];
check_ezz_reply(!isset($invalidDetails['ownership']) && !isset($invalidDetails['weight']) && $invalidDetails['volume']==='100.00',
    'Discard unsupported transport values without blocking the carrier reply.');
check_ezz_reply($reply['gross']===6_000_000 && $reply['rate']==='20','Expected inclusive amount and VAT.');
$secondDriver=str_replace('</СвВодит>','</СвВодит><СвВодит><ФИО Фамилия="Тест" Имя="Водитель"/></СвВодит>',$xml);
check_ezz_reply(workspace_ezz_reply_parse($secondDriver,$title)['name']==='','Do not choose one driver from several.');
$ambiguousVehicles=str_replace('</СвТС>','</СвТС><СвТС><ТС РегНомер="А189АА77"/></СвТС>',$xml);
$ambiguousReply=workspace_ezz_reply_parse($ambiguousVehicles,$title);
check_ezz_reply($ambiguousReply['tractor']==='' && $ambiguousReply['trailer']===null,'Do not choose a plate from several vehicle groups.');
$inconsistent=str_replace('60000.00','62000.00',$xml);
check_ezz_reply(workspace_ezz_reply_parse($inconsistent,$title)['gross']===null,'Reject inconsistent inclusive VAT.');
foreach (['-50000.00','50000000','50000.005'] as $invalidNet) {
    $invalid=str_replace('50000.00',$invalidNet,$xml);
    check_ezz_reply(workspace_ezz_reply_parse($invalid,$title)['gross']===null,'An invalid supplied net amount blocks the reply.');
}
$noNet=str_replace(' СтТовБезНДС="50000.00"','',$xml);
check_ezz_reply(workspace_ezz_reply_parse($noNet,$title)['gross']===6_000_000,'Net amount can be omitted.');
$refused=str_replace('СодОпер="1"','СодОпер="2" ПричОтк="Учебный отказ"',$xml);
check_ezz_reply(workspace_ezz_reply_parse($refused,$title)===['state'=>'rejected','reason'=>'Учебный отказ'],'Expected refusal.');
try {
    workspace_ezz_reply_parse($xml,'ON_ZAKZVGO_DIFFERENT');
    throw new RuntimeException('An unrelated reply was accepted.');
} catch (ApiError $error) {
    check_ezz_reply($error->publicCode==='ezz_reply_link','Expected an unrelated-title error.');
}

$carrier='a0000000-0000-4000-8000-000000000075';
$sender='b0000000-0000-4000-8000-000000000075';
$message=['Entities'=>[
    ['EntityType'=>'Attachment','ParentEntityId'=>'t1','EntityId'=>'t2','FileName'=>'ON_ZAKZVPER_TRAINING.xml'],
    ['EntityType'=>'Signature','ParentEntityId'=>'t2','SignerBoxId'=>$sender],
]];
check_ezz_reply(workspace_ezz_diadoc_reply_entity($message,'t1',$carrier)===null,'Ignore a reply signed from a different box.');
$message['Entities'][1]=['EntityType'=>'Signature','EntityId'=>'carrier-signature','ParentEntityId'=>'t2','SignerBoxId'=>$carrier];
$message['Entities'][]=['EntityType'=>'Signature','EntityId'=>'sender-signature','ParentEntityId'=>'t1','SignerBoxId'=>$sender];
$message['Entities'][]=['EntityType'=>'Signature','EntityId'=>'approval','ParentEntityId'=>'t2',
    'SignerBoxId'=>$carrier,'IsApprovementSignature'=>true];
$carrierTitle=workspace_ezz_diadoc_reply_entity($message,'t1',$carrier);
check_ezz_reply($carrierTitle['EntityId']==='t2','Read the signed carrier title.');
$signingTime=workspace_ezz_diadoc_signing_time('test-access',$sender,'message-1',$carrierTitle,
    static function (string $access,string $path,array $params) use ($sender): array {
        check_ezz_reply($path==='/GetSignatureInfo'
            && $params===['boxId'=>$sender,'messageId'=>'message-1','entityId'=>'carrier-signature'],
            'Read signing metadata of the exact carrier signature.');
        return ['SigningTime'=>['Ticks'=>638932562862009225],
            'SignatureVerificationTime'=>['Ticks'=>638932598860000000]];
    });
check_ezz_reply($signingTime==='2025-09-12 06:44:46','Store provider signing time in UTC.');
check_ezz_reply(workspace_ezz_diadoc_signing_time('test-access',$sender,'message-1',$carrierTitle,
    static fn(): array=>['SignatureVerificationTime'=>['Ticks'=>638932598860000000]])===null,
    'Missing signing time must not use verification time.');
check_ezz_reply(workspace_ezz_diadoc_signing_time('test-access',$sender,'message-1',$carrierTitle,
    static fn(): never=>throw new IntegrationServiceError('network','Unavailable'))===null,
    'Unavailable metadata must not block processing a confirmed title.');
$ambiguousTitle=['carrierSignatureIds'=>['carrier-signature','second-signature']]+$carrierTitle;
check_ezz_reply(workspace_ezz_diadoc_signing_time('test-access',$sender,'message-1',$ambiguousTitle,
    static fn(): never=>throw new LogicException('Ambiguous signature lookup'))===null,
    'An ambiguous signature must not supply a signing time.');
$epd=workspace_ezz_diadoc_epd_status(['LastOuterDocflows'=>[
    ['OuterDocflow'=>['DocflowNamedId'=>'AnotherFlow','Status'=>['Type'=>'Error']]],
    ['OuterDocflow'=>['DocflowNamedId'=>'KlMt','Status'=>['Type'=>'Success','NamedId'=>'4000211050']]],
]]);
check_ezz_reply($epd['NamedId']==='4000211050','Use the order request aggregation status.');
$draft=workspace_ezz_diadoc_post_body(['shipperBox'=>$sender,'carrierBox'=>$carrier],'<Test/>','v1');
check_ezz_reply($draft['IsDraft']===true && $draft['StrictDraftValidation']===true
    && $draft['FromDraftId']==='v1' && $draft['ToBoxId']===$carrier,'Create a validated draft version.');
$content=$draft['DocumentAttachments'][0]['SignedContent'];
check_ezz_reply(base64_decode($content['Content'],true)==='<Test/>' && !isset($content['Signature']),'Draft is unsigned.');
$localDraft=['message_id'=>'draft-1','entity_id'=>'title-1','box_id'=>$sender];
$remoteDraft=['MessageId'=>'draft-1','MessageType'=>'Draft','FromBoxId'=>$sender,'Entities'=>[
    ['EntityType'=>'Attachment','EntityId'=>'title-1','FileName'=>'ON_ZAKZVGO_TRAINING.xml'],
]];
check_ezz_reply(!workspace_ezz_diadoc_draft_recycled($remoteDraft,$localDraft),'Only the current unsigned draft is eligible.');
check_ezz_reply(workspace_ezz_diadoc_draft_recycled(['DraftIsRecycled'=>true]+$remoteDraft,$localDraft),
    'A confirmed earlier deletion is safely repeatable.');
foreach ([['MessageType'=>'Letter'],['DraftIsTransformedToMessageIdList'=>['another-draft']],
    ['Entities'=>[...$remoteDraft['Entities'],['EntityType'=>'Signature','ParentEntityId'=>'title-1']]],
    ['Entities'=>[...$remoteDraft['Entities'],['EntityType'=>'Attachment','EntityId'=>'another-document']]],
    ['FromBoxId'=>$carrier]] as $changedDraft) {
    try {
        workspace_ezz_diadoc_draft_recycled($changedDraft+$remoteDraft,$localDraft);
        throw new RuntimeException('An unsafe rollback was accepted.');
    } catch (ApiError $error) {
        check_ezz_reply($error->publicCode==='ezz_external_version','Do not remove the wrong, changed or signed message.');
    }
}
$localDraft['state']='draft';
$localDraft['payload_json']=json_encode(['carrierBox'=>$carrier,'_ezzSource'=>[]],JSON_THROW_ON_ERROR);
$send=workspace_ezz_diadoc_send_body($localDraft,base64_encode('test-signature'),'patched-content/test');
check_ezz_reply($send['DraftId']==='draft-1' && $send['ToBoxId']===$carrier
    && $send['DocumentSignatures'][0]===['ParentEntityId'=>'title-1','Signature'=>base64_encode('test-signature'),
        'PatchedContentId'=>'patched-content/test'],'SendDraft uses the specific prepared and signed title.');
$mchdRuntime=['EZZ_DIADOC_MCHD_REQUIRED'=>'1','EZZ_DIADOC_MCHD_ID'=>'a0000000-0000-4000-8000-000000000075',
    'EZZ_DIADOC_MCHD_REPRESENTATIVE_INN'=>'123456789012','EZZ_DIADOC_MCHD_CERT_THUMBPRINT'=>str_repeat('A',40),
    'EZZ_DIADOC_MCHD_POSITION'=>'Сотрудник'];
$mchd=workspace_ezz_diadoc_mchd_config($mchdRuntime,'1234567890');
check_ezz_reply($mchd['fullId']['RepresentativeInn']==='123456789012' && $mchd['position']==='Сотрудник',
    'A specific power of attorney and certificate are pinned together in runtime.');
check_ezz_reply(workspace_ezz_diadoc_mchd_config([],'1234567890')===null,'The prior mode remains available for rollback.');
try {
    workspace_ezz_diadoc_mchd_config(['EZZ_DIADOC_MCHD_REQUIRED'=>'1'],'1234567890');
    throw new RuntimeException('An incomplete MChD configuration was accepted.');
} catch (IntegrationServiceError $error) { check_ezz_reply($error->kind==='configuration','Reject incomplete MChD configuration.'); }
$cert=['SubjectType'=>'PhysicalPerson','Inn'=>'123456789012','Thumbprint'=>str_repeat('A',40),'ValidFrom'=>10,
    'ValidTo'=>30,'PrivateKeyValidTo'=>30,'Usages'=>['TokenUsage']];
check_ezz_reply(workspace_ezz_diadoc_mchd_certificate([['SubjectType'=>'LegalEntity','IsDefault'=>true]+$cert,$cert],$mchd,20)===$mchd['thumbprint'],
    'Select the configured physical-person certificate even when a legal certificate is default.');
foreach ([['Inn'=>'123456789999'],['Thumbprint'=>str_repeat('B',40)],['ValidTo'=>19],['PrivateKeyValidTo'=>19],['Usages'=>[]]] as $wrong) {
    try {
        workspace_ezz_diadoc_mchd_certificate([$wrong+$cert],$mchd,20);
        throw new RuntimeException('An unrelated or invalid certificate was accepted.');
    } catch (IntegrationServiceError $error) { check_ezz_reply($error->kind==='configuration','Reject certificate mismatch.'); }
}
check_ezz_reply(workspace_ezz_diadoc_mchd_valid(['PrevalidateStatus'=>['Severity'=>'Success','StatusNamedId'=>'IsValid','Errors'=>[]]])
    && !workspace_ezz_diadoc_mchd_valid(['PrevalidateStatus'=>['Severity'=>'Warning','StatusNamedId'=>'IsValid']]),
    'Only successful Diadoc prevalidation permits preparation.');
$signerDoc=new DOMDocument('1.0','utf-8');
$signerDoc->appendChild(workspace_ezz_diadoc_signers($signerDoc,['shipperBox'=>$sender],$mchd['thumbprint'],$mchd['fullId'],$mchd['position']));
$xpath=new DOMXPath($signerDoc);
check_ezz_reply($xpath->evaluate('string(/Signers/Signer/@SignerPowersConfirmationMethod)')==='3'
    && $xpath->evaluate('string(/Signers/Signer/Position)')==='Сотрудник'
    && $xpath->evaluate('string(/Signers/Signer/PowerOfAttorney/Electronic/Storage/@UseDefault)')==='false'
    && $xpath->evaluate('string(/Signers/Signer/PowerOfAttorney/Electronic/Storage/FullId/@RegistrationNumber)')===$mchd['fullId']['RegistrationNumber'],
    'PrepareDocumentsToSign receives the explicit power of attorney and representative certificate.');
$title='<Файл><ПодпИнфГО Должн="Сотрудник" ТипПодпис="1" СпосПодтПолном="3"><ФИО Фамилия="Учебная" Имя="Подпись"/>'
    .'<СвДоверЭл НомДовер="'.$mchd['fullId']['RegistrationNumber'].'" ДатаДовер="01.08.2026" ИдСистХран="https://m4d.nalog.gov.ru"/></ПодпИнфГО></Файл>';
check_ezz_reply(workspace_ezz_diadoc_mchd_title_matches($title,$mchd)
    && !workspace_ezz_diadoc_mchd_title_matches(str_replace('СпосПодтПолном="3"','СпосПодтПолном="1"',$title),$mchd)
    && !workspace_ezz_diadoc_mchd_title_matches(str_replace($mchd['fullId']['RegistrationNumber'],'00000000-0000-0000-0000-000000000000',$title),$mchd),
    'Signing is possible only after Diadoc returns the specific authority in the prepared title.');
$mchdSend=workspace_ezz_diadoc_send_body($localDraft,base64_encode('test-signature'),'patched-content/test',$mchd['fullId']);
check_ezz_reply($mchdSend['DocumentSignatures'][0]['PowerOfAttorney']===['FullId'=>$mchd['fullId'],'UseDefault'=>false],
    'SendDraft transmits the same three authority identifiers with the signature.');
$letter=['MessageId'=>'letter-1','MessageType'=>'Letter','CreatedFromDraftId'=>'draft-1','FromBoxId'=>$sender,'ToBoxId'=>$carrier,
    'Entities'=>[...$remoteDraft['Entities'],['EntityType'=>'Signature','ParentEntityId'=>'title-1','SignerBoxId'=>$sender]]];
check_ezz_reply(workspace_ezz_sent_message($letter,$localDraft)['EntityId']==='title-1','Recognize only the sent letter with the expected signature.');
foreach ([['MessageType'=>'Draft'],['CreatedFromDraftId'=>'other'],['ToBoxId'=>$sender],['Entities'=>$remoteDraft['Entities']],
    ['Entities'=>[['EntityType'=>'Attachment','EntityId'=>'another-title','FileName'=>'ON_ZAKZVGO_TRAINING.xml'],
        ['EntityType'=>'Signature','ParentEntityId'=>'another-title','SignerBoxId'=>$sender]]]] as $wrong) {
    try {
        workspace_ezz_sent_message($wrong+$letter,$localDraft);
        throw new RuntimeException('An unsafe send confirmation was accepted.');
    } catch (IntegrationServiceError $error) { check_ezz_reply($error->kind==='response','Reject unexpected send confirmation.'); }
}
$prepared=['posted'=>true,'operationId'=>'operation','revision'=>2,'messageId'=>'draft-1','entityId'=>'title-1'];
$observed=['operation_id'=>'operation','revision'=>3];$reference=['messageId'=>'draft-1','entityId'=>'title-1'];
check_ezz_reply(workspace_ezz_send_retry_matches($prepared,$observed,$reference),'The earlier confirmed send matches its prepared operation.');
check_ezz_reply(!workspace_ezz_send_retry_matches(['posted'=>false]+$prepared,$observed,$reference)
    && !workspace_ezz_send_retry_matches($prepared,['operation_id'=>'another']+$observed,$reference)
    && !workspace_ezz_send_retry_matches($prepared,$observed,['entityId'=>'another-title']+$reference),
    'An unrelated or never attempted send is not an idempotent success.');
$pendingDocument=['operation_id'=>'operation','revision'=>2,'message_id'=>'draft-1','entity_id'=>'title-1']+$localDraft;
$operationId=workspace_ezz_send_operation_id($pendingDocument,$send);
$pending=['operationId'=>$operationId,'revision'=>2,'body'=>array_reverse($send,true)];
$pendingDocument['send_pending_json']=json_encode($pending,JSON_THROW_ON_ERROR);
check_ezz_reply(workspace_ezz_pending_send($pendingDocument)===['operationId'=>$operationId,'revision'=>2,'body'=>$send],
    'Reuse the persisted signed request and operation ID regardless of JSON property order.');
$mchdOperation=workspace_ezz_send_operation_id($pendingDocument,$mchdSend);
$mchdPending=['operationId'=>$mchdOperation,'revision'=>2,'body'=>$mchdSend];
check_ezz_reply($mchdOperation!==$operationId
    && workspace_ezz_pending_send(['send_pending_json'=>json_encode($mchdPending,JSON_THROW_ON_ERROR)]+$pendingDocument)===$mchdPending,
    'The authority is bound to the send operation ID and persisted for an exact retry.');
$mchdDocument=['send_pending_json'=>json_encode($mchdPending,JSON_THROW_ON_ERROR)]+$pendingDocument;
$poaEntity=['EntityType'=>'Attachment','AttachmentType'=>'PowerOfAttorney','ParentEntityId'=>'signature-1',
    'PowerOfAttorneyInfo'=>['FullId'=>$mchd['fullId']]];
$signatureEntity=['EntityType'=>'Signature','EntityId'=>'signature-1','ParentEntityId'=>'title-1','SignerBoxId'=>$sender];
$letterWithPoa=['Entities'=>[...$remoteDraft['Entities'],$signatureEntity,$poaEntity]]+$letter;
check_ezz_reply(workspace_ezz_sent_message($letterWithPoa,$mchdDocument)['EntityId']==='title-1',
    'Diadoc must confirm the specific MChD attached to the signing title.');
foreach ([$letter,['Entities'=>[...$remoteDraft['Entities'],$signatureEntity,['ParentEntityId'=>'other-signature']+$poaEntity]]+$letter,
    ['Entities'=>[...$remoteDraft['Entities'],$signatureEntity,['PowerOfAttorneyInfo'=>['FullId'=>['RepresentativeInn'=>'123456789999']+$mchd['fullId']]]+$poaEntity]]+$letter] as $wrong) {
    try {
        workspace_ezz_sent_message($wrong,$mchdDocument);
        throw new RuntimeException('An unrelated or missing MChD was accepted.');
    } catch (IntegrationServiceError $error) { check_ezz_reply($error->kind==='response','Await exact MChD confirmation before finalizing send.'); }
}
$mchdPending['body']['DocumentSignatures'][0]['PowerOfAttorney']['FullId']['RepresentativeInn']='123456789999';
try {
    workspace_ezz_pending_send(['send_pending_json'=>json_encode($mchdPending,JSON_THROW_ON_ERROR)]+$pendingDocument);
    throw new RuntimeException('An altered pending MChD was accepted.');
} catch (ApiError $error) { check_ezz_reply($error->publicCode==='ezz_pending','Reject alteration of the pending MChD.'); }
$pending['body']['DocumentSignatures'][0]['Signature']=base64_encode('changed-signature');
try {
    workspace_ezz_pending_send(['send_pending_json'=>json_encode($pending,JSON_THROW_ON_ERROR)]+$pendingDocument);
    throw new RuntimeException('An altered pending signature was accepted.');
} catch (ApiError $error) { check_ezz_reply($error->publicCode==='ezz_pending','Reject an altered signed request.'); }

$organization='a0000000-0000-4000-8000-000000000075';
$contract=['ВидДоговора'=>'СПоставщиком','Организация_Key'=>$organization,'Номер'=>'У-40/20','Description'=>'Перевозка грузов',
    'Дата'=>'2026-03-07T00:00:00','СрокДействия'=>'0001-01-01T00:00:00'];
$option=workspace_ezz_onec_contract_option($contract,$organization);
check_ezz_reply($option['fields']===['contractName'=>'Перевозка грузов','contractNumber'=>'У-40/20','contractDate'=>'2026-03-07'],
    'Use the downloaded contract name, number and date together.');
foreach ([
    ['Номер'=>'','Code'=>'0001'],['ДоговорЗакрыт'=>true],['ВидДоговора'=>'СПокупателем'],
    ['Организация_Key'=>$sender],['СрокДействия'=>'2026-02-31T00:00:00'],['Дата'=>'2026-02-31T00:00:00'],
] as $unusable) {
    check_ezz_reply(workspace_ezz_onec_contract_option($unusable+$contract,$organization)===null,
        'Ignore a wrong-organization, expired, missing-number or otherwise ineligible contract.');
}
$closedPeriod=workspace_ezz_onec_contract_option(['СрокДействия'=>'2026-12-13T00:00:00']+$contract,$organization);
check_ezz_reply(!workspace_ezz_contract_covers($option,'2026-02-01')
    && !workspace_ezz_contract_covers($closedPeriod,'2026-12-14')
    && workspace_ezz_contract_covers($closedPeriod,'2026-12-13'),
    'Use the actual request date and treat the end of the period as inclusive.');
$twenty=workspace_ezz_container_place_choices('ZZXU0945576','20','',workspace_container_type_dimensions('20'));
$forty=workspace_ezz_container_place_choices('ZZXU0945581','40','1',workspace_container_type_dimensions('40'));
check_ezz_reply($twenty[0]['fields']===['cargoPlaces'=>'1','cargoLength'=>'6.058','cargoWidth'=>'2.438','cargoHeight'=>'2.591']
    && $forty[1]['fields']===['cargoPlaces'=>'1','cargoLength'=>'12.192','cargoWidth'=>'2.438','cargoHeight'=>'2.896'],
    'Use the exterior dimensions only of the selected ISO container subtype.');
check_ezz_reply(workspace_ezz_container_place_choices('ZZXU0945581','40','109',workspace_container_type_dimensions('40'))===[]
    && workspace_ezz_container_place_choices(null,'40','1',workspace_container_type_dimensions('40'))===[],
    'Do not offer one-container substitution for several recorded packages or unverified equipment.');
$previous=['data'=>$twenty[0]['fields'],'source'=>['containerProfiles'=>array_column($twenty,'fields')]];
$latest=['stamp'=>[],'data'=>[]];
$issues=workspace_ezz_review_errors($previous['data'],$previous,$latest,['container'=>'changed'],[]);
check_ezz_reply(array_keys($issues)===WORKSPACE_EZZ_PLACE_DIMENSIONS,
    'Dimensions explicitly chosen for the previous container require review.');
check_ezz_reply(workspace_ezz_review_errors($previous['data'],$previous,$latest,['container'=>'changed'],
    WORKSPACE_EZZ_PLACE_DIMENSIONS)===[],'Accept the dimensions once explicitly checked for the new container.');


$previous['source']['cargo']['cargoPlaces']='one-place';
$latest['stamp']['cargo']['cargoPlaces']='two-places';
$changedParty=['cargoPlaces'=>'2']+$previous['data'];
$issues=workspace_ezz_review_errors($changedParty,$previous,$latest,['cargo'=>'changed'],[]);
check_ezz_reply(array_keys($issues)===WORKSPACE_EZZ_PLACE_DIMENSIONS,
    'Do not retain one-container dimensions when the source package count changes.');


$touched=$previous;
$touched['data']['cargoLength']='7';
$touched['source']['selections']['cargoLength']=['id'=>'20-2.591','keys'=>['cargoWidth','cargoHeight']];
$issues=workspace_ezz_review_errors($touched['data'],$touched,$latest,['container'=>'changed'],[]);
check_ezz_reply(array_keys($issues)===['cargoWidth','cargoHeight'],
    'Keep the manually changed dimension and reject remaining source dimensions on a new container.');
$draftContract=['data'=>$option['fields'],'source'=>['carrier'=>17,'contractParties'=>['carrier'=>17,'carrierInn'=>'7700000001']]];
$changedCarrier=['data'=>[],'stamp'=>['carrier'=>17,'nativeCarrierRevision'=>'new','contractParties'=>['carrier'=>17,'carrierInn'=>'7700000002']]];
check_ezz_reply(array_keys(workspace_ezz_review_errors($draftContract['data'],$draftContract,$changedCarrier,['carrier'=>'changed'],[]))
    ===WORKSPACE_EZZ_CARRIER_CONTRACT,'Changing the INN of the same carrier invalidates the previously selected contract.');


$legacyData=$option['fields']+['shipperInn'=>'7700000001','shipperPhone'=>'+7 000 000 00 01'];
$legacyDraft=['data'=>$legacyData,'source'=>['carrier'=>17,'revision'=>['shipper'=>'before']]];
$shipperContact=array_replace($legacyData,['shipperPhone'=>'+7 000 000 00 02']);
$contactSource=['data'=>$shipperContact,'stamp'=>['carrier'=>17]];
check_ezz_reply(workspace_ezz_review_errors($shipperContact,$legacyDraft,$contactSource,['shipper'=>'changed'],[])===[],
    'A legacy draft keeps its manual contract after a contact change for the same shipper.');
$shipperIdentity=array_replace($shipperContact,['shipperInn'=>'7700000002']);
$newShipper=['data'=>$shipperIdentity,'stamp'=>['carrier'=>17]];
check_ezz_reply(array_keys(workspace_ezz_review_errors($shipperIdentity,$legacyDraft,$newShipper,['shipper'=>'changed'],[]))
    ===WORKSPACE_EZZ_CARRIER_CONTRACT,'A new shipper INN still requires reviewing the manual contract in a legacy draft.');

$validation="Location: Line: 29, Position: 113, /Файл[1]/Документ[1]/СодИнфГО[1]/СвПрв[1]/Адрес[1]/АдрРФ[1]/@Кварт, Message: The 'Кварт' attribute is invalid - The value '<private-address>' is invalid according to its datatype 'String' - The actual length is greater than the MaxLength value.";
$diagnostic=workspace_ezz_diadoc_error_message(new IntegrationServiceError('credentials','HTTP 400',400,$validation));
check_ezz_reply(str_contains($diagnostic,'Квартира') && str_contains($diagnostic,'юридический адрес перевозчика')
    && str_contains($diagnostic,'длиннее 20 символов') && !str_contains($diagnostic,'private-address'),
    'Explain the actual Diadoc address validation failure without copying the address.');
$routeValidation=str_replace('/СвПрв[1]/Адрес[1]/','/ПунктПод[1]/АдрПунктПод[1]/',$validation);
check_ezz_reply(str_contains(workspace_ezz_diadoc_error_message(new IntegrationServiceError('upstream','HTTP 422',422,
    json_encode(['Message'=>$routeValidation],JSON_THROW_ON_ERROR))),'Маршрут и сроки'),
    'Address validation at a route point must point to route fields.');
check_ezz_reply(!str_contains(workspace_ezz_diadoc_error_message(new IntegrationServiceError('credentials','HTTP 400',400,
    '<html>private-token</html>')),'private-token'),'Never display arbitrary provider responses.');
check_ezz_reply(str_contains(workspace_ezz_diadoc_error_message(new IntegrationServiceError('credentials','HTTP 403',403)),'права сотрудника'),
    'Explain provider permission errors in operational terms.');
check_ezz_reply(workspace_ezz_diadoc_error_message(new IntegrationServiceError('configuration','Проверьте ящик.'))==='Проверьте ящик.',
    'Keep existing application diagnostics.');

$sentEvent=['revision'=>2,'state'=>'sent','title'=>'Т1','label'=>'Заказ-заявка отправлена'];
$signedEvent=['revision'=>3,'state'=>'accepted','title'=>'Т2','label'=>'Подписана',
    'signedAt'=>'2026-12-22T20:40:15Z'];
$comparison=[['field'=>'ПП','assigned'=>'АА187577','confirmed'=>'']];
$history=workspace_ezz_history_discrepancy([$sentEvent,$signedEvent],$comparison,'2026-12-23T00:00:00Z');
check_ezz_reply($history[0]===$sentEvent && count($history)===2 && $history[1]['label']==='Подписано с расхождениями'
    && $history[1]['signedAt']===$signedEvent['signedAt'] && $history[1]['comparison']===$comparison,
    'Replace the T2 event caption and keep the actual signing time and T1 event.');
$history=workspace_ezz_history_discrepancy([$sentEvent],$comparison,'2026-12-23T00:00:00Z');
check_ezz_reply($history[1]['title']==='Т2' && $history[1]['comparison']===$comparison && $history[1]['signedAt']===null,
    'A verified external T2 is shown without a signing time when only its observation time is known.');
$observedEvent=array_diff_key($signedEvent,['signedAt'=>true])+['observedAt'=>'2026-12-23T00:00:00Z'];
$history=workspace_ezz_history_discrepancy([$sentEvent,$observedEvent],$comparison,null);
check_ezz_reply(count($history)===2 && $history[1]['signedAt']===null,
    'The time a known T2 was observed is not shown as its signing time.');

$archiveTitle=workspace_ezz_reply_xml(<<<'XML'
<Файл ИдФайл="ON_ZAKZVGO_2BM-TRAINING-CARRIER_2BM-TRAINING-SHIPPER_0_20261220_00000000-0000-0000-0000-000000000001">
  <Документ КНД="1110361" НаимЭкСубСост="Учебный отправитель" ВрИнфГО="11:00:00">
    <ДогОргПрвз НаимДок="Договор перевозки" НомерДок="40-А" ДатаДок="01.12.2026"/>
    <СодИнфГО НомЗак="TSTU1111111_00001" ДатаЗак="20.12.2026" УкНормПрвз="Отсутствуют" ПрвзПищПрод="Отсутствуют">
      <СвГО><ИдСв><СвЮЛУч НаимОрг="Учебный отправитель" ИННЮЛ="1234567890"/></ИдСв><Конт><Тлф>1234567890</Тлф></Конт></СвГО>
      <СвПрв><ИдСв><СвИП ИННФЛ="123456789012"><ФИО Фамилия="Учебный" Имя="Перевозчик"/></СвИП></ИдСв></СвПрв>
      <ПунктПод ДатВрПод="21.12.2026T09:30:00+05:00" НалКоорТочВрПод="1">
        <АдрПунктПод><Адрес><АдрИнф АдрТекст="Учебный адрес подачи"/></Адрес></АдрПунктПод>
      </ПунктПод>
      <АдрПункт Опер="Выгрузка" ПорНомПункт="3"><АдресПункт><Адрес><АдрИнф АдрТекст="Вторая выгрузка"/></Адрес></АдресПункт></АдрПункт>
      <АдрПункт Опер="Погрузка" ПорНомПункт="1" ДатВрОпер="21.12.2026T09:30:00+05:00" НалКоорТочВрОпер="1">
        <АдресПункт><Адрес><АдрИнф АдрТекст="Учебная погрузка"/></Адрес></АдресПункт><ОргВладИнфр НаимВладИнфр="Учебный терминал" ИННВладИнфр="1234567891"/>
      </АдрПункт>
      <АдрПункт Опер="Выгрузка" ПорНомПункт="2"><АдресПункт><Адрес><АдрРФ Город="Пермь" Улица="Учебная" Дом="1"/></Адрес></АдресПункт></АдрПункт>
      <ОпГруз НаимГруз="Контейнер" СостГруз="Исправное" ВидТар="CN" КолГрМест="1" МетОпрМасс="03" Объем="67" РаспрГр="0" ДелГр="0">
        <МасГруз МасНетЗнач="0" МасБрутЗнач="22000"/><РазмерГрМест ДлЗнач="12.032" ШирЗнач="2.352" ВысЗнач="2.698"/>
      </ОпГруз>
      <ПарТСПрвз Тип="Тягач" Грузопод="20" Вместим="67"/>
    </СодИнфГО>
  </Документ>
</Файл>
XML);
$archivedFields=workspace_ezz_archive_title_fields($archiveTitle,['FromBoxId'=>str_repeat('a',32),'ToBoxId'=>str_repeat('b',32)]);
check_ezz_reply($archivedFields['number']==='TSTU1111111_00001' && $archivedFields['date']==='2026-12-20'
    && $archivedFields['creator']==='Учебный отправитель' && $archivedFields['carrierName']==='Учебный Перевозчик'
    && $archivedFields['recipientParticipant']==='2BM-TRAINING-CARRIER' && $archivedFields['contractNumber']==='40-А',
    'Read the saved title parties and order instead of current trip data.');
check_ezz_reply($archivedFields['supplyTime']==='2026-12-21T07:30' && $archivedFields['points'][0]['owner']==='Учебный терминал'
    && $archivedFields['points'][1]['address']==='Пермь, Учебная, 1' && $archivedFields['points'][2]['address']==='Вторая выгрузка',
    'Read archive addresses and point order, converting the title time to Moscow.');
check_ezz_reply($archivedFields['cargoNet']==='0' && $archivedFields['cargoGross']==='22000'
    && $archivedFields['distribution']==='Possible' && $archivedFields['divisibility']==='Indivisible'
    && $archivedFields['vehicleWeight']==='20' && !array_key_exists('other',$archivedFields),
    'Read cargo and vehicle requirements from the archive and keep absent optional data empty.');
$archiveSent=workspace_ezz_archive_original_history([],['payload'=>json_encode(['SendTimestampTicks'=>639335365150000000],JSON_THROW_ON_ERROR)],'sent');
check_ezz_reply(count($archiveSent)===1 && $archiveSent[0]['title']==='Т1' && $archiveSent[0]['observedAt']==='2026-12-22T11:41:55+00:00',
    'Use the actual send timestamp for the archived T1 history.');

echo "EZZ carrier reply checks passed\n";
