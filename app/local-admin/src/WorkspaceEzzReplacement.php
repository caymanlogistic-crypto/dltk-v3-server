<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceEzzAssignment.php';
require_once __DIR__.'/WorkspaceEzzReconciliation.php';

function workspace_ezz_replacement_number(string $container,array $existing): string {
    $occupied=array_fill_keys(array_map(static fn(string $number): string=>mb_strtolower(trim($number)),$existing),true);
    $prefix=mb_strtolower($container).'_';
    for ($index=1; ; ++$index) {
        $suffix=str_pad((string)$index,5,'0',STR_PAD_LEFT);
        if (!isset($occupied[$prefix.$suffix])) return $container.'_'.$suffix;
    }
}

function workspace_ezz_replacement_form_number(array $trip,array $fields,?array $saved,array $previous,array $refusedKeys=[],?string $removedNumber=null): array {
    $container=trim((string)($trip['values']['H']??''));
    $container=vitrine_container_input($container) ?: $container;
    $sender=workspace_ezz_archive_guid($fields['shipperBox']);
    $number=$fields['number'];
    $stamp=$saved['source']??[];
    $existing=$previous;
    if ($sender!==null) array_push($existing,...workspace_ezz_existing_number_candidates($trip,$sender,$number,$container));
    $duplicate=workspace_ezz_match_numbers($existing,$number,$container,$refusedKeys);
    $automatic=!$saved || $number==='' || (array_key_exists('replacementNumber',$stamp)
        ? $number===$stamp['replacementNumber']
        : ($number===($stamp['planDefaults']['number']??null)
            || preg_match('/^'.preg_quote($container,'/').'_[0-9]{14}$/iD',$number)));
    if ($automatic && (!$saved || $number==='' || $duplicate==='number')) {
        $occupied=array_column($existing,'number');
        if ($removedNumber) $occupied[]=$removedNumber;
        $number=workspace_ezz_replacement_number($container,array_map('strval',$occupied));
        $duplicate=workspace_ezz_match_numbers($existing,$number,$container,$refusedKeys);
    }
    return [$number,$duplicate,$automatic ? $number : null];
}

function workspace_ezz_trip_documents(array $trips,?array &$accepted=null): array {
    $result=[];
    $trips=array_column($trips,null,'id');
    if (!$trips) return $result;
    $synced=workspace_ezz_synced_status_available();
    $historical=workspace_ezz_archive_sources()['trips']??[];
    $archiveOwners=null;
    $localTitleLinks=null;
    $linkedTrips=null;
    $verifiedHistorical=static function(int $id,array $candidate,bool $checkRecipient=false)
        use (&$archiveOwners,&$historical,&$localTitleLinks,&$linkedTrips): bool {
        $archiveOwners??=workspace_ezz_historical_archive_owners($historical);
        if (($archiveOwners[(int)$candidate['documentId']]??[])!==[$id]) return false;
        $localTitleLinks??=workspace_ezz_local_title_links();
        $linkedTrips??=workspace_ezz_linked_trip_ids($localTitleLinks);
        return !isset($linkedTrips[$id]) && !isset($localTitleLinks[workspace_ezz_candidate_key($candidate)])
            && workspace_ezz_historical_candidate_is_current($candidate,$checkRecipient);
    };
    $evidence=$synced ? 's.evidence' : 'NULL';
    $syncJoin=$synced ? 'LEFT JOIN trip_ezz_synced_status s ON s.record_id=r.id' : '';
    foreach (array_chunk(array_keys($trips),500) as $ids) {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $ownStatuses=workspace_ezz_synced_own_statuses($ids);
        foreach (wquery("SELECT d.record_id,d.revision,d.state,d.box_id,d.message_id,d.entity_id,
            d.pending_json IS NOT NULL OR d.send_pending_json IS NOT NULL AS pending,
            d.payload_json->>'$.carrierInn' AS own_inn,d.payload_json->>'$.number' AS own_number,
            d.payload_json->'$._ezzSource.carrier' AS own_carrier,
            d.payload_json->'$._ezzSource.dispatch' AS own_dispatch,
            COALESCE(d.pending_json->'$._ezzSource.replacement',d.payload_json->'$._ezzSource.replacement') AS replacing,
            q.transport_details,r.id,m.value->>'$.B' AS carrier_inn,$evidence AS evidence
            FROM records r LEFT JOIN trip_ezz_documents d ON d.record_id=r.id
            LEFT JOIN trip_ezz_carrier_replies q ON q.record_id=d.record_id AND q.title_id=d.title_id
            LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
            LEFT JOIN workspace_meta m ON m.`key`=CONCAT('carrier_details_',ref.entry_id)
            $syncJoin WHERE r.id IN ($marks)",$ids) as $row) {
            $id=(int)$row['id'];
            $trip=$trips[$id];
            $previous=json_decode($row['evidence']??'null',true);
            $editingDraft=$row['pending'] || $row['state']==='draft';
            $day=workspace_trip_date_key($trip['values']['F']??null);
            $container=strtoupper(preg_replace('/\s+/','',(string)($trip['values']['H']??'')));
            if ($previous && ($previous['shipmentDate']!==$day || $previous['container']!==$container)) {
                if (!$editingDraft && $row['state']===null && workspace_ezz_historical_evidence_id($previous)) {
                    $result[$id]=['review'=>true,'draft'=>false];
                    continue;
                }
                $previous=null;
            }
            $current=['carrierId'=>(int)$trip['carrier_id'],'inn'=>(string)$row['carrier_inn'],
                'dispatch'=>workspace_ezz_trip_dispatch($trip)];
            $archive=$historical[$id]??[];
            $mappedSent=($archive['status']??null)==='sent';
            if ($mappedSent && !empty($archive['xmlDigest']) && ($archive['shipmentDate']??null)===$day
                && ($archive['container']??null)===$container && !$editingDraft && $row['state']===null
                && !workspace_ezz_historical_evidence_id($previous??[])) {
                // Before the new projection, preserve an exact already-confirmed reply to this same title.
                $confirmed=array_filter($previous['candidates']??[],static fn(array $candidate): bool=>
                    $candidate['status']==='accepted' && isset($candidate['assignment']['dispatch'])
                    && workspace_ezz_archive_title_identity($current,$archive,$candidate));
                if (count($confirmed)!==1 || !$verifiedHistorical($id,reset($confirmed))) {
                    $result[$id]=['review'=>true];
                    continue;
                }
                $previous['candidates']=$confirmed;
            }
            $onlyHistorical=($previous['status']??null)==='needs_review' && empty($previous['candidates']);
            if ($onlyHistorical && (!$mappedSent || $editingDraft || $row['state']===null)) {
                $result[$id]=['review'=>true,'draft'=>$editingDraft];
                $candidate=$previous['historicalCandidate']??null;
                if ($candidate!==null && !$editingDraft && $row['state']===null) {
                    $verified=$mappedSent ? workspace_ezz_verified_sent_title($current,$archive,$candidate)
                        : (bool)workspace_ezz_verified_archive_titles($current,$archive,[$candidate]);
                    if ($verified && $verifiedHistorical($id,$candidate,$mappedSent)) {
                        if ($candidate['status']==='sent') {
                            if (!workspace_ezz_historical_sent_changed($id,$candidate['issuedAt'])) $result[$id]=['archive'=>$candidate];
                        } elseif (workspace_ezz_assignment_match($current,$candidate['assignment'])===true) {
                            $result[$id]=['archive'=>$candidate];
                        } else {
                            $result[$id]=workspace_ezz_historical_discrepancy($trip,$current,$candidate)??$result[$id];
                        }
                        if ($accepted!==null && isset($result[$id]['archive'])) $accepted[$id]=$candidate;
                    }
                }
                continue;
            }
            $candidates=[];
            foreach ($previous['candidates']??[] as $candidate) {
                $candidates[workspace_ezz_candidate_key($candidate)]=$candidate;
            }
            $own=in_array($row['state'],['sent','accepted','rejected'],true);
            if (in_array($ownStatuses[$id]??null,['annulled','revocation_pending'],true)) $own=false;
            $reference=['box'=>$row['box_id'],'message'=>$row['message_id'],'entity'=>$row['entity_id']];
            if ($own) {
                $key=workspace_ezz_candidate_key($reference);
                $details=json_decode($row['transport_details']??'null',true);
                $signed=$details['dispatch']??null;
                $issuedDispatch=json_decode($row['own_dispatch']??'null',true);
                $savedDispatch=$row['state']==='sent' ? $issuedDispatch : null;
                $assignment=['carrierId'=>(int)$row['own_carrier'],'inn'=>(string)$row['own_inn'],
                    'dispatch'=>$signed??$savedDispatch,'fromTrip'=>$signed===null && is_array($savedDispatch),
                    'dispatchValues'=>$details['dispatchValues']??null];
                if (!isset($candidates[$key])) {
                    $candidates[$key]=$reference+['status'=>$row['state'],'number'=>$row['own_number'],
                        'date'=>workspace_trip_date_key($trip['values']['F']??null),'shipmentDate'=>workspace_trip_date_key($trip['values']['F']??null),
                        'container'=>(string)($trip['values']['H']??''),'assignment'=>$assignment,'own'=>true,'verifiedAssignment'=>true];
                } else {
                    $candidates[$key]['own']=true;
                    if ($row['state']==='rejected' && $candidates[$key]['status']==='sent') {
                        $candidates[$key]['status']='rejected';
                    }
                    if (!$candidates[$key]['assignment'] || $signed!==null
                        || ($candidates[$key]['status']==='sent' && $assignment['fromTrip'])) {
                        $assignment['dispatchValues']??=$candidates[$key]['assignment']['dispatchValues']??null;
                        $candidates[$key]['assignment']=$assignment;
                    }
                }
                $candidates[$key]['issuedDispatch']=$issuedDispatch;
            }
            $replacement=json_decode($row['replacing']??'null',true);
            foreach ($replacement['previous']??[] as $candidate) {
                if (!empty($candidate['own']) && empty($candidate['externalSync'])) {
                    $candidates[workspace_ezz_candidate_key($candidate)]??=$candidate+['superseded'=>true];
                }
            }
            $knownRefusals=array_fill_keys($replacement['refused']??[],true);
            $activeCandidates=array_filter($candidates,static fn(array $candidate,string $key): bool=>
                !isset($knownRefusals[$key]) || !in_array($candidate['status'],['sent','rejected'],true),ARRAY_FILTER_USE_BOTH);
            $ownKey=workspace_ezz_candidate_key($reference);
            $refusals=array_filter($activeCandidates,static fn(array $candidate): bool=>$candidate['status']==='rejected');
            $legacy=(int)($archive['documentId']??0);
            $legacyCovered=!$legacy || in_array($legacy,array_column($candidates,'documentId'),true);
            if ($legacyCovered && isset($replacement['reviewScope']) && $row['state']!==null) {
                $priorCandidates=$activeCandidates;
                unset($priorCandidates[$ownKey]);
                if ($replacement['reviewScope']===workspace_ezz_review_scope($current,$day,$container,$priorCandidates)) {
                    $activeCandidates=array_intersect_key($activeCandidates,[$ownKey=>true]);
                }
            }
            if (!$editingDraft && $own && $row['state']==='rejected' && isset($refusals[$ownKey])
                && !in_array(null,array_map('workspace_ezz_archive_guid',$reference),true)
                && count($refusals)===count($activeCandidates) && $legacyCovered) {
                foreach ($replacement['previous']??[] as $candidate) {
                    $key=workspace_ezz_candidate_key($candidate);
                    if (isset($knownRefusals[$key]) && $candidate['status']==='rejected') $refusals[$key]=$candidate;
                }
                $keys=array_keys($refusals);
                sort($keys);
                $result[$id]=['repeat'=>true,'previous'=>array_values($refusals),'refused'=>$keys,
                    'token'=>hash('sha256',wjson(['repeat',$id,(int)$row['revision'],$current,$ownKey,$keys]))];
                continue;
            }
            $selection=workspace_ezz_assignment_resolve($current,$activeCandidates);
            if (!empty($selection['review']) && !$editingDraft && $row['state']===null) {
                $verified=workspace_ezz_verified_archive_match($current,$archive,$candidates);
                if ($verified!==null) $selection=['current'=>$verified];
            }
            if (!empty($selection['replacement'])) {
                $stale=$selection['replacement'];
                $activeOwn=array_filter($stale,static fn(array $candidate): bool=>!empty($candidate['own']) && empty($candidate['superseded']));
                $comparison=count($activeOwn)===1 ? array_key_first($activeOwn)
                    : (count($stale)===1 ? array_key_first($stale) : null);
                $check=$comparison!==null ? array_intersect_key($stale,[$comparison=>true]) : $stale;
                foreach ($check as $key=>$candidate) {
                    if (workspace_ezz_replacement_changed($trip,$current,$candidate)) continue;
                    $selection=$comparison===null ? ['review'=>true] : [];
                    if ($key===$comparison && $candidate['status']==='accepted') {
                        $differences=workspace_ezz_assignment_differences($current,$candidate['assignment'])??[];
                        if (in_array('carrier',$differences,true)) {
                            $selection=['review'=>true];
                        } elseif ($differences) {
                            $selection=['discrepancy'=>$differences,'comparison'=>$candidate];
                            if (empty($candidate['own']) || !empty($candidate['superseded'])) {
                                $selection['archive']=$candidate+['discrepancy'=>$differences];
                            }
                        }
                    }
                    break;
                }
            }
            if (!empty($selection['review']) && !$editingDraft && $row['state']===null) {
                $candidate=$previous['historicalCandidate']??null;
                if ($candidate!==null) {
                    if (workspace_ezz_verified_archive_titles($current,$archive,[$candidate])
                        && $verifiedHistorical($id,$candidate)) {
                        $selection=workspace_ezz_historical_discrepancy($trip,$current,$candidate)??$selection;
                    }
                }
            }
            if ($own && !$previous && !$selection) continue;
            if ((!empty($selection['review']) || count($activeCandidates)>1)
                && !$editingDraft && $legacyCovered && !$knownRefusals
                && !in_array($ownStatuses[$id]??null,['annulled','revocation_pending'],true)
                && ($row['state']===null || $own) && $activeCandidates) {
                if ($own && isset($activeCandidates[$ownKey]) && empty($activeCandidates[$ownKey]['issuedAt'])) {
                    $activeCandidates[$ownKey]['issuedAt']=workspace_ezz_review_issued_at($id,$ownKey);
                }
                $reviewScope=workspace_ezz_review_scope($current,$day,$container,$activeCandidates);
                $latest=workspace_ezz_latest_active($activeCandidates,$day,$container);
                $result[$id]=['review'=>true,'current'=>$current,'previous'=>$activeCandidates,
                    'scope'=>$reviewScope,'token'=>hash('sha256',wjson(['review',$id,$reviewScope,(int)$row['revision']]))];
                if ($latest) {
                    $result[$id]+=['active'=>$latest,'archive'=>$latest];
                    if ($latest['status']==='accepted') {
                        $different=workspace_ezz_assignment_differences($current,$latest['assignment'])??[];
                        if ($different) $result[$id]['discrepancy']=$different;
                        elseif ($accepted!==null && workspace_ezz_assignment_match($current,$latest['assignment'])===true) {
                            $accepted[$id]=$latest;
                        }
                    }
                }
                continue;
            }
            if ($editingDraft || ($row['state']===null && $knownRefusals)) {
                if ($replacement) {
                    $result[$id]=['draft'=>true,'mayReplace'=>(isset($selection['replacement']) || !$activeCandidates)
                        && $legacyCovered];
                    if ($knownRefusals) $result[$id]+=['refused'=>$replacement['refused'],'previous'=>$replacement['previous']];
                } elseif (!empty($selection['review']) || isset($selection['current']) || isset($selection['discrepancy'])) {
                    $result[$id]=['draft'=>true,'review'=>true];
                }
                continue;
            }
            if ($accepted!==null && empty($row['pending'])) {
                $chosen=$selection['current']??$selection['comparison']??$selection['archive']??null;
                if ($chosen && in_array($ownStatuses[$id]??null,['annulled','revocation_pending'],true)
                    && workspace_ezz_candidate_key($chosen)===workspace_ezz_candidate_key($reference)) $chosen=null;
                if (($chosen['status']??null)==='accepted' && !empty($chosen['verifiedAssignment'])
                    && empty($chosen['superseded'])) $accepted[$id]=$chosen;
            }
            if (isset($selection['current'])) {
                $chosen=$selection['current'];
                if ((empty($chosen['own']) || !empty($chosen['superseded'])) && $chosen['status']==='accepted') $result[$id]=['archive'=>$chosen];
            } elseif (!empty($selection['discrepancy'])) {
                $result[$id]=$selection;
            } elseif (!empty($selection['review'])) {
                $result[$id]=['review'=>true];
            } elseif (!empty($selection['replacement'])) {
                // Older historical linkage without matching provider evidence remains a duplicate guard.
                if (!$legacyCovered) continue;
                $keys=array_keys($selection['replacement']);
                sort($keys);
                $result[$id]=['replacement'=>true,'revision'=>(int)$row['revision'],
                    'previous'=>array_values($selection['replacement']),
                    'token'=>hash('sha256',wjson([$id,(int)$row['revision'],$current,$keys]))];
            }
        }
    }
    return $result;
}

function workspace_ezz_discrepancy_comparison(array $trip,array $candidate,array $discrepancy,int $tableId): ?array {
    if (!$discrepancy) return null;
    $current=workspace_ezz_trip_dispatch_values($trip);
    $currentKeys=workspace_ezz_trip_dispatch($trip);
    $issued=$candidate['issuedDispatch']??[];
    $fromIssue=!array_diff_key(array_fill_keys($discrepancy,true),$issued);
    $assignment=$candidate['assignment']??[];
    $confirmed=$assignment['dispatchValues']??$assignment['dispatch']??[];
    $rows=[];
    foreach (WORKSPACE_EZZ_DISCREPANCY_FIELDS as $field=>$label) {
        if (!in_array($field,$discrepancy,true)) continue;
        if (!workspace_can('field',$field==='driver' ? 'P' : 'O','view',$tableId)) continue;
        $before=$fromIssue && $issued[$field]!==$currentKeys[$field] ? $issued[$field] : $current[$field];
        $rows[]=['field'=>$label,'assigned'=>$before,'confirmed'=>$confirmed[$field]??''];
    }
    return $rows;
}

function workspace_ezz_replacement_changed(array $trip,array $current,array $candidate): bool {
    $assignment=$candidate['assignment'];
    if (!empty($assignment['fromTrip'])) return true;
    $different=workspace_ezz_assignment_differences($current,$assignment)??[];
    $issued=array_intersect_key($candidate['issuedDispatch']??[],array_fill_keys($different,true));
    if (array_diff_assoc($issued,$current['dispatch'])) return true;
    $unverified=array_diff($different,array_keys($issued));
    if (!$unverified) return false;
    $issuedAt=null;
    if (!empty($candidate['own'])) {
        $reference=workspace_ezz_candidate_key($candidate);
        $issuedAt=wquery("SELECT MIN(observed_at) FROM trip_ezz_transitions WHERE record_id=? AND state='sent'
            AND LOWER(REPLACE(CONCAT_WS(':',reference_json->>'$.boxId',reference_json->>'$.messageId',
                reference_json->>'$.entityId'),'-',''))=?",[$trip['id'],$reference])->fetchColumn();
    }
    $at=$issuedAt ?: ($candidate['issuedAt']??$candidate['observedAt']??null);
    if (!$at) return false;
    $since=(new DateTimeImmutable($at,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $original=[];
    foreach (workspace_ezz_dispatch_audit($trip['id'],$since) as $edit) {
        $value=json_decode($edit['before_value']??'null',true);
        if (is_string($value) || $value===null) $original[$edit['field_key']]??=(string)$value;
    }
    if (!$original) return false;
    $before=workspace_ezz_trip_dispatch(['values'=>$original+$trip['values']]);
    $changed=array_keys(array_diff_assoc($before,$current['dispatch']));
    if (isset($original['S']) && vitrine_catalog_key($original['S'])!==vitrine_catalog_key((string)($trip['values']['S']??''))) {
        $changed[]='carrier';
    }
    return (bool)array_intersect($changed,$unverified);
}

function workspace_ezz_dispatch_audit(int $id,?string $since=null): PDOStatement {
    $range=$since===null ? '' : ' AND created_at>=?';
    return wquery("SELECT field_key,before_value,after_value,created_at FROM change_history WHERE record_id=?$range
        AND field_key IN ('O','P','S') AND COALESCE(column_label,'') NOT IN ('Статус водителя','Статус перевозчика')
        AND NOT (before_value <=> after_value) AND COALESCE(request_id,'') NOT LIKE 'ezz.reply.%'
        ORDER BY created_at,id",$since===null ? [$id] : [$id,$since]);
}

function workspace_ezz_historical_sent_changed(int $id,string $issuedAt): bool {
    $since=(new DateTimeImmutable($issuedAt))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    foreach (workspace_ezz_dispatch_audit($id,$since) as $edit) {
        $field=$edit['field_key'];
        $before=json_decode($edit['before_value']??'null',true);
        $after=json_decode($edit['after_value']??'null',true);
        if ((!is_string($before) && $before!==null) || (!is_string($after) && $after!==null)) return true;
        if ($field==='S') {
            if (vitrine_catalog_key((string)$before)!==vitrine_catalog_key((string)$after)) return true;
        } elseif (workspace_ezz_trip_dispatch(['values'=>[$field=>$before]])
            !==workspace_ezz_trip_dispatch(['values'=>[$field=>$after]])) return true;
    }
    return false;
}

function workspace_ezz_historical_discrepancy(array $trip,array $current,array $candidate): ?array {
    $assignment=$candidate['assignment'];
    $dispatch=$assignment['dispatch']??[];
    $differences=workspace_ezz_assignment_differences($current,$assignment);
    $sent=$candidate['issuedAt']??null;
    if (!$differences || in_array('carrier',$differences,true) || !$sent || empty($dispatch['driver'])
        || empty($dispatch['tractor']) || !isset($dispatch['trailer'])) return null;
    // Archive issue time has a precision of one second. A change in that second cannot prove assignment at issue.
    $sent=(new DateTimeImmutable($sent))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $last=[];
    $confirmedBefore=[];
    foreach (workspace_ezz_dispatch_audit($trip['id']) as $edit) {
        $column=$edit['field_key'];
        $before=json_decode($edit['before_value']??'null',true,flags:JSON_THROW_ON_ERROR);
        $after=json_decode($edit['after_value']??'null',true,flags:JSON_THROW_ON_ERROR);
        $atOrAfter=substr($edit['created_at'],0,19)>=$sent;
        if ((!is_string($before) && $before!==null) || (!is_string($after) && $after!==null)) return null;
        if ($column==='S') {
            if ($atOrAfter && vitrine_catalog_key((string)$before)!==vitrine_catalog_key((string)$after)) return null;
            continue;
        }
        $beforeKeys=workspace_ezz_trip_dispatch(['values'=>[$column=>$before]]);
        $afterKeys=workspace_ezz_trip_dispatch(['values'=>[$column=>$after]]);
        foreach ($column==='P' ? ['driver'] : ['tractor','trailer'] as $field) {
            $changed=$beforeKeys[$field]!==$afterKeys[$field];
            if ($changed && $atOrAfter) return null;
            if (!in_array($field,$differences,true)) continue;
            if (isset($last[$field]) && $last[$field]!==$beforeKeys[$field]) return null;
            $last[$field]=$afterKeys[$field];
            if ($changed) $confirmedBefore[$field]=true;
        }
    }
    foreach ($differences as $field) {
        if (!isset($confirmedBefore[$field]) || $last[$field]!==$current['dispatch'][$field]) return null;
    }
    return ['discrepancy'=>$differences,'comparison'=>$candidate,'archive'=>$candidate+['discrepancy'=>$differences]];
}

function workspace_ezz_superseded_snapshot(array $document): array {
    $payload=workspace_ezz_document_version($document);
    unset($payload['source']['replacement']['supersededPrior']);
    $reply=wquery('SELECT title_id,signed_at,application_status,application_message,transport_details
        FROM trip_ezz_carrier_replies WHERE record_id=?',[(int)$document['record_id']])->fetch() ?: null;
    return ['operationId'=>$document['operation_id'],'payload'=>$payload,'reply'=>$reply];
}

function workspace_ezz_supersede(array $document,string $operation,array $initial): void {
    $id=(int)$document['record_id'];
    wquery("UPDATE trip_ezz_carrier_replies SET pending_trip_snapshot=NULL,post_attempted=FALSE,
        post_content=NULL,review_draft_json=NULL,review_kind=NULL,original_title_file=NULL,original_draft_id=NULL,
        title_id=NULL,signed_at=NULL,transport_details=NULL,application_status=NULL,application_message=''
        WHERE record_id=?",[$id]);
    wquery("UPDATE trip_ezz_documents SET operation_id=?,state=NULL,payload_json=?,pending_json=NULL,
        send_pending_json=NULL,status_checked_at=NULL,box_id=NULL,message_id=NULL,entity_id=NULL,title_id=NULL,
        external_uuid=NULL,reason='' WHERE record_id=?",[$operation,workspace_ezz_version_json($initial),$id]);
}
