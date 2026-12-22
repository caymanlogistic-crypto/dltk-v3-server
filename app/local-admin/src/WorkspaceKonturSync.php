<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/WorkspaceCrone.php';
require_once __DIR__.'/WorkspaceKonturEpl.php';
require_once __DIR__.'/WorkspaceTripEtrnStatus.php';

const KONTUR_SYNC_PAGE_SIZE=100;
const KONTUR_SYNC_MAX_SKIP=9799;
const KONTUR_SYNC_ARCHIVE_BATCH=6;

function kontur_sync_document_start(): DateTimeImmutable {
    $value=runtime_config()['KONTUR_LOGISTICS_DOCUMENT_START']??'1970-01-01';
    $zone=new DateTimeZone('Europe/Moscow');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,$zone);
    if ($date===false || $date->format('Y-m-d')!==$value || $date>new DateTimeImmutable('today',$zone)) {
        throw new IntegrationServiceError('configuration','Проверьте начальную дату документов Контур.Логистики.');
    }
    return $date;
}

function kontur_sync_in_document_period(array $item,DateTimeImmutable $begin): bool {
    $value=$item['waybillDocument']['date']??$item['created']??null;
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:$|T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$)/D',$value)) {
        throw new IntegrationServiceError('response','В списке Контур.Логистики нет корректной даты документа или черновика.',200);
    }
    return new DateTimeImmutable($value,$begin->getTimezone()) >= $begin;
}

function kontur_sync_transportations(string $key,DateTimeImmutable $from,DateTimeImmutable $to,
    ?callable $transport,?string $status=null): Generator {
    $query=['From'=>$from->format(DATE_ATOM),'To'=>$to->format(DATE_ATOM),'TimeKind'=>'Modified',
        'SortDirection'=>'Ascending','Take'=>KONTUR_SYNC_PAGE_SIZE];
    if ($status!==null) $query['Statuses']=$status;
    $skip=0;
    $expected=null;
    $rows=[];
    do {
        $page=integration_kontur_get($key,'/v2/transportations?'.http_build_query($query+['Skip'=>$skip],
            '', '&', PHP_QUERY_RFC3986),$transport);
        $items=$page['items']??null;
        $more=$page['hasMoreResults']??null;
        $total=$page['totalCount']??null;
        if (!is_array($items) || !array_is_list($items) || !is_bool($more) || !is_int($total) || $total<0
            || count($items)>KONTUR_SYNC_PAGE_SIZE) {
            throw new IntegrationServiceError('response','Контур.Логистика вернула неверную страницу перевозок.',200);
        }
        $expected??=$total;
        $next=$skip+count($items);
        // The flag indicates a capped count. A change between pages requires a fresh, smaller window.
        if ($more || $total>KONTUR_SYNC_MAX_SKIP+1 || $total!==$expected || $next>$total
            || ($next<$total && (!$items || $next>KONTUR_SYNC_MAX_SKIP))) {
            return yield from kontur_sync_split_window($key,$from,$to,$transport,$status);
        }
        foreach ($items as $item) {
            $id=is_array($item) && integration_kontur_uuid($item['id']??null) ? strtolower($item['id']) : null;
            if ($id===null) throw new IntegrationServiceError('response','В списке есть перевозка без идентификатора.',200);
            if (isset($rows[$id])) {
                return yield from kontur_sync_split_window($key,$from,$to,$transport,$status);
            }
            $rows[$id]=$item;
        }
        $skip=$next;
    } while ($skip<$expected);
    yield from $rows;
}

function kontur_sync_split_window(string $key,DateTimeImmutable $from,DateTimeImmutable $to,
    ?callable $transport,?string $status): Generator {
    $middle=intdiv($from->getTimestamp()+$to->getTimestamp(),2);
    if ($middle<=$from->getTimestamp()) {
        throw new IntegrationServiceError('response','Не удалось получить согласованный список перевозок за указанную секунду.',200);
    }
    $boundary=$from->setTimestamp($middle);
    yield from kontur_sync_transportations($key,$from,$boundary,$transport,$status);
    yield from kontur_sync_transportations($key,$boundary,$to,$transport,$status);
}

function kontur_sync_store_transportation(string $box,string $key,mixed $item,?callable $transport,bool $deletedFromEvent=false): bool {
    if (!is_array($item) || !integration_kontur_uuid($item['id']??null)
        || !is_string($item['status']??null) || !is_string($item['lastModified']??null)
        || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$item['lastModified'])) {
        throw new IntegrationServiceError('response','В списке Контур.Логистики есть некорректная перевозка.',200);
    }
    $id=strtolower($item['id']);
    $modified=(new DateTimeImmutable($item['lastModified']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $old=wquery('SELECT source_modified, summary, detail, archive_retry_at, etrn_status_snapshot FROM kontur_logistics_transportations
        WHERE box_id=? AND transportation_id=?',[$box,$id])->fetch();
    if ($deletedFromEvent && $old) {
        $previousSummary=json_decode($old['summary'],true,64,JSON_THROW_ON_ERROR);
        if ($old['source_modified']===$modified && ($previousSummary['status']??null)!=='DraftDeleted') return false;
        $item+=$previousSummary;
    }
    $summary=wjson($item);
    if ($old && ($old['source_modified']>$modified || ($old['source_modified']===$modified
        && json_decode($old['summary'],true,64,JSON_THROW_ON_ERROR)==$item
        && empty(json_decode($old['etrn_status_snapshot']??'null',true,64,JSON_THROW_ON_ERROR)['unconfirmed'])))) return false;
    $detail=null;
    $data=null;
    if (!$deletedFromEvent) try {
        $data=integration_kontur_get($key,'/v2/transportations/'.$id,$transport);
        if (!is_array($data['transportationInfo']??null) || ($data['transportationInfo']['id']??null)!==$id
            || !is_array($data['docflow']??null)) {
            throw new IntegrationServiceError('response','Контур.Логистика вернула неверные сведения о перевозке.',200);
        }
        $detailModified=$data['transportationInfo']['lastModified']??null;
        if (is_string($detailModified) && strtotime($detailModified)!==false
            && new DateTimeImmutable($detailModified)<new DateTimeImmutable($item['lastModified'])) {
            throw new IntegrationServiceError('response','Контур.Логистика ещё не обновила карточку перевозки.',200);
        }
        $detail=wjson($data);
    } catch (IntegrationServiceError $error) {
        if (strcasecmp($item['status'],'DraftDeleted')!==0 || $error->httpStatus!==404) throw $error;
    }
    $snapshot=workspace_trip_etrn_mirror_snapshot($id,$modified,$data,$old ?: null);
    if (!empty($snapshot['unconfirmed'])) $detail=null;
    $retry=!empty($snapshot['unconfirmed']) ? ($old['archive_retry_at']??null)
        : ($detail!==null && !empty($data['docflow']['titles']) ? gmdate('Y-m-d H:i:s') : null);
    // The full import and the scheduled refresh share the MySQL advisory lock.
    // The clock comparison also protects this UPSERT if two feeds overlap.
    wquery('INSERT INTO kontur_logistics_transportations
        (box_id, transportation_id, source_modified, summary, detail, archive_retry_at, etrn_status_snapshot)
        VALUES (?,?,?,?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE
        summary=IF(fresh.source_modified>=kontur_logistics_transportations.source_modified,fresh.summary,kontur_logistics_transportations.summary),
        detail=IF(fresh.source_modified>=kontur_logistics_transportations.source_modified,
            COALESCE(fresh.detail,kontur_logistics_transportations.detail),kontur_logistics_transportations.detail),
        archive_retry_at=IF(fresh.source_modified>=kontur_logistics_transportations.source_modified,
            fresh.archive_retry_at,kontur_logistics_transportations.archive_retry_at),
        etrn_status_snapshot=IF(fresh.source_modified>=kontur_logistics_transportations.source_modified,
            COALESCE(fresh.etrn_status_snapshot,kontur_logistics_transportations.etrn_status_snapshot),kontur_logistics_transportations.etrn_status_snapshot),
        source_modified=GREATEST(fresh.source_modified,kontur_logistics_transportations.source_modified)',
        [$box,$id,$modified,$summary,$detail,$retry,$snapshot ? wjson($snapshot) : null]);
    return true;
}

function kontur_sync_draft_deletion(array $event): ?array {
    $details=$event['details']['detailsExtended']??[];
    $modified=$event['occurredAtUtc']??$event['dateTimeUtc']??null;
    if (($event['newStatus']??null)!=='DraftDeleted' || ($event['eventType']??null)!=='DraftAction'
        || ($details['draftActionType']??null)!=='Deleted' || !integration_kontur_uuid($event['transportationId']??null)
        || !integration_kontur_uuid($details['draftId']??null) || !is_string($modified)
        || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$modified)) {
        return null;
    }
    return ['id'=>strtolower($event['transportationId']),'draftId'=>strtolower($details['draftId']),
        'status'=>'DraftDeleted','lastModified'=>$modified];
}

function kontur_sync_remove_old_archive(string $box,string $id,string $modified,?string $previous): void {
    if ($previous===null || $previous===$modified) return;
    $path=integration_kontur_archive_path($box,$id,$previous);
    if (is_file($path)) @unlink($path);
}

function kontur_sync_retry_archives(string $box,string $key,callable $archive,int &$count,
    callable $progress,callable $verifyAccess): array {
    // A postponed 404 cannot come due again within the same import.
    $cutoff=gmdate('Y-m-d H:i:s');
    $saved=0;
    $accessHttp=[];
    $accessChecked=false;
    do {
        $rows=wquery('SELECT transportation_id, source_modified, archive_present FROM kontur_logistics_transportations
            WHERE box_id=? AND archive_retry_at<=? ORDER BY archive_retry_at, transportation_id LIMIT '.KONTUR_SYNC_ARCHIVE_BATCH,
            [$box,$cutoff])->fetchAll();
        if (!$rows) break;
        $requests=[];
        foreach ($rows as $record) {
            $id=$record['transportation_id'];
            $requests[$id]=integration_kontur_archive_path($box,$id,$record['source_modified']);
        }
        $outcomes=$archive($key,$requests);
        $failure=null;
        foreach ($rows as $record) {
            $id=$record['transportation_id'];
            $modified=$record['source_modified'];
            $result=$outcomes[$id]??null;
            ++$count;
            if ($result===true) {
                wquery('UPDATE kontur_logistics_transportations SET archive_present=?, archive_retry_at=NULL
                    WHERE box_id=? AND transportation_id=?',[$modified,$box,$id]);
                kontur_sync_remove_old_archive($box,$id,$modified,$record['archive_present']);
                ++$saved;
            } else {
                wquery('UPDATE kontur_logistics_transportations SET archive_retry_at=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6))
                    WHERE box_id=? AND transportation_id=?',[$box,$id]);
                if ($result instanceof IntegrationServiceError && $result->kind==='credentials'
                    && in_array($result->httpStatus,[401,403],true)) {
                    if (!$accessChecked) {
                        $accessChecked=true;
                        try {
                            $verifyAccess();
                        } catch (Throwable $error) {
                            $failure=$error;
                        }
                    }
                    $accessHttp[]=$result->httpStatus;
                } elseif ($result!==false) {
                    $failure??=$result instanceof IntegrationServiceError ? $result
                        : new IntegrationServiceError('unavailable','Получены результаты по части запрошенных архивов ЭТрН.');
                }
            }
        }
        $progress($count,$saved);
        if ($failure!==null) throw $failure;
    } while (count($rows)===KONTUR_SYNC_ARCHIVE_BATCH);
    $codes=array_unique($accessHttp);
    return ['saved'=>$saved,'denied'=>count($accessHttp),'deniedHttp'=>count($codes)===1 ? reset($codes) : null];
}

function kontur_sync_events(string $box,string $key,DateTimeImmutable $begin,?string $cursor,?callable $transport,int &$count,
    ?int &$draftChanges=null,?int $maxPages=null): string {
    do {
        $filter=$cursor===null ? ['FromDt'=>$begin->format(DATE_ATOM)] : ['FromId'=>$cursor];
        $page=integration_kontur_get($key,'/v1/transportations/events?'.http_build_query(
            $filter+['Count'=>100],'','&',PHP_QUERY_RFC3986),$transport);
        $events=$page['events']??null;
        $next=$page['continueFromId']??null;
        if (!is_array($events) || !array_is_list($events) || !is_string($next) || $next==='' || strlen($next)>4096
            || ($events!==[] && $next===$cursor)) {
            throw new IntegrationServiceError('response','Невозможно продолжить чтение событий Контур.Логистики.',200);
        }
        foreach ($events as $event) {
            if (!is_array($event) || !integration_kontur_uuid($event['transportationId']??null)
                || !is_string($event['dateTimeUtc']??null) || strlen($event['dateTimeUtc'])>40) {
                throw new IntegrationServiceError('response','Контур.Логистика вернула неверное событие ЭТрН.',200);
            }
            $payload=wjson($event);
            $eventKey=hash('sha256',is_string($event['id']??null) && $event['id']!=='' ? $event['id'] : $payload);
            wquery('INSERT INTO kontur_logistics_events (box_id,event_key,transportation_id,happened_at,payload)
                VALUES (?,?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE payload=fresh.payload',
                [$box,$eventKey,strtolower($event['transportationId']),$event['dateTimeUtc'],$payload]);
            $deleted=kontur_sync_draft_deletion($event);
            if ($deleted && wquery("SELECT 1 FROM trip_etrn_drafts
                WHERE box_id=? AND transportation_id=? AND title_id=? AND document_id=transportation_id
                AND phase='linked' AND document_input->>'$.draftProvider'='kontur' LIMIT 1",
                [$box,$deleted['id'],$deleted['draftId']])->fetchColumn()) {
                unset($deleted['draftId']);
                if (kontur_sync_store_transportation($box,$key,$deleted,$transport,deletedFromEvent:true)) {
                    $draftChanges=($draftChanges??0)+1;
                }
            }
            ++$count;
        }
        $cursor=$next;
    } while ($events!==[] && ($maxPages===null || --$maxPages>0));
    return $cursor;
}

function kontur_sync_touch_etrn_status(): void {
    wquery("INSERT INTO workspace_meta (`key`,value)
        VALUES ('etrn_status_revision',JSON_QUOTE(CAST(UTC_TIMESTAMP(6) AS CHAR))) AS fresh
        ON DUPLICATE KEY UPDATE value=fresh.value");
}

function kontur_sync_claim(DateTimeImmutable $begin): ?int {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $schedule=crone_schedule(CRONE_KONTUR_JOB,true);
        if ($schedule['last_run_id']!==null) {
            wquery("UPDATE integration_connection_journal SET outcome='interrupted' WHERE id=? AND outcome='running'",
                [(int)$schedule['last_run_id']]);
        }
        $manual=$schedule['requested_by']!==null;
        if (!$manual && (!$schedule['enabled'] || !$schedule['due'])) {
            $db->commit();
            return null;
        }
        $source='CRONE · '.($manual ? 'Ручная загрузка' : 'Автообновление').' · '.INTEGRATION_KONTUR_TITLE;
        $id=integration_connection_journal_add((int)$schedule['requested_by'],$schedule['requested_name']??'Система',
            $source,'running',0,integration_kontur_journal_parameters('sync')+['documentStart'=>$begin->format('Y-m-d')],[]);
        wquery('UPDATE crone_job_schedules SET last_run_id=?,
            next_run_at=TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND),
            requested_by=NULL, requested_name=NULL WHERE job_key=?',[$id,CRONE_KONTUR_JOB]);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function kontur_sync_write_journal(int $id,string $outcome,int $started,array $checks): void {
    wquery('UPDATE integration_connection_journal SET outcome=?, duration_ms=?, checks_json=? WHERE id=?',
        [$outcome,integration_kontur_elapsed($started),wjson($checks),$id]);
}

function kontur_sync_run(?callable $transport=null,?callable $archive=null): string {
    $download=$archive===null ? 'integration_kontur_download_archives'
        : static function(string $key,array $requests) use ($archive): array {
            $results=[];
            foreach ($requests as $id=>$path) $results[$id]=$archive($key,$id,$path);
            return $results;
        };
    $begin=kontur_sync_document_start();
    $lock='dltk.kontur.'.substr(hash('sha256',(string)workspace_db()->query('SELECT DATABASE()')->fetchColumn()),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';
    $draftChanges=0;
    try {
        $id=kontur_sync_claim($begin);
        if ($id===null) return 'idle';
        $started=hrtime(true);
        $stageStarted=$started;
        $resource='Организация';
        $checks=[];
        $count=$updated=0;
        try {
            $key=integrations_enabled_keys(INTEGRATION_KONTUR_PROVIDER)['apiKey'];
            $organization=integration_kontur_organization($key,$transport);
            $box=strtolower($organization['diadocBoxId']);
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,null,1);
            $resource='Перевозки и документооборот ЭТрН';
            $stageStarted=hrtime(true);
            $state=wquery('SELECT synced_through,event_cursor FROM kontur_logistics_organizations WHERE box_id=?',[$box])->fetch();
            $last=$state['synced_through']??null;
            $utc=new DateTimeZone('UTC');
            $from=$last ? max($begin,(new DateTimeImmutable($last,$utc))->modify('-2 minutes')) : new DateTimeImmutable('@0');
            $to=new DateTimeImmutable(gmdate('Y-m-d H:i:s'),$utc);
            $lastProgress=hrtime(true);
            $seen=[];
            foreach ([null,'Archived'] as $status) {
                foreach (kontur_sync_transportations($key,$from,$to,$transport,$status) as $item) {
                    $transportation=strtolower($item['id']);
                    if (isset($seen[$transportation]) || !kontur_sync_in_document_period($item,$begin)) continue;
                    $seen[$transportation]=true;
                    $updated+=(int)kontur_sync_store_transportation($box,$key,$item,$transport);
                    ++$count;
                    if (integration_kontur_elapsed($lastProgress)>=15000) {
                        kontur_sync_write_journal($id,'running',$started,[...$checks,[
                            'resource'=>$resource,'outcome'=>'running','http'=>200,'tls'=>true,
                            'rowCount'=>$count,'updated'=>$updated,'durationMs'=>integration_kontur_elapsed($stageStarted),
                        ]]);
                        $lastProgress=hrtime(true);
                    }
                }
            }
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,null,$count)+['updated'=>$updated];
            $resource='События ЭТрН';
            $stageStarted=hrtime(true);
            $count=0;
            $updated=null;
            $cursor=kontur_sync_events($box,$key,$begin,$state['event_cursor']??null,$transport,$count,$draftChanges);
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,null,$count)+['updated'=>$count];

            $resource='Архивы ЭТрН';
            $stageStarted=hrtime(true);
            $count=0;
            $progress=static function(int $processed,int $saved) use ($id,$started,$checks,$resource,$stageStarted,&$updated,&$lastProgress): void {
                $updated=$saved;
                if (integration_kontur_elapsed($lastProgress)<15000) return;
                kontur_sync_write_journal($id,'running',$started,[...$checks,[
                    'resource'=>$resource,'outcome'=>'running','http'=>null,'tls'=>false,'rowCount'=>$processed,
                    'updated'=>$saved,'durationMs'=>integration_kontur_elapsed($stageStarted),
                ]]);
                $lastProgress=hrtime(true);
            };
            $archived=kontur_sync_retry_archives($box,$key,$download,$count,$progress,
                static fn(): array=>integration_kontur_organization($key,$transport));
            $updated=$archived['saved'];
            $pending=(int)wquery('SELECT COUNT(*) FROM kontur_logistics_transportations
                WHERE box_id=? AND archive_retry_at IS NOT NULL',[$box])->fetchColumn();
            $outcome=$pending===0 ? 'ok' : 'partial';
            $archiveCheck=integration_kontur_diagnostics($resource,$stageStarted,null,$count)
                +['updated'=>$updated,'pending'=>$pending,'accessDenied'=>$archived['denied']];
            $archiveCheck['outcome']=$outcome;
            if ($pending>0) $archiveCheck['resource'].=' · в очереди '.$pending;
            if ($archived['denied']>0) $archiveCheck['resource'].=' · отказов '.$archived['denied'];
            $archiveCheck['http']=match (true) {
                $archived['denied']>0=>$archived['deniedHttp'],
                $count===0=>null,
                $updated===$count=>200,
                $updated===0=>404,
                default=>null,
            };
            $archiveCheck['tls']=$count>0;
            $eplStarted=hrtime(true);
            try {
                $eplDownload=$archive===null
                    ? static fn(string $key,array $requests): array=>integration_kontur_download_archives($key,$requests,true)
                    : $download;
                $epl=kontur_epl_sync($box,$key,$begin,$transport,$eplDownload);
                $eplCheck=integration_kontur_diagnostics('ЭПЛ',$eplStarted,null,$epl['updated'])+['updated'=>$epl['updated']];
                if ($epl['pending']>0) {
                    $eplCheck['resource'].=' · архивов в очереди '.$epl['pending'];
                    $eplCheck['outcome']='partial';
                    $eplCheck['http']=$epl['http'];
                    $outcome='partial';
                }
            } catch (Throwable $eplError) {
                $eplCheck=integration_kontur_diagnostics('ЭПЛ',$eplStarted,$eplError,0);
                $outcome='partial';
            }
            $db=workspace_db();
            $db->beginTransaction();
            try {
                wquery('INSERT INTO kontur_logistics_organizations (box_id, payload, synced_through, event_cursor)
                    VALUES (?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE payload=fresh.payload,
                    synced_through=fresh.synced_through, event_cursor=fresh.event_cursor',
                    [$box,wjson($organization),$to->format('Y-m-d H:i:s'),$cursor]);
                wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_KONTUR_JOB]);
                kontur_sync_write_journal($id,$outcome,$started,[...$checks,$archiveCheck,$eplCheck]);
                $db->commit();
            } catch (Throwable $error) {
                $db->rollBack();
                throw $error;
            }
            return $outcome;
        } catch (Throwable $error) {
            $outcome=integration_kontur_outcome($error);
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,$error,$count)+['updated'=>$updated];
            kontur_sync_write_journal($id,$outcome,$started,$checks);
            return $outcome;
        }
    } finally {
        try {
            if ($draftChanges>0) kontur_sync_touch_etrn_status();
        } finally {
            wquery('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
