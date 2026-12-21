<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationDiadoc.php';

const DIADOC_INVOICE_RECEIPT_TASK_LABEL='dltk-receipt';
const DIADOC_INVOICE_REVOCATION_TASK_LABEL='dltk-invoice-revoke';

function diadoc_invoice_workflow_remote_inspect(
    array $row,?array $config=null,?callable $request=null,bool $readDocumentFallback=true,
    bool $requirePrimarySignature=false
): array {
    $config??=runtime_config();
    $result=['state'=>'disabled','signed'=>false,'receiptSigned'=>false,'receiptConfirmed'=>false,
        'receiptOnly'=>false,'receiptActionAvailable'=>false,'receiptModeUnconfirmed'=>false,'canRequestAccounting'=>false,
        'accountingSigned'=>false,'completionKind'=>null,
        'internallyApproved'=>false,'rejected'=>false,'revoked'=>false,'revocationRequested'=>false,
        'signatureRequestPending'=>false,'requestedForTarget'=>false,
        'actions'=>[],'evidence'=>[],'message'=>'Обмен поручениями по счетам Диадока отключён.'];
    if (($config['DIADOC_INVOICE_WORKFLOW_ENABLED']??null)!=='1') return $result;

    $document=diadoc_invoice_workflow_remote_document($row);
    $result['documentUrl']=diadoc_invoice_workflow_document_url($document);
    $request??=diadoc_invoice_workflow_remote_requester();
    $remote=diadoc_invoice_workflow_remote_docflow($row,$document,$request);
    $flow=$remote['Docflow'];
    $actionResponse=$request('/GetDocumentActions',$document,null);
    $actions=$actionResponse['Actions']??[];
    if (!is_array($actions)) throw new IntegrationServiceError('response','Диадок не вернул доступные действия документа.');
    $result['actions']=array_values(array_filter(array_column($actions,'Type'),'is_string'));
    foreach ($actions as $action) {
        if (($action['Type']??null)==='ConfirmReceiptOfTitle' && ($action['Payload']['ConfirmReceiptOfTitle']['TitleIndex']??null)===0) {
            $result['receiptActionAvailable']=true;
        }
    }
    $result['evidence']['matchedDocument']=$document;
    $resolution=$flow['Resolution']??[];
    $revision=$resolution['ResolutionStatus']??null;
    $result['internallyApproved']=$revision==='Approved' && ($resolution['IsFinished']??false)===true;
    $result['signatureRequestPending']=in_array($revision,
        ['PrimarySignatureRequested','ApprovementRequested','ApprovementSignatureRequested','ActionsRequested'],true)
        && ($resolution['IsFinished']??null)===false;
    $revocation=$flow['Revocation']??[];
    $revocationStatus=$revocation['RevocationStatus']??null;
    $result['revoked']=$revocationStatus==='RevocationAccepted' && ($revocation['IsFinished']??false)===true;
    $result['revocationRequested']=in_array($revocationStatus,['RevocationIsRequestedByMe','RequestsMyRevocation'],true);
    $result['evidence']['resolutionStatus']=$revision;
    $result['evidence']['revocationStatus']=$revocationStatus;
    $result['evidence']['lastEventId']=integration_diadoc_id($remote['LastEvent']['EventId']??null);

    $firstTitleReceipt=[];
    $hasPrimaryResponse=false;
    $noPrimaryResponse=false;
    foreach ($flow['Titles'] as $title) {
        $titleIndex=$title['TitleIndex']??null;
        if ($titleIndex>0 && diadoc_invoice_workflow_remote_own_participant($title['Author']??[],$document)) {
            $hasPrimaryResponse=true;
            $author=$title['AuthorSigning']??[];
            if (($author['Status']??null)==='TitleAuthorStatusSigned' && ($author['IsFinished']??false)===true) {
                diadoc_invoice_workflow_remote_record_signature($result,$author['Title']['Signature']??[],$document);
            }
        }
        foreach ($title['ParticipantDocflows']??[] as $participant) {
            if (!diadoc_invoice_workflow_remote_own_participant($participant['Participant']??[],$document)) continue;
            $response=$participant['Response']??[];
            $responseStatus=$response['Status']??null;
            if ($titleIndex===0) {
                $firstTitleReceipt=$participant['Receipt']??[];
                $noPrimaryResponse=$responseStatus==='TitleParticipantResponseStatusNotAcceptable';
            }
            if (in_array($responseStatus,['TitleParticipantResponseStatusWaiting','TitleParticipantResponseStatusVerifying',
                'TitleParticipantResponseStatusSigned','TitleParticipantResponseStatusSignatureRejected',
                'TitleParticipantResponseStatusInvalidSignature'],true)) $hasPrimaryResponse=true;
            if (($response['IsFinished']??false)===true) {
                if ($responseStatus==='TitleParticipantResponseStatusSigned') {
                    diadoc_invoice_workflow_remote_record_signature($result,$response['Signature']??[],$document);
                }
                if ($responseStatus==='TitleParticipantResponseStatusSignatureRejected') $result['rejected']=true;
            }
        }
    }
    $target=diadoc_invoice_workflow_remote_target($config);
    if ($result['signed'] && $target!==[]) {
        $result['signed']=diadoc_invoice_workflow_remote_signer_matches($result['evidence']['signatureId'],
            $result['evidence']['signerDepartmentId'],$document,$target,$request);
    }
    $receiptStatus=$firstTitleReceipt['Status']??null;
    $isBillWithoutPrimary=in_array($row['document_type']??null,['ProformaInvoice','XmlProformaInvoice'],true);
    $receiptApplicable=in_array($receiptStatus,['HaveToCreateReceipt','WaitingForReceipt','Finished'],true) || $result['receiptActionAvailable'];
    if (!$requirePrimarySignature && $receiptApplicable && !$hasPrimaryResponse && !$noPrimaryResponse && !$isBillWithoutPrimary
        && !in_array('RequestPrimarySignature',$result['actions'],true)) {
        // Some nonformalized documents omit the response node if no recipient signature was requested.
        if ($readDocumentFallback) {
            $status=$request('/V3/GetDocument',$document+['injectEntityContent'=>'false'],null);
            $noPrimaryResponse=integration_diadoc_id($status['MessageId']??null)===integration_diadoc_id($document['messageId'])
                && integration_diadoc_id($status['EntityId']??null)===integration_diadoc_id($document['entityId'])
                && ($status['RecipientResponseStatus']??null)==='RecipientResponseStatusNotAcceptable';
        } else {
            $result['receiptModeUnconfirmed']=true;
        }
    }
    $result['receiptOnly']=!$requirePrimarySignature && $receiptApplicable && !$hasPrimaryResponse
        && ($noPrimaryResponse || $isBillWithoutPrimary);
    $result['receiptConfirmed']=$receiptStatus==='Finished' && ($firstTitleReceipt['IsFinished']??false)===true;
    $result['evidence']['receiptStatus']=$receiptStatus;
    if ($result['receiptConfirmed']) {
        $result['evidence']['receiptSentAtTicks']=$firstTitleReceipt['SentAt']['Ticks']??null;
        $signature=$firstTitleReceipt['ReceiptAttachment']['Signature']??[];
        $id=diadoc_invoice_workflow_remote_signature_id($signature,$document);
        if ($id!==null && !$requirePrimarySignature) {
            $department=integration_diadoc_id($signature['SignerDepartmentId']??null);
            $result['evidence']['receiptSignatureId']=$id;
            $result['evidence']['receiptSignerDepartmentId']=$department;
            $result['receiptSigned']=$target!==[] && diadoc_invoice_workflow_remote_signer_matches(
                $id,$department,$document,$target,$request,true);
        }
    }
    $result['accountingSigned']=$target!==[] && ($result['signed'] || ($result['receiptOnly'] && $result['receiptSigned']));
    $result['completionKind']=match (true) {
        !$result['accountingSigned']=>null,
        $result['signed']=>'document_signature',
        default=>'receipt_signature',
    };
    if ($result['signed'] && $target!==[]) $result['evidence']['documentSignerTarget']=$target;
    $requestId=diadoc_invoice_workflow_remote_target_request_id($resolution,$target,$result['receiptOnly']);
    $result['requestedForTarget']=$requestId!==null;
    if ($requestId!==null) {
        $result['evidence']['requestId']=$requestId;
        $result['evidence']['requestTarget']=$target;
    }
    $resolutionPending=($resolution['IsFinished']??null)===false;
    $result['canRequestAccounting']=$target!==[] && !$result['requestedForTarget'] && !$result['accountingSigned']
        && !$result['revoked'] && !$result['rejected'] && !$result['revocationRequested']
        && ($result['receiptOnly']
            ? (!$resolutionPending && !$result['receiptConfirmed'] && $result['receiptActionAvailable']
                && in_array('RequestApprovement',$result['actions'],true))
            : (!$result['signatureRequestPending'] && !isset($result['evidence']['signatureId'])
                && in_array('RequestPrimarySignature',$result['actions'],true)));
    [$result['state'],$result['message']]=match (true) {
        $result['revoked']=>['revoked','Диадок подтвердил аннулирование.'],
        $result['rejected']=>['rejected','Диадок подтвердил отказ в подписи.'],
        $result['revocationRequested']=>['revocation_requested','В Диадоке ожидается ответ на предложение об аннулировании.'],
        $result['signed']=>['signed','Диадок подтвердил подпись получателя.'],
        $result['accountingSigned']=>['receipt_signed','Диадок подтвердил подпись бухгалтерии под извещением о получении.'],
        $result['requestedForTarget']=>['requested',$result['receiptOnly']
            ? 'В Диадоке передано поручение бухгалтерии подписать извещение о получении.'
            : 'В Диадоке ожидается подпись настроенного получателя.'],
        default=>['ready','Диадок подтвердил состояние входящего документа.'],
    };
    return $result;
}

function diadoc_invoice_workflow_remote_docflow(array $row,array $document,callable $request): array {
    $response=$request('/V5/GetDocflows',['boxId'=>$document['boxId']],['Requests'=>[[
        'DocumentId'=>['MessageId'=>$document['messageId'],'EntityId'=>$document['entityId']],
        'InjectEntityContent'=>false,
    ]]]);
    $remote=$response['Documents'][0]??null;
    $identity=$remote['DocumentId']??[];
    $info=$remote['DocumentInfo']??[];
    if (!is_array($remote['Docflow']['Titles']??null)
        || integration_diadoc_id($identity['MessageId']??null)!==integration_diadoc_id($document['messageId'])
        || integration_diadoc_id($identity['EntityId']??null)!==integration_diadoc_id($document['entityId'])
        || ($info['DocumentDirection']??null)!=='Inbound' || ($info['MessageType']??null)!=='Letter'
        || ($info['IsDeleted']??null)!==false || ($info['FullVersion']['TypeNamedId']??null)!==($row['document_type']??null)) {
        throw new IntegrationServiceError('response','Диадок не подтвердил данные входящего документа.');
    }
    return $remote;
}

function diadoc_invoice_workflow_remote_prepare(
    array $row,string $action,?string $reason,string $operationKey,?array $config=null,?callable $request=null,
    ?array $inspection=null
): array {
    $reason=trim($reason??'');
    if (!in_array($action,['sign','reject','revoke'],true) || $operationKey==='' || strlen($operationKey)>128) {
        throw new InvalidArgumentException('Проверьте действие и номер операции.');
    }
    $config??=runtime_config();
    if (($config['DIADOC_INVOICE_WORKFLOW_ENABLED']??null)!=='1') {
        return diadoc_invoice_workflow_remote_inspect($row,$config,$request)+['outcome'=>'disabled'];
    }
    $request??=diadoc_invoice_workflow_remote_requester();
    $document=diadoc_invoice_workflow_remote_document($row);
    // The runner may pass a fresh inspection for this document from the same attempt.
    $result=($inspection['evidence']['matchedDocument']??null)===$document
        ? $inspection : diadoc_invoice_workflow_remote_inspect($row,$config,$request);
    if ($result['state']==='disabled' || $result['revoked'] || ($action==='reject' && $result['rejected'])
        || ($action==='sign' && ($result['accountingSigned'] || $result['rejected'] || $result['revocationRequested']))) {
        return $result+['outcome'=>in_array($result['state'],['signed','receipt_signed'],true) ? 'already_signed' : $result['state']];
    }
    if (mb_strlen($reason)>($action==='sign' ? 500 : 5000)) {
        $result['state']='reason_invalid';
        $result['message']='Комментарий слишком длинный. Сократите его и повторите действие.';
        return $result+['outcome'=>'reason_invalid'];
    }

    if ($action!=='sign') {
        $available=$action==='reject' ? ['RejectParticipantTitleSigning']
            : ['RequestRevocation','SignRevocationRequestByInitiator','SignRevocationRequestByEndParticipant'];
        $canProceed=(bool)array_intersect($available,$result['actions']);
        if ($action==='reject' && $canProceed && $reason==='') {
            $result['state']='reason_required';
            $result['message']='Укажите причину отказа в подписи.';
            return $result+['outcome'=>'reason_required'];
        }
        $result['state']=$canProceed ? 'manual_required' : 'action_unavailable';
        if ($action==='revoke' && $result['revocationRequested'] && !$canProceed) $result['state']='revocation_requested';
        $result['reason']=$reason;
        $result['message']=$canProceed
            ? ($action==='reject' ? 'Укажите сохранённую причину и оформите отказ в карточке Диадока под учётной записью бухгалтерии.'
                : 'Оформите или подпишите предложение об аннулировании в карточке Диадока. Если причина сохранена, приложите её к предложению.')
            : 'Действие недоступно учётной записи интеграции в текущем состоянии. Бухгалтерия может проверить доступные действия в Диадоке.';
        return $result+['outcome'=>$result['state']==='action_unavailable' ? 'unsupported' : $result['state']];
    }

    $target=diadoc_invoice_workflow_remote_target($config);
    if (!$target) {
        $result['state']='action_unavailable';
        $result['message']='Укажите в настройках Диадока одного получателя запроса: сотрудника или подразделение бухгалтерии.';
        return $result+['outcome'=>'unsupported'];
    }
    if ($result['requestedForTarget'] && (!$result['receiptOnly'] || !$result['receiptConfirmed'])) {
        if ($result['receiptOnly']) $result['completionKind']='receipt_signature';
        return $result+['outcome'=>'requested'];
    }
    if ($result['receiptOnly']) {
        $result['accountingTarget']=$target;
        $result['completionKind']='receipt_signature';
        if ($result['receiptConfirmed']) {
            $result['state']='receipt_unverified';
            $result['message']='Диадок подтвердил получение, но подпись настроенной бухгалтерии под извещением не подтверждена.';
            return $result+['outcome'=>'unsupported'];
        }
        if ($result['canRequestAccounting']) {
            $instruction='Подпишите извещение о получении в карточке входящего документа Диадока.';
            $comment=$reason==='' ? $instruction : $instruction.' '.$reason;
            if (mb_strlen($comment)>500) {
                $result['state']='reason_invalid';
                $result['message']='Комментарий к поручению бухгалтерии вместе с указанием подписать извещение должен быть не длиннее 500 символов.';
                return $result+['outcome'=>'reason_invalid'];
            }
            return diadoc_invoice_workflow_remote_send($result,$document,$target,$operationKey,$comment,$request,true);
        }
        if ($result['receiptActionAvailable'] || ($result['evidence']['receiptStatus']??null)==='HaveToCreateReceipt') {
            $result['state']='receipt_manual_required';
            $result['message']='Бухгалтерии нужно открыть счёт в Диадоке и подписать извещение о получении. Ожидается подтверждение этой подписи.';
            return $result+['outcome'=>'receipt_manual_required'];
        }
        $result['state']='action_unavailable';
        $result['message']='Диадок пока не показывает доступное действие для подписания извещения о получении.';
        return $result+['outcome'=>'unsupported'];
    }
    if ($result['signatureRequestPending'] || isset($result['evidence']['signatureId'])) {
        $result['state']='action_unavailable';
        $result['message']='В Диадоке уже есть запрос или подпись. Проверьте получателя или подписанта перед повторной передачей.';
        return $result+['outcome'=>'unsupported'];
    }
    if (!in_array('RequestPrimarySignature',$result['actions'],true)) {
        $result['state']='manual_required';
        $result['message']=in_array($row['document_type']??null,['ProformaInvoice','XmlProformaInvoice'],true)
            ? 'Для этого счёта основная подпись получателя недоступна. Бухгалтерия может проверить извещение о получении или согласование в Диадоке.'
            : 'Диадок не разрешил передать этот документ на основную подпись. Проверьте документ и права бухгалтерии.';
        return $result+['outcome'=>'manual_required'];
    }

    return diadoc_invoice_workflow_remote_send($result,$document,$target,$operationKey,$reason,$request);
}

function diadoc_invoice_workflow_remote_send(
    array $result,array $document,array $target,string $operationKey,string $reason,callable $request,bool $receipt=false
): array {
    return diadoc_invoice_workflow_remote_send_packet([[
        'document'=>$document,'inspection'=>$result,'receipt'=>$receipt,'comment'=>$reason,
    ]],$target,$operationKey,$request)[0];
}

function diadoc_invoice_workflow_remote_send_packet(
    array $entries,array $target,string $operationKey,callable $request
): array {
    $targetKey=array_key_first($target);
    $targetId=diadoc_invoice_workflow_remote_guid($target[$targetKey]??null);
    if (!$entries || $operationKey==='' || strlen($operationKey)>128 || count($target)!==1
        || !in_array($targetKey,['TargetUserId','TargetDepartmentId'],true) || $targetId===null) {
        throw new IntegrationServiceError('invoice_packet','Проверьте документы, номер операции и получателя в Диадоке.');
    }
    $target=[$targetKey=>$targetId];
    $message=null;
    $documents=[];
    $requests=[];
    foreach ($entries as $index=>$entry) {
        $document=$entry['document']??[];
        $entityId=diadoc_invoice_workflow_remote_guid($document['entityId']??null);
        $pair=['BoxId'=>diadoc_invoice_workflow_remote_guid($document['boxId']??null),
            'MessageId'=>diadoc_invoice_workflow_remote_guid($document['messageId']??null)];
        $document=['boxId'=>$pair['BoxId'],'messageId'=>$pair['MessageId'],'entityId'=>$entityId];
        $receipt=$entry['receipt']??null;
        $comment=$entry['comment']??null;
        if ($entityId===null || in_array(null,$pair,true) || isset($requests[$entityId])
            || ($message!==null && $pair!==$message)) {
            throw new IntegrationServiceError('invoice_packet','В комплекте должны быть разные документы одного сообщения Диадока.');
        }
        if (($entry['inspection']['evidence']['matchedDocument']??null)!==$document
            || !is_bool($receipt) || !is_string($comment) || !mb_check_encoding($comment,'UTF-8')
            || mb_strlen($comment,'UTF-8')>500) {
            throw new IntegrationServiceError('invoice_packet','Проверьте результаты проверки документов и комментарии к поручениям.');
        }
        $message=$pair;
        $documents[$index]=$document;
        $requestBody=['InitialDocumentId'=>$entityId,'Type'=>$receipt ? 'ApprovementRequest' : 'SignatureRequest']+$target;
        if ($comment!=='') $requestBody['Comment']=$comment;
        if ($receipt) $requestBody['Labels']=[DIADOC_INVOICE_RECEIPT_TASK_LABEL];
        $requests[$entityId]=$requestBody;
    }

    ksort($requests,SORT_STRING);
    $body=$message+['ResolutionRequests'=>array_values($requests)];
    $operationId=diadoc_invoice_workflow_remote_guid(substr(hash('sha256',json_encode(
        ['diadoc-invoice-packet',$operationKey,$body],JSON_THROW_ON_ERROR)),0,32));
    $patch=$request('/V4/PostMessagePatch',['operationId'=>$operationId],$body);
    $requestIds=[];
    foreach ($documents as $index=>$document) {
        $requestId=diadoc_invoice_workflow_remote_patch_request_id($patch,$document,$target,$entries[$index]['receipt']);
        if ($requestId===null || in_array($requestId,$requestIds,true)) {
            throw new IntegrationServiceError('response','Диадок не подтвердил все поручения по комплекту. Проверьте состояние в Диадоке.');
        }
        $requestIds[$index]=$requestId;
    }

    $results=[];
    foreach ($entries as $index=>$entry) {
        $result=$entry['inspection'];
        $result['state']='requested';
        $result['outcome']='requested';
        $result['evidence']['requestId']=$requestIds[$index];
        $result['operationId']=$operationId;
        $result['message']=$entry['receipt'] ? 'Диадок принял поручение бухгалтерии подписать извещение о получении.'
            : 'Диадок принял запрос бухгалтерии на подпись.';
        if ($entry['receipt']) {
            $result['completionKind']='receipt_signature';
            $result['accountingTarget']=$target;
        }
        $results[$index]=$result;
    }
    return $results;
}

function diadoc_invoice_workflow_remote_document(array $row): array {
    $document=['boxId'=>diadoc_invoice_workflow_remote_guid($row['box_id']??null),
        'messageId'=>diadoc_invoice_workflow_remote_guid($row['message_id']??null),
        'entityId'=>diadoc_invoice_workflow_remote_guid($row['entity_id']??null)];
    if (in_array(null,$document,true)) throw new InvalidArgumentException('Не удалось определить исходный документ Диадока.');
    return $document;
}

function diadoc_invoice_workflow_remote_key(array $document): ?string {
    $box=integration_diadoc_id($document['boxId']??null);
    $message=integration_diadoc_id($document['messageId']??null);
    $entity=integration_diadoc_id($document['entityId']??null);
    return $box!==null && $message!==null && $entity!==null ? hash('sha256',$box.'/'.$message.'/'.$entity) : null;
}

function diadoc_invoice_workflow_document_url(array $document): string {
    return 'https://diadoc.kontur.ru/'.$document['boxId'].'/Document/Show?'.http_build_query([
        'letterId'=>$document['messageId'],'documentId'=>$document['entityId'],
    ],'','&',PHP_QUERY_RFC3986);
}

function diadoc_invoice_workflow_remote_guid(mixed $value): ?string {
    $id=integration_diadoc_id($value);
    return $id===null ? null : substr($id,0,8).'-'.substr($id,8,4).'-'.substr($id,12,4).'-'.substr($id,16,4).'-'.substr($id,20);
}

function diadoc_incoming_invoice_signer_target(array $config): array {
    $user=diadoc_invoice_workflow_remote_guid($config['DIADOC_INCOMING_INVOICE_SIGNER_USER_ID']??null);
    return $user===null ? [] : ['TargetUserId'=>$user];
}

function diadoc_invoice_workflow_remote_target(array $config): array {
    $user=$config['DIADOC_INVOICE_WORKFLOW_TARGET_USER_ID']??'';
    $department=$config['DIADOC_INVOICE_WORKFLOW_TARGET_DEPARTMENT_ID']??'';
    if ($user!=='' && $department==='') {
        $id=diadoc_invoice_workflow_remote_guid($user);
        return $id===null ? [] : ['TargetUserId'=>$id];
    }
    if ($department!=='' && $user==='') {
        $id=diadoc_invoice_workflow_remote_guid($department);
        return $id===null ? [] : ['TargetDepartmentId'=>$id];
    }
    return [];
}

function diadoc_invoice_workflow_remote_own_participant(array $participant,array $document): bool {
    return ($participant['IsCurrentBox']??false)===true && ($participant['Type']??null)==='Recipient'
        && integration_diadoc_id($participant['BoxId']??null)===integration_diadoc_id($document['boxId']);
}

function diadoc_invoice_workflow_remote_signature_id(array $signature,array $document): ?string {
    if (($signature['IsValid']??false)!==true
        || integration_diadoc_id($signature['SignerBoxId']??null)!==integration_diadoc_id($document['boxId'])) return null;
    return integration_diadoc_id($signature['Cms']['EntityId']??null);
}

function diadoc_invoice_workflow_remote_record_signature(array &$result,array $signature,array $document): void {
    $id=diadoc_invoice_workflow_remote_signature_id($signature,$document);
    if ($id===null) return;
    $result['signed']=true;
    $result['evidence']['signatureId']=$id;
    $result['evidence']['signerDepartmentId']=integration_diadoc_id($signature['SignerDepartmentId']??null);
}

function diadoc_invoice_workflow_remote_signer_matches(
    string $signatureId,?string $departmentId,array $document,array $target,callable $request,bool $receipt=false
): bool {
    if (isset($target['TargetDepartmentId'])) {
        return $departmentId===integration_diadoc_id($target['TargetDepartmentId']);
    }
    $history=$request('/GetDocumentHistory',$document,null);
    $user=integration_diadoc_id($target['TargetUserId']);
    foreach ($history['Items']??[] as $event) {
        if (($event['Type']??null)!==($receipt ? 'ReceiptSent' : 'Signed')
            || integration_diadoc_id($event['Author']['UserId']??null)!==$user) continue;
        $signature=$receipt ? ($event['Payload']['ReceiptSent']['Receipt']['Signature']??[])
            : ($event['Payload']['Signed']['Signature']??[]);
        if (diadoc_invoice_workflow_remote_signature_id($signature,$document)===$signatureId) return true;
    }
    return false;
}

function diadoc_invoice_workflow_remote_target_request_id(
    array $resolution,array $target,bool $receipt,string $taskLabel=DIADOC_INVOICE_RECEIPT_TASK_LABEL,?string $parent=null
): ?string {
    if (!$target) return null;
    $status=$resolution['ResolutionStatus']??null;
    $current=integration_diadoc_id($resolution['CurrentResolutionEntityId']??null);
    if ($current===null) return null;
    if ($receipt && $status==='Approved' && ($resolution['IsFinished']??null)===true) {
        foreach ($resolution['ResolutionEntities']['Resolutions']??[] as $decision) {
            if (integration_diadoc_id($decision['Entity']['EntityId']??null)!==$current) continue;
            $current=integration_diadoc_id($decision['ResolutionRequestId']??null);
            break;
        }
    } elseif ($status!==($receipt ? 'ApprovementRequested' : 'PrimarySignatureRequested')
        || ($resolution['IsFinished']??null)!==false) return null;
    if ($current===null) return null;
    foreach ($resolution['ResolutionEntities']['Requests']??[] as $item) {
        $explicitParent=$item['Entity']['ParentEntityId']??$item['InitialDocumentId']??null;
        if (($item['RequestType']??null)!==($receipt ? 'ApprovementRequest' : 'SignatureRequest')
            || integration_diadoc_id($item['Entity']['EntityId']??null)!==$current
            || ($receipt && !in_array($taskLabel,$item['Entity']['Labels']??[],true))
            || ($parent!==null && $explicitParent!==null && integration_diadoc_id($explicitParent)!==integration_diadoc_id($parent))) continue;
        return diadoc_invoice_workflow_remote_same_target($item['Target']??[],$target) ? $current : null;
    }
    return null;
}

function diadoc_invoice_workflow_remote_patch_request_id(
    array $patch,array $document,array $target,bool $receipt,string $taskLabel=DIADOC_INVOICE_RECEIPT_TASK_LABEL
): ?string {
    if (integration_diadoc_id($patch['MessageId']??null)!==integration_diadoc_id($document['messageId'])
        || !is_array($patch['Entities']??null)) return null;
    $requestId=null;
    foreach ($patch['Entities'] as $entity) {
        $info=$entity['ResolutionRequestInfo']??[];
        $receivedTarget=$info['Target']??null;
        if (($info['RequestType']??null)===($receipt ? 'ApprovementRequest' : 'SignatureRequest')
            && integration_diadoc_id($entity['ParentEntityId']??null)===integration_diadoc_id($document['entityId'])
            && is_array($entity['Labels']??[])
            && in_array($taskLabel,$entity['Labels']??[],true)===$receipt
            && is_array($receivedTarget) && diadoc_invoice_workflow_remote_same_target($receivedTarget,$target)) {
            if ($requestId!==null) return null;
            $requestId=integration_diadoc_id($entity['EntityId']??null);
            if ($requestId===null) return null;
        }
    }
    return $requestId;
}

function diadoc_invoice_workflow_revocation_task_comment(?string $reason): string {
    $instruction='Откройте исходный документ и подпишите предложение об аннулировании в Диадоке.';
    return $reason===null || trim($reason)==='' ? $instruction
        : mb_substr($instruction.' Причина: '.trim($reason),0,500,'UTF-8');
}

function diadoc_invoice_workflow_remote_revocation_task(
    array $document,array $target,string $key,string $comment,callable $request
): string {
    $user=diadoc_invoice_workflow_remote_guid($target['TargetUserId']??null);
    if ($user===null || count($target)!==1 || $key==='' || !mb_check_encoding($comment,'UTF-8') || mb_strlen($comment,'UTF-8')>500) {
        throw new IntegrationServiceError('invoice_packet','Укажите сотрудника для аннулирования в Диадоке.');
    }
    $label=DIADOC_INVOICE_REVOCATION_TASK_LABEL;
    $body=['BoxId'=>$document['boxId'],'MessageId'=>$document['messageId'],'ResolutionRequests'=>[[
        'InitialDocumentId'=>$document['entityId'],'Type'=>'ApprovementRequest','TargetUserId'=>$user,
        'Comment'=>$comment,'Labels'=>[$label],
    ]]];
    $operationId=diadoc_invoice_workflow_remote_guid(substr(hash('sha256',wjson([$key,$body])),0,32));
    $patch=$request('/V4/PostMessagePatch',['operationId'=>$operationId],$body);
    $requestId=diadoc_invoice_workflow_remote_patch_request_id($patch,$document,$target,true,$label);
    if ($requestId===null) throw new IntegrationServiceError('response','Диадок не подтвердил поручение об аннулировании.');
    return $requestId;
}

function diadoc_invoice_workflow_remote_same_target(array $received,array $target): bool {
    $key=isset($target['TargetUserId']) ? 'UserId' : 'DepartmentId';
    $otherKey=$key==='UserId' ? 'DepartmentId' : 'UserId';
    return (($received[$otherKey]??'')==='')
        && integration_diadoc_id($received[$key]??null)===integration_diadoc_id($target['Target'.$key]);
}

function diadoc_invoice_workflow_remote_requester(): callable {
    return static function(string $path,array $parameters,?array $body): array {
        try {
            return integration_diadoc_request(integration_diadoc_access(true),$path,$parameters,$body);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus!==401) throw $error;
            return integration_diadoc_request(integration_diadoc_access(true,null,true),$path,$parameters,$body);
        }
    };
}
