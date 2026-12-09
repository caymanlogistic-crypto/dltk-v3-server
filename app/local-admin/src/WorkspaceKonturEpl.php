<?php
declare(strict_types=1);

function kontur_epl_window(string $box,string $key,DateTimeImmutable $begin,?callable $transport): array {
    $base='/v1/epls/news/by-diadoc-box-id/'.$box;
    $cursor=wquery("SELECT event_cursor FROM kontur_logistics_additional_cursors WHERE box_id=? AND kind='epl'",[$box])->fetchColumn();
    if (!is_string($cursor)) {
        $offset=integration_kontur_get($key,$base.'/find-eventId-by-timestamp?'.http_build_query(
            ['timestamp'=>$begin->format(DATE_ATOM)],'','&',PHP_QUERY_RFC3986),$transport);
        $cursor=$offset['eventId']??null;
    }
    $byDocument=[];
    $seen=[];
    while (true) {
        if ($cursor!==null && !integration_kontur_uuid($cursor)) {
            throw new IntegrationServiceError('response','В ленте ЭПЛ получен неверный курсор.',200);
        }
        $query=['count'=>100]+($cursor===null ? [] : ['afterEventId'=>$cursor]);
        $batch=integration_kontur_get($key,$base.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986),$transport);
        $events=$batch['events']??[];
        $next=$batch['nextEventId']??null;
        if (!is_array($events) || !array_is_list($events) || ($next!==null && !integration_kontur_uuid($next))) {
            throw new IntegrationServiceError('response','Контур.Логистика вернула неверную страницу событий ЭПЛ.',200);
        }
        if (!$events) return ['events'=>$byDocument,'cursor'=>$next??$cursor];
        foreach ($events as $event) {
            $id=$event['eventDetails']['eplId']??null;
            $eventId=$event['eventId']??null;
            $time=$event['timestampUtc']??null;
            if (!integration_kontur_uuid($id) || !integration_kontur_uuid($eventId) || !is_string($time)
                || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$time)) {
                throw new IntegrationServiceError('response','В ленте ЭПЛ есть некорректное событие.',200);
            }
            $byDocument[strtolower($id)][strtolower($eventId)]=$event;
        }
        $last=$next??$eventId;
        if ($last===$cursor || isset($seen[$last])) {
            throw new IntegrationServiceError('response','Контур.Логистика повторила страницу событий ЭПЛ.',200);
        }
        $seen[$last]=true;
        $cursor=$last;
        if ($next===null) return ['events'=>$byDocument,'cursor'=>$cursor];
    }
}

function kontur_epl_store(string $box,string $key,string $id,array $events,DateTimeImmutable $begin,?callable $transport): bool {
    $base='/v2/epls/'.$id;
    $details=integration_kontur_get($key,$base,$transport);
    $trip=$details['tripInfo']??null;
    if (!is_array($trip)) {
        throw new IntegrationServiceError('response','Контур.Логистика не вернула карточку ЭПЛ.',200);
    }
    $date=$trip['date']??null;
    if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) && $date<$begin->format('Y-m-d')) return false;
    $latest=null;
    foreach ($events as $event) {
        $time=(new DateTimeImmutable($event['timestampUtc']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $latest=$latest===null ? $time : max($time,$latest);
    }
    $old=wquery("SELECT payload,source_modified,archive_present,archive_retry_at
        FROM kontur_logistics_additional_documents WHERE box_id=? AND kind='epl' AND source_id=?",[$box,$id])->fetch();
    $existing=$old ? json_decode($old['payload'],true,64,JSON_THROW_ON_ERROR) : [];
    $details['events']=array_replace($existing['events']??[],$events);
    $details['fuel']=[];
    foreach (['preTrip'=>'pre-trip/fuel-readings','postTrip'=>'post-trip/fuel-readings','refuels'=>'refuels'] as $name=>$path) {
        try {
            $details['fuel'][$name]=integration_kontur_get($key,'/v1/epls/'.$id.'/'.$path,$transport);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus!==404) throw $error;
        }
    }
    $latest=$old ? max($latest,$old['source_modified']) : $latest;
    $archivePresent=$old['archive_present']??null;
    $retry=$archivePresent===$latest ? null : gmdate('Y-m-d H:i:s');
    wquery("INSERT INTO kontur_logistics_additional_documents
        (box_id,kind,source_id,source_modified,payload,archive_present,archive_retry_at)
        VALUES (?,'epl',?,?,?,?,?) AS fresh ON DUPLICATE KEY UPDATE source_modified=fresh.source_modified,
        payload=fresh.payload,archive_present=fresh.archive_present,archive_retry_at=fresh.archive_retry_at",
        [$box,$id,$latest,wjson($details),$archivePresent,$retry]);
    return true;
}

function kontur_epl_archives(string $box,string $key,callable $download): array {
    $cutoff=gmdate('Y-m-d H:i:s');
    $archives=0;
    $statuses=[];
    do {
        $rows=wquery("SELECT id,source_id,source_modified,archive_present FROM kontur_logistics_additional_documents
            WHERE box_id=? AND kind='epl' AND archive_retry_at<=? ORDER BY archive_retry_at,id LIMIT 6",[$box,$cutoff])->fetchAll();
        if (!$rows) break;
        $requests=[];
        foreach ($rows as $record) {
            $requests[$record['source_id']]=integration_kontur_epl_archive_path($box,$record['source_id'],$record['source_modified']);
        }
        $results=$download($key,$requests);
        foreach ($rows as $record) {
            $id=$record['source_id'];
            $result=$results[$id]??null;
            if ($result===true) {
                wquery('UPDATE kontur_logistics_additional_documents SET archive_present=?,archive_retry_at=NULL WHERE id=?',
                    [$record['source_modified'],(int)$record['id']]);
                if ($record['archive_present']!==null && $record['archive_present']!==$record['source_modified']) {
                    $old=integration_kontur_epl_archive_path($box,$id,$record['archive_present']);
                    if (is_file($old)) @unlink($old);
                }
                ++$archives;
            } else {
                wquery('UPDATE kontur_logistics_additional_documents SET archive_retry_at=TIMESTAMPADD(MINUTE,5,UTC_TIMESTAMP(6))
                    WHERE id=?',[(int)$record['id']]);
                if ($result instanceof IntegrationServiceError && $result->httpStatus!==null) $statuses[$result->httpStatus]=true;
                if ($result===false) $statuses[404]=true;
            }
        }
        if (isset($statuses[429])) break;
    } while (count($rows)===6);
    $pending=(int)wquery("SELECT COUNT(*) FROM kontur_logistics_additional_documents
        WHERE box_id=? AND kind='epl' AND archive_retry_at IS NOT NULL",[$box])->fetchColumn();
    return ['pending'=>$pending,'archives'=>$archives,'http'=>count($statuses)===1 ? array_key_first($statuses) : null];
}

function kontur_epl_sync(string $box,string $key,DateTimeImmutable $begin,?callable $transport,callable $download): array {
    $window=kontur_epl_window($box,$key,$begin,$transport);
    $updated=0;
    foreach ($window['events'] as $id=>$events) {
        $updated+=(int)kontur_epl_store($box,$key,$id,$events,$begin,$transport);
    }
    wquery("INSERT INTO kontur_logistics_additional_cursors (box_id,kind,event_cursor) VALUES (?,'epl',?) AS fresh
        ON DUPLICATE KEY UPDATE event_cursor=fresh.event_cursor",[$box,$window['cursor']]);
    return ['updated'=>$updated]+kontur_epl_archives($box,$key,$download);
}
