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
        workspace_role_matrix_require('trip.ezz');
    }
    $trip=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true,$lock)[$id]??null);
    workspace_ezz_require_unissued($id,forSending:true,selection:workspace_ezz_trip_documents([$trip])[$id]??[]);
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
    $selections=$saved['source']['selections']??[];
    [$verified,$sourceErrors]=workspace_ezz_source_selections($table,$trip,$source,$saved['data'],$selections);
    foreach (array_diff_key($selections,$verified,$sourceErrors) as $key=>$selection) {
        $sourceErrors[$key]='Справочник временно недоступен. Повторите проверку выбранного значения.';
    }
    $errors=$sourceErrors+workspace_ezz_validate($saved['data']);
    if (($issue=workspace_ezz_verified_box_error($saved['data'],$source))!==null) $errors['carrierBox']=$issue;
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
    if ($document['send_pending_json']!==null) json_response(['pending'=>true]);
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
        $profile=workspace_ezz_diadoc_signing_profile($access,$data);
        $signers=new DOMDocument('1.0','utf-8');
        $signers->appendChild(workspace_ezz_diadoc_signers($signers,$data,$profile['thumbprint'],$profile['fullId'],$profile['position']??null));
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
        if ($profile['fullId']!==null && !workspace_ezz_diadoc_mchd_title_matches(base64_decode($item['Content'],true),$profile)) {
            throw new IntegrationServiceError('response','В подготовленном титуле Диадок не подтвердил реквизиты МЧД.');
        }
    } catch (IntegrationServiceError $error) {
        throw new ApiError('ezz_sign','Черновик сохранён. Диадок не подготовил подпись. '.workspace_ezz_diadoc_error_message($error),502);
    }
    $token=bin2hex(random_bytes(24));
    session_start();
    $_SESSION['ezz_prepared_send']=['token'=>$token,'recordId'=>$id,'revision'=>(int)$document['revision'],
        'operationId'=>$document['operation_id'],'messageId'=>$document['message_id'],'entityId'=>$document['entity_id'],
        'patchedContentId'=>$item['PatchedContentId'],'signingProfile'=>$profile,'expires'=>time()+600];
    session_write_close();
    json_response(['fixture'=>false,'token'=>$token,'thumbprint'=>$profile['thumbprint'],'content'=>$item['Content']]);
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
    $pending=workspace_ezz_pending_send($document);
    $fullId=$pending['body']['DocumentSignatures'][0]['PowerOfAttorney']['FullId']??null;
    if ($fullId!==null) {
        $signatureIds=array_column($signatures,'EntityId');
        $authorities=array_filter($message['Entities']??[],static function(array $entity) use ($signatureIds,$fullId): bool {
            $actual=$entity['PowerOfAttorneyInfo']['FullId']??[];
            return ($entity['EntityType']??'')==='Attachment' && ($entity['AttachmentType']??'')==='PowerOfAttorney'
                && in_array($entity['ParentEntityId']??null,$signatureIds,true)
                && workspace_ezz_archive_guid($actual['RegistrationNumber']??null)===$fullId['RegistrationNumber']
                && ($actual['IssuerInn']??null)===$fullId['IssuerInn'] && ($actual['RepresentativeInn']??null)===$fullId['RepresentativeInn'];
        });
        if (!$authorities) throw new IntegrationServiceError('response','Диадок ещё не подтвердил приложенную к подписи МЧД.');
    }
    return $attachment;
}

function workspace_ezz_diadoc_send_body(array $document,string $signature,string $patchId,?array $fullId=null): array {
    $signed=['ParentEntityId'=>$document['entity_id'],'Signature'=>$signature,'PatchedContentId'=>$patchId];
    if ($fullId!==null) {
        $signed['PowerOfAttorney']=['FullId'=>[
            'RegistrationNumber'=>$fullId['RegistrationNumber'],'IssuerInn'=>$fullId['IssuerInn'],
            'RepresentativeInn'=>$fullId['RepresentativeInn'],
        ],'UseDefault'=>false];
    }
    return ['BoxId'=>$document['box_id'],'ToBoxId'=>workspace_ezz_document_version($document)['data']['carrierBox'],
        'DraftId'=>$document['message_id'],'DocumentSignatures'=>[$signed]];
}

function workspace_ezz_send_retry_matches(array $prepared,array $document,array $reference): bool {
    return ($prepared['posted']??false)===true && ($prepared['operationId']??null)===$document['operation_id']
        && (int)$document['revision']>(int)$prepared['revision']
        && ($reference['messageId']??null)===($prepared['messageId']??null)
        && ($reference['entityId']??null)===($prepared['entityId']??null);
}

function workspace_ezz_pending_send(array $document): ?array {
    if (empty($document['send_pending_json'])) return null;
    $pending=json_decode($document['send_pending_json'],true,flags:JSON_THROW_ON_ERROR);
    if (($pending['revision']??null)!==(int)$document['revision']
        || ($pending['body']['DraftId']??null)!==$document['message_id']
        || ($pending['body']['DocumentSignatures'][0]['ParentEntityId']??null)!==$document['entity_id']
        || ($pending['operationId']??null)!==workspace_ezz_send_operation_id($document,$pending['body']??[])) {
        throw new ApiError('ezz_pending','Не удалось сверить предыдущую отправку. Проверьте документ в Диадоке.',409);
    }
    $item=$pending['body']['DocumentSignatures'][0];
    $normalized=workspace_ezz_diadoc_send_body($document,$item['Signature'],$item['PatchedContentId'],
        $item['PowerOfAttorney']['FullId']??null);
    if ($pending['body']!=$normalized) throw new ApiError('ezz_pending','Реквизиты предыдущей отправки изменились.',409);
    $pending['body']=$normalized;
    return $pending;
}

function workspace_ezz_send_operation_id(array $document,array $body): string {
    $item=$body['DocumentSignatures'][0]??[];
    $parts=[$document['operation_id'],$document['revision'],$body['BoxId']??'',$body['ToBoxId']??'',
        $body['DraftId']??'',$item['ParentEntityId']??'',$item['Signature']??'',$item['PatchedContentId']??''];
    if (isset($item['PowerOfAttorney'])) {
        $poa=$item['PowerOfAttorney']['FullId']??[];
        array_push($parts,$poa['RegistrationNumber']??'',$poa['IssuerInn']??'',$poa['RepresentativeInn']??'');
    }
    return 'ezz-send-'.hash('sha256',implode('|',$parts));
}

function workspace_ezz_send_draft(array $table,int $id,array $input): void {
    if (($input['confirmed']??false)!==true) throw new ApiError('ezz_confirmation','Подтвердите отправку ЭЗЗ.',422);
    if (workspace_ezz_fixture_enabled()) {
        $document=workspace_ezz_sendable_document($table,$id,$input['revision']??null);
        workspace_ezz_fixture_transition($table,$id,'draft','sent','',(int)$document['revision'],$document['message_id']);
        return;
    }
    if (!workspace_ezz_send_enabled() || !is_int($input['revision']??null)) {
        throw new ApiError('ezz_send_disabled','Подписание и отправка ЭЗЗ ещё не подключены.',403);
    }
    $resume=($input['resume']??false)===true;
    $before=workspace_ezz_document($id);
    $pending=$before ? workspace_ezz_pending_send($before) : null;
    if ($resume && (!$pending || (int)$before['revision']!==$input['revision'])) {
        throw new ApiError('ezz_changed','Обновите статус заявки перед повторной отправкой.',409);
    }
    if (!$resume && $pending) throw new ApiError('ezz_pending','Предыдущая отправка ещё проверяется. Обновите заявку.',409);
    $prepared=$_SESSION['ezz_prepared_send']??[];
    $token=$input['token']??null;
    $signature=$input['signature']??null;
    $decoded=is_string($signature) && strlen($signature)<=409600 ? base64_decode($signature,true) : false;
    if (!$resume && (!is_string($token) || !hash_equals((string)($prepared['token']??''),$token)
        || ($prepared['recordId']??null)!==$id || ($prepared['revision']??null)!==$input['revision']
        || ($prepared['expires']??0)<time()
        || !$decoded || strlen($decoded)>307200)) {
        throw new ApiError('ezz_sign','Подготовьте и подпишите актуальный титул заново.',422);
    }
    $signatureHash=$resume ? null : hash('sha256',$decoded);
    if (!$resume) {
        session_start();
        $sameToken=($_SESSION['ezz_prepared_send']['token']??null)===$token;
        $sameSignature=($_SESSION['ezz_prepared_send']['signatureHash']??$signatureHash)===$signatureHash;
        if ($sameToken && $sameSignature) $_SESSION['ezz_prepared_send']['signatureHash']=$signatureHash;
        session_write_close();
        if (!$sameToken || !$sameSignature) throw new ApiError('ezz_sign','Подготовленная подпись изменилась. Откройте актуальный черновик.',409);
    } else {
        $prepared=['operationId'=>$before['operation_id'],'revision'=>(int)$before['revision'],
            'messageId'=>$before['message_id'],'entityId'=>$before['entity_id'],'posted'=>true];
    }
    workspace_ezz_diadoc_observe($table,$id);
    $observed=workspace_ezz_document($id);
    if (!$observed || $observed['operation_id']!==($prepared['operationId']??null)) {
        throw new ApiError('ezz_changed','Черновик был отменён или заменён. Откройте актуальный документ.',409);
    }
    if (in_array($observed['state'],['sent','accepted','rejected'],true) && (int)$observed['revision']>$input['revision']) {
        $origin=wquery("SELECT reference_json FROM trip_ezz_transitions WHERE record_id=? AND revision=? AND state='draft'",
            [$id,$prepared['revision']])->fetchColumn();
        $reference=$origin ? json_decode($origin,true,flags:JSON_THROW_ON_ERROR) : [];
        if (workspace_ezz_send_retry_matches($prepared,$observed,$reference)) return;
        throw new ApiError('ezz_external_version','Заявка уже отправлена в Диадоке. Откройте её текущий статус.',409);
    }
    $document=workspace_ezz_sendable_document($table,$id,$input['revision']);
    if ($document['message_id']!==($prepared['messageId']??null) || $document['entity_id']!==($prepared['entityId']??null)) {
        throw new ApiError('ezz_sign','Подготовленная подпись относится к другой версии черновика.',409);
    }
    $lock='ezz-post-'.$document['operation_id'];
    if (!(bool)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()) {
        throw new ApiError('ezz_pending','Заявка уже обрабатывается. Проверьте её статус.',409);
    }
    $db=workspace_db();
    $posted=($prepared['posted']??false)===true;
    try {
        $db->beginTransaction();
        $current=workspace_ezz_sendable_document($table,$id,$input['revision'],true);
        $stored=workspace_ezz_pending_send($current);
        if (($stored!==null)!==$resume) throw new ApiError('ezz_pending','Обновите статус предыдущей отправки.',409);
        $data=workspace_ezz_document_version($current)['data'];
        $access=integration_diadoc_access(true);
        $message=workspace_ezz_diadoc_message($access,$current['box_id'],$current['message_id']);
        if (($message['MessageType']??'')==='Draft') {
            if (workspace_ezz_diadoc_draft_recycled($message,$current)) throw new ApiError('ezz_changed','Черновик удалён.',409);
            workspace_ezz_diadoc_require_new_number($access,$data,$current['message_id']);
            try {
                if (!$stored) {
                    $profile=workspace_ezz_diadoc_mchd_config(runtime_config(),$data['shipperInn']);
                    if (($profile!==null && ($prepared['signingProfile']??null)!==$profile)
                        || ($profile===null && !empty($prepared['signingProfile']['fullId']))) {
                        throw new ApiError('ezz_sign','Настройки МЧД изменились. Подготовьте подпись заново.',409);
                    }
                    $body=workspace_ezz_diadoc_send_body($current,$signature,$prepared['patchedContentId'],
                        $prepared['signingProfile']['fullId']??null);
                    $operationId=workspace_ezz_send_operation_id($current,$body);
                    $stored=['revision'=>(int)$current['revision'],'operationId'=>$operationId,'body'=>$body];
                    session_start();
                    $samePreparation=($_SESSION['ezz_prepared_send']['token']??null)===$token
                        && ($_SESSION['ezz_prepared_send']['signatureHash']??null)===$signatureHash;
                    session_write_close();
                    if (!$samePreparation) throw new ApiError('ezz_sign','Подготовка подписи изменилась. Повторите отправку.',409);
                    wquery('UPDATE trip_ezz_documents SET send_pending_json=? WHERE record_id=?',[wjson($stored),$id]);
                }
                // Commit before the call. A process crash or timeout must preserve the identical signed request.
                $db->commit();
                $db->beginTransaction();
                $latest=workspace_ezz_document($id);
                if (!$latest || $latest['operation_id']!==$current['operation_id']
                    || (int)$latest['revision']!==(int)$current['revision']) {
                    if ($latest && $latest['operation_id']===$current['operation_id']
                        && in_array($latest['state'],['sent','accepted','rejected'],true)) {
                        $db->commit();
                        if ($resume) return;
                        throw new ApiError('ezz_external_version','Заявка отправлена в Диадоке вне текущей операции.',409);
                    }
                    throw new ApiError('ezz_changed','Версия черновика изменилась. Обновите заявку.',409);
                }
                try {
                    $current=workspace_ezz_sendable_document($table,$id,$input['revision'],true);
                    if (workspace_ezz_pending_send($current)!=$stored) throw new ApiError('ezz_pending','Сохранённый запрос изменился.',409);
                    $profile=workspace_ezz_diadoc_mchd_config(runtime_config(),$data['shipperInn']);
                    if ($profile!==null && ($stored['body']['DocumentSignatures'][0]['PowerOfAttorney']['FullId']??null)!==$profile['fullId']) {
                        throw new ApiError('ezz_pending','Предыдущая отправка использовала другую подпись. Сверьте её статус перед повтором.',409);
                    }
                    if (!$resume) {
                        session_start();
                        $samePreparation=($_SESSION['ezz_prepared_send']['token']??null)===$token
                            && ($_SESSION['ezz_prepared_send']['signatureHash']??null)===$signatureHash;
                        if ($samePreparation) $_SESSION['ezz_prepared_send']['posted']=true;
                        session_write_close();
                        if (!$samePreparation) throw new ApiError('ezz_sign','Подготовка подписи изменилась. Повторите отправку.',409);
                    }
                } catch (ApiError $error) {
                    // This new reservation has never been submitted. An earlier uncertain request stays reserved.
                    if (!$resume) {
                        wquery('UPDATE trip_ezz_documents SET send_pending_json=NULL WHERE record_id=? AND operation_id=? AND revision=?',
                            [$id,$current['operation_id'],$input['revision']]);
                        $db->commit();
                    }
                    throw $error;
                }
                $posted=true;
                $message=integration_diadoc_request($access,'/SendDraft',[
                    'operationId'=>$stored['operationId']],$stored['body']);
                $attachment=workspace_ezz_sent_message($message,$current);
            } catch (IntegrationServiceError $error) {
                // A lost response must be reconciled with the original draft before retrying.
                $message=workspace_ezz_diadoc_message($access,$current['box_id'],$current['message_id']);
                if (($message['MessageType']??'')==='Draft') {
                    if (!$resume && in_array($error->httpStatus,[400,401,402,403,422],true)
                        && !workspace_ezz_diadoc_draft_recycled($message,$current)) {
                        wquery('UPDATE trip_ezz_documents SET send_pending_json=NULL WHERE record_id=?',[$id]);
                        $db->commit();
                        throw new ApiError('ezz_send_rejected','Черновик сохранён. Диадок отклонил отправку. '.workspace_ezz_diadoc_error_message($error),422);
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
    if (!$posted) throw new ApiError('ezz_external_version','Заявка отправлена в Диадоке вне текущей операции. Откройте её статус.',409);
}
