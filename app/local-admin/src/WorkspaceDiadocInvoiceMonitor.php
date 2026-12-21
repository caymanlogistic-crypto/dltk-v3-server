<?php
declare(strict_types=1);

function diadoc_invoice_monitor_enabled(bool $registry,array $query): bool {
    return $registry && ($query['monitor']??null)==='1' && diadoc_rate_full_archive_allowed();
}

function diadoc_invoice_monitor_hub(array $item,array $comparison,bool $verified,?string $priorHandoff=null): array {
    $reasons=[];
    if (empty($item['archive'])) $reasons[]='Оригинал счёта ещё не загружен.';
    if (empty($item['sellerInn'])) $reasons[]='Поставщик счёта не подтверждён.';
    if (!empty($item['needsRegister'])) $reasons[]='Нужен подтверждённый или исправленный реестр.';
    if (!$verified) $reasons[]='Не подтверждены все строки исходного счёта или реестра.';
    if (empty($comparison['lines'])) $reasons[]='В сверке пока нет подтверждённых услуг.';
    $oldPeriodRows=0;
    $oldPeriodMinor=0;
    foreach ($comparison['lines']??[] as $line) {
        if (!empty($line['old'])) {
            $oldPeriodRows++;
            $oldPeriodMinor+=$line['incomingMinor']??0;
            continue;
        }
        if (!empty($line['issue'])) $reasons[]=$line['issue'];
    }
    foreach ($comparison['registryTripTotals']??[] as $line) {
        if (!empty($line['old']) || str_starts_with($line['issue']??'', 'Старый период')) continue;
        if (!empty($line['issue']) || !empty($line['needsBreakdown'])) {
            $reasons[]=$line['issue']??'Нужна разбивка услуг реестра.';
        }
    }
    array_push($reasons,...($comparison['messages']??[]));
    $ready=isset($item['transferRevision']);
    if (!$ready && !$reasons) {
        $reasons[]=$oldPeriodRows && !diadoc_invoice_transferable_comparison($comparison)
            ? 'Нет подтверждённых строк нового периода, доступных для выдачи.'
            : 'Условия выдачи счёта ещё не подтверждены.';
    }
    return ['stage'=>$ready ? 'hub_ready' : ($priorHandoff===null ? 'hub_review' : 'hub_recheck'),'verified'=>$verified,'ready'=>$ready,
        'difference'=>$comparison['hasDifference']??false,'archiveVersion'=>$item['archiveVersion']??null,
        'oldPeriodRows'=>$oldPeriodRows,'oldPeriodMinor'=>$oldPeriodMinor,
        'reasons'=>$ready ? [] : array_values(array_unique(array_filter($reasons)))];
}

function diadoc_invoice_monitor_operations(array $workflows,bool $prepareOnly=false): array {
    if (!$workflows) return [];
    $ids=array_column($workflows,'id');
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $latest=wquery("SELECT op.workflow_id,op.operation,op.state,op.last_error,
            IF(op.operation='prepare' AND op.state='failed',op.payload,NULL) AS payload,
            IF(op.operation='prepare' AND op.state='failed',op.result,NULL) AS result,
            DATE_FORMAT(COALESCE(op.finished_at,op.created_at),'%Y-%m-%dT%H:%i:%s.%fZ') AS since
        FROM diadoc_invoice_workflow_operations op
        JOIN (SELECT workflow_id,MAX(id) AS latest_id FROM diadoc_invoice_workflow_operations
            WHERE workflow_id IN ($slots) AND state<>'cancelled' GROUP BY workflow_id) latest ON latest.latest_id=op.id".
        ($prepareOnly ? " WHERE op.operation='prepare' AND op.state='failed'" : ''),
        $ids)->fetchAll();
    return array_column($latest,null,'workflow_id');
}

function diadoc_invoice_monitor_sent(array $row,?array $workflow,?array $operation,?array $actionableStatus=null): array {
    $decision=json_decode($workflow['decision_package']??'null',true);
    $state=diadoc_incoming_invoice_display_state($workflow)??'review';
    $stage=match ($state) {
        'operation_failed'=>'diadoc_attention',
        'revoke_pending','reject_pending'=>'revocation_pending',
        'revoked','rejected'=>'revoked',
        'recheck_required'=>'hub_recheck',
        'waiting_support'=>'waiting_closing',
        'prepare_pending'=>'preparing_signature',
        'approved'=>!empty($decision['primarySignaturePending']) ? 'waiting_primary_signature' : 'signature_requested',
        'accepted'=>'signed',
        'senior_review'=>'senior_review',
        default=>'employee_review',
    };
    if ($stage==='revoked' && ($operation['operation']??null)==='revoke' && ($operation['state']??null)==='failed') {
        $stage='diadoc_attention';
    }
    $error=$operation['last_error']??'';
    $reason=match (true) {
        !empty($decision['waitReason'])=>$decision['waitReason'],
        $stage!=='diadoc_attention'=>null,
        str_starts_with($error,'Комплект изменился')=>'Комплект изменился после запроса подписи. Требуется сверить прежнее поручение.',
        str_contains($error,'не предложил подпись')=>'Старая попытка передачи не получила доступного действия подписи.',
        str_contains($error,'аннулиро')=>'Требуется сверить результат аннулирования и отмену разноски в ЛК.',
        default=>'Результат операции Диадока требует проверки в карточке.',
    };
    $date=$workflow['updated_at']??$row['approved_at']??null;
    $snapshot=json_decode($workflow['comparison']??'null',true);
    $oldPeriodRows=0;
    $oldPeriodMinor=0;
    foreach ($snapshot['lines']??[] as $line) {
        if (empty($line['old'])) continue;
        $oldPeriodRows++;
        $oldPeriodMinor+=$line['incomingMinor']??0;
    }
    if ($actionableStatus!==null) $reason=$actionableStatus['nextStep'];
    return ($actionableStatus??[])+['stage'=>$stage,'since'=>$date!==null ? str_replace(' ','T',$date).'Z' : ($operation['since']??null),
        'operation'=>$operation['operation']??null,'operationState'=>$operation['state']??null,'reason'=>$reason,
        'agreed'=>!empty($workflow['approved_at'])
            || ($actionableStatus!==null && diadoc_incoming_invoice_agreed_before_signature_failure($workflow)) || (
            ($workflow['last_action']??null)==='approve' && !empty($workflow['decided_at'])
            && in_array($state,['waiting_support','prepare_pending','approved','accepted'],true)),
        'oldPeriodRows'=>$snapshot===null ? null : $oldPeriodRows,
        'oldPeriodMinor'=>$snapshot===null ? null : $oldPeriodMinor,
        'difference'=>$workflow===null ? null : (bool)$workflow['has_difference']];
}
