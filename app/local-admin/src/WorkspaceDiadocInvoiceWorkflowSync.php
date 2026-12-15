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
    if (!$row || $row['approved_at']!==$operation['approval_at'] || $row['approved_revision']!==$operation['source_revision']
        || ($payload['sourceRevision']??null)!==$operation['source_revision']
        || ($payload['comparisonRevision']??null)!==$operation['comparison_revision']
        || !diadoc_invoice_workflow_package_matches($payload['documents'])) return false;
    if ($row['revoked'] && ($operation['operation']==='reject' || $operation['workflow_state']==='approved')) return true;
    $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
    if (!$table) return false;
    $boxes=[];
    [$bucket,$inn]=diadoc_invoice_catalog_decision($row,diadoc_invoice_catalog_directories($table),$boxes,diadoc_invoice_exclusions());
    if ($bucket!==$operation['bucket'] || !diadoc_invoice_approval_current($row,$bucket,$inn)) return false;
    return !$beforeSend || $operation['operation']!=='prepare' || $operation['workflow_state']==='approved'
        || diadoc_invoice_workflow_comparison_current($row,$payload);
}

function diadoc_invoice_workflow_sync_result(array $operation,array $payload,array $config,?callable $request): array {
    $documents=$payload['documents'];
    $results=[];
    $isPrepare=$operation['operation']==='prepare';
    $inspections=array_map(static fn(array $document): array=>
        diadoc_invoice_workflow_remote_inspect($document,$config,$request),$documents);
    $previous=json_decode($operation['result']??'[]',true)??[];
    if ($isPrepare && $operation['workflow_state']!=='approved') {
        foreach ($inspections as $index=>$inspection) {
            $signed=$inspection['accountingSigned']??$inspection['signed'];
            if (!$inspection['requestedForTarget'] && !$signed
                && in_array($previous[$index]['outcome']??null,['requested','request_unconfirmed'],true)) {
                $previous[$index]=diadoc_invoice_workflow_sync_inactive_request($inspection);
                return $previous;
            }
            if ($inspection['rejected'] || $inspection['revoked'] || $inspection['revocationRequested']
                || (!empty($inspection['receiptOnly']) && $inspection['receiptConfirmed'] && !$signed)) {
                $previous[$index]=['outcome'=>'unsupported','message'=>$inspection['message']??'Проверьте состояние документа в Диадоке.'];
                return $previous;
            }
            if ($inspection['requestedForTarget'] || $signed) {
                continue;
            }
            if ($inspection['signatureRequestPending']) {
                $previous[$index]=['outcome'=>'unsupported','message'=>'Статус одного из документов комплекта изменился в Диадоке.'];
                return $previous;
            }
            if (!($inspection['canRequestAccounting']??in_array('RequestPrimarySignature',$inspection['actions'],true))) {
                if (!empty($inspection['receiptOnly']) && empty($inspection['receiptConfirmed'])) {
                    $previous[$index]=['outcome'=>'receipt_manual_required','message'=>'Бухгалтерии требуется подписать извещение в Диадоке.',
                        'documentUrl'=>$inspection['documentUrl']];
                    return $previous;
                }
                $previous[$index]=['outcome'=>'unsupported','message'=>'Для одного из документов комплекта Диадок не предложил подпись или извещение. Комплект требует ручной проверки бухгалтерии.',
                    'documentUrl'=>$inspection['documentUrl']];
                return $previous;
            }
        }
    }
    foreach ($documents as $index=>$document) {
        $inspection=$inspections[$index];
        if ($isPrepare && $operation['workflow_state']==='approved') {
            $outcome=match (true) {
                !empty($inspection['revoked'])=>'revoked',
                !empty($inspection['rejected'])=>'rejected',
                !empty($inspection['accountingSigned']??$inspection['signed'])=>'signed',
                !empty($inspection['requestedForTarget'])=>'awaiting_signature',
                default=>'request_inactive',
            };
            $results[]=$outcome==='request_inactive' ? diadoc_invoice_workflow_sync_inactive_request($inspection)
                : ['outcome'=>$outcome,'evidence'=>$inspection['evidence']??[]];
            continue;
        }
        if ($isPrepare) {
            if ($inspection['accountingSigned']??$inspection['signed']) {
                $results[]=['outcome'=>'signed','evidence'=>$inspection['evidence']??[],
                    'completionKind'=>$inspection['completionKind']??null];
                continue;
            }
            $action='sign';
        } elseif (!empty($inspection['revoked']) || !empty($inspection['rejected'])) {
            $results[]=['outcome'=>!empty($inspection['revoked']) ? 'revoked' : 'rejected',
                'evidence'=>$inspection['evidence']??[]];
            continue;
        } else {
            $action=in_array('RejectParticipantTitleSigning',$inspection['actions']??[],true) ? 'reject' : 'revoke';
        }
        if (!diadoc_invoice_workflow_sync_current($operation,$payload,true)) {
            throw new IntegrationServiceError('invoice_revision','Комплект или расходы по рейсам изменились. Нужно проверить счёт.');
        }
        if ($isPrepare && !$inspection['requestedForTarget']) {
            $receipt=!empty($inspection['receiptOnly']);
            if (($previous[$index]['outcome']??null)==='sending' && $previous[$index]['receipt']!==$receipt) {
                $previous[$index]=diadoc_invoice_workflow_sync_inactive_request($inspection);
                return $previous;
            }
            $previous[$index]=['outcome'=>'sending','receipt'=>$receipt];
            diadoc_invoice_workflow_sync_record_progress($operation,$previous);
        }
        $result=diadoc_invoice_workflow_remote_prepare($document,$action,$payload['reason']??null,
            $operation['idempotency_key'],$config,$request,$inspection);
        if ($isPrepare && $result['outcome']==='requested' && !$inspection['requestedForTarget']) {
            $previous[$index]=$result;
            $previous[$index]['outcome']='request_unconfirmed';
            $previous[$index]['message']='Диадок принял запрос. Ожидается подтверждение активного поручения адресату.';
            diadoc_invoice_workflow_sync_record_progress($operation,$previous);
            $fresh=diadoc_invoice_workflow_remote_inspect($document,$config,$request);
            $result=match (true) {
                $fresh['revoked'] || $fresh['rejected'] || $fresh['revocationRequested'] =>
                    diadoc_invoice_workflow_sync_inactive_request($fresh),
                !empty($fresh['accountingSigned']??$fresh['signed']) =>
                    ['outcome'=>'signed','evidence'=>$fresh['evidence']??[],'completionKind'=>$fresh['completionKind']??null],
                !empty($fresh['requestedForTarget']) => $result,
                default => $previous[$index],
            };
        }
        $results[]=$result;
        $previous[$index]=$result;
        diadoc_invoice_workflow_sync_record_progress($operation,$previous);
        if (in_array($result['outcome'],['request_unconfirmed','request_inactive'],true)) return $previous;
    }
    return $results;
}

function diadoc_invoice_workflow_sync_inactive_request(array $inspection): array {
    return ['outcome'=>'request_inactive','evidence'=>$inspection['evidence']??[],
        'message'=>'Диадок больше не показывает активное поручение этому получателю. Проверьте карточку и адресата в Диадоке.'];
}

function diadoc_invoice_workflow_sync_record_progress(array $operation,array $results): void {
    $changed=wquery('UPDATE diadoc_invoice_workflow_operations
        SET result=?,lease_until=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6))
        WHERE id=? AND lease_token=? AND lease_until>UTC_TIMESTAMP(6)',
        [wjson($results),$operation['id'],$operation['lease_token']])->rowCount();
    if (!$changed) throw new IntegrationServiceError('invoice_lease','Счёт уже проверяет другой обработчик.');
}

function diadoc_invoice_workflow_sync_finish(array $operation,string $state,?string $workflowState,array $result,
    int $delay,?string $error=null): void {
    workspace_transaction(static function() use ($operation,$state,$workflowState,$result,$delay,$error): void {
        $changed=wquery("UPDATE diadoc_invoice_workflow_operations SET state=?,result=?,last_error=?,
            available_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),lease_token=NULL,lease_until=NULL,
            finished_at=IF(? IN ('confirmed','cancelled','failed'),UTC_TIMESTAMP(6),NULL)
            WHERE id=? AND lease_token=?",[$state,wjson($result),$error,$delay,$state,$operation['id'],$operation['lease_token']])->rowCount();
        if (!$changed) return;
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
        if (!is_array($payload) || empty($payload['documents']) || !diadoc_invoice_workflow_sync_current($operation,$payload,true)) {
            $wasRequested=(bool)array_intersect(['sending','requested','request_unconfirmed','awaiting_signature','signed'],
                array_column($previous,'outcome'));
            diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$previous,0,$wasRequested
                ? 'Комплект изменился после запроса подписи. Проверьте уже отправленное поручение в Диадоке.'
                : 'Комплект или расходы по рейсам изменились. Нужно проверить счёт.');
            continue;
        }
        try {
            if ($operation['operation']==='prepare') {
                $target=diadoc_invoice_workflow_remote_target($config);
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
            $results=diadoc_invoice_workflow_sync_result($operation,$payload,$config,$request);
            if (!diadoc_invoice_workflow_sync_current($operation,$payload,false)) {
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,
                    'Комплект изменился при обработке. Проверьте состояние документов в Диадоке.');
                continue;
            }
            $outcomes=array_unique(array_column($results,'outcome'));
            if (in_array('request_inactive',$outcomes,true)) {
                $inactive=array_values(array_filter($results,static fn(array $result): bool=>$result['outcome']==='request_inactive'));
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,$inactive[0]['message']);
            } elseif ($operation['workflow_state']==='approved') {
                $next=match (true) {
                    $outcomes===['signed']=>'accepted',
                    !array_diff($outcomes,['rejected','revoked'])=>'rejected',
                    default=>null,
                };
                $message=array_intersect($outcomes,['revoked','rejected']) && $next===null
                    ? 'В Диадоке отклонена часть комплекта. Проверьте остальные документы.' : null;
                diadoc_invoice_workflow_sync_finish($operation,'confirmed',$next,$results,300,$message);
            } elseif ($operation['operation']==='prepare' && count($results)===count($payload['documents'])
                && !array_diff($outcomes,['requested','signed'])) {
                $next=$outcomes===['signed'] ? 'accepted' : 'approved';
                diadoc_invoice_workflow_sync_finish($operation,'confirmed',$next,$results,60);
            } elseif ($operation['operation']==='reject' && !array_diff($outcomes,['rejected','revoked'])) {
                diadoc_invoice_workflow_sync_finish($operation,'confirmed','rejected',$results,0);
            } elseif (array_intersect($outcomes,['disabled','unsupported','reason_required','reason_invalid'])) {
                $errors=array_values(array_filter($results,static fn(array $result): bool=>
                    in_array($result['outcome'],['disabled','unsupported','reason_required','reason_invalid'],true)));
                diadoc_invoice_workflow_sync_finish($operation,'failed','operation_failed',$results,0,
                    $errors[0]['message']??'Действие недоступно для текущего комплекта в Диадоке.');
            } else {
                $manual=array_values(array_filter($results,static fn(array $result): bool=>
                    in_array($result['outcome'],['manual_required','receipt_manual_required','revocation_requested','request_unconfirmed'],true)));
                diadoc_invoice_workflow_sync_finish($operation,'awaiting_diadoc',null,$results,300,$manual[0]['message']??null);
            }
        } catch (IntegrationServiceError $error) {
            $stored=wquery('SELECT result FROM diadoc_invoice_workflow_operations WHERE id=?',[$operation['id']])->fetchColumn();
            $previous=json_decode(is_string($stored) ? $stored : '[]',true)??[];
            $blocked=$error->kind==='invoice_revision';
            $next=$blocked ? 'failed' : ($operation['workflow_state']==='approved' ? 'confirmed' : 'awaiting_diadoc');
            diadoc_invoice_workflow_sync_finish($operation,$next,$blocked ? 'operation_failed' : null,
                $previous,300,mb_substr($error->getMessage(),0,1000));
        }
    }
    return $processed;
}
