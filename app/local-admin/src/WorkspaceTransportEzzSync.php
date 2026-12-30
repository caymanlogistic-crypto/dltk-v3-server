<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocSync.php';
require_once __DIR__.'/WorkspaceTripDates.php';
require_once __DIR__.'/WorkspaceEzzAssignment.php';
require_once __DIR__.'/WorkspaceFlightStatusGrid.php';
require_once __DIR__.'/WorkspaceUnloadPoints.php';

const TRANSPORT_STATUS_EZZ_TYPE='LogisticsOrderRequest';
const TRANSPORT_STATUS_EZZ_CATCHUP_BUDGET=25_000_000_000;

function transport_status_ezz_container(string $number): ?string {
    preg_match_all('/(?<![A-Z0-9])[A-Z]{4}[ \t]*[0-9]{7}(?![A-Z0-9])/D',strtoupper($number),$matches);
    $keys=array_unique(array_map(static fn(string $value): string=>str_replace([" ","\t"],'',$value),$matches[0]));
    return count($keys)===1 ? reset($keys) : null;
}

function transport_status_ezz_day(mixed $value): ?string {
    if (!is_string($value) || $value==='') return null;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:T.*)?$/D',$value,$date)) {
        return workspace_trip_date_key($date[1]);
    }
    return workspace_trip_date_key($value);
}

function transport_status_ezz_state(array $event): ?array {
    $document=$event['Document']??[];
    $info=$document['DocumentInfo']??[];
    if (!$info || !isset($info['FullVersion']['TypeNamedId'],$info['DocumentDirection'])) {
        throw new RuntimeException('Diadoc event lacks the requested document state');
    }
    if (($info['FullVersion']['TypeNamedId']??null)!==TRANSPORT_STATUS_EZZ_TYPE
        || ($info['DocumentDirection']??null)!=='Outbound' || !empty($info['LetterInfo']['IsTest'])) return null;
    $ids=$document['DocumentId']??$event['DocumentId']??[];
    $message=integration_diadoc_id($ids['MessageId']??null);
    $entity=integration_diadoc_id($ids['EntityId']??null);
    $ticks=filter_var($event['Timestamp']['Ticks']??null,FILTER_VALIDATE_INT);
    if (!$message || !$entity || !$ticks || $ticks<621355968000000000) {
        throw new RuntimeException('Invalid Diadoc event identity or timestamp');
    }
    $meta=array_column($info['Metadata']??[],'Value','Key');
    $number=trim((string)($meta['DocumentNumber']??''));
    $flow=$document['Docflow']??[];
    $recipient=$flow['RecipientResponse']['ResponseStatus']??null;
    $draft=($info['MessageType']??'')==='Draft';
    $revocation=$flow['Revocation']['RevocationStatus']??null;
    $state=match (true) {
        !empty($info['IsDeleted']) || $draft && (!empty($info['DraftInfo']['IsRecycled'])
            || !empty($info['DraftInfo']['TransformedToLetterIds'])) => 'removed',
        $draft => 'draft',
        $revocation==='RevocationAccepted' => 'annulled',
        in_array($revocation,['RevocationIsRequestedByMe','RequestsMyRevocation'],true) => 'revocation_pending',
        $recipient==='RecipientSignatureRequestRejected' => 'rejected',
        $recipient==='WithRecipientSignature' => 'accepted',
        $recipient==='WithRecipientPartiallySignature' => 'accepted_partial',
        $recipient==='InvalidRecipientSignature' => 'signature_error',
        !empty($flow['SenderTitle']['SentAt']) => 'sent',
        default => 'observed',
    };
    $replyConfirmed=false;
    foreach ($flow['OuterDocflowEntities']??[] as $outer) {
        if (($outer['DocflowNamedId']??null)!=='KlMt') continue;
        foreach ($outer['StatusEntities']??[] as $record) {
            $status=$record['Status']??[];
            if (($status['NamedId']??null)==='4000211050' && ($status['Type']??null)==='Success') $replyConfirmed=true;
        }
    }
    return ['message'=>$message,'entity'=>$entity,'number'=>mb_substr($number,0,255),'replyConfirmed'=>$replyConfirmed,
        'container'=>transport_status_ezz_container($number),'day'=>transport_status_ezz_day(
            $meta['TransportationDate']??$meta['DocumentDate']??null),'state'=>$state,'ticks'=>$ticks,
        'observed'=>gmdate('Y-m-d H:i:s',intdiv($ticks-621355968000000000,10000000))];
}

function transport_status_ezz_store(string $box,array $state): void {
    wquery('INSERT INTO transport_ezz_documents
        (box_id,message_id,entity_id,container_number,document_day,document_number,state,reply_confirmed,event_ticks,observed_at)
        VALUES (?,?,?,?,?,?,?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE
        container_number=IF(fresh.event_ticks>=transport_ezz_documents.event_ticks AND fresh.document_number<>\'\',
            fresh.container_number,transport_ezz_documents.container_number),
        document_day=IF(fresh.event_ticks>=transport_ezz_documents.event_ticks,
            COALESCE(fresh.document_day,transport_ezz_documents.document_day),transport_ezz_documents.document_day),
        document_number=IF(fresh.event_ticks>=transport_ezz_documents.event_ticks AND fresh.document_number<>\'\',
            fresh.document_number,transport_ezz_documents.document_number),
        state=IF(fresh.event_ticks>=transport_ezz_documents.event_ticks,fresh.state,transport_ezz_documents.state),
        reply_confirmed=IF(fresh.event_ticks>=transport_ezz_documents.event_ticks,
            fresh.reply_confirmed OR transport_ezz_documents.reply_confirmed,transport_ezz_documents.reply_confirmed),
        observed_at=IF(fresh.event_ticks>=transport_ezz_documents.event_ticks,fresh.observed_at,transport_ezz_documents.observed_at),
        event_ticks=GREATEST(fresh.event_ticks,transport_ezz_documents.event_ticks)',
        [$box,$state['message'],$state['entity'],$state['container'],$state['day'],$state['number'],$state['state'],(int)($state['replyConfirmed']??false),$state['ticks'],$state['observed']]);
}

function transport_status_ezz_seed(string $box,string $begin): void {
    $batch=wquery("SELECT message_id,entity_id,document_number,document_date,payload
        FROM diadoc_documents WHERE box_id=? AND document_type=? AND document_direction='Outbound'
        AND document_date>=? ORDER BY document_date,id",[$box,TRANSPORT_STATUS_EZZ_TYPE,$begin]);
    foreach ($batch as $row) {
        $container=transport_status_ezz_container($row['document_number']);
        if ($container===null) continue;
        $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if (!empty($payload['IsTest']) || !empty($payload['IsDeleted'])) continue;
        $response=$payload['RecipientResponseStatus']??null;
        $revocation=$payload['RevocationStatus']??null;
        $code=match (true) {
            $revocation==='RevocationAccepted' => 'annulled',
            in_array($revocation,['RevocationIsRequestedByMe','RequestsMyRevocation'],true) => 'revocation_pending',
            $response==='RecipientSignatureRequestRejected' => 'rejected',
            $response==='WithRecipientSignature' => 'accepted',
            $response==='WithRecipientPartiallySignature' => 'accepted_partial',
            $response==='InvalidRecipientSignature' => 'signature_error',
            ($payload['SenderSignatureStatus']??null)==='SenderSignatureCheckedAndValid' => 'sent',
            default => 'observed',
        };
        transport_status_ezz_store($box,['message'=>$row['message_id'],'entity'=>$row['entity_id'],
            'number'=>$row['document_number'],'day'=>$row['document_date'],'container'=>$container,
            'state'=>$code,'ticks'=>0,'observed'=>$row['document_date'].' 00:00:00']);
    }
}

function transport_status_ezz_events(string $box,DateTimeImmutable $begin,?callable $request=null): array {
    $key=['diadoc',$box];
    $cursor=wquery("SELECT event_cursor,synced_through FROM transport_status_cursors WHERE provider=? AND box_id=?",$key)->fetch();
    if (!$cursor) {
        transport_status_ezz_seed($box,$begin->format('Y-m-d'));
        wquery('INSERT IGNORE INTO transport_status_cursors (provider,box_id,start_day) VALUES (?,?,?)',
            [...$key,$begin->format('Y-m-d')]);
    }
    $after=$cursor['event_cursor']??null;
    $catchingUp=empty($cursor['synced_through']);
    $limit=$catchingUp ? 500 : 100;
    $pages=$catchingUp ? 24 : 4;
    $started=hrtime(true);
    if ($request===null) {
        $access=integration_diadoc_access(true);
        $request=static fn(array $body): array=>integration_diadoc_request($access,'/V4/GetDocflowEvents',['boxId'=>$box],$body);
    }
    $count=0;
    $current=false;
    for ($page=0;$page<$pages;++$page) {
        $response=$request(['Filter'=>['FromTimestamp'=>['Ticks'=>diadoc_sync_ticks($begin)],'SortDirectionValue'=>'Ascending'],
            'AfterIndexKey'=>$after,'PopulateDocuments'=>true,'TypeNamedIds'=>[TRANSPORT_STATUS_EZZ_TYPE],
            'DocumentDirections'=>['Outbound'],'MessageTypes'=>['Letter','Draft'],'Limit'=>$limit]);
        $events=$response['Events']??null;
        if (!is_array($events) || !array_is_list($events)) throw new RuntimeException('Invalid Diadoc status page');
        if (!$events) {
            $current=true;
            break;
        }
        $next=$events[array_key_last($events)]['IndexKey']??null;
        if (!is_string($next) || $next==='' || $after===$next) throw new RuntimeException('Invalid Diadoc status cursor');
        // The enclosing provider worker locks the run. Only these private status tables participate in this transaction.
        $db=workspace_db();
        $db->beginTransaction();
        try {
            foreach ($events as $event) {
                if ($state=transport_status_ezz_state($event)) {
                    transport_status_ezz_store($box,$state);
                    ++$count;
                }
            }
            wquery('UPDATE transport_status_cursors SET event_cursor=? WHERE provider=? AND box_id=?',[$next,...$key]);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
        $after=$next;
        if (count($events)<$limit) {
            $current=true;
            break;
        }
        if ($catchingUp && hrtime(true)-$started>=TRANSPORT_STATUS_EZZ_CATCHUP_BUDGET) break;
    }
    return ['count'=>$count,'current'=>$current];
}

function transport_status_ezz_candidate(array $document,?array $assignment): array {
    $ticks=filter_var($document['send_ticks']??null,FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>621355968000000000,'max_range'=>3155378975999999999]]);
    return ['status'=>$document['state'],'shipmentDate'=>$document['trip']['day'],
        'issuedAt'=>$ticks===false ? null : gmdate(DATE_ATOM,intdiv($ticks-621355968000000000,10000000)),
        'number'=>$document['document_number'],'date'=>$document['document_day'],'container'=>$document['container_number'],
        'observedAt'=>gmdate(DATE_ATOM,strtotime($document['observed_at'].' UTC')),
        'documentId'=>(int)($document['archive_id']??0),'externalSync'=>true,'verifiedAssignment'=>true,
        'message'=>$document['message_id'],'entity'=>$document['entity_id'],'box'=>$document['box_id'],
        'archiveVersion'=>$document['archive_version'],'assignment'=>$assignment];
}

function transport_status_ezz_unload_route(?string $stored,int $firstPoint): ?array {
    if ($firstPoint<=0) return null;
    if ($stored===null) return [[$firstPoint,false]];
    $points=json_decode($stored);
    if (!is_array($points) || !$points) return null;
    $route=[];
    foreach ($points as $point) {
        $id=workspace_trip_unload_point_id($point->pointId??null);
        $redirected=$point->redirected??null;
        if ($id===null || !is_bool($redirected)) return null;
        $route[]=[$id,$redirected];
    }
    return $route[0][0]===$firstPoint ? $route : null;
}

function transport_status_ezz_without_archived_duplicates(array $eligible,array $linkedTrips,array $historical,array $guarded): array {
    $active=array_filter($eligible,static fn(array $trip): bool=>empty($trip['archived']));
    if (count($active)!==1) return $eligible;
    $activeTrip=reset($active);
    $shipmentKey=$activeTrip['shipmentKey']??null;
    if ($shipmentKey===null) return $eligible;
    // An archive with independent document evidence may be a separate shipment.
    return array_filter($eligible,static fn(array $trip): bool=>empty($trip['archived'])
        || ($trip['shipmentKey']??null)!==$shipmentKey
        || isset($linkedTrips[$trip['id']]) || isset($historical[$trip['id']]) || isset($guarded[$trip['id']]));
}

function transport_status_ezz_matches(array $documents,array $trips,?callable $assignment=null,array $links=[],array $historical=[],
    array $guarded=[],array $cancelledTrips=[]): array {
    $matches=[];
    $archiveOwners=workspace_ezz_historical_archive_owners($historical);
    $linkedTrips=workspace_ezz_linked_trip_ids($links);
    // Keep verified historical titles on their original trips, even when those trips leave matching.
    $cancelledArchives=array_fill_keys(array_filter(array_column(array_intersect_key($historical,$cancelledTrips),'documentId')),true)
        +array_fill_keys(array_values(array_intersect_key($guarded,$cancelledTrips)),true);
    foreach ($documents as $doc) {
        $container=$doc['container_number'];
        if (!isset($trips[$container]) || !$doc['document_day'] || $doc['state']==='removed') continue;
        $bound=$links[implode(':',[$doc['box_id'],$doc['message_id'],$doc['entity_id']??''])]??[];
        if (!$bound && isset($cancelledArchives[(int)($doc['archive_id']??0)])) continue;
        $eligible=[];
        foreach ($trips[$container] as $trip) {
            if (isset($cancelledTrips[$trip['id']])) continue;
            if ($bound ? isset($bound[$trip['id']])
                : abs(strtotime($trip['day'].' UTC')-strtotime($doc['document_day'].' UTC'))<=7*86400) $eligible[]=$trip;
        }
        if (!$bound && count($eligible)>1 && empty($archiveOwners[(int)($doc['archive_id']??0)])) {
            $eligible=transport_status_ezz_without_archived_duplicates($eligible,$linkedTrips,$historical,$guarded);
        }
        foreach ($eligible as $trip) {
            $matches[$trip['id']][]=$doc+['trip'=>$trip,'bound'=>(bool)$bound,'ambiguous'=>count($bound ?: $eligible)!==1];
        }
    }
    $resolved=[];
    foreach ($matches as $id=>$versions) {
        $issued=array_values(array_filter($versions,static fn(array $doc): bool=>!in_array($doc['state'],['draft','annulled'],true)));
        $drafts=array_values(array_filter($versions,static fn(array $doc): bool=>$doc['state']==='draft'));
        $preferred=$issued ?: ($drafts ?: $versions);
        $doc=$preferred[0];
        $trip=$doc['trip'];
        $conflict=count($preferred)!==1 || $doc['ambiguous'];
        $resolved[$id]=['status'=>$conflict ? 'needs_review' : $doc['state'],'shipmentDate'=>$trip['day'],
            'number'=>$conflict ? '' : $doc['document_number'],'date'=>$doc['document_day'],'container'=>$doc['container_number'],
            'observedAt'=>gmdate(DATE_ATOM,strtotime($doc['observed_at'].' UTC')),
            'documentId'=>$conflict ? 0 : (int)($doc['archive_id']??0),'externalSync'=>true,
            'message'=>$conflict ? null : $doc['message_id'],'entity'=>$conflict ? null : ($doc['entity_id']??null),'box'=>$doc['box_id']];
        $exact=array_filter($issued,static fn(array $candidate): bool=>$candidate['bound'] && !$candidate['ambiguous']
            && $candidate['state']==='accepted' && !empty($candidate['reply_confirmed']));
        $conflictingLink=array_filter($issued,static fn(array $candidate): bool=>$candidate['bound'] && $candidate['ambiguous']);
        if ($assignment===null || !$issued || $conflictingLink) continue;
        $archive=$historical[$id]??[];
        $archiveId=(int)($archive['documentId']??0);
        $archiveStatus=$archive['status']??null;
        $ambiguous=in_array(true,array_column($issued,'ambiguous'),true);
        $guardedId=$guarded[$id]??0;
        $mappedSent=$archiveStatus==='sent';
        $mappedSentCurrent=$mappedSent && $archiveId && !empty($archive['xmlDigest'])
            && ($archive['shipmentDate']??null)===$trip['day'] && ($archive['container']??null)===$doc['container_number'];
        $localSent=$mappedSent && array_filter($issued,static fn(array $candidate): bool=>
            $candidate['bound'] && !$candidate['ambiguous'] && $candidate['state']==='sent');
        $mappedAccepted=$mappedSentCurrent && !$conflict && (int)($doc['archive_id']??0)===$archiveId
            && $doc['state']==='accepted' && !empty($doc['reply_confirmed'])
            && ($assignment($doc)['titleXmlDigest']??null)===$archive['xmlDigest'];
        $strictSent=$mappedSentCurrent && (!$mappedAccepted || $guardedId);
        if (!$exact && ($conflict || $guardedId || $strictSent) && ($archiveOwners[$archiveId]??[])===[(int)$id]
            && !isset($linkedTrips[$id]) && empty($trip['archived']) && in_array($archiveStatus,['accepted','sent'],true)
            && !empty($archive['xmlDigest']) && ($archive['shipmentDate']??null)===$trip['day']
            && ($archive['container']??null)===$doc['container_number']) {
            $verified=array_filter($issued,static fn(array $candidate): bool=>(int)($candidate['archive_id']??0)===$archiveId
                && !$candidate['bound'] && ($candidate['state']==='accepted' && !empty($candidate['reply_confirmed'])
                    && (!$mappedSent || $strictSent)
                || $mappedSent && $candidate['state']==='sent' && empty($candidate['reply_confirmed'])));
            if (count($verified)===1) {
                $title=reset($verified);
                $parsed=$assignment($title);
                $candidate=transport_status_ezz_candidate($title,$parsed);
                $hasRecipient=!empty($parsed['recipientBoxId'])
                    && $parsed['recipientBoxId']===integration_diadoc_id($title['recipient_box']??null);
                if (($parsed['titleXmlDigest']??null)===$archive['xmlDigest']
                    && ($candidate['status']==='sent' || isset($parsed['dispatch']))
                    && (!$mappedSent || $hasRecipient && !empty($candidate['issuedAt']))) {
                    $resolved[$id]['historicalCandidate']=$candidate;
                    if ($ambiguous || !$conflict || $mappedSent) {
                        $resolved[$id]=array_replace($resolved[$id],['status'=>'needs_review','number'=>'','documentId'=>0,
                            'message'=>null,'entity'=>null]);
                        continue;
                    }
                }
            }
        }
        if (!$exact && !$localSent && !isset($resolved[$id]['historicalCandidate'])) {
            $sharedArchive=array_filter($issued,static fn(array $candidate): bool=>!$candidate['bound']
                && count($archiveOwners[(int)($candidate['archive_id']??0)]??[])>1);
            if ($guardedId || $sharedArchive || ($strictSent && !isset($linkedTrips[$id]))) {
                $resolved[$id]=array_replace($resolved[$id],['status'=>'needs_review','number'=>'','documentId'=>0,
                    'message'=>null,'entity'=>null,'blockedHistoricalArchiveId'=>$guardedId
                        ?: ($sharedArchive ? (int)reset($sharedArchive)['archive_id'] : $archiveId)]);
                continue;
            }
        }
        if ($exact || !$ambiguous) {
            foreach ($issued as $candidate) {
                if ($guardedId && !isset($resolved[$id]['historicalCandidate'])
                    && (int)($candidate['archive_id']??0)===$guardedId && !$candidate['bound']) continue;
                $resolved[$id]['candidates'][]=transport_status_ezz_candidate($candidate,
                    $candidate['ambiguous'] ? null : $assignment($candidate));
            }
        }
    }
    return $resolved;
}

function transport_status_ezz_trip_links(string $box): array {
    return workspace_ezz_local_title_links($box);
}

function transport_status_ezz_project(string $box): int {
    return workspace_transaction(static function()use($box): int {
        $table=wquery("SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE")->fetchColumn();
        if (!$table) throw new RuntimeException('Live Avtovyvoz table unavailable');
        $trips=[];
        $activeTrips=[];
        $inactiveTrips=[];
        $cancelledTrips=[];
        foreach (wquery("SELECT r.id,r.archived,r.values_json->>'$.F' AS day,r.values_json->>'$.G' AS trip_time,
            r.values_json->>'$.H' AS container,r.values_json->>'$.K' AS unload_text,
            r.values_json->'$.tripUnloadPoints' AS unload_points,s.entry_id AS carrier_id,b.entry_id AS client_id,
            e.entry_id AS loading_id,k.entry_id AS unloading_id,trip_status.name AS trip_status_name,
            LOWER(TRIM(COALESCE(c.name,r.values_json->>'$.S','')))='авто клиента' AS client_transport
            FROM records r LEFT JOIN record_references s ON s.record_id=r.id AND s.field_key='S'
            LEFT JOIN record_references b ON b.record_id=r.id AND b.field_key='B'
            LEFT JOIN record_references e ON e.record_id=r.id AND e.field_key='E'
            LEFT JOIN record_references k ON k.record_id=r.id AND k.field_key='K'
            LEFT JOIN catalog_entries c ON c.id=s.entry_id
            LEFT JOIN cell_versions status_cell ON status_cell.record_id=r.id AND status_cell.field_key='A' AND status_cell.active=TRUE
            LEFT JOIN catalog_entries trip_status ON trip_status.id=status_cell.status_id AND trip_status.active=TRUE
            WHERE r.table_id=?",[$table]) as $row) {
            $id=(int)$row['id'];
            $cancelled=workspace_trip_cancelled_name((string)$row['trip_status_name']);
            // Protected evidence remains available if an inactive trip returns to matching.
            if ($row['archived'] || $cancelled) $inactiveTrips[$id]=true;
            if ($cancelled) $cancelledTrips[$id]=true;
            if ($row['client_transport'] || $cancelled) continue;
            if (!$row['archived']) $activeTrips[$id]=true;
            $container=transport_status_ezz_container((string)$row['container']);
            $day=workspace_trip_date_key($row['day']);
            if (!$container || !$day) continue;
            $time=trim((string)$row['trip_time']);
            $references=[(int)$row['client_id'],(int)$row['carrier_id'],(int)$row['loading_id']];
            $unloadRoute=transport_status_ezz_unload_route($row['unload_points']??null,(int)$row['unloading_id']);
            // Legacy rows may hold further address text outside the structured route.
            $unloadText=mb_strtolower(trim((string)($row['unload_text']??'')));
            $shipmentKey=$time!=='' && min($references)>0 && $unloadRoute!==null
                ? [$day,$time,$references,$unloadRoute,$unloadText] : null;
            $trips[$container][]=['id'=>$id,'day'=>$day,'archived'=>(bool)$row['archived'],'shipmentKey'=>$shipmentKey];
        }
        $current=array_column(wquery('SELECT record_id,evidence FROM trip_ezz_synced_status WHERE evidence IS NOT NULL')->fetchAll(),
            'evidence','record_id');
        $historical=workspace_ezz_archive_sources()['trips']??[];
        $pendingArchives=array_fill_keys(array_column(array_filter($historical,static fn(array $archive): bool=>
            ($archive['status']??null)==='sent'),'documentId'),true);
        $guarded=[];
        $assignments=[];
        foreach ($current as $id=>$encoded) {
            $evidence=json_decode($encoded,true);
            $documentId=workspace_ezz_historical_evidence_id($evidence);
            if ($documentId) $guarded[$id]=$documentId;
            $candidates=$evidence['candidates']??[];
            if (isset($evidence['historicalCandidate'])) $candidates[]=$evidence['historicalCandidate'];
            foreach ($candidates as $candidate) {
                if (empty($candidate['archiveVersion']) || empty($candidate['assignment'])
                    || (isset($pendingArchives[$candidate['documentId']]) && empty($candidate['assignment']['recipientBoxId']))
                    || ($candidate['status']==='accepted'
                        && !isset($candidate['assignment']['dispatchValues'],$candidate['assignment']['titleXmlDigest']))) continue;
                $assignments[workspace_ezz_candidate_key($candidate).':'.$candidate['archiveVersion'].':'.$candidate['status']]
                    =$candidate['assignment'];
            }
        }
        $docs=wquery("SELECT d.*,a.id AS archive_id,m.archive_version,a.payload->>'$.SendTimestampTicks' AS send_ticks,
            a.payload->>'$.CounteragentBoxId' AS recipient_box
            FROM transport_ezz_documents d
            LEFT JOIN diadoc_documents a ON a.box_id=d.box_id AND a.message_id=d.message_id AND a.entity_id=d.entity_id
                AND a.document_type='LogisticsOrderRequest' AND a.document_direction='Outbound'
            LEFT JOIN diadoc_messages m ON m.box_id=a.box_id AND m.message_id=a.message_id AND m.pending=0
            WHERE d.box_id=? AND d.container_number IS NOT NULL AND d.state<>'removed'",[$box])->fetchAll();
        $all=transport_status_ezz_matches($docs,$trips,static function(array $candidate) use (&$assignments): ?array {
            $key=implode(':',[$candidate['box_id'],$candidate['message_id'],$candidate['entity_id'],
                $candidate['archive_version'],$candidate['state']]);
            return $assignments[$key]??=workspace_ezz_archive_assignment($candidate);
        },workspace_ezz_local_title_links(),$historical,$guarded,$cancelledTrips);
        $all=array_diff_key($all,$inactiveTrips);
        $inactiveProofs=array_intersect_key($guarded,$inactiveTrips);
        foreach (array_intersect_key($guarded,$activeTrips) as $id=>$documentId) {
            if (isset($all[$id]['historicalCandidate'])) continue;
            // The old historical status must not return if the verified candidate disappeared.
            if (!isset($all[$id])) {
                $previous=json_decode($current[$id],true);
                $all[$id]=array_replace($previous,['status'=>'needs_review','number'=>'','documentId'=>0,'message'=>null,'entity'=>null]);
                unset($all[$id]['historicalCandidate'],$all[$id]['candidates']);
            }
            $all[$id]['blockedHistoricalArchiveId']=$documentId;
        }
        $count=0;
        foreach ($all as $id=>$evidence) {
            $existing=json_decode($current[$id]??'null',true);
            if ($existing==$evidence) continue;
            wquery('INSERT INTO trip_ezz_synced_status (record_id,evidence) VALUES (?,?) AS fresh
                ON DUPLICATE KEY UPDATE evidence=fresh.evidence',[$id,wjson($evidence)]);
            ++$count;
        }
        foreach (array_chunk(array_keys(array_diff_key($current,$all,$inactiveProofs)),250) as $ids) {
            wquery('UPDATE trip_ezz_synced_status SET evidence=NULL WHERE record_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids);
            $count+=count($ids);
        }
        wquery("UPDATE transport_status_cursors SET synced_through=UTC_TIMESTAMP(6)
            WHERE provider='diadoc' AND box_id=?",[$box]);
        return $count;
    });
}
