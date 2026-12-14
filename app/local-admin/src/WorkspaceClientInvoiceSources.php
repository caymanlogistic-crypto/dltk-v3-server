<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceVitrine.php';

const TRIP_BILLING_TRANSPORT_EXTRAS = ['BO'=>'Простой','BR'=>'Тоннаж','BS'=>'Переадресация','BT'=>'Ставка переадресации'];
const TRIP_BILLING_SOURCE_KEY = 'client_invoice_trip_sources';
const TRIP_BILLING_STORAGE_PARTS = [
    'BF_SVH'=>['BC','BF «Хранение на СВХ до выпуска»'],
    'BF_TERMINAL'=>['BE','BF «Хранение на терминале после выпуска»'],
];
function trip_billing_mapping(): array {
    $path=private_dir().'/trip-client-billing-products.json';
    if (!is_file($path)) return [];
    $raw=file_get_contents($path,false,null,0,65536);
    $mapping=is_string($raw) ? json_decode($raw,true) : null;
    if (!is_array($mapping)) {
        throw new ApiError('billing_configuration','Проверьте настройку соответствий услуг и номенклатуры 1С.',503);
    }
    return $mapping;
}

function trip_billing_source_columns(array $table): array {
    $keys=['X','BF',...array_keys(TRIP_BILLING_TRANSPORT_EXTRAS),...WORKSPACE_TRIP_SERVICE_FIELDS];
    $labels=['X'=>'Доход','BF'=>'Хранение']+TRIP_BILLING_TRANSPORT_EXTRAS;
    $options=[];
    foreach ($table['columns'] as $column) {
        $key=$column['letter'];
        if (in_array($key,$keys,true) && workspace_vitrine_field_visible($column,$table['id'])) {
            $options[$key]=$key.' «'.($labels[$key]??$column['label']).'»';
            if ($key==='BF') {
                foreach (TRIP_BILLING_STORAGE_PARTS as $part=>[, $label]) $options[$part]=$label;
            }
        }
    }
    return $options;
}

function trip_billing_source_overrides(bool $lock=false): array {
    if ($lock) wquery('INSERT IGNORE INTO workspace_meta (`key`,value) VALUES (?,?)',[TRIP_BILLING_SOURCE_KEY,'{}']);
    $value=wquery('SELECT value FROM workspace_meta WHERE `key`=?'.($lock ? ' FOR UPDATE' : ''),
        [TRIP_BILLING_SOURCE_KEY])->fetchColumn();
    return $value===false ? [] : json_decode($value,true,64,JSON_THROW_ON_ERROR);
}

function trip_billing_clear_removed_sources(array $overrides,array $before,array $after): void {
    $removed=array_diff(array_column($before,'product'),array_column($after,'product'));
    $changed=false;
    foreach ($removed as $product) {
        if (empty($overrides[$product])) continue;
        $overrides[$product]=[];
        $changed=true;
    }
    if ($changed) wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($overrides),TRIP_BILLING_SOURCE_KEY]);
}

function trip_billing_effective_mapping(array $legacy,array $overrides): array {
    foreach ($legacy as &$scope) {
        $scope=array_filter((array)$scope,static fn($product): bool=>is_string($product) && !array_key_exists($product,$overrides));
    }
    unset($scope);
    foreach ($overrides as $product=>$fields) {
        foreach ($fields as $field) $legacy['default'][$field]=$product;
    }
    return $legacy;
}

function trip_billing_read_source(array $input,array $options): array {
    $product=onec_data_guid($input['product']??null);
    $fields=$input['fields']??null;
    if ($product===null || !is_array($fields) || !array_is_list($fields) || count($fields)>1) {
        throw new ApiError('invalid_invoice','Выберите одну графу Автовывоза или укажите начисление вручную.');
    }
    foreach ($fields as $field) {
        if (!is_string($field) || !isset($options[$field])) {
            throw new ApiError('invalid_invoice','Выберите графу с начислением Автовывоза.');
        }
    }
    return [$product,$fields];
}

function trip_billing_save_source(array $input): array {
    $options=trip_billing_source_columns(workspace_table('vyvoz'));
    [$product,$fields]=trip_billing_read_source($input,$options);
    return workspace_transaction(static function() use ($input,$product,$fields,$options): array {
        $all=trip_billing_source_overrides(true);
        $template=json_decode(client_invoice_template(0)['details'],true,64,JSON_THROW_ON_ERROR);
        if (!in_array($product,array_column($template['lines']??[],'product'),true)) {
            throw new ApiError('stale_invoice','Услуга больше не входит в шаблон. Обновите список.',409);
        }
        $legacy=trip_billing_mapping();
        $current=trip_billing_effective_mapping($legacy,$all);
        $before=trip_billing_source_fields($current,$product,$options);
        if (!client_invoice_products([$product])) throw new ApiError('not_found','Услуга недоступна в 1С.',404);
        if ($fields===$before) return ['fields'=>$fields];
        if ($before!==($input['expected']??null)) {
            throw new ApiError('stale_invoice','Привязка уже изменилась. Обновите список.',409);
        }
        $occupied=array_fill_keys($fields,true);
        foreach ($current as $mapping) {
            $occupied+=array_filter($mapping,static fn(string $ref): bool=>$ref!==$product);
            foreach ($fields as $field) {
                if (isset($mapping[$field]) && $mapping[$field]!==$product) {
                    throw new ApiError('invalid_invoice',$options[$field].' уже привязана к другой услуге.');
                }
            }
        }
        if (isset($occupied['BF']) && array_intersect_key($occupied,TRIP_BILLING_STORAGE_PARTS)) {
            throw new ApiError('invalid_invoice','Выберите общую сумму хранения или начисления до и после выпуска.');
        }
        $all[$product]=$fields;
        wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($all),TRIP_BILLING_SOURCE_KEY]);
        workspace_audit(['row'=>0,'label'=>'Графы Автовывоза','category'=>'client_invoice','action'=>'save_invoice_trip_source',
            'before'=>['product'=>$product,'fields'=>$before],'after'=>['product'=>$product,'fields'=>$fields]]);
        return ['fields'=>$fields];
    });
}

function trip_billing_client_scope(array $mapping,int $clientId,array $sourceColumns): array {
    $scope=($mapping[(string)$clientId]??[])+($mapping['default']??[]);
    return trip_billing_effective_mapping(['default'=>$scope],$sourceColumns)['default'];
}

function trip_billing_save_client_source(array $client,array $input): array {
    $options=trip_billing_source_columns(workspace_table('vyvoz'));
    [$product,$fields]=trip_billing_read_source($input,$options);
    if (!is_int($input['revision']??null) || ($input['revision']===0 && !is_array($input['details']??null))) {
        throw new ApiError('invalid_invoice','Обновите шаблон счёта.');
    }
    return workspace_transaction(static function() use ($client,$input,$options,$product,$fields): array {
        if (!wquery('SELECT active FROM catalog_entries WHERE id=? FOR UPDATE',[$client['id']])->fetchColumn()) {
            throw new ApiError('not_found','Активный клиент не найден.',404);
        }
        $row=client_invoice_template($client['id']);
        $revision=(int)$row['revision'];
        if ($revision!==$input['revision']) throw new ApiError('stale_invoice','Шаблон уже изменён. Обновите список.',409);
        $details=$revision ? json_decode($row['details'],true,64,JSON_THROW_ON_ERROR)
            : client_invoice_details($client,$input['details']??[],allowIncompleteRequisites:true);
        $base=json_decode(client_invoice_template(0)['details'],true,64,JSON_THROW_ON_ERROR);
        $effective=client_invoice_inherited_lines($details['lines'],$base['lines']??[]);
        if (!in_array($product,array_column($details['lines'],'product'),true) && $revision>0) {
            foreach ($effective as $line) {
                if ($line['product']===$product) $details['lines'][]=$line;
            }
        }
        if (!in_array($product,array_column($details['lines'],'product'),true) || !client_invoice_products([$product])) {
            throw new ApiError('not_found','Услуга недоступна в шаблоне.',404);
        }
        $overrides=$details['tripSourceColumns']??[];
        $mapping=trip_billing_effective_mapping(trip_billing_mapping(),trip_billing_source_overrides(true));
        $scope=trip_billing_client_scope($mapping,$client['id'],$overrides);
        $before=trip_billing_source_fields([$scope],$product,$options);
        if ($fields===$before && ($fields!==[] || isset($overrides[$product]))) return ['fields'=>$fields];
        if ($before!==($input['expected']??null)) throw new ApiError('stale_invoice','Привязка уже изменилась. Обновите список.',409);
        if (($input['billingRepair']??false)===true && array_diff($before,$fields)) {
            if (in_array('X',$before,true)) {
                throw new ApiError('invalid_invoice','Эта услуга используется для автодоставки. Откройте шаблон для изменения её привязки.');
            }
            if (($input['confirmReplacement']??false)!==true) {
                throw new ApiError('invalid_invoice','Подтвердите замену действующей привязки услуги.');
            }
        }
        $replaced=[];
        foreach ($fields as $field) {
            $occupied=$scope[$field]??null;
            if (($input['billingRepair']??false)===true && $occupied!==($input['expectedSource']??null)) {
                throw new ApiError('stale_invoice','Привязка графы уже изменилась. Обновите список.',409);
            }
            if ($occupied===null || $occupied===$product) continue;
            $stillAvailable=in_array($occupied,array_column($effective,'product'),true) && client_invoice_products([$occupied]);
            if (($input['billingRepair']??false)!==true || ($input['confirmReplacement']??false)!==true || $stillAvailable) {
                throw new ApiError('invalid_invoice',$options[$field].' уже привязана к другой услуге.');
            }
            $replaced[$field]=$occupied;
            if (isset($overrides[$occupied])) {
                $overrides[$occupied]=array_values(array_diff($overrides[$occupied],[$field]));
            }
        }
        unset($overrides[$product]);
        $overrides[$product]=$fields;
        $scope=trip_billing_client_scope($mapping,$client['id'],$overrides);
        if (isset($scope['BF']) && array_intersect_key($scope,TRIP_BILLING_STORAGE_PARTS)) {
            throw new ApiError('invalid_invoice','Выберите общую сумму хранения или начисления до и после выпуска.');
        }
        client_invoice_store_template($client,$revision,$details,$overrides);
        workspace_audit(['row'=>$client['id'],'label'=>'Графа Автовывоза','category'=>'client_invoice','action'=>'save_invoice_trip_source',
            'before'=>['product'=>$product,'fields'=>$before,'replaced'=>$replaced],'after'=>['product'=>$product,'fields'=>$fields]]);
        return ['fields'=>$fields];
    });
}

function trip_billing_source_fields(array $mapping,string $product,array $options): array {
    $fields=[];
    foreach ($mapping as $scope) {
        foreach (array_intersect_key($scope,$options) as $field=>$ref) {
            if ($ref===$product) $fields[$field]=true;
        }
    }
    return array_keys($fields);
}

function trip_billing_product_sources(?int $clientId=null,array $sourceColumns=[]): ?array {
    try {
        $overrides=trip_billing_source_overrides();
        $mapping=trip_billing_effective_mapping(trip_billing_mapping(),$overrides);
        $options=trip_billing_source_columns(workspace_table('vyvoz'));
    } catch (ApiError $error) {
        if (in_array($error->publicCode,['billing_configuration','forbidden','table_not_found'],true)) return null;
        throw $error;
    }
    if ($clientId!==null) {
        $mapping=[trip_billing_client_scope($mapping,$clientId,$sourceColumns)];
        $overrides=$sourceColumns+$overrides;
    }
    $result=[];
    foreach ($mapping as $scope) {
        foreach (array_intersect_key($scope,$options) as $field=>$product) {
            $result[$product][$field]=$options[$field];
        }
    }
    return ['options'=>$options,'products'=>$result,'summed'=>array_filter($overrides,static fn(array $fields): bool=>count($fields)===2)];
}
