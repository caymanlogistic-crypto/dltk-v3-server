<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoices.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';
require_once __DIR__.'/WorkspaceDiadocConfirmedCarrier.php';
require_once __DIR__.'/WorkspaceDiadocInvoicePresentation.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceSupport.php';
require_once __DIR__.'/WorkspaceCarrierRegisters.php';
require_once __DIR__.'/WorkspaceTerminalReceived.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceTripReadings.php';
require_once __DIR__.'/WorkspaceDiadocServiceReviews.php';
require_once __DIR__.'/WorkspaceDiadocRatePosting.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceApproval.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceWorkflow.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceMonitor.php';
require_once __DIR__.'/WorkspaceDiadocHubTripCheck.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceDocumentStatuses.php';
require_once __DIR__.'/WorkspaceDiadocInvoicePayments.php';

function diadoc_invoice_summary_manage_allowed(string $bucket): bool {
    return $bucket!=='unclassified' && (diadoc_rate_full_archive_allowed() || diadoc_rate_override_allowed($bucket));
}

function diadoc_invoice_summary_workflow_blocks_archive(?array $workflow,bool $revoked): bool {
    return diadoc_invoice_workflow_locks_transfer($workflow) && (!$revoked || ($workflow['state']??null)!=='revoked');
}

function diadoc_invoice_summary_can_hide(array $item,array $reading,bool $revoked=false): bool {
    if (!$item['archive']) return false;
    if ($revoked) return true;
    if (($reading['serviceReview']??null)==='revoked') return false;
    $results=[...($reading['pairResults']??[]),...array_values($reading['undatedResults']??[]),
        ...array_column($reading['services']??[],'tripResult'),...array_column($reading['carrierRates']??[],'tripResult')];
    return $results!==[] && !array_filter($results,static fn(array $result): bool=>
        in_array($result['state']??null,['found','ambiguous','carrier_mismatch','carrier_unverified'],true));
}

function diadoc_invoice_summary_set_visibility(string $bucket,array $body,bool $workingInbox=false): void {
    if (!diadoc_invoice_summary_manage_allowed($bucket)) {
        throw new ApiError('forbidden','Скрывать и возвращать счета может старший сотрудник.',403);
    }
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $hidden=$body['hidden']??null;
    $version=$body['archiveVersion']??null;
    if (!$id || !is_bool($hidden) || !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D',$version)) {
        throw new ApiError('invalid_decision','Откройте счёт заново.',400);
    }
    workspace_transaction(static function() use ($bucket,$id,$hidden,$version,$workingInbox): void {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        diadoc_rate_require_tab($bucket);
        if (!diadoc_invoice_summary_manage_allowed($bucket)) {
            throw new ApiError('forbidden','Скрывать и возвращать счета может старший сотрудник.',403);
        }
        $directories=diadoc_invoice_catalog_directories();
        [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,true,manualAssignment:true,workingInbox:$workingInbox);
        if ($row['archive_version']!==$version) {
            throw new ApiError('archive_changed','Архив обновился. Откройте счёт заново.',409);
        }
        $key=DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX.$id;
        $current=wquery('SELECT value FROM workspace_meta WHERE `key`=? FOR UPDATE',[$key])->fetchColumn();
        if (($current===wjson($version))===$hidden) return;
        if ($hidden) {
            $revoked=!empty($row['revoked']);
            if (diadoc_invoice_summary_workflow_blocks_archive(diadoc_invoice_workflow_record($row,true),$revoked)) {
                throw new ApiError('invoice_workflow_in_progress','Счёт уже обрабатывается в Диадоке.',409);
            }
            [$item,$reading]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,false);
            if (!diadoc_invoice_summary_can_hide($item,$reading,$revoked) || diadoc_rate_receipts([$id])) {
                throw new ApiError('invoice_summary_changed','Счёт требует сверки в рабочей сводке.',409);
            }
            wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                [$key,wjson($version)]);
        } else {
            wquery('DELETE FROM workspace_meta WHERE `key`=?',[$key]);
        }
        workspace_audit(['label'=>$hidden ? 'Счёт Диадока скрыт из сводки' : 'Счёт Диадока возвращён в сводку',
            'category'=>'diadoc-invoice-summary','before'=>['document'=>$id,'hidden'=>!$hidden],
            'after'=>['document'=>$id,'hidden'=>$hidden]]);
    },true);
}

function diadoc_invoice_catalog_query(bool $point=false,bool $approval=false,bool $archivedRead=false,
    bool $visibility=false,bool $idsOnly=false,bool $manualAssignment=false): string {
    $partner=carrier_inbox_partner_expr();
    // Active pages can start from recognition or approvals. The archive can also
    // include marked rows without current recognition and benefits from the date index.
    $index=$point || ($idsOnly && ($approval || !$archivedRead)) ? '' : ' FORCE INDEX (diadoc_document_type_date)';
    // Historical dating is read-only evidence and does not change approvals.
    $approvedParserVersion='IF(trips.parser_version BETWEEN '.DIADOC_INVOICE_TRIP_SUPPORTED_VERSION.' AND '
        .max(DIADOC_INVOICE_TRIP_READING_VERSION,DIADOC_INVOICE_XML_TRIP_READING_VERSION,
            DIADOC_HISTORICAL_UPD_READING_VERSION,DIADOC_SIGNED_CARRIER_TRIP_READING_VERSION).','
        .DIADOC_INVOICE_TRIP_SUPPORTED_VERSION.',trips.parser_version)';
    $approvedIndexVersion='IF(r.recognition_version BETWEEN 8 AND 10,8,r.recognition_version)';
    $approvalColumns=$approval ? ",a.bucket AS approved_bucket,a.seller_inn AS approved_inn,
        a.source_revision AS approved_revision,a.approved_at,a.notify_recipient,recall.value AS recall_generation,
        COALESCE(services.evidence->>'$.status'='revoked',0) AS review_revoked,
        SHA2(JSON_ARRAY(m.archive_version,$approvedIndexVersion,r.seller_inn,r.invoice_title,r.register_flags,
            trips.source_key,$approvedParserVersion,JSON_REMOVE(trips.reading,'$.historicalUpd'),services.input_hash),256) AS recognition_revision" : '';
    $approvalJoins=$approval ? 'LEFT JOIN diadoc_invoice_approvals a ON a.document_id=d.id' : '';
    if ($approval && !$idsOnly) $approvalJoins.="
        LEFT JOIN workspace_meta recall ON recall.`key`=CONCAT('".DIADOC_INVOICE_RECALL_PREFIX."',d.id)
        LEFT JOIN diadoc_invoice_trip_readings trips ON trips.invoice_id=d.id AND trips.invoice_archive_version=m.archive_version
        LEFT JOIN diadoc_invoice_service_reviews services ON services.invoice_id=d.id AND services.invoice_archive_version=m.archive_version";
    $indexed='r.archive_version=m.archive_version AND r.recognition_version BETWEEN '
        .DIADOC_ORIGINAL_INVOICE_SUPPORTED_VERSION.' AND '.DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION;
    $current=$indexed.' AND r.is_invoice=1';
    $recognition=$archivedRead ? 'LEFT JOIN diadoc_invoice_recognition r ON r.document_id=d.id'
        : 'JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND '.$current;
    $currentColumn=$archivedRead ? "COALESCE(($current),0)" : '1';
    $archiveJoin=$archivedRead || $visibility ? "LEFT JOIN workspace_meta archive_mark
        ON archive_mark.`key`=CONCAT('".DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX."',d.id)" : '';
    $archiveColumn=$archiveJoin!=='' ? ',archive_mark.value AS archive_mark' : '';
    $manualJoin=$manualAssignment && !$idsOnly ? "LEFT JOIN workspace_meta manual_carrier
        ON manual_carrier.`key`=CONCAT('".DIADOC_INVOICE_MANUAL_CARRIER_PREFIX."',d.id)" : '';
    $manualColumn=$manualJoin!=='' ? ',manual_carrier.value AS manual_carrier' : '';
    if ($archivedRead) $archiveColumn.=",COALESCE(($indexed AND r.retry_at IS NULL),0) AS recognition_finished";
    $archived=$archivedRead ? " AND (($current) OR archive_mark.`key` IS NOT NULL)" : '';
    $columns=$idsOnly ? 'd.id' : "d.id,d.box_id,d.message_id,d.entity_id,d.document_date,d.document_number,
        NULLIF(d.payload->>'$.DocumentDate','null') AS provider_document_date,
        d.payload->>'$.DeliveryTimestampTicks' AS delivery_ticks,
        COALESCE(NULLIF(r.invoice_title,''),NULLIF(d.payload->>'$.Title','null'),'') AS title,
        NULLIF(d.payload->>'$.Title','null') AS provider_title,
        NULLIF(d.payload->>'$.CounteragentName','null') AS sender_name,
        $partner AS partner,m.archive_version,m.pending AS archive_pending,r.seller_inn,r.seller_conflict,r.invoice_title,d.document_type,
        (COALESCE(d.payload->>'$.RevocationStatus','')='RevocationAccepted') AS revoked,
        d.payload->'$.Metadata' AS document_metadata,d.payload->'$.ProformaInvoiceMetadata' AS proforma_metadata,
        d.payload->'$.InitialDocumentIds' AS initial_documents,d.payload->'$.SubordinateDocumentIds' AS subordinate_documents,\n        d.payload->'$.LinkedDocumentIds' AS linked_documents,
        r.register_flags,$currentColumn AS current_recognition$archiveColumn$approvalColumns$manualColumn";
    $select=$idsOnly ? 'SELECT DISTINCT' : 'SELECT';
    return "$select $columns
        FROM diadoc_documents d$index
        JOIN diadoc_messages m USING (box_id,message_id)
        $recognition
        $approvalJoins
        $archiveJoin
        $manualJoin
        WHERE ".diadoc_original_invoice_candidate_condition().$archived;
}

function diadoc_invoice_catalog_directories(?array $table=null): array {
    $carriers=carrier_inbox_directory();
    [$terminals,$terminalBoxes]=carrier_inbox_connection_terminal_parties($table??workspace_table('vyvoz'));
    $history=[];
    foreach (wquery("SELECT `key`,value FROM workspace_meta WHERE `key` LIKE 'terminal!_history!_%' ESCAPE '!'") as $item) {
        $history[substr($item['key'],strlen('terminal_history_'))]=json_decode($item['value'],true,64,JSON_THROW_ON_ERROR);
    }
    return [$carriers,$terminals,$terminalBoxes,$history];
}

function diadoc_invoice_terminal_snapshot(array $directories,array $row,string $key): ?array {
    foreach ($directories[3][$key]??[] as $version) {
        if ($row['id']>=$version['first'] && $row['id']<=$version['through']) return $version;
    }
    return null;
}

function diadoc_invoice_catalog_box_inns(array $row,array $carriers,array $terminalBoxes): array {
    $partner=$row['partner'];
    if (!is_string($partner) || !preg_match('/^[a-f0-9]{32}$/D',$partner)) return [];
    $inns=[];
    if (isset($terminalBoxes[$partner])) $inns[]=(string)$terminalBoxes[$partner];
    $confirmed=wquery('SELECT DISTINCT b.carrier_id FROM carrier_invoice_diadoc_boxes b
        JOIN carrier_invoice_profiles p ON p.carrier_id=b.carrier_id AND p.organization_key=b.organization_key
        WHERE b.box_id=? AND b.partner_box_id=?',[$row['box_id'],$partner]);
    foreach ($confirmed as $record) {
        $inn=$carriers[0][(int)$record['carrier_id']]['inn']??null;
        if ($inn!==null) $inns[]=$inn;
    }
    $recognized=wquery(diadoc_invoice_catalog_query().' AND d.box_id=? AND '.carrier_inbox_partner_expr().
        '=? AND r.seller_inn IS NOT NULL AND r.seller_conflict=0',[$row['box_id'],$partner]);
    foreach ($recognized as $record) $inns[]=(string)$record['seller_inn'];
    return array_values(array_unique($inns));
}

function diadoc_invoice_catalog_party(array $row,array $directories,array &$boxes): array {
    [$carriers,$terminals,$terminalBoxes]=$directories;
    $inn=$row['seller_inn'];
    if ($row['seller_conflict']) return ['unclassified',null,'Реквизиты требуют проверки'];
    if ($inn===null) {
        $history=diadoc_invoice_terminal_snapshot($directories,$row,'box_'.$row['partner']);
        if ($history!==null) {
            if ($history['locations']) $terminalBoxes[$row['partner']]=$history['inn'];
            else unset($terminalBoxes[$row['partner']]);
        }
        $key=$row['box_id'].'/'.$row['partner'].($history===null ? '' : '/'.$history['through']);
        $evidence=$boxes[$key]??=diadoc_invoice_catalog_box_inns($row,$carriers,$terminalBoxes);
        if (count($evidence)>1) return ['unclassified',null,'Несколько ИНН у ящика'];
        $inn=$evidence[0]??null;
    }
    if ($inn===null) return ['unclassified',null,'ИНН поставщика неизвестен'];
    $carrierIds=$carriers[1][$inn]??[];
    $snapshot=diadoc_invoice_terminal_snapshot($directories,$row,'inn_'.$inn);
    $terminalNames=$snapshot['locations']??$terminals[$inn]??[];
    if ($carrierIds && $terminalNames) return ['unclassified',$inn,'ИНН есть в обоих справочниках'];
    if ($carrierIds) {
        $names=array_map(static fn(int $id): string=>$carriers[0][$id]['name'],$carrierIds);
        return ['carriers',$inn,implode(' / ',array_unique($names))];
    }
    if ($terminalNames) return ['terminals',$inn,implode(' / ',array_unique($terminalNames))];
    $confirmed=$row['seller_inn']!==null ? diadoc_invoice_confirmed_carrier($row,$carriers,$terminals) : null;
    if ($confirmed!==null) return ['carriers',null,$confirmed['name'],$confirmed['inn']];
    return ['unclassified',$inn,$row['sender_name'] ?: 'ИНН вне справочников'];
}

function diadoc_invoice_catalog_item(array $row,?string $inn,string $name): array {
    $path=diadoc_invoice_connection_archive_path($row);
    $title=$row['title'];
    if ($row['provider_title'] && ($title==='' || preg_match('/^сч[её]т(?:\h+на\h+оплату)?\h*[:№]?\h*$/iuD',$title))) {
        $title=$row['provider_title'];
    }
    return ['id'=>(int)$row['id'],'number'=>$row['document_number'],'title'=>$title,
        'date'=>$row['document_date'],'type'=>'Счёт','partyName'=>$name,'sellerInn'=>$inn,
        'source'=>diadoc_incoming_invoice_source($row),
        'archiveVersion'=>$row['archive_version'],'archive'=>$path!==null && is_file($path),
        'rawArchive'=>diadoc_rate_full_archive_allowed()];
}

function diadoc_invoice_catalog_decision(array $row,array $directories,array &$boxes,array $exclusions): array {
    $classification=diadoc_invoice_catalog_party($row,$directories,$boxes);
    [$party,$inn,$name]=$classification;
    $confirmedSenderInn=$classification[3]??null;
    $exclusionInn=$confirmedSenderInn===null ? $inn : $row['seller_inn'];
    $state=diadoc_invoice_exclusion_state($exclusions,(int)$row['id'],$exclusionInn);
    if ($confirmedSenderInn!==null) {
        $confirmedExcluded=diadoc_invoice_exclusion_state($exclusions,(int)$row['id'],$confirmedSenderInn)['inn'];
        if (!$state['inn'] && $confirmedExcluded) $exclusionInn=$confirmedSenderInn;
        $state['inn']=$state['inn'] || $confirmedExcluded;
    }
    if ($state['document'] || $state['inn']) {
        $party='unclassified';
        $inn=$exclusionInn;
    }
    if ($party==='unclassified' && !$state['document'] && !$state['inn']) {
        $carrierId=diadoc_invoice_catalog_manual_carrier($row,$directories[0][0],$exclusions);
        if ($carrierId!==null) {
            $party='carriers';
            $inn=null;
            $name=$directories[0][0][$carrierId]['name'];
            $state['manualCarrierId']=$carrierId;
        }
    }
    if ($party==='carriers' && $confirmedSenderInn!==null) $state['confirmedSignedSender']=true;
    return [$party,$inn,$name,$state];
}

function diadoc_invoice_catalog_manual_carrier(array $row,array $carriers,array $exclusions): ?int {
    if (empty($row['manual_carrier']) || empty($row['archive_version'])) return null;
    $assignment=json_decode($row['manual_carrier'],true,16);
    $carrierId=$assignment['carrierId']??null;
    if (!is_int($carrierId) || ($assignment['archiveVersion']??null)!==$row['archive_version']
        || empty($carriers[$carrierId]['active'])) return null;
    return diadoc_invoice_exclusion_state($exclusions,(int)$row['id'],$carriers[$carrierId]['inn'])['inn'] ? null : $carrierId;
}

function diadoc_invoice_catalog_matches_archive_version(array $row): bool {
    return isset($row['archive_version']) && ($row['archive_mark']??null)===wjson($row['archive_version']);
}

function diadoc_invoice_catalog_assign_carrier(array $body): void {
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $carrierId=filter_var($body['carrierId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $version=$body['archiveVersion']??null;
    if (!$id || !$carrierId || !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D',$version)) {
        throw new ApiError('invalid_decision','Откройте счёт заново и выберите перевозчика.',400);
    }
    workspace_transaction(static function() use ($id,$carrierId,$version): void {
        workspace_current_role_codes(true);
        diadoc_rate_require_tab('unclassified');
        $row=wquery(diadoc_invoice_catalog_query(point:true,approval:true,visibility:true,manualAssignment:true)
            .' AND d.id=? FOR UPDATE',[$id])->fetch();
        if (!$row) throw new ApiError('not_found','Входящий счёт не найден.',404);
        if ($row['archive_version']!==$version || !empty($row['archive_pending'])) {
            throw new ApiError('archive_changed','Архив обновился. Откройте счёт заново.',409);
        }
        $archive=diadoc_invoice_connection_archive_path($row);
        if ($row['revoked'] || $row['review_revoked'] || diadoc_invoice_catalog_matches_archive_version($row) || $row['approved_bucket']!==null
            || $archive===null || !is_file($archive) || diadoc_rate_receipts([$id])
            || diadoc_invoice_workflow_locks_transfer(diadoc_invoice_workflow_record($row,true))) {
            throw new ApiError('invoice_category_changed','Счёт сейчас недоступен для переноса.',409);
        }
        $directories=diadoc_invoice_catalog_directories();
        $carrier=$directories[0][0][$carrierId]??null;
        $exclusions=diadoc_invoice_exclusions();
        if (empty($carrier['active']) || diadoc_invoice_exclusion_state($exclusions,$id,$carrier['inn'])['inn']) {
            throw new ApiError('carrier_unavailable','Перевозчик недоступен. Выберите другого.',409);
        }
        $boxes=[];
        [$party, , , $state]=diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions);
        if (($state['manualCarrierId']??null)===$carrierId) return;
        if ($party!=='unclassified' || $state['document'] || $state['inn']) {
            throw new ApiError('invoice_category_changed','Категория или решение по счёту изменилось. Обновите список.',409);
        }
        $key=DIADOC_INVOICE_MANUAL_CARRIER_PREFIX.$id;
        $assignment=['archiveVersion'=>$version,'carrierId'=>$carrierId];
        wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
            [$key,wjson($assignment)]);
        workspace_audit(['label'=>'Счёт Диадока перенесён к перевозчикам','category'=>'diadoc-invoice-decision',
            'before'=>['document'=>$id,'bucket'=>'unclassified'],
            'after'=>['document'=>$id,'bucket'=>'carriers']+$assignment]);
    },true);
}

function diadoc_invoice_catalog_update_decision(array $body,array $directories): void {
    $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $scope=$body['scope']??null;
    $excluded=$body['excluded']??null;
    if (!$id || !in_array($scope,['document','inn'],true) || !is_bool($excluded)) {
        throw new ApiError('invalid_decision','Проверьте выбранное действие.',400);
    }
    workspace_transaction(static function() use ($body,$directories,$id,$scope,$excluded): void {
        $row=wquery(diadoc_invoice_catalog_query(point:true,manualAssignment:true).' AND d.id=? FOR UPDATE',[$id])->fetch();
        if (!$row) throw new ApiError('not_found','Входящий счёт не найден.',404);
        $boxes=[];
        [$party,$inn]=diadoc_invoice_catalog_decision($row,$directories,$boxes,diadoc_invoice_exclusions());
        if ($scope==='inn' && ($inn===null || $inn!==($body['inn']??null))) {
            throw new ApiError('invoice_inn_changed','Проверьте ИНН поставщика и обновите список.',409);
        }
        $key=DIADOC_INVOICE_EXCLUSION_PREFIX.$scope.':'.($scope==='inn' ? $inn : $id);
        $current=wquery('SELECT `key` FROM workspace_meta WHERE `key`=? FOR UPDATE',[$key])->fetchColumn()!==false;
        if ($current===$excluded) return;
        if ($party!=='unclassified') throw new ApiError('invoice_category_changed','Категория счёта изменилась. Обновите список.',409);
        if ($excluded) wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?)',[$key,wjson(true)]);
        else wquery('DELETE FROM workspace_meta WHERE `key`=?',[$key]);
        $target=['document'=>$id,'inn'=>$inn,'scope'=>$scope];
        workspace_audit(['label'=>'Решение по счёту Диадока','category'=>'diadoc-invoice-decision',
            'before'=>$target+['excluded'=>$current],'after'=>$target+['excluded'=>$excluded]]);
    },true);
}

function diadoc_invoice_catalog_terminal_service_summary(array $invoice,array $reading): array {
    $services=diadoc_invoice_service_display($invoice,[],$reading,null)['services']??[];
    $matched=empty($invoice['revoked']) && ($reading['serviceReview']??'')!=='revoked'
        ? count(array_filter($services,'diadoc_invoice_service_recognized')) : 0;
    return ['serviceCount'=>count($services),'serviceMatchedCount'=>$matched,'serviceState'=>$reading['state']];
}

function diadoc_invoice_catalog_reading(array $row,string $source,?array $saved,array $registers,?array $review,bool $terminal): array {
    $reading=diadoc_invoice_trip_display($row,$source,$saved)+diadoc_invoice_trip_date_hint($row);
    if (!$terminal && $source==='invoice') $reading=diadoc_carrier_invoice_dated_route_reading($reading);
    $fromXml=($reading['amountSource']??null)==='xml';
    $wrongXmlCurrency=!$terminal && ($fromXml || $row['document_type']==='XmlProformaInvoice')
        && diadoc_rate_currency_metadata($row)===false;
    $metadataTotal=$fromXml ? diadoc_invoice_register_meta_total($row) : null;
    $unconfirmedXmlAmounts=$wrongXmlCurrency
        || ($metadataTotal!==null && $metadataTotal!==($reading['serviceInvoiceTotal']??null));
    $complete=!$unconfirmedXmlAmounts && diadoc_invoice_original_covers_services($reading);
    if ($source==='awaiting_register' && $complete) $review=null;
    $reading=diadoc_invoice_service_display($row,$registers,$reading,$review);
    if ($unconfirmedXmlAmounts) {
        $reading['invoiceAmountConflict']=true;
        $reading['services']=[];
        unset($reading['serviceInvoiceTotal']);
    }
    $reading['originalComplete']=$complete;
    return $terminal ? $reading : diadoc_carrier_rate_proposals($reading);
}

function diadoc_invoice_carrier_responsible(array $carrierIds,array $logistLabels): ?string {
    $assigned=null;
    foreach ($carrierIds as $carrierId) {
        $label=$logistLabels[$carrierId]??'';
        if ($label==='' || ($assigned!==null && $label!==$assigned)) return null;
        $assigned=$label;
    }
    return $assigned;
}

function diadoc_invoice_carrier_trip_review_reason(array $reading): ?string {
    if (($reading['serviceReview']??null)==='revoked') return 'revoked';
    if (!empty($reading['missing']) || !empty($reading['undated']) || !empty($reading['carrierRates'])) return null;
    $current=array_filter($reading['services']??[],static fn(array $line): bool=>
        ($line['amountMinor']??null)!==0 && ($line['tripResult']['state']??null)!=='old_period');
    if (!$current) return null;
    $currentCount=count($current);
    $pairStates=array_map(static fn(array $pair)=>$pair['state']??null,$reading['pairResults']??[]);
    $missingTrips=array_filter($current,static fn(array $line): bool=>!empty($line['container']) && !empty($line['date'])
        && ($line['tripResult']['state']??null)==='not_found');
    if (count($missingTrips)===$currentCount && !array_diff($pairStates,['not_found','old_period'])) {
        return 'trip_not_found';
    }
    if (($reading['source']??null)!=='register') return null;
    $aggregateTrips=array_filter($current,static fn(array $line): bool=>
        ($line['label']??null)==='Итого за рейс по реестру' && ($line['fields']??null)===[]
        && ($line['registerTripTotalMinor']??null)===($line['amountMinor']??null) && is_int($line['amountMinor']??null)
        && $line['amountMinor']>0 && ($line['tripResult']['state']??null)==='found');
    if (count($aggregateTrips)===$currentCount && !array_diff($pairStates,['found','old_period'])) {
        return 'register_breakdown';
    }
    return null;
}

function diadoc_invoice_catalog_prefer_latest(array $selected,string $bucket,array $directories,array $aliases,string $search): array {
    if (!$aliases) return $selected;
    $selectedIds=array_fill_keys(array_column(array_column($selected,0),'id'),true);
    $result=[];
    foreach ($selected as $entry) {
        $id=$entry[0]['id'];
        $chosen=$aliases[$id]??null;
        if ($chosen===null) {
            $result[]=$entry;
        } elseif ($search!=='' && !isset($selectedIds[$chosen])) {
            $selectedIds[$chosen]=true;
            try {
                [$row,$inn,$name]=diadoc_invoice_catalog_find($chosen,$bucket,$directories,archivedRead:true);
            } catch (ApiError $error) {
                if ($error->httpStatus!==404) throw $error;
                $result[]=$entry;
                continue;
            }
            $primaryTitle=implode(' ',[$row['title'],$row['provider_title'],$row['document_number'],$name,$inn]);
            // Searching for an earlier title may still find the active version.
            // A match on the active title stays on its own page.
            if (!str_contains(diadoc_invoice_catalog_search($primaryTitle),$search)
                && !$row['review_revoked'] && !$row['revoked']
                && !diadoc_invoice_approval_current($row,$bucket,$inn)) {
                $result[]=[$row,$inn,$name,$entry[3]];
            }
        }
    }
    return $result;
}

function diadoc_invoice_catalog_list_documents(array $selected,string $bucket,array $directories,bool $allowTransfer,
    bool $forDiscrepancies=false,bool $forPersonalFilter=false,bool $workingInbox=false,bool $monitor=false,
    array $recoveryKinds=[],array $transferConflicts=[]): array {
    diadoc_register_refresh_flags($selected);
    $lookups=[];
    foreach ($selected as [$row,$inn]) {
        if (diadoc_register_needs_lookup($row)) {
            $lookup=diadoc_invoice_register_lookup($row,$inn);
            if ($lookup!==null) $lookups[]=$lookup;
        }
    }
    $matches=diadoc_invoice_register_matches($lookups);
    $reviews=diadoc_package_register_reviews(array_column($selected,0));
    $readingRows=$bucket!=='unclassified' ? diadoc_invoice_trip_readings(array_map(static fn(array $item): int=>(int)$item[0]['id'],$selected)) : [];
    $serviceReviews=$bucket==='carriers' ? diadoc_invoice_service_reviews(array_column(array_column($selected,0),'id')) : [];
    $documents=$readings=$containers=$originals=$tripKeys=[];
    $reviewInCard=$bucket!=='unclassified' && diadoc_rate_full_archive_allowed();
    $logistLabels=null;
    if ($selected && $bucket==='carriers' && $reviewInCard) {
        $catalog=vitrine_catalog_links(workspace_table('vyvoz'))['S']['id']??null;
        $logistLabels=$catalog===null ? [] : workspace_carrier_logist_values((int)$catalog);
    }
    $terminal=$bucket==='terminals';
    $showWorkflow=$bucket!=='unclassified' && !diadoc_invoice_catalog_uses_registry($workingInbox)
        && diadoc_invoice_workflow_storage_ready();
    $newRules=diadoc_incoming_invoice_updated_rules();
    $workflows=$showWorkflow ? diadoc_invoice_workflow_records(array_column(array_column($selected,0),'id')) : [];
    if ($showWorkflow && $newRules) {
        $failed=array_filter($workflows,static fn(array $workflow): bool=>$workflow['state']==='operation_failed');
        $operations=diadoc_invoice_monitor_operations($failed,prepareOnly:true);
        foreach ($failed as $id=>$workflow) {
            $kind=diadoc_incoming_invoice_recovery_list_kind($workflow,$operations[$workflow['id']]??null);
            if ($kind!==null) $recoveryKinds[$id]=$kind;
        }
    }
    $key=$bucket==='terminals' ? 'id' : 'document';
    foreach ($selected as [$row,$inn,$name,$state]) {
        $document=diadoc_invoice_catalog_item($row,$inn,$name);
        if ($logistLabels!==null) {
            $carrierIds=isset($state['manualCarrierId']) ? [$state['manualCarrierId']] : ($directories[0][1][$inn]??[]);
            $document['responsibleManager']=diadoc_invoice_carrier_responsible($carrierIds,$logistLabels);
        }
        if ($bucket==='unclassified') {
            $document['exclusion']=$state;
            $document['canAssignCarrier']=$document['archive'] && !$row['revoked'] && !$row['review_revoked']
                && empty($row['archive_pending']) && !diadoc_invoice_catalog_matches_archive_version($row) && $row['approved_bucket']===null
                && !$state['document'] && !$state['inn'];
        }
        $flags=(int)$row['register_flags'];
        $registers=$matches[$document['id']]??[];
        $registerPath=count($registers)===1 ? diadoc_invoice_connection_archive_path($registers[0]) : null;
        $hasRegister=(bool)($flags & DIADOC_REGISTER_IN_PACKAGE) || ($registerPath!==null && is_file($registerPath));
        $document['hasRegister']=$document['archive'] && $hasRegister;
        $document['needsRegister']=!$document['hasRegister'] && (($flags & (DIADOC_REGISTER_REQUESTED|DIADOC_REGISTER_AMBIGUOUS))
            || $registers || isset($reviews[$document['id']]));
        if ($bucket!=='unclassified') {
            $source=!$hasRegister && isset($reviews[$document['id']]) ? 'awaiting_register' : diadoc_invoice_trip_source($row,$registers);
            $id=$document['id'];
            $reading=diadoc_invoice_catalog_reading($row,$source,$document['archive'] ? ($readingRows[$id]??null) : null,
                $registers,$document['archive'] ? ($serviceReviews[$id]??null) : null,$terminal);
            $document['needsRegister']=$document['needsRegister'] && !$reading['originalComplete'];
            $readings[$id]=$reading;
            $originals[$id]=$row;
            if ($inn!==null && ($reading['serviceReview']??null)!=='revoked') {
                $snapshot=$terminal ? diadoc_invoice_terminal_snapshot($directories,$row,'inn_'.$inn) : null;
                $lookup=$snapshot ? $inn.'@'.$snapshot['through'] : $inn;
                if ($snapshot) $directories[1][$lookup]=$snapshot['locations'];
                $tripKeys[$id]=$lookup;
                foreach (diadoc_invoice_trip_containers(['services'=>$reading['services']??[]]) as $container) $containers[$lookup][$container]=$container;
            }
            if ($terminal && $document['archive']) $document+=diadoc_invoice_catalog_terminal_service_summary($row,$reading);
        }
        if (!$forDiscrepancies && $document['archive'] && !$hasRegister && !$reviewInCard) {
            $preview=diadoc_invoice_presentation_single($row);
            if ($preview!==null) {
                $document['previewUrl']=app_url_path('/api/diadoc-invoices?'.http_build_query([
                    'tab'=>$bucket,$key=>$document['id'],'preview'=>$preview,'version'=>$document['archiveVersion'],
                ]));
            }
        }
        $documents[]=$document;
    }
    $trips=diadoc_invoice_trip_lookup($containers,$terminal,$directories);
    $inputs=$verifiedOriginals=$recoveryOriginals=$inboxOriginals=$recalledNeedsOriginal=$hubTrips=[];
    $showHubTripCheck=$allowTransfer && !$workingInbox && !$forDiscrepancies && !$monitor;
    $verifyTransfer=$allowTransfer && $newRules;
    $receipts=$bucket==='unclassified' ? [] : diadoc_rate_receipts(array_keys($readings));
    foreach ($documents as &$document) {
        $id=$document['id'];
        $reading=$readings[$id]??null;
        if ($reading===null) continue;
        $evidence=diadoc_invoice_trip_evidence($reading,$terminal,$trips[$tripKeys[$id]??$document['sellerInn']]??[]);
        if (!isset($receipts[$id])) {
            $row=$originals[$id];
            if (isset($transferConflicts[$id])) {
                $row['rate_duplicate']=true;
                $document['transferBlockedStatus']=['status'=>'Передача заблокирована',
                    'nextStep'=>$transferConflicts[$id]];
            }
            $verifyRecovery=($recoveryKinds[$id]??null)==='unsent';
            $verifyInbox=$showWorkflow && $newRules && (empty($workflows[$id]) || $workflows[$id]['state']==='senior_review');
            $verifyAmounts=$forDiscrepancies || $allowTransfer || $verifyRecovery || $verifyInbox;
            if ($verifyTransfer && !isset($transferConflicts[$id]) && diadoc_invoice_recalled_for_review($row)) {
                $row['rate_currency']=diadoc_rate_cached_currency($row);
                $recalledNeedsOriginal[$id]=$row['rate_currency']===null;
            }
            $input=diadoc_rate_input($document,$row,$evidence,$terminal,$verifyAmounts);
            // A total-only register needs the same duplicate check as the card before any amounts can be compared.
            if (!$allowTransfer && $bucket==='carriers' && array_filter($input['registryTripTotals'],static fn(array $total): bool=>
                !empty($total['totalOnly']) && $total['trip']!==null)
                && diadoc_rate_conflicting_original($row,$document['sellerInn'],$directories)) {
                $input=diadoc_rate_input($document,['rate_currency'=>true,'rate_duplicate'=>true]+$row,
                    $evidence,$terminal,$verifyAmounts);
            }
            $inputs[$id]=$input;
            if ($verifyTransfer) $verifiedOriginals[$id]=diadoc_invoice_catalog_original_verified($evidence,$input,$terminal);
            if ($verifyRecovery) $recoveryOriginals[$id]=diadoc_invoice_catalog_original_verified($evidence,$input,$terminal);
            if ($verifyInbox) {
                $inboxOriginals[$id]=diadoc_invoice_catalog_original_verified($evidence,$input,$terminal);
            }
        }
        if ($showHubTripCheck && !isset($receipts[$id]) && ($evidence['serviceReview']??null)!=='revoked'
            && empty($originals[$id]['revoked']) && empty($originals[$id]['review_revoked'])) {
            $hubTrips[$id]=diadoc_invoice_hub_trip_evidence($evidence)+diadoc_invoice_trip_hub_services($evidence);
            $hubTrips[$id]['sourceTotal']=empty($originals[$id]['archive_pending'])
                ? diadoc_invoice_hub_source_total($evidence) : null;
        }
        $summary=diadoc_invoice_trip_matched_services($evidence);
        $document['newServiceCount']=$summary['serviceCount'];
        $document['newTripCount']=$summary['tripCount'];
        $document['hasTripReview']=!empty($evidence['services']) || !empty($evidence['pairs']) || !empty($evidence['undated']);
        $document['invoiceAmountMinor']=diadoc_invoice_hub_source_total($reading);
        if (!empty($reading['invoiceAmountConflict'])) {
            $document['invoiceAmountConflict']=true;
            unset($reading['invoiceAmountConflict']);
        }
        if ($terminal) continue;
        if ($bucket==='carriers' && ($reason=diadoc_invoice_carrier_trip_review_reason($evidence))!==null) {
            $document['tripReviewReason']=$reason;
        }
        $reading['pairCount']=count($reading['pairs']);
        $reading['pairs']=array_slice($reading['pairs'],0,1);
        $reading['undatedCount']=count($reading['undated']??[]);
        $reading['undated']=array_slice($reading['undated']??[],0,1);
        $reading['serviceCount']=count($reading['services']??[]);
        unset($reading['services'],$reading['carrierRates']);
        $document['tripReading']=$reading;
    }
    unset($document);
    if ($bucket!=='unclassified') {
        $table=workspace_table('vyvoz');
        $rates=diadoc_rate_trip_state($table,$inputs,$terminal);
        foreach ($documents as &$document) {
            $id=$document['id'];
            $saved=$receipts[$id]??null;
            if ($showWorkflow) {
                $state=diadoc_incoming_invoice_updated_rules()
                    ? diadoc_incoming_invoice_display_state($workflows[$id]??null,$decisionPackage)
                    : ($workflows[$id]['state']??null);
                $document['workflow']=['state'=>$state
                    ?? ($saved!==null ? 'posted'
                        : ($terminal && !diadoc_incoming_invoice_updated_rules() ? 'senior_review' : 'review'))];
                if (diadoc_incoming_invoice_updated_rules()) {
                    $document['workflow']+=['workflowVersion'=>2,
                        'agreedBeforeSignatureFailure'=>diadoc_incoming_invoice_agreed_before_signature_failure($workflows[$id]??null),
                        'signatureLabel'=>
                        diadoc_incoming_invoice_signature_label(diadoc_incoming_invoice_source($originals[$id]),
                            $document['workflow']['state'],$decisionPackage)];
                }
            }
            $comparison=diadoc_rate_comparison($document,$inputs[$id]??[],$rates,$table,$bucket,$saved);
            if (isset($hubTrips[$id])) {
                $review=$hubTrips[$id];
                $totalsDiffer=diadoc_invoice_hub_totals_differ($comparison,$rates,$document['sellerInn'],$terminal,$review['sourceTotal'],
                    !empty($inputs[$id]['confirmedAmounts']),diadoc_rate_cached_currency($originals[$id]),
                    isset($transferConflicts[$id]));
                $document['hubTripCheck']=diadoc_invoice_hub_trip_check($review,$review['tripCount'],
                    $review['serviceCount']>$review['identifiedServiceCount'],$totalsDiffer);
            }
            if (isset($recoveryKinds[$id])) {
                $status=diadoc_invoice_catalog_recovery_status($recoveryKinds[$id],$originals[$id],$document,$comparison,
                    $bucket,$directories,$recoveryOriginals[$id]??false);
                if ($showWorkflow) $document['workflow']['actionableStatus']=$status;
                else $document['actionableStatus']=$status;
            } elseif (isset($inboxOriginals[$id])
                && ($reason=diadoc_invoice_approval_blocked_review($comparison,$inboxOriginals[$id],$workflows[$id]??null))!==null) {
                $document['workflow']['actionableStatus']=diadoc_incoming_invoice_hub_review_status($reason);
            }
            if ($forPersonalFilter) {
                $document['matchedTrips']=array_values(array_unique(array_filter(array_column($comparison['lines'],'trip'))));
            }
            if ($allowTransfer && !isset($transferConflicts[$id]) && (!$verifyTransfer
                || (!empty($verifiedOriginals[$id])
                    && diadoc_invoice_transferable_comparison($comparison)))) {
                $row=$originals[$id];
                $inn=$document['sellerInn'];
                $approved=diadoc_invoice_approval_current($row,$bucket,$inn);
                if (diadoc_invoice_approval_can_transfer($row,$inn,$document['archive'],$saved,$approved)) {
                    $document['transferRevision']=diadoc_invoice_transfer_revision(
                        diadoc_invoice_approval_revision($row,$bucket,$inn),$row['recall_generation']);
                }
            }
            if ($verifyTransfer && $saved===null && !isset($document['transferRevision']) && !isset($document['transferBlockedStatus'])
                && diadoc_invoice_recalled_for_review($originals[$id])) {
                $reviewStatus=diadoc_invoice_recalled_review_status($comparison,$verifiedOriginals[$id]??false,
                    $recalledNeedsOriginal[$id]??false);
                if ($reviewStatus!==null) $document['transferBlockedStatus']=$reviewStatus;
            }
            if ($forDiscrepancies) {
                $confirmed=$saved!==null;
                if (!$confirmed && $comparison['hasDifference'] && !empty($inputs[$id]['confirmedAmounts'])) {
                    $row=$originals[$id];
                    $confirmed=diadoc_rate_preview_currency($row,false)===true
                        && !diadoc_rate_conflicting_original($row,$document['sellerInn'],$directories);
                }
                $document['comparison']=$confirmed ? diadoc_invoice_workflow_snapshot($document,$comparison,$rates) : null;
                $document['rateState']=$comparison['state'];
                continue;
            }
            $fullyMatched=diadoc_rate_fully_matched($comparison);
            if ($fullyMatched && $saved===null) {
                $row=$originals[$id];
                $fullyMatched=diadoc_rate_preview_currency($row,false)===true && ($allowTransfer
                    ? !isset($transferConflicts[$id]) : !diadoc_rate_conflicting_original($row,$document['sellerInn'],$directories));
                if (!$fullyMatched) $comparison['state']='review';
            }
            $document['rateState']=$comparison['state'];
            $document['rateDifference']=$comparison['hasDifference'];
            $document['rateFullyMatched']=$fullyMatched;
            if ($monitor) {
                $document['monitor']=diadoc_invoice_monitor_hub($document,$comparison,
                    $saved!==null || !empty($verifiedOriginals[$id]),
                    $originals[$id]['approved_at']??$originals[$id]['recall_generation']);
            }
            if ($bucket==='carriers' && !$document['newServiceCount']) {
                $comparedTotals=array_filter($comparison['registryTripTotals']??[],static fn(array $total): bool=>
                    !empty($total['totalOnly']) && $total['trip']!==null && is_int($total['differenceMinor']));
                if ($comparedTotals) {
                    $document['newServiceCount']=count($comparedTotals);
                    $document['newTripCount']=count(array_unique(array_column($comparedTotals,'trip')));
                }
            }
        }
        unset($document);
    }
    return $documents;
}

function diadoc_invoice_catalog_recovery_status(string $kind,array $row,array $item,array $comparison,
    string $bucket,array $directories,bool $verified): array {
    $packageState=null;
    if ($kind==='check_previous') return diadoc_incoming_invoice_recovery_list_status($kind,$packageState);
    if ($kind==='unsent') {
        $worker=diadoc_invoice_workflow_worker_allowed($bucket);
        $senior=diadoc_invoice_workflow_all_approval_allowed() || diadoc_rate_override_allowed($bucket);
        [$actions]=diadoc_incoming_invoice_review_actions($comparison,'review',$verified,$worker,$senior);
        if (!in_array('approve',$actions,true) || diadoc_invoice_approval_hidden($row)
            || diadoc_rate_currency_original($row)!==true || diadoc_rate_conflicting_original($row,$item['sellerInn'],$directories)) {
            return diadoc_incoming_invoice_recovery_list_status($kind,$packageState);
        }
    }
    $packageState=diadoc_incoming_invoice_recovery_package_state($row,$item,diadoc_invoice_workflow_documents($row,$item));
    $status=diadoc_incoming_invoice_recovery_list_status($kind,$packageState);
    if ($status['stage']==='ready_for_approval' && $comparison['hasDifference']) {
        $status['owner']=$bucket==='terminals' ? 'Старший менеджер' : 'Старший логист';
    }
    return $status;
}

function diadoc_invoice_catalog_carrier_page(array $selected,int $before): array {
    $collator=class_exists(Collator::class) ? Collator::create('ru_RU') : null;
    if ($collator) $collator->setStrength(Collator::SECONDARY);
    usort($selected,static function(array $left,array $right) use ($collator): int {
        $order=$collator?->compare($left[2],$right[2]);
        if (!is_int($order)) $order=strcmp(diadoc_invoice_catalog_search($left[2]),diadoc_invoice_catalog_search($right[2]));
        return $order ?: ((int)$right[0]['id']<=>(int)$left[0]['id']);
    });
    $ids=array_map(static fn(array $item): int=>(int)$item[0]['id'],$selected);
    $previous=array_search($before,$ids,true);
    $offset=$previous===false ? 0 : $previous+1;
    $nextBefore=count($selected)>$offset+50 ? $ids[$offset+49] : null;
    return [array_slice($selected,$offset,50),$nextBefore];
}

function diadoc_invoice_catalog_page_query(bool $registry,int $limit,bool $archivedRead=false,bool $visibility=true,
    bool $manualAssignment=false): string {
    // DISTINCT materializes IDs before the separate sort, so MySQL cannot sort source JSON with them.
    $eligible=diadoc_invoice_catalog_query(approval:!$registry,archivedRead:$archivedRead,idsOnly:true).
        ($registry ? '' : ' AND a.bucket=?').' AND d.id<?';
    return 'WITH eligible_ids AS ('.$eligible.'), catalog_page AS
        (SELECT id FROM eligible_ids ORDER BY id DESC LIMIT '.$limit.') '.
        diadoc_invoice_catalog_query(point:true,approval:true,archivedRead:$archivedRead,visibility:$visibility,
            manualAssignment:$registry || $manualAssignment).
        ' AND d.id IN (SELECT id FROM catalog_page)';
}

function diadoc_invoice_catalog_list(string $bucket,array $query,array $directories,bool $workingInbox=false): array {
    return DiadocPdfIndex::reading(static fn(): array=>
        diadoc_invoice_catalog_rows($bucket,$query,$directories,$workingInbox));
}

function diadoc_invoice_catalog_rows(string $bucket,array $query,array $directories,bool $workingInbox=false): array {
    $before=filter_var($query['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: PHP_INT_MAX;
    $search=is_string($query['q']??null) ? diadoc_invoice_catalog_search(mb_substr(trim($query['q']),0,120)) : '';
    $byCarrier=$bucket==='carriers';
    $overview=in_array($bucket,DIADOC_INVOICE_OVERVIEW_TABS,true);
    $sent=$bucket==='sent';
    $registry=diadoc_invoice_catalog_uses_registry($workingInbox);
    $monitor=diadoc_invoice_monitor_enabled($registry,$query);
    $filter=!$registry && diadoc_incoming_invoice_updated_rules()
        && in_array($query['filter']??null,['all','mine','different'],true) ? $query['filter'] : 'all';
    $scope=$byCarrier ? ($filter==='mine' ? diadoc_rate_my_carriers(workspace_table('vyvoz'))
        : diadoc_rate_carrier_scope(workspace_table('vyvoz'))) : null;
    $filterComparisons=$filter==='different' || ($filter==='mine' && !$byCarrier);
    $filteredDocuments=[];
    $boxes=[];
    $exclusions=diadoc_invoice_exclusions();
    $showHidden=$bucket==='archive' || ($bucket!=='unclassified' && ($query['hidden']??null)==='1');
    $hasHidden=false;
    $selected=[];
    $pending=0;
    $sentCount=0;
    $seniorCarrierInbox=diadoc_rate_senior_carrier_inbox($bucket);
    $nextBefore=null;
    $cursor=PHP_INT_MAX;
    $chunk=120;
    $archiveTab=$bucket==='archive' && $registry;
    $sql=diadoc_invoice_catalog_page_query($registry,$chunk,$archiveTab,manualAssignment:$workingInbox && diadoc_rate_full_archive_allowed());
    do {
        $rows=wquery($sql,$registry ? [$cursor] : [$bucket,$cursor])->fetchAll();
        usort($rows,static fn(array $left,array $right): int=>(int)$right['id']<=>(int)$left['id']);
        $workflowRows=$seniorCarrierInbox ? $rows
            : ($registry ? [] : array_filter($rows,static fn(array $row): bool=>$row['revoked'] || $row['review_revoked'] || diadoc_incoming_invoice_updated_rules()));
        $workflows=diadoc_invoice_workflow_records(array_column($workflowRows,'id'));
        $filterCandidates=[];
        foreach ($rows as $row) {
            $cursor=(int)$row['id'];
            if ($seniorCarrierInbox && !diadoc_invoice_workflow_carrier_escalated($workflows[$cursor]??null)) continue;
            [$party,$inn,$name,$state]=diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions);
            if ($registry && $row['current_recognition'] && $party==='unclassified' && !$state['document'] && !$state['inn']) $pending++;
            $approved=$row['current_recognition'] && ($registry || $party===$bucket) && diadoc_invoice_approval_current($row,$party,$inn);
            if ($registry && $approved) $sentCount++;
            $mark=$row['archive_mark']??null;
            $matchesArchiveVersion=diadoc_invoice_catalog_matches_archive_version($row);
            $archivePending=$archiveTab && $mark!==null
                && (!$row['current_recognition'] || ($party==='unclassified' && $matchesArchiveVersion));
            if ($overview ? ($party==='unclassified' && !$archivePending) : $bucket!==$party) continue;
            if (($sent || !$registry) && !$approved
                && ($registry || !diadoc_invoice_workflow_can_view_revocation($row,$party,$inn,$workflows[$cursor]??null))) continue;
            if ($byCarrier && !diadoc_rate_carrier_allowed($inn,$directories[0],$scope)) continue;
            $isHidden=$archivePending || $matchesArchiveVersion;
            $hasHidden=$hasHidden || $isHidden;
            if ($registry && !$overview && !$showHidden && $approved) continue;
            if ((!$sent && $showHidden!==$isHidden) || (!$byCarrier && ($cursor>=$before || $nextBefore!==null))) continue;
            $haystack=implode(' ',[$row['title'],$row['provider_title'],$row['document_number'],$name,$inn]);
            if ($search!=='' && !str_contains(diadoc_invoice_catalog_search($haystack),$search)) continue;
            if ($filterComparisons) {
                $filterCandidates[$cursor]=[$row,$inn,$name,$state,$party,$isHidden];
                continue;
            }
            if (!$byCarrier && count($selected)===50) {
                $nextBefore=(int)$selected[49][0]['id'];
                continue;
            }
            $selected[]=[$row,$inn,$name,$state,$party,$isHidden];
        }
        if ($filterCandidates) {
            $candidates=diadoc_invoice_catalog_list_documents($filterCandidates,$bucket,$directories,false,false,$filter==='mine',
                workingInbox:$workingInbox);
            $myTrips=$filter==='mine' ? diadoc_invoice_terminal_my_trips($candidates) : [];
            foreach ($candidates as $candidate) {
                $keep=$filter==='different' ? !empty($candidate['rateDifference'])
                    : (bool)array_intersect($candidate['matchedTrips'],$myTrips);
                if (!$keep) continue;
                if (!$byCarrier && count($selected)===50) {
                    $nextBefore=(int)$selected[49][0]['id'];
                    break;
                }
                $selected[]=$filterCandidates[$candidate['id']];
                unset($candidate['matchedTrips']);
                $filteredDocuments[$candidate['id']]=$candidate;
            }
        }
        if ($filterComparisons && !$byCarrier && $nextBefore!==null) break;
    } while (count($rows)===$chunk);
    if ($byCarrier) [$selected,$nextBefore]=diadoc_invoice_catalog_carrier_page($selected,$before);
    $allowTransfer=$registry && !$showHidden && !$overview && $bucket!=='unclassified';
    $transferConflicts=$versions=[];
    if ($allowTransfer) {
        $sources=[];
        foreach ($selected as [$row,$inn]) {
            $archive=diadoc_invoice_connection_archive_path($row);
            if ($archive!==null && is_file($archive) && !$row['revoked'] && !$row['review_revoked']) {
                $sources[]=[$row,$inn];
            }
        }
        $originals=diadoc_rate_original_selection($sources,$directories,explainConflicts:true);
        $transferConflicts=array_fill_keys(array_keys($originals['conflicts']),DIADOC_RATE_CONFLICTING_ORIGINAL);
        foreach ($originals['revocationPending'] as $id=>$_pending) {
            $transferConflicts[$id]=DIADOC_RATE_REVOCATION_PENDING;
        }
        $versions=$originals['versions'];
        $selected=diadoc_invoice_catalog_prefer_latest($selected,$bucket,$directories,$originals['aliases'],$search);
    }
    if ($overview) {
        $allowRecall=$sent && $registry && diadoc_invoice_recall_enabled();
        $ids=array_column(array_column($selected,0),'id');
        $receipts=$allowRecall ? diadoc_rate_receipts($ids) : [];
        $workflows=$sent ? diadoc_invoice_workflow_records($ids) : [];
        $operations=$sent && $monitor ? diadoc_invoice_monitor_operations($workflows) : [];
        $actionable=$sent && $monitor && diadoc_incoming_invoice_updated_rules()
            ? diadoc_invoice_catalog_sent_recovery_statuses($selected,$workflows,$operations,$directories) : [];
        $documents=array_map(static function(array $entry) use ($allowRecall,$receipts,$workflows,$sent,$monitor,$operations,$actionable): array {
            [$row,$inn,$name,,$category,$hidden]=$entry;
            $item=diadoc_invoice_catalog_item($row,$inn,$name)
                +['bucket'=>$category,'bucketLabel'=>DIADOC_INVOICE_CONNECTION_TABS[$category],'hidden'=>$hidden];
            if ($allowRecall && !isset($receipts[$item['id']])
                && !diadoc_invoice_workflow_locks_transfer($workflows[$item['id']]??null)) {
                $item['recallRevision']=diadoc_invoice_recall_revision($row);
            }
            if ($sent && $monitor) {
                $workflow=$workflows[$item['id']]??null;
                $operation=isset($workflow['id']) ? ($operations[$workflow['id']]??null) : null;
                $item['monitor']=diadoc_invoice_monitor_sent($row,$workflow,$operation,$actionable[$item['id']]??null);
            }
            return $item;
        },$selected);
    } else {
        $documents=$filterComparisons ? array_map(static fn(array $entry): array=>$filteredDocuments[(int)$entry[0]['id']],$selected)
            : diadoc_invoice_catalog_list_documents($selected,$bucket,$directories,
                $allowTransfer,workingInbox:$workingInbox,
                monitor:$monitor && !$showHidden && $bucket!=='unclassified',transferConflicts:$transferConflicts);
    }
    $documents=diadoc_invoice_list_document_statuses($documents,$selected);
    diadoc_invoice_list_amounts($documents,$selected,$directories);
    foreach ($documents as &$document) {
        if (isset($versions[$document['id']])) $document['invoiceVersion']=$versions[$document['id']];
    }
    unset($document);
    $result=['documents'=>$documents,
        'nextBefore'=>$nextBefore,'pendingCount'=>$pending,'sentCount'=>$sentCount,'hasHidden'=>$hasHidden];
    if ($monitor) $result['monitorVersion']=1;
    if ($bucket==='unclassified' && in_array(true,array_column($documents,'canAssignCarrier'),true)) {
        $result['carrierChoices']=[];
        foreach ($directories[0][0] as $id=>$carrier) {
            if (!$carrier['active'] || diadoc_invoice_exclusion_state($exclusions,0,$carrier['inn'])['inn']) continue;
            $result['carrierChoices'][]=['value'=>(string)$id,'label'=>$carrier['name'].($carrier['inn']===null ? '' : ' · '.$carrier['inn'])];
        }
        usort($result['carrierChoices'],static fn(array $left,array $right): int=>
            [diadoc_invoice_catalog_search($left['label']),(int)$left['value']]
                <=> [diadoc_invoice_catalog_search($right['label']),(int)$right['value']]);
    }
    return $result;
}

function diadoc_invoice_catalog_sent_recovery_statuses(
    array $selected,array $workflows,array $operations,array $directories
): array {
    $byBucket=$kinds=$result=[];
    foreach ($selected as $entry) {
        $id=$entry[0]['id'];
        $workflow=$workflows[$id]??null;
        $kind=diadoc_incoming_invoice_recovery_list_kind($workflow,$operations[$workflow['id']??0]??null);
        if ($kind===null) continue;
        if ($kind==='check_previous') {
            $result[$id]=diadoc_incoming_invoice_recovery_list_status($kind,null);
            continue;
        }
        $byBucket[$entry[4]][]=$entry;
        $kinds[$id]=$kind;
    }
    foreach ($byBucket as $bucket=>$entries) {
        foreach (diadoc_invoice_catalog_list_documents($entries,$bucket,$directories,false,recoveryKinds:$kinds) as $document) {
            $result[$document['id']]=$document['actionableStatus'];
        }
    }
    return $result;
}

function diadoc_invoice_terminal_my_trips(array $documents): array {
    if (!$documents || !workspace_client_account_managers_enabled()) return [];
    $table=workspace_table('vyvoz');
    if (!terminal_invoice_visible($table,'AL')) return [];
    $catalog=(int)(vitrine_catalog_links($table)['B']['id']??0);
    $trips=array_values(array_unique(array_merge(...array_column($documents,'matchedTrips'))));
    if (!$catalog || !$trips) return [];
    $actor=(int)workspace_current_user()['id'];
    $matched=[];
    foreach (array_chunk($trips,100) as $chunk) {
        $visible=array_column(vitrine_data($chunk,false,['B'=>true,'AL'=>true],$table,false)['rows'],'rowIndex');
        if (!$visible) continue;
        $slots=implode(',',array_fill(0,count($visible),'?'));
        $numbers=wquery("SELECT DISTINCT r.row_num FROM records r
            JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='B'
            JOIN catalog_entries c ON c.id=ref.entry_id AND c.catalog_id=?
            JOIN client_account_manager_links m ON m.client_id=c.id AND m.account_id=?
            WHERE r.table_id=? AND r.archived=FALSE AND r.row_num IN ($slots)",[$catalog,$actor,$table['id'],...$visible])
            ->fetchAll(PDO::FETCH_COLUMN);
        array_push($matched,...$numbers);
    }
    return $matched;
}

function diadoc_invoice_catalog_search(string $text): string {
    return str_replace('ё','е',mb_strtolower($text));
}

function diadoc_invoice_catalog_find(int $id,string $bucket,array $directories,bool $lock=false,bool $archivedRead=false,
    bool $manualAssignment=false,bool $seniorApproval=false,bool $workingInbox=false): array {
    $working=$lock && !$seniorApproval;
    if ($working && diadoc_rate_read_only($bucket)) {
        throw new ApiError('forbidden','Счета доступны для просмотра.',403);
    }
    $fullArchive=diadoc_rate_full_archive_allowed();
    $registry=diadoc_invoice_catalog_uses_registry($workingInbox);
    $seniorCarrierInbox=diadoc_rate_senior_carrier_inbox($bucket,$working);
    $row=wquery(diadoc_invoice_catalog_query(true,true,$archivedRead && $registry && !$lock,
        manualAssignment:$fullArchive && (!$lock || $manualAssignment || $workingInbox))
        .' AND d.id=?'.($lock ? ' FOR UPDATE' : ''),[$id])->fetch();
    $boxes=[];
    if (!$row) throw new ApiError('not_found','Входящий счёт не найден.',404);
    [$party,$inn,$name]=diadoc_invoice_catalog_decision($row,$directories,$boxes,diadoc_invoice_exclusions());
    if ($party!==$bucket || ($bucket==='carriers' && !diadoc_rate_carrier_allowed(
        $inn,$directories[0],diadoc_rate_carrier_scope(workspace_table('vyvoz'),$working)))) {
        throw new ApiError('not_found','Входящий счёт не найден в этой вкладке.',404);
    }
    if (!$registry && $row['approved_bucket']!==$bucket) {
        throw new ApiError('not_found','Входящий счёт не найден в этой вкладке.',404);
    }
    if (!$row['current_recognition']) return [$row,$inn,$name];
    if ($lock && !$workingInbox && $registry && $inn!==null) {
        $originals=diadoc_rate_original_selection([[$row,$inn]],$directories);
        if (isset($originals['aliases'][$id])) {
            throw new ApiError('invoice_use_latest','Откройте последнюю версию счёта для передачи в работу.',409,
                ['document'=>$originals['aliases'][$id]]);
        }
    }
    $row['resolved_register']=diadoc_invoice_resolve_register($row,$inn);
    $workflow=!$registry && ($row['revoked'] || $row['review_revoked'] || $seniorCarrierInbox || diadoc_incoming_invoice_updated_rules())
        ? diadoc_invoice_workflow_record($row,$lock) : null;
    if (!$registry && !diadoc_invoice_approval_current($row,$bucket,$inn)
        && !diadoc_invoice_workflow_can_view_revocation($row,$bucket,$inn,$workflow)) {
        throw new ApiError('not_found','Входящий счёт не найден в этой вкладке.',404);
    }
    if ($seniorCarrierInbox && !diadoc_invoice_workflow_carrier_escalated($workflow)) {
        throw new ApiError('not_found','Входящий счёт не найден в этой вкладке.',404);
    }
    return [$row,$inn,$name];
}

function diadoc_invoice_catalog_register(array $row,?string $inn): array {
    return $row['resolved_register']??diadoc_invoice_resolve_register($row,$inn);
}

function diadoc_invoice_catalog_detail(array $row,?string $inn,string $name,string $bucket,array $directories,bool $files=true): array {
    $id=(int)$row['id'];
    $key=$bucket==='terminals' ? 'id' : 'document';
    [$related,$ambiguous]=diadoc_invoice_catalog_register($row,$inn);
    $item=diadoc_invoice_catalog_item($row,$inn,$name)+($files ? diadoc_invoice_presentation_files($row) : []);
    $hasSupport=false;
    $supportRevision=null;
    if ($files && $item['archive'] && $inn!==null && diadoc_rate_full_archive_allowed()) {
        $originals=diadoc_rate_original_selection([[$row,$inn]],$directories);
        foreach ($originals['previews'][$id]??[] as $copy) {
            if ($copy['member']===null) continue;
            $previous=$copy['row'];
            $item['previews'][]=['name'=>'Предыдущая версия счёта','original'=>false,'format'=>$copy['identity']['format'],
                'previewUrl'=>app_url_path('/api/diadoc-invoices?'.http_build_query([
                    'tab'=>$bucket,$key=>$previous['id'],'preview'=>$copy['member'],'version'=>$previous['archive_version'],
                ]))];
        }
    }
    if ($files && $item['archive']) {
        $previews=diadoc_invoice_support_previews($row,$bucket);
        array_push($item['previews'],...$previews);
        $hasSupport=(bool)$previews;
        $supportRevision=diadoc_invoice_support_revision(array_column($previews,'relatedVersion'));
    }
    $review=!$related && isset(diadoc_package_register_reviews([$row])[$id]);
    $item['needsRegister']=!$related && ($ambiguous || $review || ((int)$row['register_flags'] & DIADOC_REGISTER_REQUESTED));
    $evidence=[];
    if ($bucket!=='unclassified') {
        $source=$ambiguous || $review ? 'awaiting_register' : diadoc_invoice_trip_source($row,$related ? [$related] : []);
        $saved=$item['archive'] ? diadoc_invoice_trip_readings([$id]) : [];
        $terminal=$bucket==='terminals';
        $keyReading=$terminal ? 'serviceReading' : 'tripReading';
        $reviewed=$bucket==='carriers' && $item['archive'] ? diadoc_invoice_service_reviews([$id]) : [];
        $reading=diadoc_invoice_catalog_reading($row,$source,$saved[$id]??null,$related ? [$related] : [],$reviewed[$id]??null,$terminal);
        $containers=diadoc_invoice_trip_containers($reading);
        if ($terminal && $inn!==null && ($snapshot=diadoc_invoice_terminal_snapshot($directories,$row,'inn_'.$inn))) {
            $directories[1][$inn]=$snapshot['locations'];
        }
        $trips=$inn===null || ($reading['serviceReview']??null)==='revoked' ? []
            : diadoc_invoice_trip_lookup($containers ? [$inn=>$containers] : [],$terminal,$directories);
        $evidence=diadoc_invoice_trip_evidence($reading,$terminal,$trips[$inn]??[]);
        if (!$terminal && ($reason=diadoc_invoice_carrier_trip_review_reason($evidence))!==null) $evidence['tripReviewReason']=$reason;
        $item[$keyReading]=$evidence;
        $item['matchedServices']=diadoc_invoice_trip_matched_services($evidence);
        $item['needsRegister']=$item['needsRegister'] && !$reading['originalComplete'];
    }
    $item['hasRegister']=$item['archive'] && $related!==null;
    if ($files && $inn!==null && $item['archive'] && $item['needsRegister'] && in_array($bucket,['carriers','terminals'],true)
        && ($registerReview=diadoc_invoice_register_review($row,$bucket))!==null) {
        $item['registerReviewMessage']=$registerReview['message'];
        array_push($item['previews'],...$registerReview['previews']);
    }
    if ($files && ($related || $hasSupport)) {
        $parameters=['tab'=>$bucket,$key=>$id,'version'=>$row['archive_version']];
        if ($related) $parameters['registerVersion']=$related['archive_version'];
        if ($related && empty($related['is_attachment'])) {
            $item['previews'][]=['name'=>'Реестр к счёту','original'=>false,'previewUrl'=>app_url_path('/api/diadoc-invoices?'
                .http_build_query(['register'=>1]+$parameters))];
        }
        if ($item['archive']) {
            $bundle=['bundle'=>1]+$parameters;
            if ($supportRevision!==null) $bundle['supportRevision']=$supportRevision;
            $item['bundleUrl']=app_url_path('/api/diadoc-invoices?'.http_build_query($bundle));
            if ($hasSupport) $item['bundleLabel']='Скачать комплект счёта';
        }
    }
    return [$item,$evidence];
}

function diadoc_invoice_catalog_original_verified(array $reading,array $input,bool $terminal): bool {
    if (empty($input['confirmedAmounts'])) return false;
    $complete=$terminal ? ($reading['state']??null)==='recognized'
        : (!empty($reading['originalComplete']) || (!empty($reading['registerTotalChecked'])
            && is_int($reading['serviceInvoiceTotal']??null)
            && (diadoc_invoice_trip_complete_register_positions($reading) || diadoc_rate_registry_transport_rows_verified($reading)))
            || diadoc_rate_registry_distance_rows_verified($reading,$input));
    return $complete
        && ($terminal || diadoc_invoice_workflow_carrier_supplements_identified($input['groups']))
        && !array_filter($reading['services']??[],static fn(array $line): bool=>$line['amountMinor']<0);
}

function diadoc_invoice_catalog_rate_comparison(
    array $row,array $item,array $reading,string $bucket,array $directories,array $table,?array $saved=null
): array {
    $terminal=$bucket==='terminals';
    if ($saved===null) {
        $row['rate_currency']=diadoc_rate_preview_currency($row,true);
        $row['rate_duplicate']=diadoc_rate_conflicting_original($row,$item['sellerInn'],$directories);
    }
    $registerDifference=$saved===null ? diadoc_rate_pending_register_difference($item,$row,$reading,$terminal) : null;
    $input=$saved===null ? diadoc_rate_input($item,$row,$reading,$terminal,true,$registerDifference) : [];
    $originalVerified=diadoc_invoice_catalog_original_verified($reading,$input,$terminal);
    unset($input['confirmedAmounts']);
    $rates=diadoc_rate_trip_state($table,$input ? [$input] : [],$terminal);
    return [diadoc_rate_comparison($item,$input,$rates,$table,$bucket,$saved),$rates,$originalVerified,$registerDifference];
}

function diadoc_invoice_catalog_api(string $bucket): never {
    diadoc_rate_require_tab($bucket);
    $method=$_SERVER['REQUEST_METHOD']??'';
    $workingInbox=($_GET['inbox']??null)==='1';
    if ($workingInbox && !diadoc_invoice_inbox_tab_allowed($bucket)) {
        throw new ApiError('forbidden','Эта вкладка входящих счетов недоступна.',403);
    }
    $registry=diadoc_invoice_catalog_uses_registry($workingInbox);
    if (in_array($bucket,DIADOC_INVOICE_OVERVIEW_TABS,true)) {
        if ($bucket==='sent' && $method==='POST') {
            $body=wbody();
            if (($body['action']??null)==='recall-approval-batch') {
                diadoc_invoice_approval_set($bucket,$body);
                json_response(['saved'=>true]);
            }
        }
        if ($method!=='GET') {
            header($bucket==='sent' && diadoc_invoice_recall_enabled() ? 'Allow: GET, POST' : 'Allow: GET');
            throw new ApiError('method_not_allowed','Список доступен для просмотра.',405);
        }
        json_response(diadoc_invoice_catalog_list($bucket,$_GET,diadoc_invoice_catalog_directories()));
    }
    if ($method==='POST' && $bucket==='unclassified') {
        $body=wbody();
        if (($body['action']??null)==='assign-carrier') diadoc_invoice_catalog_assign_carrier($body);
        else diadoc_invoice_catalog_update_decision($body,diadoc_invoice_catalog_directories());
        json_response(['saved'=>true]);
    }
    if ($method==='POST') {
        $readOnly=diadoc_rate_read_only($bucket);
        $body=$readOnly && !diadoc_invoice_workflow_all_approval_allowed() ? [] : wbody();
        if (($body['action']??null)==='invoice-workflow') {
            if ($registry) throw new ApiError('forbidden','Откройте счёт в разделе «Входящие счета».',403);
            json_response(['saved'=>true,'workflow'=>diadoc_invoice_workflow_request($bucket,$body)]);
        }
        if ($readOnly) throw new ApiError('forbidden','Счета доступны для просмотра.',403);
        if (($body['action']??null)==='choose-register') {
            if (!$registry) throw new ApiError('forbidden','Откройте счёт в реестре Диадока.',403);
            diadoc_register_save_choice($bucket,$body);
            json_response(['saved'=>true]);
        }
        if (in_array($body['action']??null,['approve','approve-batch','recall-approval','return-for-review'],true)) {
            if ($workingInbox) throw new ApiError('forbidden','Откройте реестр счетов Диадока.',403);
            diadoc_invoice_approval_set($bucket,$body);
            json_response(['saved'=>true]);
        }
        if (($body['action']??null)==='summary-visibility') {
            diadoc_invoice_summary_set_visibility($bucket,$body,$workingInbox);
            json_response(['saved'=>true]);
        }
        if ($registry) {
            throw new ApiError('forbidden','Передайте счёт в работу из карточки.',403);
        }
        json_response(diadoc_rate_post($bucket,$body));
    }
    if ($method!=='GET') {
        header('Allow: GET, POST');
        throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
    }
    $directories=diadoc_invoice_catalog_directories();
    $key=$bucket==='terminals' ? 'id' : 'document';
    $file=$_GET['file']??null;
    $preview=$_GET['preview']??null;
    $support=$_GET['support']??null;
    $registerReview=$_GET['registerReview']??null;
    $candidate=$_GET['candidate']??null;
    $choiceVersion=$_GET['choiceVersion']??null;
    $closing=$_GET['closing']??null;
    $supportDocument=$_GET['supportDocument']??null;
    $supportVersion=$_GET['supportVersion']??null;
    $supportRevision=$_GET['supportRevision']??null;
    $archive=($_GET['archive']??null)==='1';
    $register=$_GET['register']??null;
    $bundle=$_GET['bundle']??null;
    $download=($_GET['download']??null)==='1';
    if (!array_key_exists($key,$_GET) && $file===null && $preview===null && $support===null && $closing===null
        && $registerReview===null && !$archive && $register===null && $bundle===null && !$download) {
        json_response(diadoc_invoice_catalog_list($bucket,$_GET,$directories,$workingInbox));
    }
    $id=filter_var($_GET[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (($candidate!==null || $choiceVersion!==null) && (!$registry || $register===null || !is_string($choiceVersion)
        || !is_string($candidate) || !ctype_digit($candidate))) throw new ApiError('not_found','Реестр не найден.',404);
    if (!$id || ($file!==null && (!is_string($file) || !ctype_digit($file)))
        || ($preview!==null && (!is_string($preview) || !ctype_digit($preview) || $file!==null || $archive))
        || ($support!==null && (!is_string($support) || !ctype_digit($support) || $file!==null || $preview!==null
            || $archive || $register!==null || $bundle!==null))
        || ($supportDocument!==null && ($support===null || !filter_var($supportDocument,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])
            || !is_string($supportVersion)))
        || ($supportVersion!==null && $supportDocument===null)
        || ($registerReview!==null && ($registerReview!=='1' || $support===null || $supportDocument!==null
            || !in_array($bucket,['carriers','terminals'],true)))
        || ($supportRevision!==null && ($bundle===null || !is_string($supportRevision)))
        || ($register!==null && ($register!=='1' || $file!==null || $archive || $preview!==null || $bundle!==null))
        || ($bundle!==null && ($bundle!=='1' || $file!==null || $archive || $preview!==null))
        || ($closing!==null && (!is_string($closing) || !preg_match('/^[a-f0-9]{32}$/D',$closing)
            || $file!==null || $preview!==null || $support!==null || $archive || $register!==null || $bundle!==null))
        || ($download && $register===null && $support===null && $closing===null)) {
        throw new ApiError('not_found','Входящий счёт не найден.',404);
    }
    [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,archivedRead:true,workingInbox:$workingInbox);
    if ($archive && !diadoc_rate_full_archive_allowed()) {
        throw new ApiError('forbidden','Откройте оригиналы этого счёта в карточке.',403);
    }
    if ($file!==null || $archive) {
        diadoc_invoice_connection_download($row,$file===null ? null : (int)$file,
            is_string($_GET['version']??null) ? $_GET['version'] : null);
    }
    if ($preview!==null) diadoc_invoice_presentation_send($row,$bucket,(int)$preview,
        is_string($_GET['version']??null) ? $_GET['version'] : null);
    if ($registry && $row['current_recognition'] && $inn!==null
        && $register===null && $bundle===null && $support===null && $closing===null
        && in_array($bucket,['carriers','terminals'],true)) {
        $originals=diadoc_rate_original_selection([[$row,$inn]],$directories,explainConflicts:true);
        if (isset($originals['aliases'][$id])) {
            $id=$originals['aliases'][$id];
            [$row,$inn,$name]=diadoc_invoice_catalog_find($id,$bucket,$directories,archivedRead:true);
        }
    }
    if (!$row['current_recognition']) {
        if ($register!==null || $bundle!==null || $support!==null || $closing!==null) {
            throw new ApiError('recognition_pending','Счёт переобрабатывается. Обновите карточку позже.',409);
        }
        $item=diadoc_invoice_catalog_item($row,$inn,$name)+diadoc_invoice_presentation_files($row);
        $message=$row['recognition_finished'] ? 'Документ не распознан как счёт. Проверьте оригинал.'
            : 'Счёт переобрабатывается. Сверка пока недоступна.';
        $comparison=['state'=>'review','lines'=>[],'messages'=>[$message],
            'fullyMatched'=>false,'hasDifference'=>false,'canPost'=>false];
        if (($_GET['rates']??null)==='1') json_response(['comparison'=>$comparison]);
        $item['recognitionMessage']=$message;
        $item['rateComparison']=$comparison;
        json_response($bucket==='terminals' ? $item : ['document'=>$item]);
    }
    if ($closing!==null) {
        if (!diadoc_incoming_invoice_updated_rules()) throw new ApiError('not_found','Закрывающий документ не найден.',404);
        diadoc_invoice_late_support_send($row,$bucket,$closing,is_string($_GET['version']??null) ? $_GET['version'] : '',
            is_string($_GET['closingVersion']??null) ? $_GET['closingVersion'] : '',$download);
    }
    if ($registerReview!==null) {
        [$reviewItem]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,files:false);
        if ($inn===null || !$reviewItem['archive'] || !$reviewItem['needsRegister']) {
            throw new ApiError('not_found','Реестр на проверке не найден.',404);
        }
    }
    if ($support!==null) diadoc_invoice_support_send($row,$bucket,(int)$support,
        is_string($_GET['version']??null) ? $_GET['version'] : null,$download,
        $supportDocument===null ? null : (int)$supportDocument,$supportVersion,$registerReview!==null);
    if ($register!==null || $bundle!==null) {
        [$related]=diadoc_invoice_catalog_register($row,$inn);
        if ($candidate!==null) $related=diadoc_register_review_candidate($row,$inn,$bucket,(int)$candidate,$choiceVersion);
        $version=is_string($_GET['version']??null) ? $_GET['version'] : '';
        if (!hash_equals($row['archive_version'],$version)) throw new ApiError('archive_changed','Архив обновился. Откройте карточку заново.',409);
        $registerVersion=is_string($_GET['registerVersion']??null) ? $_GET['registerVersion'] : '';
        if ($related && !hash_equals($related['archive_version'],$registerVersion)) {
            throw new ApiError('archive_changed','Архив реестра обновился. Откройте карточку заново.',409);
        }
        if ($bundle!==null) {
            if (!$related && array_key_exists('registerVersion',$_GET)) {
                throw new ApiError('not_found','Связанный реестр не найден.',404);
            }
            $supportFiles=diadoc_invoice_support_files($row);
            $versions=array_map('diadoc_invoice_support_file_version',$supportFiles);
            if (diadoc_invoice_support_revision($versions)!==$supportRevision) {
                throw new ApiError('archive_changed','Архив приложения обновился. Откройте карточку заново.',409);
            }
            if (!$related && !$supportFiles) throw new ApiError('not_found','Связанные приложения не найдены.',404);
            diadoc_invoice_bundle_download($row,$related,$supportFiles);
        }
        if (!$related) throw new ApiError('not_found','Связанный реестр не найден.',404);
        $index=(int)$related['archive_member'];
        if ($download) diadoc_invoice_connection_download($related,$index,$registerVersion);
        $downloadUrl=app_url_path('/api/diadoc-invoices?'.http_build_query(['tab'=>$bucket,$key=>$id,'register'=>1,'download'=>1,
            'version'=>$version,'registerVersion'=>$registerVersion]));
        if ($candidate!==null) $downloadUrl.='&'.http_build_query(['candidate'=>$candidate,'choiceVersion'=>$choiceVersion]);
        diadoc_invoice_presentation_send($related,$bucket,$index,$registerVersion,$downloadUrl);
    }
    $ratesOnly=$bucket!=='unclassified' && ($_GET['rates']??null)==='1';
    [$item,$reading]=diadoc_invoice_catalog_detail($row,$inn,$name,$bucket,$directories,!$ratesOnly);
    if (!$ratesOnly && $registry && (!empty($item['needsRegister']) || !empty($row['resolved_register'][0]['employee_choice']))
        && diadoc_register_editable($row,$bucket)) diadoc_register_review_card($item,$row,$inn,$bucket);
    if ($workingInbox) unset($item['bundleUrl'],$item['bundleLabel'],$item['rawArchive']);
    $registerDifference=null;
    if ($bucket!=='unclassified' && ($ratesOnly || ($_GET['comparison']??null)==='1')) {
        $saved=diadoc_rate_receipts([$id])[$id]??null;
        $table=workspace_table('vyvoz');
        [$comparison,$rates,$originalVerified,$registerDifference]=diadoc_invoice_catalog_rate_comparison(
            $row,$item,$reading,$bucket,$directories,$table,$saved);
        $workflow=diadoc_invoice_workflow_record($row);
        $carrierObserver=$bucket==='carriers' && !diadoc_rate_full_archive_allowed()
            && (workspace_role_matrix_can('diadoc.inbox.carriers.all') || diadoc_invoice_workflow_all_approval_allowed())
            && (!diadoc_rate_carrier_allowed($inn,$directories[0],diadoc_rate_carrier_scope($table,true))
                || (diadoc_rate_senior_carrier_inbox($bucket,true) && !diadoc_invoice_workflow_carrier_escalated($workflow)));
        if ($row['approved_bucket']!==null && diadoc_invoice_workflow_storage_ready()
            && (diadoc_invoice_approval_current($row,$bucket,$inn)
                || ($registry && ($workflow['state']??null)==='recheck_required')
                || diadoc_invoice_workflow_can_view_revocation($row,$bucket,$inn,$workflow,$registry))) {
            $item['workflow']=diadoc_invoice_workflow_view($row,$item,$comparison,$rates,$workflow,
                diadoc_invoice_workflow_documents($row,$item),$originalVerified);
            $canPostAccepted=diadoc_invoice_workflow_can_post($workflow,$row,$item,$comparison,$rates);
            $automatic=diadoc_incoming_invoice_updated_rules() && !empty($workflow['decision_package']);
            if (!$saved && !$automatic && $item['workflow']['state']==='accepted' && !$canPostAccepted) {
                $item['workflow']['needsRecheck']=true;
                $item['workflow']['blockReason']='Сверка изменилась после согласования. Проверьте суммы и рейсы ниже. После исправления данных обновите сверку. Разнести счёт можно, когда данные совпадут с согласованным расчётом.';
            }
            $comparison['canPost']=$comparison['canPost'] && $canPostAccepted && !$automatic;
        }
        if (diadoc_rate_read_only($bucket) || $carrierObserver) {
            $comparison['canPost']=false;
            $seniorApproval=diadoc_invoice_workflow_all_approval_allowed();
            if (!$seniorApproval) $comparison['readOnly']=true;
            if (isset($item['workflow'])) {
                $item['workflow']['actions']=$seniorApproval
                    ? array_values(array_intersect($item['workflow']['actions'],['approve'])) : [];
                $item['workflow']['revocationDocuments']=[];
            }
        }
        unset($comparison['identity']);
        if ($registry) {
            $comparison['canPost']=false;
            $approved=diadoc_invoice_approval_current($row,$bucket,$inn);
            $canApprove=diadoc_invoice_approval_can_transfer($row,$inn,$item['archive'],$saved,$approved)
                && !in_array(DIADOC_RATE_CONFLICTING_ORIGINAL,$comparison['messages'],true)
                && (!diadoc_incoming_invoice_updated_rules() || ($originalVerified && diadoc_invoice_transferable_comparison($comparison)));
            $hidden=$canApprove && diadoc_invoice_approval_hidden($row);
            $reviewReason=$approved && !$saved && diadoc_incoming_invoice_updated_rules()
                ? diadoc_invoice_approval_blocked_review($comparison,$originalVerified,$workflow) : null;
            $item['approval']=['approved'=>$approved,'hidden'=>$hidden,
                'revision'=>$canApprove && !$hidden ? diadoc_invoice_transfer_revision(
                    diadoc_invoice_approval_revision($row,$bucket,$inn),$row['recall_generation']) : null,
                'recallRevision'=>($reviewReason!==null || ($approved && !$saved && diadoc_invoice_recall_enabled()
                    && !diadoc_invoice_workflow_locks_transfer($workflow))) ? diadoc_invoice_recall_revision($row) : null,
                'reviewReason'=>$reviewReason];
            if (!$canApprove && $saved===null && diadoc_incoming_invoice_updated_rules()
                && diadoc_invoice_recalled_for_review($row)
                && ($reviewStatus=diadoc_invoice_recalled_review_status($comparison,$originalVerified))!==null) {
                $reason=$reviewStatus['nextStep'];
                // The comparison table already shows register totals, old-period amounts and the breakdown hint.
                $shownWithTotals=in_array($reason,[DIADOC_INCOMING_INVOICE_SERVICE_BREAKDOWN,
                    diadoc_rate_trip_status(['state'=>'old_period']).' · '.DIADOC_INCOMING_INVOICE_SERVICE_BREAKDOWN],true);
                $comparison['messages']=[$reviewStatus['status'].'.'.($shownWithTotals ? '' : ' '.$reason),
                    ...array_values(array_diff($comparison['messages'],[$reason]))];
            }
        }
        if ($saved!==null && diadoc_incoming_invoice_updated_rules()) {
            $comparison['tripPayments']=diadoc_incoming_invoice_visible_payments($row,$saved,$table);
        }
        if (!$ratesOnly) $comparison['fullyMatched']=diadoc_rate_fully_matched($comparison);
        if (isset($originals['revocationPending'][$id])) {
            $comparison['messages']=array_map(static fn(string $message): string=>$message===DIADOC_RATE_CONFLICTING_ORIGINAL
                ? DIADOC_RATE_REVOCATION_PENDING : $message,$comparison['messages']);
        }
        if ($ratesOnly) json_response(['comparison'=>$comparison]+array_intersect_key($item,['workflow'=>true]));
        $item['rateComparison']=$comparison;
        if (!$carrierObserver && diadoc_invoice_summary_manage_allowed($bucket) && $row['archive_version']!==null) {
            $mark=wquery('SELECT value FROM workspace_meta WHERE `key`=?',
                [DIADOC_INVOICE_SUMMARY_HIDDEN_PREFIX.$id])->fetchColumn();
            $revoked=!empty($row['revoked']);
            if ($mark===wjson($row['archive_version'])) $item['summaryAction']='restore';
            elseif (!$saved && !diadoc_invoice_summary_workflow_blocks_archive($workflow,$revoked)
                && diadoc_invoice_summary_can_hide($item,$reading,$revoked)) {
                $item['summaryAction']=$revoked ? 'hide-revoked' : 'hide';
            }
        }
    } elseif ($bucket==='carriers') {
        $registerDifference=diadoc_rate_pending_register_difference($item,$row,$reading,false);
    }
    if ($registerDifference!==null) {
        $register=$registerDifference['register'];
        $item['previews'][]=diadoc_invoice_support_preview($row,$bucket,$register['index'],
            diadoc_invoice_support_pending_register_name($register),'XLSX');
    }
    json_response($bucket==='terminals' ? $item : ['document'=>$item]);
}
