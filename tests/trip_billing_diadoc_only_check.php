<?php
declare(strict_types=1);

// Offline contract: only Diadoc may receive this saved invoice, never 1C.
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripBilling.php';

function runtime_config(): array { return $GLOBALS['draftConfig']; }
function check_draft(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

$draftConfig=['APP_URL'=>'https://example.invalid','TRIP_BILLING_TRANSPORT'=>'diadoc-only',
    'TRIP_BILLING_DIADOC_BOX_ID'=>'00000000-0000-4000-8000-000000000001'];
$_SERVER['HTTPS']='on';
check_draft(trip_billing_transport_enabled() && !trip_billing_onec_enabled() && !trip_billing_fixture_enabled(),
    'Only Diadoc is available');
foreach (['TRIP_BILLING_SERVER_DEMO'=>'1','TRIP_BILLING_SERVER_LIVE'=>'1','APP_URL'=>'http://example.invalid',
    'TRIP_BILLING_DIADOC_BOX_ID'=>'','TRIP_BILLING_TRANSPORT'=>''] as $name=>$value) {
    $old=$draftConfig;
    $draftConfig[$name]=$value;
    check_draft(!trip_billing_transport_enabled(),'Unexpected access: '.$name);
    $draftConfig=$old;
}
$_SERVER['HTTPS']='off';
check_draft(!trip_billing_transport_enabled(),'Insecure request');
$_SERVER['HTTPS']='on';
check_draft(!trip_billing_unnumbered(['onec_status'=>'ready','diadoc_status'=>'ready']),'Ordinary editable draft');
check_draft(trip_billing_unnumbered(['onec_status'=>'ready','diadoc_status'=>'pending']),'Uncertain result must be locked');
check_draft(trip_billing_unnumbered(['onec_status'=>'ready','diadoc_status'=>'rejected']),'Retry must reuse the snapshot');
$draft=['onec_status'=>'ready','onec_id'=>null,'onec_number'=>null,'diadoc_status'=>'saved',
    'diadoc_id'=>'00000000-0000-4000-8000-000000000002'];
$details=['demoDraft'=>['box'=>$draftConfig['TRIP_BILLING_DIADOC_BOX_ID'],'sha256'=>str_repeat('a',64)]];
check_draft(trip_billing_demo_diadoc_pdf_ready($draft,$details),'PDF must be available without a 1C number');
check_draft(!trip_billing_demo_diadoc_pdf_ready(['onec_status'=>'saved']+$draft,$details),'Do not relax ordinary invoice validation');
check_draft(!trip_billing_demo_diadoc_pdf_ready($draft,$details+['rollback'=>'done']),'Removed PDF must be inaccessible');
check_draft(trip_billing_demo_diadoc_filename('')==='Счёт.pdf','The local key is not an invoice number');
check_draft(trip_billing_demo_diadoc_filename('123')==='Счёт 123.pdf','Original naming');
check_draft(!trip_billing_unnumbered(['onec_status'=>'saved','diadoc_status'=>'saved']),'A numbered invoice is not a standalone draft');
check_draft(!trip_billing_unnumbered(['onec_status'=>'pending','diadoc_status'=>'ready']),'Do not change transport after an ambiguous response');
echo "Diadoc-only contract OK\n";

final class ApiError extends RuntimeException {
    public function __construct(string $code,string $message,public int $httpStatus) {parent::__construct($message);}
}

// Scope this transport to one unsigned pair. No network or 1C requests.
$operation='00000000-0000-4000-8000-000000000003';
$contents=['title'=>'<?xml version="1.0"?><title/>','invoice'=>"%PDF-1.4\n%%EOF"];
$sent=[
    ['TypeNamedId'=>'UniversalTransferDocument','CustomDocumentId'=>$operation,'WorkflowId'=>18,'Function'=>'СЧФДОП',
        'Version'=>'utd970_05_03_01','SignedContent'=>['Content'=>base64_encode($contents['title'])]],
    ['TypeNamedId'=>'ProformaInvoice','CustomDocumentId'=>'00000000-0000-4000-8000-000000000005','WorkflowId'=>6,'Function'=>'default',
        'Version'=>'v1','SignedContent'=>['Content'=>base64_encode($contents['invoice'])],
        'InitialDocumentIds'=>[['MessageId'=>'','EntityId'=>$operation]]],
];
check_draft(trip_billing_pair_contents($sent)===array_values($contents),'Both unsigned files verified');
foreach (['SignedContent'=>['Content'=>'bad'],'TypeNamedId'=>'Nonformalized','CustomDocumentId'=>'','Function'=>'bad'] as $name=>$value) {
    $changed=$sent;
    $changed[0][$name]=$value;
    try {
        trip_billing_pair_contents($changed);
        throw new RuntimeException('Unexpected pair member accepted');
    } catch (ApiError $e) {check_draft($e->httpStatus===409,'Bad attachment');}
}
echo "Offline unsigned pair tests OK\n";

$buyerRef='30000000-0000-4000-8000-000000000001';
$sellerRef='30000000-0000-4000-8000-000000000002';
$contractRef='30000000-0000-4000-8000-000000000003';
$recipientProp='40000000-0000-4000-8000-000000000001';
$senderProp='40000000-0000-4000-8000-000000000002';
$senderBox=$draftConfig['TRIP_BILLING_DIADOC_BOX_ID'];
$recipientBox='22222222-aaaa-4000-8000-000000000003';
$recipientId=integration_diadoc_id($recipientBox);
$storedDetails=['buyer'=>$buyerRef,'seller'=>$sellerRef,'contract'=>$contractRef,
    'buyerDetails'=>['inn'=>'1234567890','kpp'=>'123456789']];
$seller=['inn'=>'9876543210','kpp'=>'987654321'];
$makeRead=static function(?string $contractParticipant=null,int $contractStatus=404) use (
    $buyerRef,$sellerRef,$contractRef,$recipientProp,$senderProp
): Closure {
    return static function(string $path) use (
        $buyerRef,$sellerRef,$contractRef,$recipientProp,$senderProp,$contractParticipant,$contractStatus
    ): array {
        $path=rawurldecode($path);
        if (str_starts_with($path,'ChartOfCharacteristicTypes_ДополнительныеРеквизитыИСведения?')) {
            check_draft(str_contains($path,'DeletionMark eq false'),'Only active properties');
            return ['http'=>200,'data'=>['value'=>[
                ['Имя'=>TRIP_BILLING_SENDER_PROPERTY,'Ref_Key'=>$senderProp],
                ['Имя'=>TRIP_BILLING_RECIPIENT_PROPERTY,'Ref_Key'=>$recipientProp],
            ]]];
        }
        check_draft(str_starts_with($path,'InformationRegister_ДополнительныеСведения('),'Read the scoped register');
        foreach ([
            ['Catalog_ДоговорыКонтрагентов',$contractRef,$recipientProp,$contractParticipant,$contractStatus],
            ['Catalog_Контрагенты',$buyerRef,$recipientProp,'2BE-buyer',200],
            ['Catalog_Организации',$sellerRef,$senderProp,'2BE-seller',200],
        ] as [$category,$ref,$property,$participant,$status]) {
            $type='StandardODATA.'.$category;
            if (!str_contains($path,"(Объект='$ref',Свойство_Key=guid'$property',Объект_Type='$type')")) continue;
            return ['http'=>$status,'data'=>['Объект'=>$ref,'Объект_Type'=>$type,'Свойство_Key'=>$property,
                'Значение_Type'=>'Edm.String','Значение'=>$participant]];
        }
        throw new RuntimeException('Unexpected OData lookup');
    };
};
$from=['IsActive'=>true,'IsTest'=>false,'Inn'=>$seller['inn'],'Kpp'=>$seller['kpp'],
    'FnsParticipantId'=>'2BE-seller','Boxes'=>[['BoxId'=>$senderBox]]];
$to=['IsActive'=>true,'IsTest'=>false,'Inn'=>$storedDetails['buyerDetails']['inn'],'Kpp'=>'321654987',
    'FnsParticipantId'=>'2BE-buyer','Boxes'=>[['BoxId'=>strtoupper($recipientBox).'@diadoc.ru']]];
$makeDiadoc=static function(array $recipient,string $status='IsMyCounteragent') use ($from,$senderBox,$recipientId): Closure {
    return static function(string $path,array $params) use ($from,$recipient,$status,$senderBox,$recipientId): array {
        if ($path==='/GetOrganization') {
            if ($params===['fnsParticipantId'=>$from['FnsParticipantId']]) return $from;
            check_draft($params===['fnsParticipantId'=>$recipient['FnsParticipantId']],'Exact recipient participant identifier');
            return $recipient;
        }
        check_draft($path==='/V3/GetCounteragent'
            && $params===['myBoxId'=>integration_diadoc_id($senderBox),'counteragentBoxId'=>$recipientId],
            'Check relationship with exact boxes');
        return ['CurrentStatus'=>$status];
    };
};
$route=trip_billing_draft_edo_route($storedDetails,$seller,$senderBox,$makeRead(),$makeDiadoc($to));
check_draft($route===['box'=>$recipientId,'sender'=>'2BE-seller','recipient'=>'2BE-buyer'],'Default buyer route with different roaming KPP');
$contractParty=array_replace($to,['FnsParticipantId'=>'2BE-contract']);
$route=trip_billing_draft_edo_route($storedDetails,$seller,$senderBox,$makeRead('2BE-contract',200),$makeDiadoc($contractParty));
check_draft($route['recipient']==='2BE-contract','Specific contract route takes priority');
foreach ([
    [$makeRead(null,403),$makeDiadoc($to)],
    [$makeRead('wrong value',200),$makeDiadoc($to)],
    [$makeRead(),$makeDiadoc(array_replace($to,['Inn'=>'0000000000']))],
    [$makeRead(),$makeDiadoc(array_replace($to,['IsActive'=>false]))],
    [$makeRead(),$makeDiadoc(array_replace($to,['IsTest'=>true]))],
    [$makeRead(),$makeDiadoc(array_replace($to,['Boxes'=>[['BoxId'=>$senderBox],['BoxId'=>$recipientBox]]]))],
    [$makeRead(),$makeDiadoc($to,'IsInvitedByMe')],
] as [$read,$diadoc]) {
    try {
        trip_billing_draft_edo_route($storedDetails,$seller,$senderBox,$read,$diadoc);
        throw new RuntimeException('Unexpected acceptance of an unconfirmed recipient');
    } catch (ApiError $error) { check_draft($error->httpStatus===409,'Unconfirmed recipient stopped before any draft write'); }
}
$payload=trip_billing_draft_pair_payload($senderBox,$sent,$recipientId);
check_draft($payload===['FromBoxId'=>$senderBox,'IsDraft'=>true,'StrictDraftValidation'=>true,'DocumentAttachments'=>$sent,
    'ToBoxId'=>$recipientId],'The unsigned draft is addressed to the verified box');
check_draft(!array_key_exists('ToBoxId',trip_billing_draft_pair_payload($senderBox,$sent,null)),'Old retries keep the original request');
$legacyDraft=['IsDraft'=>true,'FromBoxId'=>$senderBox];
$addressedDraft=$legacyDraft+['ToBoxId'=>$recipientBox];
check_draft(trip_billing_demo_diadoc_clean_draft($legacyDraft,$senderBox),'Pre-existing unaddressed draft');
check_draft(trip_billing_demo_diadoc_clean_draft($addressedDraft,$senderBox,$recipientId),'Verified addressed draft');
check_draft(!trip_billing_demo_diadoc_clean_draft($addressedDraft,$senderBox),'Old approval cannot remove an addressed draft');
check_draft(!trip_billing_demo_diadoc_clean_draft($legacyDraft,$senderBox,$recipientId),'Missing recipient cannot match');
check_draft(!trip_billing_demo_diadoc_clean_draft(array_replace($addressedDraft,['ToBoxId'=>$senderBox]),$senderBox,$recipientId),
    'Changed recipient cannot match');
check_draft(!trip_billing_demo_diadoc_clean_draft($addressedDraft+['DraftIsTransformedToMessageIdList'=>['message']],$senderBox,$recipientId),
    'A dispatched draft remains ineligible');
echo "Offline recipient and draft address tests OK\n";

$pdfEntityId='00000000-0000-4000-8000-000000000011';
$titleEntityId='00000000-0000-4000-8000-000000000012';
$messageId='00000000-0000-4000-8000-000000000013';
$grounds='Договор №ТЕСТ/1 от 02.01.2026';
$groundField=['Key'=>'Grounds','Value'=>$grounds];
$pdfInfo=['TypeNamedId'=>'ProformaInvoice','Metadata'=>[$groundField],
    'InitialDocumentIds'=>[['MessageId'=>$messageId,'EntityId'=>$titleEntityId]]];
$providerDraft=$addressedDraft+['MessageId'=>$messageId,'Entities'=>[
    ['EntityType'=>'Attachment','EntityId'=>$titleEntityId,'FileName'=>'title.xml','TypeNamedId'=>'UniversalTransferDocument'],
    ['EntityType'=>'Attachment','EntityId'=>$pdfEntityId,'FileName'=>'Счёт.pdf','TypeNamedId'=>'ProformaInvoice','DocumentInfo'=>$pdfInfo],
]];
$expected=['sha256'=>hash('sha256',$contents['invoice']),'xmlHash'=>hash('sha256',$contents['title']),
    'recipientBox'=>$recipientId,'grounds'=>$grounds];
$query=['boxId'=>$senderBox,'messageId'=>$messageId];
$contentReads=0;
$readContent=static function(array $params) use (&$contentReads,$pdfEntityId,$titleEntityId,$contents): string {
    $contentReads++;
    return match ($params['entityId']) {
        $pdfEntityId=>$contents['invoice'],
        $titleEntityId=>$contents['title'],
        default=>throw new RuntimeException('Unexpected attachment'),
    };
};
check_draft(trip_billing_check_pair('offline',$query,$providerDraft,$expected,$readContent) && $contentReads===2,
    'Provider confirmed the addressed pair, grounds, link and both file contents');
foreach ([
    ['Metadata'=>[]],
    ['Metadata'=>[['Key'=>'Grounds','Value'=>'Другой договор']]],
    ['Metadata'=>[$groundField,$groundField]],
    ['InitialDocumentIds'=>[]],
    ['InitialDocumentIds'=>[['MessageId'=>$messageId,'EntityId'=>$pdfEntityId]]],
    ['InitialDocumentIds'=>[['MessageId'=>$operation,'EntityId'=>$titleEntityId]]],
] as $change) {
    $edited=$providerDraft;
    $edited['Entities'][1]['DocumentInfo']=array_replace($pdfInfo,$change);
    check_draft(!trip_billing_check_pair('offline',$query,$edited,$expected,$readContent) && $contentReads===2,
        'Changed, missing or ambiguous detail blocks write confirmation and removal');
}
$legacyPair=$providerDraft;
unset($legacyPair['ToBoxId'],$legacyPair['Entities'][1]['DocumentInfo']);
check_draft(trip_billing_check_pair('offline',$query,$legacyPair,
    array_diff_key($expected,['recipientBox'=>true,'grounds'=>true]),$readContent) && $contentReads===4,
    'Existing unaddressed pair retains its original checks');
echo "Offline provider confirmation checks OK\n";

$addressedSnapshot=trip_billing_addressed_snapshot($senderBox,$recipientId,$grounds,str_repeat('b',64),
    $contents['title'],$contents['invoice']);
check_draft(($addressedSnapshot['box']??null)!==$senderBox,'The previous release rejects a new snapshot at its sender check');
check_draft(trip_billing_diadoc_snapshot_box($addressedSnapshot)===$senderBox,'The addressed sender survives a safe application update');
check_draft(trip_billing_demo_diadoc_pdf_ready($draft,['demoDraft'=>$addressedSnapshot]),'The supported release opens the addressed PDF');
check_draft(trip_billing_diadoc_snapshot_box($addressedSnapshot+['box'=>$senderBox])===null,'Ambiguous layouts cannot be reused');
$incompleteSnapshot=$addressedSnapshot+['box'=>$senderBox];
unset($incompleteSnapshot['recipientBox']);
check_draft(trip_billing_diadoc_snapshot_box($incompleteSnapshot)===null,'A new snapshot missing its recipient cannot be retried as legacy');
check_draft(trip_billing_diadoc_snapshot_box(['box'=>$senderBox])===$senderBox,'Legacy snapshots keep their sender');
echo "Offline addressed snapshot compatibility checks OK\n";
