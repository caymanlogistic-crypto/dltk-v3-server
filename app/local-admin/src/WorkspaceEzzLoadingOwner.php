<?php
declare(strict_types=1);

const WORKSPACE_EZZ_OWNER_NAME_PREFIX='ezz_loading_owner_name_';

function workspace_ezz_terminal_inn(string $value): string {
    // The terminal directory also contains cells displaying INN and KPP together.
    return preg_match('/^(?:ИНН\s*)?([0-9]{10}|[0-9]{12})(?:\s*\/?\s*КПП\s*[0-9]{9})?$/iuD',trim($value),$matches)
        ? $matches[1] : '';
}

function workspace_ezz_loading_terminal_details(array $occurrences): array {
    $addresses=[];
    $inns=[];
    foreach ($occurrences as $occurrence) {
        $address=trim((string)($occurrence['values'][1]??''));
        if ($address==='') continue;
        $key=vitrine_catalog_key($address);
        $addresses[$key]??=$address;
        $rawInn=trim((string)($occurrence['values'][2]??''));
        if ($rawInn!=='') $inns[$key][workspace_ezz_terminal_inn($rawInn)]=true;
    }
    if (count($addresses)!==1 || preg_match('/\R/u',reset($addresses))) return ['address'=>'','ownerInn'=>''];
    $candidates=$inns[array_key_first($addresses)]??[];
    return ['address'=>reset($addresses),'ownerInn'=>count($candidates)===1 ? (string)array_key_first($candidates) : ''];
}

function workspace_terminal_loading_identity(array $directory,int $id): array {
    $terminal=workspace_ezz_loading_terminal_details($directory['entries'][$id]??[]);
    if ($terminal['address']==='') return $terminal;
    $manual=$directory['manualRequisites'][$id]??[];
    if (isset($manual['F'])) $terminal['ownerInn']=workspace_ezz_terminal_inn($manual['F']);
    if (isset($manual['H'])) {
        $name=trim($manual['H']);
        $terminal['owner']=$terminal['ownerInn']==='' || $name==='—' || preg_match('/\R/u',$name) ? '' : $name;
    }
    return $terminal;
}

function workspace_ezz_loading_owner_names(): array {
    $names=[];
    foreach (wquery("SELECT `key`,value FROM workspace_meta WHERE `key` LIKE 'ezz!_loading!_owner!_name!_%' ESCAPE '!'") as $row) {
        $inn=substr($row['key'],strlen(WORKSPACE_EZZ_OWNER_NAME_PREFIX));
        $identity=json_decode($row['value'],true);
        if (($identity['inn']??null)===$inn && is_string($identity['name']??null) && $identity['name']!=='') {
            $names[$inn]=$identity['name'];
        }
    }
    return $names;
}

function workspace_ezz_loading_owner(array $table,array $row,array &$cache): array {
    $empty=['address'=>'','ownerInn'=>'','owner'=>''];
    $terminalId=(int)($row['references']['E']['id']??0);
    $catalogId=(int)(($cache['loadingCatalog']??=vitrine_catalog_links($table)['E']['id']??0));
    if (!$terminalId || !$catalogId || !workspace_can('field','E','view',$table['id'])
        || !workspace_can('catalog',(string)$catalogId,'view',$table['id'])) return $empty;
    if (!isset($cache['loadingTerminals'][$terminalId])) {
        $directory=$cache['terminalDirectory']??workspace_terminal_directory_details($catalogId,$terminalId);
        $cache['loadingTerminals'][$terminalId]=workspace_terminal_loading_identity($directory,$terminalId);
    }
    $terminal=$cache['loadingTerminals'][$terminalId];
    $names=$cache['loadingOwnerNames']??=workspace_ezz_loading_owner_names();
    return $terminal+['owner'=>$names[$terminal['ownerInn']]??''];
}

function workspace_ezz_loading_owner_candidates(array $table,array $recordIds,bool $lock=false): array {
    $trips=array_filter(workspace_ezz_trips($table,$recordIds,true,$lock),static fn(array $trip): bool=>$trip['mayManage']);
    $trips=workspace_ezz_unprepared_trips($trips,workspace_ezz_grid_documents($trips));
    if (!$trips) return [];
    $rows=vitrine_data(array_map('intval',array_column($trips,'row_num')),false,table:$table,includeViewOptions:false,ezzOnly:true)['rows'];
    $byRow=array_column($trips,'id','row_num');
    $cache=[];
    $result=[];
    foreach ($rows as $row) {
        $owner=workspace_ezz_loading_owner($table,$row,$cache);
        if ($owner['ownerInn']!=='' && !isset($cache['loadingTerminals'][$row['references']['E']['id']]['owner'])) {
            $result[(int)$byRow[$row['rowIndex']]]=$owner;
        }
    }
    return $result;
}

function workspace_ezz_remember_loading_owners(array $table,mixed $recordIds): never {
    if (!is_array($recordIds) || !array_is_list($recordIds) || !$recordIds || count($recordIds)>4
        || array_filter($recordIds,static fn(mixed $id): bool=>!is_int($id) || $id<1)) {
        throw new ApiError('ezz_trip','Укажите от 1 до 4 рейсов.');
    }
    workspace_role_matrix_require('trip.ezz');
    $candidates=workspace_ezz_loading_owner_candidates($table,$recordIds);
    $lookedUp=[];
    foreach ($candidates as $owner) {
        $inn=$owner['ownerInn'];
        if (!array_key_exists($inn,$lookedUp)) $lookedUp[$inn]=$owner['owner'] ?: workspace_ezz_dadata_carrier_name($inn,true);
    }
    $names=workspace_transaction(static function () use ($table,$recordIds,$candidates,$lookedUp): array {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        workspace_role_matrix_require('trip.ezz');
        $fresh=workspace_ezz_loading_owner_candidates($table,$recordIds,true);
        $result=[];
        foreach ($fresh as $id=>$owner) {
            $inn=$owner['ownerInn'];
            if (($candidates[$id]['ownerInn']??null)!==$inn) continue;
            $name=$owner['owner'] ?: ($lookedUp[$inn]??'');
            if ($name==='') continue;
            if ($owner['owner']==='' && !isset($result[$inn])) {
                $identity=['inn'=>$inn,'name'=>$name,'source'=>'dadata'];
                wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?)',
                    [WORKSPACE_EZZ_OWNER_NAME_PREFIX.$inn,wjson($identity)]);
                workspace_audit(['category'=>'trip_ezz','action'=>'remember_loading_owner','label'=>'Владелец площадки погрузки ЭЗЗ',
                    'after'=>$identity]);
            }
            $result[$inn]=$name;
        }
        return $result;
    },stableAccess:true);
    json_response(['names'=>(object)$names]);
}
