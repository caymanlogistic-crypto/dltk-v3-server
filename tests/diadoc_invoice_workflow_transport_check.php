<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceWorkflowTransport.php';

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
$request=static function(string $path,array $parameters,?array $body) use (&$calls,&$remote,&$actions,&$history,&$invalidPatch,
    $box,$message,$entity,$requestId,$department): array {
    $calls[]=[$path,$parameters,$body];
    return match ($path) {
        '/V5/GetDocflows'=>['Documents'=>[$remote]],
        '/GetDocumentActions'=>['Actions'=>array_map(static fn(string $type): array=>['Type'=>$type],$actions)],
        '/GetDocumentHistory'=>['Items'=>$history],
        '/V4/PostMessagePatch'=>['MessageId'=>$message,'Entities'=>[[
            'EntityId'=>$requestId,'ParentEntityId'=>$invalidPatch ? $box : $entity,
            'ResolutionRequestInfo'=>['RequestType'=>'SignatureRequest','Target'=>['DepartmentId'=>$department]],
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
$actions=['ConfirmReceiptOfTitle'];
$current=diadoc_invoice_workflow_remote_prepare($row,'sign',null,'operation-6',$config,$request);
check_workflow_transport($current['outcome']==='manual_required' && !$current['signed'] && !$current['receiptSigned']
    && $current['receiptConfirmed'] && $current['internallyApproved'],'Universal receipt and internal approval do not prove a signature');
$remote['Docflow']['Titles'][0]['ParticipantDocflows'][0]['Receipt']['ReceiptAttachment']=['Signature'=>$primary];
$current=diadoc_invoice_workflow_remote_inspect($row,$config,$request);
check_workflow_transport($current['receiptSigned'] && !$current['signed'],'A verified legacy receipt is reported separately from the invoice signature');

echo "Diadoc invoice workflow transport tests passed.\n";
