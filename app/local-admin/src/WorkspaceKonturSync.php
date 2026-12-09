<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/WorkspaceCrone.php';

const KONTUR_SYNC_PAGE_SIZE=100;
const KONTUR_SYNC_MAX_SKIP=9799;

function kontur_sync_transportations(string $key,DateTimeImmutable $from,DateTimeImmutable $to,
    ?callable $transport): Generator {
    $query=['From'=>$from->format(DATE_ATOM),'To'=>$to->format(DATE_ATOM),'TimeKind'=>'Modified',
        'SortDirection'=>'Ascending','Take'=>KONTUR_SYNC_PAGE_SIZE];
    $skip=0;
    $expected=null;
    $seen=[];
    do {
        $page=integration_kontur_get($key,'/v2/transportations?'.http_build_query($query+['Skip'=>$skip],
            '', '&', PHP_QUERY_RFC3986),$transport);
        $items=$page['items']??null;
        $more=$page['hasMoreResults']??null;
        $total=$page['totalCount']??null;
        if (!is_array($items) || !array_is_list($items) || !is_bool($more) || !is_int($total) || $total<0
            || count($items)>KONTUR_SYNC_PAGE_SIZE || ($more && !$items)) {
            throw new IntegrationServiceError('response','Контур.Логистика вернула неверную страницу перевозок.',200);
        }
        if (($skip===0 && $total>KONTUR_SYNC_MAX_SKIP+1) || ($more && $skip+count($items)>KONTUR_SYNC_MAX_SKIP)) {
            $middle=intdiv($from->getTimestamp()+$to->getTimestamp(),2);
            if ($middle<=$from->getTimestamp()) {
                throw new IntegrationServiceError('response','Невозможно получить всю страницу за указанную секунду.',200);
            }
            $boundary=$from->setTimestamp($middle);
            yield from kontur_sync_transportations($key,$from,$boundary,$transport);
            yield from kontur_sync_transportations($key,$boundary,$to,$transport);
            return;
        }
        $expected??=$total;
        if ($total!==$expected || (!$more && $skip+count($items)!==$expected)) {
            throw new IntegrationServiceError('response','Список перевозок изменился во время загрузки.',200);
        }
        foreach ($items as $item) {
            $id=is_array($item) && integration_kontur_uuid($item['id']??null) ? strtolower($item['id']) : null;
            if ($id===null || isset($seen[$id])) {
                throw new IntegrationServiceError('response','Страницы списка перевозок не согласованы.',200);
            }
            $seen[$id]=true;
            yield $item;
        }
        $skip+=count($items);
    } while ($more);
}

function kontur_sync_store_transportation(string $box,string $key,mixed $item,?callable $transport,callable $archive): bool {
    if (!is_array($item) || !integration_kontur_uuid($item['id']??null)
        || !is_string($item['status']??null) || !is_string($item['lastModified']??null)
        || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$item['lastModified'])) {
        throw new IntegrationServiceError('response','В списке Контур.Логистики есть некорректная перевозка.',200);
    }
    $id=strtolower($item['id']);
    $modified=(new DateTimeImmutable($item['lastModified']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $old=wquery('SELECT source_modified, summary, archive_present FROM kontur_logistics_transportations
        WHERE box_id=? AND transportation_id=?',[$box,$id])->fetch();
    $summary=wjson($item);
    if ($old && ($old['source_modified']>$modified || ($old['source_modified']===$modified
        && json_decode($old['summary'],true,64,JSON_THROW_ON_ERROR)==$item))) return false;
    $detail=null;
    $archived=false;
    try {
        $data=integration_kontur_get($key,'/v2/transportations/'.$id,$transport);
        if (!is_array($data['transportationInfo']??null) || !is_array($data['docflow']??null)) {
            throw new IntegrationServiceError('response','Контур.Логистика вернула неверные сведения о перевозке.',200);
        }
        $detail=wjson($data);
    } catch (IntegrationServiceError $error) {
        if ($item['status']!=='DraftDeleted' || $error->httpStatus!==404) throw $error;
    }
    $hasTitles=$detail!==null && !empty($data['docflow']['titles']);
    if ($hasTitles) {
        $archived=$archive($key,$id,integration_kontur_archive_path($box,$id,$modified));
    }
    $archiveModified=$archived ? $modified : ($old['archive_present']??null);
    $retry=$hasTitles && !$archived ? gmdate('Y-m-d H:i:s',time()+300) : null;
    wquery('INSERT INTO kontur_logistics_transportations
        (box_id, transportation_id, source_modified, summary, detail, archive_present, archive_retry_at)
        VALUES (?,?,?,?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE source_modified=fresh.source_modified, summary=fresh.summary,
        detail=COALESCE(fresh.detail,kontur_logistics_transportations.detail), archive_present=fresh.archive_present,
        archive_retry_at=fresh.archive_retry_at',[$box,$id,$modified,$summary,$detail,$archiveModified,$retry]);
    if ($archived) kontur_sync_remove_old_archive($box,$id,$modified,$old['archive_present']??null);
    return true;
}

function kontur_sync_remove_old_archive(string $box,string $id,string $modified,?string $previous): void {
    if ($previous===null || $previous===$modified) return;
    $path=integration_kontur_archive_path($box,$id,$previous);
    if (is_file($path)) @unlink($path);
}

function kontur_sync_retry_archives(string $box,string $key,callable $archive,int &$count): int {
    $rows=wquery('SELECT transportation_id, source_modified, archive_present FROM kontur_logistics_transportations
        WHERE box_id=? AND archive_retry_at<=UTC_TIMESTAMP(6) ORDER BY archive_retry_at LIMIT 100',[$box])->fetchAll();
    $saved=0;
    foreach ($rows as $record) {
        $id=$record['transportation_id'];
        $modified=$record['source_modified'];
        $downloaded=$archive($key,$id,integration_kontur_archive_path($box,$id,$modified));
        ++$count;
        if ($downloaded) {
            wquery('UPDATE kontur_logistics_transportations SET archive_present=?, archive_retry_at=NULL
                WHERE box_id=? AND transportation_id=?',[$modified,$box,$id]);
            kontur_sync_remove_old_archive($box,$id,$modified,$record['archive_present']);
            ++$saved;
        } else {
            wquery('UPDATE kontur_logistics_transportations SET archive_retry_at=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6))
                WHERE box_id=? AND transportation_id=?',[$box,$id]);
        }
    }
    return $saved;
}

function kontur_sync_events(string $box,string $key,?string $cursor,?callable $transport,int &$count): string {
    do {
        $filter=$cursor===null ? ['FromDt'=>'1970-01-01T00:00:00Z'] : ['FromId'=>$cursor];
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
            ++$count;
        }
        $cursor=$next;
    } while ($events!==[]);
    return $cursor;
}

function kontur_sync_claim(): ?int {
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
            $source,'running',0,integration_kontur_journal_parameters('sync'),[]);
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
    $archive??='integration_kontur_download_archive';
    $lock='dltk.kontur.'.substr(hash('sha256',(string)workspace_db()->query('SELECT DATABASE()')->fetchColumn()),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';
    try {
        $id=kontur_sync_claim();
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
            $from=$last ? (new DateTimeImmutable($last,$utc))->modify('-2 minutes') : new DateTimeImmutable('@0');
            $to=new DateTimeImmutable(gmdate('Y-m-d H:i:s'),$utc);
            foreach (kontur_sync_transportations($key,$from,$to,$transport) as $item) {
                $updated+=(int)kontur_sync_store_transportation($box,$key,$item,$transport,$archive);
                ++$count;
            }
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,null,$count)+['updated'=>$updated];
            $resource='События ЭТрН';
            $stageStarted=hrtime(true);
            $count=0;
            $updated=null;
            $cursor=kontur_sync_events($box,$key,$state['event_cursor']??null,$transport,$count);
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,null,$count)+['updated'=>$count];

            $resource='Дозагрузка архивов ЭТрН';
            $stageStarted=hrtime(true);
            $count=0;
            $updated=kontur_sync_retry_archives($box,$key,$archive,$count);
            $archiveCheck=integration_kontur_diagnostics($resource,$stageStarted,null,$count)+['updated'=>$updated];
            $archiveCheck['http']=match (true) {
                $count===0=>null,
                $updated===$count=>200,
                $updated===0=>404,
                default=>null,
            };
            $archiveCheck['tls']=$count>0;
            $db=workspace_db();
            $db->beginTransaction();
            try {
                wquery('INSERT INTO kontur_logistics_organizations (box_id, payload, synced_through, event_cursor)
                    VALUES (?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE payload=fresh.payload,
                    synced_through=fresh.synced_through, event_cursor=fresh.event_cursor',
                    [$box,wjson($organization),$to->format('Y-m-d H:i:s'),$cursor]);
                wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_KONTUR_JOB]);
                kontur_sync_write_journal($id,'ok',$started,[...$checks,$archiveCheck]);
                $db->commit();
            } catch (Throwable $error) {
                $db->rollBack();
                throw $error;
            }
            return 'ok';
        } catch (Throwable $error) {
            $outcome=integration_kontur_outcome($error);
            $checks[]=integration_kontur_diagnostics($resource,$stageStarted,$error,$count)+['updated'=>$updated];
            kontur_sync_write_journal($id,$outcome,$started,$checks);
            return $outcome;
        }
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
