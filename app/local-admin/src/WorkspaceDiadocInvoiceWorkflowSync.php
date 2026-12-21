<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceWorkflowTransport.php';

function diadoc_invoice_workflow_sync_claim(?int $documentId): ?array {
    return workspace_transaction(static function() use ($documentId): ?array {
        $operation=wquery("SELECT o.*,w.state AS workflow_state,w.document_id,w.approval_at,w.bucket,w.source_revision,
                w.comparison_revision
            FROM diadoc_invoice_workflow_operations o
            JOIN diadoc_invoice_workflow w ON w.id=o.workflow_id
            WHERE o.available_at<=UTC_TIMESTAMP(6)
                AND (o.state IN ('queued','awaiting_diadoc')
                    OR (o.state='processing' AND o.lease_until<=UTC_TIMESTAMP(6))
                    OR (o.state='confirmed' AND o.operation='prepare' AND w.state='approved'))
            ".($documentId===null ? '' : 'AND w.document_id=?')."
            ORDER BY o.available_at,o.id LIMIT 1 FOR UPDATE",$documentId===null ? [] : [$documentId])->fetch();
        if (!$operation) return null;
        $operation['lease_token']=bin2hex(random_bytes(16));
        wquery("UPDATE diadoc_invoice_workflow_operations SET state='processing',attempts=attempts+1,
            lease_token=?,lease_until=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6)) WHERE id=?",
            [$operation['lease_token'],$operation['id']]);
        return $operation;
    });
}

function diadoc_invoice_workflow_sync_current(array $operation,array $payload,bool $beforeSend): bool {
    $row=wquery(diadoc_invoice_catalog_query(true,true).' AND d.id=?',[$operation['document_id']])->fetch();
    if (!$row || diadoc_incoming_invoice_source($row)==='manual'
        || $row['approved_at']!==$operation['approval_at'] || $row['approved_revision']!==$operation['source_revision']
        || ($payload['sourceRevision']??null)!==$operation['source_revision']
        || ($payload['comparisonRevision']??null)!==$operation['comparison_revision']
        || !diadoc_invoice_workflow_package_matches($payload['documents'])) return false;
    if (!empty($payload['incomingInvoiceV2'])) {
        if ($operation['operation']==='revoke') return true;
        $record=diadoc_invoice_workflow_record($row);
        $package=json_decode($record['decision_package']??'null',true);
        return !$row['revoked'] && !$row['review_revoked']
            && diadoc_invoice_workflow_package_matches($package['invoice']??[])
            && (!$beforeSend || !empty($payload['dispatch']) || $operation['workflow_state']==='approved'
                || diadoc_rate_receipts([(int)$row['id']]) || diadoc_invoice_workflow_comparison_current($row,$payload));
    }
    if ($row['revoked'] && (in_array($operation['operation'],['reject','revoke'],true) || $operation['workflow_state']==='approved')) return true;
    if ($row['review_revoked'] && $operation['operation']==='revoke') return true;
    $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
    if (!$table) return false;
    $boxes=[];
    [$bucket,$inn]=diadoc_invoice_catalog_decision($row,diadoc_invoice_catalog_directories($table),$boxes,diadoc_invoice_exclusions());
    if ($bucket!==$operation['bucket'] || !diadoc_invoice_approval_current($row,$bucket,$inn)) return false;
    if (!$beforeSend || $operation['operation']!=='prepare' || $operation['workflow_state']==='approved') return true;
    if ($bucket==='carriers') {
        $snapshot=wquery('SELECT comparison FROM diadoc_invoice_workflow WHERE id=?',[$operation['workflow_id']])->fetchColumn();
        $comparison=json_decode(is_string($snapshot) ? $snapshot : 'null',true);
        if (!is_array($comparison)) return false;
        $lines=$comparison['lines']??[];
        if (!is_array($lines)) return false;
        foreach ($lines as $line) {
            if (!is_array($line) || (($line['key']??null)==='idle' && empty($line['supplement']))) return false;
        }
    }
    return diadoc_invoice_workflow_comparison_current($row,$payload);
}

function diadoc_invoice_workflow_sync_result(
    array $operation,array $payload,array $config,?callable $request,bool $observePreparation=false,?array $signatureScope=null
): array {
    if (diadoc_incoming_invoice_legacy_preparation_requires_hold($operation,$payload,$config)) {
        return [['outcome'=>'legacy_package_held']];
    }
    $documents=$payload['documents'];
    if ($operation['operation']==='revoke') {
        $request??=diadoc_invoice_workflow_remote_requester();
        $sent=!empty($payload['incomingInvoiceV2']) ? diadoc_incoming_invoice_revocation_sent($operation) : [];
        $flows=[];
        $results=array_map(static function(array $row) use ($request,$sent,&$flows): array {
            $document=diadoc_invoice_workflow_remote_document($row);
            $key=diadoc_invoice_workflow_remote_key($document);
            if (isset($sent[$key])) {
                $flows[]=[];
                return $sent[$key];
            }
            $remote=diadoc_invoice_workflow_remote_docflow($row,$document,$request);
            $flows[]=$remote['Docflow'];
            $revocation=$remote['Docflow']['Revocation']??[];
            $status=$revocation['RevocationStatus']??null;
            [$outcome,$message]=match (true) {
                $status==='RevocationAccepted' && ($revocation['IsFinished']??false)===true
                    =>['revoked','Диадок подтвердил аннулирование.'],
                $status==='RevocationRejected'
                    =>['revocation_declined','Контрагент отклонил последнее предложение. Откройте счёт в Диадоке.'],
                $status==='RevocationIsRequestedByMe'
                    =>['revocation_requested','Диадок ожидает ответ контрагента на предложение об аннулировании.'],
                default=>['manual_required','Оформите или подпишите предложение об аннулировании в карточке Диадока.'],
            };
            return ['outcome'=>$outcome,'message'=>$message,'documentUrl'=>diadoc_invoice_workflow_document_url($document),
                'evidence'=>['revocationStatus'=>$status,'document'=>$document]];
        },$documents);
        $target=diadoc_incoming_invoice_signer_target($config);
        if (empty($payload['incomingInvoiceV2']) || ($config['DIADOC_INCOMING_INVOICE_WORKFLOW_V2']??null)!=='1'
            || !isset($target['TargetUserId'])) return $results;
        return diadoc_incoming_invoice_revocation_tasks($operation,$payload,$flows,$results,$target,$request,
            static function(array $progress,array $next) use ($operation): void {
                if (!diadoc_invoice_workflow_sync_current($operation,$next,true)) {
                    throw new IntegrationServiceError('invoice_revision','Комплект изменился перед передачей поручения.');
                }
                diadoc_invoice_workflow_sync_record_progress($operation,$progress,$next);
            });
    }
    if ($operation['operation']==='prepare') {
        $signatureScope??=diadoc_incoming_invoice_signature_scope($documents);
        $documents=$signatureScope['documents'];
    }
    $primaryRequired=$signatureScope['primaryRequired']??false;
    $inspections=array_map(static fn(array $document): array=>diadoc_invoice_workflow_remote_inspect(
        $document,$config,$request,requirePrimarySignature:$primaryRequired),$documents);
    if ($operation['operation']==='prepare') {
        if ($observePreparation) {
            return array_map(static function(array $inspection): array {
                if ($inspection['revoked'] || $inspection['rejected']) {
                    return ['outcome'=>$inspection['revoked'] ? 'revoked' : 'rejected','evidence'=>$inspection['evidence']];
                }
                return diadoc_invoice_workflow_sync_accounting_proof($inspection)
                    ?? ['outcome'=>'manual_required','message'=>'Проверьте ранее начатое поручение прежнему получателю в Диадоке.'];
            },$inspections);
        }
        if (!empty($payload['incomingInvoiceV2']) && $operation['workflow_state']!=='approved') {
            return diadoc_incoming_invoice_send_signatures($operation,$payload,$inspections,$config,$request,
                static function(array $progress,array $next,?array $beforeSend=null) use ($operation,$signatureScope): void {
                    if ($beforeSend!==null) {
                        $wait=diadoc_incoming_invoice_prepare_wait_reason($operation,$beforeSend,$currentScope);
                        if ($wait!==null) throw new IntegrationServiceError('invoice_support_pending',$wait);
                        if ($currentScope!==$signatureScope || !diadoc_invoice_workflow_sync_current($operation,$beforeSend,true)) {
                            throw new IntegrationServiceError('invoice_revision','Счёт или сверка изменились перед отправкой документа.');
                        }
                    }
                    diadoc_invoice_workflow_sync_record_progress($operation,array_filter($progress),$next);
                },$primaryRequired);
        }
        if ($operation['workflow_state']!=='approved') {
            return diadoc_invoice_workflow_sync_prepare($operation,$payload,$inspections,$config,$request,$primaryRequired);
        }
        $previous=$primaryRequired && !empty($payload['incomingInvoiceV2'])
            ? json_decode($operation['result']??'[]',true)??[] : [];
        $results=[];
        foreach ($inspections as $index=>$inspection) {
            if ($inspection['revoked'] || $inspection['rejected']) {
                $results[$index]=['outcome'=>$inspection['revoked'] ? 'revoked' : 'rejected','evidence'=>$inspection['evidence']];
                continue;
            }
            $proof=diadoc_invoice_workflow_sync_accounting_proof($inspection);
            $old=$previous[$index]??[];
            $identity=diadoc_invoice_workflow_remote_key($inspection['evidence']['matchedDocument']??[]);
            if ($proof===null && !$inspection['revocationRequested'] && $identity!==null
                && diadoc_invoice_workflow_remote_key($old['evidence']['matchedDocument']??[])===$identity
                && (($old['completionKind']??null)==='receipt_signature' || ($old['outcome']??null)==='primary_signature_pending')) {
                $proof=['outcome'=>'primary_signature_pending','evidence'=>$inspection['evidence']];
            }
            $results[$index]=$proof??diadoc_invoice_workflow_sync_inactive_request($inspection);
        }
        return $results;
    }
    $results=[];
    foreach ($documents as $index=>$document) {
        $inspection=$inspections[$index];
        if ($inspection['revoked'] || $inspection['rejected']) {
            $results[]=['outcome'=>$inspection['revoked'] ? 'revoked' : 'rejected','evidence'=>$inspection['evidence']];
            continue;
        }
        $action=in_array('RejectParticipantTitleSigning',$inspection['actions'],true) ? 'reject' : 'revoke';
        $results[]=diadoc_invoice_workflow_remote_prepare($document,$action,$payload['reason']??null,
            $operation['idempotency_key'],$config,$request,$inspection);
    }
    return $results;
}

function diadoc_invoice_workflow_remote_key(array $document): ?string {
    $box=integration_diadoc_id($document['boxId']??null);
    $message=integration_diadoc_id($document['messageId']??null);
    $entity=integration_diadoc_id($document['entityId']??null);
    return $box!==null && $message!==null && $entity!==null ? hash('sha256',$box.'/'.$message.'/'.$entity) : null;
}

function diadoc_incoming_invoice_revocation_sent(array $operation): array {
    $saved=[];
    foreach (json_decode($operation['result']??'[]',true)??[] as $result) {
        $outcome=$result['outcome']??null;
        $status=$result['evidence']['revocationStatus']??null;
        if (($outcome==='revocation_requested' && $status==='RevocationIsRequestedByMe')
            || ($outcome==='revoked' && $status==='RevocationAccepted')) {
            $key=diadoc_invoice_workflow_remote_key($result['evidence']['document']??[]);
            if ($key!==null) $saved[$key]=$result;
        }
    }
    return $saved;
}

function diadoc_incoming_invoice_revocation_tasks(
    array $operation,array $payload,array $flows,array $results,array $target,callable $request,callable $checkpoint
): array {
    $targetUser=$target['TargetUserId'];
    $pinned=$payload['revocationTaskTarget']??$targetUser;
    foreach ($payload['documents'] as $index=>$source) {
        if ($results[$index]['outcome']!=='manual_required') continue;
        $document=diadoc_invoice_workflow_remote_document($source);
        $key=hash('sha256',wjson($document));
        $resolution=$flows[$index]['Resolution']??[];
        $taskId=diadoc_invoice_workflow_remote_target_request_id($resolution,['TargetUserId'=>$pinned],true,
            DIADOC_INVOICE_REVOCATION_TASK_LABEL,$document['entityId']);
        $oldTask=$payload['revocationTasks'][$key]??null;
        $pending=($resolution['IsFinished']??null)===false || in_array($resolution['ResolutionStatus']??null,
            ['PrimarySignatureRequested','ApprovementRequested','ApprovementSignatureRequested','ActionsRequested'],true);
        if ($taskId!==null) {
            $payload['revocationTaskTarget']=$pinned;
            $payload['revocationTasks'][$key]=['id'=>$taskId]+($oldTask??[]);
        } elseif ($pinned===$targetUser && empty($oldTask['id']) && !$pending) {
            $actions=$request('/GetDocumentActions',$document,null);
            $available=array_column($actions['Actions']??[],'Type');
            if (in_array('RequestApprovement',$available,true) && in_array('RequestRevocation',$available,true)) {
                $comment=$oldTask['comment']??diadoc_invoice_workflow_revocation_task_comment($oldTask===null ? ($payload['reason']??null) : null);
                $payload['revocationTaskTarget']=$pinned;
                $payload['revocationTasks'][$key]=['id'=>null,'comment'=>$comment];
                $checkpoint($results,$payload);
                $taskId=diadoc_invoice_workflow_remote_revocation_task($document,$target,$operation['idempotency_key'],$comment,$request);
                $payload['revocationTasks'][$key]['id']=$taskId;
            }
        }
        if ($taskId!==null) {
            $results[$index]['evidence']['revocationTaskId']=$taskId;
            $results[$index]['message']='Поручение передано подписанту. Ожидается отправка предложения в Диадоке.';
            if (($oldTask['id']??null)!==$taskId) $checkpoint($results,$payload);
        } elseif ($pinned!==$targetUser || !empty($oldTask['id'])) {
            $results[$index]['message']='Проверьте ранее переданное поручение на аннулирование в Диадоке.';
        } elseif ($pending) {
            $results[$index]['message']='В Диадоке уже есть активное поручение по документу. Проверьте его и оформите аннулирование в карточке Диадока.';
        }
    }
    return $results;
}

function diadoc_incoming_invoice_send_signatures(
    array $operation,array $payload,array $inspections,array $config,?callable $request,callable $checkpoint,
    bool $primaryRequired=false
): array {
    $documents=$payload['documents'];
    $results=array_map('diadoc_invoice_workflow_sync_accounting_proof',$inspections);
    $previous=$payload['dispatch']??[];
    $confirmed=[];
    foreach (json_decode($operation['result']??'[]',true)??[] as $result) {
        $identity=diadoc_invoice_workflow_remote_key($result['evidence']['matchedDocument']??[]);
        if ($identity!==null && in_array($result['outcome'],['requested','signed'],true)
            && (!$primaryRequired || ($result['completionKind']??null)!=='receipt_signature')) {
            $confirmed[$identity]=true;
        }
    }
    $seen=[];
    $pending=[];
    foreach ($documents as $index=>$row) {
        $document=diadoc_invoice_workflow_remote_document($row);
        $identity=diadoc_invoice_workflow_remote_key($document);
        $id=hash('sha256',wjson(array_map('integration_diadoc_id',array_values($document))));
        if (isset($seen[$id])) {
            throw new IntegrationServiceError('invoice_packet','Проверьте исходные документы закрывающего комплекта.');
        }
        $seen[$id]=true;
        if (!isset($inspections[$index])) continue;
        $inspection=$inspections[$index];
        if (($inspection['evidence']['matchedDocument']??null)!==$document) {
            throw new IntegrationServiceError('invoice_packet','Проверьте исходные документы закрывающего комплекта.');
        }
        if ($results[$index]!==null) continue;
        if ($inspection['revoked'] || $inspection['rejected'] || $inspection['revocationRequested']
            || isset($confirmed[$identity]) || (!empty($previous[$id]) && !$inspection['canRequestAccounting'])) {
            return [diadoc_invoice_workflow_sync_inactive_request($inspection)];
        }
        if (!$inspection['canRequestAccounting']) {
            return [['outcome'=>'manual_required','message'=>$primaryRequired
                ? 'Для УПД нужно подготовить подпись в Диадоке.'
                : 'Для одного из закрывающих документов нужно подготовить подпись в Диадоке.']];
        }
        $receipt=$inspection['receiptOnly'];
        $pending[$id]=['index'=>$index,'document'=>$document,'inspection'=>$inspection,'receipt'=>$receipt,
            'comment'=>$receipt ? 'Подпишите извещение о получении в карточке входящего документа Диадока.' : ''];
    }
    if (!$pending) return $results;
    $unconfirmed=['outcome'=>'request_unconfirmed','message'=>'Диадок ещё не подтвердил поручения по всем документам сообщения.'];
    $packets=[];
    foreach ($payload['signaturePackets']??[] as $key=>$members) {
        $remaining=array_intersect_key($pending,$members);
        foreach ($remaining as $id=>$entry) {
            if ($entry['receipt']!==$members[$id]) return [diadoc_invoice_workflow_sync_inactive_request($entry['inspection'])];
        }
        if (array_diff_key($members,$seen)) {
            throw new IntegrationServiceError('invoice_packet','Список документов ранее отправленного поручения изменился.');
        }
        if ($remaining && count($remaining)===count($members)) {
            $packets[$key]=$remaining;
        } else {
            // A partial confirmation must not create another patch with a smaller body and a different operation ID.
            foreach ($remaining as $entry) $results[$entry['index']]=$unconfirmed;
        }
        $pending=array_diff_key($pending,$members);
    }
    $messages=[];
    foreach ($pending as $id=>$entry) {
        if (!empty($previous[$id])) {
            // Preserve the operation key of a single-document V2 attempt made before packet dispatch.
            $packets[hash('sha256',$operation['idempotency_key'].$id)]=[$id=>$entry];
            continue;
        }
        $document=$entry['document'];
        $messages[$document['boxId'].'/'.$document['messageId']][$id]=$entry;
    }
    foreach ($messages as $message=>$entries) {
        ksort($entries,SORT_STRING);
        $key=hash('sha256',wjson([$operation['idempotency_key'],$message,array_keys($entries)]));
        $packets[$key]=$entries;
    }
    if (!$packets) return $results;
    $target=diadoc_invoice_workflow_remote_target($config);
    $request??=diadoc_invoice_workflow_remote_requester();
    foreach ($packets as $key=>$entries) {
        $beforeSend=$payload;
        $entriesByIndex=[];
        foreach ($entries as $id=>$entry) {
            $payload['signaturePackets'][$key][$id]=$entry['receipt'];
            $payload['dispatch'][$id]=true;
            $entriesByIndex[$entry['index']]=$entry;
        }
        $checkpoint($results,$payload,$beforeSend);
        $sent=diadoc_invoice_workflow_remote_send_packet($entriesByIndex,$target,$key,$request);
        foreach (array_keys($sent) as $index) {
            $fresh=diadoc_invoice_workflow_remote_inspect($documents[$index],$config,$request,requirePrimarySignature:$primaryRequired);
            if ($fresh['revoked'] || $fresh['rejected'] || $fresh['revocationRequested']) {
                $results[$index]=diadoc_invoice_workflow_sync_inactive_request($fresh);
                $checkpoint($results,$payload);
                return array_filter($results);
            }
            $results[$index]=diadoc_invoice_workflow_sync_accounting_proof($fresh)??$unconfirmed;
        }
        $checkpoint($results,$payload);
    }
    return $results;
}

function diadoc_invoice_workflow_sync_accounting_proof(array $inspection): ?array {
    if ($inspection['rejected'] || $inspection['revoked'] || $inspection['revocationRequested']) return null;
    if ($inspection['accountingSigned']) {
        return ['outcome'=>'signed','evidence'=>$inspection['evidence'],'completionKind'=>$inspection['completionKind']];
    }
    if ($inspection['requestedForTarget'] && (!$inspection['receiptOnly'] || !$inspection['receiptConfirmed'])) {
        return ['outcome'=>'requested','evidence'=>$inspection['evidence'],
            'completionKind'=>$inspection['receiptOnly'] ? 'receipt_signature' : 'document_signature'];
    }
    return null;
}

function diadoc_invoice_workflow_sync_prepare(
    array $operation,array $payload,array $inspections,array $config,?callable $request,bool $primaryRequired
): array {
    $proofs=array_map('diadoc_invoice_workflow_sync_accounting_proof',$inspections);
    $resolved=array_filter($proofs);
    if (count($resolved)===count($inspections)) return $resolved;
    $previous=array_intersect_key(json_decode($operation['result']??'[]',true)??[],$inspections);
    foreach ($inspections as $index=>$inspection) {
        if ($proofs[$index]===null && in_array($previous[$index]['outcome']??null,['requested','request_unconfirmed'],true)) {
            $previous[$index]=diadoc_invoice_workflow_sync_inactive_request($inspection);
            return $previous;
        }
    }
    if ($resolved && isset($payload['dispatch'])) {
        $resolved[]=['outcome'=>'request_inactive','message'=>'Диадок подтвердил поручение только по части комплекта. Проверьте все документы в Диадоке.'];
        return $resolved;
    }

    $documents=array_intersect_key($payload['documents'],$inspections);
    $entities=array_map('diadoc_invoice_workflow_remote_document',$documents);
    $messages=array_unique(array_map(static fn(array $entity): string=>$entity['boxId'].'/'.$entity['messageId'],$entities));
    if (count($messages)!==1 || $resolved) {
        $message=$resolved ? 'Часть комплекта уже обрабатывается в Диадоке. Проверьте комплект целиком.'
            : 'Документы комплекта находятся в разных сообщениях. Бухгалтерии требуется обработать комплект в Диадоке.';
        return [['outcome'=>'manual_required','message'=>$message]];
    }

    $entries=[];
    $dispatch=[];
    foreach ($inspections as $index=>$inspection) {
        if (!$inspection['canRequestAccounting']) {
            if (isset($payload['dispatch'])) {
                return [diadoc_invoice_workflow_sync_inactive_request($inspection)];
            }
            if ($primaryRequired) {
                return [['outcome'=>'manual_required','message'=>'Для УПД нужно подготовить подпись в Диадоке.']];
            }
            if ($inspection['receiptOnly'] && !$inspection['receiptConfirmed'] && !$inspection['signatureRequestPending']) {
                return [['outcome'=>'receipt_manual_required','message'=>'Бухгалтерии требуется подписать извещение в Диадоке.']];
            }
            return [['outcome'=>'unsupported','message'=>'Для одного из документов комплекта Диадок не предложил подпись или извещение. Проверьте состояние всего комплекта в Диадоке.']];
        }
        $receipt=$inspection['receiptOnly'];
        $dispatch[$index]=$receipt;
        $entries[$index]=['document'=>$entities[$index],'inspection'=>$inspection,'receipt'=>$receipt,
            'comment'=>$receipt ? 'Подпишите извещение о получении в карточке входящего документа Диадока.' : ''];
    }
    if (isset($payload['dispatch']) && $payload['dispatch']!==$dispatch) {
        return [['outcome'=>'request_inactive','message'=>'Доступные действия Диадока изменились после отправки комплекта. Проверьте документы в Диадоке.']];
    }
    if (!diadoc_invoice_workflow_sync_current($operation,$payload,true)) {
        throw new IntegrationServiceError('invoice_revision','Комплект или расходы по рейсам изменились. Нужно проверить счёт.');
    }
    $payload['dispatch']=$dispatch;
    diadoc_invoice_workflow_sync_record_progress($operation,array_fill_keys(array_keys($entries),['outcome'=>'sending']),$payload);
    $request??=diadoc_invoice_workflow_remote_requester();
    $results=diadoc_invoice_workflow_remote_send_packet($entries,$payload['accountingTarget'],$operation['idempotency_key'],$request);
    foreach ($results as &$result) {
        $result['outcome']='request_unconfirmed';
        $result['message']='Диадок принял запрос. Ожидается подтверждение активных поручений по всему комплекту.';
    }
    unset($result);
    diadoc_invoice_workflow_sync_record_progress($operation,$results);
    foreach ($documents as $index=>$document) {
        $fresh=diadoc_invoice_workflow_remote_inspect($document,$config,$request,requirePrimarySignature:$primaryRequired);
        if ($fresh['rejected'] || $fresh['revoked'] || $fresh['revocationRequested']) {
            $results[$index]=diadoc_invoice_workflow_sync_inactive_request($fresh);
        } else {
            $results[$index]=diadoc_invoice_workflow_sync_accounting_proof($fresh)??$results[$index];
        }
    }
    return $results;
}

function diadoc_invoice_workflow_sync_inactive_request(array $inspection): array {
    return ['outcome'=>'request_inactive','evidence'=>$inspection['evidence']??[],
        'message'=>'Диадок больше не показывает активное поручение этому получателю. Проверьте карточку и адресата в Диадоке.'];
}

function diadoc_invoice_workflow_sync_record_progress(array $operation,array $results,?array $payload=null): void {
    $changed=wquery('UPDATE diadoc_invoice_workflow_operations
        SET result=?,payload=COALESCE(?,payload),lease_until=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6))
        WHERE id=? AND lease_token=? AND lease_until>UTC_TIMESTAMP(6)',
        [wjson($results),$payload===null ? null : wjson($payload),$operation['id'],$operation['lease_token']])->rowCount();
    if (!$changed) throw new IntegrationServiceError('invoice_lease','Счёт уже проверяет другой обработчик.');
}

function diadoc_invoice_workflow_sync_finish(array $operation,string $state,?string $workflowState,array $result,
    int $delay,?string $error=null,?bool $primarySignaturePending=null): void {
    if ($operation['operation']==='revoke' && $operation['workflow_state']==='revoked' && $state==='failed') {
        $state='awaiting_diadoc';
        $workflowState=null;
        $delay=max($delay,300);
    }
    workspace_transaction(static function() use ($operation,$state,$workflowState,$result,$delay,$error,$primarySignaturePending): void {
        $changed=wquery("UPDATE diadoc_invoice_workflow_operations SET state=?,result=?,last_error=?,
            available_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),lease_token=NULL,lease_until=NULL,
            finished_at=IF(? IN ('confirmed','cancelled','failed'),UTC_TIMESTAMP(6),NULL)
            WHERE id=? AND lease_token=?",[$state,wjson($result),$error,$delay,$state,$operation['id'],$operation['lease_token']])->rowCount();
        if (!$changed) return;
        if ($primarySignaturePending!==null) {
            $update=$primarySignaturePending
                ? "JSON_SET(decision_package,'$.primarySignaturePending',CAST('true' AS JSON))"
                : "JSON_REMOVE(decision_package,'$.primarySignaturePending')";
            wquery("UPDATE diadoc_invoice_workflow SET decision_package=$update
                WHERE id=? AND state=? AND COALESCE(JSON_CONTAINS_PATH(decision_package,'one','$.primarySignaturePending'),0)<>?",
                [$operation['workflow_id'],$operation['workflow_state'],(int)$primarySignaturePending]);
        }
        if ($workflowState===null && $error!==null) {
            wquery('UPDATE diadoc_invoice_workflow SET updated_at=UTC_TIMESTAMP(6) WHERE id=?',[$operation['workflow_id']]);
        }
        if ($workflowState===null) return;
        wquery("UPDATE diadoc_invoice_workflow SET state=?,
            approved_at=IF(? IN ('approved','accepted'),COALESCE(approved_at,UTC_TIMESTAMP(6)),approved_at),
            accepted_at=IF(?='accepted',COALESCE(accepted_at,UTC_TIMESTAMP(6)),accepted_at)
            WHERE id=? AND state=?",[$workflowState,$workflowState,$workflowState,$operation['workflow_id'],$operation['workflow_state']]);
    });
}

function diadoc_invoice_workflow_observe_failed_preparations(?int $documentId,array $config,?callable $request): void {
    $operations=wquery("SELECT o.*,w.document_id,w.approval_at,w.source_revision FROM diadoc_invoice_workflow_operations o
        JOIN diadoc_invoice_workflow w ON o.workflow_id=w.id
        JOIN diadoc_invoice_approvals a ON w.document_id=a.document_id AND w.approval_at=a.approved_at
            AND w.source_revision=a.source_revision
        WHERE o.operation='prepare' AND o.state='failed' AND w.state='operation_failed'
            AND (w.last_action='approve' OR o.payload->>'$.legacyPackageDispatchBlocked'='true')
            AND o.available_at<=UTC_TIMESTAMP(6)
            AND (JSON_SEARCH(o.result,'one','requested',NULL,'$[*].outcome') IS NOT NULL
                OR JSON_SEARCH(o.result,'one','signed',NULL,'$[*].outcome') IS NOT NULL
                OR JSON_SEARCH(o.result,'one','request_unconfirmed',NULL,'$[*].outcome') IS NOT NULL
                OR (o.payload->>'$.legacyPackageDispatchBlocked'='true' AND JSON_CONTAINS_PATH(o.payload,'one','$.dispatch')))"
        .($documentId===null ? '' : ' AND w.document_id=?')
        .' ORDER BY o.available_at,o.id LIMIT 2',$documentId===null ? [] : [$documentId])->fetchAll();
    foreach ($operations as $operation) {
        $payload=json_decode($operation['payload'],true,64,JSON_THROW_ON_ERROR);
        if (!is_array($payload)) continue;
        $saved=diadoc_incoming_invoice_saved_preparation($operation,$payload);
        if ($saved!==null) {
            try {
                $request??=diadoc_invoice_workflow_remote_requester();
                $payload['recoveryObservation']=diadoc_incoming_invoice_inspect_saved_preparation($saved,$config,$request);
            } catch (IntegrationServiceError $error) {
                $payload['recoveryObservation']=[['outcome'=>'unavailable']];
            }
            if (diadoc_incoming_invoice_advance_saved_preparation($operation,$payload)) continue;
        }
        // The worker never re-opens or replaces the old attempt. A newer decision wins the compare-and-set.
        wquery("UPDATE diadoc_invoice_workflow_operations o JOIN diadoc_invoice_workflow w ON o.workflow_id=w.id
            SET o.payload=?,o.available_at=TIMESTAMPADD(MINUTE,10,UTC_TIMESTAMP(6))
            WHERE o.id=? AND o.state='failed' AND w.state='operation_failed' AND o.available_at=?",
            [wjson($payload),$operation['id'],$operation['available_at']]);
    }
}

function diadoc_invoice_workflow_sync(?callable $request=null,?array $config=null): int {
    $config??=runtime_config();
    if (($config['DIADOC_INVOICE_WORKFLOW_ENABLED']??null)!=='1' || !diadoc_invoice_workflow_storage_ready()) return 0;
    $documentLimit=$config['DIADOC_INVOICE_WORKFLOW_DOCUMENT_ID']??'';
    $documentId=$documentLimit==='' ? null : filter_var($documentLimit,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($documentId===false) throw new IntegrationServiceError('diadoc_workflow_config','Проверьте идентификатор счёта для запуска обработки.');
    $processed=0;
    while ($processed<12 && ($operation=diadoc_invoice_workflow_sync_claim($documentId))) {
        $processed++;
        $payload=json_decode($operation['payload'],true);
        $previous=json_decode($operation['result']??'[]',true)??[];
        if (diadoc_incoming_invoice_legacy_preparation_requires_hold($operation,is_array($payload) ? $payload : null,$config)) {
            $payload=is_array($payload) ? $payload : [];
            $payload['legacyPackageDispatchBlocked']=true;
            $message=diadoc_incoming_invoice_legacy_preparation_unsent($payload,$previous)
                ? 'Прежняя подготовка остановлена. Для передачи проверьте оригиналы полного комплекта, включая УПД или акт.'
                : 'Сверьте прежнее поручение в Диадоке. Для передачи требуется подтверждённый полный комплект с УПД или актом.';
            diadoc_invoice_workflow_sync_record_progress($operation,$previous,$payload);
            diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$previous,0,$message);
            continue;
        }
        $signatureScope=null;
        if ($operation['operation']==='prepare' && !empty($payload['incomingInvoiceV2']) && !empty($payload['documents'])
            && ($wait=diadoc_incoming_invoice_prepare_wait_reason($operation,$payload,$signatureScope))!==null) {
            diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$previous,300,$wait);
            continue;
        }
        if (!is_array($payload) || empty($payload['documents']) || !diadoc_invoice_workflow_sync_current($operation,$payload,true)) {
            if ($operation['operation']==='revoke' && !empty($payload['incomingInvoiceV2']) && !empty($payload['documents'])
                && !diadoc_invoice_workflow_package_matches($payload['documents'])) {
                diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$previous,300,
                    'Ожидается доступ к оригиналам документов комплекта.');
                continue;
            }
            $wasRequested=(bool)array_intersect(['sending','requested','request_unconfirmed','awaiting_signature','signed'],
                array_column($previous,'outcome'));
            diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$previous,0,$wasRequested
                ? 'Комплект изменился после запроса подписи. Проверьте уже отправленное поручение в Диадоке.'
                : 'Комплект или расходы по рейсам изменились. Нужно проверить счёт.');
            continue;
        }
        try {
            $operationConfig=$config;
            $observePreparation=false;
            if ($operation['operation']==='prepare') {
                if (!empty($payload['incomingInvoiceV2']) && $signatureScope===null) {
                    throw new IntegrationServiceError('invoice_packet','Не удалось подтвердить документы для подписи.');
                }
                $signatureScope??=diadoc_incoming_invoice_signature_scope($payload['documents']);
                if (!empty($payload['incomingInvoiceV2'])) {
                    $person=diadoc_incoming_invoice_signer_target($config);
                    $pinned=$payload['accountingTarget']??[];
                    $beganDispatch=!empty($payload['dispatch']) || !empty($payload['signaturePackets']);
                    if ($pinned && $pinned!==$person && ($operation['workflow_state']==='approved' || $beganDispatch)) {
                        $observePreparation=$operation['workflow_state']!=='approved';
                        $person=$pinned;
                    } elseif ($person && $pinned && $pinned!==$person && !$beganDispatch) {
                        // A target saved before the first POST can still be replaced by the configured signer.
                        unset($payload['accountingTarget']);
                    }
                    if (!$person) {
                        diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$previous,300,
                            'Укажите именного подписанта Входящих счетов в Диадоке.');
                        continue;
                    }
                    $operationConfig['DIADOC_INVOICE_WORKFLOW_TARGET_USER_ID']=$person['TargetUserId']??'';
                    $operationConfig['DIADOC_INVOICE_WORKFLOW_TARGET_DEPARTMENT_ID']=$person['TargetDepartmentId']??'';
                }
                $target=diadoc_invoice_workflow_remote_target($operationConfig);
                if (isset($payload['accountingTarget']) && $payload['accountingTarget']!==$target) {
                    $previous[]=['outcome'=>'request_inactive'];
                    diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$previous,0,
                        'После начала обработки изменился адресат бухгалтерии. Проверьте уже отправленные поручения в Диадоке.');
                    continue;
                }
                if ($target===[]) {
                    diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$previous,0,
                        'Укажите в настройках Диадока одного получателя запроса: сотрудника или подразделение бухгалтерии.');
                    continue;
                }
                if (!isset($payload['accountingTarget'])) {
                    $payload['accountingTarget']=$target;
                    wquery('UPDATE diadoc_invoice_workflow_operations SET payload=? WHERE id=? AND lease_token=?',
                        [wjson($payload),$operation['id'],$operation['lease_token']]);
                }
            }
            $results=diadoc_invoice_workflow_sync_result($operation,$payload,$operationConfig,$request,$observePreparation,$signatureScope);
            if (!diadoc_invoice_workflow_sync_current($operation,$payload,false)) {
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,
                    'Комплект изменился при обработке. Проверьте состояние документов в Диадоке.');
                continue;
            }
            $outcomes=array_values(array_unique(array_column($results,'outcome')));
            $v2Prepare=!empty($payload['incomingInvoiceV2']) && $operation['operation']==='prepare';
            if ($v2Prepare && array_intersect($outcomes,['revoked','rejected'])) {
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,
                    'Диадок сообщил об отказе или аннулировании закрывающего документа. Проверьте комплект счёта.');
            } elseif (in_array('request_inactive',$outcomes,true)) {
                $inactive=array_values(array_filter($results,static fn(array $result): bool=>$result['outcome']==='request_inactive'));
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,$inactive[0]['message']);
            } elseif ($v2Prepare && $operation['workflow_state']==='approved') {
                $signed=count($results)===count($signatureScope['documents']) && $outcomes===['signed'];
                $waitingPrimary=in_array('primary_signature_pending',$outcomes,true);
                diadoc_invoice_workflow_sync_finish($operation,$waitingPrimary ? 'awaiting_diadoc' : 'confirmed',
                    $signed ? 'accepted' : null,$results,300,primarySignaturePending:$waitingPrimary);
            } elseif ($operation['workflow_state']==='approved') {
                $next=match (true) {
                    $outcomes===['signed']=>'accepted',
                    $outcomes===['revoked']=>'revoked',
                    !array_diff($outcomes,['rejected','revoked'])=>'rejected',
                    default=>null,
                };
                $message=array_intersect($outcomes,['revoked','rejected']) && $next===null
                    ? 'В Диадоке отклонена часть комплекта. Проверьте остальные документы.' : null;
                diadoc_invoice_workflow_sync_finish($operation,'confirmed',$next,$results,300,$message);
            } elseif ($operation['operation']==='prepare' && count($results)===count($signatureScope['documents'])
                && !array_diff($outcomes,['requested','signed'])) {
                $next=$outcomes===['signed'] ? 'accepted' : 'approved';
                diadoc_invoice_workflow_sync_finish($operation,'confirmed',$next,$results,60);
            } elseif ($operation['operation']==='reject' && !array_diff($outcomes,['rejected','revoked'])) {
                diadoc_invoice_workflow_sync_finish($operation,'confirmed','rejected',$results,0);
            } elseif ($operation['operation']==='revoke' && count($results)===count($payload['documents'])
                && (!empty($payload['incomingInvoiceV2']) ? !array_diff($outcomes,['revoked','revocation_requested'])
                    : $outcomes===['revoked'])) {
                if (!empty($payload['incomingInvoiceV2'])) {
                    $stored=wquery('SELECT decision_package FROM diadoc_invoice_workflow WHERE id=?',[$operation['workflow_id']])->fetchColumn();
                    $package=json_decode(is_string($stored) ? $stored : 'null',true);
                    if (is_array($package) && diadoc_incoming_invoice_revocation_has_closings($payload,$package)) {
                        try {
                            diadoc_incoming_invoice_finish_revocation($operation,$results);
                        } catch (ApiError $error) {
                            if (!in_array($error->publicCode,['invoice_rate_undo','invoice_actor_unavailable'],true)) throw $error;
                            // Keep the Diadoc proof even when the local transaction rolled back.
                            diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$results,300,
                                'Предложения об аннулировании отправлены. Разноска в ЛК ожидает сверки. '.$error->publicMessage);
                        }
                    } else {
                        diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$results,300,
                            'Ожидается доступ к оригиналу связанного акта или УПД.');
                    }
                } else diadoc_invoice_workflow_sync_finish($operation,'confirmed','revoked',$results,0);
            } elseif (array_intersect($outcomes,['disabled','unsupported','reason_required','reason_invalid'])) {
                $errors=array_values(array_filter($results,static fn(array $result): bool=>
                    in_array($result['outcome'],['disabled','unsupported','reason_required','reason_invalid'],true)));
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,
                    $errors[0]['message']??'Действие недоступно для текущего комплекта в Диадоке.');
            } else {
                $manual=array_values(array_filter($results,static fn(array $result): bool=>
                    in_array($result['outcome'],['manual_required','receipt_manual_required','revocation_requested','revocation_declined','request_unconfirmed'],true)));
                diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$results,300,$manual[0]['message']??null);
            }
        } catch (ApiError $error) {
            diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$previous,300,$error->publicMessage);
        } catch (IntegrationServiceError $error) {
            $stored=wquery('SELECT result FROM diadoc_invoice_workflow_operations WHERE id=?',[$operation['id']])->fetchColumn();
            $previous=json_decode(is_string($stored) ? $stored : '[]',true)??[];
            $blocked=in_array($error->kind,['invoice_revision','invoice_packet'],true);
            $next=$blocked ? 'failed' : ($operation['workflow_state']==='approved' ? 'confirmed' : 'awaiting_diadoc');
            diadoc_invoice_workflow_sync_finish($operation,$next,$blocked ? 'operation_failed' : null,
                $previous,300,mb_substr($error->getMessage(),0,1000));
        }
    }
    if (($config['DIADOC_INCOMING_INVOICE_WORKFLOW_V2']??null)==='1') {
        diadoc_invoice_workflow_observe_failed_preparations($documentId,$config,$request);
    }
    return $processed;
}
