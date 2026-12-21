<?php
declare(strict_types=1);

function diadoc_incoming_invoice_initial_preparation_failed(?array $record,?array $operation): bool {
    if (($record['state']??null)!=='operation_failed'
        || !in_array($record['last_action']??null,['prepare','approve'],true)
        || !empty($record['approved_at']) || !empty($record['accepted_at']) || !empty($record['decision_package'])
        || ($operation['state']??null)!=='failed' || ($operation['operation']??null)!=='prepare') return false;
    $payload=json_decode($operation['payload']??'null',true);
    $results=json_decode($operation['result']??'null',true);
    if (!is_array($payload) || empty($payload['documents']) || !empty($payload['incomingInvoiceV2'])
        || !is_array($results) || !diadoc_incoming_invoice_legacy_preparation_unsent($payload,$results)) return false;
    return !empty($payload['legacyPackageDispatchBlocked'])
        || ($record['last_action']==='prepare' && array_column($results,'outcome')===['unsupported']);
}

function diadoc_incoming_invoice_legacy_preparation_unsent(array $payload,array $results): bool {
    return !array_key_exists('dispatch',$payload) && !array_key_exists('signaturePackets',$payload)
        && (!$results || (count($results)===1 && array_column($results,'outcome')===['unsupported']));
}

function diadoc_incoming_invoice_legacy_preparation_requires_hold(array $operation,?array $payload,array $config): bool {
    return ($config['DIADOC_INCOMING_INVOICE_WORKFLOW_V2']??null)==='1'
        && ($operation['operation']??null)==='prepare' && empty($payload['incomingInvoiceV2']);
}

function diadoc_incoming_invoice_archive_decision(array $record,?array $operation,string $action): void {
    workspace_audit(['label'=>'История решения по входящему счёту','category'=>'diadoc-invoice-workflow',
        'before'=>['document'=>(int)$record['document_id'],'workflow'=>$record,'operation'=>$operation],
        'after'=>['document'=>(int)$record['document_id'],'action'=>$action]]);
}

function diadoc_incoming_invoice_saved_preparation(array $operation,array $payload): ?array {
    if (($operation['operation']??null)!=='prepare' || ($operation['state']??null)!=='failed') return null;
    $previous=json_decode($operation['result']??'[]',true)??[];
    $target=$payload['accountingTarget']??[];
    $user=diadoc_invoice_workflow_remote_guid($target['TargetUserId']??null);
    $department=diadoc_invoice_workflow_remote_guid($target['TargetDepartmentId']??null);
    if (!is_array($previous) || ($user===null)===($department===null)) return null;
    $proved=[];
    foreach ($previous as $result) {
        if (!in_array($result['outcome']??null,['request_unconfirmed','requested','signed'],true)) continue;
        $key=diadoc_invoice_workflow_remote_key($result['evidence']['matchedDocument']??[]);
        if ($key!==null) $proved[$key]=$result;
    }
    $documents=[];
    foreach ($payload['documents']??[] as $index=>$row) {
        if (!is_array($row)) return null;
        $key=diadoc_invoice_workflow_remote_key([
            'boxId'=>$row['box_id']??null,'messageId'=>$row['message_id']??null,'entityId'=>$row['entity_id']??null,
        ]);
        if ($key!==null && empty($payload['incomingInvoiceV2']) && is_bool($payload['dispatch'][$index]??null)) {
            $proved[$key]??=['completionKind'=>$payload['dispatch'][$index] ? 'receipt_signature' : 'document_signature'];
        }
        if (isset($proved[$key])) $documents[$key]=$row;
    }
    if (!$documents || count($documents)!==count($proved)) return null;
    return ['documents'=>$documents,'proved'=>$proved,'user'=>$user,'department'=>$department];
}

function diadoc_incoming_invoice_inspect_saved_preparation(array $saved,array $config,callable $request): array {
    $config['DIADOC_INVOICE_WORKFLOW_TARGET_USER_ID']=$saved['user']??'';
    $config['DIADOC_INVOICE_WORKFLOW_TARGET_DEPARTMENT_ID']=$saved['department']??'';
    $readOnly=static function(string $path,array $parameters,?array $body) use ($request): array {
        if (!in_array($path,['/V5/GetDocflows','/GetDocumentActions','/GetDocumentHistory','/V3/GetDocument'],true)) {
            throw new LogicException('Only Diadoc lookups are allowed for a failed preparation.');
        }
        return $request($path,$parameters,$body);
    };
    $proofs=[];
    foreach ($saved['documents'] as $key=>$row) {
        $prior=$saved['proved'][$key];
        $primary=($prior['completionKind']??null)==='document_signature'
            || ($prior['evidence']['resolutionStatus']??null)==='PrimarySignatureRequested';
        $read=diadoc_invoice_workflow_remote_inspect($row,$config,$readOnly,requirePrimarySignature:$primary);
        $proof=diadoc_invoice_workflow_sync_accounting_proof($read);
        $priorRequest=$prior['evidence']['requestId']??null;
        $sameRequest=$priorRequest===null || (integration_diadoc_id($priorRequest)!==null
            && integration_diadoc_id($proof['evidence']['requestId']??null)===integration_diadoc_id($priorRequest));
        $outcome=match (true) {
            $read['revoked']=>'revoked',
            $read['rejected']=>'rejected',
            $proof!==null && ($proof['outcome']==='signed' || $sameRequest)=>$proof['outcome'],
            default=>'unconfirmed',
        };
        $proofs[$key]=['outcome'=>$outcome,'evidence'=>$read['evidence'],'completionKind'=>$proof['completionKind']??null];
    }
    return $proofs;
}

function diadoc_incoming_invoice_observed_signature_results(array $scope,array $proofs): ?array {
    if (empty($scope['documents'])) return null;
    $matched=[];
    foreach ($scope['documents'] as $index=>$source) {
        $key=diadoc_invoice_workflow_remote_key(diadoc_invoice_workflow_remote_document($source));
        $proof=$proofs[$key]??null;
        if (!in_array($proof['outcome']??null,['requested','signed'],true)
            || (!empty($scope['primaryRequired']) && ($proof['completionKind']??null)!=='document_signature')) return null;
        $matched[$index]=$proof;
    }
    return $matched;
}

function diadoc_incoming_invoice_recovery_list_kind(?array $workflow,?array $operation): ?string {
    if (($workflow['state']??null)!=='operation_failed' || ($operation['operation']??null)!=='prepare'
        || ($operation['state']??null)!=='failed') return null;
    $payload=json_decode($operation['payload']??'null',true);
    if (!is_array($payload)) return null;
    if (diadoc_incoming_invoice_initial_preparation_failed($workflow,$operation)) return 'unsent';

    $saved=diadoc_incoming_invoice_saved_preparation($operation,$payload);
    if ($saved===null) return null;
    $observed=$payload['recoveryObservation']??[];
    if (diadoc_incoming_invoice_agreed_before_signature_failure($workflow)
        && is_array($observed) && !array_diff_key($saved['documents'],$observed)
        && !array_diff(array_column($observed,'outcome'),['requested','signed'])
        && count(array_column($observed,'outcome'))===count($saved['documents'])) return 'agreed_previous';

    $previous=json_decode($operation['result']??'[]',true)??[];
    foreach ($previous as $attempt) {
        if (($attempt['outcome']??null)!=='request_inactive') continue;
        $evidence=$attempt['evidence']??[];
        $key=diadoc_invoice_workflow_remote_key($evidence['matchedDocument']??[]);
        if (!isset($saved['documents'][$key])) continue;
        if (empty($payload['incomingInvoiceV2'])
            && in_array($saved['documents'][$key]['document_type']??null,['XmlProformaInvoice','ProformaInvoice'],true)
            && ($saved['proved'][$key]['completionKind']??null)==='receipt_signature'
            && ($evidence['resolutionStatus']??null)==='ApprovementRequested') {
            return diadoc_incoming_invoice_agreed_before_signature_failure($workflow)
                ? 'agreed_previous_receipt' : 'previous_receipt';
        }
        return 'check_previous';
    }
    return null;
}

function diadoc_incoming_invoice_recovery_list_status(string $kind,?string $packageState): array {
    return match ($kind) {
        'unsent'=>$packageState==='complete'
            ? ['stage'=>'ready_for_approval','status'=>'Можно согласовать','nextStep'=>'Откройте счёт и согласуйте комплект.']
            : ['stage'=>'employee_review','status'=>'Требуется сверка','nextStep'=>'Проверьте комплект счёта.'],
        'agreed_previous'=>$packageState==='waiting_closing'
            ? ['stage'=>'waiting_closing','status'=>'Согласован · Ожидает УПД или акт','nextStep'=>'После поступления сверьте комплект.']
            : ['stage'=>'diadoc_attention','status'=>'Согласован · Прежнее поручение','nextStep'=>'Сверьте прежнее поручение с комплектом.'],
        'previous_receipt','agreed_previous_receipt'=>$packageState==='waiting_closing'
            ? ['stage'=>'waiting_closing','status'=>($kind==='agreed_previous_receipt' ? 'Согласован · ' : '').'Ожидает УПД или акт',
                'nextStep'=>'После получения документа сверьте прежнее поручение в Диадоке.']
            : ['stage'=>'diadoc_attention','status'=>$kind==='agreed_previous_receipt'
                ? 'Согласован · Прежнее поручение' : 'Прежнее поручение по счёту',
                'nextStep'=>'Проверьте комплект и адресата в Диадоке.'],
        'check_previous'=>['stage'=>'diadoc_attention','status'=>'Поручение требует проверки','nextStep'=>'Проверьте адресата в Диадоке.'],
    };
}

function diadoc_incoming_invoice_previous_receipt_wait_reason(string $nextStep,array $comparison): string {
    $reasons=[];
    foreach ($comparison['lines']??[] as $line) {
        if (($line['supplement']??null)!=='idle' || ($line['issue']??null)!=='Нет суммы простоя в рейсе'
            || !is_int($line['trip']??null) || $line['trip']<=0 || !is_int($line['incomingMinor']??null)) continue;
        $reasons[]='Сверьте простой по рейсу №'.$line['trip'].'. В счёте указано '.workspace_trip_amount_label($line['incomingMinor']).' ₽.';
    }
    return implode(' ',[$nextStep,...$reasons]);
}

function diadoc_incoming_invoice_recovery_package_state(array $row,array $item,array $documents): ?string {
    if (!$documents) return null;
    [$package,,,$originalStatus]=diadoc_incoming_invoice_prepare_package($row,[
        'invoice'=>$documents,'registerRequired'=>!empty($item['needsRegister']),
    ],$item['sellerInn']);
    if ($package['waitReason']===null) return 'complete';
    return $originalStatus==='current' && $package['waitingForClosing'] ? 'waiting_closing' : null;
}

function diadoc_incoming_invoice_unchanged_after_posting(array $row,array $record,array $payload): bool {
    $receipt=diadoc_rate_receipts([(int)$row['id']])[(int)$row['id']]??null;
    $snapshot=json_decode($record['comparison']??'null',true);
    $posted=json_decode($receipt['snapshot']??'null',true);
    if (!$receipt || !is_array($snapshot) || !is_array($posted) || !empty($receipt['reversed_at'])
        || $receipt['identity_hash']!==($snapshot['identity']??null) || $receipt['revision']!==($snapshot['revision']??null)
        || (int)$receipt['actor_id']!==(int)$record['decided_by'] || ($posted['lines']??null)!==($snapshot['lines']??null)) return false;
    $expected=$payload['comparisonRecords']??[];
    $ids=array_values(array_column($expected,'id'));
    if (!$ids) return false;
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $trips=array_column(wquery("SELECT r.id,r.row_num,r.updated_at FROM records r JOIN table_definitions t ON t.id=r.table_id
        WHERE t.slug='vyvoz' AND r.archived=FALSE AND r.id IN ($slots) ORDER BY r.id FOR UPDATE",$ids)->fetchAll(),null,'id');
    if (count($trips)!==count($ids)) return false;
    $own=[];
    foreach ($snapshot['lines'] as $line) {
        $own[$line['recordId']][$line['key']]=($own[$line['recordId']][$line['key']]??0)+$line['incomingMinor'];
    }
    [$claims,$legacy]=diadoc_rate_trip_cost_facts($ids,$row['approved_bucket']==='terminals');
    $plans=workspace_trip_carrier_idle_facts(array_column(array_filter($expected,static fn(array $trip): bool=>
        isset($trip['carrierIdle'])),'id'));
    foreach ($expected as $number=>$trip) {
        $id=$trip['id'];
        $before=$trip['claims']??[];
        foreach ($own[$id]??[] as $key=>$amount) $before[$key]=['number'=>$snapshot['number'],'amount'=>$amount];
        if ((int)$trips[$id]['row_num']!==(int)$number || $trips[$id]['updated_at']>$receipt['posted_at']
            || ($claims[$id]??[])!=$before || ($legacy[$id]??[])!=($trip['legacy']??[])
            || ($plans[$id]??null)!=($trip['carrierIdle']??null)) return false;
    }
    return true;
}

function diadoc_incoming_invoice_advance_saved_preparation(array $operation,array $payload): bool {
    // The old protocol did not retain a verified final package. Its observation is informational.
    if (empty($payload['incomingInvoiceV2']) || empty($payload['recoveryObservation'])) return false;
    if (!array_diff(array_column($payload['recoveryObservation'],'outcome'),['unavailable'])) return false;
    return workspace_transaction(static function() use ($operation,$payload): bool {
        $row=wquery(diadoc_invoice_catalog_query(point:true,approval:true).' AND d.id=? FOR UPDATE',
            [$operation['document_id']])->fetch();
        if (!$row || $row['approved_at']!==$operation['approval_at'] || $row['approved_revision']!==$operation['source_revision']
            || $row['revoked'] || $row['review_revoked']) return false;
        $record=diadoc_invoice_workflow_record($row,true);
        $current=wquery('SELECT * FROM diadoc_invoice_workflow_operations WHERE id=? FOR UPDATE',[$operation['id']])->fetch();
        if (!diadoc_incoming_invoice_agreed_before_signature_failure($record) || !$current
            || (int)$current['workflow_id']!==(int)$record['id'] || $current['state']!=='failed'
            || $current['payload']!==$operation['payload'] || $current['available_at']!==$operation['available_at']
            || $record['comparison_revision']!==($payload['comparisonRevision']??null)
            || ($payload['sourceRevision']??null)!==$row['approved_revision']
            || (!diadoc_invoice_workflow_comparison_current($row,$payload)
                && !diadoc_incoming_invoice_unchanged_after_posting($row,$record,$payload))) return false;
        $decision=json_decode($record['decision_package']??'null',true);
        if (!is_array($decision)) return false;
        [$package,$transport]=diadoc_incoming_invoice_prepare_package($row,$decision,$row['approved_inn']);
        if ($package['waitReason']!==null || diadoc_invoice_workflow_package_status($payload['documents'],true)!=='current'
            || !diadoc_incoming_invoice_prepare_transport_covers($transport,$payload['documents'])) return false;
        $scope=diadoc_incoming_invoice_signature_scope($payload['documents'],$package['closings']);
        $results=$scope===null ? null : diadoc_incoming_invoice_observed_signature_results($scope,$payload['recoveryObservation']);
        if ($results===null) return false;
        $signed=array_unique(array_column($results,'outcome'))===['signed'];
        try {
            diadoc_incoming_invoice_as_actor((int)$record['decided_by'],static function() use ($record,$current): void {
                diadoc_incoming_invoice_archive_decision($record,$current,'restore_confirmed_preparation');
            });
        } catch (ApiError $error) {
            if ($error->publicCode!=='invoice_actor_unavailable') throw $error;
            return false;
        }
        wquery("UPDATE diadoc_invoice_workflow_operations SET state='confirmed',result=?,payload=?,last_error=NULL,
            finished_at=UTC_TIMESTAMP(6),available_at=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6)) WHERE id=?",
            [wjson($results),wjson($payload),$operation['id']]);
        wquery("UPDATE diadoc_invoice_workflow SET state=?,approved_at=COALESCE(approved_at,UTC_TIMESTAMP(6)),
            accepted_at=IF(?,COALESCE(accepted_at,UTC_TIMESTAMP(6)),accepted_at),
            decision_package=JSON_REMOVE(decision_package,'$.primarySignaturePending') WHERE id=?",
            [$signed ? 'accepted' : 'approved',(int)$signed,$record['id']]);
        return true;
    });
}

function diadoc_incoming_invoice_recovery_reason(array $payload): ?string {
    $observation=$payload['recoveryObservation']??null;
    if (!is_array($observation)) return null;
    $outcomes=array_unique(array_column($observation,'outcome'));
    if (!$outcomes) return null;
    if ($outcomes===['unavailable']) return 'Состояние прежнего поручения пока не удалось прочитать в Диадоке. ЛК повторит проверку.';
    if (!array_diff($outcomes,['signed','requested'])) {
        $checked=$outcomes===['signed'] ? 'Диадок подтвердил подписи по прежнему поручению.'
            : 'Диадок подтвердил прежнее поручение.';
        return $checked.' Сверьте его с текущим комплектом в Диадоке. Решение по счёту сохранено.';
    }
    return 'Диадок не подтвердил все прежние поручения. Сверьте их с текущим комплектом в Диадоке.';
}
