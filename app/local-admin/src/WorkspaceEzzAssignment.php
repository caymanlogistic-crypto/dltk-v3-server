<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceEzzCarrierReply.php';
require_once __DIR__.'/WorkspaceEzzDiadoc.php';
require_once __DIR__.'/DiadocArchive.php';

function workspace_ezz_dispatch(string $driver,string $tractor,?string $trailer): array {
    return ['driver'=>vitrine_catalog_key($driver),'tractor'=>workspace_fleet_plate_key($tractor),
        'trailer'=>$trailer===null ? null : workspace_fleet_plate_key($trailer)];
}

function workspace_ezz_trip_dispatch(array $trip): array {
    $values=workspace_ezz_trip_dispatch_values($trip);
    return workspace_ezz_dispatch($values['driver'],$values['tractor'],$values['trailer']);
}

function workspace_ezz_trip_dispatch_values(array $trip): array {
    $values=$trip['values'];
    [$tractor,$trailer]=array_pad(explode('/',(string)($values['O']??''),2),2,'');
    return ['driver'=>trim((string)($values['P']??'')),'tractor'=>trim($tractor),'trailer'=>trim($trailer)];
}

function workspace_ezz_archive_title(ZipArchive $zip,array $entities,string $id): ?string {
    foreach ($entities as $index=>$entity) {
        if (($entity['EntityId']??null)!==$id) continue;
        $prefix=sprintf('%03d-',$index+1);
        for ($i=0;$i<$zip->numFiles;$i++) {
            $stat=$zip->statIndex($i);
            if (!str_starts_with($stat['name']??'',$prefix)) continue;
            $content=($stat['size']??0)>0 && $stat['size']<=2_000_000 ? $zip->getFromIndex($i) : false;
            return is_string($content) ? $content : null;
        }
        break;
    }
    return null;
}

function workspace_ezz_archive_read_t1(array $source,callable $read): ?array {
    if (!is_string($source['archive_version']??null) || !preg_match('/^[0-9a-f]{64}$/D',$source['archive_version'])
        || !class_exists(ZipArchive::class)) return null;
    $path=diadoc_archive_path($source['box_id'],$source['message_id'],$source['archive_version']);
    $zip=new ZipArchive();
    if (!is_file($path) || $zip->open($path,ZipArchive::RDONLY)!==true) return null;
    try {
        $manifest=$zip->statName('diadoc-message.json');
        if (!$manifest || $manifest['size']>8_000_000) return null;
        $message=json_decode((string)$zip->getFromName('diadoc-message.json'),true);
        $entities=$message['Entities']??null;
        $recipient=integration_diadoc_id($message['ToBoxId']??null);
        if (!is_array($entities) || $recipient===null
            || integration_diadoc_id($message['FromBoxId']??null)!==$source['box_id']
            || integration_diadoc_id($message['MessageId']??null)!==$source['message_id']) return null;
        $title=null;
        foreach ($entities as $entity) {
            if (($entity['EntityType']??null)==='Attachment'
                && empty($entity['ParentEntityId']) && integration_diadoc_id($entity['EntityId']??null)===$source['entity_id']) {
                $title=$entity;
                break;
            }
        }
        if ($title===null) return null;
        $titleId=$title['EntityId'];
        $senderSignature=array_filter($entities,static fn(array $entity): bool=>
            ($entity['EntityType']??'')==='Signature' && ($entity['ParentEntityId']??'')===$titleId
            && empty($entity['IsApprovementSignature'])
            && integration_diadoc_id($entity['SignerBoxId']??null)===$source['box_id']);
        if (!$senderSignature) return null;
        $xml=workspace_ezz_archive_title($zip,$entities,$titleId);
        if ($xml===null) return null;
        $root=workspace_ezz_reply_xml($xml);
        if ($root->getName()!=='Файл' || count($root->Документ)!==1 || (string)$root->Документ['КНД']!=='1110361'
            || count($root->Документ->СодИнфГО??[])!==1
            || !str_starts_with((string)$root['ИдФайл'],'ON_ZAKZVGO_')) return null;
        return $read($root,$xml,$message,$titleId,$zip);
    } catch (ApiError|IntegrationServiceError) {
        return null;
    } finally {
        $zip->close();
    }
}

function workspace_ezz_archive_assignment(array $source,?string &$carrierSignatureId=null,?array &$carrierReply=null): ?array {
    $carrierSignatureId=null;
    $carrierReply=null;
    return workspace_ezz_archive_read_t1($source,static function(SimpleXMLElement $root,string $xml,array $message,
        string $titleId,ZipArchive $zip) use ($source,&$carrierSignatureId,&$carrierReply): ?array {
        $parties=$root->Документ->СодИнфГО->СвПрв->ИдСв;
        if (count($parties??[])!==1) return null;
        $identities=$parties->children();
        if (count($identities)!==1) return null;
        $identity=$identities[0];
        $inn=(string)($identity['ИННЮЛ']??$identity['ИННФЛ']??$identity['ИНН']??'');
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) return null;
        $assignment=['inn'=>$inn,'dispatch'=>null,'titleXmlDigest'=>hash('sha256',$xml)];
        if (($message['MessageType']??null)==='Letter' && empty($message['IsDraft'])) {
            $assignment['recipientBoxId']=integration_diadoc_id($message['ToBoxId']??null);
        }
        if ($source['state']!=='accepted' || empty($source['reply_confirmed'])) return $assignment;
        $reply=workspace_ezz_diadoc_reply_entity($message,$titleId,(string)$message['ToBoxId']);
        if ($reply===null || count($reply['carrierSignatureIds'])!==1) return $assignment;
        if (isset($source['reply_title_id'])
            && integration_diadoc_id($reply['EntityId'])!==integration_diadoc_id($source['reply_title_id'])) return $assignment;
        $xml=workspace_ezz_archive_title($zip,$message['Entities'],$reply['EntityId']);
        if ($xml===null) return $assignment;
        $parsed=workspace_ezz_reply_parse($xml,(string)$root['ИдФайл']);
        if ($parsed['state']==='accepted') {
            $carrierReply=$parsed;
            $signature=$reply['carrierSignatureIds'][0];
            $carrierSignatureId=is_string($signature) ? $signature : null;
            $assignment['dispatch']=workspace_ezz_dispatch($parsed['name'],$parsed['tractor'],$parsed['trailer']);
            $assignment['dispatchValues']=['driver'=>$parsed['name'],'tractor'=>$parsed['tractor'],'trailer'=>$parsed['trailer']];
        }
        return $assignment;
    });
}

function workspace_ezz_assignment_differences(array $current,array $previous): ?array {
    if ($current['inn']!=='' && !empty($previous['inn'])) {
        if ($current['inn']!==$previous['inn']) return ['carrier'];
    } elseif (!empty($current['carrierId']) && !empty($previous['carrierId'])) {
        if ($current['carrierId']!==$previous['carrierId']) return ['carrier'];
    } else {
        return null;
    }
    $dispatch=$previous['dispatch']??[];
    $differences=[];
    foreach (['driver','tractor','trailer'] as $field) {
        $value=$dispatch[$field]??null;
        $known=$value!==null && (!empty($previous['fromTrip']) || $field==='trailer' || $value!=='');
        if ($known && $value!==$current['dispatch'][$field]) $differences[]=$field;
    }
    return $differences;
}

function workspace_ezz_assignment_match(array $current,?array $previous): ?bool {
    $differences=$previous ? workspace_ezz_assignment_differences($current,$previous) : null;
    if ($differences===null) return null;
    if ($differences) return false;
    $dispatch=$previous['dispatch']??[];
    return !empty($previous['fromTrip']) || (!empty($dispatch['driver']) && !empty($dispatch['tractor'])
        && isset($dispatch['trailer'])) ? true : null;
}

function workspace_ezz_candidate_key(array $candidate): string {
    return implode(':',array_map(static fn($id): string=>integration_diadoc_id($id)??'',
        [$candidate['box'],$candidate['message'],$candidate['entity']]));
}

function workspace_ezz_local_title_links(?string $box=null): array {
    $links=[];
    foreach (wquery("SELECT record_id,box_id AS box,message_id AS message,entity_id AS entity
        FROM trip_ezz_documents WHERE message_id IS NOT NULL AND entity_id IS NOT NULL
        UNION ALL
        SELECT record_id,reference_json->>'$.boxId',reference_json->>'$.messageId',reference_json->>'$.entityId'
        FROM trip_ezz_transitions WHERE state IN ('sent','accepted','rejected')") as $row) {
        $sender=integration_diadoc_id($row['box']);
        if ($sender===null || ($box!==null && $sender!==$box) || integration_diadoc_id($row['message'])===null
            || integration_diadoc_id($row['entity'])===null) continue;
        $links[workspace_ezz_candidate_key($row)][(int)$row['record_id']]=true;
    }
    return $links;
}

function workspace_ezz_linked_trip_ids(array $links): array {
    $ids=[];
    foreach ($links as $linked) $ids+=$linked;
    return $ids;
}

function workspace_ezz_historical_archive_owners(array $archives): array {
    $owners=[];
    foreach ($archives as $id=>$archive) {
        $documentId=(int)($archive['documentId']??0);
        if ($documentId) $owners[$documentId][]=(int)$id;
    }
    return $owners;
}

function workspace_ezz_historical_evidence_id(array $evidence): int {
    return (int)($evidence['historicalCandidate']['documentId']??$evidence['blockedHistoricalArchiveId']??0);
}

function workspace_ezz_archive_title_identity(array $current,array $archive,array $candidate): bool {
    $documentId=(int)($archive['documentId']??0);
    $digest=$archive['xmlDigest']??null;
    return $documentId && $digest && !empty($archive['shipmentDate']) && !empty($archive['container'])
        && (int)($archive['carrierId']??0)===$current['carrierId'] && (int)($candidate['documentId']??0)===$documentId
        && ($candidate['shipmentDate']??null)===$archive['shipmentDate'] && ($candidate['container']??null)===$archive['container']
        && ($candidate['assignment']['titleXmlDigest']??null)===$digest;
}

function workspace_ezz_verified_archive_titles(array $current,array $archive,array $candidates): array {
    if (($archive['status']??null)!=='accepted') return [];
    return array_filter($candidates,static fn(array $candidate): bool=>$candidate['status']==='accepted'
        && workspace_ezz_archive_title_identity($current,$archive,$candidate));
}

function workspace_ezz_verified_sent_title(array $current,array $archive,array $candidate): bool {
    return ($archive['status']??null)==='sent' && in_array($candidate['status'],['sent','accepted'],true)
        && workspace_ezz_archive_title_identity($current,$archive,$candidate)
        && $current['inn']!=='' && $current['inn']===($candidate['assignment']['inn']??null)
        && !empty($candidate['assignment']['recipientBoxId']) && !empty($candidate['issuedAt']);
}

function workspace_ezz_verified_archive_match(array $current,array $archive,array $candidates): ?array {
    $matched=array_filter(workspace_ezz_verified_archive_titles($current,$archive,$candidates),
        static fn(array $candidate): bool=>workspace_ezz_assignment_match($current,$candidate['assignment'])===true);
    return count($matched)===1 ? reset($matched) : null;
}

function workspace_ezz_historical_candidate_is_current(array $candidate,bool $checkRecipient=false): bool {
    $status=$candidate['status'];
    if ($status!=='accepted' && !($status==='sent' && $checkRecipient)) return false;
    $recipientCondition=$checkRecipient ? " AND t.event_ticks>0
        AND LOWER(REPLACE(SUBSTRING_INDEX(a.payload->>'$.CounteragentBoxId','@',1),'-',''))=?" : '';
    $parameters=[$candidate['documentId'],$candidate['box'],$candidate['message'],$candidate['entity'],$status,
        $status==='accepted' ? 1 : 0,$candidate['archiveVersion']];
    if ($checkRecipient) $parameters[]=$candidate['assignment']['recipientBoxId'];
    return (bool)wquery("SELECT 1 FROM diadoc_documents a
        JOIN transport_ezz_documents t ON t.box_id=a.box_id AND t.message_id=a.message_id AND t.entity_id=a.entity_id
        JOIN diadoc_messages m ON m.box_id=a.box_id AND m.message_id=a.message_id
        WHERE a.id=? AND a.box_id=? AND a.message_id=? AND a.entity_id=?
            AND a.document_type='LogisticsOrderRequest' AND a.document_direction='Outbound' AND t.state=? AND t.reply_confirmed=?
            AND m.archive_version=? AND m.pending=0$recipientCondition",$parameters)->fetchColumn();
}

function workspace_ezz_assignment_resolve(array $current,array $candidates): array {
    $matching=[];
    $stale=[];
    $unknown=[];
    foreach ($candidates as $key=>$candidate) {
        $fit=workspace_ezz_assignment_match($current,$candidate['assignment']??null);
        if ($fit===true) $matching[$key]=$candidate;
        elseif ($fit===false) $stale[$key]=$candidate;
        else $unknown[$key]=$candidate;
    }
    $currentOwn=array_filter($matching,static fn(array $candidate): bool=>$candidate['status']==='accepted'
        && !empty($candidate['own']) && empty($candidate['superseded']) && empty($candidate['assignment']['fromTrip']));
    if (count($currentOwn)===1) return ['current'=>reset($currentOwn)];
    if (count($matching)===1 && !$unknown) return ['current'=>reset($matching)];
    if ($matching || ($stale && $unknown)) return ['review'=>true];
    return $stale && !$unknown ? ['replacement'=>$stale] : [];
}
