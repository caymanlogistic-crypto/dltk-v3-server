<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceWorkflowTransport.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceWorkflowSync.php';
require_once __DIR__.'/../tools/diadoc-invoice-workflow-preflight.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';

function check_workflow_transport(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$box='11111111-1111-1111-1111-111111111111';
$message='22222222-2222-2222-2222-222222222222';
$entity='33333333-3333-3333-3333-333333333333';
$department='44444444-4444-4444-4444-444444444444';
$user='55555555-5555-5555-5555-555555555555';
$signatureId='66666666-6666-6666-6666-666666666666';
$supplier='77777777-7777-7777-7777-777777777777';
$requestId='88888888-8888-8888-8888-888888888888';
$row=['box_id'=>integration_diadoc_id($box),'message_id'=>integration_diadoc_id($message),
    'entity_id'=>integration_diadoc_id($entity),'document_type'=>'Nonformalized'];
$config=['DIADOC_INVOICE_WORKFLOW_ENABLED'=>'1','DIADOC_INVOICE_WORKFLOW_TARGET_DEPARTMENT_ID'=>$department];
$identity=['MessageId'=>$message,'EntityId'=>$entity];
$participant=['Type'=>'Recipient','IsCurrentBox'=>true,'BoxId'=>integration_diadoc_id($box).'@diadoc.ru'];
$primary=['Cms'=>['EntityId'=>$signatureId],'SignerBoxId'=>$box,'SignerDepartmentId'=>$department,'IsValid'=>true];
$flow=['Titles'=>[['TitleIndex'=>0,'Author'=>['IsCurrentBox'=>false,'Type'=>'Sender','BoxId'=>$supplier],
    'AuthorSigning'=>['Status'=>'TitleAuthorStatusSigned','IsFinished'=>true,'Title'=>['Signature'=>$primary]],
    'ParticipantDocflows'=>[['Participant'=>$participant,
        'Response'=>['Status'=>'TitleParticipantResponseStatusWaiting','IsFinished'=>false]]]]]];
$remote=['DocumentId'=>$identity,'DocumentInfo'=>['DocumentDirection'=>'Inbound','MessageType'=>'Letter','IsDeleted'=>false,
    'FullVersion'=>['TypeNamedId'=>'Nonformalized']],'Docflow'=>$flow];
$actions=['RequestPrimarySignature','RejectParticipantTitleSigning','RequestRevocation'];
$calls=[];
$invalidPatch=false;
$history=[];
$initialDocument=[];
$request=static function(string $path,array $parameters,?array $body) use (&$calls,&$remote,&$actions,&$history,&$invalidPatch,
    &$initialDocument,$box,$message,$entity,$requestId,$department): array {
    $calls[]=[$path,$parameters,$body];
    return match ($path) {
        '/V5/GetDocflows'=>['Documents'=>[$remote]],
        '/GetDocumentActions'=>['Actions'=>array_map(static fn(mixed $action): array=>is_array($action) ? $action : ['Type'=>$action],$actions)],
        '/GetDocumentHistory'=>['Items'=>$history],
        '/V3/GetDocument'=>$initialDocument,
        '/V4/PostMessagePatch'=>['MessageId'=>$message,'Entities'=>[[
            'EntityId'=>$requestId,'ParentEntityId'=>$invalidPatch ? $box : $entity,
            'Labels'=>$body['ResolutionRequests'][0]['Labels']??[],
            'ResolutionRequestInfo'=>['RequestType'=>$body['ResolutionRequests'][0]['Type'],'Target'=>['DepartmentId'=>$department]],
        ]]],
        default=>throw new RuntimeException('Unexpected fixture request: '.$path),
    };
};

$disabled=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-1',[],$request);
check_workflow_transport($disabled['outcome']==='disabled' && !$calls,'A disabled transport performs no requests');
$inspection=diadoc_invoice_workflow_remote_inspect($row,$config,$request);
check_workflow_transport($inspection['state']==='ready' && !$inspection['signed'],'Seller signature and waiting do not count as a buyer signature');
$first=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-1',$config,$request,$inspection);
$second=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-1',$config,$request);
$third=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-2',$config,$request);
$posts=array_values(array_filter($calls,static fn(array $call): bool=>$call[0]==='/V4/PostMessagePatch'));
check_workflow_transport($first['outcome']==='requested' && $first['evidence']['requestId']===integration_diadoc_id($requestId)
    && $first['operationId']===$second['operationId'] && $first['operationId']!==$third['operationId']
    && $posts[0]===$posts[1] && $calls[2][0]==='/V4/PostMessagePatch'
    && $posts[0][2]===['BoxId'=>$box,'MessageId'=>$message,'ResolutionRequests'=>[[
        'InitialDocumentId'=>$entity,'Type'=>'SignatureRequest','TargetDepartmentId'=>$department,
    ]]],'A retry reuses the operation key and the inspected request targets only the configured accounting department');
check_workflow_transport($calls[0]===['/V5/GetDocflows',['boxId'=>$box],['Requests'=>[[
    'DocumentId'=>$identity,'InjectEntityContent'=>false,
]]]] && $calls[1]===['/GetDocumentActions',['boxId'=>$box,'messageId'=>$message,'entityId'=>$entity],null],
    'Reads use the documented paths, the same source identity and skip binary content');

$invalidPatch=true;
try {
    diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-3',$config,$request);
    throw new RuntimeException('A patch for another entity cannot confirm the handoff');
} catch (IntegrationServiceError $error) { check_workflow_transport($error->kind==='response','Unexpected failure'); }
$invalidPatch=false;

$calls=[];
$remote['Docflow']['Resolution']=['ResolutionStatus'=>'PrimarySignatureRequested','IsFinished'=>false,'CurrentResolutionEntityId'=>$requestId,
    'ResolutionEntities'=>['Requests'=>[['Entity'=>['EntityId'=>$requestId],'RequestType'=>'SignatureRequest','Target'=>['DepartmentId'=>$department]]]]];
$pending=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-1',$config,$request);
check_workflow_transport($pending['outcome']==='requested' && !$pending['signed'] && count($calls)===2,
    'An observed open request for the target is recognised without another write');
$remote['Docflow']['Resolution']['ResolutionEntities']['Requests'][0]['Target']['DepartmentId']=$supplier;
$blocked=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-1',$config,$request);
check_workflow_transport($blocked['outcome']==='unsupported' && count($calls)===4,'A request for another target is not reused or overwritten');
$remote['Docflow']['Resolution']['ResolutionStatus']='ApprovementRequested';
$remote['Docflow']['Resolution']['ResolutionEntities']['Requests'][0]['RequestType']='ApprovementRequest';
$blocked=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-1',$config,$request);
check_workflow_transport($blocked['outcome']==='unsupported' && !$blocked['canRequestAccounting'] && count($calls)===6,
    'An existing approval request must be resolved before requesting a primary signature');

$remote['Docflow']=$flow;
$response=&$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Response'];
$response=['Status'=>'TitleParticipantResponseStatusVerifying','IsFinished'=>false,'Signature'=>$primary];
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$config,$request)['signed'],'Pending verification is not a signature');
$response=['Status'=>'TitleParticipantResponseStatusSigned','IsFinished'=>true,'Signature'=>$primary];
check_workflow_transport(diadoc_invoice_workflow_remote_inspect($row,$config,$request)['signed'],'A verified signature by the accounting department qualifies');
$response['Signature']['SignerDepartmentId']=$supplier;
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$config,$request)['signed'],'A different signing department does not qualify');
$response['Signature']=$primary;
$userConfig=['DIADOC_INVOICE_WORKFLOW_ENABLED'=>'1','DIADOC_INVOICE_WORKFLOW_TARGET_USER_ID'=>$user];
$history=[['Type'=>'Signed','Author'=>['UserId'=>$user],'Payload'=>['Signed'=>['Signature'=>['Cms'=>['EntityId'=>$supplier]]+$primary]]]];
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$userConfig,$request)['signed'],'Another history signature does not establish signer identity');
$history[0]['Payload']['Signed']['Signature']=$primary;
check_workflow_transport(diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-2',$userConfig,$request)['outcome']==='already_signed',
    'The matching signer and CMS ID in document history prove the configured person signed');
$namedTarget=['TargetUserId'=>$user];
$signedProof=diadoc_invoice_workflow_sync_accounting_proof(diadoc_invoice_workflow_remote_inspect($row,$userConfig,$request));
check_workflow_transport(diadoc_incoming_invoice_primary_signature_proved($signedProof,$namedTarget)
    && !diadoc_incoming_invoice_primary_signature_proved($signedProof,['TargetUserId'=>$supplier]),
    'Only the verified named primary signer can prove the accounting handoff');
$response=['Status'=>'TitleParticipantResponseStatusWaiting','IsFinished'=>false];
$remote['Docflow']['Resolution']=['ResolutionStatus'=>'PrimarySignatureRequested','IsFinished'=>false,'CurrentResolutionEntityId'=>$requestId,
    'ResolutionEntities'=>['Requests'=>[['Entity'=>['EntityId'=>$requestId],'RequestType'=>'SignatureRequest','Target'=>['UserId'=>$user]]]]];
$requestProof=diadoc_invoice_workflow_sync_accounting_proof(diadoc_invoice_workflow_remote_inspect($row,$userConfig,$request));
check_workflow_transport(diadoc_incoming_invoice_primary_signature_proved($requestProof,$namedTarget)
    && !diadoc_incoming_invoice_primary_signature_proved($requestProof,['TargetUserId'=>$supplier]),
    'A primary request is confirmed only for the recipient read from the matching resolution');

$oldRecord=['state'=>'operation_failed','last_action'=>'prepare','approved_at'=>null,'accepted_at'=>null];
$oldPayload=['documents'=>[$row]];
$oldOperation=['operation'=>'prepare','state'=>'failed','payload'=>wjson($oldPayload),
    'result'=>wjson([['outcome'=>'unsupported']])];
$newRules=['DIADOC_INCOMING_INVOICE_WORKFLOW_V2'=>'1']+$config;
foreach (['queued','awaiting_diadoc','processing','confirmed'] as $oldState) {
    foreach ([$oldPayload,$oldPayload+['accountingTarget'=>$namedTarget,'dispatch'=>[false]]] as $oldTransportPayload) {
        $blocked=diadoc_invoice_workflow_sync_result(['state'=>$oldState]+$oldOperation,$oldTransportPayload,$newRules,
            static fn(): array=>throw new RuntimeException('Legacy preparation must not submit or retry during migration'));
        check_workflow_transport($blocked===[['outcome'=>'legacy_package_held']],
            'All legacy prepare states are held before Diadoc transport under the new rules');
    }
}
check_workflow_transport(!diadoc_incoming_invoice_legacy_preparation_requires_hold($oldOperation,
    $oldPayload+['incomingInvoiceV2'=>true],$newRules), 'The migration guard leaves the normal V2 transport to its full-package check');
check_workflow_transport(diadoc_incoming_invoice_initial_preparation_failed($oldRecord,$oldOperation)
    && !diadoc_incoming_invoice_initial_preparation_failed(['approved_at'=>'2026-12-10']+$oldRecord,$oldOperation)
    && !diadoc_incoming_invoice_initial_preparation_failed(['last_action'=>'approve']+$oldRecord,$oldOperation)
    && !diadoc_incoming_invoice_initial_preparation_failed($oldRecord,
        ['payload'=>wjson($oldPayload+['dispatch'=>[]])]+$oldOperation),
    'A fresh decision is permitted only for an unsupported legacy preparation with no dispatch or prior approval');
$held=['result'=>'[]','payload'=>wjson($oldPayload+['legacyPackageDispatchBlocked'=>true])]+$oldOperation;
check_workflow_transport(diadoc_incoming_invoice_initial_preparation_failed($oldRecord,$held)
    && !diadoc_incoming_invoice_initial_preparation_failed($oldRecord,
        ['payload'=>wjson($oldPayload+['legacyPackageDispatchBlocked'=>true,'dispatch'=>[false]])]+$held),
    'Only a held legacy operation with no dispatch evidence can resume from a newly verified package');
$storedPayload=$oldPayload+['accountingTarget'=>$namedTarget,'dispatch'=>[]];
$storedOperation=['result'=>wjson([$requestProof])]+$oldOperation;
$stored=diadoc_incoming_invoice_saved_preparation($storedOperation,$storedPayload);
$scope=['documents'=>[$row],'primaryRequired'=>true];
$calls=[];
$observed=diadoc_incoming_invoice_inspect_saved_preparation($stored,$config,$request);
check_workflow_transport(array_column($observed,'outcome')===['requested']
    && array_column($calls,0)===['/V5/GetDocflows','/GetDocumentActions']
    && diadoc_incoming_invoice_observed_signature_results($scope,$observed)!==null,
    'An observed prior request uses only lookups and retains the previously saved recipient');
$agreed=['last_action'=>'approve','decided_by'=>8,'decided_at'=>'2026-12-10','approved_at'=>'2026-12-10']+$oldRecord;
$withObservation=['payload'=>wjson(['recoveryObservation'=>$observed]+$storedPayload)]+$storedOperation;
check_workflow_transport(diadoc_incoming_invoice_recovery_list_kind($oldRecord,$oldOperation)==='unsent'
    && diadoc_incoming_invoice_recovery_list_status('unsent','complete')['status']==='Можно согласовать'
    && diadoc_incoming_invoice_recovery_list_status('unsent',null)['stage']==='employee_review'
    && diadoc_incoming_invoice_recovery_list_kind($agreed,$withObservation)==='agreed_previous'
    && diadoc_incoming_invoice_recovery_list_status('agreed_previous','waiting_closing')['status']==='Согласован · Ожидает УПД или акт'
    && diadoc_incoming_invoice_recovery_list_status('agreed_previous','waiting_closing')['nextStep']==='После поступления сверьте комплект.'
    && diadoc_incoming_invoice_recovery_list_kind($agreed,
        ['payload'=>wjson(['recoveryObservation'=>[['outcome'=>'unavailable']]]+$storedPayload)]+$storedOperation)===null,
    'Actionable list status requires strict preparation, current advice for a full package and a readable historical request');
$inactive=['outcome'=>'request_inactive','evidence'=>['matchedDocument'=>diadoc_invoice_workflow_remote_document($row),
    'resolutionStatus'=>'ApprovementRequested']];
$oldReceipt=['payload'=>wjson(['dispatch'=>[true],
    'documents'=>[['document_type'=>'XmlProformaInvoice']+$row]]+$storedPayload),'result'=>wjson([$inactive])]+$oldOperation;
$previous=diadoc_incoming_invoice_recovery_list_status('previous_receipt','waiting_closing');
check_workflow_transport(diadoc_incoming_invoice_recovery_list_kind($oldRecord,$oldReceipt)==='previous_receipt'
    && diadoc_incoming_invoice_recovery_list_kind($agreed,$oldReceipt)==='agreed_previous_receipt'
    && $previous['stage']==='waiting_closing' && $previous['status']==='Ожидает УПД или акт'
    && $previous['nextStep']==='После получения документа сверьте прежнее поручение в Диадоке.'
    && diadoc_incoming_invoice_recovery_list_status('agreed_previous_receipt','waiting_closing')['status']
        ==='Согласован · Ожидает УПД или акт'
    && diadoc_incoming_invoice_recovery_list_status('previous_receipt','complete')['stage']==='diadoc_attention'
    && diadoc_incoming_invoice_recovery_list_kind($agreed,['payload'=>wjson(['dispatch'=>[false]]+$storedPayload)]+$oldReceipt)
        ==='check_previous'
    && diadoc_incoming_invoice_recovery_list_kind($agreed,['operation'=>'revoke']+$oldReceipt)===null,
    'An observed old receipt request remains distinct from signature and revocation failures');
$idle=['issue'=>'Нет суммы простоя в рейсе','supplement'=>'idle','incomingMinor'=>240000,'trip'=>220];
check_workflow_transport(
    diadoc_incoming_invoice_previous_receipt_wait_reason($previous['nextStep'],['lines'=>[
        ['trip'=>217,'supplement'=>'idle','issue'=>null,'incomingMinor'=>210000],
        $idle,
        ['trip'=>221,'issue'=>'ИНН перевозчика не совпадает']+$idle,
    ]])===$previous['nextStep'].' Сверьте простой по рейсу №220. В счёте указано '.workspace_trip_amount_label(240000).' ₽.'
    && diadoc_incoming_invoice_previous_receipt_wait_reason($previous['nextStep'],[])===$previous['nextStep'],
    'Only an actual missing idle rate on a matched trip adds a diagnostic amount to the old receipt message');
$calls=[];
$uncertain=diadoc_incoming_invoice_saved_preparation(['result'=>wjson([['outcome'=>'sending']])]+$oldOperation,
    $oldPayload+['dispatch'=>[false],'accountingTarget'=>$namedTarget,'legacyPackageDispatchBlocked'=>true]);
check_workflow_transport($uncertain!==null
    && array_column(diadoc_incoming_invoice_inspect_saved_preparation($uncertain,$config,$request),'outcome')===['requested']
    && array_column($calls,0)===['/V5/GetDocflows','/GetDocumentActions'],
    'A legacy dispatch with a lost response permits only reads for the historical target and document recorded before the call');
$remote['Docflow']['Resolution']['CurrentResolutionEntityId']=$supplier;
$remote['Docflow']['Resolution']['ResolutionEntities']['Requests'][0]['Entity']['EntityId']=$supplier;
$replaced=diadoc_incoming_invoice_inspect_saved_preparation($stored,$config,$request);
check_workflow_transport(array_column($replaced,'outcome')===['unconfirmed']
    && diadoc_incoming_invoice_observed_signature_results($scope,$replaced)===null
    && diadoc_incoming_invoice_observed_signature_results($scope,array_map(static fn(array $proof): array=>
        ['completionKind'=>'receipt_signature']+$proof,$observed))===null,
    'A different request and a receipt request cannot confirm the prior primary submission');
check_workflow_transport(str_contains(diadoc_incoming_invoice_recovery_reason(
    ['recoveryObservation'=>[['outcome'=>'unavailable']]]),'не удалось прочитать'),
    'An unavailable response is shown separately from an unconfirmed request');
unset($response);

$remote['Docflow']=$flow;
$calls=[];
$reject=diadoc_invoice_workflow_remote_prepare($row,'reject','Неверная сумма.','operation-4',$config,$request);
$revoke=diadoc_invoice_workflow_remote_prepare($row,'revoke','Неверный документ.','operation-5',$config,$request);
check_workflow_transport($reject['outcome']==='manual_required' && $revoke['outcome']==='manual_required'
    && !$reject['rejected'] && !$revoke['revoked'] && $reject['reason']==='Неверная сумма.' && count($calls)===4,
    'Rejection and revocation preparation preserve the reason and never post or sign');
$rejectWithoutReason=diadoc_invoice_workflow_remote_prepare($row,'reject',null,'operation-4',$config,$request);
$revokeWithoutReason=diadoc_invoice_workflow_remote_prepare($row,'revoke',null,'operation-5',$config,$request);
check_workflow_transport($rejectWithoutReason['outcome']==='reason_required' && $revokeWithoutReason['outcome']==='manual_required',
    'Rejection prompts for a reason while revocation can proceed without a comment');
$operation=['operation'=>'revoke','idempotency_key'=>'revoke-1'];
$payload=['documents'=>[$row],'reason'=>null];
$revocationConfig=['DIADOC_INVOICE_WORKFLOW_ENABLED'=>'1'];
$calls=[];
$result=diadoc_invoice_workflow_sync_result($operation,$payload,$revocationConfig,$request)[0];
check_workflow_transport($result['outcome']==='manual_required' && $result['documentUrl']===
    "https://diadoc.kontur.ru/{$box}/Document/Show?letterId={$message}&documentId={$entity}"
    && array_column($calls,0)===['/V5/GetDocflows'],
    'Explicit revocation selects the exact source document without selecting refusal, posting or needing a signature recipient');
$actions=['RejectParticipantTitleSigning'];
check_workflow_transport(diadoc_invoice_workflow_sync_result($operation,$payload,$revocationConfig,$request)[0]['outcome']==='manual_required',
    'An available signature refusal cannot substitute for revocation, which remains a separate manual step');
$actions=['RequestRevocation','RejectParticipantTitleSigning'];
$remote['Docflow']['Revocation']=['RevocationStatus'=>'RevocationIsRequestedByMe','IsFinished'=>false];
check_workflow_transport(diadoc_invoice_workflow_sync_result($operation,$payload,$revocationConfig,$request)[0]['outcome']==='revocation_requested',
    'An already sent proposal remains pending until Diadoc confirms revocation');
$remote['Docflow']['Revocation']=['RevocationStatus'=>'RevocationRejected','IsFinished'=>true];
check_workflow_transport(diadoc_invoice_workflow_sync_result($operation,$payload,$revocationConfig,$request)[0]['outcome']==='revocation_declined',
    'A declined revocation is distinguishable from either a pending proposal or a signature refusal');
unset($remote['Docflow']['Revocation']);
$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Response']=['Status'=>'TitleParticipantResponseStatusSignatureRejected','IsFinished'=>true];
check_workflow_transport(diadoc_invoice_workflow_remote_prepare($row,'reject','Неверная сумма.','operation-4',$config,$request)['outcome']==='rejected',
    'An observed external refusal completes the reject operation');
$remote['Docflow']['Revocation']=['RevocationStatus'=>'RequestsMyRevocation','IsFinished'=>false];
$actions=['SignRevocationRequestByEndParticipant'];
$revoke=diadoc_invoice_workflow_remote_prepare($row,'revoke','Неверный документ.','operation-5',$config,$request);
check_workflow_transport($revoke['outcome']==='manual_required' && $revoke['revocationRequested'] && !$revoke['revoked'],
    'A proposal alone cannot complete revocation');
$remote['Docflow']['Revocation']=['RevocationStatus'=>'RevocationAccepted','IsFinished'=>true];
check_workflow_transport(diadoc_invoice_workflow_remote_prepare($row,'revoke','Неверный документ.','operation-5',$config,$request)['outcome']==='revoked',
    'Completed external revocation is tracked separately');

$row['document_type']='XmlProformaInvoice';
$remote['DocumentInfo']['FullVersion']['TypeNamedId']='XmlProformaInvoice';
$remote['Docflow']=$flow;
$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Response']=['Status'=>'TitleParticipantResponseStatusNotAcceptable','IsFinished'=>true];
$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Receipt']=['Status'=>'Finished','IsFinished'=>true,
    'UniversalMessage'=>['IsFinished'=>true]];
$remote['Docflow']['Resolution']=['ResolutionStatus'=>'Approved','IsFinished'=>true];
$confirmReceipt=['Type'=>'ConfirmReceiptOfTitle','Payload'=>['ConfirmReceiptOfTitle'=>['TitleIndex'=>0]]];
$actions=[$confirmReceipt];
$current=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-6',$config,$request);
check_workflow_transport($current['outcome']==='unsupported' && $current['state']==='receipt_unverified'
    && $current['receiptOnly'] && !$current['signed'] && !$current['receiptSigned'] && !$current['accountingSigned']
    && $current['receiptConfirmed'] && $current['internallyApproved'],'Universal receipt and internal approval do not prove a signature');
$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Receipt']['ReceiptAttachment']=['Signature'=>$primary];
$current=diadoc_invoice_workflow_remote_inspect($row,$config,$request);
check_workflow_transport($current['receiptSigned'] && $current['accountingSigned'] && !$current['signed']
    && $current['completionKind']==='receipt_signature' && $current['state']==='receipt_signed',
    'A verified receipt signed by the accounting department qualifies independently of the invoice signature');
check_workflow_transport(!diadoc_incoming_invoice_primary_signature_proved(
    diadoc_invoice_workflow_sync_accounting_proof($current),$namedTarget),
    'Receipt evidence alone cannot prove primary signature for a named user');
$nonformalizedUpd=array_replace($row,['document_type'=>'Nonformalized']);
$remote['DocumentInfo']['FullVersion']['TypeNamedId']='Nonformalized';
$onlyReceiptScope=diadoc_incoming_invoice_signature_scope([$nonformalizedUpd],
    [['kind'=>'upd','transport'=>$nonformalizedUpd]]);
$onlyReceipt=diadoc_invoice_workflow_sync_result(['operation'=>'prepare','workflow_state'=>'approved'],
    ['incomingInvoiceV2'=>true,'documents'=>[$nonformalizedUpd]],$config,$request,signatureScope:$onlyReceiptScope);
check_workflow_transport(array_column($onlyReceipt,'outcome')===['request_inactive'],
    'An approved Nonformalized UPD cannot complete on a signed receipt');
$remote['DocumentInfo']['FullVersion']['TypeNamedId']='XmlProformaInvoice';
$receipt=&$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Receipt'];
$receipt['ReceiptAttachment']['Signature']['SignerDepartmentId']=$supplier;
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$config,$request)['receiptSigned'],
    'A finished receipt with a signature from a different department does not qualify');
$receipt['ReceiptAttachment']['Signature']=$primary;
$receipt['ReceiptAttachment']['Signature']['SignerBoxId']=$supplier;
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$config,$request)['receiptSigned'],
    'A signature from a different box does not qualify');
$receipt['ReceiptAttachment']['Signature']=$primary;
$receipt['ReceiptAttachment']['Signature']['IsValid']=false;
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$config,$request)['receiptSigned'],
    'An invalid signature does not qualify');
$receipt['ReceiptAttachment']['Signature']=$primary;
$history=[['Type'=>'ReceiptSent','Author'=>['UserId'=>$supplier],'Payload'=>['ReceiptSent'=>['Receipt'=>['Signature'=>$primary]]]]];
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$userConfig,$request)['receiptSigned'],
    'The exact receipt signature by a different user does not match the designated accountant');
$history[0]['Author']['UserId']=$user;
$history[0]['Payload']['ReceiptSent']['Receipt']['Signature']['Cms']['EntityId']=$supplier;
check_workflow_transport(!diadoc_invoice_workflow_remote_inspect($row,$userConfig,$request)['receiptSigned'],
    'A different receipt sent by the accountant does not prove the signature of this receipt');
$history[0]['Payload']['ReceiptSent']['Receipt']['Signature']=$primary;
$namedReceipt=diadoc_invoice_workflow_remote_inspect($row,$userConfig,$request);
check_workflow_transport($namedReceipt['accountingSigned'],
    'A matching ReceiptSent event links the exact CMS ID to the designated accountant');
check_workflow_transport(!diadoc_incoming_invoice_primary_signature_proved(
    diadoc_invoice_workflow_sync_accounting_proof($namedReceipt),$namedTarget),
    'Even the designated accountant’s valid receipt is separate from the primary document signature');
$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Response']=['Status'=>'TitleParticipantResponseStatusWaiting','IsFinished'=>false];
$bilateral=diadoc_invoice_workflow_remote_inspect($row,$config,$request);
check_workflow_transport($bilateral['receiptSigned'] && !$bilateral['receiptOnly'] && !$bilateral['accountingSigned'],
    'A signed receipt does not replace a required response signature');

$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Response']=['Status'=>'TitleParticipantResponseStatusNotAcceptable','IsFinished'=>true];
$receipt=['Status'=>'HaveToCreateReceipt','IsFinished'=>false];
unset($receipt);
$calls=[];
$manual=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
check_workflow_transport($manual['outcome']==='receipt_manual_required' && !$manual['canRequestAccounting']
    && $manual['completionKind']==='receipt_signature' && $manual['accountingTarget']===['TargetDepartmentId'=>$department]
    && count($calls)===2,'A receipt action without approval permission is handed off manually');
$actions=[$confirmReceipt,'RequestApprovement'];
$firstTask=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
$retryTask=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
$receiptPosts=array_values(array_filter($calls,static fn(array $call): bool=>$call[0]==='/V4/PostMessagePatch'));
check_workflow_transport($firstTask['outcome']==='requested' && $firstTask['canRequestAccounting']
    && $firstTask['completionKind']==='receipt_signature' && !$firstTask['accountingSigned']
    && count($receiptPosts)===2 && $receiptPosts[0]===$receiptPosts[1]
    && $firstTask['operationId']===$retryTask['operationId']
    && $receiptPosts[0][2]['ResolutionRequests'][0]['Type']==='ApprovementRequest'
    && $receiptPosts[0][2]['ResolutionRequests'][0]['Labels']===[DIADOC_INVOICE_RECEIPT_TASK_LABEL]
    && str_contains($receiptPosts[0][2]['ResolutionRequests'][0]['Comment'],'Подпишите извещение'),
    'The internal receipt task is addressed, idempotent and contains neither a primary signature request nor a receipt submission');
$calls=[];
$remote['Docflow']['Resolution']=['ResolutionStatus'=>'ApprovementRequested','IsFinished'=>false,'CurrentResolutionEntityId'=>$requestId,
    'ResolutionEntities'=>['Requests'=>[['Entity'=>['EntityId'=>$requestId,'Labels'=>[DIADOC_INVOICE_RECEIPT_TASK_LABEL]],
        'RequestType'=>'ApprovementRequest','Target'=>['DepartmentId'=>$department]]]]];
$existing=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
check_workflow_transport($existing['outcome']==='requested' && $existing['requestedForTarget'] && count($calls)===2 && !$existing['accountingSigned'],
    'An active marked accounting task is recognised without another write');
$remote['Docflow']['Resolution']['ResolutionStatus']='Approved';
$remote['Docflow']['Resolution']['IsFinished']=true;
$remote['Docflow']['Resolution']['CurrentResolutionEntityId']=$supplier;
$remote['Docflow']['Resolution']['ResolutionEntities']['Resolutions']=[['Entity'=>['EntityId'=>$supplier],'ResolutionRequestId'=>$requestId]];
$approved=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
check_workflow_transport($approved['outcome']==='requested' && $approved['internallyApproved'] && !$approved['accountingSigned'] && count($calls)===4,
    'Completing internal approval is auditable but does not replace the required receipt signature');
$remote['Docflow']['Resolution']['ResolutionStatus']='ApprovementRequested';
$remote['Docflow']['Resolution']['IsFinished']=false;
$remote['Docflow']['Resolution']['CurrentResolutionEntityId']=$requestId;
$remote['Docflow']['Resolution']['ResolutionEntities']['Requests'][0]['Entity']['Labels']=[];
$unrelated=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
check_workflow_transport($unrelated['outcome']==='receipt_manual_required' && !$unrelated['requestedForTarget'] && count($calls)===6,
    'Another internal approval is not reported as the receipt task and is not overwritten');
$actions=[['Type'=>'ConfirmReceiptOfTitle','Payload'=>['ConfirmReceiptOfTitle'=>['TitleIndex'=>1]]],'RequestApprovement'];
$remote['Docflow']['Resolution']=[];
$otherTitle=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'receipt-1',$config,$request);
check_workflow_transport($otherTitle['outcome']==='receipt_manual_required' && !$otherTitle['canRequestAccounting'],
    'A receipt action for a different title does not allow an automated handoff');
$row['document_type']='Nonformalized';
$remote['DocumentInfo']['FullVersion']['TypeNamedId']='Nonformalized';
unset($remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Response']);
$initialDocument=$identity+['RecipientResponseStatus'=>'RecipientResponseStatusNotAcceptable'];
$generic=diadoc_invoice_workflow_remote_inspect($row,$config,$request);
check_workflow_transport($generic['receiptOnly'] && $calls[array_key_last($calls)][0]==='/V3/GetDocument',
    'The documented recipient response field identifies nonformalized documents without a response node');

$calls=[];
$reader=diadoc_invoice_workflow_preflight_reader('synthetic-token',static function(string $token,string $path,array $parameters,?array $body) use ($request): array {
    check_workflow_transport($token==='synthetic-token','The read-only wrapper uses the injected cached token');
    return $request($path,$parameters,$body);
});
foreach ([['/V4/PostMessagePatch',[]],['/V3/GetDocument',null],['/GetDocumentActions',[]],['/V5/GetDocflows',null]] as [$path,$body]) {
    try {
        $reader($path,[],$body);
        throw new RuntimeException('Request unexpectedly allowed in preflight: '.$path);
    } catch (LogicException) {}
}
check_workflow_transport(!$calls,'No denied preflight request reaches the transport');
$preflight=diadoc_invoice_workflow_preflight([$row],$config,$reader);
check_workflow_transport($preflight===['ready'=>false,'documents'=>[['item'=>1,'receiptOnly'=>false,'ready'=>false,'status'=>'receipt_mode_unconfirmed']]]
    && array_column($calls,0)===['/V5/GetDocflows','/GetDocumentActions'],
    'Ambiguous receipt mode remains unresolved under the preflight allowlist');
$row['document_type']='XmlProformaInvoice';
$remote['DocumentInfo']['FullVersion']['TypeNamedId']='XmlProformaInvoice';
$actions=[$confirmReceipt,'RequestApprovement'];
$calls=[];
$preflight=diadoc_invoice_workflow_preflight([$row],$config,$reader);
check_workflow_transport($preflight===['ready'=>true,'documents'=>[['item'=>1,'receiptOnly'=>true,'ready'=>true,'status'=>'can_request_accounting']]]
    && array_column($calls,0)===['/V5/GetDocflows','/GetDocumentActions'],
    'A ready packet reports only the slot and decision and never posts a request');
check_workflow_transport(diadoc_invoice_workflow_preflight_documents(['documents'=>[$row]])===[$row]
    && diadoc_invoice_workflow_preflight_documents(['documents'=>[$row,$row]])===[],
    'The manifest must contain unique valid source documents');
$otherMessage=array_replace($row,['message_id'=>$supplier]);
$requestCount=count($calls);
check_workflow_transport(diadoc_invoice_workflow_preflight([$row,$otherMessage],$config,$reader)
    ===['ready'=>false,'documents'=>[],'status'=>'manual_cross_message'] && count($calls)===$requestCount,
    'Preflight must not clear a package that cannot be sent in one patch');

$registerEntity='99999999-9999-9999-9999-999999999999';
$registerRequestId='aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$register=diadoc_invoice_workflow_remote_document(array_replace($row,['entity_id'=>$registerEntity]));
$registerInspection=$generic;
$registerInspection['evidence']['matchedDocument']=$register;
$entries=[
    7=>['document'=>$register,'inspection'=>$registerInspection,'receipt'=>true,'comment'=>'Подпишите извещение.'],
    2=>['document'=>diadoc_invoice_workflow_remote_document($row),'inspection'=>$inspection,'receipt'=>false,'comment'=>'Проверьте счёт.'],
];
$packetCalls=[];
$packetResponse='full';
$packetRequest=static function(string $path,array $parameters,?array $body) use (
    &$packetCalls,&$packetResponse,$entity,$requestId,$registerRequestId,$department
): array {
    $packetCalls[]=[$path,$parameters,$body];
    check_workflow_transport($path==='/V4/PostMessagePatch','Only one patch may write a packet');
    $entities=[];
    foreach ($body['ResolutionRequests'] as $entry) {
        $isInvoice=$entry['InitialDocumentId']===$entity;
        if (!$isInvoice && $packetResponse==='partial') continue;
        $entities[]=[
            'EntityId'=>$isInvoice || $packetResponse==='duplicate-id' ? $requestId : $registerRequestId,
            'ParentEntityId'=>$entry['InitialDocumentId'],
            'Labels'=>$packetResponse==='no-label' ? [] : ($entry['Labels']??[]),
            'ResolutionRequestInfo'=>['RequestType'=>$entry['Type'],'Target'=>['DepartmentId'=>$department]
                +($packetResponse==='wrong-target' ? ['UserId'=>$registerRequestId] : [])],
        ];
    }
    return ['MessageId'=>$body['MessageId'],'Entities'=>array_reverse($entities)];
};
$accountingTarget=['TargetDepartmentId'=>$department];
$packet=diadoc_invoice_workflow_remote_send_packet($entries,$accountingTarget,'kit-1',$packetRequest);
check_workflow_transport(count($packetCalls)===1 && array_keys($packet)===[7,2]
    && $packet[7]['outcome']==='requested' && $packet[7]['completionKind']==='receipt_signature'
    && $packet[7]['evidence']['requestId']===integration_diadoc_id($registerRequestId)
    && $packet[2]['outcome']==='requested' && $packet[2]['evidence']['requestId']===integration_diadoc_id($requestId)
    && $packet[7]['operationId']===$packet[2]['operationId']
    && $packetCalls[0][2]===['BoxId'=>$box,'MessageId'=>$message,'ResolutionRequests'=>[
        ['InitialDocumentId'=>$entity,'Type'=>'SignatureRequest','TargetDepartmentId'=>$department,'Comment'=>'Проверьте счёт.'],
        ['InitialDocumentId'=>$registerEntity,'Type'=>'ApprovementRequest','TargetDepartmentId'=>$department,
            'Comment'=>'Подпишите извещение.','Labels'=>[DIADOC_INVOICE_RECEIPT_TASK_LABEL]],
    ]],'One patch submits both actionable documents and matches responses by document, target and action');
$reordered=diadoc_invoice_workflow_remote_send_packet(array_reverse($entries,true),$accountingTarget,'kit-1',$packetRequest);
$changed=$entries;
$changed[7]['comment']='Проверьте реестр и подпишите извещение.';
$edited=diadoc_invoice_workflow_remote_send_packet($changed,$accountingTarget,'kit-1',$packetRequest);
$newOperation=diadoc_invoice_workflow_remote_send_packet($entries,$accountingTarget,'kit-2',$packetRequest);
check_workflow_transport(array_keys($reordered)===[2,7] && $packetCalls[0]===$packetCalls[1]
    && $packet[7]['operationId']!==$edited[7]['operationId'] && $packet[7]['operationId']!==$newOperation[7]['operationId'],
    'The staged key and complete payload determine the operation ID independently of entry order');

$mixed=$entries;
$mixed[7]['document']['messageId']=$supplier;
$mixed[7]['inspection']['evidence']['matchedDocument']=$mixed[7]['document'];
$differentBox=$entries;
$differentBox[7]['document']['boxId']=$supplier;
$differentBox[7]['inspection']['evidence']['matchedDocument']=$differentBox[7]['document'];
$duplicate=$entries;
$duplicate[7]['document']['entityId']=integration_diadoc_id($entity);
$packetCalls=[];
foreach ([$mixed,$differentBox,$duplicate] as $invalidEntries) {
    try {
        diadoc_invoice_workflow_remote_send_packet($invalidEntries,$accountingTarget,'kit-3',$packetRequest);
        throw new RuntimeException('An invalid packet must fail before POST');
    } catch (IntegrationServiceError $error) {
        check_workflow_transport($error->kind==='invoice_packet' && !$packetCalls,'No write for documents from different messages or boxes or duplicates');
    }
}
foreach (['partial','no-label','duplicate-id','wrong-target'] as $packetResponse) {
    try {
        diadoc_invoice_workflow_remote_send_packet($entries,$accountingTarget,'kit-4',$packetRequest);
        throw new RuntimeException('Incomplete evidence must fail the whole packet');
    } catch (IntegrationServiceError $error) {
        check_workflow_transport($error->kind==='response','Only a full set of exact unique confirmations proves a successful handoff');
    }
}
check_workflow_transport(count($packetCalls)===4 && $packetCalls[0]===$packetCalls[3],
    'Unconfirmed responses never trigger a second patch and replay uses the same operation ID and payload');

$actMessage='bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
$actEntity='cccccccc-cccc-cccc-cccc-cccccccccccc';
$kitRows=[
    array_replace($row,['document_type'=>'Nonformalized']),
    array_replace($row,['entity_id'=>$registerEntity,'document_type'=>'Nonformalized']),
    array_replace($row,['message_id'=>$actMessage,'entity_id'=>$actEntity,'document_type'=>'Nonformalized']),
];
$kitPatches=$kitVisible=[];
$kitUnavailable=null;
$kitTypes=[];
$kitFailedMessage=null;
$kitPartialMessage=null;
$kitRequest=static function(string $path,array $parameters,?array $body) use (
    &$kitPatches,&$kitVisible,&$kitUnavailable,&$kitTypes,&$kitFailedMessage,&$kitPartialMessage,$flow,$department
): array {
    if ($path==='/GetDocumentActions') {
        return ['Actions'=>in_array($parameters['entityId'],(array)$kitUnavailable,true) ? [] : [['Type'=>'RequestPrimarySignature']]];
    }
    if ($path==='/V5/GetDocflows') {
        $identity=$body['Requests'][0]['DocumentId'];
        $doc=['DocumentId'=>$identity,'DocumentInfo'=>['DocumentDirection'=>'Inbound','MessageType'=>'Letter','IsDeleted'=>false,
            'FullVersion'=>['TypeNamedId'=>$kitTypes[$identity['EntityId']]??'Nonformalized']],'Docflow'=>$flow];
        $visible=$kitVisible[$identity['EntityId']]??null;
        if ($visible!==null) $doc['Docflow']['Resolution']=['ResolutionStatus'=>'PrimarySignatureRequested','IsFinished'=>false,
            'CurrentResolutionEntityId'=>$visible,'ResolutionEntities'=>['Requests'=>[['Entity'=>['EntityId'=>$visible],
                'RequestType'=>'SignatureRequest','Target'=>['DepartmentId'=>$department]]]]];
        return ['Documents'=>[$doc]];
    }
    check_workflow_transport($path==='/V4/PostMessagePatch','Only PostMessagePatch can mutate a fixture kit');
    $kitPatches[]=[$parameters,$body];
    if ($body['MessageId']===$kitFailedMessage) throw new IntegrationServiceError('network','Synthetic loss before remote commit');
    $entities=[];
    foreach ($body['ResolutionRequests'] as $entry) {
        $initial=$entry['InitialDocumentId'];
        $requestId=diadoc_invoice_workflow_remote_guid(substr(hash('sha256','request/'.$initial),0,32));
        $kitVisible[$initial]=$requestId;
        $entities[]=['EntityId'=>$requestId,'ParentEntityId'=>$initial,
            'ResolutionRequestInfo'=>['RequestType'=>$entry['Type'],'Target'=>['DepartmentId'=>$department]]];
        if ($body['MessageId']===$kitPartialMessage) break;
    }
    return ['MessageId'=>$body['MessageId'],'Entities'=>$entities];
};
$kitOperation=['idempotency_key'=>'incoming-kit-operation','result'=>'[]'];
$kitPayload=['incomingInvoiceV2'=>true,'documents'=>$kitRows];
$runKit=static function() use (&$kitOperation,&$kitPayload,$config,$kitRequest): array {
    $inspections=array_map(static fn(array $row): array=>diadoc_invoice_workflow_remote_inspect($row,$config,$kitRequest),
        $kitPayload['documents']);
    return diadoc_incoming_invoice_send_signatures($kitOperation,$kitPayload,$inspections,$config,$kitRequest,
        static function(array $progress,array $next) use (&$kitOperation,&$kitPayload): void {
            $kitOperation['result']=wjson(array_filter($progress));
            $kitPayload=json_decode(wjson($next),true,64,JSON_THROW_ON_ERROR);
        });
};
$kitUnavailable=$actEntity;
check_workflow_transport(array_column($runKit(),'outcome')===['manual_required'] && !$kitPatches,
    'An unavailable document in the second message prevents writes to the whole kit');
$kitUnavailable=null;
$kitFailedMessage=$actMessage;
try {
    $runKit();
    throw new RuntimeException('An unavailable second message must leave the kit pending');
} catch (IntegrationServiceError $error) { check_workflow_transport($error->kind==='network','Unexpected fixture error'); }
$saved=json_decode($kitOperation['result'],true,64,JSON_THROW_ON_ERROR);
check_workflow_transport(count($kitPatches)===2 && count($kitPatches[0][1]['ResolutionRequests'])===2
    && $kitPatches[0][1]['MessageId']===$message && $kitPatches[1][1]['MessageId']===$actMessage
    && array_column($saved,'outcome')===['requested','requested'] && count($kitPayload['signaturePackets'])===2,
    'The first message is grouped and confirmed, and there is no confirmation for the failed second message');
$kitFailedMessage=null;
$final=$runKit();
check_workflow_transport(count($kitPatches)===3 && $kitPatches[1]===$kitPatches[2]
    && array_column($final,'outcome')===['requested','requested','requested'],
    'The restart sees the confirmed first message and retries only the second with the exact same operation ID and body');
check_workflow_transport(array_column($runKit(),'outcome')===['requested','requested','requested'] && count($kitPatches)===3,
    'A fully confirmed kit performs only reads');
unset($kitVisible[$entity]);
check_workflow_transport(array_column($runKit(),'outcome')===['request_inactive'] && count($kitPatches)===3,
    'A previously confirmed request that disappears requires review and is never recreated');

$kitOperation['result']='[]';
$kitPayload=['incomingInvoiceV2'=>true,'documents'=>$kitRows];
$kitPatches=$kitVisible=[];
$kitPartialMessage=$message;
try {
    $runKit();
    throw new RuntimeException('A partial response must not be accepted');
} catch (IntegrationServiceError $error) { check_workflow_transport($error->kind==='response','Unexpected fixture error'); }
$kitPartialMessage=null;
$partial=$runKit();
check_workflow_transport(count($kitPatches)===2 && $kitPatches[1][1]['MessageId']===$actMessage
    && in_array('request_unconfirmed',array_column($partial,'outcome'),true),
    'An incomplete same-message response is polled without generating a different patch while the other message can proceed');
$kitVisible[$registerEntity]=$registerRequestId;
check_workflow_transport(array_column($runKit(),'outcome')===['requested','requested','requested'] && count($kitPatches)===2,
    'A delayed exact readback closes the remaining gap without another POST');

$kitPatches=[];
$kitVisible=[$entity=>$requestId];
$oldTargetResults=diadoc_invoice_workflow_sync_result(['operation'=>'prepare','workflow_state'=>'prepare_pending'],
    ['incomingInvoiceV2'=>true,'documents'=>[$kitRows[0],$kitRows[2]]],$config,$kitRequest,observePreparation:true);
check_workflow_transport(array_column($oldTargetResults,'outcome')===['requested','manual_required'] && !$kitPatches,
    'A partly dispatched V2 kit can still observe its previous recipient without writing tasks after a signer change');

// Keep the full source packet, but do not require signatures for its ancillary files.
$updEntity='dddddddd-dddd-dddd-dddd-dddddddddddd';
$updRow=array_replace($kitRows[0],['entity_id'=>$updEntity]);
$mixedRows=[...$kitRows,$updRow];
$kitUnavailable=[$entity,$registerEntity,$actEntity];
$kitVisible=$kitPatches=[];
$kitOperation=['operation'=>'prepare','workflow_state'=>'prepare_pending','idempotency_key'=>'upd-with-optionals','result'=>'[]'];
$kitPayload=['incomingInvoiceV2'=>true,'documents'=>$mixedRows];
$checkedClosings=[['kind'=>'act','transport'=>$kitRows[2]],['kind'=>'upd','transport'=>$updRow]];
$signatureScope=diadoc_incoming_invoice_signature_scope($mixedRows,$checkedClosings);
check_workflow_transport(array_keys($signatureScope['documents'])===[3] && $signatureScope['primaryRequired']
    && diadoc_incoming_invoice_required_signatures($checkedClosings)===array_slice($checkedClosings,1,1,true),
    'A verified Nonformalized UPD controls scope for transport and accounting proof');
$onlyAct=diadoc_incoming_invoice_signature_scope([$kitRows[2]],[$checkedClosings[0]]);
check_workflow_transport($onlyAct===['documents'=>[$kitRows[2]],'primaryRequired'=>false]
    && diadoc_incoming_invoice_signature_scope($kitRows,$checkedClosings)===null,
    'An act-only package retains act signing and a missing required UPD cannot fall back to the act');
$expectedAct=diadoc_incoming_invoice_transport_key($kitRows[2]);
check_workflow_transport(diadoc_incoming_invoice_signature_package_reason([$expectedAct=>'act'],
    [$checkedClosings[1]],[$updRow],'current',false,null)!==null
    && diadoc_incoming_invoice_signature_package_reason([],[],[],'current',false,null)!==null,
    'A known but missing act original and a package without a closing still block preparation');
$runScoped=static function() use (&$kitOperation,&$kitPayload,$config,$kitRequest,$signatureScope): array {
    $primaryRequired=$signatureScope['primaryRequired'];
    $inspections=array_map(static fn(array $row): array=>diadoc_invoice_workflow_remote_inspect(
        $row,$config,$kitRequest,requirePrimarySignature:$primaryRequired),$signatureScope['documents']);
    return diadoc_incoming_invoice_send_signatures($kitOperation,$kitPayload,$inspections,$config,$kitRequest,
        static function(array $progress,array $next) use (&$kitOperation,&$kitPayload): void {
            $kitOperation['result']=wjson(array_filter($progress));
            $kitPayload=$next;
        },$primaryRequired);
};
$sent=$runScoped();
check_workflow_transport(array_keys($sent)===[3] && $sent[3]['outcome']==='requested' && count($kitPatches)===1
    && array_column($kitPatches[0][1]['ResolutionRequests'],'InitialDocumentId')===[$updEntity]
    && $kitPayload['documents']===$mixedRows,
    'Optional unavailable documents do not block dispatch and remain part of the originals');
check_workflow_transport(array_column($runScoped(),'outcome')===['requested'] && count($kitPatches)===1,
    'Confirmed UPD is not sent again');

$updIdentity=diadoc_invoice_workflow_remote_document($updRow);
ksort($updIdentity); // MySQL JSON may return a different object key order.
foreach (['signed','requested'] as $oldOutcome) {
    $kitOperation['result']=wjson([3=>['outcome'=>$oldOutcome,'completionKind'=>'receipt_signature',
        'evidence'=>['matchedDocument'=>$updIdentity]]]);
    $kitPayload=['incomingInvoiceV2'=>true,'documents'=>$mixedRows];
    $kitVisible=$kitPatches=[];
    $sent=$runScoped();
    check_workflow_transport(array_column($sent,'outcome')===['requested']
        && array_column($sent,'completionKind')===['document_signature'] && count($kitPatches)===1
        && array_column($kitPatches[0][1]['ResolutionRequests'],'Type')===['SignatureRequest'],
        'A saved receipt does not mask an available primary UPD signature request');
}
$kitVisible=$kitPatches=[];
$kitPayload=['incomingInvoiceV2'=>true,'documents'=>$mixedRows];
$approvedReceipt=array_replace($kitOperation,['state'=>'confirmed','workflow_state'=>'approved','result'=>wjson([
    3=>['outcome'=>'requested','completionKind'=>'receipt_signature','evidence'=>['matchedDocument'=>$updIdentity]],
])]);
foreach ([1,2] as $poll) {
    $observed=diadoc_invoice_workflow_sync_result($approvedReceipt,$kitPayload,$config,$kitRequest,
        signatureScope:$signatureScope);
    check_workflow_transport(array_keys($observed)===[3] && $observed[3]['outcome']==='primary_signature_pending'
        && !$kitPatches,'An approved receipt-only UPD waits for its primary signature on poll '.$poll);
    $approvedReceipt['result']=wjson($observed);
}
$kitVisible[$updEntity]=$requestId;
$observed=diadoc_invoice_workflow_sync_result($approvedReceipt,$kitPayload,$config,$kitRequest,
    signatureScope:$signatureScope);
check_workflow_transport(array_column($observed,'outcome')===['requested']
    && array_column($observed,'completionKind')===['document_signature'] && !$kitPatches,
    'An approved receipt-only UPD accepts a later confirmed primary signature request without posting');
$approvedReceipt['result']=wjson($observed);
$kitVisible=[];
$observed=diadoc_invoice_workflow_sync_result($approvedReceipt,$kitPayload,$config,$kitRequest,
    signatureScope:$signatureScope);
check_workflow_transport(array_column($observed,'outcome')===['request_inactive'] && !$kitPatches,
    'An approved UPD still fails if its previously confirmed primary request disappears');

$kitOperation['result']=wjson([3=>['outcome'=>'requested','completionKind'=>'document_signature',
    'evidence'=>['matchedDocument'=>$updIdentity]]]);
$kitPayload=['incomingInvoiceV2'=>true,'documents'=>$mixedRows];
$kitVisible=$kitPatches=[];
check_workflow_transport(array_column($runScoped(),'outcome')===['request_inactive'] && !$kitPatches,
    'A previously confirmed primary UPD request is never recreated when it disappears');

$kitOperation['result']='[]';
$kitPayload=['incomingInvoiceV2'=>true,'documents'=>$mixedRows];
$kitVisible=$kitPatches=[];
$kitUnavailable=$updEntity;
$blocked=$runScoped();
check_workflow_transport(array_column($blocked,'outcome')===['manual_required'] && !$kitPatches,
    'No action for the UPD itself still blocks dispatch');
$legacyRows=$mixedRows;
$legacyRows[3]['document_type']=$kitTypes[$updEntity]='UniversalTransferDocument';
$legacyBlocked=diadoc_invoice_workflow_sync_result($kitOperation,['documents'=>$legacyRows],$config,$kitRequest);
check_workflow_transport(array_column($legacyBlocked,'outcome')===['manual_required'] && !$kitPatches,
    'Legacy uses the formalized UPD rather than demanding optional actions');
$kitTypes[$updEntity]='Nonformalized';
$kitUnavailable=$entity;
$legacyRows=[$kitRows[0],$kitRows[1]];
$legacyRows[0]['document_type']=$kitTypes[$entity]='ProformaInvoice';
$originalError=diadoc_invoice_workflow_sync_result($kitOperation,['documents'=>$legacyRows],$config,$kitRequest);
check_workflow_transport(array_column($originalError,'outcome')===['unsupported'] && !$kitPatches
    && $originalError[0]['message']==='Для одного из документов комплекта Диадок не предложил подпись или извещение. Проверьте состояние всего комплекта в Диадоке.',
    'The saved legacy invoice and register reproduce the original message without a POST');
unset($kitTypes[$entity]);
$legacyWithoutUpd=diadoc_invoice_workflow_sync_result($kitOperation,['documents'=>$kitRows],$config,$kitRequest);
check_workflow_transport(array_values(array_column($legacyWithoutUpd,'outcome'))===['manual_required'] && !$kitPatches,
    'A legacy package without a proved UPD keeps its original safeguards');

// A retry cannot reissue a previously attempted mixed patch with a smaller body.
$kitUnavailable=null;
$oldMixed=static fn(array $row): string=>hash('sha256',wjson(array_map('integration_diadoc_id',
    array_values(diadoc_invoice_workflow_remote_document($row)))));
$kitPayload['signaturePackets']=['previous-packet'=>[$oldMixed($mixedRows[0])=>false,$oldMixed($updRow)=>false]];
$kitPayload['dispatch']=[$oldMixed($mixedRows[0])=>true,$oldMixed($updRow)=>true];
check_workflow_transport(array_column($runScoped(),'outcome')===['request_unconfirmed'] && !$kitPatches,
    'An old mixed attempt is observed without creating a different patch');
$kitVisible[$updEntity]=$requestId;
$approvedOperation=['operation'=>'prepare','workflow_state'=>'approved'];
$observed=diadoc_invoice_workflow_sync_result($approvedOperation,$kitPayload,$config,$kitRequest,false,$signatureScope);
check_workflow_transport(array_keys($observed)===[3] && $observed[3]['outcome']==='requested' && !$kitPatches,
    'Approved readback accepts UPD proof and ignores missing optional confirmation');
$kitTypes=[];

$revokeTaskCalls=[];
$loseTaskResponse=true;
$revokeActions=['RequestRevocation','RequestApprovement'];
$revokeTransport=static function(string $path,array $parameters,?array $body) use (
    &$revokeTaskCalls,&$loseTaskResponse,&$revokeActions,$requestId,$user
): array {
    if ($path==='/GetDocumentActions') return ['Actions'=>array_map(static fn(string $type): array=>['Type'=>$type],$revokeActions)];
    check_workflow_transport($path==='/V4/PostMessagePatch','Only an internal task can be written by the fixture');
    $revokeTaskCalls[]=[$parameters,$body];
    if ($loseTaskResponse) throw new IntegrationServiceError('network','Synthetic loss before task confirmation');
    $entry=$body['ResolutionRequests'][0];
    return ['MessageId'=>$body['MessageId'],'Entities'=>[['EntityId'=>$requestId,'ParentEntityId'=>$entry['InitialDocumentId'],
        'Labels'=>$entry['Labels'],'ResolutionRequestInfo'=>['RequestType'=>$entry['Type'],'Target'=>['UserId'=>$user]]]]];
};
$revokePayload=['documents'=>[$kitRows[0]],'incomingInvoiceV2'=>true,'reason'=>str_repeat('Договор закрыт. ',90)];
$revokeFlows=[[]];
$waiting=['outcome'=>'manual_required'];
$sent=['outcome'=>'revocation_requested'];
$revokeResults=[$waiting];
$targetUser=['TargetUserId'=>$user];
$runRevoke=static function() use (&$revokePayload,&$revokeFlows,&$revokeResults,&$targetUser,$revokeTransport): array {
    return diadoc_incoming_invoice_revocation_tasks(['idempotency_key'=>'fixture-revoke'],
        $revokePayload,$revokeFlows,$revokeResults,$targetUser,$revokeTransport,
        static function(array $progress,array $next) use (&$revokePayload): void {
            $revokePayload=json_decode(wjson($next),true,64,JSON_THROW_ON_ERROR);
        });
};
$revokeFlows[0]['Resolution']=['ResolutionStatus'=>'PrimarySignatureRequested','IsFinished'=>false];
$blockedBySignature=$runRevoke();
check_workflow_transport($blockedBySignature[0]['outcome']==='manual_required'
    && str_contains($blockedBySignature[0]['message'],'активное поручение') && !$revokeTaskCalls,
    'An active request for signature is not overwritten and keeps a safe Diadoc handoff');
$revokeFlows=[[]];
try {
    $runRevoke();
    throw new RuntimeException('An uncertain task must remain retryable');
} catch (IntegrationServiceError $error) { check_workflow_transport($error->kind==='network','Unexpected fixture error'); }
$loseTaskResponse=false;
$revokePayload['reason']='Synthetic replacement after the attempted dispatch';
$task=$runRevoke();
check_workflow_transport(str_contains($revokeTaskCalls[0][1]['ResolutionRequests'][0]['Comment'],'Причина: Договор закрыт.')
    && mb_strlen($revokeTaskCalls[0][1]['ResolutionRequests'][0]['Comment'])===500,
    'The original reason is included up to the API field limit and remains pinned for retries');
check_workflow_transport(count($revokeTaskCalls)===2 && $revokeTaskCalls[0]===$revokeTaskCalls[1]
    && $revokeTaskCalls[0][1]['ResolutionRequests'][0]['TargetUserId']===$user
    && $revokeTaskCalls[0][1]['ResolutionRequests'][0]['Labels']===[DIADOC_INVOICE_REVOCATION_TASK_LABEL]
    && $task[0]['outcome']==='manual_required' && isset($task[0]['evidence']['revocationTaskId']),
    'Task retry is idempotent and only creates an internal named task while cancellation remains pending');
$observed=['ResolutionStatus'=>'ApprovementRequested','IsFinished'=>false,'CurrentResolutionEntityId'=>$requestId,
    'ResolutionEntities'=>['Requests'=>[['Entity'=>['EntityId'=>$requestId,'ParentEntityId'=>$entity,
        'Labels'=>[DIADOC_INVOICE_REVOCATION_TASK_LABEL]],'RequestType'=>'ApprovementRequest','Target'=>['UserId'=>$user]]]]];
$revokeFlows[0]['Resolution']=$observed;
check_workflow_transport(isset($runRevoke()[0]['evidence']['revocationTaskId']) && count($revokeTaskCalls)===2,
    'An observed task with the intended document, direction and recipient performs no further writes');
unset($revokeFlows[0]['Resolution']['ResolutionEntities']['Requests'][0]['Entity']['ParentEntityId']);
check_workflow_transport(isset($runRevoke()[0]['evidence']['revocationTaskId']) && count($revokeTaskCalls)===2,
    'A task without an explicit parent in V5 inherits the verified document scope of its docflow');
$revokeFlows[0]['Resolution']['ResolutionEntities']['Requests'][0]['Entity']['ParentEntityId']=$registerEntity;
check_workflow_transport(!isset($runRevoke()[0]['evidence']['revocationTaskId']) && count($revokeTaskCalls)===2,
    'A task for a different parent cannot confirm the handoff');

$revokePayload['documents'][]=$kitRows[2];
$revokeResults=[$sent,$waiting];
$revokeFlows=[[],[]];
$targetUser=['TargetUserId'=>$supplier];
check_workflow_transport(count($runRevoke())===2 && count($revokeTaskCalls)===2,
    'A changed configuration must not send a revocation task to a different person');
$targetUser=['TargetUserId'=>$user];
$revokeActions=['RequestRevocation'];
check_workflow_transport(count($runRevoke())===2 && count($revokeTaskCalls)===2,
    'A document with no approvement action retains the ordinary Diadoc route');
$revokeActions=['RequestRevocation','RequestApprovement'];
$late=$runRevoke();
check_workflow_transport(count($revokeTaskCalls)===3 && $revokeTaskCalls[2][1]['MessageId']===$actMessage
    && $revokeTaskCalls[2][0]!==$revokeTaskCalls[0][0] && array_column($late,'outcome')===['revocation_requested','manual_required'],
    'A late closing receives its own task; the sent invoice revocation is preserved');
$expectedRevocationPackage=['closings'=>[['transport'=>$kitRows[2]]]];
check_workflow_transport(!diadoc_incoming_invoice_revocation_has_closings(['documents'=>[$kitRows[0]]],$expectedRevocationPackage)
    && diadoc_incoming_invoice_revocation_has_closings($revokePayload,$expectedRevocationPackage),
    'Known closing documents missing from the transport package cannot be treated as sent');

$configForElla=['DIADOC_INCOMING_INVOICE_SIGNER_USER_ID'=>$user,'DIADOC_INVOICE_WORKFLOW_TARGET_USER_ID'=>$supplier,
    'DIADOC_INVOICE_WORKFLOW_TARGET_DEPARTMENT_ID'=>$department];
check_workflow_transport(diadoc_incoming_invoice_signer_target($configForElla)===['TargetUserId'=>$user]
    && diadoc_incoming_invoice_signer_target(['DIADOC_INVOICE_WORKFLOW_TARGET_USER_ID'=>$supplier])===[],
    'V2 uses the designated signer and never inherits an unrelated legacy employee or department');
$confirmedInvoice=['outcome'=>'revocation_requested','evidence'=>['revocationStatus'=>'RevocationIsRequestedByMe',
    'document'=>array_reverse(diadoc_invoice_workflow_remote_document($kitRows[0]),true)]];
$archiveOperation=['operation'=>'revoke','workflow_state'=>'revoked','idempotency_key'=>'fixture-external-revoke',
    'result'=>wjson([$confirmedInvoice])];
$revokePayload=['documents'=>[$kitRows[0],$kitRows[2]],'incomingInvoiceV2'=>true];
$freshReads=[];
$revokeResults=diadoc_invoice_workflow_sync_result($archiveOperation,$revokePayload,[],
    static function(string $path,array $parameters,?array $body) use (&$freshReads,$actEntity): array {
        $identity=$body['Requests'][0]['DocumentId'];
        $freshReads[]=$identity['EntityId'];
        check_workflow_transport($path==='/V5/GetDocflows' && $identity['EntityId']===$actEntity,
            'Only the late act needs a fresh read');
        return ['Documents'=>[['DocumentId'=>$identity,'DocumentInfo'=>['DocumentDirection'=>'Inbound','MessageType'=>'Letter',
            'IsDeleted'=>false,'FullVersion'=>['TypeNamedId'=>'Nonformalized']],'Docflow'=>['Titles'=>[]]]]];
    });
$revokeFlows=[[],[]];
$revokeTaskCalls=[];
$newTasks=$runRevoke();
check_workflow_transport($freshReads===[$actEntity] && $newTasks[0]===$confirmedInvoice && count($revokeTaskCalls)===1
    && $revokeTaskCalls[0][1]['MessageId']===$actMessage,
    'A late act never reposts a task for the invoice when its earlier manual dispatch is evidenced in storage');
$confirmedAct=['outcome'=>'revoked','evidence'=>['revocationStatus'=>'RevocationAccepted',
    'document'=>diadoc_invoice_workflow_remote_document($kitRows[2])]];
$rollbackRetry=['workflow_state'=>'revoke_pending','result'=>wjson([$confirmedInvoice,$confirmedAct])]+$archiveOperation;
check_workflow_transport(diadoc_invoice_workflow_sync_result($rollbackRetry,$revokePayload,[],
    static fn(): array=>throw new RuntimeException('Unexpected Diadoc request during local rollback retry'))
    ===[$confirmedInvoice,$confirmedAct], 'Saved cancellation evidence permits a local retry without contacting Diadoc');

echo "Diadoc invoice workflow transport tests passed.\n";
