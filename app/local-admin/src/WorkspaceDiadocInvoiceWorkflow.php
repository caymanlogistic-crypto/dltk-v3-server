<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceWorkflowTransport.php';
require_once __DIR__.'/WorkspaceDiadocRegisterDecision.php';
require_once __DIR__.'/WorkspaceIncomingInvoiceDecision.php';

function diadoc_invoice_workflow_storage_ready(): bool {
    static $ready=null;
    return $ready??=(int)wquery("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
        AND table_name IN ('diadoc_invoice_workflow','diadoc_invoice_workflow_operations','diadoc_invoice_workflow_notice_dismissals')")->fetchColumn()===3;
}

function diadoc_invoice_workflow_record(array $row,bool $lock=false): ?array {
    if (($row['approved_at']??null)===null || !diadoc_invoice_workflow_storage_ready()) return null;
    return wquery('SELECT * FROM diadoc_invoice_workflow WHERE document_id=? AND approval_at=? AND source_revision=?'
        .($lock ? ' FOR UPDATE' : ''),[$row['id'],$row['approved_at'],$row['approved_revision']])->fetch() ?: null;
}

function diadoc_invoice_workflow_records(array $ids): array {
    if (!$ids || !diadoc_invoice_workflow_storage_ready()) return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    return array_column(wquery("SELECT w.* FROM diadoc_invoice_workflow w
        JOIN diadoc_invoice_approvals a ON w.document_id=a.document_id AND w.approval_at=a.approved_at
            AND w.source_revision=a.source_revision WHERE w.document_id IN ($slots)",$ids)->fetchAll(),null,'document_id');
}

function diadoc_invoice_workflow_carrier_escalated(?array $record): bool {
    return ($record['assigned_role']??null)==='directory_senior_logist' && $record['submitted_at']!==null;
}

function diadoc_invoice_workflow_can_view_revocation(array $row,string $bucket,?string $inn,?array $record,bool $registry=false): bool {
    $state=$record['state']??null;
    $history=diadoc_incoming_invoice_updated_rules() && in_array($state,['revoke_pending','revoked'],true);
    return ($history || $row['revoked'] || $row['review_revoked']) && $inn!==null && $row['approved_bucket']===$bucket
        && $row['approved_inn']===$inn && ($history || $state==='revoke_pending' || ($registry && $state==='revoked'));
}

function diadoc_invoice_workflow_locks_transfer(?array $record): bool {
    return $record!==null && !in_array($record['state'],['senior_review','recheck_required'],true);
}

function diadoc_invoice_workflow_can_post(?array $record,array $row,array $item,array $comparison,array $rates): bool {
    $ready=!empty($record['decision_package'])
        ? $record['ready_at']!==null && in_array($record['state'],['prepare_pending','approved','accepted','operation_failed'],true)
        : ($record['state']??null)==='accepted';
    return $ready && diadoc_invoice_workflow_comparison_matches($record,$row,$item,$comparison,$rates);
}

function diadoc_invoice_workflow_comparison_matches(array $record,array $row,array $item,array $comparison,array $rates): bool {
    $snapshot=json_decode($record['comparison']??'null',true);
    if (!is_array($snapshot)) return false;
    $sameTrips=$record['comparison_revision']===diadoc_invoice_workflow_comparison_revision($row,$rates);
    $current=diadoc_invoice_workflow_snapshot($item,$comparison,$rates);
    $periods=diadoc_rate_invoice_periods($current['lines']);
    if ($sameTrips && !array_key_exists('periodTotals',$snapshot) && !empty($periods['historical']) && $periods['current']) {
        $totals=diadoc_rate_invoice_period_totals($periods);
        if (($current['periodTotals']['currentMinor']??null)===$totals['currentMinor']
            && ($current['periodTotals']['historicalMinor']??null)===$totals['historicalMinor']
            && array_sum($totals)===($current['total']??null)) {
            unset($current['periodTotals']);
            foreach ($snapshot['lines'] as $i=>$line) {
                if (($line['old']??null)!==true || ($current['lines'][$i]['old']??null)!==true) continue;
                foreach (['date','dateTo','container'] as $key) {
                    if (!array_key_exists($key,$line)) unset($current['lines'][$i][$key]);
                }
            }
        }
    }
    foreach ($snapshot['lines']??[] as $i=>$line) {
        $candidate=$current['lines'][$i]??[];
        if (($line['key']??null)==='idle' && !isset($line['supplement'])
            && in_array($candidate['supplement']??null,['idle','overweight'],true)
            && ($line['service']??null)===($candidate['service']??null)) {
            unset($current['lines'][$i]['supplement']);
        }
    }
    return diadoc_invoice_workflow_order_snapshot($snapshot,$sameTrips)
        ===diadoc_invoice_workflow_order_snapshot($current,$sameTrips);
}

function diadoc_invoice_workflow_order_snapshot(array $snapshot,bool $sameTrips): array {
    foreach (['lines','registryTripTotals'] as $group) {
        if (!isset($snapshot[$group])) continue;
        foreach ($snapshot[$group] as &$line) {
            // The pinned trip revision covers the container. Older snapshots may lack its display value.
            if ($sameTrips && empty($line['old'])) unset($line['container']);
            ksort($line,SORT_STRING);
        }
        unset($line);
    }
    ksort($snapshot,SORT_STRING);
    return $snapshot;
}

function diadoc_invoice_workflow_require_accepted(array $row,array $item,array $comparison,array $rates): void {
    if (!diadoc_invoice_workflow_storage_ready()) return;
    $record=diadoc_invoice_workflow_record($row,true);
    if (diadoc_incoming_invoice_updated_rules() && !empty($record['decision_package'])) {
        throw new ApiError('invoice_workflow_automatic_posting','Разноска выполняется автоматически после согласования полного комплекта.',409);
    }
    if (empty($record['decision_package']) && ($record['state']??null)!=='accepted') {
        throw new ApiError('invoice_workflow_acceptance_required','Разнести счёт можно после принятия бухгалтерией.',409);
    }
    if (!empty($record['decision_package']) && $record['ready_at']===null) {
        throw new ApiError('invoice_workflow_acceptance_required','Разнести счёт можно после получения УПД или акта.',409);
    }
    if (!diadoc_invoice_workflow_can_post($record,$row,$item,$comparison,$rates)) {
        throw new ApiError('invoice_workflow_changed','Рейсы изменились после согласования. Нужна повторная сверка.',409);
    }
}

function diadoc_invoice_workflow_route_terminal(int $id,int $actor): void {
    if (!diadoc_invoice_workflow_storage_ready()) return;
    wquery("INSERT INTO diadoc_invoice_workflow
        (document_id,approval_at,bucket,source_revision,state,assigned_role,submitted_by,submitted_at)
        SELECT document_id,approved_at,bucket,source_revision,'senior_review','directory_senior_manager',?,approved_at
        FROM diadoc_invoice_approvals WHERE document_id=? AND bucket='terminals'",[$actor,$id]);
}

function diadoc_invoice_workflow_comparison_records(array $rates): array {
    $trips=[];
    foreach ($rates as $number=>$rate) {
        if (!isset($rate['record'])) continue;
        $claims=$rate['claims']??[];
        $legacy=$rate['legacy']??[];
        ksort($claims);
        ksort($legacy);
        $trips[$number]=['id'=>(int)$rate['record']['id'],'token'=>workspace_table_row_token($rate['record']),
            'claims'=>$claims,'legacy'=>$legacy];
        if (isset($rate['carrierIdle'])) $trips[$number]['carrierIdle']=$rate['carrierIdle'];
    }
    ksort($trips,SORT_NUMERIC);
    return $trips;
}

function diadoc_invoice_workflow_comparison_revision(array $row,array $rates): string {
    return hash('sha256',wjson([(int)$row['id'],$row['approved_at'],$row['approved_revision'],
        diadoc_invoice_workflow_comparison_records($rates)]));
}

function diadoc_invoice_workflow_comparison_current(array $row,array $payload): bool {
    $expected=$payload['comparisonRecords']??null;
    if (!is_array($expected) || !is_string($payload['comparisonRevision']??null)) return false;
    $ids=array_column($expected,'id');
    $rates=[];
    if ($ids) {
        $tableId=wquery("SELECT id FROM table_definitions WHERE slug='vyvoz'")->fetchColumn();
        if ($tableId===false) return false;
        $rows=wquery('SELECT id,row_num,updated_at,archived,values_json FROM records WHERE table_id=? AND archived=FALSE AND id IN ('
            .implode(',',array_fill(0,count($ids),'?')).')',[$tableId,...$ids])->fetchAll();
        if (count($rows)!==count($ids)) return false;
        [$claims,$legacy]=diadoc_rate_trip_cost_facts($ids,$row['approved_bucket']==='terminals');
        $supplements=array_filter($expected,static fn(array $trip): bool=>isset($trip['carrierIdle']));
        $plans=workspace_trip_carrier_idle_facts(array_column($supplements,'id'));
        foreach ($rows as $record) {
            $id=$record['id'];
            $rates[(int)$record['row_num']]=['record'=>$record,'claims'=>$claims[$id]??[],'legacy'=>$legacy[$id]??[]];
            if (isset($plans[$id])) $rates[(int)$record['row_num']]['carrierIdle']=$plans[$id];
        }
    }
    return hash_equals($payload['comparisonRevision'],diadoc_invoice_workflow_comparison_revision($row,$rates));
}

function diadoc_invoice_workflow_documents(array $row,array $item): array {
    if (!$item['archive'] || $item['needsRegister']) return [];
    [$register,$ambiguous]=diadoc_invoice_catalog_register($row,$item['sellerInn']);
    if ($ambiguous) return [];
    $fields=array_fill_keys(['box_id','message_id','entity_id','document_type','archive_version'],true);
    $documents=[array_intersect_key($row,$fields)];
    if ($register!==null && !empty($register['is_attachment'])) {
        $documents[0]['content_entities']=[$row['entity_id'],$register['entity_id']];
    } elseif ($register!==null) {
        $register['document_type']='Nonformalized';
        $documents[]=array_intersect_key($register,$fields);
    }
    foreach ($documents as &$document) {
        $document['content_sha256']=diadoc_invoice_workflow_content_hash($document);
        if ($document['content_sha256']===null) return [];
    }
    unset($document);
    return $documents;
}

function diadoc_invoice_workflow_content_hash(array $document): ?string {
    $entities=array_fill_keys($document['content_entities']??[$document['entity_id']],true);
    $zip=diadoc_invoice_connection_open_archive($document);
    if ($zip===null) return null;
    try {
        [$members]=workspace_carrier_register_diadoc_members($zip,PHP_INT_MAX);
        $proof=[];
        foreach ($members as $index=>[$size,,$entity]) {
            if (!isset($entities[$entity])) continue;
            if (isset($proof[$entity])) return null;
            $stream=$zip->getStreamIndex($index);
            if (!is_resource($stream)) return null;
            try {
                $hash=hash_init('sha256');
                if (hash_update_stream($hash,$stream)!==$size) return null;
                $proof[$entity]=hash_final($hash);
            } finally {
                fclose($stream);
            }
        }
        if (count($proof)!==count($entities)) return null;
        ksort($proof,SORT_STRING);
        return hash('sha256',wjson($proof));
    } finally {
        $zip->close();
    }
}

function diadoc_invoice_workflow_package_matches(array $documents): bool {
    return diadoc_invoice_workflow_package_status($documents)==='current';
}

function diadoc_invoice_workflow_package_status(array $documents,bool $verifyOriginals=false): string {
    if (!$documents) return 'changed';
    foreach ($documents as $document) {
        $expected=$document['content_sha256']??null;
        if (!is_string($expected) || !isset($document['box_id'],$document['message_id'],$document['entity_id'],$document['archive_version'])) {
            return 'changed';
        }
        $entities=$document['content_entities']??[$document['entity_id']];
        if (!$entities) return 'changed';
        $placeholders=implode(',',array_fill(0,count($entities),'?'));
        $inactive=wquery("SELECT 1 FROM diadoc_documents d WHERE d.box_id=? AND d.message_id=?
            AND d.entity_id IN ($placeholders) AND NOT (".diadoc_register_active_sql('d').") LIMIT 1",
            [$document['box_id'],$document['message_id'],...$entities])->fetchColumn();
        if ($inactive) return 'changed';
        $version=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=?'
            .($verifyOriginals ? ' AND pending=0' : ''),
            [$document['box_id'],$document['message_id']])->fetchColumn();
        if (!is_string($version) || $version==='') return 'unavailable';
        if ($version===$document['archive_version'] && !$verifyOriginals) {
            $path=diadoc_invoice_connection_archive_path($document);
            if ($path===null || !is_file($path)) return 'unavailable';
            continue;
        }
        $document['archive_version']=$version;
        $actual=diadoc_invoice_workflow_content_hash($document);
        if ($actual===null) return 'unavailable';
        if (!hash_equals($expected,$actual)) return 'changed';
    }
    return 'current';
}

function diadoc_invoice_workflow_retains_approval(array $row): bool {
    $record=diadoc_invoice_workflow_record($row);
    if (!diadoc_invoice_workflow_locks_transfer($record)) return false;
    if (!empty($record['decision_package'])) {
        $previous=json_decode($record['decision_package'],true)['invoice']??[];
    } else {
        $payload=wquery("SELECT payload FROM diadoc_invoice_workflow_operations
            WHERE workflow_id=? AND state<>'cancelled' LIMIT 1",[$record['id']])->fetchColumn();
        if (!is_string($payload)) return false;
        $previous=json_decode($payload,true)['documents']??[];
    }
    $current=diadoc_invoice_workflow_documents($row,['archive'=>true,'needsRegister'=>false,'sellerInn'=>$row['approved_inn']]);
    if (!$current || count($previous)!==count($current)) return false;
    $fields=array_fill_keys(['box_id','message_id','entity_id','document_type','content_entities','content_sha256'],true);
    $rearchived=false;
    foreach ($current as $index=>$document) {
        $prior=$previous[$index];
        if (array_intersect_key($prior,$fields)!=array_intersect_key($document,$fields)) return false;
        $rearchived=$rearchived || $prior['archive_version']!==$document['archive_version'];
    }
    // A changed recognition in the same archive still requires a new decision.
    return $rearchived;
}

function diadoc_invoice_workflow_carrier_supplements_identified(array $lines): bool {
    foreach ($lines as $line) {
        if (($line['key']??null)==='idle' && !in_array($line['supplement']??null,['idle','overweight'],true)) return false;
    }
    return true;
}

function diadoc_invoice_workflow_block_reason(array $comparison,array $documents,bool $approvalByOriginal=false): ?string {
    if ($comparison['state']==='posted') return null;
    foreach ($comparison['registryTripTotals']??[] as $total) {
        if (!empty($total['needsBreakdown'])) return 'Для согласования нужна разбивка доплат по услугам.';
    }
    if (!$documents) return 'Для работы со счётом нужен полный комплект документов.';
    if ($approvalByOriginal) return null;
    if (!in_array($comparison['state'],['matched','different'],true)
        || array_filter($comparison['lines'],static fn(array $line): bool=>$line['old'] || $line['issue']!==null)
        || array_filter($comparison['registryTripTotals']??[],static fn(array $line): bool=>$line['issue']!==null)) {
        return $comparison['messages'][0]??'Перед согласованием проверьте все строки счёта.';
    }
    return null;
}

function diadoc_invoice_workflow_actions(
    string $bucket,string $state,array $comparison,array $documents,?string $blockReason,?string $lastAction,
    bool $originalVerified=false
): array {
    if ($comparison['state']==='posted') return [];
    if ($originalVerified && diadoc_invoice_workflow_all_approval_allowed() && $blockReason===null
        && (in_array($state,['review','senior_review'],true) || ($state==='operation_failed' && $lastAction==='approve'))) {
        if ($state==='review' || !diadoc_rate_override_allowed($bucket)) {
            return diadoc_rate_full_archive_allowed() && $documents ? ['approve','revoke'] : ['approve'];
        }
    }
    if (!diadoc_invoice_workflow_worker_allowed($bucket)) return [];
    $senior=diadoc_rate_override_allowed($bucket);
    $revoke=$documents ? ['revoke'] : [];
    if ($state==='review') {
        if ($blockReason===null && $comparison['state']==='matched') return ['prepare'];
        return ['escalate',...$revoke];
    }
    if ($state==='senior_review' && $senior) {
        return [...($blockReason===null ? ['approve'] : []),...$revoke];
    }
    if ($state==='operation_failed') {
        if ($lastAction==='approve' && $senior && $blockReason===null) return ['approve'];
        if ($lastAction==='prepare' && $bucket==='carriers' && $blockReason===null) return ['prepare'];
        if ($documents && in_array($lastAction,['reject','revoke'],true) && ($bucket==='carriers' || $senior)) {
            return [$lastAction];
        }
    }
    return [];
}

function diadoc_invoice_workflow_view(array $row,array $item,array $comparison,array $rates,?array $record,array $documents,
    bool $originalVerified=false): array {
    if (diadoc_incoming_invoice_updated_rules()) {
        return diadoc_incoming_invoice_view($row,$item,$comparison,$record,$documents,$originalVerified);
    }
    $bucket=$row['approved_bucket'];
    $posted=$comparison['state']==='posted';
    $state=$record['state']??($posted ? 'posted' : ($bucket==='terminals' ? 'senior_review' : 'review'));
    $lastAction=$record['last_action']??null;
    $allApproval=diadoc_invoice_workflow_all_approval_allowed();
    $approvalByOriginal=$originalVerified
        && (($state==='review' && $allApproval)
            || ($state==='senior_review' && ($allApproval || ($bucket==='carriers' && diadoc_rate_override_allowed($bucket))))
            || ($lastAction==='approve' && in_array($state,['operation_failed','prepare_pending','approved','accepted'],true)));
    $reason=diadoc_invoice_workflow_block_reason($comparison,$documents,$approvalByOriginal);
    $actions=diadoc_invoice_workflow_actions($bucket,$state,$comparison,$documents,$reason,$lastAction,$originalVerified);
    $needsRecheck=false;
    if ($actions && diadoc_invoice_approval_hidden($row)) {
        $reason='Верните счёт в сводку перед согласованием.';
        $actions=[];
    }
    if ($state==='operation_failed') {
        $operation=wquery("SELECT last_error,result FROM diadoc_invoice_workflow_operations
            WHERE workflow_id=? AND state='failed' ORDER BY id DESC LIMIT 1",[$record['id']])->fetch();
        $outcomes=array_column(json_decode($operation['result']??'[]',true)??[],'outcome');
        if (in_array('request_inactive',$outcomes,true)) {
            $actions=[];
            $reason=$operation['last_error'];
        } elseif (!diadoc_invoice_workflow_comparison_matches($record,$row,$item,$comparison,$rates)) {
            $actions=[];
            $needsRecheck=true;
            $reason=trim(($reason??'').' Сверка изменилась после первой попытки. Проверьте суммы и рейсы ниже. '
                .'После исправления данных обновите сверку и повторите решение.');
        }
        $reason??=$operation['last_error']??'Диадок не подтвердил операцию. Проверьте комплект и повторите действие.';
    }
    if ($state==='revoke_pending' || ($reason===null && in_array($state,['prepare_pending','reject_pending','approved'],true))) {
        $operationMessage=wquery("SELECT last_error FROM diadoc_invoice_workflow_operations
            WHERE workflow_id=? AND last_error IS NOT NULL ORDER BY id DESC LIMIT 1",[$record['id']])->fetchColumn() ?: null;
        $reason=$operationMessage??($state==='revoke_pending'
            ? 'Подпишите предложение об аннулировании в Диадоке. ЛК обновит статус после подтверждения.' : $reason);
    }
    if (array_intersect($actions,['prepare','approve']) && diadoc_invoice_workflow_remote_target(runtime_config())===[]) {
        $actions=array_values(array_diff($actions,['prepare','approve']));
        $reason??='Для отправки на подпись настройте получателя в Диадоке.';
    }
    $revocationDocuments=[];
    if ($state==='revoke_pending') {
        $payload=wquery("SELECT payload FROM diadoc_invoice_workflow_operations WHERE workflow_id=? AND operation='revoke'",
            [$record['id']])->fetchColumn();
        $pinned=json_decode(is_string($payload) ? $payload : 'null',true);
        foreach ($pinned['documents']??[] as $document) {
            $revocationDocuments[]=diadoc_invoice_workflow_document_url(diadoc_invoice_workflow_remote_document($document));
        }
    }
    return [
        'state'=>$state,
        'revision'=>hash('sha256',wjson([$row['approved_at'],$row['approved_revision'],
            $comparison['revision']??null,$state,$record['updated_at']??null])),
        'actions'=>$actions,
        'hasDifference'=>$comparison['hasDifference'],
        'assignedRole'=>$record['assigned_role']??($bucket==='terminals' && !$posted ? 'directory_senior_manager' : null),
        'comment'=>$record['comment']??null,
        'blockReason'=>$reason,
        'revocationDocuments'=>$revocationDocuments,
        'needsRecheck'=>$needsRecheck,
        'approvedAt'=>$record['approved_at']??null,
        'acceptedAt'=>$record['accepted_at']??null,
    ];
}

function diadoc_invoice_workflow_snapshot(array $item,array $comparison,array $rates): array {
    $withRecord=static function(array $line) use ($rates): array {
        $record=$rates[$line['trip']??0]['record']??null;
        if ($record!==null && !isset($line['container'])) {
            $values=json_decode($record['values_json'],true,64,JSON_THROW_ON_ERROR);
            $container=trim((string)($values['H']??''));
            if ($container!=='') $line['container']=$container;
        }
        return $line+['recordId'=>$record===null ? null : (int)$record['id']];
    };
    return array_intersect_key($comparison,array_fill_keys(['state','hasDifference','number','date','supplier','total','periodTotals'],true))
        +['documentId'=>$item['id'],'sellerInn'=>$item['sellerInn'],
            'lines'=>array_map($withRecord,$comparison['lines']),
            'registryTripTotals'=>array_map($withRecord,$comparison['registryTripTotals']??[])];
}

function diadoc_invoice_workflow_write(
    array $row,array $item,array $comparison,array $rates,array $documents,?array $record,
    string $action,?string $comment,string $requestRevision,int $actor
): array {
    $comparisonRevision=diadoc_invoice_workflow_comparison_revision($row,$rates);
    $snapshot=diadoc_invoice_workflow_snapshot($item,$comparison,$rates);
    $bucket=$row['approved_bucket'];
    $state=match ($action) {
        'escalate'=>'senior_review',
        'reject'=>'reject_pending',
        'revoke'=>'revoke_pending',
        default=>'prepare_pending',
    };
    $assigned=$record['assigned_role']??($bucket==='terminals' ? 'directory_senior_manager' : null);
    if ($action==='escalate') $assigned=$bucket==='terminals' ? 'directory_senior_manager' : 'directory_senior_logist';
    $submittedBy=$record['submitted_by']??($action==='escalate' ? $actor : null);
    $submittedAt=$record['submitted_at']??($bucket==='terminals' ? $row['approved_at'] : null);
    wquery("INSERT INTO diadoc_invoice_workflow
        (document_id,approval_at,bucket,source_revision,comparison_revision,state,has_difference,comparison,assigned_role,
        submitted_by,submitted_at,decided_by,decided_at,last_action,request_revision,comment)
        VALUES (?,?,?,?,?,?,?,?,?,?,IF(?='escalate',UTC_TIMESTAMP(6),?),?,IF(?='escalate',NULL,UTC_TIMESTAMP(6)),?,?,?) AS proposed
        ON DUPLICATE KEY UPDATE comparison_revision=proposed.comparison_revision,state=proposed.state,
        has_difference=proposed.has_difference,comparison=proposed.comparison,assigned_role=proposed.assigned_role,
        submitted_by=proposed.submitted_by,submitted_at=proposed.submitted_at,decided_by=proposed.decided_by,
        decided_at=proposed.decided_at,last_action=proposed.last_action,request_revision=proposed.request_revision,comment=proposed.comment",
        [$row['id'],$row['approved_at'],$bucket,$row['approved_revision'],$comparisonRevision,$state,(int)$comparison['hasDifference'],
            wjson($snapshot),$assigned,$submittedBy,$action,$submittedAt,$action==='escalate' ? null : $actor,
            $action,$action,$requestRevision,$comment]);
    $fresh=diadoc_invoice_workflow_record($row,true);
    if ($action!=='escalate') {
        $operation=$action==='approve' ? 'prepare' : $action;
        $payload=['documents'=>$documents,'reason'=>in_array($action,['reject','revoke'],true) ? $comment : null,'sourceRevision'=>$row['approved_revision'],
            'comparisonRevision'=>$comparisonRevision,'comparisonRecords'=>diadoc_invoice_workflow_comparison_records($rates)];
        wquery('INSERT INTO diadoc_invoice_workflow_operations (workflow_id,operation,idempotency_key,payload)
            VALUES (?,?,?,?)',[$fresh['id'],$operation,hash('sha256',wjson([$fresh['id'],$operation,$comparisonRevision])),wjson($payload)]);
    }
    workspace_audit(['label'=>'Решение по входящему счёту Диадока','category'=>'diadoc-invoice-workflow',
        'after'=>['document'=>(int)$row['id'],'bucket'=>$bucket,'action'=>$action,'assignedRole'=>$assigned,
            'revision'=>$comparisonRevision,'comment'=>$comment]]);
    return $fresh;
}

function diadoc_invoice_workflow_retry(
    array $record,string $action,?string $comment,string $revision,array $row,array $rates,array $item,array $comparison
): void {
    $operation=$action==='approve' ? 'prepare' : $action;
    $state=$operation.'_pending';
    $failed=wquery("SELECT id,payload,result FROM diadoc_invoice_workflow_operations
        WHERE workflow_id=? AND operation=? AND state='failed' FOR UPDATE",[$record['id'],$operation])->fetch();
    if (!$failed) throw new ApiError('invoice_workflow_changed','Операция уже изменилась.',409);
    $payload=json_decode($failed['payload'],true,64,JSON_THROW_ON_ERROR);
    if ($action==='reject' && $comment!==$record['comment']) {
        $outcomes=array_unique(array_column(json_decode($failed['result']??'[]',true)??[],'outcome'));
        if ($comment===null || !array_intersect($outcomes,['reason_required','reason_invalid'])
            || array_diff($outcomes,['reason_required','reason_invalid','manual_required','action_unavailable'])) {
            throw new ApiError('invoice_workflow_changed','Для повтора используйте сохранённую причину.',409);
        }
        $payload['reason']=$comment;
    } else {
        $comment=$record['comment'];
    }
    $comparisonRevision=diadoc_invoice_workflow_comparison_revision($row,$rates);
    $payload['comparisonRevision']=$comparisonRevision;
    $payload['comparisonRecords']=diadoc_invoice_workflow_comparison_records($rates);
    wquery("UPDATE diadoc_invoice_workflow_operations SET state='queued',payload=?,available_at=UTC_TIMESTAMP(6),
        last_error=NULL,lease_token=NULL,lease_until=NULL,finished_at=NULL WHERE id=?",
        [wjson($payload),$failed['id']]);
    $snapshot=$operation==='prepare' ? wjson(diadoc_invoice_workflow_snapshot($item,$comparison,$rates)) : $record['comparison'];
    wquery('UPDATE diadoc_invoice_workflow SET state=?,request_revision=?,comparison_revision=?,comparison=?,comment=? WHERE id=?',
        [$state,$revision,$comparisonRevision,$snapshot,$comment,$record['id']]);
}

function diadoc_invoice_workflow_request(string $bucket,array $body): array {
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $revision=$body['revision']??null;
    $action=$body['operation']??null;
    $comment=$body['comment']??null;
    if (!$id || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)
        || !in_array($action,['escalate','prepare','approve','reject','revoke'],true)
        || ($comment!==null && (!is_string($comment) || !mb_check_encoding($comment,'UTF-8') || mb_strlen($comment)>1000))) {
        throw new ApiError('invalid_invoice_workflow','Проверьте действие и пояснение к счёту.',400);
    }
    if (!diadoc_invoice_workflow_storage_ready()) {
        throw new ApiError('invoice_workflow_unavailable','Согласование счетов пока недоступно.',503);
    }
    $comment=$action==='prepare' || trim($comment??'')==='' ? null : trim($comment);
    return workspace_transaction(static function() use ($bucket,$id,$revision,$action,$comment): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        diadoc_rate_require_tab($bucket);
        $seniorApproval=$action==='approve' && diadoc_invoice_workflow_all_approval_allowed();
        if (!$seniorApproval && !diadoc_invoice_workflow_worker_allowed($bucket)) {
            throw new ApiError('forbidden','У вас нет права принять решение по этому счёту.',403);
        }
        $actor=(int)workspace_current_user()['id'];
        $table=workspace_table('vyvoz');
        $directories=diadoc_invoice_catalog_directories($table);
        [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,true,seniorApproval:$seniorApproval,workingInbox:true);
        if (!diadoc_incoming_invoice_updated_rules() && diadoc_incoming_invoice_source($row)==='manual') {
            throw new ApiError('invoice_workflow_unavailable','Обработка загруженных вручную счетов сейчас отключена.',503);
        }
        [$item,$reading]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,false);
        $posted=diadoc_incoming_invoice_updated_rules() && $action==='revoke' ? (diadoc_rate_receipts([$id])[$id]??null) : null;
        [$comparison,$rates,$originalVerified]=diadoc_invoice_catalog_rate_comparison($row,$item,$reading,$bucket,$directories,$table,$posted);
        $record=diadoc_invoice_workflow_record($row,true);
        $documents=diadoc_invoice_workflow_documents($row,$item);
        $view=diadoc_invoice_workflow_view($row,$item,$comparison,$rates,$record,$documents,$originalVerified);
        $lastActor=$action==='escalate' ? $record['submitted_by']??null : $record['decided_by']??null;
        if ($record!==null && $record['request_revision']===$revision && $record['last_action']===$action
            && (int)$lastActor===$actor && $record['comment']===$comment) return $view;
        if (!hash_equals($view['revision'],$revision)) {
            throw new ApiError('invoice_workflow_changed','Счёт или сверка изменились. Откройте карточку заново.',409);
        }
        if (!in_array($action,$view['actions'],true)) {
            throw new ApiError('invoice_workflow_forbidden',$view['blockReason']??'Это действие сейчас недоступно.',409);
        }
        if (diadoc_incoming_invoice_updated_rules() && $action!=='escalate') {
            return diadoc_incoming_invoice_decide($row,$item,$comparison,$rates,$documents,$record,$action,$comment,$revision,$actor);
        }
        if ($record!==null && $record['state']==='operation_failed') {
            if (!diadoc_invoice_workflow_comparison_matches($record,$row,$item,$comparison,$rates)) {
                throw new ApiError('invoice_workflow_changed','Сверка изменилась после отправки операции. Нужна повторная проверка.',409);
            }
            diadoc_invoice_workflow_retry($record,$action,$comment,$revision,$row,$rates,$item,$comparison);
            $record=diadoc_invoice_workflow_record($row,true);
        } else {
            $record=diadoc_invoice_workflow_write($row,$item,$comparison,$rates,$documents,$record,$action,$comment,$revision,$actor);
        }
        return diadoc_invoice_workflow_view($row,$item,$comparison,$rates,$record,$documents,$originalVerified);
    },true);
}
