<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceContracts.php';
require_once __DIR__.'/WorkspaceTripEtrnFields.php';
require_once __DIR__.'/WorkspaceTripEtrnCargo.php';
require_once __DIR__.'/WorkspaceTripEtrnParties.php';
require_once __DIR__.'/WorkspaceTripEtrnStatus.php';
require_once __DIR__.'/WorkspaceTripEtrnXml.php';
require_once __DIR__.'/WorkspaceDirectoryAddressNormalization.php';
require_once __DIR__.'/WorkspaceTripEtrnDirectoryChanges.php';
require_once __DIR__.'/WorkspaceTripEtrnDiadoc.php';
require_once __DIR__.'/WorkspaceTripEtrnKontur.php';
require_once __DIR__.'/WorkspaceTripEtrnKonturSend.php';
require_once __DIR__.'/WorkspaceTripEtrnSigning.php';

const WORKSPACE_ETRN_ISSUERS=['dltk'=>'ДЛТК','client'=>'Клиент'];
const WORKSPACE_ETRN_INCOMING_ONLY='Ожидаем входящую ЭТрН';
const WORKSPACE_ETRN_INCOMING_CLIENTS=['хар'=>true,'хаир'=>true,'горенье бт'=>true];
const WORKSPACE_ETRN_MATCH_DAYS=7;
const WORKSPACE_ETRN_MATCH_PARTIES=['consignor'=>'consignorInn','carrier'=>'carrierInn','consignee'=>'consigneeInn'];
const WORKSPACE_ETRN_MATCH_INN_PATTERN='/^(?:[0-9]{10}|[0-9]{12})$/D';

function workspace_trip_etrn_incoming_only_client(?string $canonical,string $saved): bool {
    return isset(WORKSPACE_ETRN_INCOMING_CLIENTS[vitrine_catalog_key($canonical??$saved)]);
}

function workspace_trip_etrn_effective_issuer(mixed $assigned,bool $incomingOnly): string {
    if ($incomingOnly) return 'client';
    return is_string($assigned) && isset(WORKSPACE_ETRN_ISSUERS[$assigned]) ? $assigned : 'dltk';
}

function workspace_trip_etrn_client_names(array $table,array $ids): array {
    $catalog=(int)(vitrine_catalog_links($table)['B']['id']??0);
    if (!$catalog) return [];
    $names=[];
    foreach (array_chunk($ids,500) as $page) {
        $marks=implode(',',array_fill(0,count($page),'?'));
        $names+=wquery("SELECT rr.record_id,e.name FROM record_references rr
            JOIN catalog_entries e ON e.id=rr.entry_id AND e.catalog_id=?
            WHERE rr.field_key='B' AND rr.record_id IN ($marks)",[$catalog,...$page])->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return $names;
}

function workspace_trip_etrn_client_name(array $table,array $record,?array $clientNames=null): string {
    $clientNames??=workspace_trip_etrn_client_names($table,[(int)$record['id']]);
    $trip=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    return $clientNames[$record['id']]??workspace_string($trip['B']??'');
}

function workspace_trip_etrn_incoming_only(array $table,array $record,?array $clientNames=null): bool {
    return workspace_trip_etrn_incoming_only_client(workspace_trip_etrn_client_name($table,$record,$clientNames),'');
}

function workspace_trip_etrn_identity(): array {
    static $identity=null;
    if ($identity!==null) return $identity;
    $runtime=runtime_config();
    $demo=$runtime['TRIP_ETRN_DEMO_BOX']??'';
    if (workspace_trip_etrn_uuid($demo) && in_array(parse_url($runtime['APP_URL'],PHP_URL_HOST),['127.0.0.1','localhost'],true)) {
        return $identity=['box'=>$demo,'inn'=>$runtime['TRIP_ETRN_ORGANIZATION_INN']??'','demo'=>true];
    }
    $organization=wquery('SELECT box_id,payload FROM kontur_logistics_organizations ORDER BY synced_through DESC LIMIT 1')->fetch();
    $payload=$organization ? json_decode($organization['payload'],true,32,JSON_THROW_ON_ERROR) : [];
    return $identity=['box'=>$organization['box_id']??'','inn'=>$payload['inn']??'','demo'=>false];
}

function workspace_trip_etrn_can_view(array $table): bool {
    return workspace_role_matrix_can('trip.etrn') && workspace_can('field','F','view',$table['id'])
        && workspace_can('field','H','view',$table['id']) && workspace_can('field','U','view',$table['id']);
}

function workspace_trip_etrn_require(array $table): void {
    if (!workspace_trip_etrn_can_view($table)) throw new ApiError('forbidden','Для этого действия нет доступа.',403);
}

function workspace_trip_etrn_manifest(array $table,array $ids): array {
    workspace_trip_etrn_require($table);
    $allowed=[];
    foreach (array_chunk($ids,500) as $page) {
        $marks=implode(',',array_fill(0,count($page),'?'));
        foreach (wquery("SELECT r.row_num FROM records r LEFT JOIN trip_etrn_drafts d ON d.record_id=r.id
            WHERE r.table_id=? AND r.archived=0 AND r.row_num IN ($marks)
            AND (d.phase<>'discarded' OR (JSON_TYPE(r.values_json->'$.F') NOT IN ('NULL')
                AND NULLIF(TRIM(r.values_json->>'$.F'),'') IS NOT NULL
                AND NULLIF(TRIM(r.values_json->>'$.H'),'') IS NOT NULL))",[$table['id'],...$page])->fetchAll(PDO::FETCH_COLUMN) as $row) {
            $allowed[(int)$row]=true;
        }
    }
    return array_values(array_filter($ids,static fn(int $id): bool=>isset($allowed[$id])));
}

function workspace_trip_etrn_owner(array $table,array $record,bool $incomingOnly,bool $external): string {
    if ($incomingOnly) return 'client';
    if (!workspace_can('field','AA','view',$table['id'])) return 'unknown';
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $assigned=$values['tripEtrnIssuer']??null;
    if (is_string($assigned) && isset(WORKSPACE_ETRN_ISSUERS[$assigned])) {
        return workspace_can('field','DX','view',$table['id']) ? $assigned : 'unknown';
    }
    if (!$external) return workspace_trip_etrn_effective_issuer($assigned,false);
    $text=workspace_string($values['AA']??'');
    $catalogId=vitrine_catalog_links($table)['AA']['id']??null;
    $profile=[];
    if ($catalogId && workspace_can('catalog',(string)$catalogId,'view',$table['id'])) {
        $id=wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='AA'",[$record['id']])->fetchColumn();
        $profile=workspace_edo_party_profiles($catalogId)[$id]??[];
    }
    $inn=workspace_trip_etrn_party($text,$profile)['inn'];
    $own=workspace_trip_etrn_identity()['inn'];
    return $inn!=='' && $inn===$own ? 'dltk' : 'client';
}

function workspace_trip_etrn_document(int $id): ?array {
    $doc=wquery('SELECT * FROM trip_etrn_drafts WHERE record_id=?',[$id])->fetch();
    return $doc ?: null;
}

function workspace_trip_etrn_container_key(string $value): string {
    return preg_replace('/[\s\x{00A0}]+/u','',strtoupper(trim($value)));
}

const WORKSPACE_ETRN_CONTAINER_PATTERN='(?<![A-Z0-9])[A-Z]{4}[[:blank:]]*[0-9]{7}(?![A-Z0-9])';

function workspace_trip_etrn_document_containers(string ...$numbers): array {
    $keys=[];
    foreach ($numbers as $number) {
        preg_match_all('/'.WORKSPACE_ETRN_CONTAINER_PATTERN.'/u',strtoupper($number),$found);
        foreach ($found[0] as $container) $keys[workspace_trip_etrn_container_key($container)]=true;
    }
    return array_keys($keys);
}

function workspace_trip_etrn_mirror_lookup_indexed(): bool {
    static $indexed=null;
    return $indexed??=(bool)wquery("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='kontur_logistics_transportations' AND INDEX_NAME='kontur_etrn_lookup_uid' LIMIT 1")->fetchColumn();
}

function workspace_trip_etrn_mirror_candidates(array $records,bool $forCargo=false): array {
    $identity=workspace_trip_etrn_identity();
    if (!$records || ($identity['demo'] && !$forCargo)) return [];
    $box=$identity['box'];
    if ($identity['demo']) {
        $boxes=wquery("SELECT box_id FROM kontur_logistics_organizations WHERE payload->>'$.inn'=?",[$identity['inn']])
            ->fetchAll(PDO::FETCH_COLUMN);
        $box=count($boxes)===1 ? $boxes[0] : '';
    }
    if ($box==='') return [];
    $numbers=[];
    foreach ($records as $record) {
        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $number=workspace_trip_etrn_container_key(workspace_string($values['H']??''));
        if ($number!=='') $numbers[$number]=true;
    }
    if (!$numbers) return [];
    $keys=array_keys($numbers);
    $marks=implode(',',array_fill(0,count($numbers),'?'));
    $select="SELECT id,transportation_id,source_modified,detail,etrn_status_snapshot,summary->>'$.waybillDocument.number' AS number,
            detail->>'$.transportationInfo.orderDocument.number' AS order_number,
            LOWER(detail->>'$.transportationInfo.mintransStatus.id') AS etrn_uid";
    $active="detail IS NOT NULL AND COALESCE(LOWER(summary->>'$.status'),'')<>'draftdeleted'";
    $indexed=workspace_trip_etrn_mirror_lookup_indexed();
    $longKeys=array_filter($keys,static fn($key): bool=>mb_strlen((string)$key)>191);
    if ($indexed && !$longKeys) {
        $rows=wquery("$select FROM kontur_logistics_transportations
            JOIN (
                SELECT id AS mirror_id FROM kontur_logistics_transportations WHERE box_id=? AND etrn_lookup_number IN ($marks)
                UNION
                SELECT id FROM kontur_logistics_transportations WHERE box_id=? AND etrn_lookup_waybill_container IN ($marks)
                UNION
                SELECT id FROM kontur_logistics_transportations WHERE box_id=? AND etrn_lookup_order_container IN ($marks)
            ) candidates ON candidates.mirror_id=id WHERE $active",[$box,...$keys,$box,...$keys,$box,...$keys])->fetchAll();
    } else {
        $rows=wquery("$select FROM kontur_logistics_transportations WHERE box_id=? AND $active
            AND (summary->>'$.waybillDocument.number' IN ($marks)
                OR REGEXP_REPLACE(REGEXP_SUBSTR(UPPER(summary->>'$.waybillDocument.number'),?),'[[:blank:]]+','') IN ($marks)
                OR REGEXP_REPLACE(REGEXP_SUBSTR(UPPER(detail->>'$.transportationInfo.orderDocument.number'),?),'[[:blank:]]+','') IN ($marks))",
            [$box,...$keys,WORKSPACE_ETRN_CONTAINER_PATTERN,...$keys,WORKSPACE_ETRN_CONTAINER_PATTERN,...$keys])->fetchAll();
    }
    $uids=array_values(array_unique(array_filter(array_column($rows,'etrn_uid'),'workspace_trip_etrn_uuid')));
    $duplicateUids=[];
    if ($uids) {
        $uidMarks=implode(',',array_fill(0,count($uids),'?'));
        $uid=$indexed ? 'etrn_lookup_uid' : "RTRIM(LOWER(detail->>'$.transportationInfo.mintransStatus.id'))";
        $duplicateUids=array_fill_keys(wquery("SELECT $uid FROM kontur_logistics_transportations
            WHERE box_id=? AND $active AND $uid IN ($uidMarks)
            GROUP BY $uid HAVING COUNT(*)>1",[$box,...$uids])->fetchAll(PDO::FETCH_COLUMN),true);
    }
    $candidates=[];
    foreach ($rows as $row) {
        if (isset($duplicateUids[$row['etrn_uid']??''])) continue;
        $exact=workspace_trip_etrn_container_key($row['number']??'');
        $legacy=workspace_trip_etrn_document_containers($row['number']??'',$row['order_number']??'');
        if (count($legacy)>1) continue;
        foreach (array_unique([$exact,...$legacy]) as $key) {
            if (isset($numbers[$key])) $candidates[$key][]=$row;
        }
    }
    return $candidates;
}

function workspace_trip_etrn_mirror_parties_match(array $parties,array $mirrored,bool $allowMissingConsignor): bool {
    foreach ($parties as $role=>$inn) {
        $actual=array_values(array_unique($mirrored[$role]??[]));
        if ($role==='consignor' && $inn==='' && $allowMissingConsignor) {
            if (count($actual)!==1 || !preg_match(WORKSPACE_ETRN_MATCH_INN_PATTERN,$actual[0])) return false;
        } elseif ($inn==='' || $actual!==[$inn]) return false;
    }
    return true;
}

function workspace_trip_etrn_match_day(?string $tripDay,string $documentDay): bool {
    if ($tripDay===null || $tripDay==='') return false;
    $moscow=new DateTimeZone('Europe/Moscow');
    return (new DateTimeImmutable($tripDay,$moscow))->diff(new DateTimeImmutable($documentDay,$moscow))->days<=WORKSPACE_ETRN_MATCH_DAYS;
}

function workspace_trip_etrn_known_party_conflict(array $sources,array $documentParties): bool {
    foreach (WORKSPACE_ETRN_MATCH_PARTIES as $role=>$field) {
        $inn=$sources[$field]??'';
        $documentInn=$documentParties[$role][0]??'';
        if ($inn!==$documentInn && preg_match(WORKSPACE_ETRN_MATCH_INN_PATTERN,$inn)
            && preg_match(WORKSPACE_ETRN_MATCH_INN_PATTERN,$documentInn)) return true;
    }
    return false;
}

function workspace_trip_etrn_existing(array $table,array $record,array $candidates,?array $sources=null,?array &$directoryCache=null,
    ?array $clientNames=null): ?array {
    if (!$candidates) return null;
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $number=workspace_trip_etrn_container_key(workspace_string($values['H']??''));
    if ($number==='' || !isset($candidates[$number])) return null;
    $sources??=workspace_trip_etrn_source_values($table,$record,directoryCache:$directoryCache);
    $date=$sources['deliveryDate']??'';
    if ($date==='' || ($sources['number']??'')==='') return null;
    $parties=array_map(static fn(string $field): string=>$sources[$field],WORKSPACE_ETRN_MATCH_PARTIES);
    if ($parties['carrier']==='' || $parties['consignee']==='') return null;
    $allowMissingConsignor=false;
    if ($parties['consignor']==='') {
        $consignorCatalog=vitrine_catalog_links($table)['AA']['id']??null;
        $allowMissingConsignor=workspace_can('field','B','view',$table['id']) && workspace_can('field','AA','view',$table['id'])
            && (!$consignorCatalog || workspace_can('catalog',(string)$consignorCatalog,'view',$table['id']))
            && vitrine_catalog_key(workspace_trip_etrn_client_name($table,$record,$clientNames))==='хар';
        if (!$allowMissingConsignor) return null;
    }
    $slot=workspace_can('field','C','view',$table['id']) ? workspace_string($values['C']??'') : '';
    $matches=[];
    foreach ($candidates[$number] as $candidate) {
        $legacy=workspace_trip_etrn_container_key($candidate['number']??'')!==$number;
        $detail=json_decode($candidate['detail'],true,64,JSON_THROW_ON_ERROR);
        $info=$detail['transportationInfo']??[];
        $mirrored=[];
        foreach ($info['participants']['organizations']??[] as $participant) {
            $party=$participant['organizationRequisites']??[];
            if (isset($party['role'],$party['inn'])) $mirrored[lcfirst($party['role'])][]=(string)$party['inn'];
        }
        if (!workspace_trip_etrn_mirror_parties_match($parties,$mirrored,$allowMissingConsignor)) continue;
        $deliveryDates=[];
        foreach ($info['routePoints']??[] as $point) {
            if (($point['type']??'')==='unloading' && !empty($point['plannedDate'])) {
                $planned=$point['plannedDate'];
                if (!is_string($planned) || ($day=workspace_trip_etrn_moscow_day($planned))===null) continue 2;
                $deliveryDates[]=$day;
            }
        }
        $deliveryDates=array_values(array_unique($deliveryDates));
        if (count($deliveryDates)>1) continue;
        $usesLoadingDay=$deliveryDates===[];
        $documentDay=$deliveryDates[0]??null;
        if ($usesLoadingDay && !$allowMissingConsignor && !$legacy) {
            $documentDay=workspace_trip_etrn_loading_day($info,$slot,$sources['vehicle']??'');
        }
        if ($documentDay===null || !workspace_trip_etrn_match_day($date,$documentDay)) continue;
        foreach ($detail['docflow']['titles']??[] as $title) {
            if (lcfirst($title['type']??'')!=='consignorReceptionTitle' || !workspace_trip_etrn_uuid($title['id']??null)) continue;
            $signed=($title['status']??'')==='signed';
            if (($allowMissingConsignor || $legacy || $usesLoadingDay) && !$signed) continue;
            $uid=$candidate['etrn_uid']??null;
            $doc=['box_id'=>workspace_trip_etrn_identity()['box'],'phase'=>'external','operation_id'=>null,
                'document_id'=>$candidate['transportation_id'],'title_id'=>$title['id'],'transportation_id'=>$candidate['transportation_id'],
                'etrn_uid'=>workspace_trip_etrn_uuid($uid) ? $uid : null,'provider_snapshot'=>null,'fields'=>'{}','revision'=>0,
                'updated_at'=>$candidate['source_modified'],
                'cargo'=>$signed ? workspace_trip_etrn_kontur_cargo($info) : []];
            if ($snapshot=workspace_trip_etrn_from_kontur($detail,$doc,$candidate)) {
                $projection=json_decode($candidate['etrn_status_snapshot']??'null',true,64,JSON_THROW_ON_ERROR);
                if (($projection['initialTitleId']??null)===$title['id']) $snapshot=$projection;
                $matches[]=['doc'=>$doc+['mirror'=>$snapshot,'mirrorId'=>(int)$candidate['id']],'documentDay'=>$documentDay,'parties'=>$mirrored];
            }
            break;
        }
    }
    if (count($matches)!==1) return null;
    ['doc'=>$match,'documentDay'=>$documentDay,'parties'=>$documentParties]=$matches[0];
    if (wquery('SELECT 1 FROM trip_etrn_drafts WHERE box_id=? AND record_id<>?
        AND (transportation_id=? OR LOWER(etrn_uid)=?) LIMIT 1',
        [$match['box_id'],$record['id'],$match['transportation_id'],$match['etrn_uid']])->fetchColumn()) return null;
    // Both trips may be within seven days of the document even if the trips are 14 days apart.
    foreach (wquery("SELECT id,values_json FROM records WHERE table_id=? AND id<>?
        AND REGEXP_REPLACE(UPPER(values_json->>'$.H'),'[[:space:]]+','')=?",
        [$table['id'],$record['id'],$number])->fetchAll() as $otherTrip) {
        $other=json_decode($otherTrip['values_json'],true,512,JSON_THROW_ON_ERROR);
        if (!workspace_trip_etrn_match_day(workspace_trip_date_key($other['F']??''),$documentDay)) continue;
        $otherSources=workspace_trip_etrn_source_values($table,$otherTrip,directoryCache:$directoryCache);
        if (!workspace_trip_etrn_known_party_conflict($otherSources,$documentParties)) return null;
    }
    return $match;
}

function workspace_trip_etrn_stage(?array $doc): array {
    if (!$doc || $doc['phase']==='discarded') return ['label'=>'','history'=>[],'draft'=>false,'updatedAt'=>null];
    $snapshot=workspace_trip_etrn_diadoc_is_linked($doc) ? null : workspace_trip_etrn_snapshot($doc);
    if ($snapshot) {
        $stage=workspace_trip_etrn_status($snapshot);
        $stage['state']=$snapshot['state']??'';
        $mirrorId=$doc['mirrorId']??$snapshot['mirrorId']??null;
        if ($mirrorId && in_array('superadmin',workspace_current_role_codes(),true)) {
            foreach ($stage['history'] as &$event) {
                if (isset($event['id'])) $event['href']=app_url_path('/kontur-data?tab=etrn&id='.(int)$mirrorId);
            }
            unset($event);
        }
        return $stage;
    }
    [$code,$title]=match (true) {
        workspace_trip_etrn_diadoc_is_linked($doc), workspace_trip_etrn_kontur_saved($doc), $doc['phase']==='local'=>['draft','Т1'],
        $doc['phase']==='pending'=>['checking','Т1'],
        default=>['observed',''],
    };
    return ['code'=>$code,'displayTitle'=>$title,'label'=>WORKSPACE_ETRN_STATUS_DEFAULTS[$code][0].($title!=='' ? ' · '.$title : ''),
        'draft'=>workspace_trip_etrn_diadoc_is_linked($doc) || workspace_trip_etrn_kontur_saved($doc),
        'history'=>[],'updatedAt'=>utc_iso($doc['updated_at'])];
}

function workspace_trip_etrn_snapshot(array $doc): ?array {
    if (isset($doc['mirror'])) return $doc['mirror'];
    $saved=$doc['provider_snapshot']===null ? null : json_decode($doc['provider_snapshot'],true,64,JSON_THROW_ON_ERROR);
    if ($doc['document_id']===null || $doc['title_id']===null || $doc['transportation_id']===null) return $saved;
    $identity=workspace_trip_etrn_identity();
    if ($doc['box_id']!==$identity['box']) return null;
    if ($identity['demo']) {
        require_once __DIR__.'/WorkspaceTripEtrnTrial.php';
        $result=workspace_trip_etrn_trial_find($doc['operation_id'],$doc['box_id']);
        if ($result && $result['document']===$doc['document_id'] && $result['title']===$doc['title_id']
            && $result['transportation']===$doc['transportation_id'] && (!isset($doc['etrn_uid']) || $doc['etrn_uid']===($result['uid']??null))) {
            return workspace_trip_etrn_confirmed_snapshot($result['snapshot'],$saved);
        }
        return $saved;
    }
    $record=array_key_exists('mirrorRecord',$doc) ? $doc['mirrorRecord'] : wquery(
        "SELECT id,source_modified,detail,etrn_status_snapshot,summary->>'$.status' AS provider_status
        FROM kontur_logistics_transportations WHERE box_id=? AND transportation_id=?",
        [$doc['box_id'],$doc['transportation_id']])->fetch();
    if (!$record) return $saved;
    $projection=json_decode($record['etrn_status_snapshot']??'null',true,64,JSON_THROW_ON_ERROR);
    $kontur=workspace_trip_etrn_kontur_saved($doc);
    if ($kontur && strcasecmp((string)$record['provider_status'],'DraftDeleted')===0) {
        return workspace_trip_etrn_confirmed_snapshot($projection??['state'=>'draft-deleted','titles'=>[],
            'updatedAt'=>utc_iso($record['source_modified'])],$saved);
    }
    if ($record['detail']===null) return $saved;
    $snapshot=workspace_trip_etrn_from_kontur(json_decode($record['detail'],true,64,JSON_THROW_ON_ERROR),
        $doc+['konturDraftBound'=>$kontur],$record);
    if ($projection && ($projection['initialTitleId']??null)===($snapshot['initialTitleId']??$doc['title_id'])) {
        $snapshot=$projection;
    }
    return $snapshot===null ? $saved : workspace_trip_etrn_confirmed_snapshot($snapshot,$saved)+['mirrorId'=>(int)$record['id']];
}

function workspace_trip_etrn_form_label(string $owner,array $stage,bool $canPrepare,bool $cancelled): string {
    if ($cancelled && $stage['label']==='') return 'Рейс отменён';
    if ($owner==='client') return 'Оформляет клиент'.($stage['label']!=='' ? ' · '.$stage['label'] : '');
    if ($owner==='unknown') return 'Оформитель не определён'.($stage['label']!=='' ? ' · '.$stage['label'] : '');
    if ($stage['label']!=='') return $stage['label'];
    return $canPrepare ? 'Оформляет ДЛТК' : 'Оформляет ДЛТК · Нет права на подготовку Т1';
}

function workspace_trip_etrn_can_choose_issuer(array $table): bool {
    return workspace_role_matrix_can('trip.etrn.prepare') && workspace_can('field','AA','view',$table['id'])
        && workspace_can('field','DX','view',$table['id']) && workspace_can('field','DX','edit',$table['id']);
}

function workspace_trip_etrn_batch_mirror(array $documents): array {
    $identity=workspace_trip_etrn_identity();
    if ($identity['demo'] || $identity['box']==='') return $documents;
    $ids=[];
    foreach ($documents as $doc) {
        if ($doc['box_id']===$identity['box'] && $doc['transportation_id']!==null) $ids[$doc['transportation_id']]=true;
    }
    $records=[];
    foreach (array_chunk(array_keys($ids),250) as $batch) {
        $marks=implode(',',array_fill(0,count($batch),'?'));
        $records+=array_column(wquery("SELECT id,transportation_id,source_modified,detail,etrn_status_snapshot,summary->>'$.status' AS provider_status
            FROM kontur_logistics_transportations WHERE box_id=? AND transportation_id IN ($marks)",
            [$identity['box'],...$batch])->fetchAll(),null,'transportation_id');
    }
    foreach ($documents as &$doc) $doc['mirrorRecord']=$records[$doc['transportation_id']??'']??null;
    unset($doc);
    return $documents;
}

function workspace_trip_etrn_rows(array $data): array {
    $table=$data['table'];
    $wanted=array_values(array_filter(array_column($data['rows'],'rowIndex'),static fn(int $id): bool=>$id>0));
    $records=array_column(vitrine_requested_records($table,workspace_trip_etrn_manifest($table,$wanted),false),null,'row_num');
    $docs=[];
    foreach (array_chunk(array_column($records,'id'),500) as $recordIds) {
        $marks=implode(',',array_fill(0,count($recordIds),'?'));
        $docs+=array_column(wquery("SELECT * FROM trip_etrn_drafts WHERE record_id IN ($marks)",$recordIds)->fetchAll(),null,'record_id');
    }
    $docs=workspace_trip_etrn_batch_mirror($docs);
    $candidates=workspace_trip_etrn_mirror_candidates(array_filter($records,static fn(array $record): bool=>
        in_array($docs[$record['id']]['phase']??null,[null,'local','discarded'],true)));
    $statuses=workspace_trip_etrn_status_entries();
    $canChooseIssuer=workspace_trip_etrn_can_choose_issuer($table);
    $directoryCache=[];
    $clientNames=workspace_trip_etrn_client_names($table,array_column($records,'id'));
    foreach ($data['rows'] as $key=>&$row) {
        $id=$row['rowIndex'];
        $record=$records[$id]??null;
        if ($record===null) { unset($data['rows'][$key]); continue; }
        $doc=$docs[$record['id']]??null;
        if (in_array($doc['phase']??null,[null,'local','discarded'],true)) {
            $doc=workspace_trip_etrn_existing($table,$record,$candidates,directoryCache:$directoryCache,clientNames:$clientNames)??$doc;
        }
        $foreign=$doc && $doc['box_id']!==workspace_trip_etrn_identity()['box'];
        if ($foreign) $doc=null;
        $incomingOnly=workspace_trip_etrn_incoming_only($table,$record,$clientNames);
        if ($incomingOnly && !in_array($doc['phase']??null,['external','linked'],true)) $doc=null;
        $owner=workspace_trip_etrn_owner($table,$record,$incomingOnly,($doc['phase']??null)==='external');
        if ($owner==='unknown' && ($doc['phase']??null)==='external') $owner='client';
        $stage=workspace_trip_etrn_stage($doc);
        $cancelled=!empty($row['tripCancelled']);
        $action=!$foreign && ($stage['label']!=='' || !$cancelled && !$incomingOnly);
        $row['values']['DW']=(string)$id;
        $label=$incomingOnly && !$cancelled && $doc===null ? WORKSPACE_ETRN_INCOMING_ONLY
            : workspace_trip_etrn_cell_label($stage,$action,$cancelled,$owner,$canChooseIssuer);
        $status=workspace_trip_etrn_cell_status($label,$statuses,$stage);
        $row['etrnReadiness']=null;
        if ($action && !$cancelled && !$incomingOnly && $owner==='dltk' && in_array($doc['phase']??null,[null,'discarded'],true)
            && workspace_role_matrix_can('trip.etrn.prepare') &&
            !in_array('DY',$data['preferences']['settings']['hidden']??[],true)) {
            $preview=workspace_trip_etrn_view($table,$record,projection:['doc'=>$doc,'owner'=>$owner,'statuses'=>$statuses,'incomingOnly'=>$incomingOnly],
                directoryCache:$directoryCache);
            $status=$preview['statusCell'];
            $row['etrnReadiness']=$status['readiness'];
        }
        $row['values']['DY']=$status['label'];
        if (array_key_exists('DX',$row['values'])) {
            $row['values']['DX']=WORKSPACE_ETRN_ISSUERS[$owner]??'Выбрать';
            if ($owner!=='dltk' || !in_array($doc['phase']??null,[null,'discarded'],true)) unset($row['etrnIssuerDefault']);
        }
        $row['catalogFills']['DY']=$status['fill'];
        $row['tripEtrnAction']=$action ? (int)$record['id'] : null;
        $row['rowActions']=false;
    }
    unset($row);
    $data['rows']=array_values($data['rows']);
    $data['tripGeneralDrafts']=$data['tripDayDrafts']=[];
    return $data;
}

function workspace_trip_etrn_record(array $table,int $value,bool $byRecord): array {
    $key=$byRecord ? 'id' : 'row_num';
    $record=wquery("SELECT * FROM records WHERE table_id=? AND archived=0 AND $key=?",[$table['id'],$value])->fetch();
    if (!$record || !workspace_trip_etrn_manifest($table,[(int)$record['row_num']])) {
        throw new ApiError('not_found','Рейс не найден.',404);
    }
    return $record;
}

const WORKSPACE_ETRN_CONTRACT_FIELDS=['customerInn','customerKpp','consignorInn','consignorKpp','waybillDate'];

function workspace_trip_etrn_contract_lookup(array $table,array $record,array $body): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    workspace_role_matrix_require('catalog.contracts');
    $form=workspace_trip_etrn_view($table,$record);
    if (!$form['canChooseContract']) throw new ApiError('forbidden','Выбор договора недоступен.',403);
    $input=$body['fields']??null;
    if (!is_array($input) || array_diff(array_keys($input),WORKSPACE_ETRN_CONTRACT_FIELDS)) {
        throw new ApiError('etrn_data','Проверьте реквизиты сторон.',422);
    }
    $values=$identities=[];
    foreach (WORKSPACE_ETRN_CONTRACT_FIELDS as $name) {
        $field=$form['fields']->{$name}??null;
        $value=$input[$name]??($field['value']??'');
        if (!is_string($value) || mb_strlen($value)>12
            || ((!$field || $field['readOnly']) && $value!==($field['value']??''))) return ['contractChoices'=>[]];
        $values[$name]=workspace_trip_etrn_validate_field($name,$value);
    }
    return ['contractChoices'=>workspace_trip_etrn_contracts($values,$identities)];
}

function workspace_trip_etrn_contracts(array $values,array &$identities): array {
    $inn=$values['customerInn']??'';
    $ourInn=$values['consignorInn']??'';
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn) || $ourInn==='' || $ourInn!==workspace_trip_etrn_identity()['inn']
        || !workspace_role_matrix_can('catalog.contracts')) return [];
    $buyers=workspace_contract_parties('counterparties',$inn,strlen($inn)===10 ? ($values['customerKpp']??'') : '');
    $orgs=workspace_contract_parties('organizations',$ourInn,strlen($ourInn)===10 ? ($values['consignorKpp']??'') : '');
    if (count($buyers)!==1 || count($orgs)!==1) return [];
    $buyer=array_key_first($buyers);
    $org=array_key_first($orgs);
    $preferred=workspace_contract_preferred($buyer,$org,WORKSPACE_CONTRACT_CUSTOMER);
    $day=workspace_contract_date($values['waybillDate']??null) ?: date('Y-m-d');
    $options=[];
    static $indexedOwner;
    $indexedOwner??=(bool)wquery("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='onec_data_records' AND INDEX_NAME='onec_ezz_contract_owner' LIMIT 1")->fetchColumn();
    foreach (wquery("SELECT payload FROM onec_data_records WHERE resource='contracts' AND source_present=1
        AND payload->>'$.Owner_Key'=?".($indexedOwner ? ' AND ezz_contract_owner=?' : '').' ORDER BY record_date DESC,ref_key',
        $indexedOwner ? [$buyer,$buyer] : [$buyer]) as $record) {
        $row=json_decode($record['payload'],true,64,JSON_THROW_ON_ERROR);
        $choice=workspace_contract_identity($row);
        if (!$choice || $choice['kind']!==WORKSPACE_CONTRACT_CUSTOMER || $choice['org']!==$org
            || !empty($row['IsFolder']) || workspace_contract_status($row,$day)!=='Действует') continue;
        $number=trim((string)($row['Номер']??''));
        $date=workspace_contract_date($row['Дата']??null);
        $label=$number==='' ? trim((string)($row['Description']??'')) :
            $number.($date!=='' ? ' от '.implode('.',array_reverse(explode('-',$date))) : '');
        if ($label==='' || mb_strlen($label)>1000 || preg_match('/[\x00-\x1f]/',$label)) continue;
        $id=hash('sha256',$choice['ref']);
        $identities[$id]=$choice;
        $options[]=['id'=>$id,'label'=>$label,'preferred'=>$choice['ref']===$preferred];
    }
    return $options;
}

function workspace_trip_etrn_contract_selection(array $form,array $effective,mixed $selection,array $identities,bool $edited=false): ?array {
    if ($selection===null && (empty($form['canChooseContract']) || ($effective['forwarder']??'')!=='Да')) return null;
    $options=$form['contractChoices'];
    foreach (WORKSPACE_ETRN_CONTRACT_FIELDS as $name) {
        if (($form['fields']->{$name}['value']??'')===($effective[$name]??'')) continue;
        // A branch or date may have changed since the form was opened.
        $identities=[];
        $options=!empty($form['canChooseContract']) ? workspace_trip_etrn_contracts($effective,$identities) : [];
        break;
    }
    $matched=array_values(array_filter($options,static fn(array $option): bool=>$option['label']===($effective['customerContract']??null)));
    $id=is_array($selection) ? ($selection['id']??null) : (count($matched)===1 ? $matched[0]['id'] : null);
    if ($selection===null && $id===null) {
        if ($edited && $options && !empty($effective['customerContract'])) {
            throw new ApiError('etrn_field','Выберите договор из списка 1С.',422,['field'=>'customerContract']);
        }
        return null;
    }
    $option=is_string($id) ? (array_column($options,null,'id')[$id]??null) : null;
    $valid=$option && $option['label']===($effective['customerContract']??null) && ($effective['forwarder']??'')==='Да';
    if (!$valid) throw new ApiError('etrn_field','Договор больше не подходит. Проверьте стороны и выберите договор заново.',
        422,['field'=>'customerContract']);
    if (in_array(true,array_column($options,'preferred'),true)) return null;
    $choice=$identities[$id];
    return ['choice'=>$choice,'expected'=>['ref'=>workspace_contract_preferred($choice['party'],$choice['org'],$choice['kind'])]];
}

const WORKSPACE_ETRN_FIELDS_FOR_LATER=[...WORKSPACE_ETRN_SIGNING_TIME_FIELDS,'directives','redirectPhone','loadingOwnerPhone'];

function workspace_trip_etrn_preparation_rules(array $fields): array {
    $rules=['forwarder'=>[]];
    foreach (WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS as $name=>[,, $always]) {
        if ($always && !in_array($name,WORKSPACE_ETRN_FIELDS_FOR_LATER,true)) $rules[$name]=[];
        if (str_starts_with($name,'trailer') && $name!=='trailer') $rules[$name]=[['field'=>'trailer','filled'=>true]];
    }
    foreach (['customer','customerInn','customerContract','customerPhone'] as $name) {
        $rules[$name]=[['field'=>'forwarder','equals'=>'Да']];
    }
    foreach (['loaderName','loaderInn','loaderPhone'] as $name) $rules[$name]=[['field'=>'loaderMode','equals'=>'2']];
    foreach (['loadingOwnerName','loadingOwnerInn'] as $name) $rules[$name]=[['field'=>'loadingOwnerMode','equals'=>'2']];
    $rules['loadingOwnerReason']=[['field'=>'loadingOwnerMode','equals'=>'3']];
    foreach (['driverLicenseSeries','driverLicenseNumber','driverLicenseDate'] as $name) {
        $rules[$name]=[['field'=>'driverInn','filled'=>false]];
    }
    return array_intersect_key($rules,$fields);
}

function workspace_trip_etrn_validate_draft_field(string $name,string $value): void {
    workspace_trip_etrn_validate_field($name,$value);
    workspace_trip_etrn_diadoc_validate($name,$value);
}

function workspace_trip_etrn_readiness(array $fields,array $values,string $ownInn='',?array &$invalidFields=null,
    ?array &$missingFields=null,?array $confirmedAddresses=null): int {
    $rules=workspace_trip_etrn_preparation_rules($fields);
    $addressModes=workspace_trip_etrn_address_modes($values);
    $invalid=[];
    $gross=workspace_trip_etrn_weight_number($values['gross']??'');
    $net=workspace_trip_etrn_weight_number($values['net']??'');
    if ($gross!==null && $net!==null && $net>$gross) $invalid=['gross'=>true,'net'=>true];
    if ($ownInn!=='' && ($values['consignorInn']??'')!==$ownInn) $invalid['consignorInn']=true;
    $total=$filled=0;
    $invalidFields=$missingFields=[];
    foreach ($fields as $name=>$field) {
        if (in_array($name,WORKSPACE_ETRN_FIELDS_FOR_LATER,true)) continue;
        $side=workspace_trip_etrn_address_part_side($name);
        if ($side!=='' && $addressModes[$side]!=='structured') {
            $total++;
            $filled++;
            continue;
        }
        $required=isset($rules[$name]);
        foreach ($rules[$name]??[] as $rule) {
            $input=$values[$rule['field']]??'';
            $required=$required && (isset($rule['equals']) ? $input===$rule['equals'] : (trim($input)!=='')===$rule['filled']);
        }
        if (isset($rules[$name]) && !$required && empty($field['confirmPartyIdentity'])) continue;
        $required=$required || !empty($field['confirmPartyIdentity']);
        if ($required) $total++;
        $value=trim($field['value']);
        if ($value==='') {
            if ($required) $missingFields[]=$name;
            continue;
        }
        $unconfirmedAddress=$confirmedAddresses!==null && in_array($name,['origin','destination'],true)
            && $value!==($confirmedAddresses[$name]??null);
        if ($required && $unconfirmedAddress) $missingFields[]=$name;
        if (isset($invalid[$name]) || !empty($field['confirmPartyIdentity'])) {
            $invalidFields[]=$name;
            continue;
        }
        try {
            workspace_trip_etrn_validate_draft_field($name,$field['value']);
            if ($required && !$unconfirmedAddress) $filled++;
        } catch (ApiError $error) {
            if ($error->publicCode!=='etrn_field') throw $error;
            $invalidFields[]=$name;
        }
    }
    $readiness=$total ? intdiv(100*$filled,$total) : 0;
    return $invalidFields ? min($readiness,99) : $readiness;
}

function workspace_trip_etrn_draft_values(array $fields,array $sources,array $manualSources,array $stored,array $input,
    array &$edits): array {
    // Removing an optional customer also clears a blank identity field inherited from an older draft.
    foreach (['customer'=>'customerInn','customerInn'=>'customer'] as $name=>$other) {
        if (($edits[$name]??null)==='' && !array_key_exists($other,$edits)
            && !empty($fields[$other]['confirmPartyIdentity']) && $fields[$other]['value']==='') {
            $edits[$other]='';
        }
    }
    [$effective,,$identities,$confirmation]=workspace_trip_etrn_effective_fields($sources,$manualSources,$stored,$input,$edits);
    foreach (['origin','destination'] as $side) {
        $codeField=$side.'AddressCode';
        if (($fields[$codeField]['source']??null)!=='Справочник · код ФИАС подтверждён Контуром') continue;
        if (!workspace_trip_etrn_address_parts_match($side,$sources,$effective)) $effective[$codeField]='';
    }
    return [array_intersect_key(workspace_trip_etrn_phone_values($effective,$fields),$fields),$identities,$confirmation];
}

function workspace_trip_etrn_address_parts_match(string $side,array $source,array $effective): bool {
    foreach (WORKSPACE_ETRN_ADDRESS_PARTS as $part) {
        if (($source[$side.$part]??'')!==($effective[$side.$part]??'')) return false;
    }
    return true;
}

function workspace_trip_etrn_phone_values(array $values,array $fields): array {
    foreach (WORKSPACE_ETRN_PHONE_FIELDS as $name) {
        if (isset($fields[$name]) && ($values[$name]??'')==='') $values[$name]=WORKSPACE_ETRN_PHONE_NOT_SPECIFIED;
    }
    return $values;
}

function workspace_trip_etrn_draft_readiness(array $fields,array $effective,array $confirmation,string $ownInn,
    ?array &$invalidFields=null,?array &$missingFields=null,?bool &$restricted=null,?array $confirmedAddresses=null): int {
    $visible=$fields;
    $fields+=array_fill_keys(array_keys(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS),[]);
    foreach ($fields as $name=>&$field) {
        $field['value']=$effective[$name]??'';
        $field['confirmPartyIdentity']=isset($confirmation[$name]) && workspace_trip_etrn_pair_active($name,$effective);
    }
    unset($field);
    $readiness=workspace_trip_etrn_readiness($fields,$effective,$ownInn,$invalidFields,$missing,$confirmedAddresses);
    $missingFields=array_values(array_intersect($missing,array_keys($visible)));
    $restricted=count($missingFields)!==count($missing);
    return $readiness;
}

function workspace_trip_etrn_validate_preparation(array $table,array $record,array $body): array {
    $input=$body['fields']??null;
    if (!is_array($input) || count($input)>count(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS)) {
        throw new ApiError('etrn_data','Проверьте поля черновика.',422);
    }
    $view=workspace_trip_etrn_view($table,$record,$draftSources,loadContracts:false,loadDirectoryFields:false);
    if (!$view['editable']) throw new ApiError('forbidden','Для этого рейса черновик ДЛТК недоступен.',403);
    $fields=(array)$view['fields'];
    $edits=$invalidEdits=[];
    foreach ($input as $name=>$value) {
        if (!isset($fields[$name]) || !is_string($value) || mb_strlen($value)>1000 || preg_match('/[\x00-\x1f]/',$value)) {
            throw new ApiError('etrn_data','Проверьте поля черновика.',422);
        }
        if ($fields[$name]['readOnly']) continue;
        $value=trim($value);
        // An explicitly re-entered phone or transport value can match the original value.
        if ($value===$fields[$name]['value'] && !isset(WORKSPACE_ETRN_TRANSPORT_DEFAULTS[$name])
            && !in_array($name,WORKSPACE_ETRN_PHONE_FIELDS,true) && workspace_trip_etrn_address_part_side($name)==='') continue;
        $edits[$name]=$value;
        try {
            workspace_trip_etrn_validate_draft_field($name,$value);
        } catch (ApiError $error) {
            if ($error->publicCode!=='etrn_field') throw $error;
            $invalidEdits[]=$name;
        }
    }
    [$sources,$manualSources]=$draftSources;
    [$effective,,$confirmation]=workspace_trip_etrn_draft_values($fields,$sources,$manualSources,$draftSources['saved'],
        $draftSources['documentInput'],$edits);
    $readiness=workspace_trip_etrn_draft_readiness($fields,$effective,$confirmation,workspace_trip_etrn_identity()['inn'],
        $invalidFields,$missingFields,$restricted,$draftSources['confirmedAddresses']);
    if ($invalidEdits) {
        if (array_diff($invalidEdits,WORKSPACE_ETRN_SIGNING_TIME_FIELDS)) $readiness=min($readiness,99);
        $invalidFields=array_values(array_unique([...$invalidFields,...$invalidEdits]));
    }
    $transportKeys=array_intersect_key(WORKSPACE_ETRN_TRANSPORT_DEFAULTS,$fields);
    $transportValues=array_intersect_key($effective,$transportKeys)+array_fill_keys(array_keys($transportKeys),'');
    $capacities=array_intersect_key($transportValues,['vehicleCapacity'=>true,'trailerCapacity'=>true]);
    $phones=array_intersect_key($effective,array_fill_keys(WORKSPACE_ETRN_PHONE_FIELDS,true));
    $directorySources=$view['trial'] ? workspace_trip_etrn_directory_field_sources($table,$record,$fields,$draftSources,$effective) : [];
    $catalogFields=workspace_trip_etrn_matching_field_sources($draftSources['catalogSourceValues'],$effective,$edits);
    $defaultFields=workspace_trip_etrn_matching_field_sources($draftSources['editableDefaults'],$effective,$edits);
    $prefilledFields=$view['trial'] ? workspace_trip_etrn_prefilled_fields($fields,$sources,$effective,$edits) : [];
    return ['readiness'=>$readiness,'invalidFields'=>$invalidFields,'missingFields'=>$missingFields,'preparationRestricted'=>$restricted,
        'directoryWritableFields'=>array_keys($directorySources),'directorySources'=>(object)$directorySources,
        'directorySourceFields'=>$catalogFields,'editableDefaultFields'=>$defaultFields,'prefilledFields'=>$prefilledFields,
        'addressModes'=>workspace_trip_etrn_address_modes(array_intersect_key($effective,$fields)),
        'transportCapacities'=>(object)$capacities,'transportValues'=>(object)$transportValues,'phoneValues'=>(object)$phones];
}

function workspace_trip_etrn_matching_field_sources(array $sources,array $values,array $manual=[]): array {
    return array_keys(array_filter(array_diff_key($sources,$manual),static fn(string $name): bool=>
        $sources[$name]!=='' && $sources[$name]===($values[$name]??null),ARRAY_FILTER_USE_KEY));
}

function workspace_trip_etrn_prefilled_fields(array $fields,array $sources,array $values,array $edits=[]): array {
    $prefilled=array_intersect_key($sources,array_fill_keys(['forwarder','loaderMode','loadingOwnerMode'],true));
    foreach (WORKSPACE_ETRN_PHONE_FIELDS as $name) {
        if (($values[$name]??null)===WORKSPACE_ETRN_PHONE_NOT_SPECIFIED) $prefilled[$name]=WORKSPACE_ETRN_PHONE_NOT_SPECIFIED;
    }
    $eligible=array_filter($fields,static fn(array $field): bool=>!$field['readOnly'] && !$field['manual']);
    return workspace_trip_etrn_matching_field_sources(array_intersect_key($prefilled,$eligible),$values,$edits);
}

function workspace_trip_etrn_view(array $table,array $record,?array &$draftSources=null,bool $refreshParties=false,?array $projection=null,
    ?array &$directoryCache=null,bool $loadContracts=true,bool $loadDirectoryFields=true): array {
    $doc=$projection===null ? workspace_trip_etrn_document((int)$record['id']) : $projection['doc'];
    $clientNames=$projection===null ? workspace_trip_etrn_client_names($table,[(int)$record['id']]) : null;
    if ($projection===null && in_array($doc['phase']??null,[null,'local','discarded'],true)) {
        $doc=workspace_trip_etrn_existing($table,$record,workspace_trip_etrn_mirror_candidates([$record]),clientNames:$clientNames)??$doc;
    }
    if ($doc && $doc['box_id']!==workspace_trip_etrn_identity()['box']) {
        throw new ApiError('not_found','Связанный документ недоступен.',404);
    }
    $incomingOnly=$projection['incomingOnly']??workspace_trip_etrn_incoming_only($table,$record,$clientNames);
    if ($incomingOnly && !in_array($doc['phase']??null,['external','linked'],true)) $doc=null;
    $owner=$projection['owner']??workspace_trip_etrn_owner($table,$record,$incomingOnly,($doc['phase']??null)==='external');
    if ($owner==='unknown' && ($doc['phase']??null)==='external') $owner='client';
    $trip=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $cancelled=workspace_trip_cancelled_name(workspace_string($trip['A']??''));
    $issuerVisible=workspace_can('field','DX','view',$table['id']) && workspace_can('field','AA','view',$table['id']);
    $issuer=$trip['tripEtrnIssuer']??'';
    $issuer=$issuerVisible && is_string($issuer) && isset(WORKSPACE_ETRN_ISSUERS[$issuer]) ? $issuer : '';
    $issuerEditable=!$incomingOnly && !$cancelled && in_array($doc['phase']??null,[null,'discarded'],true)
        && workspace_trip_etrn_can_choose_issuer($table);
    $canDraft=!$incomingOnly && $owner==='dltk' && workspace_role_matrix_can('trip.etrn.prepare') && !$cancelled;
    $kontur=workspace_trip_etrn_kontur_enabled();
    $diadoc=$kontur || workspace_trip_etrn_diadoc_enabled();
    $definitions=WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS;
    $diadocUnavailable=false;
    $observerDetails=$routeDetails=$operators=$sourceLabels=$partyCards=[];
    $observerSources=$sentEzzFields=$draftDefaults=$addressEntries=$selectedAddresses=$storedAddresses=$sourceCatalogs=[];
    $trial=workspace_trip_etrn_identity()['demo'];
    $stage=workspace_trip_etrn_stage($doc);
    $konturDraft=$stage['draft'] && workspace_trip_etrn_kontur_saved($doc);
    $draftLocked=$canDraft && (($doc['phase']??null)==='local' || $konturDraft);
    $documentInput=$canDraft ? json_decode($doc['document_input']??'null',true,32,JSON_THROW_ON_ERROR) : null;
    $draftSnapshot=$draftLocked && is_array($documentInput['fields']??null) ? $documentInput['fields'] : [];
    $container=workspace_string($trip['H']??'');
    if ($draftLocked && is_string($documentInput['container']??null)) {
        $container=$documentInput['container'];
    }
    $commonDefaults=$trial && $canDraft ? workspace_trip_etrn_common_defaults() : [];
    $appliedCommonDefaults=in_array($doc['phase']??null,[null,'discarded'],true)
        ? $commonDefaults : ($documentInput['commonDefaults']??[]);
    if ($trial && $canDraft) $documentInput['commonDefaults']=$appliedCommonDefaults;
    $pending=($doc['phase']??null)==='pending';
    $pendingAddresses=$pending ? ($documentInput['directoryAddressSources']??null) : null;
    $legacyPending=$pending && $pendingAddresses===null;
    $sources=$canDraft ? workspace_trip_etrn_source_values($table,$record,$observerDetails,$routeDetails,$operators,true,
        $sourceLabels,$partyCards,$diadoc && ($doc['phase']??null)==='pending',$directoryCache,$sentEzzFields,$draftDefaults,$addressEntries,
        $sourceCatalogs) : [];
    $businessDefaults=[];
    foreach (['cargoCondition','package','seal','weightMethod'] as $name) {
        if (!$canDraft || !$trial) continue;
        $sources[$name]=$businessDefaults[$name]=$appliedCommonDefaults[$name]??$sources[$name];
        $sourceLabels[$name]='Общее значение по умолчанию для ЭТрН';
    }
    $ordinaryAddresses=array_intersect_key($sources,$addressEntries);
    if ($canDraft) {
        $sources['waybillDate']=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
        $sourceLabels['waybillDate']='Дата подготовки Т1';
        foreach (['origin','destination'] as $name) {
            preg_match('/^\s*(\d{6})(?:\D|$)/u',$sources[$name],$postal);
            $sources[$name.'Zip']=$postal[1]??'';
        }
    }
    $mirroredCargo=$doc['cargo']??[];
    if ($projection===null && $canDraft && workspace_trip_etrn_identity()['demo'] && in_array($doc['phase']??null,[null,'local','discarded'],true)
        && in_array('',array_intersect_key($sources,array_flip(['cargoPlaces','gross','net'])),true)) {
        $mirrored=workspace_trip_etrn_existing($table,$record,workspace_trip_etrn_mirror_candidates([$record],true),$sources);
        $mirroredCargo=$mirrored['cargo']??[];
    }
    foreach ($mirroredCargo as $name=>$value) {
        $column=WORKSPACE_TRIP_ETRN_FIELDS[$name][1];
        if (!workspace_can('field',$column,'view',$table['id'])) {
            unset($mirroredCargo[$name]);
            continue;
        }
        if (!$canDraft || ($sources[$name]??null)!=='') continue;
        if ($name==='cargoPlaces' && trim(workspace_string($trip['AJ']??''))!=='') continue;
        if ($name==='gross' && workspace_trip_etrn_weight_number($value)<workspace_trip_etrn_weight_number($sources['net'])) continue;
        if ($name==='net' && $sources['gross']!=='' &&
            workspace_trip_etrn_weight_number($value)>workspace_trip_etrn_weight_number($sources['gross'])) continue;
        $sources[$name]=$value;
        $sourceLabels[$name]='Титул 1 в Контур.Логистике';
    }
    if ($canDraft && in_array($doc['phase']??null,[null,'local','pending','discarded'],true)) {
        $refresh=$refreshParties && !$trial && !$draftLocked && !$pending;
        $sources=workspace_trip_etrn_enrich_addresses($sources,$sourceLabels,$directoryCache,$pendingAddresses,$legacyPending,
            $addressEntries,$selectedAddresses,$storedAddresses);
        $sources=workspace_trip_etrn_enrich_parties($sources,$operators,$refresh,$sourceLabels,$diadocUnavailable);
        $observerSources=workspace_trip_etrn_enrich_observers($observerDetails,$partyCards,$refresh,$sourceLabels,$diadocUnavailable);
    }
    $saved=$canDraft && $doc ? json_decode($doc['fields'],true,32,JSON_THROW_ON_ERROR) : [];
    unset($saved['observers'],$saved['loadingTimezone']);
    $manualSources=$canDraft ? workspace_trip_etrn_manual_sources($sources,$record,$routeDetails) : [];
    // A later T1 fill does not invalidate a manual entry tied to unchanged trip sources.
    if ((isset($sentEzzFields['gross']) || isset($sentEzzFields['net'])) && (isset($saved['gross']) || isset($saved['net']))) {
        [$beforeEzz]=workspace_trip_etrn_effective_fields($sources,$manualSources,$saved,$documentInput??[]);
        $gross=workspace_trip_etrn_weight_number(($beforeEzz['gross']??'') ?: ($sentEzzFields['gross']??''));
        $net=workspace_trip_etrn_weight_number(($beforeEzz['net']??'') ?: ($sentEzzFields['net']??''));
        if ($gross!==null && $net!==null && $net>$gross) unset($sentEzzFields['gross'],$sentEzzFields['net']);
    }
    $sentAddresses=[];
    foreach ($sentEzzFields as $name=>$value) {
        if ($name==='loadingPlan' || ($sources[$name]??'')!=='') continue;
        $sources[$name]=$value;
        unset($sourceCatalogs[$name]);
        $sourceLabels[$name]='Отправленный Т1 ЭЗЗ';
        if ($name==='origin') $routeDetails['origin']=$sentAddresses[$name]=$value;
        if ($name==='destination') {
            $routeDetails['deliveries']=[$value];
            $sentAddresses[$name]=$value;
        }
    }
    if ($sentAddresses) {
        foreach ($sentAddresses as $name=>$address) {
            preg_match('/^\s*(\d{6})(?:\D|$)/u',$address,$postal);
            $sentAddresses[$name.'Zip']=$postal[1]??'';
        }
        $sources=array_replace($sources,workspace_trip_etrn_enrich_addresses($sentAddresses,$sourceLabels,$directoryCache,
            $pendingAddresses,$legacyPending));
    }
    if ($canDraft && isset($refresh)) {
        foreach (['origin','destination'] as $side) {
            $address=$sources[$side]??'';
            $name=$side.'AddressCode';
            $code='';
            if (($doc['phase']??null)==='pending') {
                $snapshot=$documentInput['garSources'][$side]??[];
                if ($address===($snapshot['address']??null)) $code=workspace_trip_etrn_gar_id($snapshot['code']??null);
            } elseif (isset($selectedAddresses[$side])) {
                [$currentAddress]=workspace_trip_etrn_effective_fields($sources,$manualSources,$saved,$documentInput??[]);
                if (workspace_trip_etrn_address_parts_match($side,$sources,$currentAddress)) $code=$selectedAddresses[$side];
            } elseif (!isset($addressEntries[$side])) {
                $code=$directoryCache===null ? workspace_trip_etrn_gar_lookup($address,$refresh)
                    : ($directoryCache['gar'][$address][(int)$refresh]??=workspace_trip_etrn_gar_lookup($address,$refresh));
            }
            if ($code==='') continue;
            $sources[$name]=$code;
            $sourceLabels[$name]=isset($selectedAddresses[$side]) && !$pending ? 'Справочник · код ФИАС подтверждён Контуром'
                : 'ГАР · подтверждённый код адреса';
        }
    }
    if ($canDraft && isset($refresh)) {
        $inn=$sources['consignorInn']??'';
        $signer=$directoryCache===null ? workspace_trip_etrn_signer_defaults($inn,$refresh)
            : ($directoryCache['signer'][$inn][(int)$refresh]??=workspace_trip_etrn_signer_defaults($inn,$refresh));
        foreach ($signer as $name=>$value) $draftDefaults[$name]=[$value,'Подтверждённая МЧД ДЛТК для Т1'];
    }
    foreach ($draftDefaults as $name=>$default) {
        if (($sources[$name]??'')!=='') continue;
        [$value,$label]=$default;
        if (isset($default[2])) $sourceCatalogs[$name]=$default[2];
        if ($trial && in_array($name,['containerCode','mark','loadingPlaces'],true)) {
            $value=$businessDefaults[$name]=$appliedCommonDefaults[$name]??$value;
            $label='Общее значение по умолчанию для контейнерной ЭТрН';
        }
        $sources[$name]=$value;
        $sourceLabels[$name]=$label;
    }
    $columnLabels=array_column($table['columns'],'label','letter');
    $editable=$canDraft && in_array($doc['phase']??null,[null,'discarded'],true);
    // The provider confirms the same source revision while a prepared draft is pending.
    $useTransportDefaults=$editable || $draftLocked || $canDraft && $pending;
    $fixTractor=$editable || $draftLocked || ($useTransportDefaults && ($documentInput['fixedTractor']??false)===true);
    [$values,$previous,,$requiredConfirmation,$transportDefaults]=workspace_trip_etrn_effective_fields($sources,$manualSources,$saved,
        $documentInput??[],useTransportDefaults:$useTransportDefaults,fixTractor:$fixTractor);
    if ($pending && $pendingAddresses!==null) {
        foreach (['originAddressCode','destinationAddressCode'] as $name) {
            if (array_key_exists($name,$documentInput['fields']??[])) $values[$name]=$documentInput['fields'][$name];
        }
    }
    foreach (array_keys($transportDefaults) as $name) {
        $sourceLabels[$name]=match ($name) {
            'vehicleCapacity'=>'Вместимость тягача по умолчанию',
            'trailerCapacity'=>'Вместимость полуприцепа по умолчанию',
            default=>'Значение по умолчанию',
        };
    }
    if ($editable || $draftLocked) $values=workspace_trip_etrn_phone_values($values,$definitions);
    if ($draftSnapshot) {
        $values=array_replace($values,array_intersect_key($draftSnapshot,$definitions));
        foreach (WORKSPACE_ETRN_SIGNING_TIME_FIELDS as $name) $values[$name]=$draftSnapshot[$name]??'';
        $previous=$requiredConfirmation=[];
    }
    $partyUpdates=$editable && $projection===null ? workspace_trip_etrn_catalog_candidates($partyCards,$sources+$observerSources,
        $values+$observerSources,$sourceLabels) : [];
    $draftObservers=$observerDetails;
    if ($draftLocked && is_array($documentInput['observerParties']??null)) {
        $observerCatalog=vitrine_catalog_links($table)['AG']['id']??null;
        $draftObservers=$observerCatalog && workspace_can('field','AG','view',$table['id'])
            && workspace_can('catalog',(string)$observerCatalog,'view',$table['id']) ? $documentInput['observerParties'] : [];
    }
    $draftSources=[$sources,$manualSources,$draftObservers,$partyUpdates];
    $draftSources['signedEzzDriverChanged']=!empty($sourceLabels['_signedEzzDriverChanged']);
    $partySyncKey=$partyUpdates ? hash('sha256',wjson([(int)$record['id'],$partyUpdates])) : null;
    $fields=[];
    foreach ($canDraft ? $definitions : [] as $name=>[$label,$column,$required]) {
        if ($column!==null && !workspace_can('field',$column,'view',$table['id'])) continue;
        if ($column==='R' && !workspace_fleet_trip_documents_can_view((int)$table['id'])) continue;
        $stale=array_key_exists($name,$previous);
        $fixedTractor=$fixTractor && isset(WORKSPACE_ETRN_FIXED_TRACTOR[$name]);
        $source=$fixedTractor ? 'Фиксированное значение для ЭТрН' : ($sourceLabels[$name]??$columnLabels[$column??'']??null);
        $sourceValue=$fixedTractor ? WORKSPACE_ETRN_FIXED_TRACTOR[$name] : ($transportDefaults[$name]??$sources[$name]??null);
        $fields[$name]=['label'=>$label,'source'=>$source,'required'=>$required,
            'sourceStamp'=>hash('sha256',wjson([$sourceValue,$manualSources[$name]??null,
                $name==='destination' ? $routeDetails['deliveries'] : null])),'value'=>$values[$name]??'',
            'manual'=>array_key_exists($name,$saved) && !$stale && !$fixedTractor,
            'readOnly'=>$draftLocked || $fixedTractor || (!isset($businessDefaults[$name]) && in_array($name,WORKSPACE_TRIP_ETRN_FIXED_FIELDS,true)
                && (!$diadoc || !in_array($name,['number','orderNumber','orderDate'],true)))];
        $actualSource=$fields[$name]['manual'] ? 'Введено в черновике'
            : ($fixedTractor ? $source : ($sourceLabels[$name]??null));
        if (!$fields[$name]['manual'] && isset($sourceCatalogs[$name]) && !str_contains($actualSource??'',$sourceCatalogs[$name])) {
            $actualSource='«'.$sourceCatalogs[$name].'»';
        }
        if ($actualSource!==null && !in_array($fields[$name]['value'],['',WORKSPACE_ETRN_PHONE_NOT_SPECIFIED],true)) {
            $fields[$name]['actualSource']=$actualSource;
        }
        if ($stale) $fields[$name]['previousManual']=$previous[$name];
        if ($editable && in_array($name,WORKSPACE_ETRN_PHONE_FIELDS,true)) {
            $fields[$name]['emptyValue']=WORKSPACE_ETRN_PHONE_NOT_SPECIFIED;
        }
        if (isset($requiredConfirmation[$name]) && workspace_trip_etrn_pair_active($name,$values)) {
            $fields[$name]['confirmPartyIdentity']=str_ends_with($name,'Inn')
                ? 'Проверьте и укажите ИНН для нового наименования.' : 'Проверьте и укажите наименование для нового ИНН.';
        }
    }
    $rules=workspace_trip_etrn_preparation_rules($fields);
    foreach ($fields as $name=>&$field) $field['required']=($rules[$name]??null)===[];
    unset($field);
    $contractIdentities=[];
    $canChooseContract=$projection===null && $editable && isset($fields['customerContract'],$fields['customerInn'],$fields['consignorInn'])
        && workspace_role_matrix_can('catalog.contracts');
    $contractChoices=$canChooseContract && $loadContracts ? workspace_trip_etrn_contracts($values,$contractIdentities) : [];
    $draftSources[]=$contractIdentities;
    $draftSources['saved']=$saved;
    $draftSources['documentInput']=$documentInput??[];
    $draftSources['addressEntries']=$addressEntries;
    $draftSources['ordinaryAddresses']=$ordinaryAddresses;
    $confirmedAddresses=[];
    foreach (array_intersect_key($storedAddresses,$addressEntries,$fields) as $side=>$stored) {
        $confirmed=workspace_directory_edo_address($ordinaryAddresses[$side],$stored);
        if ($confirmed!==null) $confirmedAddresses[$side]=$confirmed['address'];
    }
    if ($draftSnapshot) {
        foreach (array_intersect_key($draftSnapshot,$fields,['origin'=>true,'destination'=>true]) as $side=>$address) {
            if (is_string($address) && $address!=='') $confirmedAddresses[$side]=$address;
        }
    }
    $draftSources['confirmedAddresses']=$confirmedAddresses;
    $edoAddresses=[];
    if ($projection===null && ($editable || $draftLocked)) {
        $links=vitrine_catalog_links($table);
        foreach (array_intersect_key($addressEntries,$fields) as $side=>$entryId) {
            $column=$side==='origin' ? 'E' : 'K';
            $catalogId=(int)($links[$column]['id']??0);
            $stored=$storedAddresses[$side]??null;
            $ordinary=$ordinaryAddresses[$side];
            $edoAddresses[$side]=[
                'stamp'=>workspace_trip_etrn_address_stamp($entryId,$ordinary,$stored),
                'originalAddress'=>$ordinary,
                'confirmedAddress'=>$confirmedAddresses[$side]??null,
                'confirmationIssue'=>workspace_directory_address_confirmation_issue($ordinary,$stored),
                'canCheck'=>$editable && workspace_trip_etrn_address_can_edit($table,$side,$catalogId),
            ];
            if (!$fields[$side]['manual'] && $fields[$side]['value']!=='') {
                $directory=$side==='origin' ? 'Терминалы' : 'Точки выгрузки';
                $addressColumn=$fields[$side]['value']===$edoAddresses[$side]['confirmedAddress']
                    ? ($side==='origin' ? 'I' : 'E').' «Адрес для ЭДО»'
                    : ($side==='origin' ? 'E «Адрес загрузки»' : 'B «Адрес»');
                $fields[$side]['actualSource']='«'.$directory.'» · '.$addressColumn;
                $sourceCatalogs[$side]=$directory;
            }
            $draftSources['addressCatalogs'][$side]=$catalogId;
        }
    }
    if ($draftLocked) {
        foreach ($confirmedAddresses as $side=>$address) {
            $edoAddresses[$side]['confirmedAddress']=$address;
        }
    }
    $label=$incomingOnly && !$cancelled && $doc===null ? WORKSPACE_ETRN_INCOMING_ONLY
        : workspace_trip_etrn_cell_label($stage,true,$cancelled,$owner,$issuerEditable);
    $cell=workspace_trip_etrn_cell_status($label,$projection['statuses']??workspace_trip_etrn_status_entries(),$stage);
    if (isset($stage['code'])) $stage['label']=$cell['label'];
    $invalidFields=[];
    $missingFields=[];
    $readiness=null;
    $restricted=false;
    if ($editable || $draftLocked) {
        $readiness=workspace_trip_etrn_draft_readiness($fields,array_intersect_key($values,$fields),$requiredConfirmation,
            workspace_trip_etrn_identity()['inn'],$invalidFields,$missingFields,$restricted,$confirmedAddresses);
    }
    if ($editable) {
        $cell=['label'=>$readiness.'%','fill'=>null,'readiness'=>$readiness];
    }
    $publicObserverFields=['label'=>true,'inn'=>true,'kpp'=>true];
    if (workspace_can('field',WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,'view',$table['id'])) {
        $publicObserverFields+=['participantId'=>true,'operator'=>true];
    }
    $signingEnabled=$projection===null && ($editable || $konturDraft) && workspace_trip_etrn_kontur_send_enabled();
    $signingRestricted=false;
    if ($signingEnabled) {
        $hasObservers=$editable
            ? trim(workspace_string($trip['AG']??''))!=='' || (bool)workspace_trip_ordered_party_ids('AG',$trip)
            : !empty($documentInput['observerParties']);
        $observersRestricted=false;
        if ($hasObservers) {
            $observerCatalog=vitrine_catalog_links($table)['AG']['id']??null;
            $observersRestricted=!isset($fields['observers'],$publicObserverFields['participantId']) || !$observerCatalog
                || !workspace_can('catalog',(string)$observerCatalog,'view',$table['id']);
        }
        $signingRestricted=$restricted || workspace_trip_etrn_kontur_signing_restricted(
            $editable ? $values : $draftSnapshot,$fields,$observersRestricted);
    }
    $carrierCard=$partyCards['carrier']??null;
    $carrierNameLookup=$editable && $projection===null && $carrierCard && $carrierCard['official']===''
        && workspace_carrier_fleet_can_edit($carrierCard['catalogId'])
        ? ['id'=>$carrierCard['id'],'inn'=>$carrierCard['inn']] : null;
    $draftSources['partyCards']=$partyCards;
    $draftSources['partyOperators']=$operators;
    $manualFields=array_diff_key($saved,$previous);
    $catalogSourceValues=array_diff_key(array_intersect_key($sources,$sourceCatalogs,$fields),$manualFields);
    $editableDefaults=$trial && $editable ? array_diff_key(array_intersect_key($businessDefaults+$transportDefaults,$fields),$manualFields) : [];
    $draftSources['catalogSourceValues']=$catalogSourceValues;
    $draftSources['commonDefaults']=$commonDefaults;
    $draftSources['editableDefaults']=$editableDefaults;
    $sourceInputs=[$sources,$manualSources,$observerDetails,$routeDetails];
    // Saving a manual value changes the draft, without changing its trip sources.
    $tripTransportDefaults=workspace_trip_etrn_default_transport($sources,[],$appliedCommonDefaults);
    if ($tripTransportDefaults) $sourceInputs[]=$tripTransportDefaults;
    if ($fixTractor) $sourceInputs[]=WORKSPACE_ETRN_FIXED_TRACTOR;
    $directorySources=$trial && $loadDirectoryFields && $editable && $projection===null
        ? workspace_trip_etrn_directory_field_sources($table,$record,$fields,$draftSources,$values) : [];
    return ['row'=>(int)$record['row_num'],'record'=>(int)$record['id'],'sourceRevision'=>hash('sha256',wjson($sourceInputs)),
        'owner'=>$owner,'phase'=>$doc['phase']??null,'revision'=>(int)($doc['revision']??0),
        'issuer'=>$issuer,'issuerEditable'=>$issuerEditable,
        'stage'=>$stage,'statusLabel'=>isset($stage['code']) || $incomingOnly && $doc===null && !$cancelled ? $cell['label']
            : workspace_trip_etrn_form_label($owner,$stage,$canDraft,$cancelled),
        'statusCell'=>$cell,
        'fields'=>(object)$fields,'requiredRules'=>(object)$rules,'invalidFields'=>$invalidFields,'missingFields'=>$missingFields,
        'preparationReadiness'=>$readiness,
        'preparationRestricted'=>$restricted,'addressModes'=>workspace_trip_etrn_address_modes(array_intersect_key($values,$fields)),
        'observers'=>array_map(static fn(array $observer): array=>
            array_intersect_key($observer,$publicObserverFields),$draftObservers),
        'route'=>$routeDetails,'edoAddresses'=>(object)$edoAddresses,'mirroredCargo'=>(object)$mirroredCargo,
        'container'=>$container,'date'=>workspace_trip_date_key($trip['F']??''),
        'editable'=>$editable,'draftLocked'=>$draftLocked,'cancelled'=>$cancelled,'incomingOnly'=>$incomingOnly,'partySyncKey'=>$partySyncKey,
        'directoryWritableFields'=>array_keys($directorySources),'directorySources'=>(object)$directorySources,
        'directorySourceFields'=>workspace_trip_etrn_matching_field_sources($catalogSourceValues,$values),
        'editableDefaultFields'=>workspace_trip_etrn_matching_field_sources($editableDefaults,$values),
        'prefilledFields'=>$trial && $editable ? workspace_trip_etrn_prefilled_fields($fields,$sources,$values) : [],
        'carrierNameLookup'=>$carrierNameLookup,
        'trialSigning'=>$projection===null && !$cancelled ? workspace_trip_etrn_trial_signing_info($doc,$incomingOnly) : null,
        'contractChoices'=>$contractChoices,'canChooseContract'=>$canChooseContract,
        'canRetry'=>$canDraft && ($doc['phase']??null)==='pending',
        'canDiscard'=>!$incomingOnly && $owner==='dltk' && workspace_role_matrix_can('trip.etrn.prepare') && workspace_trip_etrn_can_discard($doc),
        'trial'=>$trial,'diadoc'=>$diadoc,'diadocUnavailable'=>$diadocUnavailable,
        'draftService'=>$kontur ? 'Контур.Логистика' : ($diadoc ? 'Диадок' : null),
        'diadocDraft'=>workspace_trip_etrn_diadoc_is_linked($doc),
        'konturDraft'=>$konturDraft,
        'signingRestricted'=>$signingRestricted,
        'canPrepareAndSignT1'=>$editable && $signingEnabled && !$signingRestricted,
        'canSendT1'=>$canDraft && $konturDraft && ($stage['state']??null)==='new' && empty($documentInput['konturSendAttempt'])
            && $signingEnabled && !$signingRestricted,
        'sendT1Pending'=>$konturDraft && !empty($documentInput['konturSendAttempt']),
        'konturDraftDeleted'=>($stage['state']??null)==='draft-deleted',
        'diadocPartial'=>($konturDraft || workspace_trip_etrn_diadoc_is_linked($doc))
            && !empty($documentInput['diadocPartial'])];
}

function workspace_trip_etrn_resolve_carrier_name(array $table,array $record,array $body,?callable $lookup=null): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $view=workspace_trip_etrn_view($table,$record,loadContracts:false);
    $expected=$view['carrierNameLookup'];
    if (!$expected || ($body['id']??null)!==$expected['id'] || ($body['inn']??null)!==$expected['inn']) {
        throw new ApiError('etrn_carrier_changed','Перевозчик изменился. Откройте актуальную форму.',409);
    }
    $lookup??=static fn(string $inn): string=>workspace_ezz_dadata_carrier_name($inn,true,verifiedIdentity:true);
    $name=$lookup($expected['inn']);
    if ($name==='') return ['saved'=>false];
    return workspace_transaction(static function () use ($table,$record,$expected,$name): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_trip_etrn_require($table);
        workspace_role_matrix_require('trip.etrn.prepare');
        $fresh=wquery('SELECT * FROM records WHERE table_id=? AND id=? AND archived=0 FOR UPDATE',
            [$table['id'],$record['id']])->fetch();
        if (!$fresh || workspace_trip_etrn_view($table,$fresh,loadContracts:false)['carrierNameLookup']!==$expected) return ['saved'=>false];
        $candidate=workspace_trip_carrier_name_candidate($table,$expected['id'],true);
        if (!$candidate || $candidate['inn']!==$expected['inn'] || $candidate['name']!=='' ||
            !workspace_carrier_fleet_can_edit($candidate['catalog'])) return ['saved'=>false];
        workspace_trip_remember_carrier_name($candidate,$name);
        return ['saved'=>true];
    },stableAccess:true);
}

function workspace_trip_etrn_can_discard(?array $doc,bool $lock=false): bool {
    if (!$doc || !in_array($doc['phase'],['local','linked'],true)) return false;
    $identity=workspace_trip_etrn_identity();
    if ($doc['box_id']!==$identity['box'] || ((int)$doc['actor_id']!==(int)workspace_current_user()['id']
        && !in_array('superadmin',workspace_current_role_codes(),true))) return false;
    if ($doc['phase']==='local') {
        return $doc['document_id']===null && $doc['title_id']===null && $doc['transportation_id']===null
            && $doc['etrn_uid']===null && $doc['provider_snapshot']===null;
    }
    if (!empty($doc['diadoc_message_id'])) {
        return workspace_trip_etrn_diadoc_enabled() && workspace_trip_etrn_diadoc_is_linked($doc);
    }
    if (workspace_trip_etrn_kontur_saved($doc)) {
        $status=wquery("SELECT summary->>'$.status' FROM kontur_logistics_transportations WHERE box_id=? AND transportation_id=?"
            .($lock ? ' FOR UPDATE' : ''),
            [$doc['box_id'],$doc['transportation_id']])->fetchColumn();
        return is_string($status) && strcasecmp($status,'DraftDeleted')===0;
    }
    if (!$identity['demo']) return false;
    require_once __DIR__.'/WorkspaceTripEtrnTrial.php';
    return workspace_trip_etrn_trial_discardable($doc,$lock);
}

function workspace_trip_etrn_discard(array $table,array $record,array $current): void {
    if ($current['phase']==='linked' && empty($current['diadoc_message_id']) && workspace_trip_etrn_identity()['demo']) {
        wquery('DELETE FROM trip_etrn_trial_responses WHERE operation_id=? AND box_id=?',
            [$current['operation_id'],$current['box_id']]);
    }
    $keepPreparation=$current['phase']==='local' || workspace_trip_etrn_kontur_saved($current);
    wquery("UPDATE trip_etrn_drafts SET phase='discarded',operation_id=?,revision=revision+1,fields=?,
        document_id=NULL,title_id=NULL,transportation_id=NULL,etrn_uid=NULL,document_input=?,provider_snapshot=NULL,
        diadoc_box_id=NULL,diadoc_message_id=NULL,diadoc_entity_id=NULL
        WHERE record_id=?", [workspace_trip_etrn_operation_id(),$keepPreparation ? $current['fields'] : '{}',
            $keepPreparation ? $current['document_input'] : null,$record['id']]);
    workspace_audit(['tableId'=>$table['id'],'recordId'=>$record['id'],'row'=>$record['row_num'],'column'=>'DY',
        'label'=>'Черновик ЭТрН','category'=>'trip_etrn','action'=>'delete','before'=>$current['phase'],
        'after'=>'discarded','operationId'=>$current['operation_id']]);
}

function workspace_trip_etrn_save(array $table,array $record,array $body,?callable $diadocRequest=null,?callable $konturRequest=null): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    return workspace_trip_etrn_with_document_lock((int)$record['id'],static fn(): array=>
        workspace_trip_etrn_save_locked($table,$record,$body,$diadocRequest,$konturRequest));
}

function workspace_trip_etrn_with_document_lock(int $recordId,callable $operation): array {
    $lock='dltk-etrn-'.substr(hash('sha256',runtime_config()['DB_NAME'].'/'.$recordId),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) {
        throw new ApiError('etrn_busy','Запрос по этому черновику ещё выполняется. Повторите проверку.',409);
    }
    try {
        return $operation();
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

function workspace_trip_etrn_transport_targets(array $table,array $record,array $sources,array $effective,bool $includeKnown=false): ?array {
    $fields=[];
    $trip=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    [$tractor,$trailer]=array_pad(explode('/',(string)($trip['O']??''),2),2,'');
    $tripPlates=['vehicle'=>$tractor,'trailer'=>$trailer];
    foreach (['vehicle'=>['vehicleModel','tractors'],'trailer'=>['trailerModel','trailers']] as $type=>[$field,$list]) {
        $assigned=workspace_fleet_plate_format($sources[$type]??'',$type==='trailer');
        if ((!$includeKnown && ($sources[$field]??'')!=='') || $assigned===null
            || workspace_fleet_plate_key($assigned)!==workspace_fleet_plate_key($tripPlates[$type])
            || workspace_fleet_plate_key($assigned)!==workspace_fleet_plate_key($effective[$type]??'')) continue;
        $fields[$field]=['list'=>$list,'plate'=>$assigned];
    }
    if (!$fields || ($effective['carrier']??'')!==($sources['carrier']??'')
        || ($effective['carrierInn']??'')!==($sources['carrierInn']??'')) return null;
    $links=vitrine_catalog_links($table);
    if (!workspace_trip_transport_can_edit($table,$links)) return null;
    $carrierId=(int)wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='S'",[$record['id']])->fetchColumn();
    if (!$carrierId) return null;
    return ['carrier'=>$carrierId,'tableId'=>(int)$table['id'],'assignment'=>$trip['O']??'','fields'=>$fields];
}

function workspace_trip_etrn_transport_brands(array $table,array $record,array $sources,array $effective,array $manual): ?array {
    $targets=workspace_trip_etrn_transport_targets($table,$record,$sources,$effective);
    $models=[];
    foreach (($targets['fields']??[]) as $name=>$target) {
        $brand=$manual[$name]??'';
        if ($brand==='' || mb_strlen($brand)>160) continue;
        $models[$target['list']]=['plate'=>$target['plate'],'brand'=>$brand];
    }
    if (!$models) return null;
    unset($targets['fields']);
    return $targets+['models'=>$models];
}

function workspace_trip_etrn_remember_preparation(array $input,int $recordId): void {
    if (isset($input['contractChoice']) && workspace_role_matrix_can('catalog.contracts')) {
        $choice=$input['contractChoice'];
        $row=workspace_contract_load($choice['ref']);
        $date=workspace_contract_date($input['fields']['waybillDate']??null) ?: date('Y-m-d');
        if ($row && workspace_contract_identity($row)==$choice && workspace_contract_status($row,$date)==='Действует') {
            workspace_contract_remember($choice,$input['contractChoiceExpected']??null);
        }
    }
    $transport=$input['transportBrands']??null;
    if (!$transport) return;
    $table=workspace_table('vyvoz');
    if (workspace_trip_etrn_store_transport_brands($table,$recordId,$transport)) {
        workspace_trip_etrn_restamp_transport_manuals($table,$recordId,$input,$transport['manualSource']??null);
    }
}

function workspace_trip_etrn_store_transport_brands(array $table,int $recordId,array $transport): bool {
    $links=vitrine_catalog_links($table);
    if ($table['id']!==$transport['tableId'] || !workspace_trip_transport_can_edit($table,$links)) return false;
    $record=wquery("SELECT r.values_json,p.entry_id FROM records r JOIN record_references p ON p.record_id=r.id AND p.field_key='S'
        WHERE r.id=? AND r.table_id=? AND r.archived=0 FOR UPDATE OF r,p",[$recordId,$table['id']])->fetch();
    if (!$record || (int)$record['entry_id']!==$transport['carrier']) return false;
    $trip=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    if (($trip['O']??'')!==$transport['assignment']) return false;
    $carrierId=$transport['carrier'];
    try {
        $entry=workspace_carrier_fleet_entry((int)$links['S']['id'],$carrierId,true);
    } catch (ApiError $error) {
        if ($error->httpStatus!==404) throw $error;
        return false;
    }
    if (!$entry['active']) return false;
    $state=workspace_client_catalog_metadata('carrier_fleet_'.$carrierId,true);
    $previous=workspace_carrier_fleet_lists($state);
    $lists=$previous;
    foreach ($transport['models'] as $type=>$model) {
        $key=workspace_fleet_plate_key($model['plate']);
        $matches=array_keys(array_filter($lists[$type],static fn(array $item): bool=>workspace_fleet_plate_key($item['plate'])===$key));
        if (count($matches)>1) {
            if (array_key_exists('expected',$model)) workspace_directory_conflict();
            continue;
        }
        if (!$matches && count($lists[$type])<1000 && ($model['expected']??'')==='') {
            unset($model['expected']);
            $lists[$type][]=array_replace($model,['brand'=>mb_strtoupper($model['brand'])]);
        } elseif ($matches && trim($lists[$type][$matches[0]]['brand'])===($model['expected']??'')) {
            $lists[$type][$matches[0]]['brand']=mb_strtoupper($model['brand']);
        } elseif (array_key_exists('expected',$model)) {
            workspace_directory_conflict();
        }
    }
    if ($lists===$previous) return false;
    workspace_carrier_fleet_store($carrierId,$state,$previous,$lists);
    return true;
}

function workspace_trip_etrn_restamp_transport_manuals(array $table,int $recordId,array $input,?string $stamp,
    array $clearBrands=[]): void {
    $manualSources=$input['manualSources']??[];
    $manualSources=array_diff_key($manualSources,array_fill_keys($clearBrands,true));
    $restamp=$stamp===null ? [] : array_filter($manualSources,static fn(string $manualStamp): bool=>$manualStamp===$stamp);
    if ($restamp) {
        $fresh=workspace_trip_etrn_record($table,$recordId,true);
        workspace_trip_etrn_view($table,$fresh,$updatedSources,loadContracts:false);
        $manualSources=array_replace($manualSources,array_intersect_key($updatedSources[1],$restamp));
    }
    if ($clearBrands) {
        $paths=implode(',',array_fill(0,count($clearBrands),'?'));
        wquery("UPDATE trip_etrn_drafts SET fields=JSON_REMOVE(fields,$paths),
            document_input=JSON_SET(document_input,'$.manualSources',CAST(? AS JSON))
            WHERE record_id=?",[...array_map(static fn(string $name): string=>'$.'.$name,$clearBrands),
                wjson((object)$manualSources),$recordId]);
    } elseif ($restamp) {
        wquery("UPDATE trip_etrn_drafts SET document_input=JSON_SET(document_input,'$.manualSources',CAST(? AS JSON))
            WHERE record_id=?",[wjson($manualSources),$recordId]);
    }
}

function workspace_trip_etrn_lock_preparation_record(array $input,int $recordId): void {
    if (!empty($input['transportBrands'])) wquery('SELECT id FROM records WHERE id=? FOR UPDATE',[$recordId])->fetchColumn();
}

function workspace_trip_etrn_save_locked(array $table,array $record,array $body,?callable $diadocRequest,?callable $konturRequest=null): array {
    $identity=workspace_trip_etrn_identity();
    $kontur=workspace_trip_etrn_kontur_enabled();
    $diadoc=$kontur || workspace_trip_etrn_diadoc_enabled();
    $definitions=WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS;
    if (!workspace_trip_etrn_uuid($identity['box'])) {
        throw new ApiError('etrn_box','Для подготовки Т1 нужен ящик ДЛТК.',422);
    }
    $revision=$body['revision']??null;
    $edits=$body['fields']??null;
    $intent=$body['intent']??'save';
    if (!is_int($revision) || !is_array($edits) || count($edits)>count($definitions)
        || !in_array($intent,['save','saveDraft','saveKonturDraft','recover','discard'],true) || !in_array($intent,['save','saveDraft','saveKonturDraft'],true) && $edits
        || $intent==='discard' && ($body['confirmed']??null)!==true) {
        throw new ApiError('etrn_data','Проверьте данные черновика.',422);
    }
    if ($intent==='saveKonturDraft' && !$kontur) {
        throw new ApiError('etrn_kontur_disabled','Создание черновиков в Контур.Логистике отключено.',409);
    }
    $id=(int)$record['id'];
    [$doc,$record]=workspace_transaction(static function() use($id,$table,$identity,$revision,$edits,$body,$intent,$diadoc,$kontur,$definitions): array {
        $fresh=wquery('SELECT * FROM records WHERE id=? AND table_id=? AND archived=0 FOR UPDATE',[$id,$table['id']])->fetch();
        if (!$fresh) {
            throw new ApiError('not_found','Рейс больше не доступен.',404);
        }
        if (workspace_trip_etrn_incoming_only($table,$fresh)) {
            throw new ApiError('etrn_client_incoming_only','Для этого клиента работаем с входящей ЭТрН.',409);
        }
        $form=workspace_trip_etrn_view($table,$fresh,$draftSources,loadContracts:in_array($intent,['save','saveDraft','saveKonturDraft'],true));
        [$sources,$manualSources,$observerDetails]=$draftSources;
        if (($body['record']??null)!==$id) throw new ApiError('etrn_revision','Рейс изменился. Откройте актуальную строку.',409);
        $current=workspace_trip_etrn_document($id);
        $currentRevision=(int)($current['revision']??0);
        $phase=$current['phase']??null;
        if ($intent==='discard') {
            if ($currentRevision!==$revision) {
                throw new ApiError('etrn_revision','Черновик уже изменён. Откройте актуальную версию.',409);
            }
            if ($form['owner']!=='dltk' || !$form['canDiscard'] || $form['phase']!==$phase
                || !workspace_trip_etrn_can_discard($current,true)) {
                throw new ApiError('forbidden','Удаление черновика для этого рейса недоступно.',403);
            }
            if (!empty($current['diadoc_message_id'])) return [$current+['completeDiadoc'=>true],$fresh];
            workspace_trip_etrn_discard($table,$fresh,$current);
            return [[], $fresh];
        }
        if ($form['draftLocked'] && (in_array($intent,['saveDraft','saveKonturDraft'],true) || $edits || ($body['contractSelection']??null)!==null)) {
            throw new ApiError('etrn_draft_locked','Откатите черновик, чтобы изменить поля.',409,['reviewSources'=>true]);
        }
        $submitSavedDraft=$form['draftLocked'] && $intent==='save';
        if ($form['owner']!=='dltk' || !$form['editable'] && !$submitSavedDraft && !$form['canRetry'] && $form['phase']!=='linked') {
            throw new ApiError('forbidden','Для этого рейса черновик ДЛТК недоступен.',403);
        }
        if ($intent==='recover' && $phase==='linked' && $currentRevision===$revision+1) {
            return [$current,$fresh];
        }
        if ($intent==='recover' && $phase==='pending' && $currentRevision===$revision && $identity['demo']) {
            $resolved=workspace_trip_etrn_trial_resolve($current,$form['sourceRevision']);
            return [$current+['needsReview'=>!$resolved],$fresh];
        }
        if ($intent==='recover' && $phase==='pending' && $currentRevision===$revision) {
            $submitted=json_decode($current['document_input']??'null',true,32,JSON_THROW_ON_ERROR);
            $provider=($submitted['draftProvider']??null)==='kontur' ? 'completeKontur' : 'completeDiadoc';
            return [$current+[$provider=>true,'sourceNow'=>$form['sourceRevision']],$fresh];
        }
        if ($intent==='recover' || in_array($phase,['pending','linked'],true) || $currentRevision!==$revision) {
            throw new ApiError('etrn_revision','Черновик уже изменён. Откройте актуальную версию.',409);
        }
        if (($body['sourceRevision']??null)!==$form['sourceRevision']) {
            throw new ApiError('etrn_sources','Данные рейса изменились. Сверьте обновлённые поля.',409,['reviewSources'=>true]);
        }
        $visible=(array)$form['fields'];
        $manual=[];
        foreach ($edits as $name=>$value) {
            if (!isset($visible[$name]) || $visible[$name]['readOnly'] || !is_string($value) || mb_strlen($value)>1000
                || preg_match('/[\x00-\x1f]/',$value)) {
                throw new ApiError('etrn_data','Проверьте поля черновика.',422);
            }
            $manual[$name]=trim($value);
            workspace_trip_etrn_validate_draft_field($name,$manual[$name]);
        }
        $stored=$current ? json_decode($current['fields'],true,32,JSON_THROW_ON_ERROR) : [];
        unset($stored['observers'],$stored['loadingTimezone']);
        $previousInput=$draftSources['documentInput'];
        [$effective,$identities,$pairConfirmation]=workspace_trip_etrn_draft_values($visible,$sources,$manualSources,$stored,$previousInput,$manual);
        if ($submitSavedDraft && is_array($previousInput['fields']??null)) {
            $effective=array_replace($effective,array_intersect_key($previousInput['fields'],$visible));
            $pairConfirmation=[];
        }
        $choice=workspace_trip_etrn_contract_selection($form,$effective,$body['contractSelection']??null,$draftSources[4],
            isset($manual['customerContract']) && $manual['customerContract']!==($visible['customerContract']['value']??''));
        $stored=array_replace($stored,$manual);
        if (($effective['consignorInn']??'')!=='' && $effective['consignorInn']!==$identity['inn']) {
            throw new ApiError('etrn_field','ИНН грузоотправителя должен соответствовать ящику ДЛТК.',422,['field'=>'consignorInn']);
        }
        $gross=workspace_trip_etrn_weight_number($effective['gross']??'');
        $net=workspace_trip_etrn_weight_number($effective['net']??'');
        if ($gross!==null && $net!==null && $net>$gross) {
            throw new ApiError('etrn_field','Масса нетто превышает массу брутто.',422,['field'=>'net']);
        }
        $readiness=workspace_trip_etrn_draft_readiness($visible,$effective,$pairConfirmation,$identity['inn'],
            $invalidFields,$missingFields,$restricted,$draftSources['confirmedAddresses']);
        if ($readiness!==100) {
            throw new ApiError('etrn_not_ready','Черновик можно сохранить при 100% готовности. Сейчас '.$readiness.'%.',422,
                ['readiness'=>$readiness,'field'=>$invalidFields[0]??$missingFields[0]??null,'preparationRestricted'=>$restricted]);
        }
        $missing=[];
        $requiredDiadoc=$diadoc ? workspace_trip_etrn_diadoc_required($effective) : [];
        $addressModes=workspace_trip_etrn_address_modes($effective);
        foreach ($definitions as $name=>[$label,,$required]) {
            $side=workspace_trip_etrn_address_part_side($name);
            if ($side!=='' && $addressModes[$side]!=='structured') continue;
            if (($required || in_array($name,$requiredDiadoc,true) || in_array($name,WORKSPACE_ETRN_SIGNING_TIME_FIELDS,true)
                || isset($pairConfirmation[$name]) && workspace_trip_etrn_pair_active($name,$effective)
                || ($effective['forwarder']??'')==='Да' && in_array($name,['customer','customerInn','customerContract'],true))
                && ($effective[$name]??'')==='') $missing[]=$label;
        }
        $unconfirmedParty=array_filter(array_keys($pairConfirmation),
            static fn(string $field): bool=>workspace_trip_etrn_pair_active($field,$effective));
        $konturReady=in_array($intent,['save','saveKonturDraft'],true) && $kontur && !$unconfirmedParty
            && ($effective['consignorInn']??'')!=='' && $identity['inn']!=='';
        if ($kontur && ($effective['consignorEdo']??'')==='') {
            $unconfirmedParty[]='consignorEdo';
            $konturReady=false;
        }
        $draftIssue=$diadocXml=null;
        if ($konturReady) {
            try {
                $draftFields=$effective;
                foreach (workspace_trip_etrn_signing_time_errors($effective) as $name=>$issue) $draftFields[$name]='';
                $diadocXml=workspace_trip_etrn_diadoc_xml($draftFields+['container'=>$form['container']]);
                if ($draftFields!==$effective) $missing[]='Время погрузки';
            } catch (ApiError $error) {
                if ($error->publicCode!=='etrn_field') throw $error;
                $draftIssue=$error->publicMessage;
                $field=$error->details['field']??null;
                if (isset($visible[$field])) $unconfirmedParty[]=$field;
                $konturReady=false;
            }
        }
        if ($intent==='saveKonturDraft' && !$konturReady) {
            $field=reset($unconfirmedParty) ?: 'consignorInn';
            throw new ApiError('etrn_field',$draftIssue??'Сверьте реквизиты отправителя для сохранения черновика в Контуре.',
                422,['field'=>$field]);
        }
        $next=$konturReady || ($intent==='save' && $identity['demo'] && !$missing) ? 'pending' : 'local';
        $actor=(int)workspace_current_user()['id'];
        $savedSources=array_replace($previousInput['manualSources']??[],array_intersect_key($manualSources,$manual));
        if (isset($savedSources['loadingPlan']) && in_array($savedSources['loadingPlan'],
            [$manualSources['legacyLoadingPlan']??null,$manualSources['legacySlotLoadingPlan']??null],true)) {
            $savedSources['loadingPlan']=$manualSources['loadingPlan'];
        }
        foreach (['loadingArrival','loadingDeparture'] as $name) {
            if (isset($savedSources[$name],$manualSources['legacyLoadingFacts'])
                && $savedSources[$name]===$manualSources['legacyLoadingFacts']) $savedSources[$name]=$manualSources[$name];
        }
        $savedIdentities=array_replace($previousInput['partyIdentities']??[],array_intersect_key($identities,$manual));
        $documentInput=['sourceRevision'=>$form['sourceRevision'],'manualSources'=>array_intersect_key($savedSources,$stored),
            'partyIdentities'=>array_intersect_key($savedIdentities,$stored),'pairConfirmation'=>$pairConfirmation,
            'fields'=>$konturReady ? $draftFields : (($next==='local' || !$missing) ? $effective : null),
            'observerParties'=>$observerDetails,'container'=>$form['container'],'fixedTractor'=>true,
            'directoryAddressSources'=>[]];
        if ($identity['demo']) $documentInput['commonDefaults']=$previousInput['commonDefaults']??[];
        foreach (['origin','destination'] as $side) {
            if (($sources[$side]??'')==='') continue;
            $parts=[];
            foreach ($sources as $field=>$value) {
                if (workspace_trip_etrn_address_part_side($field)===$side) $parts[substr($field,strlen($side))]=$value;
            }
            $documentInput['directoryAddressSources'][$side]=['address'=>$sources[$side],'parts'=>$parts];
            $ordinary=$draftSources['ordinaryAddresses'][$side]??null;
            if ($ordinary!==null && $ordinary!==$sources[$side]) {
                $documentInput['directoryAddressSources'][$side]['sourceAddress']=$ordinary;
            }
            if (empty($sources[$side.'AddressCode'])) continue;
            $documentInput['garSources'][$side]=['address'=>$sources[$side],'code'=>$sources[$side.'AddressCode']];
        }
        if ($konturReady) {
            $documentInput['diadocPartial']=(bool)$missing;
            $documentInput['diadocXml']=$diadocXml;
            $documentInput['draftProvider']='kontur';
        }
        if ($choice) {
            $documentInput['contractChoice']=$choice['choice'];
            $documentInput['contractChoiceExpected']=$choice['expected'];
        }
        $remember=$documentInput;
        $documentInput=wjson($documentInput);
        if ($form['issuer']==='' && $form['issuerEditable']) {
            $fresh=workspace_trip_etrn_store_issuer($table,$fresh,'dltk','');
        }
        if (!$current) {
            wquery('INSERT INTO trip_etrn_drafts (record_id,operation_id,box_id,phase,fields,document_input,actor_id) VALUES (?,?,?,?,?,?,?)',
                [$id,workspace_trip_etrn_operation_id(),$identity['box'],$next,wjson($stored),$documentInput,$actor]);
        } else {
            $creator=$phase==='discarded' ? $actor : $current['actor_id'];
            wquery('UPDATE trip_etrn_drafts SET phase=?,fields=?,document_input=?,revision=revision+1,actor_id=? WHERE record_id=?',
                [$next,wjson($stored),$documentInput,$creator,$id]);
        }
        if ($next==='local') workspace_trip_etrn_remember_preparation($remember,$id);
        $doc=workspace_trip_etrn_document($id);
        if ($next==='pending' && $diadoc) {
            return [$doc+[($kontur ? 'completeKontur' : 'completeDiadoc')=>true,'sourceNow'=>$form['sourceRevision']],$fresh];
        }
        if ($next==='pending') workspace_trip_etrn_trial_resolve($doc,$form['sourceRevision']);
        if ($diadoc) {
            $requiredForDraft=$unconfirmedParty;
            if (($effective['consignorInn']??'')==='' || $identity['inn']==='') $requiredForDraft[]='consignorInn';
            $missing=array_column(array_intersect_key($definitions,array_fill_keys($requiredForDraft,true)),0);
        }
        return [$doc+['missing'=>$intent==='saveDraft' ? [] : $missing,'draftIssue'=>$draftIssue],$fresh];
    });
    if (!empty($doc['completeDiadoc'])) {
        workspace_trip_etrn_diadoc_complete($doc,['sourceRevision'=>$doc['sourceNow']??null],$table,$record,$diadocRequest,allowCreation:false);
    }
    if (!empty($doc['completeKontur'])) {
        workspace_trip_etrn_kontur_complete($doc,$table,$record,$diadocRequest,$konturRequest);
    }
    if (!empty($doc['needsReview'])) {
        throw new ApiError('etrn_revision','Рейс изменился. Сверьте реквизиты перед созданием Т1.',409,['reopened'=>true]);
    }
    return workspace_trip_etrn_view($table,$record)+['missing'=>$doc['missing']??[],'draftIssue'=>$doc['draftIssue']??null];
}

function workspace_trip_etrn_trial_resolve(array $doc,string $sourceRevision): bool {
    require_once __DIR__.'/WorkspaceTripEtrnTrial.php';
    $input=json_decode($doc['document_input']??'null',true,32,JSON_THROW_ON_ERROR);
    $result=workspace_trip_etrn_trial_find($doc['operation_id'],$doc['box_id']);
    if (!$result) {
        if (($input['sourceRevision']??null)!==$sourceRevision) {
            // The test provider and the draft are locked by the same trip transaction.
            wquery("UPDATE trip_etrn_drafts SET phase='local',operation_id=?,document_input=?,revision=revision+1 WHERE record_id=?",
                [workspace_trip_etrn_operation_id(),wjson(['manualSources'=>$input['manualSources']??[],
                    'partyIdentities'=>$input['partyIdentities']??[],'pairConfirmation'=>$input['pairConfirmation']??[]]),$doc['record_id']]);
            return false;
        }
        $result=workspace_trip_etrn_trial_create($doc,$input['fields']);
    }
    if ($result===null) return true;
    if ($result['operation']!==$doc['operation_id'] || $result['box']!==$doc['box_id']
        || !workspace_trip_etrn_uuid($result['document']) || !workspace_trip_etrn_uuid($result['title'])
        || !workspace_trip_etrn_uuid($result['transportation'])) {
        throw new ApiError('etrn_identity','Не удалось подтвердить связь черновика с рейсом.',409);
    }
    wquery("UPDATE trip_etrn_drafts SET phase='linked',document_id=?,title_id=?,transportation_id=?,
        provider_snapshot=?,revision=revision+1 WHERE record_id=? AND phase='pending' AND operation_id=? AND box_id=?",
        [$result['document'],$result['title'],$result['transportation'],wjson($result['snapshot']),$doc['record_id'],
            $doc['operation_id'],$doc['box_id']]);
    workspace_trip_etrn_remember_preparation($input,(int)$doc['record_id']);
    return true;
}

function workspace_trip_etrn_store_issuer(array $table,array $record,string $issuer,string $previous): array {
    $trip=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $trip['tripEtrnIssuer']=$issuer;
    $record['values_json']=wjson($trip);
    wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[$record['values_json'],$record['id']]);
    workspace_audit(['tableId'=>$table['id'],'recordId'=>$record['id'],'row'=>$record['row_num'],'column'=>'DX',
        'label'=>'Оформитель ЭТрН','before'=>WORKSPACE_ETRN_ISSUERS[$previous]??'','after'=>WORKSPACE_ETRN_ISSUERS[$issuer],
        'action'=>'edit','category'=>'trip-etrn-issuer']);
    return $record;
}

function workspace_trip_etrn_set_issuer(array $table,array $record,array $body): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $issuer=$body['issuer']??null;
    $previous=$body['previous']??null;
    if (array_diff_key($body,['intent'=>true,'issuer'=>true,'previous'=>true])
        || !is_string($issuer) || !isset(WORKSPACE_ETRN_ISSUERS[$issuer]) || !is_string($previous)) {
        throw new ApiError('etrn_issuer','Выберите, кто оформляет ЭТрН.',422);
    }
    return workspace_transaction(static function() use ($table,$record,$issuer,$previous): array {
        $fresh=wquery('SELECT * FROM records WHERE table_id=? AND id=? AND archived=0 FOR UPDATE',
            [$table['id'],$record['id']])->fetch();
        if (!$fresh) throw new ApiError('not_found','Рейс не найден.',404);
        $view=workspace_trip_etrn_view($table,$fresh);
        if (!$view['issuerEditable']) throw new ApiError('forbidden','Оформителя по этому рейсу нельзя изменить.',403);
        if ($view['issuer']===$issuer) return ['issuer'=>$issuer];
        if ($view['issuer']!==$previous) throw new ApiError('etrn_revision','Оформитель уже изменён. Откройте актуальную форму.',409);
        workspace_trip_etrn_store_issuer($table,$fresh,$issuer,$previous);
        return ['issuer'=>$issuer];
    });
}

function workspace_trip_etrn_sync_parties(array $table,array $record,array $body): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $key=$body['key']??null;
    if (array_diff_key($body,['intent'=>true,'key'=>true]) || !is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key)) {
        throw new ApiError('etrn_data','Проверьте запрос на заполнение реквизитов ЭДО.',422);
    }
    return workspace_transaction(static function() use ($table,$record,$key): array {
        $fresh=wquery('SELECT * FROM records WHERE table_id=? AND id=? AND archived=0 FOR UPDATE',
            [$table['id'],$record['id']])->fetch();
        if (!$fresh) throw new ApiError('not_found','Рейс не найден.',404);
        $sources=null;
        $view=workspace_trip_etrn_view($table,$fresh,$sources);
        if ($view['partySyncKey']===null || !hash_equals($view['partySyncKey'],$key)) {
            throw new ApiError('etrn_revision','Реквизиты изменились. Откройте актуальную форму.',409);
        }
        $saved=0;
        foreach ($sources[3] as $candidate) $saved+=(int)workspace_trip_etrn_save_catalog_party($candidate);
        return ['saved'=>$saved,'skipped'=>count($sources[3])-$saved];
    });
}

function workspace_trip_etrn_address_stamp(int $entryId,string $ordinary,?array $stored): string {
    return hash('sha256',wjson([$entryId,$ordinary,$stored]));
}

function workspace_trip_etrn_address_can_edit(array $table,string $side,int $catalogId): bool {
    $terminal=$side==='origin';
    return $catalogId>0 && workspace_can('catalog',(string)$catalogId,'edit',$table['id'])
        && workspace_catalog_matrix_can_edit($terminal ? 'terminals-main' : 'unload-points')
        && (!$terminal || workspace_role_matrix_can('terminal.main'));
}

function workspace_trip_etrn_edo_address_binding(array $table,array $record,string $side,mixed $stamp): array {
    $view=workspace_trip_etrn_view($table,$record,$sources,loadContracts:false,loadDirectoryFields:false);
    if (!$view['editable'] || !isset($view['fields']->{$side})) {
        throw new ApiError('forbidden','Изменение адреса для этой ЭТрН недоступно.',403);
    }
    $binding=((array)$view['edoAddresses'])[$side]??null;
    if ($binding===null) {
        throw new ApiError('address_directory_entry',$side==='origin'
            ? 'Выберите в рейсе терминал с одним адресом погрузки.'
            : 'Выберите в рейсе одну точку выгрузки из справочника.',422);
    }
    if (!$binding['canCheck']) throw new ApiError('forbidden','Нет права сохранять адрес для ЭДО в этом справочнике.',403);
    if ($stamp!==$binding['stamp']) {
        throw new ApiError('address_changed','Адрес или точка в рейсе изменились. Откройте карточку заново.',409);
    }
    $entryId=$sources['addressEntries'][$side];
    $catalogId=$sources['addressCatalogs'][$side];
    if (!wquery('SELECT id FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1',[$entryId,$catalogId])->fetchColumn()
        || workspace_row_deleted('catalog_deleted_client_',$entryId)) {
        throw new ApiError('address_directory_entry','Запись справочника больше недоступна. Выберите её в рейсе заново.',409);
    }
    return [$entryId,$catalogId,$sources['ordinaryAddresses'][$side]];
}

function workspace_trip_etrn_dadata_fias_house(string $address,?callable $suggest): string {
    try {
        $results=$suggest!==null ? $suggest($address,1)
            : integration_dadata_suggest_addresses(integrations_enabled_keys('dadata')['apiKey']??'',$address,1);
    } catch (ApiError|IntegrationServiceError) {
        return '';
    }

    $componentKey=static fn(string $part): string=>workspace_trip_etrn_gar_component_key(
        preg_replace('/[‐‑‒–—−]/u','-',$part));
    [$parts,$building]=workspace_trip_etrn_gar_split_address($address);
    $parts=array_map($componentKey,$parts);
    $building=workspace_trip_etrn_gar_building_key($building);
    preg_match('/^\d{6}(?=\D|$)/u',$address,$zip);
    $codes=[];
    foreach ($results as $item) {
        if (!is_array($item) || !is_string($item['house']??null) || trim($item['house'])==='') continue;
        $suggestion=workspace_trip_etrn_dadata_suggestion_address($item);
        if ($suggestion===null) continue;
        preg_match('/^\d{6}(?=\D|$)/u',$suggestion,$suggestionZip);
        if ($zip && $suggestionZip && $zip[0]!==$suggestionZip[0]) continue;
        [$suggestionParts,$suggestionBuilding]=workspace_trip_etrn_gar_split_address($suggestion);
        if ($parts!==array_map($componentKey,$suggestionParts) || $building!==workspace_trip_etrn_gar_building_key($suggestionBuilding)) continue;
        $code=workspace_trip_etrn_gar_id($item['house_fias_id']??null);
        if ($code==='' && in_array($item['fias_level']??null,[8,'8'],true)) $code=workspace_trip_etrn_gar_id($item['fias_id']??null);
        if ($code!=='') $codes[$code]=true;
    }
    return count($codes)===1 ? array_key_first($codes) : '';
}

function workspace_trip_etrn_suggest_edo_address(array $table,array $record,array $body,?callable $suggest=null): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $side=$body['side']??null;
    $query=$body['query']??null;
    if (!in_array($side,['origin','destination'],true) || !is_string($query) || !mb_check_encoding($query,'UTF-8')
        || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u',$query)) {
        throw new ApiError('invalid_address','Введите адрес одной строкой.',422);
    }
    $query=trim($query);
    $length=mb_strlen($query,'UTF-8');
    if ($length<3 || $length>300 || (!workspace_trip_etrn_address_line_valid($query) && !preg_match('/^\d{3,6}$/D',$query))) {
        throw new ApiError('invalid_address','Введите от 3 до 300 символов адреса или начните с индекса.',422);
    }
    $stamp=$body['stamp']??null;
    workspace_trip_etrn_edo_address_binding($table,$record,$side,$stamp);
    $limit=5;
    try {
        if ($suggest===null) {
            $keys=integrations_enabled_keys('dadata');
            $results=integration_dadata_suggest_addresses($keys['apiKey']??'',$query,$limit);
        } else {
            $results=$suggest($query,$limit);
        }
    } catch (ApiError | IntegrationServiceError) {
        throw new ApiError('address_suggestions_unavailable','Подсказки адреса недоступны. Введите адрес вручную.',503);
    }
    $fresh=workspace_trip_etrn_record($table,(int)$record['id'],true);
    workspace_trip_etrn_edo_address_binding($table,$fresh,$side,$stamp);
    $addresses=[];
    foreach ($results as $item) {
        $address=is_array($item) ? workspace_trip_etrn_dadata_suggestion_address($item) : null;
        if ($address===null || !workspace_trip_etrn_address_line_valid($address)) continue;
        $addresses[mb_strtolower($address,'UTF-8')]??=$address;
        if (count($addresses)===$limit) break;
    }
    return ['suggestions'=>array_values($addresses)];
}

function workspace_trip_etrn_check_edo_address(array $table,array $record,array $body,?callable $read=null,?callable $suggest=null,
    ?callable $findAddressByFias=null): array {
    require_once __DIR__.'/WorkspaceDirectoryAddressCard.php';
    workspace_role_matrix_require('trip.etrn.prepare');
    $side=$body['side']??null;
    $address=$body['address']??null;
    if (!in_array($side,['origin','destination'],true) || !is_string($address)) {
        throw new ApiError('invalid_address','Проверьте данные адреса.',422);
    }
    $address=trim($address);
    if (!workspace_trip_etrn_address_line_valid($address)) {
        throw new ApiError('invalid_address','Введите адрес с населённым пунктом и номером дома одной строкой.',422);
    }
    $stamp=$body['stamp']??null;
    [$entryId,$catalogId,$ordinary]=workspace_trip_etrn_edo_address_binding($table,$record,$side,$stamp);
    $result=workspace_directory_address_dadata_check($address,$suggest);
    $confirmed=$result['state']==='confirmed';
    if (!$confirmed && $address!==$ordinary) return ['confirmed'=>false,'message'=>$result['reason']];
    $result['checkedAddress']=$address;
    $result['source']=$ordinary;
    $verified=workspace_directory_edo_address($ordinary,$result);

    [$fresh,$changed]=workspace_transaction(static function() use($table,$record,$side,$entryId,$catalogId,$stamp,$result,$confirmed): array {
        $fresh=wquery('SELECT * FROM records WHERE id=? AND table_id=? AND archived=0 FOR UPDATE',
            [$record['id'],$table['id']])->fetch();
        $entry=wquery('SELECT id FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1 FOR UPDATE',[$entryId,$catalogId])->fetch();
        $current=$fresh && $entry ? workspace_trip_etrn_view($table,$fresh,$currentSources,loadContracts:false) : [];
        $currentBinding=((array)($current['edoAddresses']??[]))[$side]??[];
        if (!($current['editable']??false) || workspace_row_deleted('catalog_deleted_client_',$entryId)
            || ($currentSources['addressEntries'][$side]??null)!==$entryId
            || ($currentSources['addressCatalogs'][$side]??null)!==$catalogId || ($currentBinding['stamp']??null)!==$stamp) {
            throw new ApiError('address_changed','Адрес или точка в рейсе изменились. Откройте карточку заново.',409);
        }
        if (!$currentBinding['canCheck']) throw new ApiError('forbidden','Нет права сохранять адрес для ЭДО в этом справочнике.',403);
        $changed=$confirmed ? workspace_directory_address_store_entry($entryId,$result)
            : workspace_directory_address_store_review($entryId,$result['source'],$result);
        if ($changed) {
            if ($confirmed) wquery('UPDATE catalog_entries SET revision=revision+1 WHERE id=?',[$entryId]);
            workspace_event('directory.changed',['key'=>$catalogId]);
        }
        return [$fresh,$changed];
    });
    if (!$confirmed) {
        return ['confirmed'=>false,'message'=>$result['reason']]
            + ($changed ? ['form'=>workspace_trip_etrn_view($table,$fresh)] : []);
    }
    return ['confirmed'=>true,'address'=>$verified['address'],'form'=>workspace_trip_etrn_view($table,$fresh)];
}

function workspace_trip_etrn_verify_edo_address(string $address,?callable $read,?callable $suggest=null,?callable $findAddressByFias=null): array {
    $code=$read===null || $suggest!==null ? workspace_trip_etrn_dadata_fias_house($address,$suggest) : '';
    if ($read===null && $findAddressByFias===null) {
        $findAddressByFias=static fn(string $id): array=>integration_dadata_find_address_by_fias(
            integrations_enabled_keys('dadata')['apiKey']??'',$id);
    }
    $read??=static fn(string $query): array=>workspace_trip_etrn_gar_read_address($query,false,true);
    $withoutZip=preg_replace('/^\s*\d{6}[\s,]+/u','',$address);
    $resolved=[];
    $queries=$code!=='' ? [$code] : array_unique([$address,$withoutZip]);
    foreach ($queries as $query) {
        try {
            $resolved=$read($query);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus!==400) return ['message'=>'Контур недоступен. Повторите проверку позже.'];
            $resolved=[];
        } catch (ApiError) {
            return ['message'=>'Контур недоступен. Повторите проверку позже.'];
        }
        if (!empty($resolved['Garhouse']['Number'])) break;
    }
    if ($code!=='') {
        if (empty($resolved['Garhouse']['Number'])) {
            return ['message'=>'Контур не вернул здание по коду ФИАС выбранного адреса. Проверьте номер дома и строения.'];
        }
        if (workspace_trip_etrn_gar_id($resolved['FiasId']??null)!==$code) {
            return ['message'=>'По коду ФИАС выбранного адреса Контур вернул другой объект. Проверьте адрес.'];
        }
    }
    $exact=workspace_directory_address_kontur_result($address,$resolved,allowMunicipalCityAlias:false);
    if ($exact===null && ($context=workspace_trip_etrn_gar_municipal_context($address,$resolved))!==null) {
        $candidate=workspace_directory_address_kontur_result($context['address'],$resolved,allowMunicipalCityAlias:false);
        if ($candidate!==null && $candidate['konturFiasId']!=='') {
            // GAR may omit an administrative city. Read it by the confirmed building ID, without sending the typed city.
            try {
                $official=$findAddressByFias===null ? [] : $findAddressByFias($candidate['konturFiasId']);
            } catch (IntegrationServiceError|ApiError) {
                return ['message'=>'Не удалось проверить город по коду ФИАС здания. Повторите проверку позже.'];
            }
            if (!workspace_trip_etrn_gar_municipal_context_matches($official,$candidate,$context)) {
                return ['message'=>'ЛК не подтвердил, что «'.$context['city'].'» относится к адресу по коду ФИАС. Проверьте город.'];
            }
            $exact=$candidate;
        }
    }
    // Resolve the first named part separately only when the rest matches the same building.
    if ($exact===null && preg_match('/^(?<zip>\d{6}[\h,]+)?\h*(?<region>[^,]*\p{L}[^,]*)\h*,\h*(?<rest>.+)$/uD',
        $address,$parts)) {
        $candidate=workspace_directory_address_kontur_result(($parts['zip']??'').$parts['rest'],$resolved,allowMunicipalCityAlias:false);
        if ($candidate!==null) {
            // Report the index mismatch without a second lookup.
            if ($candidate['konturFiasId']!=='') {
                $regionName=trim($parts['region']);
                try {
                    $region=$read($regionName);
                } catch (IntegrationServiceError $error) {
                    if ($error->httpStatus!==400) return ['message'=>'Контур не смог проверить регион. Повторите проверку позже.'];
                    $region=[];
                } catch (ApiError) {
                    return ['message'=>'Контур не смог проверить регион. Повторите проверку позже.'];
                }
                $regionCode=$region['RegionCode']??null;
                $regionId=workspace_trip_etrn_gar_id($region['FiasId']??null);
                $otherParts=array_diff_key($region,['RegionCode'=>true,'FiasId'=>true,'DivisionType'=>true]);
                $otherParts=array_filter($otherParts,static fn(mixed $value): bool=>!in_array($value,[null,'',[]],true));
                if (!is_string($regionCode) || !preg_match('/^\d{2}$/D',$regionCode) || $regionId===''
                    || $regionId===$candidate['konturFiasId'] || $otherParts) {
                    return ['message'=>'ЛК не смог подтвердить, что «'.$regionName.'» — название региона. Проверьте этот фрагмент адреса.'];
                }
                if ($regionCode!==$resolved['RegionCode']) {
                    return ['message'=>'Указанный регион «'.$regionName.'» не совпадает с регионом найденного дома. Проверьте название региона.'];
                }
            }
            $exact=$candidate;
        }
    }
    if ($exact!==null) {
        if ($exact['konturFiasId']==='') return ['message'=>'Контур подтвердил дом, но указал индекс '.
            $exact['officialZip'].'. Исправьте индекс и проверьте снова.'];
        return $exact+['verifiedAddress'=>$address];
    }
    return ['message'=>workspace_directory_address_card_gar_notice($address,$resolved)
        ?? WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' Сверьте регион, населённый пункт, улицу и номер дома.'];
}

function workspace_trip_etrn_endpoint(?callable $readEdoAddress=null,?callable $suggestAddress=null,?callable $findAddressByFias=null,
    ?callable $diadocRequest=null,?callable $konturRequest=null,?callable $sendRequest=null): never {
    require_once __DIR__.'/Vitrine.php';
    $table=workspace_table('vyvoz');
    workspace_trip_etrn_require($table);
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    if ($method==='GET' && isset($_GET['statusRevision'])) {
        header('Cache-Control: no-store');
        json_response(['revision'=>(string)wquery("SELECT JSON_UNQUOTE(value) FROM workspace_meta WHERE
            `key`='etrn_status_revision'")->fetchColumn()]);
    }
    $byRecord=array_key_exists('recordId',$_GET);
    $value=filter_var($_GET[$byRecord ? 'recordId' : 'row']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$value) throw new ApiError('not_found','Рейс не найден.',404);
    $record=workspace_trip_etrn_record($table,$value,$byRecord);
    header('Cache-Control: no-store');
    if ($method==='GET') {
        $draftSources=null;
        $view=workspace_trip_etrn_view($table,$record,$draftSources,!isset($_GET['title']) && !isset($_GET['issuerOnly']));
        if (isset($_GET['title'])) {
            $title=$_GET['title'];
            $events=array_values(array_filter($view['stage']['history'],static fn(array $event): bool=>$event['title']===$title));
            if (!$events) throw new ApiError('not_found','Титул не найден.',404);
            foreach ($events as &$event) unset($event['href']);
            json_response(['row'=>(int)$record['row_num'],'title'=>$title,'events'=>$events]);
        }
        json_response($view);
    }
    $body=wbody();
    if (($body['intent']??null)==='resolveCarrierName') {
        json_response(workspace_trip_etrn_resolve_carrier_name($table,$record,$body));
    }
    json_response(workspace_with_access_snapshot(static fn()=>match($body['intent']??null) {
        'validatePreparation'=>workspace_trip_etrn_validate_preparation($table,$record,$body),
        'previewDirectoryChanges'=>workspace_trip_etrn_directory_changes($table,$record,$body),
        'applyDirectoryChanges'=>workspace_trip_etrn_directory_changes($table,$record,$body,apply:true),
        'suggestEdoAddress'=>workspace_trip_etrn_suggest_edo_address($table,$record,$body,$suggestAddress),
        'checkEdoAddress'=>workspace_trip_etrn_check_edo_address($table,$record,$body,$readEdoAddress,$suggestAddress,$findAddressByFias),
        'contractChoices'=>workspace_trip_etrn_contract_lookup($table,$record,$body),
        'syncParties'=>workspace_trip_etrn_sync_parties($table,$record,$body),
        'setIssuer'=>workspace_trip_etrn_set_issuer($table,$record,$body),
        'trialSign'=>workspace_trip_etrn_trial_sign($table,$record,$body),
        'prepareSendT1'=>workspace_trip_etrn_kontur_prepare_send($table,$record,$body,$sendRequest),
        'sendT1'=>workspace_trip_etrn_kontur_submit_send($table,$record,$body,$sendRequest),
        'checkSendT1'=>workspace_trip_etrn_kontur_recheck_send($table,$record,$sendRequest),
        default=>workspace_trip_etrn_save($table,$record,$body,$diadocRequest,$konturRequest),
    }));
}
