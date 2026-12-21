<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceUnloadPoints.php';
require_once __DIR__.'/WorkspaceTripEtrnParties.php';
require_once __DIR__.'/WorkspaceTripEtrnXml.php';
require_once __DIR__.'/WorkspaceDirectoryAddressNormalization.php';

const WORKSPACE_DIRECTORY_ADDRESS_JOB='etrn_directory_address_sync_enabled';

function workspace_directory_address_sources(): array {
    $sources=[];
    $unloadCatalog=workspace_unload_catalog_id();
    if ($unloadCatalog) {
        foreach (workspace_unload_points($unloadCatalog) as $point) {
            if (!$point['active']) continue;
            $sources[trim($point['address'])][]=['directory'=>'Точки выгрузки','id'=>(int)$point['id'],
                'name'=>$point['client'] ?: $point['name']];
        }
    }
    $terminalCatalog=(int)wquery("SELECT c.id FROM catalogs c JOIN catalog_bindings b ON c.id=b.catalog_id
        JOIN table_definitions t ON t.id=b.table_id
        WHERE t.slug='vyvoz' AND b.field_key='E' AND c.kind='terminals-main' ORDER BY c.id LIMIT 1")->fetchColumn();
    if (!$terminalCatalog) return $sources;

    $details=workspace_terminal_directory_details($terminalCatalog);
    foreach (wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? AND active=1 ORDER BY id',[$terminalCatalog]) as $terminal) {
        $id=(int)$terminal['id'];
        $addresses=[];
        foreach ($details['entries'][$id]??[] as $occurrence) {
            $address=trim((string)($occurrence['values'][1]??''));
            if ($address!=='') $addresses[$address]=true;
        }
        foreach (array_keys($addresses ?: [''=>true]) as $address) {
            $sources[$address][]=['directory'=>'Терминалы','id'=>$id,'name'=>$terminal['name']];
        }
    }
    return $sources;
}

function workspace_directory_address_input_issue(string $address): ?string {
    if ($address==='') return 'Адрес не указан';
    if (mb_strlen($address)>300 || preg_match('/[\r\n]/u',$address)) return 'Многострочный или слишком длинный адрес';
    if (preg_match('/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu',$address) || preg_match(workspace_unload_full_phone_pattern(),$address)) {
        return 'В строке адреса содержатся контакты';
    }
    return null;
}

function workspace_directory_address_result(string $address,array $suggestions): array {
    $parts=workspace_trip_etrn_address_details($address,$suggestions,$fiasId);
    if ($parts && workspace_directory_address_valid_for_t1($parts)) {
        $formatted=$address;
        foreach ($suggestions as $suggestion) {
            if (($suggestion['fias_id']??null)===$fiasId) {
                $formatted=$suggestion['address'];
                break;
            }
        }
        return ['source'=>$address,'state'=>'confirmed','parts'=>$parts,'fiasId'=>workspace_trip_etrn_gar_id($fiasId),'formatted'=>$formatted];
    }
    $reason=$parts ? 'Разобранный адрес не укладывается в формат Т1' : match(count($suggestions)) {
        0=>'Адрес не найден в DaData',
        1=>'Совпадение частей адреса не подтверждено',
        default=>'Среди вариантов нет однозначного совпадения',
    };
    return ['source'=>$address,'state'=>'review','reason'=>$reason,
        'suggestions'=>array_values(array_unique(array_filter(array_column(array_slice($suggestions,0,3),'address'))))];
}

function workspace_directory_address_sync(bool $apply,bool $report,int $limit,?callable $lookup=null): array {
    $run=['confirmed'=>0,'confirmedEntries'=>0,'review'=>0,'deferred'=>0,'written'=>0,'issues'=>[]];
    $lock='dltk.directory-address.'.substr(hash('sha256',runtime_config()['DB_NAME']),0,32);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return $run+['busy'=>true];
    try {
        $sources=workspace_directory_address_sources();
        $existing=workspace_directory_address_records(array_map('workspace_directory_address_key',array_keys($sources)));
        $remaining=$limit;
        foreach ($sources as $address=>$entries) {
            $address=(string)$address;
            $key=workspace_directory_address_key($address);
            $record=$existing[$key]??null;
            $issue=workspace_directory_address_input_issue($address);
            if ($issue!==null) $record=['state'=>'review','reason'=>$issue];
            elseif (($record['source']??null)!==$address) {
                if ($remaining===0) { ++$run['deferred']; continue; }
                --$remaining;
                try {
                    $suggestions=$lookup===null ? integration_dadata_suggest_addresses(integrations_enabled_keys('dadata')['apiKey'],$address) : $lookup($address);
                } catch (IntegrationServiceError | ApiError) {
                    $remaining=0;
                    $suggestions=null;
                }
                if ($suggestions===null) { ++$run['deferred']; continue; }
                $record=workspace_directory_address_result($address,$suggestions);
                if ($apply) {
                    $run['written']+=wquery('INSERT INTO workspace_meta(`key`,value) VALUES (?,?)
                        ON DUPLICATE KEY UPDATE value=workspace_meta.value',[$key,wjson($record)])->rowCount();
                }
            }
            if ($record['state']==='confirmed') {
                ++$run['confirmed'];
                $run['confirmedEntries']+=count($entries);
            } else {
                ++$run['review'];
                if ($report) $run['issues'][]=['address'=>$address,'entries'=>$entries,'reason'=>$record['reason'],
                    'suggestions'=>$record['suggestions']??[]];
            }
        }
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
    return $run;
}
