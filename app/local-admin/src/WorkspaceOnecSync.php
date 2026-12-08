<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/IntegrationConnectionJournal.php';

const ONEC_DATA_TABS=[
    'clients'=>['Клиенты',['counterparties']],
    'bank'=>['Банковские выписки',['statements','receipts','debits']],
    'incoming'=>['Полученные счета',['incoming']],
    'outgoing'=>['Выставленные счета',['outgoing']],
];

function onec_sync_schedule(bool $lock=false): array {
    $row=wquery('SELECT *, next_run_at<=UTC_TIMESTAMP(6) AS due
        FROM onec_sync_schedule WHERE id=1'.($lock ? ' FOR UPDATE' : ''))->fetch();
    if (!$row) throw new ApiError('onec_setup','Подготовьте таблицы синхронизации 1С.',503);
    return $row;
}

function onec_sync_save_schedule(array $settings): void {
    $enabled=$settings['enabled']??null;
    $minutes=$settings['minutes']??null;
    $version=$settings['version']??null;
    if (!is_bool($enabled) || !is_int($minutes) || $minutes<1 || $minutes>1440 || !is_int($version)) {
        throw new ApiError('onec_schedule','Укажите целый интервал от 1 до 1440 минут.',422);
    }
    $updated=wquery('UPDATE onec_sync_schedule
        SET next_run_at=IF(enabled=0 AND ?=1,UTC_TIMESTAMP(6),
            TIMESTAMPADD(MINUTE,?,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND)),
            enabled=?, interval_minutes=?, version=version+1
        WHERE id=1 AND version=?',[(int)$enabled,$minutes,(int)$enabled,$minutes,$version]);
    if ($updated->rowCount()!==1) {
        throw new ApiError('onec_schedule_conflict','Расписание уже изменилось. Обновите страницу и повторите сохранение.',409);
    }
}

function onec_sync_request(array $user): void {
    wquery('UPDATE onec_sync_schedule SET requested_by=?, requested_name=? WHERE id=1 AND requested_by IS NULL',
        [(int)$user['id'],$user['name']]);
}

function onec_sync_write_journal(int $id, string $state, array $checks, int $started): void {
    wquery('UPDATE integration_connection_journal SET outcome=?, duration_ms=?, checks_json=? WHERE id=?',
        [$state,(int)((hrtime(true)-$started)/1000000),wjson(array_values($checks)),$id]);
}

function onec_sync_check(string $resource): array {
    return ['resource'=>$resource,'outcome'=>'running','rowCount'=>0,'pages'=>0,'inserted'=>0,'updated'=>0,
        'proxy'=>null,'tls'=>false,'http'=>null,'durationMs'=>0];
}

function onec_sync_http_check(array &$check, array $response): void {
    foreach (['proxy','tls','http'] as $name) $check[$name]=$response[$name];
    $check['durationMs']+=(int)$response['durationMs'];
}

function onec_sync_record_key(array $row, array $keyFields): string {
    $key=[];
    foreach ($keyFields as $field) {
        $value=$row[$field]??null;
        if (!is_scalar($value) || $value==='') {
            throw new IntegrationServiceError('response','В записи 1С отсутствует ключ.');
        }
        $key[]=$value;
    }
    return hash('sha256',wjson($key));
}

function onec_sync_store_page(string $resource, array $records): array {
    $inserted=$updated=0;
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $save=$db->prepare('INSERT INTO onec_data_records
            (resource,record_key,ref_key,record_date,payload,payload_hash)
            VALUES (?,?,?,?,?,?) AS incoming_row
            ON DUPLICATE KEY UPDATE
                ref_key=incoming_row.ref_key, record_date=incoming_row.record_date,
                payload=IF(onec_data_records.payload_hash=incoming_row.payload_hash,onec_data_records.payload,incoming_row.payload),
                payload_hash=incoming_row.payload_hash');
        foreach ($records as $key=>$row) {
            $ref=$row['Ref_Key']??null;
            $ref=is_string($ref) && preg_match('/^[0-9a-f-]{36}$/iD',$ref) ? strtolower($ref) : null;
            $date=$row['Date']??$row['Дата']??null;
            $date=is_string($date) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?$/D',$date)
                && strlen($date)<=32 ? $date : null;
            ksort($row);
            $payload=wjson($row);
            $save->execute([$resource,$key,$ref,$date,$payload,hash('sha256',$payload)]);
            $inserted+=(int)($save->rowCount()===1);
            $updated+=(int)($save->rowCount()===2);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return [$inserted,$updated];
}

function onec_sync_download_resource(string $resource, array $keyFields, callable $fetch,
    array &$check, callable $progress): void {
    $seen=[];
    $pageSize=200;
    while (true) {
        $url=integration_onec_resource_url($resource,[
            '$orderby'=>implode(',',$keyFields),'$skip'=>$check['rowCount'],'$top'=>$pageSize,'allowedOnly'=>'true',
        ]);
        $response=$fetch($resource,$url);
        onec_sync_http_check($check,$response);
        if ($response['outcome']==='size' && $pageSize>1) {
            $pageSize=max(1,intdiv($pageSize,2));
            continue;
        }
        if ($response['outcome']!=='ok') {
            throw new IntegrationServiceError($response['outcome'],'Не удалось прочитать страницу 1С.');
        }
        if ($response['rows']===[]) break;

        $records=[];
        foreach ($response['rows'] as $row) {
            if (!is_array($row)) throw new IntegrationServiceError('response','Некорректная запись 1С.');
            $key=onec_sync_record_key($row,$keyFields);
            if (isset($seen[$key])) {
                throw new IntegrationServiceError('response','1С повторила ключ записи при постраничном чтении.');
            }
            $seen[$key]=true;
            $records[$key]=$row;
        }
        [$inserted,$updated]=onec_sync_store_page($resource,$records);
        $check['rowCount']+=count($records);
        $check['pages']++;
        $check['inserted']+=$inserted;
        $check['updated']+=$updated;
        $progress();
    }

    $countUrl=INTEGRATION_ONEC_URL.rawurlencode(INTEGRATION_ONEC_RESOURCES[$resource][0]).'/$count?allowedOnly=true';
    $count=$fetch($resource.':count',$countUrl);
    onec_sync_http_check($check,$count);
    if ($count['outcome']!=='ok') {
        throw new IntegrationServiceError($count['outcome'],'Не удалось сверить число записей в 1С.');
    }
    $check['sourceCount']=$count['sourceCount'];
    if ($check['rowCount']!==$check['sourceCount']) {
        throw new IntegrationServiceError('count_mismatch','Число загруженных записей не совпало с выдачей 1С.');
    }
}

function onec_sync_claim(array $parameters): ?int {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $schedule=onec_sync_schedule(true);
        if ($schedule['last_run_id']!==null) {
            wquery("UPDATE integration_connection_journal SET outcome='interrupted' WHERE id=? AND outcome='running'",
                [(int)$schedule['last_run_id']]);
        }
        $manual=$schedule['requested_by']!==null;
        if (!$manual && (!$schedule['enabled'] || !$schedule['due'])) {
            $db->commit();
            return null;
        }
        $id=integration_connection_journal_add((int)$schedule['requested_by'],
            $schedule['requested_name']??'Система', $manual ? 'CRONE · Ручная загрузка 1С' : 'CRONE · Автообновление 1С',
            'running',0,$parameters,[]);
        wquery('UPDATE onec_sync_schedule
            SET last_run_id=?,
                next_run_at=TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND),
                requested_by=NULL, requested_name=NULL WHERE id=1',[$id]);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function onec_sync_run(?callable $transport=null): string {
    $lock='dltk.onec.'.substr(hash('sha256',(string)workspace_db()->query('SELECT DATABASE()')->fetchColumn()),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';

    $id=null;
    $checks=[];
    $started=hrtime(true);
    try {
        $parameters=integration_onec_parameters();
        // Keep only the routing mode and public endpoint in the import journal.
        $journalParameters=array_intersect_key($parameters,array_flip(['url','transport','proxyPort']))
            +['operation'=>'sync','method'=>'GET','odataLogin'=>''];
        $id=onec_sync_claim($journalParameters);
        if ($id===null) return 'idle';

        $checks['metadata']=onec_sync_check('metadata');
        $progress=static function () use ($id,&$checks,$started): void {
            onec_sync_write_journal($id,'running',$checks,$started);
        };
        $progress();
        $keys=integrations_enabled_keys('onec-demo');
        $fetch=static function (string $resource,string $url) use ($transport,$keys,$parameters): array {
            $results=($transport??'integration_onec_http')([$resource=>$url],$keys,
                $parameters['proxyPort']??null,$parameters['transport']);
            return $results[$resource];
        };
        $metadata=$fetch('metadata',INTEGRATION_ONEC_URL.'$metadata');
        onec_sync_http_check($checks['metadata'],$metadata);
        $checks['metadata']['outcome']=$metadata['outcome'];
        if ($metadata['outcome']!=='ok') {
            throw new IntegrationServiceError($metadata['outcome'],'Не удалось прочитать описание данных 1С.');
        }
        $keySets=array_column($metadata['rows'],'keys','resource');
        $resources=array_merge(...array_column(ONEC_DATA_TABS,1));
        foreach (['incomingLines','outgoingLines'] as $resource) {
            if (isset($keySets[INTEGRATION_ONEC_RESOURCES[$resource][0]])) $resources[]=$resource;
        }

        $succeeded=0;
        $firstError='response';
        foreach ($resources as $resource) {
            $checks[$resource]=onec_sync_check($resource);
            $progress();
            try {
                $keyFields=$keySets[INTEGRATION_ONEC_RESOURCES[$resource][0]]??[];
                if (!$keyFields) throw new IntegrationServiceError('response','Набор не опубликован в 1С.');
                onec_sync_download_resource($resource,$keyFields,$fetch,$checks[$resource],$progress);
                $checks[$resource]['outcome']='ok';
                $succeeded++;
            } catch (Throwable $error) {
                $outcome=$error instanceof IntegrationServiceError ? $error->kind : 'storage';
                if ($succeeded===0) $firstError=$outcome;
                $checks[$resource]['outcome']=$outcome;
            }
            $progress();
        }
        $outcome=$succeeded===count($resources) ? 'ok' : ($succeeded ? 'partial' : $firstError);
        if ($outcome==='ok') {
            $db=workspace_db();
            $db->beginTransaction();
            try {
                onec_sync_write_journal($id,$outcome,$checks,$started);
                wquery('UPDATE onec_sync_schedule SET last_success_at=UTC_TIMESTAMP(6) WHERE id=1');
                $db->commit();
            } catch (Throwable $error) {
                $db->rollBack();
                throw $error;
            }
        } else {
            onec_sync_write_journal($id,$outcome,$checks,$started);
        }
        return $outcome;
    } catch (Throwable $error) {
        if ($id===null) throw $error;
        $outcome=$error instanceof IntegrationServiceError ? $error->kind : 'storage';
        if (($checks['metadata']['outcome']??null)==='running') $checks['metadata']['outcome']=$outcome;
        onec_sync_write_journal($id,$outcome,$checks,$started);
        return $outcome;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
