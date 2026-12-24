<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceEzzArchiveFields.php';

function workspace_ezz_archive_sources(): array {
    return workspace_client_catalog_metadata('ezz_verified_archive_v1');
}

function workspace_ezz_archived_trips(array $ids,?array &$parallel=null): array {
    $historical=array_intersect_key(workspace_ezz_archive_sources()['trips']??[],array_fill_keys($ids,true));
    if (!$ids || !workspace_ezz_synced_status_available()) return $historical;
    $synced=[];
    foreach (array_chunk($ids,500) as $batch) {
        $marks=implode(',',array_fill(0,count($batch),'?'));
        foreach (wquery("SELECT s.record_id,s.evidence,d.state,d.box_id,d.message_id,d.entity_id,
            d.pending_json IS NOT NULL OR d.send_pending_json IS NOT NULL AS pending,
            r.values_json->>'$.F' AS trip_day,r.values_json->>'$.H' AS trip_container
            FROM trip_ezz_synced_status s JOIN records r ON r.id=s.record_id AND r.archived=FALSE
            LEFT JOIN trip_ezz_documents d ON d.record_id=s.record_id
            WHERE s.evidence IS NOT NULL AND s.record_id IN ($marks)",$batch) as $row) {
            $evidence=json_decode($row['evidence'],true,flags:JSON_THROW_ON_ERROR);
            if (workspace_ezz_historical_evidence_id($evidence)) unset($historical[$row['record_id']]);
            if ($row['state']==='draft') {
                if ($parallel===null) continue;
            } elseif ($row['pending'] || $row['state']!==null) continue;
            if (workspace_trip_date_key($row['trip_day'])!==$evidence['shipmentDate']
                || strtoupper(preg_replace('/\s+/','',(string)$row['trip_container']))!==$evidence['container']) continue;
            if ($row['state']==='draft') {
                $external=array_map('workspace_ezz_archive_guid',[$evidence['box']??null,$evidence['message']??null,$evidence['entity']??null]);
                $own=array_map('workspace_ezz_archive_guid',[$row['box_id'],$row['message_id'],$row['entity_id']]);
                if (!in_array(null,$external,true) && $external!==$own && !in_array($evidence['status'],['draft','needs_review','observed'],true)) {
                    $parallel[(int)$row['record_id']]=$evidence;
                }
                continue;
            }

            $old=$historical[$row['record_id']]??null;
            if ($old!==null) {
                if (empty($evidence['documentId']) || $evidence['documentId']!==(int)($old['documentId']??0)
                    || in_array($evidence['status'],['draft','observed'],true)) continue;
                $evidence=array_replace($old,['status'=>$evidence['status'],'externalSync'=>true,
                    'statusObservedAt'=>$evidence['observedAt']]);
            }
            $synced[(int)$row['record_id']]=$evidence;
        }
    }
    return $synced+$historical;
}

function workspace_ezz_synced_status_available(): bool {
    static $exists;
    return $exists??=(bool)wquery("SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_ezz_synced_status'")->fetchColumn();
}

function workspace_ezz_synced_own_statuses(array $ids): array {
    if (!$ids || !workspace_ezz_synced_status_available()) return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    return array_column(wquery("SELECT d.record_id,s.state FROM trip_ezz_documents d
        JOIN transport_ezz_documents s ON
            s.box_id=LOWER(REPLACE(d.box_id,'-','')) AND
            s.message_id=LOWER(REPLACE(d.message_id,'-','')) AND s.entity_id=LOWER(REPLACE(d.entity_id,'-',''))
        JOIN transport_status_cursors c ON c.provider='diadoc' AND c.box_id=s.box_id AND c.synced_through IS NOT NULL
        WHERE d.record_id IN ($marks) AND d.state IN ('sent','accepted','rejected')
            AND d.pending_json IS NULL AND d.send_pending_json IS NULL AND s.event_ticks>0
            AND (s.state IN ('annulled','revocation_pending')
                OR d.state='sent' AND (s.state IN ('rejected','accepted_partial','signature_error')
                    OR s.state='accepted' AND s.reply_confirmed))",
        $ids)->fetchAll(),'state','record_id');
}

function workspace_ezz_archive_status(array $archive): string {
    $status=$archive['status']??null;
    $allowed=['sent','accepted','rejected'];
    if (!empty($archive['externalSync'])) array_push($allowed,'draft','annulled','needs_review','observed',
        'accepted_partial','signature_error','revocation_pending');
    return in_array($status,$allowed,true) ? $status : 'archived';
}

function workspace_ezz_archive_signing_time(array $archive,?callable $request=null): ?string {
    $box=integration_diadoc_id($archive['box']??null);
    $message=integration_diadoc_id($archive['message']??null);
    $entity=integration_diadoc_id($archive['entity']??null);
    $version=$archive['archiveVersion']??null;
    if (($archive['status']??null)!=='accepted' || !$box || !$message || !$entity
        || !is_string($version) || !preg_match('/^[0-9a-f]{64}$/D',$version)) return null;
    workspace_ezz_archive_assignment(['box_id'=>$box,'message_id'=>$message,'entity_id'=>$entity,
        'archive_version'=>$version,'state'=>'accepted','reply_confirmed'=>true],$signatureId);
    $signatureId=workspace_ezz_archive_guid($signatureId);
    if ($signatureId===null) return null;
    $path=private_dir().'/ezz-signing-time-'.hash('sha256',implode(':',[$box,$message,$entity,$version,$signatureId]));
    $read=static fn()=>json_decode((string)@file_get_contents($path.'.json',false,null,0,1024),true);
    $cached=$read();
    if (!empty($cached['signedAt']) || ($cached['retryAt']??0)>time()) return $cached['signedAt']??null;

    $access='';
    try {
        if ($request===null) {
            if (workspace_ezz_fixture_enabled()) return null;
            $entry=integrations_read()[INTEGRATION_DIADOC_PROVIDER];
            if (!$entry['enabled'] || ($access=integration_diadoc_cached_access($entry))===null) return null;
            $request=static fn(string $token,string $endpoint,array $params): array=>
                integration_diadoc_request($token,$endpoint,$params,timeout:3);
        }
        $lock=@fopen($path.'.lock','c');
        if ($lock===false) return null;
        try {
            if (!@chmod($path.'.lock',0600) || !flock($lock,LOCK_EX|LOCK_NB)) return null;
            $cached=$read();
            if (!empty($cached['signedAt']) || ($cached['retryAt']??0)>time()) return $cached['signedAt']??null;
            $signedAt=utc_iso(workspace_ezz_diadoc_signing_time($access,
                workspace_ezz_archive_guid($box),workspace_ezz_archive_guid($message),['carrierSignatureIds'=>[$signatureId]],$request));
            integrations_write_private($path.'.json',wjson(['signedAt'=>$signedAt,'retryAt'=>time()+300]));
            return $signedAt;
        } finally {
            fclose($lock);
        }
    } catch (ApiError $error) {
        if ($error->publicCode!=='integration_storage') throw $error;
        return null;
    }
}

function workspace_ezz_duplicate_match(string $candidate,string $number,?string $container): ?string {
    $candidate=trim($candidate);
    if ($number!=='' && mb_strtolower($candidate)===mb_strtolower($number)) return 'number';
    if ($container && preg_match('/^'.preg_quote($container,'/').'(?:[_-][0-9]+)?$/iD',$candidate)) return 'container';
    return null;
}

function workspace_ezz_duplicate(array $trip,string $number,array $sender,array $refusedKeys=[]): ?string {
    $number=trim($number);
    if (mb_strlen($number)>WORKSPACE_EZZ_NUMBER_LENGTH || preg_match('/[\x00-\x1F\x7F]/u',$number)) $number='';
    $container=vitrine_container_input((string)($trip['values']['H']??''));
    $senderBox=workspace_ezz_archive_guid($sender['boxId']??null);
    if ($senderBox===null || ($number==='' && !$container)) return null;
    return workspace_ezz_match_numbers(workspace_ezz_existing_number_candidates($trip,$senderBox,$number,$container??''),
        $number,$container,$refusedKeys);
}

function workspace_ezz_match_numbers(iterable $existing,string $number,?string $container,array $refusedKeys=[]): ?string {
    $refused=array_fill_keys($refusedKeys,true);
    $match=null;
    foreach ($existing as $candidate) {
        $found=workspace_ezz_duplicate_match((string)$candidate['number'],$number,$container);
        if ($found==='number') return $found;
        if ($found==='container' && $refused && isset($refused[workspace_ezz_candidate_key($candidate)])) continue;
        $match??=$found;
    }
    return $match;
}

function workspace_ezz_existing_number_candidates(array $trip,string $senderBox,string $number,string $container): iterable {
    $compactBox=str_replace('-','',$senderBox);
    $local=wquery("SELECT box_id AS box,message_id AS message,entity_id AS entity,
        COALESCE(payload_json->>'$.number',payload_json->>'$.data.number') AS number
        FROM trip_ezz_documents WHERE record_id<>? AND box_id IN (?,?) AND message_id IS NOT NULL AND state IS NOT NULL
        UNION ALL
        SELECT NULL,NULL,NULL,COALESCE(d.pending_json->>'$.number',d.pending_json->>'$.data.number') FROM trip_ezz_documents d
        JOIN trip_ezz_carrier_replies q USING (record_id) WHERE d.record_id<>? AND q.post_attempted=TRUE
        AND LOWER(COALESCE(d.pending_json->>'$.shipperBox',d.pending_json->>'$.data.shipperBox')) IN (?,?)",
        [(int)$trip['id'],$senderBox,$compactBox,(int)$trip['id'],$senderBox,$compactBox]);
    yield from $local;
    // The indexed number is truncated by sync. Confirm exact matches with the full number from the payload.
    $rows=wquery("SELECT box_id AS box,message_id AS message,entity_id AS entity,
        COALESCE(NULLIF(payload->>'$.DocumentNumber',''),document_number) AS number FROM diadoc_documents
        WHERE box_id=? AND document_type='LogisticsOrderRequest' AND document_direction='Outbound'
        AND (document_number IN (?,?) OR document_number LIKE ? ESCAPE '!' OR document_number LIKE ? ESCAPE '!')
        AND payload->>'$.FileName' LIKE 'ON!_ZAKZVGO!_%' ESCAPE '!'
        AND COALESCE(payload->>'$.RevocationStatus','RevocationStatusNone')='RevocationStatusNone'
        AND COALESCE(payload->>'$.IsDeleted','false')='false' AND COALESCE(payload->>'$.IsTest','false')='false'",
        [str_replace('-','',$senderBox),mb_substr($number,0,255),$container,
            $container==='' ? '' : $container.'!_%',$container==='' ? '' : $container.'-%']);
    yield from $rows;
}

function workspace_ezz_require_unissued(int $id,bool $forSending=false,array $selection=[]): void {
    if (!empty($selection['replacement']) || !empty($selection['mayReplace'])
        || (!$forSending && !empty($selection['draft']) && !empty($selection['review']))) return;
    if (!empty($selection['draft']) || isset($selection['archive']) || !empty($selection['review'])) {
        throw new ApiError('ezz_duplicate','Для этого рейса найдена действующая ЭЗЗ. Сверьте её с назначением рейса.',409);
    }
    $parallel=$forSending ? [] : null;
    if (isset(workspace_ezz_archived_trips([$id],$parallel)[$id])) {
        throw new ApiError('ezz_archived','На этот рейс уже оформлена ЭЗЗ. Откройте её статус для сведений об архивной заявке.',409);
    }
    if (isset($parallel[$id]) && $parallel[$id]['status']!=='annulled') {
        throw new ApiError('ezz_duplicate','Для этого рейса найдена действующая внешняя ЭЗЗ. Сверьте её с черновиком перед отправкой.',409);
    }
}

function workspace_ezz_archive_guid(mixed $value): ?string {
    if (!is_string($value)) return null;
    $value=strtolower(str_replace('-','',explode('@',$value,2)[0]));
    if (!preg_match('/^[0-9a-f]{32}$/D',$value)) return null;
    return implode('-', [substr($value,0,8),substr($value,8,4),substr($value,12,4),substr($value,16,4),substr($value,20)]);
}

function workspace_ezz_archive_carrier_documents(array $archiveCarriers): array {
    $ids=[];
    foreach ($archiveCarriers as $source) {
        foreach ($source['evidence']??[$source] as $evidence) {
            if (($id=(int)($evidence['documentId']??0))>0) $ids[$id]=true;
        }
    }
    if (!$ids) return [];
    $ids=array_keys($ids);
    $marks=implode(',',array_fill(0,count($ids),'?'));
    return array_column(wquery("SELECT d.id,d.box_id,d.message_id,d.payload,m.archive_version FROM diadoc_documents d
        JOIN diadoc_messages m USING (box_id,message_id) WHERE d.id IN ($marks)
        AND d.document_type='LogisticsOrderRequest' AND d.document_direction='Outbound' AND m.archive_version IS NOT NULL",
        $ids)->fetchAll(),null,'id');
}

function workspace_ezz_archive_carrier_document_valid(array $source,array $evidence,?array $document): bool {
    if (!$document || workspace_ezz_archive_guid($document['message_id'])!==($evidence['messageId']??null)
        || (isset($evidence['archiveVersion']) && $document['archive_version']!==$evidence['archiveVersion'])) return false;
    $payload=json_decode($document['payload'],true,flags:JSON_THROW_ON_ERROR);
    if (!empty($payload['IsDeleted']) || !empty($payload['IsTest']) || !empty($payload['IsDraft'])) return false;
    if (isset($source['recipientParticipant'])) {
        if (empty($evidence['archiveVersion']) || $document['archive_version']!==$evidence['archiveVersion']
            || workspace_ezz_archive_guid($payload['MessageId']??null)!==$evidence['messageId']
            || workspace_ezz_archive_guid($payload['CounteragentBoxId']??null)!==($source['boxId']??null)
            || ($payload['SenderSignatureStatus']??null)!=='SenderSignatureCheckedAndValid'
            || ($payload['RevocationStatus']??'RevocationStatusNone')!=='RevocationStatusNone'
            || workspace_ezz_archive_guid($document['box_id'])!==($source['senderBox']??null)
            || !preg_match('/^ON_ZAKZVGO_(2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155})_/iD',
                (string)($payload['FileName']??''),$parts)
            || strcasecmp($parts[1],$source['recipientParticipant'])!==0) return false;
    }
    $verifiedSender=false;
    $recipients=[];
    foreach ($payload['Participants']??[] as $item) {
        $party=$item['Participant']??[];
        $box=workspace_ezz_archive_guid($party['BoxId']??null);
        if (($party['Type']??'')==='Sender' && ($party['IsCurrentBox']??false)===true && $box!==null
            && $box===workspace_ezz_archive_guid($document['box_id'])) $verifiedSender=true;
        if (($party['Type']??'')==='Recipient') $recipients[]=$box;
    }
    return $verifiedSender && count($recipients)===1 && $recipients[0]!==null && $recipients[0]===($source['boxId']??null);
}

function workspace_ezz_archive_carrier(int $carrierId,array $data,array $archiveCarriers,?array $documents=null,string $carrierKpp=''): array {
    $source=$archiveCarriers[$carrierId]??null;
    if (!$source || ($source['inn']??null)!==$data['carrierInn'] || ($source['senderInn']??null)!==$data['shipperInn']) return [];
    $recipient=$source['recipientParticipant']??null;
    $evidence=$source['evidence']??[$source];
    if (!is_array($evidence) || !$evidence) return [];
    if ($recipient!==null && (!is_string($recipient) || $recipient==='' || count($evidence)!==2
        || count(array_unique(array_column($evidence,'messageId')))!==2
        || count(array_unique(array_column($evidence,'documentId')))!==2
        || workspace_ezz_archive_guid($data['shipperBox']??null)!==($source['senderBox']??null)
        || (($data['carrierBox']??'')!=='' && workspace_ezz_archive_guid($data['carrierBox'])!==($source['boxId']??null))
        || (($data['recipientParticipant']??'')!=='' && strcasecmp($data['recipientParticipant'],$recipient)!==0)
        || ($carrierKpp!=='' && !in_array($carrierKpp,$source['carrierKpps']??[],true)))) return [];
    $documents??=workspace_ezz_archive_carrier_documents([$source]);
    foreach ($evidence as $item) {
        if (!workspace_ezz_archive_carrier_document_valid($source,$item,$documents[$item['documentId']]??null)) return [];
    }
    $fields=['carrierBox'=>$source['boxId']];
    if (is_string($recipient) && preg_match('/^[A-Za-z0-9@.\-]{4,46}$/D',$recipient)) $fields['recipientParticipant']=$recipient;
    if (!empty($source['legalName'])) $fields['carrierName']=$source['legalName'];
    return $fields;
}

function workspace_ezz_ambiguous_detail(array $trip): array {
    return workspace_ezz_archived_detail($trip,[
        'status'=>'needs_review','externalSync'=>true,'verifiedAssignment'=>true,'number'=>'','date'=>'',
        'container'=>(string)($trip['values']['H']??''),'shipmentDate'=>workspace_trip_date_key($trip['values']['F']??null)]);
}

function workspace_ezz_archived_original(array $archive): ?array {
    if (empty($archive['documentId'])) return null;
    require_once __DIR__.'/WorkspaceDiadocPages.php';
    $record=diadoc_data_record((int)$archive['documentId'],'LogisticsOrderRequest');
    if (!$record || $record['document_direction']!=='Outbound' || !is_string($record['archive_version'])) return null;
    foreach (['box'=>'box_id','message'=>'message_id','entity'=>'entity_id'] as $name=>$column) {
        if (isset($archive[$name]) && integration_diadoc_id($archive[$name])!==$record[$column]) return null;
    }
    // Keep the exact projected snapshot if the mirror has already received a later patch.
    if (isset($archive['archiveVersion'])) $record['archive_version']=$archive['archiveVersion'];
    if (!is_string($record['archive_version']) || !preg_match('/^[0-9a-f]{64}$/D',$record['archive_version'])) return null;
    return $record;
}

function workspace_ezz_archive_original_history(array $archive,array $original,string $status): array {
    $payload=json_decode($original['payload'],true);
    $ticks=filter_var($payload['SendTimestampTicks']??null,FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>621355968000000000,'max_range'=>3155378975999999999]]);
    $issuedAt=$archive['issuedAt']??($ticks===false ? null : gmdate(DATE_ATOM,intdiv($ticks-621355968000000000,10000000)));
    $history=[['revision'=>1,'state'=>'sent','title'=>'Т1','label'=>'Заказ-заявка отправлена','reason'=>'','observedAt'=>$issuedAt]];
    if (in_array($status,['accepted','rejected','accepted_partial'],true)) {
        $event=['revision'=>2,'state'=>$status,'title'=>'Т2','label'=>$status==='accepted' ? 'Подписана' : workspace_ezz_status_label($status),'reason'=>'',
            'observedAt'=>$archive['statusObservedAt']??$archive['observedAt']??null];
        if ($status==='accepted') {
            $event['signedAt']=workspace_ezz_archive_signing_time(array_replace($archive,['status'=>$status,
                'box'=>$original['box_id'],'message'=>$original['message_id'],'entity'=>$original['entity_id'],
                'archiveVersion'=>$original['archive_version']]));
        } elseif ($status==='accepted_partial') {
            $event['signedAt']=null;
        }
        $history[]=$event;
    }
    return $history;
}

function workspace_ezz_archived_detail(array $trip,array $archive): array {
    $status=workspace_ezz_archive_status($archive);
    $discrepancy=$archive['discrepancy']??[];
    $table=workspace_table('vyvoz');
    $fields=['number'=>$archive['number'],'date'=>$archive['date'],'points'=>[]];
    $assignedCarrier=trim(workspace_string($trip['values']['S']??''));
    if ($status==='accepted' && !empty($archive['verifiedAssignment']) && $assignedCarrier!==''
        && workspace_can('field','S','view',$table['id'])) {
        $fields['carrierName']=$assignedCarrier;
    }
    $original=workspace_ezz_archived_original($archive);
    $snapshot=$original ? workspace_ezz_archive_read_t1($original,static function(SimpleXMLElement $root,string $xml,array $message) use ($archive): ?array {
        $digest=$archive['xmlDigest']??$archive['assignment']['titleXmlDigest']??null;
        if ($digest!==null && $digest!==hash('sha256',$xml)) return null;
        return workspace_ezz_archive_title_fields($root,$message);
    }) : null;
    if ($snapshot!==null) $fields=workspace_ezz_archive_visible_fields($table,$snapshot)+$fields;
    if ($snapshot!==null && in_array($status,['sent','accepted','rejected','accepted_partial'],true)) {
        $history=workspace_ezz_archive_original_history($archive,$original,$status);
    } else {
        $history=[];
        if (!empty($archive['observedAt'])) {
            $reply=in_array($status,['accepted','accepted_partial'],true);
            $observed=['revision'=>1,'state'=>$status,'title'=>$reply ? 'Т2' : 'Т1',
                'label'=>workspace_ezz_status_label($status),'reason'=>'',
                'observedAt'=>$reply ? ($archive['statusObservedAt']??$archive['observedAt']) : $archive['observedAt']];
            if ($reply) $observed['signedAt']=null;
            $history[]=$observed;
        }
    }
    $url=null;
    if ($original && in_array('superadmin',workspace_current_role_codes(),true)
        && is_readable(diadoc_archive_path($original['box_id'],$original['message_id'],$original['archive_version']))) {
        $url=app_url_path('/diadoc-data/archive?'.http_build_query(['tab'=>'all','id'=>$archive['documentId']]));
    }
    $changed=(isset($archive['carrierId']) && (int)$trip['carrier_id']!==$archive['carrierId'])
        || trim((string)($trip['values']['H']??''))!==$archive['container']
        || workspace_trip_date_key($trip['values']['F']??null)!==$archive['shipmentDate'];
    $displayStatus=$discrepancy ? 'discrepancy' : $status;
    if ($discrepancy) {
        $comparison=workspace_ezz_discrepancy_comparison($trip,$archive,$discrepancy,(int)$table['id']);
        $history=workspace_ezz_history_discrepancy($history,$comparison,$archive['observedAt']??null,$snapshot!==null ? [] : $archive);
    }
    return ['recordId'=>(int)$trip['id'],'rowNumber'=>(int)$trip['row_num'],'state'=>'archived',
        'label'=>workspace_ezz_status_caption($displayStatus,$discrepancy),'statusCode'=>$displayStatus,
        'statusColor'=>workspace_ezz_status_color($displayStatus),'editable'=>false,'revision'=>0,
        'reason'=>$changed ? 'Сверьте архивную заявку с текущими данными рейса' : '',
        'sourceMessage'=>!empty($archive['externalSync']) ? 'Контур.Диадок'
            : ($url ? '' : 'Оригинал можно запросить у администратора ЭДО.'),
        'planDate'=>$archive['shipmentDate'],'container'=>$archive['container'],
        'fields'=>workspace_ezz_field_definitions($fields),'data'=>$fields,'errors'=>(object)[],
        'history'=>$history,'providerUrl'=>$url,'reference'=>null];
}
