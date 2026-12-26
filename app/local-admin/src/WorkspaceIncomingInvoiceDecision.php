<?php
declare(strict_types=1);

foreach (['WorkspaceManualInvoiceImport.php','WorkspaceIncomingInvoiceOnec.php'] as $component) {
    $module=__DIR__.'/'.$component;
    if (is_file($module)) require_once $module;
}
require_once __DIR__.'/WorkspaceIncomingInvoicePackage.php';
require_once __DIR__.'/WorkspaceIncomingInvoiceRecovery.php';

const DIADOC_INCOMING_INVOICE_UNVERIFIED_ROWS='Не подтверждены все строки исходного счёта или реестра.';
const DIADOC_INCOMING_INVOICE_SERVICE_BREAKDOWN='Укажите разбивку услуг в реестре по рейсам нового периода.';

function diadoc_incoming_invoice_source(array $row): string {
    return $row['box_id']==='00000000000040008000000000000001' ? 'manual' : 'diadoc';
}

function diadoc_incoming_invoice_closings(array $row,?array &$expected=null,array $previous=[]): array {
    if (diadoc_incoming_invoice_source($row)==='manual') {
        return function_exists('manual_invoice_closing_documents') ? manual_invoice_closing_documents($row) : [];
    }
    $zip=diadoc_invoice_connection_open_archive($row);
    $files=[];
    $holder=null;
    $invoiceInfo=[];
    $links=[];
    $deadline=hrtime(true)+DIADOC_INVOICE_SUPPORT_PDF_BUDGET_NS;
    if ($zip!==null) try {
        $invoiceInfo=diadoc_invoice_support_entities($row,$zip)[$row['entity_id']]['DocumentInfo']??[];
        $files=diadoc_invoice_support_candidates($row,$zip,$links,holder:$holder,previous:$previous);
    } finally { $zip->close(); }
    $closings=array_column($files,'closing');
    $late=diadoc_invoice_late_support_candidates($row,$invoiceInfo,$holder,$links,$deadline,$previous,findByRegister:!$closings);
    array_push($closings,...array_column($late,'closing'));
    if ($expected!==null) {
        $expected=array_replace($expected,$links);
        return $closings;
    }
    return array_values(array_column($closings,null,'identity'));
}

function diadoc_incoming_invoice_known_originals(array $row,ZipArchive $zip): array {
    $expected=[];
    diadoc_invoice_support_candidates($row,$zip,$expected,onlyExpected:true);
    $invoiceInfo=diadoc_invoice_support_entities($row,$zip)[$row['entity_id']]['DocumentInfo']??[];
    diadoc_invoice_late_support_candidates($row,$invoiceInfo,null,$expected,hrtime(true));
    return $expected;
}

function diadoc_incoming_invoice_agreed_before_signature_failure(?array $record): bool {
    if (($record['state']??null)!=='operation_failed' || ($record['last_action']??null)!=='approve'
        || empty($record['decided_by']) || empty($record['decided_at'])) return false;
    if (!empty($record['approved_at'])) return true;
    $package=json_decode($record['decision_package']??'null',true);
    return is_bool($package['waitingForClosingAtDecision']??null);
}

function diadoc_incoming_invoice_review_actions(array $comparison,string $state,bool $originalVerified,bool $worker,bool $senior): array {
    if (!in_array($state,['review','senior_review'],true) || (!$worker && !$senior)) return [[],null];
    if (diadoc_invoice_transferable_comparison($comparison)) {
        $reason=$originalVerified ? null : ($comparison['messages'][0]??DIADOC_INCOMING_INVOICE_UNVERIFIED_ROWS);
    } else {
        $issues=array_filter(array_column($comparison['lines']??[],'issue'));
        $reasons=array_unique(array_filter([...($comparison['messages']??[]),...$issues]));
        if (array_filter($comparison['registryTripTotals']??[],static fn(array $total): bool=>
            !empty($total['totalOnly']) && ($total['issue']??null)!==diadoc_rate_trip_status(['state'=>'old_period']))) {
            $reasons=array_diff($reasons,['Не определено поле ЛК для услуги']);
            $reasons[]=DIADOC_INCOMING_INVOICE_SERVICE_BREAKDOWN;
        }
        $periods=diadoc_rate_invoice_periods($comparison['lines']??[]);
        if (!empty($periods['historical']) && !$periods['current']) {
            $reasons[]='В счёте нет рейсов нового периода. Требуется отдельная сверка старого периода.';
        }
        $reason=$reasons ? implode(' · ',$reasons) : 'Не подтверждены рейсы и ставки по всем строкам счёта.';
    }
    $canApprove=$reason===null && ($senior || ($state==='review' && !$comparison['hasDifference']));
    $actions=$canApprove ? ['approve'] : [];
    if ($worker && !$senior && $state==='review') $actions[]='escalate';
    if (!$canApprove && $reason===null && $comparison['hasDifference']) {
        $reason=$state==='senior_review' ? null : 'Счёт с расхождениями согласовывает старший сотрудник.';
    }
    return [$actions,$reason];
}

function diadoc_incoming_invoice_hub_review_status(string $reason): array {
    return ['stage'=>'return_for_review','status'=>'Требуется сверка в хабе',
        'nextStep'=>rtrim($reason,'.').'. Попросите вернуть счёт на сверку через хаб.'];
}

function diadoc_incoming_invoice_view(
    array $row,array $item,array $comparison,?array $record,array $documents,bool $originalVerified
): array {
    $bucket=$row['approved_bucket'];
    $state=diadoc_incoming_invoice_display_state($record)??($comparison['state']==='posted' ? 'posted' : 'review');
    $decisionPackage=json_decode($record['decision_package']??'null',true);
    $worker=diadoc_invoice_workflow_worker_allowed($bucket);
    $senior=diadoc_invoice_workflow_all_approval_allowed() || diadoc_rate_override_allowed($bucket);
    [$actions,$reason]=diadoc_incoming_invoice_review_actions($comparison,$state,$originalVerified,$worker,$senior);
    $operation=null;
    if (in_array($state,['revoke_pending','revoked','operation_failed'],true)) {
        $operation=wquery("SELECT operation,payload,result,last_error,state FROM diadoc_invoice_workflow_operations
            WHERE workflow_id=? AND state<>'cancelled' ORDER BY id DESC LIMIT 1",[$record['id']])->fetch() ?: null;
    }
    $recovery=false;
    if ($operation && diadoc_incoming_invoice_initial_preparation_failed($record,$operation)) {
        $recovery=true;
        [$actions,$reason]=diadoc_incoming_invoice_review_actions($comparison,'review',$originalVerified,$worker,$senior);
        $actions=array_values(array_intersect($actions,['approve']));
        if ($actions) {
            [$package]=diadoc_incoming_invoice_prepare_package($row,[
                'invoice'=>$documents,'registerRequired'=>!empty($item['needsRegister']),
            ],$item['sellerInn']);
            if ($package['waitReason']!==null) {
                $actions=[];
                $reason=($package['waitingForClosing']??false)
                    ? 'Сначала нужны подтверждённые оригиналы УПД или акта по этому счёту.' : $package['waitReason'];
            } else {
                $reason=$record['last_action']==='approve'
                    ? 'Прежнее решение сохранено. Подтвердите текущий проверенный комплект.'
                    : 'Прежняя подготовка к подписи завершилась до отправки. Согласуйте проверенный комплект.';
            }
        }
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
        'waiting_support'=>$decisionPackage['waitReason']??'Решение сохранено. Ожидается УПД или акт.',
        'recheck_required'=>'Данные счёта изменились. Ожидается повторная сверка в Хабе.',
        'revoke_pending'=>'В Диадоке требуется подписать предложения об аннулировании. ЛК проверяет отправку.',
    ];
    $reason=$messages[$state]??$reason;
    if ($state==='approved' && !empty($decisionPackage['primarySignaturePending'])) {
        $reason='В Диадоке требуется передать УПД на основную подпись настроенному подписанту.';
    }
    $urls=[];
    $recoveryUrls=[];
    $actionableStatus=null;
    if ($operation===null && ($worker || $senior)
        && ($reviewReason=diadoc_invoice_approval_blocked_review($comparison,$originalVerified,$record))!==null) {
        $actionableStatus=diadoc_incoming_invoice_hub_review_status($reviewReason);
        $reason=$actionableStatus['nextStep'];
    }
    if ($operation) {
        $operationPayload=json_decode($operation['payload']??'null',true)??[];
        if (!$recovery || $reason===null) {
            $reason=diadoc_incoming_invoice_recovery_reason($operationPayload)??(($operation['last_error']??null) ?: $reason);
        }
        $kind=diadoc_incoming_invoice_recovery_list_kind($record,$operation);
        $priorReceipt=in_array($kind,['previous_receipt','agreed_previous_receipt'],true);
        $saved=($worker || $senior) && $state==='operation_failed'
            && (diadoc_incoming_invoice_agreed_before_signature_failure($record) || $priorReceipt
                || !empty($operationPayload['legacyPackageDispatchBlocked']))
            ? diadoc_incoming_invoice_saved_preparation($operation,$operationPayload) : null;
        if ($kind==='unsent') {
            $actionableStatus=diadoc_incoming_invoice_recovery_list_status($kind,in_array('approve',$actions,true) ? 'complete' : null);
        } elseif ($kind==='check_previous') {
            $actionableStatus=diadoc_incoming_invoice_recovery_list_status($kind,null);
        }
        if ($saved!==null) {
            if ($priorReceipt) $reason='В истории есть прежнее поручение по счёту. Проверьте адресата в Диадоке.';
            $recoveryUrls=array_map(static fn(array $document): string=>
                diadoc_invoice_workflow_document_url(diadoc_invoice_workflow_remote_document($document)),
                array_values($saved['documents']));
            $known=$kind==='agreed_previous' || $priorReceipt;
            $packageState=$known ? diadoc_incoming_invoice_recovery_package_state($row,$item,$documents) : null;
            if ($known) $actionableStatus=diadoc_incoming_invoice_recovery_list_status($kind,$packageState);
            if ($priorReceipt && $packageState==='waiting_closing') {
                $reason=diadoc_incoming_invoice_previous_receipt_wait_reason($actionableStatus['nextStep'],$comparison);
            } elseif ($packageState==='waiting_closing' || (!$known && !diadoc_incoming_invoice_closings($row))) {
                $reason=trim(($reason??'').' Для продолжения нужен подтверждённый УПД или акт.');
            }
        }
        $needsRevocation=$state==='revoke_pending' || ($state==='revoked' && $operation
            && in_array($operation['state'],['queued','awaiting_diadoc','processing'],true));
        if ($needsRevocation && $state==='revoked') $reason??='Требуется отправить предложение по документу, полученному позднее.';
        if ($needsRevocation) foreach ($operationPayload['documents']??[] as $document) {
            $urls[]=diadoc_invoice_workflow_document_url(diadoc_invoice_workflow_remote_document($document));
        }
    }
    $source=diadoc_incoming_invoice_source($row);
    $signature=diadoc_incoming_invoice_signature_label($source,$state,$decisionPackage);
    $view=['state'=>$state,'workflowVersion'=>2,'source'=>$source,'signatureLabel'=>$signature,'revision'=>hash('sha256',wjson([$row['approved_at'],$row['approved_revision'],
        $comparison['revision']??null,$state,$record['updated_at']??null])),'actions'=>$actions,
        'hasDifference'=>$comparison['hasDifference'],'assignedRole'=>$record['assigned_role']??null,'comment'=>$record['comment']??null,
        'agreedBeforeSignatureFailure'=>diadoc_incoming_invoice_agreed_before_signature_failure($record),
        'blockReason'=>$reason,'revocationDocuments'=>$urls,'recoveryDocuments'=>$recoveryUrls,'needsRecheck'=>$state==='recheck_required',
        'waitingForClosing'=>$state==='waiting_support' && ($decisionPackage['waitingForClosing']??true),
        'approvedAt'=>$record['approved_at']??null,'acceptedAt'=>$record['accepted_at']??null];
    if ($actionableStatus!==null) $view['actionableStatus']=$actionableStatus;
    if (function_exists('incoming_invoice_onec_status')) {
        $view['accounting']=incoming_invoice_onec_status(diadoc_incoming_invoice_source($row),(string)$row['id']);
    }
    return $view;
}

function diadoc_incoming_invoice_queue(
    array $record,string $operation,array $documents,array $package,?string $reason=null,?array $retry=null
): void {
    if (!$documents) return;
    $payload=['documents'=>$documents,'reason'=>$reason,'sourceRevision'=>$record['source_revision'],
        'comparisonRevision'=>$record['comparison_revision'],'comparisonRecords'=>$package['rates']??[],'incomingInvoiceV2'=>true];
    if ($retry!==null) {
        $previous=json_decode($retry['payload'],true,64,JSON_THROW_ON_ERROR);
        if ($operation==='revoke') $payload+=array_intersect_key($previous,['revocationTaskTarget'=>true,'revocationTasks'=>true]);
        $resetResult=$operation==='prepare' ? ',result=NULL' : '';
        $changed=wquery("UPDATE diadoc_invoice_workflow_operations SET state='queued',payload=?,available_at=UTC_TIMESTAMP(6),
            last_error=NULL,lease_token=NULL,lease_until=NULL,finished_at=NULL$resetResult
            WHERE id=? AND workflow_id=? AND operation=? AND state='failed'",
            [wjson($payload),$retry['id'],$record['id'],$operation])->rowCount();
        if ($changed!==1) throw new ApiError('invoice_workflow_changed','Операция уже изменилась.',409);
        return;
    }
    $key=hash('sha256',wjson([$record['id'],$operation]));
    wquery("INSERT INTO diadoc_invoice_workflow_operations (workflow_id,operation,idempotency_key,payload)
        VALUES (?,?,?,?)",[$record['id'],$operation,$key,wjson($payload)]);
}

function diadoc_incoming_invoice_retry_revocation(array $record,array $documents,?string $comment): array {
    $operation=wquery("SELECT id,state,payload FROM diadoc_invoice_workflow_operations
        WHERE workflow_id=? AND operation='revoke' FOR UPDATE",[$record['id']])->fetch();
    $previous=json_decode($operation['payload']??'null',true);
    if ($record['state']!=='operation_failed' || $record['last_action']!=='revoke'
        || ($operation['state']??null)!=='failed' || !is_array($previous)
        || !diadoc_invoice_workflow_package_matches($previous['documents']??[])
        || !diadoc_invoice_workflow_package_matches($documents)) {
        throw new ApiError('invoice_workflow_changed','Не удалось подтвердить прежний комплект. Проверьте документы перед повтором.',409);
    }
    $reason=$previous['reason']??null;
    if ($comment!==null && $comment!==$reason) {
        throw new ApiError('invoice_workflow_changed','Для повтора используйте сохранённую причину аннулирования.',409);
    }

    // Keep previously checked documents in the same order, including ones whose
    // request is already in Diadoc. Append a newly proved document exactly once.
    $withIdentity=[];
    foreach ([...$previous['documents'],...$documents] as $document) {
        $key=wjson([$document['box_id'],$document['message_id'],$document['entity_id']]);
        if (isset($withIdentity[$key]) && $withIdentity[$key]['content_sha256']!==$document['content_sha256']) {
            throw new ApiError('invoice_workflow_changed','Оригинал одного из документов изменился после первой попытки.',409);
        }
        $withIdentity[$key]=$document;
    }
    return [$operation,array_values($withIdentity),$reason];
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

function diadoc_incoming_invoice_transport_key(array $row): ?string {
    $keys=[];
    foreach (['box_id','message_id','entity_id'] as $name) {
        $key=integration_diadoc_id($row[$name]??null);
        if ($key===null) return null;
        $keys[]=$key;
    }
    return implode('/',$keys);
}

function diadoc_incoming_invoice_revocation_has_closings(array $payload,array $package): bool {
    $present=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$payload['documents']),true);
    foreach ($package['closings']??[] as $closing) {
        $key=diadoc_incoming_invoice_transport_key($closing['transport']??[]);
        if ($key===null || !isset($present[$key])) return false;
    }
    return true;
}

function diadoc_incoming_invoice_export_line_identity(string $text): array {
    $containerPattern='~(?<![A-Z0-9])[A-Z]{4}\h*\d{7}(?![A-Z0-9])~i';
    preg_match_all($containerPattern,$text,$found);
    $containers=array_values(array_unique(array_map('workspace_carrier_register_container',$found[0])));
    $name=(string)preg_replace($containerPattern,' ',$text);
    $name=mb_strtolower(trim((string)preg_replace('~\h+~u',' ',$name)," -\t\n\r\0\x0B"));
    return [str_replace('ё','е',$name),$containers];
}

function diadoc_incoming_invoice_export_pdf_lines(array $approved,array $closings,int $total): ?array {
    require_once __DIR__.'/WorkspaceCarrierRegisterReconciliation.php';
    if (!$approved || array_sum(array_column($approved,'incomingMinor'))!==$total) return null;
    $result=null;
    $deadline=hrtime(true)+4_000_000_000;
    foreach ($closings as $doc) {
        $printed=$doc['accountingLines']??(function_exists('diadoc_invoice_support_accounting_lines')
            ? diadoc_invoice_support_accounting_lines($doc,$deadline) : []);
        if (!$printed) continue;
        if (count($printed)!==count($approved)) return null;
        $assignment=[];
        foreach ($printed as $line) {
            [$name,$containers]=diadoc_incoming_invoice_export_line_identity($line['text']);
            if ($name==='' || count($containers)>1 || $line['grossMinor']!==$line['netMinor']+$line['vatMinor']) return null;
            $matches=[];
            foreach ($approved as $index=>$candidate) {
                if ($candidate['incomingMinor']!==$line['grossMinor'] || !is_int($candidate['recordId']??null)) continue;
                [$title,$inService]=diadoc_incoming_invoice_export_line_identity($candidate['service']);
                $container=workspace_carrier_register_container($candidate['container']??($inService[0]??''));
                if ($title===$name && (!$containers || $containers===[$container])) $matches[]=$index;
            }
            if (count($matches)!==1 || isset($assignment[$matches[0]])) return null;
            $index=$matches[0];
            $candidate=$approved[$index];
            $assignment[$index]=['text'=>$candidate['service'],'tripId'=>$candidate['recordId'],
                'grossMinor'=>$line['grossMinor'],'netMinor'=>$line['netMinor'],'vatMinor'=>$line['vatMinor'],
                'vatRate'=>$line['vatRate'],'quantity'=>(float)$line['quantity']];
        }
        ksort($assignment,SORT_NUMERIC);
        $ordered=array_values($assignment);
        if ($result!==null && $result!==$ordered) return null;
        $result=$ordered;
    }
    return $result;
}

function diadoc_incoming_invoice_export(array $row,array $snapshot,array $package,?array $registerOriginal=null): void {
    $closings=$package['closings'];
    $manifest=$package['accountingManifest']??null;
    if (!function_exists('incoming_invoice_onec_enqueue') || !$closings || $manifest===null || !empty($package['waitReason'])) return;
    $invoice=['number'=>$snapshot['number'],'date'=>$snapshot['date'],'organizationInn'=>$closings[0]['buyer']??$closings[0]['buyerInn']??null,
        'sellerInn'=>$snapshot['sellerInn'],'amountMinor'=>$snapshot['total'],'currency'=>'RUB'];
    $lines=array_map(static fn(array $line): array=>['text'=>$line['service'],
        'grossMinor'=>$line['incomingMinor'],'tripId'=>$line['recordId']],$snapshot['lines']);
    $lines=diadoc_incoming_invoice_export_pdf_lines($snapshot['lines'],$closings,$snapshot['total'])??$lines;
    $documents=array_map(static fn(array $doc): array=>array_intersect_key(
        $doc+['locator'=>$doc['original']??null,'sha256'=>$doc['original']['sha256']??$doc['identity']],
        array_fill_keys(['kind','number','date','identity','sha256','function','locator','sellerInn','buyerInn','sellerKpp','buyerKpp','totalMinor'],true)),$closings);
    $main=diadoc_incoming_invoice_attachment($row,'invoice',$snapshot['number'],$snapshot['date']);
    if ($main===null) return;
    $documents[]=$main;
    $registerRequired=!empty($package['registerRequired']);
    if ($registerRequired && $registerOriginal===null) return;
    if ($registerOriginal!==null) $documents[]=$registerOriginal;
    if (!diadoc_incoming_invoice_manifest_matches($manifest,
        diadoc_incoming_invoice_manifest_from_documents($row,$registerRequired,$documents))) return;
    incoming_invoice_onec_enqueue(diadoc_incoming_invoice_source($row),(string)$row['id'],
        ['invoice'=>$invoice,'lines'=>$lines,'package'=>$manifest],$documents);
}

function diadoc_incoming_invoice_attachment(
    array $row,string $kind,?string $number,?string $date,?int $index=null
): ?array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return null;
    try {
        $root=$index===null ? diadoc_invoice_support_root($row,$zip) : null;
        $index??=$root[0]??null;
        $info=$index===null ? false : $zip->statIndex($index);
        if (!$info || $info['size']<=0 || $info['size']>DIADOC_PRESENTATION_WORKBOOK_BYTES) return null;
        $bytes=$zip->getFromIndex($index);
        if (!is_string($bytes)) return null;
        $sha=hash('sha256',$bytes);
        return ['kind'=>$kind,'number'=>$number,'date'=>$date,'identity'=>$sha,'sha256'=>$sha,
            'locator'=>['member'=>$info['name'],'name'=>basename($info['name'])]
                +array_intersect_key($row,array_fill_keys(['box_id','message_id','archive_version'],true))];
    } finally { $zip->close(); }
}

function diadoc_incoming_invoice_decide(
    array $row,array $item,array $comparison,array $rates,array $documents,?array $record,
    string $action,?string $comment,string $revision,int $actor
): array {
    $local=diadoc_incoming_invoice_source($row)==='manual';
    $snapshot=diadoc_invoice_workflow_snapshot($item,$comparison,$rates);
    $snapshot['identity']=$comparison['identity']??null;
    $snapshot['revision']=$comparison['revision']??null;
    $comparisonRevision=diadoc_invoice_workflow_comparison_revision($row,$rates);
    $package=['invoice'=>$documents,'rates'=>diadoc_invoice_workflow_comparison_records($rates)];
    $registerOriginal=null;
    if ($action==='approve' && !$local) {
        $package['registerRequired']=!empty($item['needsRegister']);
        [$package,$transport,$registerOriginal]=diadoc_incoming_invoice_prepare_package($row,$package,$snapshot['sellerInn']);
        $package['waitingForClosingAtDecision']=$package['waitingForClosing'];
        $closings=$package['closings'];
    } else {
        $closings=diadoc_incoming_invoice_closings($row);
        $package['closings']=$closings;
        $package['registerRequired']=!empty($item['needsRegister']) || ((int)($row['register_flags']??0)&DIADOC_REGISTER_IN_PACKAGE)!==0;
        $transport=diadoc_incoming_invoice_transport_items($closings);
        if ($action==='approve' && $local) {
            [$register]=diadoc_invoice_catalog_register($row,$snapshot['sellerInn']);
            if ($register!==null) {
                $package['registerRequired']=true;
                $registerOriginal=diadoc_incoming_invoice_attachment($register,'register',null,null,(int)$register['archive_member']);
            }
            $package['accountingManifest']=diadoc_incoming_invoice_accounting_manifest($row,$package,$registerOriginal);
        }
    }
    $ready=$action==='approve' && ($local ? (bool)$closings : $package['waitReason']===null);
    $prepareRetry=null;
    if ($record && (($record['state']==='operation_failed' && $action==='approve') || $action==='revoke')) {
        $prior=wquery('SELECT * FROM diadoc_invoice_workflow_operations WHERE workflow_id=? AND state<>\'cancelled\'
            ORDER BY id DESC LIMIT 1 FOR UPDATE',[$record['id']])->fetch() ?: null;
        if ($action==='approve') {
            if (!$ready || !diadoc_incoming_invoice_initial_preparation_failed($record,$prior)) {
                throw new ApiError('invoice_workflow_changed','Прежнюю попытку можно возобновить только с проверенным полным комплектом.',409);
            }
            $prepareRetry=$prior;
        }
        diadoc_incoming_invoice_archive_decision($record,$prior,$action);
    }
    $state=$action==='revoke' ? ($local ? 'revoked' : 'revoke_pending')
        : ($ready ? ($local ? 'approved' : 'prepare_pending') : 'waiting_support');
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
    $retry=null;
    $revocationDocuments=[];
    if ($action==='revoke' && !$local) {
        $revocationDocuments=[$documents[0],...$transport];
        if ($record!==null && $record['last_action']==='revoke') {
            [$retry,$revocationDocuments,$comment]=diadoc_incoming_invoice_retry_revocation($record,$revocationDocuments,$comment);
        }
    }
    $nextCheck=!$local && ($action==='revoke' || !$ready);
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
        if (!$local) diadoc_incoming_invoice_queue($fresh,'prepare',$transport,$package,retry:$prepareRetry);
        diadoc_incoming_invoice_post_snapshot($row,$fresh,$snapshot,$package);
        diadoc_incoming_invoice_export($row,$snapshot,$package,$registerOriginal);
        if (!$local) wquery('UPDATE diadoc_invoice_workflow SET next_package_check=UTC_TIMESTAMP(6) WHERE id=?',[$fresh['id']]);
    }
    if ($action==='revoke') {
        if ($local) diadoc_incoming_invoice_undo_posting($row,$actor);
        if (!$local) diadoc_incoming_invoice_queue($fresh,'revoke',$revocationDocuments,$package,$comment,$retry);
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

function diadoc_incoming_invoice_refresh_packages(): int {
    if (!diadoc_incoming_invoice_updated_rules()) return 0;
    $ids=wquery("SELECT id FROM diadoc_invoice_workflow WHERE next_package_check<=UTC_TIMESTAMP(6)
        ORDER BY next_package_check,id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
    $updated=0;
    foreach ($ids as $id) {
        try {
            $updated+=(int)workspace_transaction(static fn(): bool=>diadoc_incoming_invoice_refresh_package((int)$id));
        } catch (Throwable $error) {
            wquery('UPDATE diadoc_invoice_workflow SET next_package_check=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6)),updated_at=updated_at WHERE id=?',[$id]);
            diadoc_invoice_trip_log_failure($error);
        }
    }
    return $updated;
}

function diadoc_incoming_invoice_refresh_package(int $id): bool {
    $record=wquery('SELECT * FROM diadoc_invoice_workflow WHERE id=?',[$id])->fetch();
    $state=$record['state']??null;
    if ($state===null) return false;
    $row=wquery(diadoc_invoice_catalog_query(point:true,approval:true).' AND d.id=? FOR UPDATE',[$record['document_id']])->fetch();
    $fresh=wquery('SELECT * FROM diadoc_invoice_workflow WHERE id=? FOR UPDATE',[$id])->fetch();
    if (!$fresh || $fresh['updated_at']!==$record['updated_at']) return false;
    $package=json_decode($record['decision_package']??'null',true);
    $supported=['waiting_support','prepare_pending','approved','accepted','revoke_pending','revoked'];
    if (!$row && is_array($package) && in_array($state,['waiting_support','prepare_pending','approved','accepted'],true)
        && diadoc_incoming_invoice_original_pending($record)) {
        $package['waitReason']='Ожидается доступ к оригиналу счёта или его реестра.';
        wquery('UPDATE diadoc_invoice_workflow SET decision_package=?,next_package_check=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6)),
            updated_at=updated_at WHERE id=?',[wjson($package),$id]);
        return false;
    }
    if (!$row || $row['approved_at']!==$record['approval_at'] || $row['approved_revision']!==$record['source_revision']
        || !is_array($package) || !in_array($state,$supported,true)) {
        wquery('UPDATE diadoc_invoice_workflow SET next_package_check=NULL WHERE id=?',[$id]);
        return false;
    }
    wquery('UPDATE diadoc_invoice_workflow SET next_package_check=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6)),updated_at=updated_at WHERE id=?',[$id]);
    $registerOriginal=null;
    $previousPackage=$package;
    $revoke=in_array($state,['revoke_pending','revoked'],true);
    if (!$revoke) {
        [$package,$items,$registerOriginal,$invoiceStatus]=diadoc_incoming_invoice_prepare_package($row,$package,$row['approved_inn']);
    }
    if ($state==='waiting_support') {
        $revision=['comparisonRecords'=>$package['rates'],'comparisonRevision'=>$record['comparison_revision']];
        if ($invoiceStatus==='changed' || !diadoc_invoice_workflow_comparison_current($row,$revision)) {
            return diadoc_incoming_invoice_require_recheck($id);
        }
        if ($package['waitReason']!==null) return diadoc_incoming_invoice_store_package($id,$package,$previousPackage);
        if (!diadoc_invoice_approval_current($row,$row['approved_bucket'],$row['approved_inn'])
            || diadoc_invoice_approval_hidden($row) || diadoc_rate_receipts([(int)$row['id']])) {
            return diadoc_incoming_invoice_require_recheck($id);
        }
        $snapshot=json_decode($record['comparison'],true,64,JSON_THROW_ON_ERROR);
        $closingWait=$previousPackage['waitingForClosingAtDecision']
            ?? (!empty($previousPackage['waitingForClosing']) && empty($previousPackage['closings']));
        $evidence=diadoc_incoming_invoice_automatic_receipt_evidence($row,$record,$package,$closingWait);
        try {
            diadoc_incoming_invoice_as_actor((int)$record['decided_by'],static function() use ($row,$record,$snapshot,$package,$evidence): void {
                diadoc_incoming_invoice_post_snapshot($row,$record,$snapshot,$package,$evidence);
            });
        } catch (ApiError $error) {
            // These guards fail before the first trip or receipt write.
            if (!in_array($error->publicCode,['invoice_actor_unavailable','invoice_rate_approval',
                'invoice_rate_changed','invoice_rate_duplicate'],true)) throw $error;
            return diadoc_incoming_invoice_require_recheck($id);
        }
        wquery("UPDATE diadoc_invoice_workflow SET state='prepare_pending',decision_package=?,ready_at=UTC_TIMESTAMP(6) WHERE id=?",
            [wjson($package),$id]);
        diadoc_incoming_invoice_queue($record,'prepare',$items,$package);
        diadoc_incoming_invoice_export($row,$snapshot,$package,$registerOriginal);
        return true;
    }

    $mode=$revoke ? 'revoke' : 'prepare';
    $operation=wquery('SELECT * FROM diadoc_invoice_workflow_operations WHERE workflow_id=? AND operation=? FOR UPDATE',
        [$id,$mode])->fetch();
    if (!$operation || in_array($operation['state'],['processing','failed','cancelled'],true)) return false;
    $payload=json_decode($operation['payload'],true,64,JSON_THROW_ON_ERROR);
    if (!$revoke) {
        if ($package['waitReason']!==null) return diadoc_incoming_invoice_store_package($id,$package,$previousPackage);
        $present=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$payload['documents']),true);
        $additional=array_values(array_filter($items,static fn(array $document): bool=>
            !isset($present[diadoc_incoming_invoice_transport_key($document)])));
        $changed=diadoc_incoming_invoice_store_package($id,$package,$previousPackage);
        if ($additional) {
            $payload['documents']=array_merge($payload['documents'],$additional);
            wquery("UPDATE diadoc_invoice_workflow_operations SET state='queued',payload=?,available_at=UTC_TIMESTAMP(6),finished_at=NULL
                WHERE id=?",[wjson($payload),$operation['id']]);
            wquery("UPDATE diadoc_invoice_workflow SET state='prepare_pending' WHERE id=?",[$id]);
        }
        if ($changed || $additional) {
            $snapshot=json_decode($record['comparison'],true,64,JSON_THROW_ON_ERROR);
            diadoc_incoming_invoice_export($row,$snapshot,$package,$registerOriginal);
        }
        return $changed || (bool)$additional;
    }
    $closing=diadoc_incoming_invoice_closings($row);
    $known=array_column($package['closings'],null,'identity');
    $current=array_column($closing,null,'identity');
    $new=array_diff_key($current,$known);
    $remaining=$new;
    if ($revoke) {
        $present=array_fill_keys(array_map('diadoc_incoming_invoice_transport_key',$payload['documents']),true);
        $remaining=array_filter(array_replace($known,$current),static fn(array $candidate): bool=>
            !isset($present[diadoc_incoming_invoice_transport_key($candidate['transport']??[])]));
    }
    $transport=diadoc_incoming_invoice_transport_items(array_values($remaining));
    if (!$transport && (!$revoke || !$new)) return false;
    $payload['documents']=array_merge($payload['documents'],$transport);
    $package['closings']=array_values($known+$new);
    wquery("UPDATE diadoc_invoice_workflow_operations SET state='queued',payload=?,available_at=UTC_TIMESTAMP(6),finished_at=NULL
        WHERE id=?",[wjson($payload),$operation['id']]);
    // A prior completed cancellation stays final while the newly arrived document receives its own proposal.
    $next=$revoke ? $state : 'prepare_pending';
    wquery('UPDATE diadoc_invoice_workflow SET state=?,decision_package=? WHERE id=?',[$next,wjson($package),$id]);
    return true;
}

function diadoc_incoming_invoice_require_recheck(int $id): bool {
    wquery("UPDATE diadoc_invoice_workflow SET state='recheck_required',next_package_check=NULL WHERE id=?",[$id]);
    return true;
}

function diadoc_incoming_invoice_store_package(int $id,array $package,array $previous): bool {
    if ($package==$previous) return false;
    wquery('UPDATE diadoc_invoice_workflow SET decision_package=? WHERE id=?',[wjson($package),$id]);
    return true;
}

function diadoc_incoming_invoice_undo_posting(array $row,int $actor): void {
    $id=(int)$row['id'];
    $receipt=diadoc_rate_receipts([$id])[$id]??null;
    if ($receipt===null || !empty($receipt['reversed_at'])) return;
    $snapshot=json_decode($receipt['snapshot'],true,64,JSON_THROW_ON_ERROR);
    $table=workspace_table('vyvoz');
    $terminal=($snapshot['bucket']??$row['approved_bucket'])==='terminals';
    $claims=wquery('SELECT record_id,service_key,amount_minor FROM diadoc_invoice_rate_claims
        WHERE document_id=? ORDER BY record_id,service_key FOR UPDATE',[$id])->fetchAll();
    if (!$claims) throw new ApiError('invoice_rate_undo','Для отмены разноски требуется проверить её историю.',409);
    $grouped=[];
    foreach ($claims as $claim) $grouped[(int)$claim['record_id']][$claim['service_key']]=(int)$claim['amount_minor'];
    $user=workspace_user($actor);
    foreach ($grouped as $recordId=>$services) {
        $record=wquery('SELECT * FROM records WHERE table_id=? AND id=? AND archived=FALSE FOR UPDATE',[$table['id'],$recordId])->fetch();
        if (!$record) throw new ApiError('invoice_rate_undo','Рейс из разноски недоступен. Проверьте связанные рейсы.',409);
        [$active]=diadoc_rate_trip_cost_facts([$recordId],$terminal);
        $all=$active[$recordId]??[];
        $values=json_decode($record['values_json'],true,64,JSON_THROW_ON_ERROR);
        $number=(int)$record['row_num'];
        $kinds=$terminal ? ['terminal'] : array_keys($services);
        foreach ($kinds as $kind) {
            $fields=WORKSPACE_TRIP_INVOICE_GROUPS[$kind]['provider'];
            [$expectedNumber,$expectedAmount]=$terminal ? diadoc_rate_terminal_written($all)
                : [$snapshot['number'],$services[$kind]];
            if (trim((string)($values[$fields['number']]??''))!==$expectedNumber
                || workspace_trip_amount_minor($values[$fields['amount']]??null)!==$expectedAmount) {
                throw new ApiError('invoice_rate_undo','Реквизиты разноски изменились. Проверьте этот рейс.',409);
            }
            [$remainingNumber,$remainingAmount]=$terminal ? diadoc_rate_terminal_written(array_diff_key($all,$services)) : ['',0];
            $operation=bin2hex(random_bytes(12));
            $request='diadoc-undo-'.substr(hash('sha256',wjson([$id,$recordId,$kind])),0,24);
            foreach (['number'=>$remainingNumber,'amount'=>$remainingNumber==='' ? '' : workspace_trip_amount_label($remainingAmount)] as $key=>$value) {
                $field=$fields[$key];
                vitrine_update_catalog_value($table,$record,$values,$field,$value,(string)($values[$field]??''),$user,
                    $value==='' ? 'clear' : 'edit',$request,$operation,false,publish:false);
            }
            workspace_event('row.changed',['tableSlug'=>'vyvoz','row'=>$number,'action'=>'revertInvoicePosting','requestId'=>$request]);
        }
        wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$recordId]);
    }
    wquery('DELETE FROM diadoc_invoice_rate_claims WHERE document_id=?',[$id]);
    wquery('UPDATE diadoc_invoice_rate_postings SET reversed_at=UTC_TIMESTAMP(6) WHERE document_id=?',[$id]);
    workspace_audit(['tableId'=>$table['id'],'label'=>'Отменена разноска входящего счёта','category'=>'diadoc-rate-posting',
        'action'=>'clear','before'=>['document'=>$id,'claims'=>$claims]]);
}

function diadoc_incoming_invoice_as_actor(int $actor,callable $action): mixed {
    $user=workspace_user($actor);
    if ($user===null || !$user['active'] || $user['access_paused']) {
        throw new ApiError('invoice_actor_unavailable','У сотрудника, принявшего решение, сейчас закрыт доступ. Нужна проверка администратора.',409);
    }
    $previous=$_SESSION??[];
    $_SESSION=['user_id'=>$actor,'auth_version'=>(int)$user['auth_version']];
    try {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        return workspace_with_access_snapshot($action);
    } finally {
        $_SESSION=$previous;
        if (isset($previous['user_id'])) workspace_current_role_codes(true);
    }
}

function diadoc_incoming_invoice_automatic_receipt_evidence(array $row,array $workflow,array $package,bool $closingWait): array {
    return ['version'=>1,'method'=>'automatic','trigger'=>$closingWait ? 'late_closing' : 'package_completed',
        'serviceActor'=>'diadoc-incoming-invoice-refresh','source'=>'diadoc','documentId'=>(int)$row['id'],
        'workflowId'=>(int)$workflow['id'],'bucket'=>$row['approved_bucket'],'invoiceArchiveVersion'=>$row['archive_version'],
        'approvalAt'=>$row['approved_at'],'approvalRevision'=>$row['approved_revision'],
        'comparisonRevision'=>$workflow['comparison_revision'],'closings'=>array_map(static fn(array $document): array=>
            ['kind'=>$document['kind'],'identity'=>$document['identity']],$package['closings'])];
}

function diadoc_incoming_invoice_locked_trips_current(array $expected,array $lockedTrips): bool {
    foreach ($expected as $trip) {
        $locked=$lockedTrips[$trip['id']]??null;
        if ($locked===null || !hash_equals($trip['token'],workspace_table_row_token($locked))) return false;
    }
    return true;
}

function diadoc_incoming_invoice_posting_periods(array $snapshot): array {
    $periods=diadoc_rate_invoice_periods($snapshot['lines']);
    if (!$periods || !$periods['current']) {
        throw new ApiError('invoice_rate_approval','Отделите подтверждённые строки старого периода. Нет услуг для разноски по новым рейсам.',409);
    }
    if ($periods['historical']) {
        $totals=diadoc_rate_invoice_period_totals($periods);
        if (($snapshot['periodTotals']['currentMinor']??null)!==$totals['currentMinor']
            || ($snapshot['periodTotals']['historicalMinor']??null)!==$totals['historicalMinor']
            || array_sum($totals)!==($snapshot['total']??null)) {
            throw new ApiError('invoice_rate_approval','Суммы старого и нового периода не совпадают со снимком согласования.',409);
        }
    }
    return $periods;
}

function diadoc_incoming_invoice_post_snapshot(array $row,array $workflow,array $snapshot,array $package,?array $evidence=null): void {
    $id=(int)$row['id'];
    $table=workspace_table('vyvoz');
    $terminal=$row['approved_bucket']==='terminals';
    if (diadoc_rate_receipts([$id])) {
        if ($evidence!==null) throw new ApiError('invoice_rate_duplicate','В учёте уже есть разноска по этому счёту.',409);
        return;
    }
    $canDecide=diadoc_invoice_workflow_worker_allowed($row['approved_bucket']) || diadoc_invoice_workflow_all_approval_allowed();
    if (!$canDecide || ($snapshot['hasDifference'] && !diadoc_rate_override_allowed($row['approved_bucket'])
        && !diadoc_invoice_workflow_all_approval_allowed())) {
        throw new ApiError('invoice_rate_approval','Право сотрудника согласовать этот счёт больше не действует.',403);
    }
    if ($workflow['last_action']!=='approve' || (int)$workflow['decided_by']!==(int)workspace_current_user()['id']
        || $workflow['approval_at']!==$row['approved_at'] || $workflow['source_revision']!==$row['approved_revision']) {
        throw new ApiError('invoice_rate_approval','Снимок разноски не связан с действующим решением по счёту.',409);
    }
    if (!is_string($snapshot['identity']??null) || !is_string($snapshot['revision']??null)
        || wquery('SELECT document_id FROM diadoc_invoice_rate_postings WHERE identity_hash=?',[$snapshot['identity']])->fetchColumn()) {
        throw new ApiError('invoice_rate_duplicate','В учёте уже есть разноска по этому счёту.',409);
    }
    $periods=diadoc_incoming_invoice_posting_periods($snapshot);
    if ($periods['historical'] && $evidence!==null) $evidence['periodTotals']=$snapshot['periodTotals'];
    $lines=$periods['current'];
    $ids=array_values(array_unique(array_filter(array_column($lines,'recordId'))));
    sort($ids,SORT_NUMERIC);
    $lockIds=array_values(array_unique(array_column($package['rates'],'id')));
    if (!$ids || array_diff($ids,$lockIds)) {
        throw new ApiError('invoice_rate_approval','Проверьте связку счёта с рейсами.',409);
    }
    sort($lockIds,SORT_NUMERIC);
    $slots=implode(',',array_fill(0,count($lockIds),'?'));
    $records=array_column(wquery("SELECT * FROM records WHERE table_id=? AND archived=FALSE AND id IN ($slots) ORDER BY id FOR UPDATE",
        [$table['id'],...$lockIds])->fetchAll(),null,'id');
    // At REPEATABLE READ the comparison's normal reads may still see a snapshot
    // from before a concurrent edit. Always check the rows actually locked above.
    $expected=['comparisonRecords'=>$package['rates'],'comparisonRevision'=>$workflow['comparison_revision']];
    if (!diadoc_incoming_invoice_locked_trips_current($package['rates'],$records)
        || !diadoc_invoice_workflow_comparison_current($row,$expected)) {
        throw new ApiError('invoice_rate_changed','Суммы или рейсы изменились. Проверьте согласованный комплект.',409);
    }
    $groups=[];
    foreach ($lines as $line) {
        $key=$line['key'];
        if (!isset($records[$line['recordId']]) || $line['issue']!==null || !is_int($line['incomingMinor']) || $line['incomingMinor']<0
            || ($terminal ? !in_array($key,['BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true) : !in_array($key,['transport','idle'],true))) {
            throw new ApiError('invoice_rate_approval','В согласованной сверке есть строки без подтверждённых сумм или рейсов.',409);
        }
        $groups[$line['recordId']][$key]=($groups[$line['recordId']][$key]??0)+$line['incomingMinor'];
    }
    $actor=workspace_current_user();
    [$existing,$legacy]=diadoc_rate_trip_cost_facts($ids,$terminal);
    $valuesByTrip=[];
    foreach ($groups as $recordId=>$claims) {
        $values=$valuesByTrip[$recordId]=json_decode($records[$recordId]['values_json'],true,64,JSON_THROW_ON_ERROR);
        $savedClaims=$existing[$recordId]??[];
        $legacyClaims=$legacy[$recordId]??[];
        if (array_intersect_key($claims,$savedClaims+$legacyClaims) || isset($legacyClaims['*'])) {
            throw new ApiError('invoice_rate_changed','Расход уже учтён в рейсе. Проверьте данные.',409);
        }
        foreach ($terminal ? ['terminal'] : array_keys($claims) as $group) {
            $fields=WORKSPACE_TRIP_INVOICE_GROUPS[$group]['provider'];
            if (diadoc_rate_provider_pair_occupied(trim((string)($values[$fields['number']]??'')),
                trim((string)($values[$fields['amount']]??'')),$savedClaims,$terminal)) {
                throw new ApiError('invoice_rate_changed','Расход уже учтён в рейсе. Проверьте данные.',409);
            }
        }
    }
    foreach ($groups as $recordId=>$claims) {
        $record=$records[$recordId];
        $values=$valuesByTrip[$recordId];
        $operation=bin2hex(random_bytes(12));
        $number=(int)$record['row_num'];
        $request='diadoc-'.substr(hash('sha256',wjson([$id,$recordId])),0,24);
        if ($terminal) {
            $merged=$existing[$recordId]??[];
            foreach ($claims as $key=>$amount) $merged[$key]=['number'=>$snapshot['number'],'amount'=>$amount];
            [$invoice,$minor]=diadoc_rate_terminal_written($merged);
            diadoc_incoming_invoice_set_rate_pair($table,$record,$values,$actor,'terminal',$invoice,$minor,$request,$operation);
        } else foreach ($claims as $group=>$amount) {
            diadoc_incoming_invoice_set_rate_pair($table,$record,$values,$actor,$group,$snapshot['number'],$amount,$request,$operation);
        }
        foreach ($claims as $key=>$amount) wquery('INSERT INTO diadoc_invoice_rate_claims VALUES (?,?,?,?)',[$recordId,$key,$id,$amount]);
        wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$recordId]);
        workspace_event('row.changed',['tableSlug'=>'vyvoz','row'=>$number,'action'=>'saveTripInvoices','requestId'=>$request]);
    }
    $snapshot+=['bucket'=>$row['approved_bucket'],'actor'=>$actor['name'],'messages'=>[]];
    if ($evidence!==null) $snapshot['postingEvidence']=$evidence;
    wquery('INSERT INTO diadoc_invoice_rate_postings (document_id,identity_hash,revision,actor_id,snapshot) VALUES (?,?,?,?,?)',
        [$id,$snapshot['identity'],$snapshot['revision'],$actor['id'],wjson($snapshot)]);
    workspace_audit(['tableId'=>$table['id'],'label'=>'Входящий счёт разнесён','category'=>'diadoc-rate-posting',
        'after'=>['document'=>$id,'number'=>$snapshot['number'],'lines'=>$snapshot['lines']]
            +array_intersect_key($snapshot,['periodTotals'=>true])
            +($evidence===null ? [] : ['serviceActor'=>$evidence['serviceActor']])]);
    if ($snapshot['hasDifference']) diadoc_rate_queue_max($id,$snapshot,$actor['name']);
}

function diadoc_incoming_invoice_set_rate_pair(
    array $table,array $record,array &$stored,array $actor,string $group,string $number,int $amount,string $request,string $operation
): void {
    // This write is reached only from an approved snapshot with its exact
    // locked trip IDs and current trip revisions. It only changes the two
    // provider fields derived from each claimed invoice service.
    $fields=WORKSPACE_TRIP_INVOICE_GROUPS[$group]['provider'];
    foreach (['number'=>$number,'amount'=>workspace_trip_amount_label($amount)] as $key=>$value) {
        $field=$fields[$key];
        vitrine_update_catalog_value($table,$record,$stored,$field,$value,(string)($stored[$field]??''),$actor,
            'edit',$request,$operation,false,publish:false);
    }
}

function diadoc_incoming_invoice_visible_trips(array $lines,array $table): array {
    if (!terminal_invoice_visible($table,'H')) return [];
    $expected=[];
    foreach ($lines as $line) {
        if (!empty($line['recordId']) && !empty($line['trip']) && empty($line['old'])) {
            $expected[(int)$line['recordId']]=(int)$line['trip'];
        }
    }
    $ids=array_keys($expected);
    $visible=[];
    foreach (array_chunk($ids,100) as $chunk) {
        $slots=implode(',',array_fill(0,count($chunk),'?'));
        $current=wquery("SELECT id,row_num FROM records WHERE table_id=? AND archived=FALSE AND id IN ($slots)",
            [$table['id'],...$chunk])->fetchAll();
        $numbers=array_column($current,'row_num');
        if (!$numbers) continue;
        $allowed=array_fill_keys(array_column(vitrine_data($numbers,false,['H'=>true],$table,false)['rows'],'rowIndex'),true);
        foreach ($current as $trip) if (isset($allowed[$trip['row_num']])) $visible[(int)$trip['id']]=(int)$trip['row_num'];
    }
    return $visible;
}

function diadoc_incoming_invoice_visible_payments(array $row,array $receipt,array $table): array {
    if (!function_exists('incoming_invoice_onec_trip_payments_visible')) return [];
    $snapshot=json_decode($receipt['snapshot'],true,64,JSON_THROW_ON_ERROR);
    $visible=diadoc_incoming_invoice_visible_trips($snapshot['lines']??[],$table);
    if (!$visible) return [];
    $payment=incoming_invoice_onec_trip_payments_visible(diadoc_incoming_invoice_source($row),(string)$row['id'],array_keys($visible));
    return array_map(static function(array $entry) use ($visible): array {
        $number=$visible[$entry['tripId']];
        unset($entry['tripId']);
        return ['tripNumber'=>$number]+$entry;
    },$payment);
}

function diadoc_incoming_invoice_finish_revocation(array $operation,array $results): void {
    workspace_transaction(static function() use ($operation,$results): void {
        $locked=wquery("SELECT o.lease_token,o.state AS operation_state,w.state AS workflow_state,w.decided_by,w.bucket,
            w.document_id,w.approval_at FROM diadoc_invoice_workflow_operations o
            JOIN diadoc_invoice_workflow w ON w.id=o.workflow_id
            WHERE o.id=? AND o.workflow_id=? AND o.operation='revoke' AND o.lease_until>UTC_TIMESTAMP(6) FOR UPDATE",
            [$operation['id'],$operation['workflow_id']])->fetch();
        if (!$locked || $locked['lease_token']!==$operation['lease_token'] || $locked['operation_state']!=='processing'
            || $locked['workflow_state']!==$operation['workflow_state'] || $locked['approval_at']!==$operation['approval_at']
            || (int)$locked['document_id']!==(int)$operation['document_id']) return;
        $record=$locked;
        $row=['id'=>$operation['document_id'],'approved_bucket'=>$record['bucket']];
        diadoc_incoming_invoice_as_actor((int)$record['decided_by'],static function() use ($row,$record): void {
            diadoc_incoming_invoice_undo_posting($row,(int)$record['decided_by']);
        });
        diadoc_invoice_workflow_sync_finish($operation,'confirmed','revoked',$results,0);
    });
}
