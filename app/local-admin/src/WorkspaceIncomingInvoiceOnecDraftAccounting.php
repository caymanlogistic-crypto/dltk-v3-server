<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceIncomingInvoiceOnecDemo.php';

function incoming_invoice_onec_draft_fingerprint(array $document): string {
    $normalize=static function(mixed $value) use (&$normalize): mixed {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value,SORT_STRING);
        return array_map($normalize,$value);
    };
    return hash('sha256',json_encode($normalize($document),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}

function incoming_invoice_onec_draft_accounting_patch(
    array $current,array $previousPayload,array $targetPayload,string $ref,string $originRef,string $fingerprint
): array {
    if (onec_data_guid($ref)!==$ref || onec_data_guid($originRef)!==$originRef
        || ($current['Ref_Key']??null)!==$ref || ($current['СчетНаОплатуПоставщика_Key']??null)!==$originRef
        || ($current['Posted']??null)!==false || ($current['DeletionMark']??null)!==false
        || ($current['ВидОперации']??null)!=='Услуги' || ($current['Товары']??null)!==[]
        || !preg_match('/^[A-Za-z0-9+\/=]{4,128}$/D',(string)($current['DataVersion']??''))) {
        throw new IncomingInvoiceOnecReview('onec_draft_identity');
    }
    if (!hash_equals($fingerprint,incoming_invoice_onec_draft_fingerprint($current))) {
        throw new IncomingInvoiceOnecReview('onec_draft_preimage');
    }
    $headerMask=array_fill_keys(INCOMING_ONEC_RECEIPT_ACCOUNTING_HEADER,true);
    $lineMask=array_fill_keys(INCOMING_ONEC_RECEIPT_ACCOUNTING_LINE,true);
    $previousLines=$previousPayload['Услуги']??null;
    $targetLines=$targetPayload['Услуги']??null;
    $currentLines=$current['Услуги']??null;
    if (!is_array($previousLines) || !is_array($targetLines) || !is_array($currentLines)
        || !array_is_list($previousLines) || !array_is_list($targetLines) || !array_is_list($currentLines)
        || !$currentLines || count($previousLines)!==count($targetLines) || count($currentLines)!==count($targetLines)) {
        throw new IncomingInvoiceOnecReview('onec_draft_rows');
    }
    unset($previousPayload['Услуги'],$targetPayload['Услуги']);
    if (incoming_invoice_onec_draft_fingerprint(array_diff_key($previousPayload,$headerMask))
        !==incoming_invoice_onec_draft_fingerprint(array_diff_key($targetPayload,$headerMask))
        || !incoming_invoice_onec_demo_matches($current,array_diff_key($previousPayload,$headerMask))) {
        throw new IncomingInvoiceOnecReview('onec_draft_immutable');
    }
    foreach ($previousLines as $index=>$previousLine) {
        $targetLine=$targetLines[$index];
        $currentLine=$currentLines[$index];
        if (!is_array($previousLine) || !is_array($targetLine) || !is_array($currentLine)
            || incoming_invoice_onec_draft_fingerprint(array_diff_key($previousLine,$lineMask))
                !==incoming_invoice_onec_draft_fingerprint(array_diff_key($targetLine,$lineMask))
            || !incoming_invoice_onec_demo_matches($currentLine,array_diff_key($previousLine,$lineMask))) {
            throw new IncomingInvoiceOnecReview('onec_draft_immutable');
        }
    }
    $target=$targetPayload+['Услуги'=>$targetLines];
    if (incoming_invoice_onec_demo_matches($current,$target)) return [];
    if (!incoming_invoice_onec_demo_matches($current,$previousPayload+['Услуги'=>$previousLines])) {
        throw new IncomingInvoiceOnecReview('onec_draft_changed');
    }
    $headers=array_intersect_key($targetPayload,$headerMask);
    foreach ($headers as $key=>$value) {
        if (!is_string($value) || trim($value)==='' || !array_key_exists($key,$current)) {
            throw new IncomingInvoiceOnecReview('onec_draft_accounting');
        }
    }
    $patch=[];
    foreach ($headers as $key=>$value) {
        if ($current[$key]!==$value) $patch[$key]=$value;
    }
    $updatedLines=[];
    foreach ($targetLines as $index=>$targetLine) {
        $intended=array_intersect_key($targetLine,$lineMask);
        if (array_diff_key($intended,$currentLines[$index])) throw new IncomingInvoiceOnecReview('onec_draft_accounting');
        $updatedLines[]=array_replace($currentLines[$index],$intended);
    }
    if ($updatedLines!==$currentLines) $patch['Услуги']=$updatedLines;
    return $patch;
}

function incoming_invoice_onec_draft_accounting_matches(array $before,array $patch,array $after): bool {
    $expected=array_replace($before,$patch);
    unset($expected['DataVersion'],$after['DataVersion']);
    return hash_equals(incoming_invoice_onec_draft_fingerprint($expected),incoming_invoice_onec_draft_fingerprint($after));
}

function incoming_invoice_onec_draft_accounting_apply(array $before,array $patch,callable $send,callable $read): array {
    $http=null;
    if ($patch) {
        try {
            $http=$send($patch,$before['DataVersion']);
        } catch (IntegrationServiceError $error) {
            // A request without a response may have reached 1C. Confirm by reading the same document.
        }
    }
    $after=$read();
    $confirmed=is_array($after) && incoming_invoice_onec_draft_accounting_matches($before,$patch,$after);
    $writeAccepted=$patch===[] || (is_int($http) && $http>=200 && $http<300);
    return ['confirmed'=>$confirmed,'writeAccepted'=>$writeAccepted,'patchHttp'=>$http,'current'=>$after];
}
