<?php
declare(strict_types=1);

function diadoc_invoice_approval_revision(array $row,string $bucket,string $inn): string {
    [$register,$ambiguous]=diadoc_invoice_catalog_register($row,$inn);
    return hash('sha256',wjson([$row['recognition_revision'],$bucket,$inn,$ambiguous,
        $register===null ? null : diadoc_invoice_service_register_source($register)]));
}

function diadoc_invoice_approval_current(array $row,string $bucket,?string $inn): bool {
    return !$row['revoked'] && !$row['review_revoked'] && $inn!==null && $row['approved_bucket']===$bucket
        && $row['approved_inn']===$inn && $row['approved_revision']===diadoc_invoice_approval_revision($row,$bucket,$inn);
}

function diadoc_invoice_approval_hidden(array $row): bool {
    return $row['archive_version']!==null && wquery('SELECT value FROM workspace_meta WHERE `key`=?',
        [DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX.$row['id']])->fetchColumn()===wjson($row['archive_version']);
}

function diadoc_invoice_approval_set(string $bucket,array $body): void {
    diadoc_invoice_require_registry();
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $revision=$body['revision']??null;
    if (!$id || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)) {
        throw new ApiError('invalid_invoice_approval','Откройте счёт заново.',400);
    }
    workspace_transaction(static function() use ($bucket,$id,$revision): void {
        workspace_current_role_codes(true);
        diadoc_invoice_require_registry();
        $directories=diadoc_invoice_catalog_directories();
        [$row,$inn]=diadoc_invoice_catalog_find($id,$bucket,$directories,true);
        if ($inn===null || !hash_equals(diadoc_invoice_approval_revision($row,$bucket,$inn),$revision)) {
            throw new ApiError('invoice_approval_changed','Данные счёта изменились. Проверьте обновлённую карточку.',409);
        }
        if (diadoc_invoice_approval_current($row,$bucket,$inn)) return;
        $item=diadoc_invoice_catalog_item($row,$inn,'');
        if (!$item['archive'] || $row['revoked'] || $row['review_revoked'] || diadoc_rate_receipts([$id])) {
            throw new ApiError('invoice_approval_unavailable','Этот счёт сейчас нельзя передать в работу.',409);
        }
        if (diadoc_invoice_approval_hidden($row)) {
            throw new ApiError('invoice_approval_hidden','Верните счёт в сводку перед передачей.',409);
        }
        $actor=workspace_current_user();
        wquery('INSERT INTO diadoc_invoice_approvals (document_id,bucket,seller_inn,source_revision,actor_id)
            VALUES (?,?,?,?,?) AS proposed ON DUPLICATE KEY UPDATE bucket=proposed.bucket,seller_inn=proposed.seller_inn,
            source_revision=proposed.source_revision,actor_id=proposed.actor_id,approved_at=UTC_TIMESTAMP(6)',
            [$id,$bucket,$inn,$revision,$actor['id']]);
        workspace_audit(['label'=>'Счёт Диадока передан в работу','category'=>'diadoc-invoice-approval',
            'after'=>['document'=>$id,'bucket'=>$bucket,'sellerInn'=>$inn,'revision'=>$revision]]);
    },true);
}
