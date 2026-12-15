<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationDiadoc.php';

function diadoc_invoice_workflow_remote_inspect(array $row,?array $config=null,?callable $request=null): array {
    $config??=runtime_config();
    $result=['state'=>'disabled','signed'=>false,'receiptSigned'=>false,'receiptConfirmed'=>false,
        'internallyApproved'=>false,'rejected'=>false,'revoked'=>false,'revocationRequested'=>false,
        'signatureRequestPending'=>false,'requestedForTarget'=>false,'documentUrl'=>'https://diadoc.kontur.ru/',
        'actions'=>[],'evidence'=>[],'message'=>'Обмен поручениями по счетам Диадока отключён.'];
    if (($config['DIADOC_INVOICE_WORKFLOW_ENABLED']??null)!=='1') return $result;

    $document=diadoc_invoice_workflow_remote_document($row);
    $request??=diadoc_invoice_workflow_remote_requester();
    $flowResponse=$request('/V5/GetDocflows',['boxId'=>$document['boxId']],['Requests'=>[[
        'DocumentId'=>['MessageId'=>$document['messageId'],'EntityId'=>$document['entityId']],
        'InjectEntityContent'=>false,
    ]]]);
    $remote=$flowResponse['Documents'][0]??null;
    $identity=$remote['DocumentId']??[];
    $info=$remote['DocumentInfo']??[];
    $flow=$remote['Docflow']??null;
    if (!is_array($flow) || !is_array($flow['Titles']??null)
        || integration_diadoc_id($identity['MessageId']??null)!==integration_diadoc_id($document['messageId'])
        || integration_diadoc_id($identity['EntityId']??null)!==integration_diadoc_id($document['entityId'])
        || ($info['DocumentDirection']??null)!=='Inbound' || ($info['MessageType']??null)!=='Letter'
        || ($info['IsDeleted']??null)!==false || ($info['FullVersion']['TypeNamedId']??null)!==($row['document_type']??null)) {
        throw new IntegrationServiceError('response','Диадок не подтвердил данные входящего документа.');
    }
    $actionResponse=$request('/GetDocumentActions',$document,null);
    $actions=$actionResponse['Actions']??[];
    if (!is_array($actions)) throw new IntegrationServiceError('response','Диадок не вернул доступные действия документа.');
    $result['actions']=array_values(array_filter(array_column($actions,'Type'),'is_string'));
    $result['evidence']['matchedDocument']=$document;
    $resolution=$flow['Resolution']??[];
    $revision=$resolution['ResolutionStatus']??null;
    $result['internallyApproved']=$revision==='Approved' && ($resolution['IsFinished']??false)===true;
    $result['signatureRequestPending']=in_array($revision,['PrimarySignatureRequested','ApprovementSignatureRequested','ActionsRequested'],true)
        && ($resolution['IsFinished']??null)===false;
    $revocation=$flow['Revocation']??[];
    $revocationStatus=$revocation['RevocationStatus']??null;
    $result['revoked']=$revocationStatus==='RevocationAccepted' && ($revocation['IsFinished']??false)===true;
    $result['revocationRequested']=in_array($revocationStatus,['RevocationIsRequestedByMe','RequestsMyRevocation'],true);
    $result['evidence']['resolutionStatus']=$revision;
    $result['evidence']['revocationStatus']=$revocationStatus;
    $result['evidence']['lastEventId']=integration_diadoc_id($remote['LastEvent']['EventId']??null);

    foreach ($flow['Titles'] as $title) {
        if (($title['TitleIndex']??null)>0 && diadoc_invoice_workflow_remote_own_participant($title['Author']??[],$document)) {
            $author=$title['AuthorSigning']??[];
            if (($author['Status']??null)==='TitleAuthorStatusSigned' && ($author['IsFinished']??false)===true) {
                diadoc_invoice_workflow_remote_record_signature($result,$author['Title']['Signature']??[],$document);
            }
        }
        foreach ($title['ParticipantDocflows']??[] as $participant) {
            if (!diadoc_invoice_workflow_remote_own_participant($participant['Participant']??[],$document)) continue;
            $response=$participant['Response']??[];
            if (($response['IsFinished']??false)===true) {
                if (($response['Status']??null)==='TitleParticipantResponseStatusSigned') {
                    diadoc_invoice_workflow_remote_record_signature($result,$response['Signature']??[],$document);
                }
                if (($response['Status']??null)==='TitleParticipantResponseStatusSignatureRejected') $result['rejected']=true;
            }
            $receipt=$participant['Receipt']??[];
            if (($receipt['Status']??null)==='Finished' && ($receipt['IsFinished']??false)===true) {
                $result['receiptConfirmed']=true;
                $signature=$receipt['ReceiptAttachment']['Signature']??[];
                if (diadoc_invoice_workflow_remote_signature_id($signature,$document)!==null) $result['receiptSigned']=true;
            }
        }
    }
    $target=diadoc_invoice_workflow_remote_target($config);
    if (isset($result['evidence']['signatureId']) && $target!==[]) {
        $result['signed']=diadoc_invoice_workflow_remote_signer_matches($result,$document,$target,$request);
    }
    $result['requestedForTarget']=diadoc_invoice_workflow_remote_request_matches($resolution,$target);
    [$result['state'],$result['message']]=match (true) {
        $result['revoked']=>['revoked','Диадок подтвердил аннулирование.'],
        $result['rejected']=>['rejected','Диадок подтвердил отказ в подписи.'],
        $result['revocationRequested']=>['revocation_requested','В Диадоке ожидается ответ на предложение об аннулировании.'],
        $result['signed']=>['signed','Диадок подтвердил подпись получателя.'],
        $result['requestedForTarget']=>['requested','В Диадоке ожидается подпись настроенного получателя.'],
        default=>['ready','Диадок подтвердил состояние входящего документа.'],
    };
    return $result;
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
        || ($action==='sign' && ($result['signed'] || $result['rejected'] || $result['revocationRequested']))) {
        return $result+['outcome'=>$result['state']==='signed' ? 'already_signed' : $result['state']];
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
    if ($result['requestedForTarget']) return $result+['outcome'=>'requested'];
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

    $requestBody=['InitialDocumentId'=>$document['entityId'],'Type'=>'SignatureRequest']+$target;
    if ($reason!=='') $requestBody['Comment']=$reason;
    $operationId=diadoc_invoice_workflow_remote_guid(substr(hash('sha256',json_encode(
        ['diadoc-invoice-sign',$operationKey,$document,$target],JSON_THROW_ON_ERROR)),0,32));
    $patch=$request('/V4/PostMessagePatch',['operationId'=>$operationId],[
        'BoxId'=>$document['boxId'],'MessageId'=>$document['messageId'],'ResolutionRequests'=>[$requestBody],
    ]);
    $requestId=diadoc_invoice_workflow_remote_patch_request_id($patch,$document,$target);
    if ($requestId===null) {
        throw new IntegrationServiceError('response','Диадок не подтвердил заявку на подпись. Повторите ту же операцию.');
    }
    $result['state']='requested';
    $result['evidence']['requestId']=$requestId;
    $result['operationId']=$operationId;
    $result['message']='Диадок принял запрос бухгалтерии на подпись.';
    return $result+['outcome'=>'requested'];
}

function diadoc_invoice_workflow_remote_document(array $row): array {
    $document=['boxId'=>diadoc_invoice_workflow_remote_guid($row['box_id']??null),
        'messageId'=>diadoc_invoice_workflow_remote_guid($row['message_id']??null),
        'entityId'=>diadoc_invoice_workflow_remote_guid($row['entity_id']??null)];
    if (in_array(null,$document,true)) throw new InvalidArgumentException('Не удалось определить исходный документ Диадока.');
    return $document;
}

function diadoc_invoice_workflow_remote_guid(mixed $value): ?string {
    $id=integration_diadoc_id($value);
    return $id===null ? null : substr($id,0,8).'-'.substr($id,8,4).'-'.substr($id,12,4).'-'.substr($id,16,4).'-'.substr($id,20);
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

function diadoc_invoice_workflow_remote_signer_matches(array $result,array $document,array $target,callable $request): bool {
    if (isset($target['TargetDepartmentId'])) {
        return $result['evidence']['signerDepartmentId']===integration_diadoc_id($target['TargetDepartmentId']);
    }
    $history=$request('/GetDocumentHistory',$document,null);
    $user=integration_diadoc_id($target['TargetUserId']);
    foreach ($history['Items']??[] as $event) {
        if (($event['Type']??null)==='Signed' && integration_diadoc_id($event['Author']['UserId']??null)===$user
            && diadoc_invoice_workflow_remote_signature_id($event['Payload']['Signed']['Signature']??[],$document)===$result['evidence']['signatureId']) return true;
    }
    return false;
}

function diadoc_invoice_workflow_remote_request_matches(array $resolution,array $target): bool {
    if (!$target || ($resolution['IsFinished']??null)!==false || ($resolution['ResolutionStatus']??null)!=='PrimarySignatureRequested') return false;
    $current=integration_diadoc_id($resolution['CurrentResolutionEntityId']??null);
    if ($current===null) return false;
    foreach ($resolution['ResolutionEntities']['Requests']??[] as $item) {
        if (($item['RequestType']??null)!=='SignatureRequest' || integration_diadoc_id($item['Entity']['EntityId']??null)!==$current) continue;
        return diadoc_invoice_workflow_remote_same_target($item['Target']??[],$target);
    }
    return false;
}

function diadoc_invoice_workflow_remote_patch_request_id(array $patch,array $document,array $target): ?string {
    if (integration_diadoc_id($patch['MessageId']??null)!==integration_diadoc_id($document['messageId'])) return null;
    foreach ($patch['Entities']??[] as $entity) {
        $info=$entity['ResolutionRequestInfo']??[];
        if (($info['RequestType']??null)==='SignatureRequest'
            && integration_diadoc_id($entity['ParentEntityId']??null)===integration_diadoc_id($document['entityId'])
            && diadoc_invoice_workflow_remote_same_target($info['Target']??[],$target)) {
            return integration_diadoc_id($entity['EntityId']??null);
        }
    }
    return null;
}

function diadoc_invoice_workflow_remote_same_target(array $received,array $target): bool {
    $key=isset($target['TargetUserId']) ? 'UserId' : 'DepartmentId';
    return integration_diadoc_id($received[$key]??null)===integration_diadoc_id($target['Target'.$key]);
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
