<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEzz.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripExpenseVat.php';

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
      <СвВодит СерВУ="7700" НомВУ="187500">
        <Тлф>+79000001875</Тлф>
        <ФИО Фамилия="Учебный" Имя="Рейс" Отчество="Испытатель"/>
      </СвВодит>
      <СвТС><ТС РегНомер="А187АА77"/><Прицеп РегНомер="АА187577"/></СвТС>
      <РазмПлатРасчет КодОКВ="643" СтТовБезНДС="50000.00" НалСт="20/120" СтТовУчНал="60000.00"/>
    </СодИнфПрв>
  </Документ>
</Файл>
XML;
$reply=workspace_ezz_reply_parse($xml,$title);
check_ezz_reply($reply['state']==='accepted' && $reply['name']==='Учебный Рейс Испытатель','Expected one driver.');
check_ezz_reply($reply['license']==='7700187500' && $reply['phones']===['+79000001875'],'Expected driver identifiers.');
check_ezz_reply(workspace_ezz_driver_license('аб 123456')==='АБ123456'
    && workspace_ezz_driver_license('АБ-123456')!==workspace_ezz_driver_license('ВГ 123456'),
    'Preserve the letters of the driver-license series.');
check_ezz_reply($reply['tractor']==='А187АА77' && $reply['trailer']==='АА187577','Expected vehicle and trailer.');
check_ezz_reply($reply['gross']===6_000_000 && $reply['rate']==='20','Expected inclusive amount and VAT.');
$secondDriver=str_replace('</СвВодит>','</СвВодит><СвВодит><ФИО Фамилия="Тест" Имя="Водитель"/></СвВодит>',$xml);
check_ezz_reply(workspace_ezz_reply_parse($secondDriver,$title)['name']==='','Do not choose one driver from several.');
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
$message['Entities'][1]['SignerBoxId']=$carrier;
check_ezz_reply(workspace_ezz_diadoc_reply_entity($message,'t1',$carrier)['EntityId']==='t2','Read the signed carrier title.');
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

echo "EZZ carrier reply checks passed\n";
