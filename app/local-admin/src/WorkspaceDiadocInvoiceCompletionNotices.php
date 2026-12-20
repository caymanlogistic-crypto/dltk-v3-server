<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceIncomingInvoiceOnec.php';

function diadoc_invoice_completion_notice_buckets(array $tabs,array $roles): array {
    $eligible=[];
    if (array_intersect(['logist','directory_senior_logist'],$roles)) $eligible[]='carriers';
    if (array_intersect(['manager','directory_senior_manager'],$roles)) $eligible[]='terminals';
    return array_values(array_intersect($eligible,$tabs));
}

function diadoc_invoice_completion_notice_storage_ready(): bool {
    static $ready=null;
    return $ready??=diadoc_incoming_invoice_updated_rules() && incoming_invoice_onec_storage_ready()
        && (int)wquery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name='diadoc_invoice_completion_notice_dismissals'")->fetchColumn()===1;
}

function diadoc_invoice_completion_notice_candidates(array $buckets,int $actor): array {
    if (!$buckets || !diadoc_invoice_completion_notice_storage_ready()
        || !function_exists('diadoc_incoming_invoice_accounting_package_ready')
        || !function_exists('diadoc_incoming_invoice_onec_package_ready')
        || !function_exists('diadoc_incoming_invoice_visible_trips')) return [];
    $slots=implode(',',array_fill(0,count($buckets),'?'));
    return wquery("SELECT a.document_id,w.state AS workflow_state,w.last_action,w.comparison,w.decision_package,
            o.state AS operation_state,o.payload,o.result,e.state AS export_state,e.snapshot,e.documents,e.remote_refs
        FROM diadoc_invoice_approvals a JOIN diadoc_invoice_workflow w ON w.document_id=a.document_id
            AND w.approval_at=a.approved_at AND w.source_revision=a.source_revision AND w.bucket=a.bucket
        JOIN diadoc_invoice_workflow_operations o ON o.workflow_id=w.id AND o.operation='prepare' AND o.state='confirmed'
        JOIN incoming_invoice_onec_exports e ON e.source='diadoc' AND e.source_id=CAST(a.document_id AS CHAR)
            AND e.state='exported' AND JSON_EXTRACT(e.remote_refs,'$.completion') IS NOT NULL
        LEFT JOIN diadoc_invoice_completion_notice_dismissals x ON x.user_id=? AND x.document_id=a.document_id
            AND x.package_key=CAST(JSON_UNQUOTE(JSON_EXTRACT(e.remote_refs,'$.completion')) AS BINARY)
        WHERE a.bucket IN ($slots) AND w.state IN ('approved','accepted') AND x.user_id IS NULL",
        [$actor,...$buckets])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
}

function diadoc_invoice_completion_notice_onec(array $row,array $candidate): ?array {
    if (($candidate['export_state']??null)!=='exported' || !empty($row['revoked']) || !empty($row['review_revoked'])
        || diadoc_incoming_invoice_source($row)!=='diadoc') return null;
    $snapshot=json_decode($candidate['snapshot'],true);
    $manifest=$snapshot['package']??null;
    $docs=json_decode($candidate['documents'],true);
    $refs=json_decode($candidate['remote_refs'],true);
    if (!is_array($manifest) || !is_array($docs) || !is_array($refs)
        || ($manifest['approvalAt']??null)!==($row['approved_at']??null)
        || ($manifest['approvalRevision']??null)!==($row['approved_revision']??null)) return null;
    $key=incoming_invoice_onec_completion_key($manifest,$docs);
    if ($key===null || !is_string($refs['completion']??null) || !hash_equals($key,$refs['completion'])
        || onec_data_guid($refs['supplierInvoice']??null)===null || onec_data_guid($refs['receipt']??null)===null) return null;
    foreach ($docs as $attachmentKey=>$document) {
        if (onec_data_guid($refs['attachments'][$attachmentKey]??null)===null) return null;
        if ((($document['kind']??null)==='vat' || (($document['kind']??null)==='upd' && ($document['function']??null)==='СЧФДОП'))
            && onec_data_guid($refs['vatInvoice']??null)===null) return null;
    }
    return ['key'=>$key,'manifest'=>$manifest];
}

function diadoc_invoice_completion_notice_evidence(
    array $row,array $candidate,callable $confirmedInDiadoc,callable $currentPackage
): ?array {
    if (!in_array($candidate['workflow_state']??null,['approved','accepted'],true)
        || ($candidate['operation_state']??null)!=='confirmed') return null;
    $proof=diadoc_invoice_completion_notice_onec($row,$candidate);
    if ($proof===null) return null;
    $workflow=['state'=>$candidate['workflow_state'],'last_action'=>$candidate['last_action']??null,
        'decision_package'=>$candidate['decision_package']];
    $operation=['state'=>$candidate['operation_state'],'payload'=>$candidate['payload'],'result'=>$candidate['result']];
    if (!$confirmedInDiadoc($row,$workflow,$operation,$proof['manifest'])
        || !$currentPackage('diadoc',(string)$row['id'],$proof['manifest'])) return null;
    return $proof;
}

function diadoc_invoice_completion_notice_item(
    array $row,array $candidate,array $table,string $bucket,string $supplier,int $actor,array $dismissed
): ?array {
    $proof=diadoc_invoice_completion_notice_evidence($row,$candidate,
        'diadoc_incoming_invoice_accounting_package_ready','diadoc_incoming_invoice_onec_package_ready');
    if ($proof===null) return null;
    $id=(int)$row['id'];
    if (isset($dismissed[$proof['key']])) {
        wquery('INSERT INTO diadoc_invoice_completion_notice_dismissals (user_id,document_id,package_key)
            VALUES (?,?,?) ON DUPLICATE KEY UPDATE user_id=user_id',[$actor,$id,$proof['key']]);
        return null;
    }
    $comparison=json_decode($candidate['comparison'],true);
    $lines=$comparison['lines']??[];
    $trips=diadoc_incoming_invoice_visible_trips($lines,$table);
    $numbers=array_values(array_unique(array_filter($trips,static fn(mixed $trip): bool=>is_int($trip) && $trip>0)));
    sort($numbers,SORT_NUMERIC);
    return ['key'=>$proof['key'],'supplier'=>$supplier,'document'=>diadoc_invoice_notice_document($row),
        'documentId'=>$id,'bucket'=>$bucket,'tripNumbers'=>$numbers];
}
