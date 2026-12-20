<?php
declare(strict_types=1);

function diadoc_incoming_invoice_signature_package_reason(
    array $expected,array $closings,array $transport,string $invoiceStatus,bool $registerRequired,?string $registerKey
): ?string {
    if ($invoiceStatus!=='current') return 'Ожидается доступ к оригиналу счёта или его реестра.';
    $present=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$transport),true);
    $missing=[];
    foreach ($expected as $key=>$kind) {
        if ($kind==='register' ? $registerKey===null : !isset($present[$key])) $missing[$kind]=true;
    }
    if ($registerRequired && $registerKey===null) $missing['register']=true;
    if (isset($missing['unknown'])) return 'Уточняется состав связанных документов Диадока.';
    if ($missing) {
        $names=array_intersect_key(['act'=>'акт','upd'=>'УПД','register'=>'реестр'],$missing);
        return 'Ожидаются подтверждённые оригиналы комплекта ('.implode(', ',array_values($names)).').';
    }
    if (!$closings || !$transport) return 'Решение сохранено. Ожидается УПД или акт.';
    return null;
}

function diadoc_incoming_invoice_prepare_package(array $row,array $package,?string $seller): array {
    $expected=array_diff_key($package['expectedOriginals']??[],['overflow'=>true]);
    $closing=diadoc_incoming_invoice_closings($row,$expected);
    $known=[];
    foreach ([...($package['closings']??[]),...$closing] as $document) {
        $key=diadoc_incoming_invoice_transport_key($document['transport']??[]);
        if ($key===null) continue;
        $expected[$key]=$document['kind'];
        // A refresh may replace archive metadata for the same verified original.
        if (!isset($known[$key]) || $known[$key]['identity']===$document['identity']) $known[$key]=$document;
    }
    $package['closings']=array_values($known);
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
    $package['waitReason']=diadoc_incoming_invoice_signature_package_reason($expected,$package['closings'],$transport,
        $status,$package['registerRequired'],$original===null ? null : $registerKey);
    return [$package,$transport,$original,$status];
}

function diadoc_incoming_invoice_prepare_wait_reason(array $operation,array $payload): ?string {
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
    if ($status==='changed') return null;
    if ($package['waitReason']===null && !diadoc_incoming_invoice_prepare_transport_covers($transport,$payload['documents'])) {
        $package['waitReason']='Состав комплекта обновился. Ожидается постановка всех закрывающих документов на подписание.';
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

function diadoc_incoming_invoice_prepare_transport_covers(array $expected,array $actual): bool {
    $queued=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$actual),true);
    foreach ($expected as $document) {
        if (!isset($queued[diadoc_incoming_invoice_transport_key($document)])) return false;
    }
    return true;
}
