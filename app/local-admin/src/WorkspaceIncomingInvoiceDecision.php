<?php
declare(strict_types=1);

function diadoc_incoming_invoice_source(array $row): string {
    return $row['box_id']==='00000000000040008000000000000001' ? 'manual' : 'diadoc';
}

function diadoc_incoming_invoice_closings(array $row): array {
    if (diadoc_incoming_invoice_source($row)==='manual') {
        return function_exists('manual_invoice_closing_documents') ? manual_invoice_closing_documents($row) : [];
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return [];
    try {
        $files=diadoc_invoice_support_candidates($row,$zip);
        $holder=diadoc_invoice_support_holder($row,$zip,hrtime(true)+3_000_000_000);
    } finally { $zip->close(); }
    $closings=array_column($files,'closing');
    if ($holder!==null) array_push($closings,...diadoc_incoming_invoice_later_closings($row,$holder));
    return array_values(array_column($closings,null,'identity'));
}

function diadoc_incoming_invoice_later_closings(array $row,array $holder): array {
    $rows=wquery("SELECT d.box_id,d.message_id,d.entity_id,d.document_type,d.document_date,d.payload,m.archive_version
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.box_id=? AND d.message_id<>? AND d.document_date>=? AND d.document_direction='Inbound'
            AND d.document_type IN ('UniversalTransferDocument','AcceptanceCertificate','XmlAcceptanceCertificate','Nonformalized')
            AND m.pending=0 AND m.archive_version IS NOT NULL
            AND JSON_CONTAINS(d.payload->'$.InitialDocumentIds',JSON_OBJECT('EntityId',?,'MessageId',?))
        ORDER BY d.id LIMIT 13",[$row['box_id'],$row['message_id'],$holder['date'],
        diadoc_invoice_workflow_remote_guid($row['entity_id']),diadoc_invoice_workflow_remote_guid($row['message_id'])])->fetchAll();
    if (count($rows)>12) return [];
    $closings=[];
    foreach ($rows as $candidate) {
        $info=json_decode($candidate['payload'],true);
        if (!is_array($info) || !empty($info['IsDeleted']) || !empty($info['IsTest'])) continue;
        $zip=diadoc_invoice_connection_open_archive($candidate);
        if ($zip===null) continue;
        try {
            $root=diadoc_invoice_support_root($candidate,$zip);
            $bytes=$root!==null && $root[1][0]<=DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT ? $zip->getFromIndex($root[0]) : false;
        } finally { $zip->close(); }
        if (!is_string($bytes)) continue;
        $upd=$candidate['document_type']==='UniversalTransferDocument' ? diadoc_invoice_support_upd($bytes) : null;
        $facts=$upd!==null ? diadoc_invoice_support_upd_facts($upd)
            : match ($candidate['document_type']) {
                'AcceptanceCertificate','XmlAcceptanceCertificate' => diadoc_invoice_support_formal_act($bytes,$info,$holder),
                'Nonformalized' => diadoc_invoice_support_act_facts($bytes,
                    strtolower(pathinfo($root[1][1],PATHINFO_EXTENSION)),hrtime(true)+3_000_000_000),
                default => null,
            };
        if ($facts===null || $facts['seller']!==$holder['seller'] || $facts['buyer']!==$holder['buyer']
            || $facts['total']!==$holder['total'] || $facts['date']<$holder['date']) continue;
        unset($candidate['payload'],$candidate['document_date']);
        $closings[]=['kind'=>$upd===null ? 'act' : 'upd','function'=>$upd?->getAttribute('Функция'),
            'identity'=>hash('sha256',$bytes),'transport'=>$candidate]+$facts;
    }
    return $closings;
}

function diadoc_incoming_invoice_view(
    array $row,array $item,array $comparison,?array $record,array $documents,bool $originalVerified
): array {
    $bucket=$row['approved_bucket'];
    $state=$record['state']??($comparison['state']==='posted' ? 'posted' : 'review');
    $actions=[];
    $reason=null;
    $worker=diadoc_invoice_workflow_worker_allowed($bucket);
    $senior=diadoc_invoice_workflow_all_approval_allowed() || diadoc_rate_override_allowed($bucket);
    if (in_array($state,['review','senior_review'],true) && ($worker || $senior)) {
        if (!$originalVerified || !diadoc_invoice_transferable_comparison($comparison)) {
            $reason='Счёт требует повторной проверки администратором. Проверьте услуги, рейсы и ставки.';
        } elseif ($comparison['hasDifference'] && !$senior) {
            $reason='Счёт с расхождениями согласовывает старший сотрудник.';
        } else $actions[]='approve';
    }
    if ($worker && ($documents || diadoc_incoming_invoice_source($row)==='manual')
        && !in_array($state,['revoke_pending','revoked','rejected','recheck_required','reject_pending'],true)) {
        $actions[]='revoke';
    }
    if ($actions && diadoc_invoice_approval_hidden($row)) {
        $reason='Верните счёт в сводку перед изменением.';
        $actions=[];
    }
    $messages=[
        'waiting_support'=>'Решение сохранено. Ожидается УПД или акт.',
        'recheck_required'=>'Данные изменились. Счёт возвращён администратору на сверку.',
        'revoke_pending'=>'В Диадоке требуется подписать предложения об аннулировании. ЛК проверяет отправку.',
    ];
    $reason=$messages[$state]??$reason;
    $urls=[];
    if ($state==='revoke_pending' || $state==='operation_failed') {
        $operation=wquery("SELECT payload,last_error FROM diadoc_invoice_workflow_operations
            WHERE workflow_id=? AND state<>'cancelled' ORDER BY id DESC LIMIT 1",[$record['id']])->fetch();
        $reason=($operation['last_error']??null) ?: $reason;
        if ($state==='revoke_pending') foreach (json_decode($operation['payload']??'null',true)['documents']??[] as $document) {
            $urls[]=diadoc_invoice_workflow_document_url(diadoc_invoice_workflow_remote_document($document));
        }
    }
    $view=['state'=>$state,'revision'=>hash('sha256',wjson([$row['approved_at'],$row['approved_revision'],
        $comparison['revision']??null,$state,$record['updated_at']??null])),'actions'=>$actions,
        'hasDifference'=>$comparison['hasDifference'],'assignedRole'=>null,'comment'=>$record['comment']??null,
        'blockReason'=>$reason,'revocationDocuments'=>$urls,'needsRecheck'=>$state==='recheck_required',
        'approvedAt'=>$record['approved_at']??null,'acceptedAt'=>$record['accepted_at']??null];
    if (function_exists('incoming_invoice_onec_status')) {
        $view['accounting']=incoming_invoice_onec_status(diadoc_incoming_invoice_source($row),(string)$row['id']);
    }
    return $view;
}

function diadoc_incoming_invoice_queue(array $record,string $operation,array $documents,array $package,?string $reason=null): void {
    if (!$documents) return;
    $payload=['documents'=>$documents,'reason'=>$reason,'sourceRevision'=>$record['source_revision'],
        'comparisonRevision'=>$record['comparison_revision'],'comparisonRecords'=>$package['rates']??[],'incomingInvoiceV2'=>true];
    $key=hash('sha256',wjson([$record['id'],$operation]));
    wquery("INSERT INTO diadoc_invoice_workflow_operations (workflow_id,operation,idempotency_key,payload)
        VALUES (?,?,?,?)",[$record['id'],$operation,$key,wjson($payload)]);
}

function diadoc_incoming_invoice_transport_items(array $closings): array {
    $result=[];
    foreach ($closings as $closing) {
        $document=$closing['transport']??null;
        if (!is_array($document)) continue;
        $content=diadoc_invoice_workflow_content_hash($document);
        if ($content!==null) $result[]=array_intersect_key($document,array_fill_keys(
            ['box_id','message_id','entity_id','document_type','archive_version'],true))+['content_sha256'=>$content];
    }
    return $result;
}

function diadoc_incoming_invoice_export(array $row,array $snapshot,array $closings): void {
    if (!function_exists('incoming_invoice_onec_enqueue') || !$closings) return;
    $invoice=['number'=>$snapshot['number'],'date'=>$snapshot['date'],'organizationInn'=>$closings[0]['buyer']??$closings[0]['buyerInn']??null,
        'sellerInn'=>$snapshot['sellerInn'],'amountMinor'=>$snapshot['total'],'currency'=>'RUB'];
    $lines=array_map(static fn(array $line): array=>['text'=>$line['service'],
        'grossMinor'=>$line['incomingMinor'],'tripId'=>$line['recordId']],$snapshot['lines']);
    incoming_invoice_onec_enqueue(diadoc_incoming_invoice_source($row),(string)$row['id'],['invoice'=>$invoice,'lines'=>$lines],
        array_map(static fn(array $doc): array=>array_intersect_key($doc,array_fill_keys(
            ['kind','number','date','identity','function','locator'],true)),$closings));
}

function diadoc_incoming_invoice_decide(
    array $row,array $item,array $comparison,array $rates,array $documents,?array $record,
    string $action,?string $comment,string $revision,int $actor
): array {
    $local=diadoc_incoming_invoice_source($row)==='manual';
    $snapshot=diadoc_invoice_workflow_snapshot($item,$comparison,$rates);
    $comparisonRevision=diadoc_invoice_workflow_comparison_revision($row,$rates);
    $closings=diadoc_incoming_invoice_closings($row);
    $transport=diadoc_incoming_invoice_transport_items($closings);
    $ready=$action==='approve' && (bool)($local ? $closings : $transport);
    $state=$action==='revoke' ? ($local ? 'revoked' : 'revoke_pending')
        : ($ready ? ($local ? 'approved' : 'prepare_pending') : 'waiting_support');
    $package=['invoice'=>$documents,'closings'=>$closings,'rates'=>diadoc_invoice_workflow_comparison_records($rates)];
    if ($action==='revoke' && $record!==null) {
        $snapshot=json_decode($record['comparison']??'null',true)??$snapshot;
        $comparisonRevision=$record['comparison_revision']??$comparisonRevision;
        foreach (json_decode($record['decision_package']??'null',true)['closings']??[] as $previous) {
            if (!in_array($previous['identity'],array_column($closings,'identity'),true)) $closings[]=$previous;
        }
        $package['closings']=$closings;
        $transport=diadoc_incoming_invoice_transport_items($closings);
        // Keep the number of remote mutations ordered even if cancellation and dispatch overlap.
        $operation=wquery("SELECT state FROM diadoc_invoice_workflow_operations WHERE workflow_id=? AND operation='prepare' FOR UPDATE",
            [$record['id']])->fetchColumn();
        if ($operation==='processing') {
            throw new ApiError('invoice_workflow_processing','Дождитесь завершения текущего запроса в Диадок.',409);
        }
        wquery("UPDATE diadoc_invoice_workflow_operations SET state='cancelled',lease_token=NULL,lease_until=NULL
            WHERE workflow_id=? AND operation='prepare' AND state<>'confirmed'",[$record['id']]);
    }
    $nextCheck=$state==='waiting_support' || (!$local && $action==='revoke');
    wquery("INSERT INTO diadoc_invoice_workflow
        (document_id,approval_at,bucket,source_revision,comparison_revision,state,has_difference,comparison,
            decided_by,decided_at,last_action,request_revision,comment,decision_package,ready_at,next_package_check)
        VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),?,?,?,?,IF(?,UTC_TIMESTAMP(6),NULL),IF(?,UTC_TIMESTAMP(6),NULL)) AS incoming
        ON DUPLICATE KEY UPDATE comparison_revision=incoming.comparison_revision,state=incoming.state,
            has_difference=incoming.has_difference,comparison=incoming.comparison,decided_by=incoming.decided_by,
            decided_at=incoming.decided_at,last_action=incoming.last_action,request_revision=incoming.request_revision,
            comment=incoming.comment,decision_package=incoming.decision_package,ready_at=incoming.ready_at,next_package_check=incoming.next_package_check",
        [$row['id'],$row['approved_at'],$row['approved_bucket'],$row['approved_revision'],$comparisonRevision,$state,
            (int)$comparison['hasDifference'],wjson($snapshot),$actor,$action,$revision,$comment,wjson($package),(int)$ready,(int)$nextCheck]);
    $fresh=diadoc_invoice_workflow_record($row,true);
    if ($ready) {
        if (!$local) diadoc_incoming_invoice_queue($fresh,'prepare',$transport,$package);
        diadoc_incoming_invoice_export($row,$snapshot,$closings);
    }
    if ($action==='revoke') {
        if (!$local) diadoc_incoming_invoice_queue($fresh,'revoke',[$documents[0],...$transport],$package,$comment);
        $hasOnec=function_exists('incoming_invoice_onec_cancel')
            && incoming_invoice_onec_cancel(diadoc_incoming_invoice_source($row),(string)$row['id']);
    }
    workspace_audit(['label'=>'Решение по входящему счёту','category'=>'diadoc-invoice-workflow',
        'after'=>['document'=>(int)$row['id'],'bucket'=>$row['approved_bucket'],'action'=>$action,
            'state'=>$state,'revision'=>$comparisonRevision,'comment'=>$comment]]);
    $view=diadoc_incoming_invoice_view($row,$item,$comparison,$fresh,$documents,true);
    if (!empty($hasOnec)) $view['warning']='Этот счёт находится в 1С. Сообщите бухгалтерии об аннулировании.';
    return $view;
}
