<?php
declare(strict_types=1);

function workspace_ezz_send_enabled(): bool {
    return workspace_ezz_fixture_enabled() || (workspace_ezz_diadoc_live_draft_enabled()
        && (runtime_config()['EZZ_DIADOC_SEND_ENABLED']??null)==='1');
}

function workspace_ezz_sendable_document(array $table,int $id,mixed $revision,bool $lock=false): array {
    if (!workspace_ezz_send_enabled() || !is_int($revision)) {
        throw new ApiError('ezz_send_disabled','Подписание и отправка ЭЗЗ ещё не подключены.',403);
    }
    if ($lock) {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        workspace_role_matrix_require('trip.ezz.prepare');
    }
    $trip=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true,$lock)[$id]??null);
    workspace_ezz_require_unissued($id);
    $document=workspace_ezz_document($id,$lock);
    if (!$document || $document['state']!=='draft' || (int)$document['revision']!==$revision
        || $document['pending_json']!==null) {
        throw new ApiError('ezz_changed','Откройте актуальный неподписанный черновик.',409);
    }
    $review=wquery('SELECT review_draft_json,review_kind FROM trip_ezz_carrier_replies WHERE record_id=?',[$id])->fetch();
    if (!empty($review['review_draft_json']) || !empty($review['review_kind'])) {
        throw new ApiError('ezz_changed','Сохраните или сверьте изменённые данные черновика перед отправкой.',409);
    }
    $restriction=workspace_ezz_restriction($trip);
    if ($restriction!=='') throw new ApiError('ezz_changed',$restriction,409);
    $saved=workspace_ezz_document_version($document);
    $source=workspace_ezz_source_snapshot($table,$trip);
    workspace_ezz_check_source_revision(workspace_ezz_saved_source_changes($saved,$source['stamp']));
    $errors=workspace_ezz_validate($saved['data']);
    if ($errors) throw new ApiError('ezz_validation','Исправьте поля черновика перед отправкой.',422,['fields'=>$errors]);
    if (workspace_ezz_diadoc_live_draft_enabled()
        && workspace_ezz_duplicate($trip,$saved['data']['number'],['boxId'=>$document['box_id']])==='number') {
        throw new ApiError('ezz_duplicate','Заявка с этим номером уже оформлена в ЛК или архиве.',409);
    }
    return $document;
}

function workspace_ezz_prepare_send(array $table,int $id,array $input): never {
    if (($input['confirmed']??false)!==true) throw new ApiError('ezz_confirmation','Подтвердите отправку ЭЗЗ.',422);
    if (workspace_ezz_send_enabled() && workspace_ezz_diadoc_live_draft_enabled()) workspace_ezz_diadoc_observe($table,$id);
    $document=workspace_ezz_sendable_document($table,$id,$input['revision']??null);
    if (workspace_ezz_fixture_enabled()) json_response(['fixture'=>true]);
    $data=workspace_ezz_document_version($document)['data'];
    try {
        $access=integration_diadoc_access(true);
        $message=integration_diadoc_request($access,'/V6/GetMessage',['boxId'=>$document['box_id'],'messageId'=>$document['message_id']]);
        if (workspace_ezz_diadoc_draft_recycled($message,$document)) {
            throw new ApiError('ezz_changed','Черновик уже удалён в Диадоке.',409);
        }
        $employee=integration_diadoc_request($access,'/GetMyEmployee',['boxId'=>$document['box_id']]);
        $rights=array_column($employee['Permissions']['Actions']??[],'IsAllowed','Name');
        if (empty($rights['SignDocuments'])) throw new ApiError('ezz_sign','У пользователя Диадока нет права подписания.',403);
        $thumbprint=workspace_ezz_diadoc_signer_certificate($access,$data,true);
        $signers=new DOMDocument('1.0','utf-8');
        $signers->appendChild(workspace_ezz_diadoc_signers($signers,$data,$thumbprint));
        $result=integration_diadoc_request($access,'/PrepareDocumentsToSign',[],[
            'BoxId'=>$document['box_id'],'DraftDocuments'=>[[
                'DocumentId'=>['MessageId'=>$document['message_id'],'EntityId'=>$document['entity_id']],
                'SignerContent'=>base64_encode($signers->saveXML()),
            ]]]);
        $contents=$result['DocumentPatchedContents']??[];
        $item=$contents[0]??[];
        if (count($contents)!==1 || ($item['DocumentId']['MessageId']??null)!==$document['message_id']
            || ($item['DocumentId']['EntityId']??null)!==$document['entity_id']
            || !is_string($item['PatchedContentId']??null) || $item['PatchedContentId']===''
            || !is_string($item['Content']??null) || !base64_decode($item['Content'],true)) {
            throw new IntegrationServiceError('response','Диадок не подготовил единственный титул ЭЗЗ к подписанию.');
        }
    } catch (IntegrationServiceError $error) {
        throw new ApiError('ezz_sign','Черновик сохранён. Диадок не подготовил подпись. '.$error->getMessage(),502);
    }
    $token=bin2hex(random_bytes(24));
    session_start();
    $_SESSION['ezz_prepared_send']=['token'=>$token,'recordId'=>$id,'revision'=>(int)$document['revision'],
        'messageId'=>$document['message_id'],'patchedContentId'=>$item['PatchedContentId'],'expires'=>time()+600];
    session_write_close();
    json_response(['fixture'=>false,'token'=>$token,'thumbprint'=>$thumbprint,'content'=>$item['Content']]);
}

function workspace_ezz_sent_message(array $message,array $document): array {
    $data=workspace_ezz_document_version($document)['data'];
    if (($message['MessageType']??'')!=='Letter' || integration_diadoc_id($message['FromBoxId']??null)!==integration_diadoc_id($document['box_id'])
        || integration_diadoc_id($message['ToBoxId']??null)!==integration_diadoc_id($data['carrierBox'])
        || ($message['CreatedFromDraftId']??null)!==$document['message_id']) {
        throw new IntegrationServiceError('response','Диадок не подтвердил отправку именно этого черновика.');
    }
    $attachment=workspace_ezz_diadoc_attachment($message);
    if ($attachment['EntityId']!==$document['entity_id']) {
        throw new IntegrationServiceError('response','В отправленном письме изменился титул ЭЗЗ.');
    }
    $signatures=array_filter($message['Entities']??[],static fn(array $entity): bool=>
        ($entity['EntityType']??'')==='Signature' && ($entity['ParentEntityId']??'')===$attachment['EntityId']
        && integration_diadoc_id($entity['SignerBoxId']??null)===integration_diadoc_id($document['box_id']));
    if (!$signatures) throw new IntegrationServiceError('response','Подпись отправителя не подтверждена Диадоком.');
    return $attachment;
}

function workspace_ezz_diadoc_send_body(array $document,string $signature,string $patchId): array {
    return ['BoxId'=>$document['box_id'],'ToBoxId'=>workspace_ezz_document_version($document)['data']['carrierBox'],
        'DraftId'=>$document['message_id'],'DocumentSignatures'=>[[
            'ParentEntityId'=>$document['entity_id'],'Signature'=>$signature,'PatchedContentId'=>$patchId,
        ]]];
}

function workspace_ezz_send_draft(array $table,int $id,array $input): void {
    if (($input['confirmed']??false)!==true) throw new ApiError('ezz_confirmation','Подтвердите отправку ЭЗЗ.',422);
    if (workspace_ezz_send_enabled() && workspace_ezz_diadoc_live_draft_enabled()) {
        workspace_ezz_diadoc_observe($table,$id);
        $observed=workspace_ezz_document($id);
        if ($observed && in_array($observed['state'],['sent','accepted','rejected'],true)
            && is_int($input['revision']??null) && (int)$observed['revision']>$input['revision']) return;
    }
    $document=workspace_ezz_sendable_document($table,$id,$input['revision']??null);
    if (workspace_ezz_fixture_enabled()) {
        workspace_ezz_fixture_transition($table,$id,'draft','sent','',(int)$document['revision'],$document['message_id']);
        return;
    }
    $prepared=$_SESSION['ezz_prepared_send']??[];
    $token=$input['token']??null;
    $signature=$input['signature']??null;
    $decoded=is_string($signature) && strlen($signature)<=409600 ? base64_decode($signature,true) : false;
    if (!is_string($token) || !hash_equals((string)($prepared['token']??''),$token)
        || ($prepared['recordId']??null)!==$id || ($prepared['revision']??null)!==(int)$document['revision']
        || ($prepared['messageId']??null)!==$document['message_id'] || ($prepared['expires']??0)<time()
        || !$decoded || strlen($decoded)>307200) {
        throw new ApiError('ezz_sign','Подготовьте и подпишите актуальный титул заново.',422);
    }
    $lock='ezz-post-'.$document['operation_id'];
    if (!(bool)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()) {
        throw new ApiError('ezz_pending','Заявка уже обрабатывается. Проверьте её статус.',409);
    }
    $db=workspace_db();
    try {
        $db->beginTransaction();
        $current=workspace_ezz_sendable_document($table,$id,$input['revision'],true);
        $data=workspace_ezz_document_version($current)['data'];
        $access=integration_diadoc_access(true);
        $message=workspace_ezz_diadoc_message($access,$current['box_id'],$current['message_id']);
        if (($message['MessageType']??'')==='Draft') {
            if (workspace_ezz_diadoc_draft_recycled($message,$current)) throw new ApiError('ezz_changed','Черновик удалён.',409);
            workspace_ezz_diadoc_require_new_number($access,$data,$current['message_id']);
            try {
                $body=workspace_ezz_diadoc_send_body($current,$signature,$prepared['patchedContentId']);
                $operationId='ezz-send-'.hash('sha256',$current['operation_id'].'|'.wjson($body));
                $message=integration_diadoc_request($access,'/SendDraft',[
                    'operationId'=>$operationId],$body);
                $attachment=workspace_ezz_sent_message($message,$current);
            } catch (IntegrationServiceError $error) {
                // A lost response must be reconciled with the original draft before retrying.
                $message=workspace_ezz_diadoc_message($access,$current['box_id'],$current['message_id']);
                if (($message['MessageType']??'')==='Draft') {
                    if (in_array($error->httpStatus,[400,401,402,403,422],true)) {
                        throw new ApiError('ezz_send_rejected','Черновик сохранён. Диадок отклонил отправку. '.$error->getMessage(),422);
                    }
                    throw $error;
                }
                $attachment=workspace_ezz_sent_message($message,$current);
            }
        } else {
            $attachment=workspace_ezz_sent_message($message,$current);
        }
        workspace_ezz_record_observation($current,array_replace($current,[
            'revision'=>(int)$current['revision']+1,'state'=>'sent','message_id'=>$message['MessageId'],
            'entity_id'=>$attachment['EntityId'],'title_id'=>$attachment['EntityId'],'reason'=>'',
        ]));
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        if ($error instanceof IntegrationServiceError) {
            throw new ApiError('ezz_pending','Диадок не подтвердил отправку. Откройте заявку для проверки статуса.',409);
        }
        throw $error;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
    session_start();
    if (($_SESSION['ezz_prepared_send']['token']??null)===$token) unset($_SESSION['ezz_prepared_send']);
    session_write_close();
}
