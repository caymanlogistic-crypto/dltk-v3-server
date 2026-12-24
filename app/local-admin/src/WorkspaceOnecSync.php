<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/WorkspaceCrone.php';

const ONEC_DATA_TABS=[
    'clients'=>['Клиенты',['counterparties']],
    'bank'=>['Банковские выписки',['statements','receipts','debits']],
    'incoming'=>['Полученные счета',['incoming']],
    'outgoing'=>['Выставленные счета',['outgoing']],
    'products'=>['Номенклатура',['products']],
];
const ONEC_SYNC_LINE_PARENTS=['incomingLines'=>'incoming','outgoingLines'=>'outgoing'];
const ONEC_DATA_RELATED_FIELDS=[
    'Организация_Key'=>'organizations',
    'БанковскийСчет_Key'=>'bankAccounts',
    'СчетОрганизации_Key'=>'bankAccounts',
    'СчетКонтрагента_Key'=>'bankAccounts',
    'ОсновнойБанковскийСчет_Key'=>'bankAccounts',
    'ВалютаДокумента_Key'=>'currencies',
    'ВалютаВзаиморасчетов_Key'=>'currencies',
    'ДоговорКонтрагента_Key'=>'contracts',
    'Номенклатура_Key'=>'products',
    'Номенклатура'=>'products',
];

function onec_sync_provider(): string {
    $value=wquery("SELECT value FROM workspace_meta WHERE `key`='onec_data_provider'")->fetchColumn();
    $provider=$value===false ? 'onec-demo' : json_decode($value,true);
    if (!in_array($provider,['onec-demo',INTEGRATION_ONEC_LIVE_PROVIDER],true)) {
        throw new IntegrationServiceError('configuration','Неизвестный источник данных 1С.');
    }
    if (onec_is_live_cache_schema(runtime_config()['DB_NAME'])!==($provider===INTEGRATION_ONEC_LIVE_PROVIDER)) {
        throw new IntegrationServiceError('configuration','Источник 1С не соответствует назначению БД.');
    }
    return $provider;
}

function onec_is_live_cache_schema(string $schema): bool {
    return preg_match('/^dltk_onec_live_[a-z0-9_]{1,39}$/D',$schema)===1;
}

function onec_data_schema_prefix(): string {
    $schema=runtime_config()['ONEC_LIVE_SCHEMA']??'';
    if ($schema==='') return '';
    if (!onec_is_live_cache_schema($schema) || $schema===runtime_config()['DB_NAME']) {
        throw new ApiError('configuration_invalid','Некорректная БД выгрузки боевой 1С.',503);
    }
    return $schema.'.';
}

function onec_sync_document_start(?string $initialDate=null): ?string {
    if ($initialDate!==null) {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$initialDate);
        if (!$date || $date->format('Y-m-d')!==$initialDate || $initialDate<'1000-01-01') {
            throw new InvalidArgumentException('Укажите дату начала в формате ГГГГ-ММ-ДД.');
        }
        wquery('INSERT IGNORE INTO onec_sync_scope (id,document_start) VALUES (1,?)',[$initialDate]);
    }
    $start=wquery('SELECT document_start FROM onec_sync_scope WHERE id=1')->fetchColumn();
    if ($initialDate!==null && $start!==$initialDate) {
        throw new InvalidArgumentException('Дата первичной загрузки уже задана.');
    }
    return $start===false ? null : $start;
}

function onec_sync_date_field(string $resource): ?string {
    return match ($resource) {
        'statements'=>'Дата',
        'receipts','debits','incoming','outgoing'=>'Date',
        default=>null,
    };
}

function onec_sync_reference(array $row): ?string {
    return onec_data_guid($row['Ref_Key']??null);
}

function onec_data_guid(mixed $ref): ?string {
    return is_string($ref) && $ref!=='00000000-0000-0000-0000-000000000000'
        && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$ref)
        ? strtolower($ref) : null;
}

function onec_data_catalog_for_field(string $field,array $row): ?string {
    if ($field==='Номенклатура' && ($row['Номенклатура_Type']??null)!=='StandardODATA.Catalog_Номенклатура') return null;
    return ONEC_DATA_RELATED_FIELDS[$field]??null;
}

function onec_data_related_refs(array $row): array {
    $refs=[];
    foreach (array_intersect_key($row,ONEC_DATA_RELATED_FIELDS) as $field=>$value) {
        $catalog=onec_data_catalog_for_field($field,$row);
        $id=onec_data_guid($value);
        if ($catalog!==null && $id!==null) $refs[$catalog][]=$id;
    }
    return $refs;
}

function onec_sync_row_date(mixed $value): ?string {
    return is_string($value) && strlen($value)<=32
        && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?$/D',$value)
        ? $value : null;
}

function onec_sync_scope_filters(?string $dateField, string $start, ?array $parentRefs): array {
    if ($parentRefs!==null) {
        return array_map(static fn(array $batch): array=>[
            '$filter'=>implode(' or ',array_map(static fn(string $ref): string=>"Ref_Key eq guid'$ref'",$batch)),
        ],array_chunk($parentRefs,25));
    }
    return [$dateField===null ? [] : ['$filter'=>"$dateField ge datetime'{$start}T00:00:00'"]];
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
                ref_key=incoming_row.ref_key, record_date=incoming_row.record_date, source_present=1,
                payload=IF(onec_data_records.payload_hash=incoming_row.payload_hash,onec_data_records.payload,incoming_row.payload),
                payload_hash=incoming_row.payload_hash');
        $fieldKeys=[];
        $dateField=onec_sync_date_field($resource);
        foreach ($records as $key=>$row) {
            $fieldKeys+=array_fill_keys(array_keys($row),true);
            $ref=onec_sync_reference($row);
            $date=onec_sync_row_date($dateField===null ? ($row['Date']??$row['Дата']??null) : ($row[$dateField]??null));
            ksort($row);
            $payload=wjson($row);
            $save->execute([$resource,$key,$ref,$date,$payload,hash('sha256',$payload)]);
            $inserted+=(int)($save->rowCount()===1);
            $updated+=(int)($save->rowCount()===2);
        }
        if ($fieldKeys) {
            $placeholders=implode(',',array_fill(0,count($fieldKeys),'(?,?)'));
            $bindings=[];
            foreach (array_keys($fieldKeys) as $field) array_push($bindings,$resource,$field);
            wquery('INSERT IGNORE INTO onec_data_fields (resource,field_key) VALUES '.$placeholders,$bindings);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return [$inserted,$updated];
}

function onec_sync_hide_missing(string $resource, array $seen): int {
    $current=wquery('SELECT record_key FROM onec_data_records WHERE resource=? AND source_present=1',
        [$resource])->fetchAll(PDO::FETCH_COLUMN);
    $missing=array_diff_key(array_fill_keys($current,true),$seen);
    if (!$missing) return 0;

    $db=workspace_db();
    $db->beginTransaction();
    try {
        foreach (array_chunk(array_keys($missing),500) as $keys) {
            $placeholders=implode(',',array_fill(0,count($keys),'?'));
            wquery("UPDATE onec_data_records SET source_present=0 WHERE resource=? AND record_key IN ($placeholders)",
                [$resource,...$keys]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return count($missing);
}

function onec_sync_download_resource(string $resource, array $keyFields, callable $fetch,
    array &$check, callable $progress, string $start, ?array $parentRefs=null, ?callable $collect=null): array {
    $dateField=onec_sync_date_field($resource);
    $refs=[];
    $seen=[];
    $check['sourceCount']=0;
    $allowedRefs=$parentRefs===null ? null : array_fill_keys($parentRefs,true);
    foreach (onec_sync_scope_filters($dateField,$start,$parentRefs) as $filter) {
        onec_sync_download_selection($resource,$keyFields,$fetch,$check,$progress,
            $filter,$dateField,$start,$allowedRefs,$seen,$refs,$collect);
    }
    $check['hidden']=onec_sync_hide_missing($resource,$seen);
    return array_keys($refs);
}

function onec_sync_download_selection(string $resource, array $keyFields, callable $fetch,
    array &$check, callable $progress, array $filter, ?string $dateField, string $start,
    ?array $allowedRefs, array &$seen, array &$refs, ?callable $collect): void {
    $offset=0;
    $pageSize=200;
    $query=['allowedOnly'=>'true']+$filter;
    while (true) {
        $path=integration_onec_resource_path($resource,$query+[
            '$orderby'=>implode(',',$keyFields),'$skip'=>$offset,'$top'=>$pageSize,
        ]);
        $response=$fetch($resource,$path);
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
            $date=$dateField===null ? null : onec_sync_row_date($row[$dateField]??null);
            $ref=onec_sync_reference($row);
            if (($dateField!==null && ($date===null || $date<$start.'T00:00:00'))
                || ($allowedRefs!==null && !isset($allowedRefs[$ref]))) {
                throw new IntegrationServiceError('response','1С вернула запись за пределами выбранного периода.');
            }
            if (in_array($resource,ONEC_SYNC_LINE_PARENTS,true)) {
                if ($ref===null) throw new IntegrationServiceError('response','1С вернула некорректную ссылку счёта.');
                $refs[$ref]=true;
            }
            $key=onec_sync_record_key($row,$keyFields);
            if (isset($seen[$key])) {
                throw new IntegrationServiceError('response','1С повторила ключ записи при постраничном чтении.');
            }
            $seen[$key]=true;
            $records[$key]=$row;
        }
        [$inserted,$updated]=onec_sync_store_page($resource,$records);
        if ($collect!==null) $collect($records);
        $offset+=count($records);
        $check['rowCount']+=count($records);
        $check['pages']++;
        $check['inserted']+=$inserted;
        $check['updated']+=$updated;
        $progress();
    }

    // The publication accepts allowedOnly on row pages, but not on /$count.
    $countPath=rawurlencode(INTEGRATION_ONEC_RESOURCES[$resource][0])
        .'/$count?'.http_build_query($filter,'','&',PHP_QUERY_RFC3986);
    $count=$fetch($resource.':count',$countPath);
    onec_sync_http_check($check,$count);
    if ($count['outcome']!=='ok') {
        throw new IntegrationServiceError($count['outcome'],'Не удалось сверить число записей в 1С.');
    }
    $check['sourceCount']+=$count['sourceCount'];
    if ($offset!==$count['sourceCount']) {
        throw new IntegrationServiceError('count_mismatch','Число загруженных записей не совпало с выдачей 1С.');
    }
}

function onec_sync_claim(array $parameters, bool $initial): ?int {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $schedule=crone_schedule(CRONE_ONEC_JOB,true);
        if ($schedule['last_run_id']!==null) {
            wquery("UPDATE integration_connection_journal SET outcome='interrupted' WHERE id=? AND outcome='running'",
                [(int)$schedule['last_run_id']]);
        }
        $manual=$initial || $schedule['requested_by']!==null;
        if (!$manual && (!$schedule['enabled'] || !$schedule['due'])) {
            $db->commit();
            return null;
        }
        $id=integration_connection_journal_add((int)$schedule['requested_by'],
            $schedule['requested_name']??'Система', match (true) {
                $initial=>'CRONE · Первичная загрузка 1С',
                $manual=>'CRONE · Ручная загрузка 1С',
                default=>'CRONE · Автообновление 1С',
            },
            'running',0,$parameters,[]);
        wquery('UPDATE crone_job_schedules
            SET last_run_id=?,
                next_run_at=TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP() - INTERVAL SECOND(UTC_TIMESTAMP()) SECOND),
                requested_by=NULL, requested_name=NULL WHERE job_key=?',[$id,CRONE_ONEC_JOB]);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function onec_sync_related_catalogs(array $related, array $keySets, callable $fetch,
    array &$checks, callable $progress, string $start): bool {
    $complete=true;
    foreach ($related as $resource=>$refs) {
        $checks[$resource]=onec_sync_check($resource);
        $progress();
        $keyFields=$keySets[INTEGRATION_ONEC_RESOURCES[$resource][0]]??[];
        try {
            if ($keyFields!==['Ref_Key']) {
                throw new IntegrationServiceError('not_published','Справочник недоступен в публикации 1С.');
            }
            onec_sync_download_resource($resource,$keyFields,$fetch,$checks[$resource],$progress,$start,array_keys($refs));
            if ($checks[$resource]['rowCount']!==count($refs)) {
                $checks[$resource]['missingReferences']=count($refs)-$checks[$resource]['rowCount'];
                throw new IntegrationServiceError('references_missing','1С не вернула часть связанных записей.');
            }
            $checks[$resource]['outcome']='ok';
        } catch (Throwable $error) {
            $checks[$resource]['outcome']=$error instanceof IntegrationServiceError ? $error->kind : 'storage';
            $complete=false;
        }
        $progress();
    }
    return $complete;
}

function onec_sync_run(?callable $transport=null, ?string $initialDate=null): string {
    $lock='dltk.onec.'.substr(hash('sha256',(string)workspace_db()->query('SELECT DATABASE()')->fetchColumn()),0,40);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';

    $id=null;
    $checks=[];
    $started=hrtime(true);
    try {
        $provider=onec_sync_provider();
        $documentStart=onec_sync_document_start($initialDate);
        if ($documentStart===null) return 'awaiting_initial_import';
        $route=integration_onec_sync_route($provider);
        $journalParameters=$route
            +['operation'=>'sync','method'=>'GET','odataLogin'=>'','documentStart'=>$documentStart];
        $id=onec_sync_claim($journalParameters,$initialDate!==null);
        if ($id===null) return 'idle';

        $checks['metadata']=onec_sync_check('metadata');
        $progress=static function () use ($id,&$checks,$started): void {
            onec_sync_write_journal($id,'running',$checks,$started);
        };
        $progress();
        $keys=integrations_enabled_keys($provider);
        $parameters=integration_onec_parameters($provider,$keys);
        if ($parameters['url']!==($route['url']??null)) {
            throw new IntegrationServiceError('configuration','Адрес OData изменился во время запуска. Повторите загрузку.');
        }
        $fetch=static function (string $resource,string $path) use ($transport,$keys,$parameters): array {
            $results=($transport??'integration_onec_http')([$resource=>$parameters['url'].$path],$keys,
                $parameters['proxyPort']??null,$parameters['transport']);
            return $results[$resource];
        };
        $metadata=$fetch('metadata','$metadata');
        onec_sync_http_check($checks['metadata'],$metadata);
        $checks['metadata']['outcome']=$metadata['outcome'];
        if ($metadata['outcome']!=='ok') {
            throw new IntegrationServiceError($metadata['outcome'],'Не удалось прочитать описание данных 1С.');
        }
        $keySets=array_column($metadata['rows'],'keys','resource');
        $resources=array_merge(...array_column(ONEC_DATA_TABS,1));
        // The contract directory also needs agreements not referenced by any invoice.
        $resources[]='contracts';
        foreach (array_keys(ONEC_SYNC_LINE_PARENTS) as $resource) {
            if (isset($keySets[INTEGRATION_ONEC_RESOURCES[$resource][0]])) $resources[]=$resource;
        }

        $succeeded=0;
        $firstError='response';
        $scopedRefs=[];
        $related=[];
        $collect=static function (array $records) use (&$related): void {
            foreach ($records as $record) {
                foreach (onec_data_related_refs($record) as $catalog=>$ids) {
                    foreach ($ids as $ref) $related[$catalog][$ref]=true;
                }
            }
        };
        foreach ($resources as $resource) {
            $checks[$resource]=onec_sync_check($resource);
            $progress();
            try {
                $keyFields=$keySets[INTEGRATION_ONEC_RESOURCES[$resource][0]]??[];
                if (in_array($resource,['products','contracts'],true) && $keyFields!==['Ref_Key']) {
                    throw new IntegrationServiceError('not_published','Справочник недоступен в публикации 1С.');
                }
                if (!$keyFields) throw new IntegrationServiceError('response','Набор не опубликован в 1С.');
                $parent=ONEC_SYNC_LINE_PARENTS[$resource]??null;
                if ($parent!==null && !isset($scopedRefs[$parent])) {
                    throw new IntegrationServiceError('response','Не удалось сверить счета для загрузки товарных строк.');
                }
                $scopedRefs[$resource]=onec_sync_download_resource($resource,$keyFields,$fetch,
                    $checks[$resource],$progress,$documentStart,$parent===null ? null : $scopedRefs[$parent],$collect);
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
        // Full catalogs must never be resynced as a subset of document references.
        $related=array_diff_key($related,$checks);
        $otherSetsOk=$succeeded+(int)($checks['products']['outcome']!=='ok')
            +(int)($checks['contracts']['outcome']!=='ok')===count($resources);
        if ($otherSetsOk && !onec_sync_related_catalogs($related,$keySets,$fetch,$checks,$progress,$documentStart)) {
            $outcome='partial';
        }
        if ($outcome==='ok') {
            $db=workspace_db();
            $db->beginTransaction();
            try {
                onec_sync_write_journal($id,$outcome,$checks,$started);
                wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_ONEC_JOB]);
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
