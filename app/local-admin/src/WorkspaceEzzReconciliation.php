<?php
declare(strict_types=1);

// Form tokens cover the exact documents, assignment and statuses shown, independently of polling times.
function workspace_ezz_review_scope(array $current,?string $day,string $container,array $candidates): string {
    $titles=[];
    foreach ($candidates as $key=>$candidate) {
        $assignment=$candidate['assignment']??[];
        $dispatch=$assignment['dispatch']??[];
        ksort($dispatch);
        $titles[$key]=[$candidate['number'],$candidate['status'],$candidate['issuedAt']??null,$candidate['container']??null,
            $candidate['shipmentDate']??null,$assignment['inn']??null,$dispatch,
            $assignment['titleXmlDigest']??null,$assignment['recipientBoxId']??null,!empty($candidate['verifiedAssignment'])];
    }
    ksort($titles);
    return hash('sha256',json_encode([$current,$day,$container,$titles],JSON_THROW_ON_ERROR));
}

// Use the original T1 issuance, never the number, T2 reply, archive refresh or draft creation time.
function workspace_ezz_review_issued_at(int $id,string $key): ?string {
    foreach (wquery("SELECT reference_json,observed_at FROM trip_ezz_transitions
        WHERE record_id=? AND state='sent' ORDER BY revision",[$id]) as $event) {
        $ref=json_decode($event['reference_json'],true);
        $title=workspace_ezz_candidate_key(['box'=>$ref['boxId']??null,'message'=>$ref['messageId']??null,'entity'=>$ref['entityId']??null]);
        if ($key===$title) return utc_iso($event['observed_at']);
    }
    return null;
}

function workspace_ezz_latest_active(array $candidates,?string $day,string $container): ?array {
    if (!$day || $container==='') return null;
    $latest=null;
    $last=null;
    $tied=false;
    foreach ($candidates as $candidate) {
        if (!empty($candidate['superseded']) || in_array($candidate['status'],['draft','rejected','annulled','removed'],true)) continue;
        if (!workspace_ezz_review_verified($candidate) || empty($candidate['issuedAt'])
            || ($candidate['shipmentDate']??null)!==$day || ($candidate['container']??null)!==$container) return null;
        try {
            if (!is_string($candidate['issuedAt']) || !preg_match(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$candidate['issuedAt'])) return null;
            $issued=new DateTimeImmutable($candidate['issuedAt']);
            if (DateTimeImmutable::getLastErrors()) return null;
        } catch (Exception) {
            return null;
        }
        if ($last===null || $issued>$last) {
            $latest=$candidate;
            $last=$issued;
            $tied=false;
        } elseif ($issued==$last) $tied=true;
    }
    return $tied ? null : $latest;
}

function workspace_ezz_review_verified(array $candidate): bool {
    return in_array($candidate['status'],['sent','accepted'],true) && !empty($candidate['verifiedAssignment'])
        && empty($candidate['superseded']) && !empty($candidate['assignment']['inn'])
        && !in_array(null,array_map('workspace_ezz_archive_guid',
            [$candidate['box']??null,$candidate['message']??null,$candidate['entity']??null]),true);
}

function workspace_ezz_review_allowed(array $table,array $trip,array $selection): bool {
    if (empty($selection['scope']) || empty($selection['active']) || count($selection['previous'])<2
        || $selection['current']['inn']==='' || !$trip['mayManage']
        || !workspace_role_matrix_can('trip.ezz') || workspace_ezz_restriction_code($trip)!=='') return false;
    foreach (['P','O'] as $field) if (!workspace_can('field',$field,'view',$table['id'])) return false;
    foreach ($selection['previous'] as $candidate) {
        if (!workspace_ezz_review_verified($candidate)
            || ($candidate['shipmentDate']??null)!==workspace_trip_date_key($trip['values']['F'])
            || ($candidate['container']??null)!==strtoupper(preg_replace('/\s+/','',(string)$trip['values']['H']))) return false;
    }
    return true;
}

function workspace_ezz_review_detail(array $table,array $trip,array $selection): array {
    $model=workspace_ezz_ambiguous_detail($trip);
    $model['sourceMessage']='';
    $model['reason']='По контейнеру и дате ЛК не смог подтвердить связь документа с этим рейсом. Сравните дату и номер контейнера в рейсе и в ЭЗЗ.';
    if (empty($selection['previous'])) return $model;
    $current=$selection['current'];
    $id=(int)$trip['id'];
    $canReplace=workspace_ezz_review_allowed($table,$trip,$selection) && workspace_ezz_transport_enabled();
    $active=$selection['active']??null;
    if ($active) {
        $differences=$selection['discrepancy']??[];
        $status=$differences ? 'discrepancy' : $active['status'];
        $model['statusCode']=$status;
        $model['statusColor']=workspace_ezz_status_color($status);
        $model['label']=workspace_ezz_status_caption($status,$differences);
        $model['data']['number']=$active['number'];
    }
    $labels=['carrier'=>'Перевозчик','driver'=>'Водитель','tractor'=>'Тягач','trailer'=>'Полуприцеп'];
    foreach (['driver'=>'P','tractor'=>'O','trailer'=>'O'] as $field=>$column) {
        if (!workspace_can('field',$column,'view',$table['id'])) unset($labels[$field]);
    }
    $carrier=trim((string)($trip['carrier_name']??$trip['values']['S']??''));
    $values=array_intersect_key(['carrier'=>$carrier]+workspace_ezz_trip_dispatch_values($trip),$labels);
    $document=workspace_ezz_document($id);
    $saved=$document ? workspace_ezz_document_version($document) : null;
    $prior=[];
    foreach ($saved['source']['replacement']['previous']??[] as $old) {
        $prior[workspace_ezz_candidate_key($old)]=$old;
    }
    $titles=[];
    $events=[];
    foreach (wquery("SELECT revision,state,reference_json,observed_at FROM trip_ezz_transitions
        WHERE record_id=? AND state IN ('sent','rolled_back') ORDER BY revision",[$id]) as $event) {
        $ref=json_decode($event['reference_json'],true);
        $key=workspace_ezz_candidate_key(['box'=>$ref['boxId']??null,'message'=>$ref['messageId']??null,'entity'=>$ref['entityId']??null]);
        $at=utc_iso($event['observed_at']);
        if ($event['state']==='sent') $titles[$key]=$at;
        else {
            $number=$ref['number']??null;
            if ($document && $document['state']===null && (int)$document['revision']===(int)$event['revision']) {
                $number??=$saved['data']['number']??null;
            }
            $events[]=['title'=>'Т1','label'=>trim('Удалён черновик '.$number),'observedAt'=>$at];
        }
    }
    $options=[];
    foreach ($selection['previous'] as $candidate) {
        $key=workspace_ezz_candidate_key($candidate);
        $assignment=$candidate['assignment']??[];
        $inn=(string)($assignment['inn']??'');
        $diff=workspace_ezz_assignment_differences($current,$assignment)??[];
        $name='';
        if ($inn!=='') {
            if ($inn===$current['inn']) $name=$carrier;
            else {
                $name=(string)wquery("SELECT e.name FROM catalog_entries e JOIN workspace_meta m
                    ON m.`key`=CONCAT('carrier_details_',e.id) WHERE e.catalog_id=(SELECT catalog_id FROM catalog_entries WHERE id=?)
                    AND m.value->>'$.B'=? ORDER BY e.active DESC,e.id LIMIT 1",[$current['carrierId'],$inn])->fetchColumn();
            }
            if ($name==='') $name='ИНН '.$inn;
        }
        $dispatch=$assignment['dispatchValues']??$assignment['dispatch']??[];
        $fromTrip=false;
        // T1 has no driver. A saved assignment for the exact same T1 is a snapshot, never a carrier reply.
        $snapshot=$prior[$key]['assignment']??[];
        if (!$dispatch && $candidate['status']==='sent' && !empty($snapshot['fromTrip']) && ($snapshot['inn']??null)===$inn) {
            $dispatch=$snapshot['dispatch']??[];
            $fromTrip=true;
        } elseif (!empty($assignment['fromTrip'])) $fromTrip=true;
        foreach (array_diff_assoc($fromTrip ? $dispatch : ($assignment['dispatch']??[]),$current['dispatch']) as $field=>$value) {
            if ($value!==null && $value!=='') $diff[]=$field;
        }
        $issued=$candidate['issuedAt']??$titles[$key]??null;
        $data=array_intersect_key(['carrier'=>$name]+$dispatch,$labels);
        if ($fromTrip && !empty($data['driver']) && $data['driver']===mb_strtolower($data['driver'])) {
            $data['driver']=mb_convert_case($data['driver'],MB_CASE_TITLE);
        }
        $options[]=['active'=>$active && $key===workspace_ezz_candidate_key($active),'number'=>$candidate['number'],'issuedAt'=>$issued,
            'status'=>workspace_ezz_status_label($candidate['status']),'fromTrip'=>$fromTrip,
            'values'=>$data,'different'=>array_values(array_intersect(array_keys($labels),$diff))];
        $events[]=['title'=>'Т1','label'=>'Отправлена '.$candidate['number'].($name!=='' ? ' · '.$name : ''),'observedAt'=>$issued];
        if ($candidate['status']==='accepted') {
            $events[]=['title'=>'Т2','label'=>workspace_ezz_status_label('accepted').' · '.$candidate['number'],
                'observedAt'=>$candidate['statusObservedAt']??null];
        }
    }
    usort($options,static fn($a,$b)=>($b['active']<=>$a['active']) ?: strcmp($b['issuedAt']??'',$a['issuedAt']??''));
    usort($events,static fn($a,$b)=>strcmp($a['observedAt']??'',$b['observedAt']??''));
    $model['history']=$events;
    if ($active) {
        $model['reason']='Актуальная ЭЗЗ '.$active['number'].'.';
        $fields=$options[0]['different'];
        if (in_array('carrier',$fields,true)) $model['reason'].=' В рейсе указан другой перевозчик.';
        elseif ($fields) $model['reason'].=' С рейсом расходятся данные по полям «'.implode('», «',array_map(
            static fn($key)=>$labels[$key],$fields)).'».';
    } else {
        $model['reason']='ЛК не смог определить последнюю действующую ЭЗЗ. Проверьте время отправки и привязку заявок к рейсу.';
    }
    $model['reconciliation']=['token'=>$selection['token'],'labels'=>$labels,'current'=>$values,'documents'=>$options];
    if ($canReplace) $model['repeatToken']=$selection['token'];
    return $model;
}

function workspace_ezz_review_lock(int $id): void {
    workspace_ezz_document($id,true);
    if (workspace_ezz_synced_status_available()) {
        wquery('SELECT record_id FROM trip_ezz_synced_status WHERE record_id=? FOR UPDATE',[$id]);
    }
}

function workspace_ezz_review_replacement(array $table,array $trip,array $selection): array {
    if (!workspace_ezz_review_allowed($table,$trip,$selection) || !workspace_ezz_transport_enabled()) {
        throw new ApiError('ezz_changed','Сверьте ЭЗЗ с актуальными данными рейса.',409);
    }
    return ['replacement'=>true,'reviewScope'=>$selection['scope'],'previous'=>array_values($selection['previous']),'token'=>$selection['token']];
}
