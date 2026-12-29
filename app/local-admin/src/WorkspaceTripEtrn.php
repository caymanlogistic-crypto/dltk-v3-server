<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceContracts.php';
require_once __DIR__.'/WorkspaceTripEtrnFields.php';
require_once __DIR__.'/WorkspaceTripEtrnCargo.php';
require_once __DIR__.'/WorkspaceTripEtrnParties.php';
require_once __DIR__.'/WorkspaceTripEtrnDefaults.php';
require_once __DIR__.'/WorkspaceEzzParties.php';
require_once __DIR__.'/WorkspaceTripEtrnStatus.php';
require_once __DIR__.'/WorkspaceTripEtrnXml.php';
require_once __DIR__.'/WorkspaceDirectoryAddressNormalization.php';
require_once __DIR__.'/WorkspaceTripEtrnDiadoc.php';
require_once __DIR__.'/WorkspaceTripEtrnKontur.php';
require_once __DIR__.'/WorkspaceTripEtrnKonturSend.php';
require_once __DIR__.'/WorkspaceTripEtrnSigning.php';
require_once __DIR__.'/WorkspaceTripEtrnRepeat.php';

const WORKSPACE_ETRN_ISSUERS=['dltk'=>'ДЛТК','client'=>'Клиент'];
const WORKSPACE_ETRN_DRAFT_CONFLICT='В Контуре уже подписан Т1 по этому рейсу. Повторная отправка черновика заблокирована.';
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
    return workspace_trip_etrn_catalog_names($table,$ids,'B');
}

function workspace_trip_etrn_catalog_names(array $table,array $ids,string $field): array {
    $catalog=(int)(vitrine_catalog_links($table)[$field]['id']??0);
    if (!$catalog) return [];
    $names=[];
    $active=$field==='S' ? ' AND e.active' : '';
    foreach (array_chunk($ids,500) as $page) {
        $marks=implode(',',array_fill(0,count($page),'?'));
        $names+=wquery("SELECT rr.record_id,e.name FROM record_references rr
            JOIN catalog_entries e ON e.id=rr.entry_id AND e.catalog_id=?$active
            WHERE rr.field_key=? AND rr.record_id IN ($marks)",[$catalog,$field,...$page])->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return $names;
}

function workspace_trip_etrn_client_vehicle(array $table,array $record,?array $carriers=null): bool {
    $carriers??=workspace_trip_etrn_catalog_names($table,[(int)$record['id']],'S');
    $name=$carriers[$record['id']]??null;
    $values=$name===null ? json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR) : [];
    return workspace_trip_client_vehicle($name,$values);
}

function workspace_trip_etrn_not_required(?array $doc,bool $cancelled,bool $clientVehicle): bool {
    return $clientVehicle && !$cancelled && in_array($doc['phase']??null,[null,'discarded'],true);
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
    return workspace_role_matrix_can('trip.etrn')
        && workspace_can('table',(string)$table['id'],'view',$table['id'])
        && workspace_can('field','F','view',$table['id'])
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
    if (workspace_trip_etrn_repeat_available()) {
        $active.=" AND NOT EXISTS (SELECT 1 FROM trip_etrn_previous_documents previous
            WHERE previous.box_id=kontur_logistics_transportations.box_id
                AND previous.transportation_id=kontur_logistics_transportations.transportation_id)";
    }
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

// Without an unloading date, a container found only in free text or in the order is insufficient.
function workspace_trip_etrn_numbered_loading_allowed(string $container,array $candidate,array $info,bool $checkingDraft=false): bool {
    if (!preg_match('/^[A-Z]{4}[0-9]{7}$/D',$container)) return false;
    $number=workspace_trip_etrn_container_key($candidate['number']??'');
    $order=workspace_trip_etrn_container_key($candidate['order_number']??'');
    if ($number!==$container.'_00001' || !in_array($order,['',$container,$number],true)) return false;
    $detailNumber=workspace_trip_etrn_container_key($info['waybillDocument']['number']??'');
    if ($detailNumber!==$number || !workspace_trip_etrn_uuid($candidate['etrn_uid']??null)
        || $candidate['etrn_uid']==='00000000-0000-0000-0000-000000000000'
        || !empty($info['isTrashed']) || !empty($info['isTest'])
        || !empty($info['hasUnsignedReceptionRevision']) || !empty($info['hasUnsignedDeliveryRevision'])) return false;
    $points=$info['routePoints']??[];
    $allowed=['onTheWay','waybillDeliveryWaitConsigneeConfirmation',
        'waybillDeliveryWaitConsigneeSignature','waybillDeliveryWaitDriverConfirmation',
        'waybillDeliveryWaitCarrierSignature','completed'];
    if ($checkingDraft) {
        $allowed[]='waybillReceptionWaitCarrierSignature';
        $allowed[]='waybillReceptionWaitDriverConfirmation';
    }
    return in_array(lcfirst($info['status']??''),$allowed,true)
        && is_array($points) && count($points)===2 && array_column($points,'type')===['loading','unloading'];
}

function workspace_trip_etrn_existing(array $table,array $record,array $candidates,?array $sources=null,?array &$directoryCache=null,
    ?array $clientNames=null,bool $checkingDraft=false): ?array {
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
        $loadingDay=null;
        if ($checkingDraft) {
            // A planned unloading date cannot override a different truck or loading slot.
            $loadingDay=workspace_trip_etrn_loading_day($info,$slot,$sources['vehicle']??'');
            if ($allowMissingConsignor || workspace_fleet_plate_format($sources['vehicle']??'')===null
                || $loadingDay===null || !workspace_trip_etrn_match_day($date,$loadingDay)) continue;
        }
        if ($usesLoadingDay && !$allowMissingConsignor) {
            if ($legacy) {
                if ((!$checkingDraft && count($candidates[$number])!==1)
                    || !workspace_trip_etrn_numbered_loading_allowed($number,$candidate,$info,$checkingDraft)
                    || workspace_fleet_plate_format($sources['vehicle']??'')===null) continue;
                foreach ($parties as $inn) {
                    if (!preg_match(WORKSPACE_ETRN_MATCH_INN_PATTERN,$inn)) continue 2;
                }
                $initial=array_filter($detail['docflow']['titles']??[],static fn(array $t): bool=>
                    lcfirst($t['type']??'')==='consignorReceptionTitle');
                if (count($initial)!==1) continue;
            }
            $documentDay=$loadingDay??workspace_trip_etrn_loading_day($info,$slot,$sources['vehicle']??'');
        }
        if ($documentDay===null || !workspace_trip_etrn_match_day($date,$documentDay)) continue;
        foreach ($detail['docflow']['titles']??[] as $title) {
            if (lcfirst($title['type']??'')!=='consignorReceptionTitle' || !workspace_trip_etrn_uuid($title['id']??null)) continue;
            $signed=($title['status']??'')==='signed';
            if (($checkingDraft || $allowMissingConsignor || $legacy || $usesLoadingDay) && !$signed) continue;
            if ($checkingDraft && (!workspace_trip_etrn_uuid($candidate['etrn_uid']??null)
                || $candidate['etrn_uid']==='00000000-0000-0000-0000-000000000000'
                || !in_array(workspace_trip_etrn_identity()['inn'],$mirrored['consignor']??[],true)
                || !empty($info['isTrashed']) || !empty($info['isTest'])
                || !empty($info['hasUnsignedReceptionRevision']) || !empty($info['hasUnsignedDeliveryRevision']))) continue;
            $uid=$candidate['etrn_uid']??null;
            $doc=['box_id'=>workspace_trip_etrn_identity()['box'],'phase'=>'external','operation_id'=>null,
                'document_id'=>$candidate['transportation_id'],'title_id'=>$title['id'],'transportation_id'=>$candidate['transportation_id'],
                'etrn_uid'=>workspace_trip_etrn_uuid($uid) ? $uid : null,'provider_snapshot'=>null,'fields'=>'{}','revision'=>0,
                'updated_at'=>$candidate['source_modified'],
                'cargo'=>$signed ? workspace_trip_etrn_kontur_cargo($info) : []];
            if ($snapshot=workspace_trip_etrn_from_kontur($detail,$doc,$candidate)) {
                $projection=json_decode($candidate['etrn_status_snapshot']??'null',true,64,JSON_THROW_ON_ERROR);
                if (($checkingDraft || ($usesLoadingDay && $legacy)) && $projection!==null
                    && (!empty($projection['unconfirmed']) || ($projection['transportationId']??null)!==$doc['transportation_id']
                        || ($projection['initialTitleId']??null)!==$title['id'] || ($projection['state']??null)!==$snapshot['state'])) continue 2;
                if (($projection['initialTitleId']??null)===$title['id']) $snapshot=$projection;
                if ($checkingDraft && (!empty($snapshot['unconfirmed']) || !in_array(workspace_trip_etrn_status($snapshot)['code'],
                    ['waiting-driver','waiting-carrier','waiting-consignee','completed','checking'],true))) continue 2;
                $matches[]=['doc'=>$doc+['mirror'=>$snapshot],'documentDay'=>$documentDay,'parties'=>$mirrored];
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

// A saved draft can coexist with another T1 signed outside the workstation.
// Project the confirmed document without deleting the draft or rewriting the association.
function workspace_trip_etrn_watch_draft(?array $doc): bool {
    if (!workspace_trip_etrn_kontur_saved($doc) || $doc['box_id']!==workspace_trip_etrn_identity()['box']) return false;
    $stage=workspace_trip_etrn_stage($doc);
    return ($stage['code']??'')==='draft';
}

function workspace_trip_etrn_resolve_document(array $table,array $record,?array $doc,array $candidates,
    ?array &$directoryCache=null,?array $clientNames=null): ?array {
    if (in_array($doc['phase']??null,[null,'local','discarded'],true)) {
        return workspace_trip_etrn_existing($table,$record,$candidates,directoryCache:$directoryCache,clientNames:$clientNames)??$doc;
    }
    if (!$candidates || !workspace_trip_etrn_watch_draft($doc)) return $doc;
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $key=workspace_trip_etrn_container_key(workspace_string($values['H']??''));
    $others=array_values(array_filter($candidates[$key]??[],static fn(array $item): bool=>
        $item['transportation_id']!==$doc['transportation_id']));
    if (!$others) return $doc;
    $match=workspace_trip_etrn_existing($table,$record,[$key=>$others],directoryCache:$directoryCache,clientNames:$clientNames,
        checkingDraft:true);
    if (!$match || (!empty($doc['etrn_uid']) && strcasecmp($doc['etrn_uid'],$match['etrn_uid'])===0)) return $doc;
    return $match+['supersedesDraft'=>true];
}

function workspace_trip_etrn_stage(?array $doc,?string &$initialTitleId=null): array {
    $initialTitleId=null;
    if (!$doc || $doc['phase']==='discarded') return ['label'=>'','history'=>[],'draft'=>false,'updatedAt'=>null];
    $snapshot=workspace_trip_etrn_diadoc_is_linked($doc) ? null : workspace_trip_etrn_snapshot($doc);
    if ($snapshot) {
        $initialTitleId=workspace_trip_etrn_uuid($snapshot['initialTitleId']??null) ? $snapshot['initialTitleId'] : null;
        $stage=workspace_trip_etrn_status($snapshot);
        $stage['state']=$snapshot['state']??'';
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
    // A cached projection alone cannot establish the identity of a replacement T1.
    $submission=$kontur && $snapshot && (!$projection || ($projection['initialTitleId']??null)===$snapshot['initialTitleId'])
        ? $doc : null;
    if ($projection && ($projection['initialTitleId']??null)===($snapshot['initialTitleId']??$doc['title_id'])) {
        $snapshot=$projection;
    }
    return $snapshot===null ? $saved : workspace_trip_etrn_confirmed_snapshot($snapshot,$saved,$submission);
}

function workspace_trip_etrn_form_label(string $owner,array $stage,bool $canPrepare,bool $cancelled): string {
    if ($cancelled && $stage['label']==='') return 'Рейс отменён';
    if ($owner==='client') return 'Оформляет клиент'.($stage['label']!=='' ? ' · '.$stage['label'] : '');
    if ($owner==='unknown') return 'Оформитель не определён'.($stage['label']!=='' ? ' · '.$stage['label'] : '');
    if ($stage['label']!=='') return $stage['label'];
    return $canPrepare ? 'Оформляет ДЛТК' : 'Оформляет ДЛТК · Нет права на подготовку Т1';
}

function workspace_trip_etrn_can_choose_issuer(array $table): bool {
    return workspace_role_matrix_can('trip.etrn') && workspace_role_matrix_can('trip.etrn.prepare')
        && workspace_can('field','AA','view',$table['id'])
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
        in_array($docs[$record['id']]['phase']??null,[null,'local','discarded'],true)
        || workspace_trip_etrn_watch_draft($docs[$record['id']])));
    $statuses=workspace_trip_etrn_status_entries();
    $canChooseIssuer=workspace_trip_etrn_can_choose_issuer($table);
    $directoryCache=[];
    $recordIds=array_column($records,'id');
    $clientNames=workspace_trip_etrn_client_names($table,$recordIds);
    $carrierNames=workspace_trip_etrn_catalog_names($table,$recordIds,'S');
    foreach ($data['rows'] as $key=>&$row) {
        $id=$row['rowIndex'];
        $record=$records[$id]??null;
        if ($record===null) { unset($data['rows'][$key]); continue; }
        $doc=workspace_trip_etrn_resolve_document($table,$record,$docs[$record['id']]??null,$candidates,$directoryCache,$clientNames);
        $foreign=$doc && $doc['box_id']!==workspace_trip_etrn_identity()['box'];
        if ($foreign) $doc=null;
        $incomingOnly=workspace_trip_etrn_incoming_only($table,$record,$clientNames);
        if ($incomingOnly && !in_array($doc['phase']??null,['external','linked'],true)) $doc=null;
        $owner=workspace_trip_etrn_owner($table,$record,$incomingOnly,($doc['phase']??null)==='external');
        if ($owner==='unknown' && ($doc['phase']??null)==='external') $owner='client';
        $stage=workspace_trip_etrn_stage($doc);
        $cancelled=!empty($row['tripCancelled']);
        $clientVehicle=workspace_trip_etrn_client_vehicle($table,$record,$carrierNames);
        $notRequired=workspace_trip_etrn_not_required($doc,$cancelled,$clientVehicle);
        $action=!$notRequired && !$foreign && ($stage['label']!=='' || !$cancelled && !$incomingOnly);
        $row['values']['DW']=(string)$id;
        $label=$incomingOnly && !$cancelled && $doc===null ? WORKSPACE_ETRN_INCOMING_ONLY
            : workspace_trip_etrn_cell_label($stage,$action,$cancelled,$owner,$canChooseIssuer);
        $status=workspace_trip_etrn_cell_status($notRequired ? '—' : $label,$statuses,$stage);
        $row['etrnReadiness']=null;
        if ($action && !$cancelled && !$incomingOnly && $owner==='dltk' && in_array($doc['phase']??null,[null,'discarded'],true)
            && workspace_role_matrix_can('trip.etrn') && workspace_role_matrix_can('trip.etrn.prepare') &&
            !in_array('DY',$data['preferences']['settings']['hidden']??[],true)) {
            $preview=workspace_trip_etrn_view($table,$record,projection:['doc'=>$doc,'owner'=>$owner,'statuses'=>$statuses,
                'incomingOnly'=>$incomingOnly,'clientVehicle'=>$clientVehicle],
                directoryCache:$directoryCache);
            $status=$preview['statusCell'];
            $row['etrnReadiness']=$status['readiness'];
        }
        $status=workspace_trip_etrn_grid_status($status,$doc);
        $row['values']['DY']=$status['label'];
        $row['etrnOrigin']=$status['origin']??null;
        if (array_key_exists('DX',$row['values'])) {
            $row['values']['DX']=WORKSPACE_ETRN_ISSUERS[$owner]??'Выбрать';
            if ($notRequired) $row['etrnNotRequired']=true;
            if ($notRequired || $owner!=='dltk' || !in_array($doc['phase']??null,[null,'discarded'],true)) unset($row['etrnIssuerDefault']);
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
        $issue=match (true) {
            $number==='' && $date==='' => 'В договоре заказчика из 1С нет номера и даты.',
            $number==='' => 'В договоре заказчика из 1С нет номера.',
            $date==='' => 'В договоре заказчика из 1С нет даты.',
            default => null,
        };
        $options[]=['id'=>$id,'label'=>$label,'preferred'=>$choice['ref']===$preferred,
            'complete'=>$issue===null,'issue'=>$issue];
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
    $complete=array_values(array_filter($options,static fn(array $option): bool=>$option['complete']));
    $matched=array_values(array_filter($complete,static fn(array $option): bool=>$option['label']===($effective['customerContract']??null)));
    $id=is_array($selection) ? ($selection['id']??null) : (count($matched)===1 ? $matched[0]['id'] : null);
    if ($selection===null && $id===null) {
        if ($edited && $complete && !empty($effective['customerContract'])) {
            throw new ApiError('etrn_field','Выберите договор из списка 1С.',422,['field'=>'customerContract']);
        }
        return null;
    }
    $option=is_string($id) ? (array_column($options,null,'id')[$id]??null) : null;
    $valid=$option && $option['label']===($effective['customerContract']??null) && ($effective['forwarder']??'')==='Да';
    if (!$valid) throw new ApiError('etrn_field','Договор больше не подходит. Проверьте стороны и выберите договор заново.',
        422,['field'=>'customerContract']);
    if (!$option['complete']) throw new ApiError('etrn_field',$option['issue'],422,['field'=>'customerContract']);
    if (in_array(true,array_column($complete,'preferred'),true)) return null;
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
    if (($values['forwarder']??'')==='Да' && workspace_trip_etrn_contract_issue($values['customerContract']??'')!==null) {
        $invalid['customerContract']=true;
    }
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

function workspace_trip_etrn_contract_context_matches(array $fields,array $values): bool {
    foreach (WORKSPACE_ETRN_CONTRACT_FIELDS as $name) {
        if (($fields[$name]['value']??'')!==($values[$name]??'')) return false;
    }
    return true;
}

function workspace_trip_etrn_contract_candidate(array $options): ?array {
    if (count($options)===1) return $options[0];
    foreach ($options as $option) {
        if ($option['preferred']) return $option;
    }
    return null;
}

function workspace_trip_etrn_preparation_contract_issue(array $fields,array $values,bool $canChoose=false): ?string {
    if (!isset($fields['customerContract']) || ($values['forwarder']??'')!=='Да') return null;
    $label=$values['customerContract']??'';
    if ($label!=='') return workspace_trip_etrn_contract_issue($label);
    if (workspace_trip_etrn_contract_context_matches($fields,$values)) {
        return $fields['customerContract']['sourceIssue']??workspace_trip_etrn_contract_issue('');
    }
    if ($canChoose) {
        $identities=[];
        $candidate=workspace_trip_etrn_contract_candidate(workspace_trip_etrn_contracts($values,$identities));
        if (!empty($candidate['issue'])) return $candidate['issue'];
    }
    return workspace_trip_etrn_contract_issue('');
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
    if (!empty($fields['customerContract']['defaultContract']) && ($effective['forwarder']??'')==='Да'
        && ($effective['customerContract']??'')==='' && !array_key_exists('customerContract',$edits+$stored)
        && workspace_trip_etrn_contract_context_matches($fields,$effective)) {
        $effective['customerContract']=$fields['customerContract']['value'];
    }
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
    ?array &$invalidFields=null,?array &$missingFields=null,?bool &$restricted=null,?array $confirmedAddresses=null,
    array $ownershipGrounds=[]): int {
    $visible=$fields;
    $fields+=array_fill_keys(array_keys(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS),[]);
    foreach ($fields as $name=>&$field) {
        $field['value']=$effective[$name]??'';
        $field['confirmPartyIdentity']=isset($confirmation[$name]) && workspace_trip_etrn_pair_active($name,$effective);
    }
    unset($field);
    $readiness=workspace_trip_etrn_readiness($fields,$effective,$ownInn,$invalidFields,$missing,$confirmedAddresses);
    $grounds=workspace_trip_etrn_matching_ownership_grounds($effective,$ownershipGrounds);
    foreach (['vehicle','trailer'] as $name) {
        $field=$name.'Ownership';
        if (!empty($effective[$name]) && workspace_trip_etrn_vehicle_requires_grounds($effective[$field]??'')
            && !isset($grounds[$name])) {
            if (!in_array($field,$invalidFields,true)) $invalidFields[]=$field;
            $readiness=min($readiness,99);
        }
    }
    $missingFields=array_values(array_intersect($missing,array_keys($visible)));
    $restricted=count($missingFields)!==count($missing);
    return $readiness;
}

function workspace_trip_etrn_validate_preparation(array $table,array $record,array $body): array {
    $input=$body['fields']??null;
    if (!is_array($input) || count($input)>count(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS)) {
        throw new ApiError('etrn_data','Проверьте поля черновика.',422);
    }
    $view=workspace_trip_etrn_view($table,$record,$draftSources,loadContracts:!array_key_exists('customerContract',$input));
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
        $invalidFields,$missingFields,$restricted,$draftSources['confirmedAddresses'],$draftSources['ownershipGrounds']);
    if ($invalidEdits) {
        if (array_diff($invalidEdits,WORKSPACE_ETRN_SIGNING_TIME_FIELDS)) $readiness=min($readiness,99);
        $invalidFields=array_values(array_unique([...$invalidFields,...$invalidEdits]));
    }
    $transportKeys=array_intersect_key(WORKSPACE_ETRN_TRANSPORT_DEFAULTS,$fields);
    $transportValues=array_intersect_key($effective,$transportKeys)+array_fill_keys(array_keys($transportKeys),'');
    $capacities=array_intersect_key($transportValues,['vehicleCapacity'=>true,'trailerCapacity'=>true]);
    $phones=array_intersect_key($effective,array_fill_keys(WORKSPACE_ETRN_PHONE_FIELDS,true));
    return ['readiness'=>$readiness,'invalidFields'=>$invalidFields,'missingFields'=>$missingFields,'preparationRestricted'=>$restricted,
        'customerContractIssue'=>workspace_trip_etrn_preparation_contract_issue($fields,$effective,$view['canChooseContract']),
        'driverInnIssue'=>isset($fields['driverInn']) ? workspace_trip_etrn_driver_inn_issue($effective['driverInn']??'') : null,
        'prefilledFields'=>workspace_trip_etrn_prefilled_fields($fields,$draftSources['defaultSources'],$effective,$edits),
        'addressModes'=>workspace_trip_etrn_address_modes(array_intersect_key($effective,$fields)),
        'transportCapacities'=>(object)$capacities,'transportValues'=>(object)$transportValues,'phoneValues'=>(object)$phones];
}

function workspace_trip_etrn_matching_field_sources(array $sources,array $values,array $manual=[]): array {
    return array_keys(array_filter(array_diff_key($sources,$manual),static fn(string $name): bool=>
        $sources[$name]!=='' && $sources[$name]===($values[$name]??null),ARRAY_FILTER_USE_KEY));
}

function workspace_trip_etrn_prefilled_fields(array $fields,array $prefilled,array $values,array $edits=[]): array {
    foreach (WORKSPACE_ETRN_PHONE_FIELDS as $name) {
        if (($values[$name]??null)===WORKSPACE_ETRN_PHONE_NOT_SPECIFIED) $prefilled[$name]=WORKSPACE_ETRN_PHONE_NOT_SPECIFIED;
    }
    $eligible=array_filter($fields,static fn(array $field): bool=>!$field['manual']);
    return workspace_trip_etrn_matching_field_sources(array_intersect_key($prefilled,$eligible),$values,$edits);
}

function workspace_trip_etrn_view(array $table,array $record,?array &$draftSources=null,bool $refreshParties=false,?array $projection=null,
    ?array &$directoryCache=null,bool $loadContracts=true,?array &$resolvedDocument=null): array {
    $doc=$projection===null ? workspace_trip_etrn_document((int)$record['id']) : $projection['doc'];
    $clientNames=$projection===null ? workspace_trip_etrn_client_names($table,[(int)$record['id']]) : null;
    if ($projection===null && (in_array($doc['phase']??null,[null,'local','discarded'],true) || workspace_trip_etrn_watch_draft($doc))) {
        $doc=workspace_trip_etrn_resolve_document($table,$record,$doc,workspace_trip_etrn_mirror_candidates([$record]),$directoryCache,$clientNames);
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
    // A previous title remains readable even when the current carrier rules out a new T1.
    $clientVehicle=$projection['clientVehicle']??workspace_trip_etrn_client_vehicle($table,$record);
    if ($projection===null && workspace_trip_etrn_not_required($doc,$cancelled,$clientVehicle)) {
        throw new ApiError('etrn_client_vehicle','Для «Авто Клиента» ЭТрН не требуется.',409);
    }
    $issuerVisible=workspace_can('field','DX','view',$table['id']) && workspace_can('field','AA','view',$table['id']);
    $issuer=$trip['tripEtrnIssuer']??'';
    $issuer=$issuerVisible && is_string($issuer) && isset(WORKSPACE_ETRN_ISSUERS[$issuer]) ? $issuer : '';
    $issuerEditable=!$incomingOnly && !$cancelled && in_array($doc['phase']??null,[null,'discarded'],true)
        && workspace_trip_etrn_can_choose_issuer($table);
    $ownsPreparation=!$incomingOnly && $owner==='dltk' && !$cancelled;
    $canDraft=$ownsPreparation && !$clientVehicle && workspace_role_matrix_can('trip.etrn') && workspace_role_matrix_can('trip.etrn.prepare');
    $kontur=workspace_trip_etrn_kontur_enabled();
    $diadoc=$kontur || workspace_trip_etrn_diadoc_enabled();
    $definitions=WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS;
    $diadocUnavailable=false;
    $observerDetails=$routeDetails=$operators=$sourceLabels=$partyCards=[];
    $sentEzzFields=$draftDefaults=$addressEntries=$selectedAddresses=$storedAddresses=$sourceCatalogs=[];
    $trial=workspace_trip_etrn_identity()['demo'];
    $stage=workspace_trip_etrn_stage($doc,$initialTitleId);
    $resolvedDocument=$doc===null ? null : $doc+['displayedTitleId'=>$initialTitleId];
    $konturDraft=$stage['draft'] && workspace_trip_etrn_kontur_saved($doc);
    $phase=$doc['phase']??null;
    $savedPreparation=$phase==='local' || $konturDraft;
    $canStartPreparation=in_array($phase,[null,'discarded'],true);
    $viewOnlyPreparation=!$canDraft && $ownsPreparation && ($canStartPreparation || $savedPreparation);
    $loadPreparation=$canDraft || $viewOnlyPreparation;
    $draftLocked=$canDraft && $savedPreparation;
    $documentInput=$loadPreparation ? json_decode($doc['document_input']??'null',true,32,JSON_THROW_ON_ERROR) : null;
    $draftSnapshot=$loadPreparation && $savedPreparation && is_array($documentInput['fields']??null) ? $documentInput['fields'] : [];
    $container=workspace_string($trip['H']??'');
    if ($loadPreparation && $savedPreparation && is_string($documentInput['container']??null)) {
        $container=$documentInput['container'];
    }
    $commonDefaults=$trial && $loadPreparation ? workspace_trip_etrn_common_defaults() : [];
    $appliedCommonDefaults=in_array($doc['phase']??null,[null,'discarded'],true)
        ? $commonDefaults : ($documentInput['commonDefaults']??[]);
    if ($trial && $loadPreparation) $documentInput['commonDefaults']=$appliedCommonDefaults;
    $pending=($doc['phase']??null)==='pending';
    $pendingAddresses=$pending ? ($documentInput['directoryAddressSources']??null) : null;
    $legacyPending=$pending && $pendingAddresses===null;
    $ownershipGrounds=[];
    $sources=$loadPreparation ? workspace_trip_etrn_source_values($table,$record,$observerDetails,$routeDetails,$operators,true,
        $sourceLabels,$partyCards,$canDraft && $diadoc && $pending,$directoryCache,$sentEzzFields,$draftDefaults,$addressEntries,
        $sourceCatalogs,ownershipGrounds:$ownershipGrounds) : [];
    $businessDefaults=[];
    foreach (['cargoCondition','package','seal','weightMethod'] as $name) {
        if (!$loadPreparation || !$trial) continue;
        $sources[$name]=$businessDefaults[$name]=$appliedCommonDefaults[$name]??$sources[$name];
        $sourceLabels[$name]='Общее значение по умолчанию для ЭТрН';
    }
    $ordinaryAddresses=array_intersect_key($sources,$addressEntries);
    if ($loadPreparation) {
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
        if (!$loadPreparation || ($sources[$name]??null)!=='') continue;
        if ($name==='cargoPlaces' && trim(workspace_string($trip['AJ']??''))!=='') continue;
        if ($name==='gross' && workspace_trip_etrn_weight_number($value)<workspace_trip_etrn_weight_number($sources['net'])) continue;
        if ($name==='net' && $sources['gross']!=='' &&
            workspace_trip_etrn_weight_number($value)>workspace_trip_etrn_weight_number($sources['gross'])) continue;
        $sources[$name]=$value;
        $sourceLabels[$name]='Титул 1 в Контур.Логистике';
    }
    if ($loadPreparation && in_array($phase,[null,'local','pending','discarded'],true)) {
        $refresh=$canDraft && $refreshParties && !$trial && !$draftLocked && !$pending;
        $sources=workspace_trip_etrn_enrich_addresses($sources,$sourceLabels,$directoryCache,$pendingAddresses,$legacyPending,
            $addressEntries,$selectedAddresses,$storedAddresses);
        $carrierCard=$partyCards['carrier']??null;
        if ($projection===null && !$draftLocked && $carrierCard && $carrierCard['official']==='') {
            $name=workspace_ezz_dadata_carrier_name($carrierCard['inn'],$refresh && !$pending,verifiedIdentity:true);
            if ($name!=='') {
                $sources['carrier']=$name;
                $sourceLabels['carrier']='ДаДата · официальное наименование';
                unset($sourceCatalogs['carrier']);
            }
        }
        $sources=workspace_trip_etrn_enrich_parties($sources,$operators,$refresh,$sourceLabels,$diadocUnavailable);
        workspace_trip_etrn_enrich_observers($observerDetails,$partyCards,$refresh,$sourceLabels,$diadocUnavailable);
    }
    $saved=$loadPreparation && $doc ? json_decode($doc['fields'],true,32,JSON_THROW_ON_ERROR) : [];
    unset($saved['observers'],$saved['loadingTimezone']);
    $manualSources=$loadPreparation ? workspace_trip_etrn_manual_sources($sources,$record,$routeDetails) : [];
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
    if (isset($refresh)) {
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
    if (isset($refresh)) {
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
    $editable=$canDraft && $canStartPreparation;
    // The provider confirms the same source revision while a prepared draft is pending.
    $displayDraftFields=$editable || $draftLocked || $viewOnlyPreparation;
    $useTransportDefaults=$displayDraftFields || $canDraft && $pending;
    $fixTractor=$displayDraftFields || ($useTransportDefaults && ($documentInput['fixedTractor']??false)===true);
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
    if ($displayDraftFields) $values=workspace_trip_etrn_phone_values($values,$definitions);
    if ($draftSnapshot) {
        $values=array_replace($values,array_intersect_key($draftSnapshot,$definitions));
        foreach (WORKSPACE_ETRN_SIGNING_TIME_FIELDS as $name) $values[$name]=$draftSnapshot[$name]??'';
        $previous=$requiredConfirmation=[];
    }
    $draftObservers=$observerDetails;
    if ($loadPreparation && $savedPreparation && is_array($documentInput['observerParties']??null)) {
        $observerCatalog=vitrine_catalog_links($table)['AG']['id']??null;
        $draftObservers=$observerCatalog && workspace_can('field','AG','view',$table['id'])
            && workspace_can('catalog',(string)$observerCatalog,'view',$table['id']) ? $documentInput['observerParties'] : [];
    }
    $draftSources=[$sources,$manualSources,$draftObservers];
    $fields=[];
    foreach ($loadPreparation ? $definitions : [] as $name=>[$label,$column,$required]) {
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
            'readOnly'=>$viewOnlyPreparation || $draftLocked || $fixedTractor || (!isset($businessDefaults[$name]) && in_array($name,WORKSPACE_TRIP_ETRN_FIXED_FIELDS,true)
                && (!$diadoc || !in_array($name,['number','orderNumber','orderDate'],true)))];
        $fromSnapshot=array_key_exists($name,$draftSnapshot);
        if ($name==='destination' && $fields[$name]['value']!=='') {
            $redirectedAddress=$fromSnapshot ? ($documentInput['redirectedDestinationAddress']??null)
                : (!empty($routeDetails['redirectedDestination']) ? $sourceValue : null);
            if ($fields[$name]['value']===$redirectedAddress) $fields[$name]['redirected']=true;
        }
        $actualSource=match(true) {
            $fromSnapshot=>'Сохранённый черновик Т1',
            $fields[$name]['manual']=>'Введено в черновике',
            $fixedTractor=>$source,
            default=>$sourceLabels[$name]??null,
        };
        if (!$fromSnapshot && !$fields[$name]['manual'] && isset($sourceCatalogs[$name])
            && !str_contains($actualSource??'',$sourceCatalogs[$name])) {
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
    $canViewContracts=$projection===null && isset($fields['customerContract'],$fields['customerInn'],$fields['consignorInn'])
        && workspace_role_matrix_can('catalog.contracts');
    $canChooseContract=$editable && $canViewContracts;
    $showDefaultContract=$viewOnlyPreparation && $canStartPreparation && $canViewContracts
        && ($values['forwarder']??'')==='Да' && $fields['customerContract']['value']==='';
    $contractChoices=$loadContracts && ($canChooseContract || $showDefaultContract)
        ? workspace_trip_etrn_contracts($values,$contractIdentities) : [];
    $defaultContract=null;
    if (($showDefaultContract || $canChooseContract && !array_key_exists('customerContract',$saved))
        && ($values['forwarder']??'')==='Да' && ($values['customerContract']??'')==='') {
        $candidate=workspace_trip_etrn_contract_candidate($contractChoices);
        if (!empty($candidate['complete'])) {
            $defaultContract=$candidate['label'];
            $values['customerContract']=$fields['customerContract']['value']=$defaultContract;
            $fields['customerContract']['actualSource']='Договоры 1С';
            if ($canChooseContract) $fields['customerContract']['defaultContract']=$candidate['id'];
        } elseif (!empty($candidate['issue'])) {
            $fields['customerContract']['sourceIssue']=$candidate['issue'];
        }
    }
    if ($showDefaultContract) $contractChoices=$contractIdentities=[];
    $draftSources['contractIdentities']=$contractIdentities;
    $draftSources['saved']=$saved;
    $draftSources['documentInput']=$documentInput??[];
    $draftSources['ownershipGrounds']=$savedPreparation && isset($documentInput['ownershipGrounds'])
        ? $documentInput['ownershipGrounds'] : $ownershipGrounds;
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
            if (!array_key_exists($side,$draftSnapshot) && !$fields[$side]['manual'] && $fields[$side]['value']!=='') {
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
    if ($draftLocked || $viewOnlyPreparation) {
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
    if ($displayDraftFields) {
        $readiness=workspace_trip_etrn_draft_readiness($fields,array_intersect_key($values,$fields),$requiredConfirmation,
            workspace_trip_etrn_identity()['inn'],$invalidFields,$missingFields,$restricted,$confirmedAddresses,$draftSources['ownershipGrounds']);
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
        $unavailableTimes=array_diff_key(array_fill_keys(WORKSPACE_ETRN_SIGNING_TIME_FIELDS,true),$fields);
        $hasObservers=$editable
            ? trim(workspace_string($trip['AG']??''))!=='' || (bool)workspace_trip_ordered_party_ids('AG',$trip)
            : !empty($documentInput['observerParties']);
        $observersRestricted=false;
        if ($hasObservers) {
            $observerCatalog=vitrine_catalog_links($table)['AG']['id']??null;
            $observersRestricted=!isset($fields['observers'],$publicObserverFields['participantId']) || !$observerCatalog
                || !workspace_can('catalog',(string)$observerCatalog,'view',$table['id']);
        }
        $signingRestricted=$restricted || $unavailableTimes!==[] || workspace_trip_etrn_kontur_signing_restricted(
            $editable ? $values : $draftSnapshot,$fields,$observersRestricted);
    }
    $defaultSources=array_intersect_key($sources,array_fill_keys([
        'forwarder','loaderMode','loadingOwnerMode','loadingTimezone','cargoCondition','package','seal','weightMethod',
        'containerCode','mark','loadingPlaces',
    ],true))+$transportDefaults+($fixTractor ? WORKSPACE_ETRN_FIXED_TRACTOR : []);
    if ($defaultContract!==null) $defaultSources['customerContract']=$defaultContract;
    $draftSources['defaultSources']=$defaultSources;
    $sourceInputs=[$sources,$manualSources,$observerDetails,array_diff_key($routeDetails,['listedDeliveries'=>true])];
    if ($ownershipGrounds) $sourceInputs[]=$ownershipGrounds;
    // Saving a manual value changes the draft, without changing its trip sources.
    $tripTransportDefaults=workspace_trip_etrn_default_transport($sources,[],$appliedCommonDefaults);
    if ($tripTransportDefaults) $sourceInputs[]=$tripTransportDefaults;
    if ($fixTractor) $sourceInputs[]=WORKSPACE_ETRN_FIXED_TRACTOR;
    $canSendT1=$canDraft && $konturDraft && ($stage['state']??null)==='new' && empty($documentInput['konturSendAttempt'])
        && $signingEnabled && !$signingRestricted;
    if ($canSendT1) {
        foreach (WORKSPACE_ETRN_SIGNING_TIME_FIELDS as $name) {
            $fields[$name]['readOnly']=false;
        }
    }
    return ['row'=>(int)$record['row_num'],'record'=>(int)$record['id'],'sourceRevision'=>hash('sha256',wjson($sourceInputs)),
        'draftConflict'=>!empty($doc['supersedesDraft']),
        'owner'=>$owner,'phase'=>$doc['phase']??null,'revision'=>(int)($doc['revision']??0),
        'issuer'=>$issuer,'issuerEditable'=>$issuerEditable,
        'stage'=>$stage,'statusLabel'=>isset($stage['code']) || $incomingOnly && $doc===null && !$cancelled ? $cell['label']
            : workspace_trip_etrn_form_label($owner,$stage,$canDraft,$cancelled),
        'repeatToken'=>$projection===null ? workspace_trip_etrn_repeat_token($doc,$stage,$canDraft,$initialTitleId) : null,
        'previousDocuments'=>$projection===null ? workspace_trip_etrn_previous_documents((int)$record['id']) : [],
        'statusCell'=>workspace_trip_etrn_grid_status($cell,$doc),
        'fields'=>(object)$fields,'requiredRules'=>(object)$rules,'invalidFields'=>$invalidFields,'missingFields'=>$missingFields,
        'preparationReadiness'=>$readiness,
        'customerContractIssue'=>$displayDraftFields ? workspace_trip_etrn_preparation_contract_issue($fields,$values) : null,
        'driverInnIssue'=>$displayDraftFields && isset($fields['driverInn'])
            ? workspace_trip_etrn_driver_inn_issue($values['driverInn']??'') : null,
        'preparationRestricted'=>$restricted,'addressModes'=>workspace_trip_etrn_address_modes(array_intersect_key($values,$fields)),
        'observers'=>array_map(static fn(array $observer): array=>
            array_intersect_key($observer,$publicObserverFields),$draftObservers),
        'route'=>$routeDetails,'edoAddresses'=>(object)$edoAddresses,'mirroredCargo'=>(object)$mirroredCargo,
        'container'=>$container,'date'=>workspace_trip_date_key($trip['F']??''),
        'editable'=>$editable,'draftLocked'=>$draftLocked,'viewOnlyPreparation'=>$viewOnlyPreparation,
        'cancelled'=>$cancelled,'incomingOnly'=>$incomingOnly,
        'prefilledFields'=>workspace_trip_etrn_prefilled_fields($fields,$defaultSources,$values),
        'trialSigning'=>$projection===null && !$cancelled && workspace_role_matrix_can('trip.etrn')
            ? workspace_trip_etrn_trial_signing_info($doc,$incomingOnly) : null,
        'contractChoices'=>$contractChoices,'canChooseContract'=>$canChooseContract,
        'canRetry'=>$canDraft && ($doc['phase']??null)==='pending',
        'canDiscard'=>!$incomingOnly && $owner==='dltk' && workspace_role_matrix_can('trip.etrn')
            && workspace_role_matrix_can('trip.etrn.prepare') && workspace_trip_etrn_can_discard($doc),
        'trial'=>$trial,'diadoc'=>$diadoc,'diadocUnavailable'=>$diadocUnavailable,
        'draftService'=>$kontur ? 'Контур.Логистика' : ($diadoc ? 'Диадок' : null),
        'diadocDraft'=>workspace_trip_etrn_diadoc_is_linked($doc),
        'konturDraft'=>$konturDraft,
        'signingRestricted'=>$signingRestricted,
        'canPrepareAndSignT1'=>$editable && $signingEnabled && !$signingRestricted,
        'canSendT1'=>$canSendT1,
        'sendT1Pending'=>$canDraft && workspace_trip_etrn_kontur_saved($doc) && !empty($documentInput['konturSendAttempt'])
            && ($stage['state']??null)!=='draft-deleted' && ($konturDraft || isset($documentInput['konturSendAttempt']['businessHash'])),
        'konturDraftDeleted'=>($stage['state']??null)==='draft-deleted',
        'diadocPartial'=>($konturDraft || workspace_trip_etrn_diadoc_is_linked($doc))
            && !empty($documentInput['diadocPartial'])];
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
            throw new ApiError('etrn_client_incoming_only','ЭТрН оформляет клиент. Дождитесь входящей накладной.',409);
        }
        $form=workspace_trip_etrn_view($table,$fresh,$draftSources,loadContracts:in_array($intent,['save','saveDraft','saveKonturDraft'],true));
        if ($form['draftConflict']) throw new ApiError('etrn_duplicate',WORKSPACE_ETRN_DRAFT_CONFLICT,409);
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
            throw new ApiError('etrn_sources','Данные рейса изменились. Сверьте выделенные поля перед подписью.',409,['reviewSources'=>true]);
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
        $issue=workspace_trip_etrn_preparation_contract_issue($visible,$effective,$form['canChooseContract']);
        if ($issue!==null) throw new ApiError('etrn_field',$issue,422,['field'=>'customerContract']);
        $ownershipGrounds=workspace_trip_etrn_matching_ownership_grounds($effective,$draftSources['ownershipGrounds']);
        $choice=workspace_trip_etrn_contract_selection($form,$effective,$body['contractSelection']??null,$draftSources['contractIdentities'],
            isset($manual['customerContract']) && $manual['customerContract']!==($visible['customerContract']['value']??''));
        $stored=array_replace($stored,$manual);
        if (($effective['consignorInn']??'')!=='' && $effective['consignorInn']!==$identity['inn']) {
            throw new ApiError('etrn_field','ИНН грузоотправителя должен соответствовать ящику ДЛТК.',422,['field'=>'consignorInn']);
        }
        $gross=workspace_trip_etrn_weight_number($effective['gross']??'');
        $net=workspace_trip_etrn_weight_number($effective['net']??'');
        if ($gross!==null && $net!==null && $net>$gross) {
            throw new ApiError('etrn_field','Масса нетто превышает массу брутто. Сверьте оба поля в блоке «Груз».',422,['field'=>'net']);
        }
        if (isset($visible['driverInn'])) workspace_trip_etrn_diadoc_validate('driverInn',$effective['driverInn']??'');
        $readiness=workspace_trip_etrn_draft_readiness($visible,$effective,$pairConfirmation,$identity['inn'],
            $invalidFields,$missingFields,$restricted,$draftSources['confirmedAddresses'],$ownershipGrounds);
        if ($readiness!==100) {
            throw new ApiError('etrn_not_ready',$restricted ? 'Часть обязательных полей скрыта. Попросите администратора проверить доступ к ЭТрН.' :
                'Проверьте обязательные поля: '.implode(', ',array_map(
                    static fn(string $name): string=>$definitions[$name][0]??$name,array_unique([...$invalidFields,...$missingFields]))).'.',422,
                ['readiness'=>$readiness,'field'=>$invalidFields[0]??$missingFields[0]??null,'preparationRestricted'=>$restricted]);
        }
        $effective=workspace_trip_etrn_diadoc_with_directives($effective);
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
                $diadocXml=workspace_trip_etrn_diadoc_xml($draftFields+['container'=>$form['container']],$ownershipGrounds);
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
            $label=$definitions[$field][0]??'реквизиты грузоотправителя';
            $message=$draftIssue??(isset($pairConfirmation[$field])
                ? 'Сверьте поле «'.$label.'» с карточкой контрагента и подтвердите реквизиты в блоке «Стороны».'
                : 'Сверьте поле «'.$label.'» с реквизитами отправителя в Диадоке.');
            throw new ApiError('etrn_field',$message,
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
        $destination=$effective['destination']??'';
        $redirectedAddress=$submitSavedDraft ? ($previousInput['redirectedDestinationAddress']??null)
            : (!empty($form['route']['redirectedDestination']) ? ($sources['destination']??null) : null);
        if ($destination!=='' && $destination===$redirectedAddress) {
            $documentInput['redirectedDestinationAddress']=$destination;
        }
        if ($ownershipGrounds) $documentInput['ownershipGrounds']=$ownershipGrounds;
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
        $doc=workspace_trip_etrn_document($id);
        if ($next==='pending' && $diadoc) {
            // A direct signing attempt must not turn a rejected T1 into a new local draft.
            if ($kontur && $intent==='saveKonturDraft' && ($body['signAfterSave']??false)===true) {
                $doc['beforeSigning']=$current??[];
            }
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
    try {
        $view=workspace_trip_etrn_view($table,$record);
    } catch (ApiError $error) {
        // A successful discard can remove the last document and therefore the form itself.
        if ($intent!=='discard' || $error->publicCode!=='etrn_client_vehicle') throw $error;
        return ['notRequired'=>true,'statusCell'=>workspace_trip_etrn_cell_status('—',[])];
    }
    return $view+['missing'=>$doc['missing']??[],'draftIssue'=>$doc['draftIssue']??null];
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
    $view=workspace_trip_etrn_view($table,$record,$sources,loadContracts:false);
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
    json_response(workspace_with_access_snapshot(static fn()=>match($body['intent']??null) {
        'repeat'=>workspace_trip_etrn_repeat($table,$record,$body),
        'validatePreparation'=>workspace_trip_etrn_validate_preparation($table,$record,$body),
        'suggestEdoAddress'=>workspace_trip_etrn_suggest_edo_address($table,$record,$body,$suggestAddress),
        'checkEdoAddress'=>workspace_trip_etrn_check_edo_address($table,$record,$body,$readEdoAddress,$suggestAddress,$findAddressByFias),
        'contractChoices'=>workspace_trip_etrn_contract_lookup($table,$record,$body),
        'setIssuer'=>workspace_trip_etrn_set_issuer($table,$record,$body),
        'trialSign'=>workspace_trip_etrn_trial_sign($table,$record,$body),
        'signingCertificateT1'=>workspace_trip_etrn_certificate($table,$record,$sendRequest),
        'prepareSendT1'=>workspace_trip_etrn_kontur_prepare_send($table,$record,$body,$sendRequest),
        'sendT1'=>workspace_trip_etrn_kontur_submit_send($table,$record,$body,$sendRequest),
        'checkSendT1'=>workspace_trip_etrn_kontur_recheck_send($table,$record,$sendRequest),
        default=>workspace_trip_etrn_save($table,$record,$body,$diadocRequest,$konturRequest),
    }));
}
