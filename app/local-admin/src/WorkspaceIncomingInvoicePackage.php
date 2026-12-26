<?php
declare(strict_types=1);

function diadoc_incoming_invoice_signature_package_reason(
    array $expected,array $closings,array $transport,string $invoiceStatus,bool $registerRequired,?string $registerKey,
    ?bool &$waitingForClosing=null
): ?string {
    if ($invoiceStatus!=='current') return 'Ожидается доступ к оригиналу счёта или его реестра.';
    $present=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$transport),true);
    $missing=[];
    foreach ($expected as $key=>$kind) {
        if ($kind==='unknown' || ($kind==='register' ? $key!==$registerKey : !isset($present[$key]))) $missing[$kind]=true;
    }
    $waitingForClosing=!$closings || !$transport || isset($missing['act']) || isset($missing['upd']);
    if ($registerRequired && $registerKey===null) $missing['register']=true;
    if (isset($missing['unknown'])) return 'Уточняется состав связанных документов Диадока.';
    if ($missing) {
        $names=array_intersect_key(['act'=>'акт','upd'=>'УПД','register'=>'реестр'],$missing);
        return 'Ожидаются подтверждённые оригиналы комплекта ('.implode(', ',array_values($names)).').';
    }
    if (!$closings || !$transport) return 'Решение сохранено. Ожидается УПД или акт.';
    return null;
}

function diadoc_incoming_invoice_equivalent_registers(array $expected,array $register): array {
    $alternatives=$register['equivalent_register_entities']??[];
    if (!empty($register['employee_choice'])) {
        array_push($alternatives,...($register['unselected_register_entities']??[]));
    }
    array_push($alternatives,...($register['cancelled_register_entities']??[]));
    foreach ($alternatives as $entity) {
        $key=diadoc_incoming_invoice_transport_key(['entity_id'=>$entity]+$register);
        if ($key!==null && ($expected[$key]??null)==='register') unset($expected[$key]);
    }
    return $expected;
}

function diadoc_incoming_invoice_prepare_package(array $row,array $package,?string $seller): array {
    if (!diadoc_incoming_invoice_links_ready()) {
        $package['waitReason']='Ожидается обновление поиска связанных документов.';
        $package['waitingForClosing']=false;
        $package['accountingManifest']=null;
        $package['closings']??=[];
        return [$package,[],null,'unavailable'];
    }
    $expected=array_filter($package['expectedOriginals']??[],static fn(string $kind): bool=>$kind!=='unknown');
    $previous=[];
    $savedClosings=[];
    $registerClosingIdentities=$package['registerClosingIdentities']??[];
    // A reference-based match depends on the current set of candidates, even
    // if the bytes and archive version of the previous UPD have not changed.
    foreach ($package['closings']??[] as $document) {
        $transport=$document['transport']??[];
        $key=diadoc_incoming_invoice_transport_key($transport);
        if ($key!==null && !empty($document['registerReferenceProof'])) {
            $registerClosingIdentities[$key]??=$document['identity'];
            continue;
        }
        $savedClosings[]=$document;
        if ($key===null || (($document['kind']??null)==='upd' && empty($document['function']))) continue;
        $version=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? AND pending=0',
            [$transport['box_id'],$transport['message_id']])->fetchColumn();
        if (is_string($version) && $version===($transport['archive_version']??null)) $previous[$key]=true;
    }
    $closing=diadoc_incoming_invoice_closings($row,$expected,$previous);
    $known=[];
    foreach ([...$savedClosings,...$closing] as $document) {
        $key=diadoc_incoming_invoice_transport_key($document['transport']??[]);
        if ($key===null) continue;
        $expected[$key]??=$document['kind'];
        if ($expected[$key]!==$document['kind']) $expected[$key]='unknown';
        if (isset($registerClosingIdentities[$key]) && $registerClosingIdentities[$key]!==$document['identity']) continue;
        if (!empty($document['registerReferenceProof'])) $registerClosingIdentities[$key]=$document['identity'];
        // A refresh may replace archive metadata for the same verified original.
        if (!isset($known[$key]) || $known[$key]['identity']===$document['identity']) $known[$key]=$document;
    }
    $package['closings']=array_values($known);
    if ($registerClosingIdentities) $package['registerClosingIdentities']=$registerClosingIdentities;
    $transport=array_values(array_filter(diadoc_incoming_invoice_transport_items($package['closings']),
        static fn(array $document): bool=>diadoc_invoice_workflow_package_status([$document],true)==='current'));

    [$register,$ambiguous]=diadoc_invoice_catalog_register($row,$seller);
    $registerKey=$register===null ? null : diadoc_incoming_invoice_transport_key($register);
    if ($registerKey!==null) $expected[$registerKey]='register';
    foreach ($package['invoice']??[] as $index=>$document) {
        if ($index!==0 && ($key=diadoc_incoming_invoice_transport_key($document))!==null) $expected[$key]='register';
        foreach ($document['content_entities']??[] as $entity) {
            if ($entity===$document['entity_id']) continue;
            $attached=['entity_id'=>$entity]+$document;
            if (($key=diadoc_incoming_invoice_transport_key($attached))!==null) $expected[$key]='register';
        }
    }

    $package['registerRequired']=!empty($package['registerRequired']) || $ambiguous
        || in_array('register',$expected,true);
    $package['registerOriginalKey']??=$registerKey;
    $package['expectedOriginals']=$expected;
    $original=$registerKey===null ? null
        : diadoc_incoming_invoice_attachment($register,'register',null,null,(int)$register['archive_member']);
    if ($registerKey!==$package['registerOriginalKey']) $original=null;
    $status=diadoc_invoice_workflow_package_status($package['invoice']??[],true);
    $waitingForClosing=false;
    // Retain every archived original. The selected version alone satisfies
    // the register requirement for the alternatives verified in this envelope.
    $required=$original===null ? $expected : diadoc_incoming_invoice_equivalent_registers($expected,$register);
    $package['waitReason']=diadoc_incoming_invoice_signature_package_reason($required,$package['closings'],$transport,
        $status,$package['registerRequired'],$original===null ? null : $registerKey,$waitingForClosing);
    $package['waitingForClosing']=$waitingForClosing;
    $package['accountingManifest']=diadoc_incoming_invoice_accounting_manifest($row,$package,$original);
    return [$package,$transport,$original,$status];
}

function diadoc_incoming_invoice_required_signatures(array $closings): array {
    $upd=array_filter($closings,static fn(array $document): bool=>($document['kind']??null)==='upd');
    return $upd ?: $closings;
}

function diadoc_incoming_invoice_signature_scope(array $documents,?array $closings=null): ?array {
    if ($closings===null) {
        // Legacy operations have no checked closing manifest. Do not infer UPD from a filename.
        $upd=array_filter($documents,static fn(array $document): bool=>
            ($document['document_type']??null)==='UniversalTransferDocument');
        return ['documents'=>$upd ?: $documents,'primaryRequired'=>(bool)$upd];
    }
    $required=diadoc_incoming_invoice_required_signatures($closings);
    $keys=array_fill_keys(array_map(static fn(array $document)=>diadoc_incoming_invoice_transport_key(
        $document['transport']??[]),$required),true);
    $signing=array_filter($documents,static fn(array $document): bool=>
        isset($keys[diadoc_incoming_invoice_transport_key($document)]));
    if (!$required || count($signing)!==count($required) || count($keys)!==count($required) || isset($keys[''])) return null;
    return ['documents'=>$signing,'primaryRequired'=>in_array('upd',array_column($required,'kind'),true)];
}

function diadoc_incoming_invoice_prepare_wait_reason(array $operation,array $payload,?array &$signatureScope=null): ?string {
    $row=wquery(diadoc_invoice_catalog_query(point:true,approval:true).' AND d.id=?',[$operation['document_id']])->fetch();
    if (!$row) {
        return diadoc_incoming_invoice_original_pending($operation)
            ? 'Ожидается доступ к оригиналу счёта или его реестра.' : null;
    }
    if ($row['approved_at']!==$operation['approval_at'] || $row['approved_revision']!==$operation['source_revision']) return null;
    $record=diadoc_invoice_workflow_record($row);
    $stored=json_decode($record['decision_package']??'null',true);
    if (!is_array($stored)) return 'Уточняется состав оригиналов перед отправкой на подписание.';
    [$package,$transport,,$status]=diadoc_incoming_invoice_prepare_package($row,$stored,$row['approved_inn']);
    if ($status==='changed') return 'Оригиналы комплекта изменились. Счёт требует повторной проверки.';
    if ($package['waitReason']===null && !diadoc_incoming_invoice_prepare_transport_covers($transport,$payload['documents'])) {
        $package['waitReason']='Состав комплекта обновился. Ожидается обновление поручения на подписание.';
    }
    if ($package['waitReason']===null) {
        $signatureScope=diadoc_incoming_invoice_signature_scope($payload['documents'],$package['closings']);
        if ($signatureScope===null) $package['waitReason']='Проверьте оригиналы закрывающих документов перед подписанием.';
    }
    if ($package['waitReason']!==null) {
        wquery('UPDATE diadoc_invoice_workflow w JOIN diadoc_invoice_workflow_operations o ON o.workflow_id=w.id
            SET w.decision_package=?,w.next_package_check=UTC_TIMESTAMP(6)
            WHERE o.id=? AND o.lease_token=? AND o.lease_until>UTC_TIMESTAMP(6) AND w.state=?',
            [wjson($package),$operation['id'],$operation['lease_token'],$operation['workflow_state']]);
    }
    return $package['waitReason'];
}

function diadoc_incoming_invoice_original_pending(array $operation): bool {
    return (bool)wquery("SELECT 1 FROM diadoc_invoice_approvals a JOIN diadoc_documents d ON d.id=a.document_id
        WHERE a.document_id=? AND a.approved_at=? AND a.source_revision=?
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.RevocationStatus','')<>'RevocationAccepted'",
        [$operation['document_id'],$operation['approval_at'],$operation['source_revision']])->fetchColumn();
}

function diadoc_incoming_invoice_display_state(?array $record,?array &$package=null): ?string {
    $package=null;
    $state=$record['state']??null;
    if (!in_array($state,['prepare_pending','approved','accepted'],true)) return $state;
    $stored=json_decode($record['decision_package']??'null',true);
    $package=is_array($stored) ? $stored : null;
    return empty($package['waitReason']) ? $state : 'waiting_support';
}

function diadoc_incoming_invoice_prepare_transport_covers(array $expected,array $actual): bool {
    if (count($expected)!==count($actual)) return false;
    $queued=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$actual),true);
    if (count($queued)!==count($actual)) return false;
    foreach ($expected as $document) {
        if (!isset($queued[diadoc_incoming_invoice_transport_key($document)])) return false;
    }
    return true;
}

function diadoc_incoming_invoice_manifest_from_documents(array $row,bool $registerRequired,array $documents): array {
    return ['registerRequired'=>$registerRequired,'approvalAt'=>$row['approved_at'],'approvalRevision'=>$row['approved_revision'],
        'requiredAttachments'=>array_map(static fn(array $document): array=>['kind'=>$document['kind'],'identity'=>$document['identity']],$documents)];
}

function diadoc_incoming_invoice_accounting_manifest(array $row,array $package,?array $register): ?array {
    $required=!empty($package['registerRequired']);
    if (empty($package['closings']) || !empty($package['waitReason']) || ($required && $register===null)) return null;
    $invoice=diadoc_incoming_invoice_attachment($row,'invoice',null,null);
    if ($invoice===null) return null;
    return diadoc_incoming_invoice_manifest_from_documents($row,$required,
        [...$package['closings'],$invoice,...($register===null ? [] : [$register])]);
}

function diadoc_incoming_invoice_manifest_matches(?array $current,array $remote): bool {
    if (!$current || ($current['registerRequired']??null)!==($remote['registerRequired']??null)
        || ($current['approvalAt']??null)!==($remote['approvalAt']??null)
        || ($current['approvalRevision']??null)!==($remote['approvalRevision']??null)
        || !is_array($current['requiredAttachments']??null) || !is_array($remote['requiredAttachments']??null)) return false;
    $keys=static function(array $documents): array {
        $result=[];
        foreach ($documents as $document) $result[]=wjson([$document['kind']??null,$document['identity']??null]);
        sort($result,SORT_STRING);
        return $result;
    };
    return $keys($current['requiredAttachments'])===$keys($remote['requiredAttachments']);
}

function diadoc_incoming_invoice_onec_package_ready(string $source,string $sourceId,array $manifest): bool {
    if (!ctype_digit($sourceId) || (int)$sourceId<1) return false;
    $row=wquery(diadoc_invoice_catalog_query(point:true,approval:true).' AND d.id=?',[(int)$sourceId])->fetch();
    if (!$row || $source!==diadoc_incoming_invoice_source($row) || $row['revoked'] || $row['review_revoked']) return false;
    $record=diadoc_invoice_workflow_record($row);
    if (($record['last_action']??null)!=='approve' || $record['ready_at']===null
        || !in_array($record['state'],['prepare_pending','approved','accepted','operation_failed'],true)) return false;
    $package=json_decode($record['decision_package']??'null',true);
    if (!is_array($package)) return false;
    if ($source==='manual') {
        if (diadoc_invoice_workflow_package_status($package['invoice']??[],true)!=='current') return false;
        $package['closings']=diadoc_incoming_invoice_closings($row);
        [$registry]=diadoc_invoice_catalog_register($row,$row['approved_inn']);
        $register=$registry===null ? null
            : diadoc_incoming_invoice_attachment($registry,'register',null,null,(int)$registry['archive_member']);
        $package['registerRequired']=!empty($package['registerRequired']) || $registry!==null;
        $current=diadoc_incoming_invoice_accounting_manifest($row,$package,$register);
    } else {
        [$package]=diadoc_incoming_invoice_prepare_package($row,$package,$row['approved_inn']);
        $current=$package['accountingManifest'];
    }
    return diadoc_incoming_invoice_manifest_matches($current,$manifest);
}

function diadoc_incoming_invoice_accounting_package_ready(array $row,array $workflow,array $operation,array $manifest): bool {
    $package=json_decode($workflow['decision_package']??'null',true);
    if (!is_array($package) || !empty($package['waitReason']) || ($workflow['last_action']??null)!=='approve'
        || !in_array($workflow['state']??null,['approved','accepted'],true)
        || !diadoc_incoming_invoice_manifest_matches($package['accountingManifest']??null,$manifest)) return false;
    if (diadoc_incoming_invoice_source($row)==='manual') return false;
    if (($operation['state']??null)!=='confirmed') return false;
    $payload=json_decode($operation['payload']??'null',true);
    $results=json_decode($operation['result']??'null',true);
    $target=diadoc_incoming_invoice_signer_target(runtime_config());
    if (!$target || ($payload['accountingTarget']??null)!==$target || !is_array($results) || empty($package['closings'])) return false;
    $confirmed=[];
    foreach ($results as $result) {
        $doc=$result['evidence']['matchedDocument']??[];
        if (!diadoc_incoming_invoice_primary_signature_proved($result,$target)) continue;
        $key=diadoc_incoming_invoice_transport_key(['box_id'=>$doc['boxId']??null,
            'message_id'=>$doc['messageId']??null,'entity_id'=>$doc['entityId']??null]);
        if ($key!==null) $confirmed[$key]=true;
    }
    foreach (diadoc_incoming_invoice_required_signatures($package['closings']) as $closing) {
        if (!isset($confirmed[diadoc_incoming_invoice_transport_key($closing['transport']??[])])) return false;
    }
    if (!diadoc_incoming_invoice_links_ready() || !diadoc_invoice_workflow_package_matches($payload['documents']??[])
        || !diadoc_invoice_workflow_package_matches($package['invoice']??[])
        || !diadoc_incoming_invoice_indexed_originals_accessible([...$package['invoice'],...$payload['documents']])) return false;
    if (in_array(true,array_column($package['closings'],'registerReferenceProof'),true)) {
        [$current]=diadoc_incoming_invoice_prepare_package($row,$package,$row['approved_inn']);
        if (!diadoc_incoming_invoice_manifest_matches($current['accountingManifest'],$manifest)) return false;
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return false;
    try { $known=diadoc_incoming_invoice_known_originals($row,$zip); }
    finally { $zip->close(); }
    return !in_array('unknown',$known,true) && !array_diff_assoc($known,$package['expectedOriginals']??[]);
}

function diadoc_incoming_invoice_indexed_originals_accessible(array $documents): bool {
    foreach ($documents as $document) {
        $version=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? AND pending=0',
            [$document['box_id'],$document['message_id']])->fetchColumn();
        if (!is_string($version) || $version==='') return false;
        $document['archive_version']=$version;
        $zip=diadoc_invoice_connection_open_archive($document);
        if ($zip===null) return false;
        try {
            [$members]=workspace_carrier_register_diadoc_members($zip,PHP_INT_MAX);
            $found=array_column($members,2);
            foreach ($document['content_entities']??[$document['entity_id']] as $entity) {
                if (!in_array($entity,$found,true)) return false;
            }
        } finally { $zip->close(); }
    }
    return true;
}

function diadoc_incoming_invoice_primary_signature_proved(array $result,array $target): bool {
    if (!isset($target['TargetUserId']) || ($result['completionKind']??null)!=='document_signature') return false;
    $evidence=$result['evidence']??[];
    return match ($result['outcome']??null) {
        'requested'=>($evidence['requestTarget']??null)===$target && integration_diadoc_id($evidence['requestId']??null)!==null,
        'signed'=>($evidence['documentSignerTarget']??null)===$target && integration_diadoc_id($evidence['signatureId']??null)!==null,
        default=>false,
    };
}
