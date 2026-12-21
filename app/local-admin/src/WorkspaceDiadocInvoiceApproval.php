<?php
declare(strict_types=1);

const DIADOC_INVOICE_RECALL_PREFIX='diadoc-invoice-recall:';
const DIADOC_INVOICE_APPROVAL_BATCH_LIMIT=100;

function diadoc_invoice_approval_revision(array $row,string $bucket,string $inn): string {
    [$register,$ambiguous]=diadoc_invoice_catalog_register($row,$inn);
    return hash('sha256',wjson([$row['recognition_revision'],$bucket,$inn,$ambiguous,
        $register===null ? null : diadoc_invoice_service_register_source($register)]));
}

function diadoc_invoice_approval_current(array $row,string $bucket,?string $inn): bool {
    if (diadoc_incoming_invoice_updated_rules() && ($row['approved_at']??null)!==null
        && (diadoc_invoice_workflow_record($row)['state']??null)==='recheck_required') return false;
    return !$row['revoked'] && !$row['review_revoked'] && $inn!==null && $row['approved_bucket']===$bucket
        && $row['approved_inn']===$inn && ($row['approved_revision']===diadoc_invoice_approval_revision($row,$bucket,$inn)
            || diadoc_invoice_workflow_retains_approval($row));
}

function diadoc_invoice_approval_hidden(array $row): bool {
    return $row['archive_version']!==null && wquery('SELECT value FROM workspace_meta WHERE `key`=?',
        [DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX.$row['id']])->fetchColumn()===wjson($row['archive_version']);
}

function diadoc_invoice_recall_enabled(): bool {
    $runtime=runtime_config();
    return ($runtime['DIADOC_INVOICE_TEST_RECALL']??null)==='1'
        && in_array(parse_url($runtime['APP_URL'],PHP_URL_HOST),['127.0.0.1','localhost','[::1]'],true)
        && in_array($_SERVER['REMOTE_ADDR']??null,['127.0.0.1','::1'],true);
}

function diadoc_invoice_transfer_revision(string $source,?string $recallGeneration): string {
    return $recallGeneration===null ? $source : hash('sha256',wjson([$source,$recallGeneration]));
}

function diadoc_invoice_recall_revision(array $row): string {
    return hash('sha256',wjson([$row['id'],$row['approved_revision'],$row['approved_at']]));
}

function diadoc_invoice_transferable_comparison(array $comparison): bool {
    if (!in_array($comparison['state'],['matched','different'],true) || empty($comparison['lines'])) return false;
    $periods=diadoc_rate_invoice_periods($comparison['lines']);
    if (!$periods || !$periods['current']) return false;
    foreach ($periods['current'] as $line) {
        if (empty($line['trip']) || !is_int($line['baseMinor']??null) || !empty($line['issue'])) return false;
    }
    return !$periods['historical'] || (is_int($comparison['total']??null)
        && !array_filter($periods['current'],static fn(array $line): bool=>!is_int($line['incomingMinor']??null) || $line['incomingMinor']<0)
        && array_sum(diadoc_rate_invoice_period_totals($periods))===$comparison['total']);
}

function diadoc_invoice_approval_can_transfer(array $row,?string $inn,bool $archive,?array $saved,bool $approved): bool {
    return !$approved && $saved===null && $inn!==null && $archive && !$row['revoked'] && !$row['review_revoked'];
}

function diadoc_invoice_approval_blocked_review(array $comparison,bool $verified,?array $workflow): ?string {
    if (($comparison['state']??null)==='posted') return null;
    if ($workflow!==null && ($workflow['state']!=='senior_review'
        || !in_array($workflow['last_action']??null,[null,'escalate'],true)
        || !empty($workflow['decided_at']) || !empty($workflow['approved_at']) || !empty($workflow['accepted_at'])
        || !empty($workflow['decision_package']))) {
        return null;
    }
    [, $reason]=diadoc_incoming_invoice_review_actions($comparison,'review',$verified,true,true);
    if ($reason!==null && $workflow!==null
        && wquery('SELECT 1 FROM diadoc_invoice_workflow_operations WHERE workflow_id=? LIMIT 1',[$workflow['id']])->fetchColumn()) {
        return null;
    }
    return $reason;
}

function diadoc_invoice_recalled_review_status(array $comparison,bool $verified,bool $needsOriginal=false): ?array {
    if (in_array(DIADOC_RATE_CONFLICTING_ORIGINAL,$comparison['messages']??[],true)) return null;
    $reason=diadoc_invoice_approval_blocked_review($comparison,$verified,null);
    if ($needsOriginal) $reason='Откройте карточку, чтобы проверить оригинал счёта.';
    elseif ($reason===DIADOC_INCOMING_INVOICE_UNVERIFIED_ROWS) $reason.=' Сверьте строки по оригиналу.';
    return $reason===null ? null : ['status'=>'Возвращён на сверку','nextStep'=>$reason];
}

function diadoc_invoice_recalled_for_review(array $row): bool {
    return $row['recall_generation']!==null && $row['approved_at']===null && !$row['revoked'] && !$row['review_revoked'];
}

function diadoc_invoice_approval_recall(
    string $bucket,int $id,string $revision,array $directories,?array $saved,bool $batch,bool $forReview=false
): void {
    [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,true);
    if ($row['approved_revision']===null
        && ((!$batch && !$forReview) || $row['recall_generation']===wjson($revision))) return;
    if ($saved!==null || !hash_equals(diadoc_invoice_recall_revision($row),$revision)
        || !diadoc_invoice_approval_current($row,$bucket,$inn)) {
        throw new ApiError('invoice_approval_changed','Состояние счёта изменилось. Проверьте обновлённую карточку.',409);
    }
    $workflow=diadoc_invoice_workflow_record($row,true);
    if (diadoc_invoice_workflow_locks_transfer($workflow)) {
        throw new ApiError('invoice_workflow_in_progress','По счёту уже передано решение для Диадока.',409);
    }
    if ($forReview) {
        [$item,$reading]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,false);
        [$comparison,,$verified]=diadoc_invoice_catalog_rate_comparison(
            $row,$item,$reading,$bucket,$directories,workspace_table('vyvoz'));
        if (diadoc_invoice_approval_blocked_review($comparison,$verified,$workflow)===null) {
            throw new ApiError('invoice_approval_changed','Счёт больше не требует возврата на сверку.',409);
        }
    }
    wquery('DELETE FROM diadoc_invoice_approvals WHERE document_id=?',[$id]);
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) AS proposed ON DUPLICATE KEY UPDATE value=proposed.value',
        [DIADOC_INVOICE_RECALL_PREFIX.$id,wjson($revision)]);
    workspace_audit(['label'=>'Счёт Диадока возвращён с работы','category'=>'diadoc-invoice-approval',
        'before'=>['document'=>$id,'bucket'=>$bucket,'sellerInn'=>$inn,'revision'=>$row['approved_revision']]]);
}

function diadoc_invoice_approval_set(string $bucket,array $body): void {
    diadoc_invoice_require_registry();
    $action=$body['action']??null;
    $forReview=$action==='return-for-review';
    $recall=$forReview || in_array($action,['recall-approval','recall-approval-batch'],true);
    if ($recall && !($forReview ? diadoc_incoming_invoice_updated_rules() : diadoc_invoice_recall_enabled())) {
        throw new ApiError('forbidden','Возврат с работы недоступен.',403);
    }
    $batch=in_array($action,['approve-batch','recall-approval-batch'],true);
    $mixed=$action==='recall-approval-batch';
    $entries=$batch ? ($body['documents']??null) : [$body];
    if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries)>DIADOC_INVOICE_APPROVAL_BATCH_LIMIT) {
        throw new ApiError('invalid_invoice_batch','Выберите от 1 до '.DIADOC_INVOICE_APPROVAL_BATCH_LIMIT.' счетов.',400);
    }
    $documents=[];
    foreach ($entries as $entry) {
        $id=filter_var($entry['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $revision=$entry['revision']??null;
        $category=$mixed ? ($entry['bucket']??null) : $bucket;
        if (!$id || isset($documents[$id]) || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)
            || ($mixed && !in_array($category,['carriers','terminals'],true))) {
            throw new ApiError('invalid_invoice_approval',$batch ? 'Откройте список счетов заново.' : 'Откройте счёт заново.',400);
        }
        $documents[$id]=[$category,$revision];
    }
    ksort($documents,SORT_NUMERIC);
    workspace_transaction(static function() use ($documents,$batch,$recall,$forReview): void {
        workspace_current_role_codes(true);
        diadoc_invoice_require_registry();
        $directories=diadoc_invoice_catalog_directories();
        $receipts=diadoc_rate_receipts(array_keys($documents));
        $actor=(int)workspace_current_user()['id'];
        foreach ($documents as $id=>[$category,$revision]) {
            try {
                $saved=$receipts[$id]??null;
                if ($recall) diadoc_invoice_approval_recall($category,$id,$revision,$directories,$saved,$batch,$forReview);
                else diadoc_invoice_approval_write($category,$id,$revision,$directories,$saved,$actor);
            } catch (ApiError $error) {
                if (!$batch || !in_array($error->httpStatus,[404,409],true)) throw $error;
                throw new ApiError($error->publicCode,$error->publicMessage,409,['document'=>$id]);
            }
        }
    },true);
}

function diadoc_invoice_approval_write(string $bucket,int $id,string $revision,array $directories,?array $saved,int $actor): void {
    [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,true);
    $sourceRevision=$inn===null ? null : diadoc_invoice_approval_revision($row,$bucket,$inn);
    if ($sourceRevision===null || !hash_equals(diadoc_invoice_transfer_revision($sourceRevision,$row['recall_generation']),$revision)) {
        throw new ApiError('invoice_approval_changed','Данные счёта изменились. Проверьте обновлённую карточку.',409);
    }
    if (diadoc_invoice_workflow_locks_transfer(diadoc_invoice_workflow_record($row,true))) {
        throw new ApiError('invoice_workflow_in_progress','По счёту уже передано решение для Диадока.',409);
    }
    if (diadoc_invoice_approval_current($row,$bucket,$inn)) return;
    $item=diadoc_invoice_catalog_item($row,$inn,'');
    if (!diadoc_invoice_approval_can_transfer($row,$inn,$item['archive'],$saved,false)) {
        throw new ApiError('invoice_approval_unavailable','Этот счёт сейчас нельзя передать в работу.',409);
    }
    if (diadoc_invoice_approval_hidden($row)) {
        throw new ApiError('invoice_approval_hidden','Верните счёт в сводку перед передачей.',409);
    }
    if (diadoc_incoming_invoice_updated_rules()) {
        if (function_exists('manual_invoice_duplicate_of') && manual_invoice_duplicate_of($row)!==null) {
            throw new ApiError('invoice_approval_duplicate','Найден совпадающий счёт среди загруженных вручную.',409);
        }
        [$item,$reading]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,false);
        [$comparison,,$verified]=diadoc_invoice_catalog_rate_comparison(
            $row,$item,$reading,$bucket,$directories,workspace_table('vyvoz'));
        if (in_array(DIADOC_RATE_CONFLICTING_ORIGINAL,$comparison['messages'],true)) {
            throw new ApiError('invoice_approval_conflicting_original',DIADOC_RATE_CONFLICTING_ORIGINAL,409);
        }
        if (!$verified || !diadoc_invoice_transferable_comparison($comparison)) {
            throw new ApiError('invoice_approval_unrecognized',
                'Сначала проверьте распознавание всех услуг, рейсы и ставки по счёту.',409);
        }
    } elseif (diadoc_rate_conflicting_original($row,$inn,$directories)) {
        throw new ApiError('invoice_approval_conflicting_original',DIADOC_RATE_CONFLICTING_ORIGINAL,409);
    }
    wquery('INSERT INTO diadoc_invoice_approvals (document_id,bucket,seller_inn,source_revision,actor_id,notify_recipient)
        VALUES (?,?,?,?,?,TRUE) AS proposed ON DUPLICATE KEY UPDATE bucket=proposed.bucket,seller_inn=proposed.seller_inn,
        source_revision=proposed.source_revision,actor_id=proposed.actor_id,approved_at=UTC_TIMESTAMP(6),notify_recipient=TRUE',
        [$id,$bucket,$inn,$sourceRevision,$actor]);
    if ($bucket==='terminals' && !diadoc_incoming_invoice_updated_rules()) diadoc_invoice_workflow_route_terminal($id,$actor);
    workspace_audit(['label'=>'Счёт Диадока передан в работу','category'=>'diadoc-invoice-approval',
        'after'=>['document'=>$id,'bucket'=>$bucket,'sellerInn'=>$inn,'revision'=>$sourceRevision]]);
}
