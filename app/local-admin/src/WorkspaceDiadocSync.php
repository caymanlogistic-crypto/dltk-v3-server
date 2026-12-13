<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/WorkspaceCrone.php';
require_once __DIR__.'/DiadocArchive.php';

function diadoc_sync_ticks(DateTimeImmutable $date): int {
    return ($date->getTimestamp()+62135596800)*10000000;
}

function diadoc_sync_document_date(array $doc): ?string {
    if (is_string($doc['DocumentDate']??null)) {
        foreach (['d.m.Y','Y-m-d'] as $format) {
            $value=DateTimeImmutable::createFromFormat('!'.$format,$doc['DocumentDate']);
            if ($value && $value->format($format)===$doc['DocumentDate']) {
                return $value->format('Y-m-d');
            }
        }
    }
    $incoming=($doc['DocumentDirection']??null)==='Inbound';
    $primary=$incoming ? ['DeliveryTimestampTicks','SendTimestampTicks'] : ['SendTimestampTicks','DeliveryTimestampTicks'];
    foreach ([...$primary,'CreationTimestampTicks','ReceiptTimestampTicks'] as $key) {
        $ticks=$doc[$key]??null;
        if (is_numeric($ticks) && (int)$ticks>621355968000000000) {
            return (new DateTimeImmutable('@'.(intdiv((int)$ticks,10000000)-62135596800)))
                ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d');
        }
    }
    return null;
}

function diadoc_sync_store(string $box,array $doc,string $direction,string $begin,array $labels,bool $event=false): bool {
    $message=integration_diadoc_id($doc['MessageId']??null);
    $entity=integration_diadoc_id($doc['EntityId']??null);
    if ($message===null || $entity===null) throw new IntegrationServiceError('response','В документе Диадока отсутствует ключ.',200);
    $date=diadoc_sync_document_date($doc+['DocumentDirection'=>$direction]);
    if ($date===null || $date<$begin) return false;
    $kind=$doc['TypeNamedId']??$doc['DocumentType']??'Unknown';
    if (!is_string($kind) || !preg_match('/^[A-Za-z0-9_]{1,96}$/D',$kind)) $kind='Unknown';
    $label=mb_substr($labels[$kind]??$kind,0,200);
    unset($doc['IndexKey']);
    $payload=wjson($doc);
    $fingerprint=hash('sha256',$payload);
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $previous=wquery('SELECT fingerprint FROM diadoc_documents WHERE box_id=? AND message_id=? AND entity_id=?',
            [$box,$message,$entity])->fetchColumn();
        wquery('INSERT INTO diadoc_documents
            (box_id,message_id,entity_id,document_type,type_label,document_date,document_number,document_direction,payload,fingerprint)
            VALUES (?,?,?,?,?,?,?,?,?,?) AS new ON DUPLICATE KEY UPDATE document_type=new.document_type,type_label=new.type_label,
            document_date=new.document_date,document_number=new.document_number,document_direction=new.document_direction,
            payload=new.payload,fingerprint=new.fingerprint',
            [$box,$message,$entity,$kind,$label,$date,mb_substr((string)($doc['DocumentNumber']??''),0,255),
                $direction,$payload,$fingerprint]);
        if ($previous!==$fingerprint || $event) {
            wquery('INSERT INTO diadoc_messages (box_id,message_id) VALUES (?,?)
                ON DUPLICATE KEY UPDATE pending=1,retry_at=NULL',[$box,$message]);
        }
        $db->commit();
        return $previous!==$fingerprint;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function diadoc_sync_initial(string $token,string $box,DateTimeImmutable $begin,array $labels): int {
    $changed=0;
    foreach (['Inbound','Outbound','Internal'] as $direction) {
        foreach ([['fromDocumentDate'=>$begin->format('d.m.Y')],['timestampFromTicks'=>diadoc_sync_ticks($begin)]] as $filter) {
            $params=['boxId'=>$box,'filterCategory'=>'Any.'.$direction,'count'=>100]+$filter;
            $seen=[];
            do {
                $response=integration_diadoc_request($token,'/V3/GetDocuments',$params);
                $docs=$response['Documents']??null;
                if (!is_array($docs) || !array_is_list($docs)) {
                    throw new IntegrationServiceError('response','Диадок не вернул страницу реестра.',200);
                }
                foreach ($docs as $doc) $changed+=(int)diadoc_sync_store($box,$doc,$direction,$begin->format('Y-m-d'),$labels);
                if (count($docs)<100) break;
                $cursor=$docs[array_key_last($docs)]['IndexKey']??null;
                if (!is_string($cursor) || $cursor==='' || isset($seen[$cursor])) {
                    throw new IntegrationServiceError('response','Диадок повторил страницу реестра.',200);
                }
                $seen[$cursor]=true;
                $params['afterIndexKey']=$cursor;
            } while (true);
        }
    }
    return $changed;
}

function diadoc_sync_events(string $token,string $box,array $state,array $labels): int {
    $changed=0;
    $after=$state['event_cursor'];
    for ($page=0;$page<25;++$page) {
        $response=integration_diadoc_request($token,'/V4/GetDocflowEvents',['boxId'=>$box,'limit'=>100],[
            'Filter'=>['FromTimestamp'=>['Ticks'=>(int)$state['initial_event_ticks']],'SortDirectionValue'=>'Ascending'],
            'AfterIndexKey'=>$after,'PopulateDocuments'=>false,'InjectEntityContent'=>false,'MessageTypes'=>['Letter'],
        ]);
        $items=$response['Events']??null;
        if (!is_array($items) || !array_is_list($items)) throw new IntegrationServiceError('response','Диадок не вернул ленту событий.',200);
        if (!$items) break;
        $parents=[];
        foreach ($items as $item) {
            $key=$item['DocumentId']??[];
            if (isset($key['MessageId'],$key['EntityId'])) $parents[$key['MessageId'].'/'.$key['EntityId']]=$key;
        }
        foreach ($parents as $key) {
            try {
                $doc=integration_diadoc_request($token,'/V3/GetDocument',[
                    'boxId'=>$box,'messageId'=>$key['MessageId'],'entityId'=>$key['EntityId']]);
            } catch (IntegrationServiceError $error) {
                if ($error->httpStatus!==404) throw $error;
                continue;
            }
            $direction=$doc['DocumentDirection']??wquery(
                'SELECT document_direction FROM diadoc_documents WHERE box_id=? AND message_id=? AND entity_id=?',
                [$box,integration_diadoc_id($key['MessageId']),integration_diadoc_id($key['EntityId'])])->fetchColumn();
            $changed+=(int)diadoc_sync_store($box,$doc,$direction?:'Unknown',$state['document_start'],$labels,true);
        }
        $next=$items[array_key_last($items)]['IndexKey']??null;
        if (!is_string($next) || $next==='' || $after===$next) {
            throw new IntegrationServiceError('response','Не удалось продвинуть курсор событий Диадока.',200);
        }
        wquery('UPDATE diadoc_sync_state SET event_cursor=? WHERE box_id=?',[$next,$box]);
        $after=$next;
        if (count($items)<100) break;
    }
    return $changed;
}

function diadoc_sync_registry(string $token,string $box,DateTimeImmutable $begin): int {
    $labels=[];
    $response=integration_diadoc_request($token,'/V3/GetDocumentTypes',['boxId'=>$box]);
    foreach ($response['DocumentTypes']??[] as $type) {
        if (is_string($type['Name']??null) && is_string($type['Title']??null)) $labels[$type['Name']]=$type['Title'];
    }
    $state=wquery('SELECT * FROM diadoc_sync_state WHERE box_id=?',[$box])->fetch();
    if ($state && $state['document_start']===$begin->format('Y-m-d')) {
        return diadoc_sync_events($token,$box,$state,$labels);
    }
    $ticks=diadoc_sync_ticks(new DateTimeImmutable('-2 minutes'));
    $updated=diadoc_sync_initial($token,$box,$begin,$labels);
    wquery('INSERT INTO diadoc_sync_state (box_id,document_start,initial_event_ticks,event_cursor)
        VALUES (?,?,?,NULL) AS new ON DUPLICATE KEY UPDATE document_start=new.document_start,
        initial_event_ticks=new.initial_event_ticks,event_cursor=NULL',[$box,$begin->format('Y-m-d'),$ticks]);
    return $updated;
}

function diadoc_sync_claim(DateTimeImmutable $begin,bool $drain,string $jobKey=CRONE_DIADOC_JOB): ?int {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $schedule=crone_schedule($jobKey,true);
        $manual=$schedule['requested_by']!==null;
        if (!$drain && !$manual && (!$schedule['enabled'] || !$schedule['due'])) {
            $db->commit();
            return null;
        }
        if ($schedule['last_run_id']!==null) {
            wquery("UPDATE integration_connection_journal SET outcome='interrupted' WHERE id=? AND outcome='running'",[(int)$schedule['last_run_id']]);
        }
        $invoices=$jobKey===CRONE_DIADOC_INVOICES_JOB;
        $title=$invoices ? CRONE_DIADOC_INVOICES_TITLE : INTEGRATION_DIADOC_TITLE;
        $source='CRONE · '.($manual || $drain ? 'Ручная загрузка' : 'Автообновление').' · '.$title;
        $id=integration_connection_journal_add((int)$schedule['requested_by'],$schedule['requested_name']??'Система',
                $source,'running',0,['provider'=>INTEGRATION_DIADOC_PROVIDER,'operation'=>$invoices ? 'invoice-sync' : 'sync',
                    'documentStart'=>$begin->format('Y-m-d'),'url'=>INTEGRATION_DIADOC_API],[]);
        wquery('UPDATE crone_job_schedules SET last_run_id=?,next_run_at=TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP()),
            requested_by=NULL,requested_name=NULL WHERE job_key=?',[$id,$jobKey]);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function diadoc_sync_lock_name(): string {
    return 'dltk.diadoc.'.substr(hash('sha256',(string)workspace_db()->query('SELECT DATABASE()')->fetchColumn()),0,40);
}

function diadoc_sync_token_boxes(): array {
    $token=integration_diadoc_access(true);
    try { $boxes=integration_diadoc_boxes($token); }
    catch (IntegrationServiceError $error) {
        if ($error->httpStatus!==401) throw $error;
        $token=integration_diadoc_access(true,null,true);
        $boxes=integration_diadoc_boxes($token);
    }
    return [$token,$boxes];
}

function diadoc_sync_run(bool $drain=false): string {
    $begin=diadoc_sync_start();
    $lock=diadoc_sync_lock_name();
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';
    try {
        $id=diadoc_sync_claim($begin,$drain);
        if ($id===null) return 'idle';
        $started=hrtime(true);
        $updated=0;
        $detail='Реестр документов';
        try {
            [$token,$boxes]=diadoc_sync_token_boxes();
            foreach ($boxes as $box) $updated+=diadoc_sync_registry($token,$box,$begin);
            $detail='Архивы документов';
            if ($drain && PHP_SAPI==='cli') fwrite(STDOUT,"Диадок: реестр обновлён, документов $updated".PHP_EOL);
            [$archived,$errors]=diadoc_archive_queue($token,$drain);
            $pending=(int)wquery('SELECT COUNT(*) FROM diadoc_messages m WHERE pending=1 AND '.DIADOC_ARCHIVE_IN_PERIOD,
                [$begin->format('Y-m-d')])->fetchColumn();
            $outcome=$pending===0 ? 'ok' : 'partial';
            wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_DIADOC_JOB]);
            $checks=[['resource'=>'Реестр документов','outcome'=>'ok','updated'=>$updated,'http'=>200,'tls'=>true],
                ['resource'=>'Архивы: в очереди '.$pending.', ошибок '.$errors,'outcome'=>$outcome,'updated'=>$archived,'tls'=>true]];
        } catch (Throwable $error) {
            $outcome=$error instanceof IntegrationServiceError ? $error->kind : 'unavailable';
            $checks=[['resource'=>$detail,'outcome'=>$outcome,'http'=>$error instanceof IntegrationServiceError ? $error->httpStatus : null]];
        }
        wquery('UPDATE integration_connection_journal SET outcome=?,duration_ms=?,checks_json=? WHERE id=?',
            [$outcome,(int)((hrtime(true)-$started)/1000000),wjson($checks),$id]);
        return $outcome;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
