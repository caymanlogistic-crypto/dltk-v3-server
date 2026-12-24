<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTransportEzzSync.php';
require_once __DIR__.'/WorkspaceKonturSync.php';
require_once __DIR__.'/WorkspaceEzzArchive.php';
require_once __DIR__.'/WorkspaceEzzParties.php';

function transport_status_first_day(DateTimeImmutable $begin): DateTimeImmutable {
    $day=null;
    foreach (wquery("SELECT r.values_json->>'$.F' AS value FROM records r JOIN table_definitions t ON t.id=r.table_id
        WHERE t.slug='vyvoz' AND r.archived=0 AND r.values_json->>'$.H' IS NOT NULL") as $row) {
        $parsed=workspace_trip_date_key($row['value']);
        if ($parsed!==null && ($day===null || $parsed<$day)) $day=$parsed;
    }
    return $day===null ? new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'))
        : max($begin,(new DateTimeImmutable($day,new DateTimeZone('Europe/Moscow')))->modify('-7 days'));
}

function transport_status_etrn_tick(?callable $transport=null): array {
    $scope=(string)wquery('SELECT DATABASE()')->fetchColumn();
    $lock='dltk.kontur.'.substr(hash('sha256',$scope),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return ['status'=>'busy','count'=>0];
    $count=0;
    try {
        $key=integrations_enabled_keys(INTEGRATION_KONTUR_PROVIDER)['apiKey'];
        $organization=integration_kontur_organization($key,$transport);
        $box=strtolower($organization['diadocBoxId']);
        $org=wquery('SELECT synced_through,event_cursor FROM kontur_logistics_organizations WHERE box_id=?',[$box])->fetch();
        $saved=wquery("SELECT synced_through FROM transport_status_cursors WHERE provider='kontur' AND box_id=?",[$box])->fetchColumn();
        $utc=new DateTimeZone('UTC');
        $now=new DateTimeImmutable('now',$utc);
        $begin=kontur_sync_document_start();
        $previous=$saved ?: ($org['synced_through']??null);
        $from=$previous ? (new DateTimeImmutable($previous,$utc))->modify('-2 minutes') : transport_status_first_day($begin);
        if ($from >= $now) return ['status'=>'ok','count'=>0];
        $end=min($now,$from->modify('+1 day'));
        foreach ([null,'Archived'] as $status) {
            foreach (kontur_sync_transportations($key,$from,$end,$transport,$status) as $item) {
                if (kontur_sync_in_document_period($item,$begin)) $count+=(int)kontur_sync_store_transportation($box,$key,$item,$transport);
            }
        }
        wquery('INSERT INTO kontur_logistics_organizations (box_id,payload) VALUES (?,?) AS fresh
            ON DUPLICATE KEY UPDATE payload=fresh.payload',[$box,wjson($organization)]);
        wquery("INSERT INTO transport_status_cursors (provider,box_id,start_day,synced_through)
            VALUES ('kontur',?,?,?) AS fresh ON DUPLICATE KEY UPDATE synced_through=fresh.synced_through",
            [$box,$begin->format('Y-m-d'),$end->format('Y-m-d H:i:s')]);
        if (wquery("SELECT 1 FROM trip_etrn_drafts WHERE box_id=? AND phase IN ('pending','linked')
            AND document_input->>'$.draftProvider'='kontur' LIMIT 1",[$box])->fetchColumn()) {
            // Both synchronization jobs share the same lock and the same complete event stream.
            $events=0;
            $cursor=kontur_sync_events($box,$key,$begin,$org['event_cursor']??null,$transport,$events,$count,maxPages:5);
            wquery('UPDATE kontur_logistics_organizations SET event_cursor=? WHERE box_id=?',[$cursor,$box]);
        }
        return ['status'=>$end<$now ? 'partial' : 'ok','count'=>$count];
    } finally {
        try {
            if ($count>0) kontur_sync_touch_etrn_status();
        } finally {
            wquery('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}

function transport_status_ezz_tick(?callable $request=null): array {
    $settings=workspace_client_catalog_metadata('ezz_sender');
    $box=integration_diadoc_id($settings['boxId']??null);
    $box??=integration_diadoc_id(workspace_ezz_sender()['boxId']??null);
    if ($box===null) throw new RuntimeException('EZZ sender box unavailable');
    $configured=diadoc_sync_start();
    $start=wquery("SELECT start_day FROM transport_status_cursors WHERE provider='diadoc' AND box_id=?",[$box])->fetchColumn();
    $begin=$start ? new DateTimeImmutable($start,$configured->getTimezone()) : transport_status_first_day($configured);
    $events=transport_status_ezz_events($box,$begin,$request);
    return ['status'=>$events['current'] ? 'ok' : 'partial',
        'count'=>$events['current'] ? transport_status_ezz_project($box) : 0,'events'=>$events['count']];
}

function transport_status_claim(): ?int {
    return workspace_transaction(static function(): ?int {
        $schedule=crone_schedule(CRONE_TRANSPORT_STATUS_JOB,true);
        $manual=$schedule['requested_by']!==null;
        if (!$manual && (!$schedule['enabled'] || !$schedule['due'])) return null;
        if ($schedule['last_run_id']!==null) {
            wquery("UPDATE integration_connection_journal SET outcome='interrupted' WHERE id=? AND outcome='running'",
                [(int)$schedule['last_run_id']]);
        }
        $id=integration_connection_journal_add((int)$schedule['requested_by'],$schedule['requested_name']??'Система',
            INTEGRATION_TRANSPORT_STATUS_SOURCE,'running',0,
            ['provider'=>INTEGRATION_TRANSPORT_STATUS_PROVIDER,'operation'=>'sync','transport'=>'direct'],[]);
        wquery('UPDATE crone_job_schedules SET last_run_id=?,requested_by=NULL,requested_name=NULL,
            next_run_at=TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND)
            WHERE job_key=?',[$id,CRONE_TRANSPORT_STATUS_JOB]);
        return $id;
    });
}

function transport_status_run(?callable $diadoc=null,?callable $kontur=null): string {
    $scope=(string)wquery('SELECT DATABASE()')->fetchColumn();
    $lock='dltk.transport-status.'.substr(hash('sha256',$scope),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';
    try {
        $journal=transport_status_claim();
        if ($journal===null) return 'idle';
        $started=hrtime(true);
        $checks=[];
        $success=0;
        $available=0;
        foreach (['ЭЗЗ · Контур.Диадок'=>static fn()=>transport_status_ezz_tick($diadoc),
            'ЭТрН · Контур.Логистика'=>static fn()=>transport_status_etrn_tick($kontur)] as $title=>$tick) {
            $stageStarted=hrtime(true);
            try {
                $part=$tick();
                if ($part['status']==='ok') ++$success;
                ++$available;
                $checks[]=['resource'=>$title,'outcome'=>$part['status']==='ok' ? 'ok' : 'partial','rowCount'=>$part['count'],
                    'durationMs'=>integration_kontur_elapsed($stageStarted)];
            } catch (Throwable $error) {
                $checks[]=integration_kontur_diagnostics($title,$stageStarted,$error,0);
            }
        }
        $outcome=$success===2 ? 'ok' : ($available ? 'partial' : 'unavailable');
        kontur_sync_write_journal($journal,$outcome,$started,$checks);
        if ($outcome==='ok') {
            wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_TRANSPORT_STATUS_JOB]);
        }
        return $outcome;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
