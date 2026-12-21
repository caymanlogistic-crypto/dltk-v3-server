<?php
declare(strict_types=1);
require_once __DIR__.'/Workspace.php';
require_once __DIR__.'/WorkspaceTripMargin.php';
require_once __DIR__.'/WorkspaceMarginRules.php';

const VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED = 'Сначала назначьте и сохраните перевозчика, затем внесите расход.';
const VITRINE_TRIP_DRIVER_READ_ONLY = 'ФИО указывается после сохранения расхода. Откройте «Транспорт рейса» из столбца «Перевозчик».';
const VITRINE_TRIP_CARRIER_READ_ONLY = 'Перевозчик выбирается в окне «Транспорт рейса».';

function vitrine_catalog_links(array $table): array {
    if($table['slug']!=='vyvoz')return [];
    static $byTable=[];
    if(isset($byTable[$table['id']]))return $byTable[$table['id']];
    $definitions=[
        'B'=>['kind'=>'clients','target'=>'AL','meta'=>'catalog_managers_','source'=>'Из справочника клиентов','empty'=>'У клиента не указан менеджер','invalid'=>'Выберите клиента из справочника.'],
        'E'=>['kind'=>'terminals-main','invalid'=>'Выберите терминал постановки из справочника.'],
        'I'=>['kind'=>'container-types','invalid'=>'Выберите тип контейнера из справочника.'],
        'AZ'=>['kind'=>'trip-customs-modes','invalid'=>'Выберите ГТД или ВТТ из справочника «Режим».'],
        'K'=>['kind'=>'unload-points','target'=>'L','source'=>'Контакт из справочника точек выгрузки','empty'=>'У точки не указан контакт','invalid'=>'Выберите адрес выгрузки выбранного клиента.'],
        'M'=>['kind'=>'dropoff-points','invalid'=>'Выберите точку сдачи из справочника.'],
        'S'=>['kind'=>'carriers','target'=>'AM','source'=>'Из справочника перевозчиков','empty'=>'У перевозчика не указан логист','invalid'=>'Выберите перевозчика из справочника.'],
        'T'=>['kind'=>'assignment-statuses','invalid'=>'Выберите статус поручения из справочника.'],
        'U'=>['kind'=>'etrn-statuses','invalid'=>'Выберите статус ЭТрН из справочника.'],
        'U2'=>['kind'=>'etrn-signing-statuses','invalid'=>'Выберите статус подписания ЭТРН из справочника.'],
    ];
    foreach (workspace_edo_party_links() as $field=>[$role,$target]) {
        $definitions[$field]=['kind'=>'edo-counterparties','role'=>$role,
            'invalid'=>'Выберите контрагента с подходящей ролью из справочника.'];
        if ($target!==null) $definitions[$field]+=['target'=>$target,'source'=>'Из справочника контрагентов ЭДО',
            'empty'=>'Оператор ЭДО не определён'];
    }
    $links=[];
    $bindings=wquery("SELECT b.field_key,c.id,c.kind FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id WHERE b.table_id=? AND b.field_key IN ('B','E','I','K','M','S','T','U','U2','AA','AC','AE','AG','AZ') ORDER BY c.id",[$table['id']])->fetchAll();
    foreach($bindings as $binding){
        $field=$binding['field_key'];$definition=$definitions[$field];
        if($definition['kind']===$binding['kind']&&!isset($links[$field])){
            $links[$field]=$definition+['id'=>(int)$binding['id']];
        }
    }
    if ($drivers=workspace_fleet_catalog('fleet-drivers')) {
        $links['P']=['id'=>$drivers,'kind'=>'fleet-drivers','source'=>'Из справочника водителей',
            'phoneTarget'=>'Q','phoneEmpty'=>'У водителя не указан телефон',
            'documentsTarget'=>'R','documentsEmpty'=>'У водителя нет данных для ПД',
            'invalid'=>'Выберите водителя из справочника.'];
    }
    return $byTable[$table['id']]=$links;
}

function vitrine_login_preview_table(): ?array {
    $slug = workspace_international_only() ? WORKSPACE_INTERNATIONAL_TABLE : (runtime_config()['APP_LOGIN_TABLE'] ?? '');
    if ($slug === '') return null;

    $table = wquery('SELECT id,slug,title FROM table_definitions WHERE slug=? AND is_demo=TRUE', [$slug])->fetch();
    if (!$table) return null;
    $table['id'] = (int)$table['id'];
    if (!workspace_can('table', (string)$table['id'], 'view', $table['id'])) return null;
    return $table;
}

function vitrine_attached_catalog_menu(int $tableId): array {
    $catalogs = wquery('SELECT DISTINCT c.id,c.title,c.kind FROM catalogs c
        JOIN catalog_bindings b ON b.catalog_id=c.id WHERE b.table_id=? ORDER BY c.id', [$tableId])->fetchAll();
    $menu = [];
    foreach ($catalogs as $catalog) {
        $kind = $catalog['kind'];
        $id = (int)$catalog['id'];
        if (workspace_catalog_kind_hidden_in_vitrine($kind) || workspace_catalog_kind_retired($kind)
            || !workspace_catalog_directory_available($kind) || !workspace_can('catalog', (string)$id, 'view', $tableId)) {
            continue;
        }
        $menu[] = ['id'=>$id, 'title'=>workspace_catalog_display_title($kind,$catalog['title']), 'kind'=>$kind];
    }
    return $menu;
}

function vitrine_bound_catalog_menu(array $tables): array {
    foreach($tables as $table){
        if($table['slug']!=='vyvoz')continue;
        $links=vitrine_catalog_links($table);
        $items=[];
        foreach(['E','I','K','M','P','S','T','U','U2','AZ'] as $field){
            if ($field==='AZ' && !workspace_can('field',$field,'view',$table['id'])) continue;
            $link=$links[$field]??null;
            if (!$link || !workspace_catalog_directory_available($link['kind'])
                || !workspace_can('catalog',(string)$link['id'],'view',$table['id'])) continue;
            $title=wquery('SELECT title FROM catalogs WHERE id=?',[$link['id']])->fetchColumn();
            $items[]=['id'=>$link['id'],'title'=>workspace_catalog_display_title($link['kind'],(string)$title),'kind'=>$link['kind']];
        }
        $additional=wquery("SELECT c.id,c.title,c.kind FROM catalogs c JOIN catalog_bindings b ON c.id=b.catalog_id
            WHERE b.table_id=? AND ((b.field_key='' AND c.kind IN ('drivers-detailed','drivers-legacy',
                'terminals-detailed','application-contacts','application-checks','etrn-carriers','edo-operators','margin-rules',
                'edo-counterparties','carrier-register-template')) OR (b.field_key='EZS' AND c.kind=?)
                OR (b.field_key='DY' AND c.kind=?))
            ORDER BY c.title,c.id",[$table['id'],WORKSPACE_EZZ_STATUS_CATALOG,WORKSPACE_ETRN_STATUS_CATALOG])->fetchAll();
        foreach($additional as $catalog){
            if (workspace_catalog_kind_hidden_in_vitrine($catalog['kind'])
                || workspace_catalog_kind_retired($catalog['kind'])
                || !workspace_catalog_directory_available($catalog['kind'])) continue;
            if(workspace_can('catalog',(string)$catalog['id'],'view',$table['id'])) $items[]=$catalog;
        }
        return $items;
    }
    return [];
}

function vitrine_catalog_values(array $link): array {
    if($link['kind']==='clients')return workspace_client_manager_values($link['id']);
    if($link['kind']==='carriers')return workspace_carrier_logist_values($link['id']);
    if ($link['kind']==='edo-counterparties') {
        return array_map('workspace_edo_party_operator',workspace_edo_party_profiles($link['id']));
    }
    $map=json_decode((string)wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$link['meta'].$link['id']])->fetchColumn(),true);
    return is_array($map)?$map:[];
}

function vitrine_catalog_reference_label(array $reference,?array $link): string {
    if (($link['kind']??null)!=='edo-counterparties' || $reference['catalogId']!==$link['id']) return $reference['name'];
    return workspace_edo_party_label($reference['name'],workspace_edo_party_profiles($link['id'])[$reference['id']]??[]);
}

function vitrine_apply_catalog_dependents(array &$values,array $references,array $links,array $names,array $dependentValues): void {
    foreach ($links as $source=>$link) {
        if ($link['kind']==='edo-counterparties') {
            $reference=$references[$source]??null;
            if (!$reference || $reference['catalogId']!==$link['id']) {
                if ($link['target']===WORKSPACE_TRIP_OBSERVER_EDO_COLUMN) $values[$link['target']]='';
                continue;
            }
            $entryId=$reference['id'];
        } elseif (in_array($link['kind'],['clients','carriers'],true)) {
            $entryId=vitrine_trip_people_source_id($link,$references[$source]??null,$names[$source]??[],workspace_string($values[$source]??''));
        } else {
            $entryId=$names[$source][vitrine_catalog_key($values[$source]??'')]??0;
        }
        $values[$link['target']]=$dependentValues[$source][$entryId]??'';
    }
}

function vitrine_trip_people_source_id(array $link,?array $reference,array $names,string $value): int {
    if ($reference && (int)$reference['catalogId']===(int)$link['id']) return (int)$reference['id'];
    return (int)($names[vitrine_catalog_key($value)]??0);
}

function vitrine_trip_people_catalog_names(int $catalogId): array {
    $entries=wquery("SELECT e.id,e.normalized FROM catalog_entries e WHERE e.catalog_id=?
        AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))",[$catalogId])->fetchAll();
    $entryIds=array_fill_keys(array_column($entries,'id'),true);
    $aliases=array_filter(workspace_client_catalog_aliases($catalogId),static fn($id): bool=>isset($entryIds[$id]));
    return array_column($entries,'id','normalized')+$aliases;
}

function vitrine_catalog_uses_cell_fill(string $kind): bool {
    return in_array($kind,['terminals-main','international-order-statuses'],true) || workspace_is_document_status_catalog($kind);
}

function vitrine_find_catalog_entry(int $catalog,string $name,bool $includeArchived=false,?string $normalized=null): array|false {
    if($name==='')return false;
    $normalized??=vitrine_catalog_key($name);
    $entry=wquery('SELECT id,name,color FROM catalog_entries WHERE catalog_id=? AND normalized=? AND (active=TRUE OR ?=TRUE)',[$catalog,$normalized,(int)$includeArchived])->fetch();
    if($entry||!$includeArchived)return $entry;
    $alias=workspace_client_catalog_aliases($catalog)[$normalized]??0;
    return $alias?wquery('SELECT id,name,color FROM catalog_entries WHERE catalog_id=? AND id=?',[$catalog,$alias])->fetch():false;
}

function vitrine_trip_driver_options(int $catalogId): array {
    static $byCatalog=[];
    if (isset($byCatalog[$catalogId])) return $byCatalog[$catalogId];
    $drivers=wquery("SELECT e.id,e.name FROM catalog_entries e JOIN fleet_driver_profiles p ON p.entry_id=e.id
        WHERE e.catalog_id=? AND e.active=TRUE AND NOT EXISTS (
            SELECT 1 FROM workspace_meta d WHERE d.`key`=CONCAT('catalog_deleted_client_',e.id))
        ORDER BY e.name,e.id",[$catalogId])->fetchAll();
    $counts=array_count_values(array_map(static fn(array $driver): string=>vitrine_catalog_key($driver['name']),$drivers));
    $options=[];
    foreach ($drivers as $driver) {
        $id=(int)$driver['id'];
        $label=$driver['name'];
        if ($counts[vitrine_catalog_key($label)]>1) $label.=' · №'.$id;
        $options[$id]=['id'=>$id,'value'=>$label,'label'=>$label,'name'=>$driver['name']];
    }
    return $byCatalog[$catalogId]=$options;
}

function vitrine_find_trip_driver(int $catalogId,string $value): ?array {
    $key=vitrine_catalog_key($value);
    foreach (vitrine_trip_driver_options($catalogId) as $option) {
        if (vitrine_catalog_key($option['value'])===$key) return $option;
    }
    return null;
}

function vitrine_unload_client_key(array $table,string $clientName,int $clientId=0): string {
    $clientCatalog=vitrine_catalog_links($table)['B']['id']??0;
    if (!$clientId && $clientCatalog) $clientId=(int)(vitrine_find_catalog_entry($clientCatalog,$clientName,true)['id']??0);
    return workspace_unload_client_key($clientId?:null,$clientName);
}

function vitrine_find_unload_point(array $table,array $record,array $values,int $catalogId,string $value,int $pointId=0): ?array {
    $clientRef=(int)wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='B'",[$record['id']])->fetchColumn();
    $clientKey=vitrine_unload_client_key($table,workspace_string($values['B']??''),$clientRef);
    $input=vitrine_catalog_key($value);
    $clientId=str_starts_with($clientKey,'id:') ? (int)substr($clientKey,3) : null;
    foreach (workspace_unload_points($catalogId,$clientId) as $point) {
        if ($pointId && (int)$point['id']!==$pointId) continue;
        if (!$point['active'] || $point['review_required'] || $point['client']==='') continue;
        if ($input!==vitrine_catalog_key($point['address'])) continue;
        $key=workspace_unload_client_key($point['client_id']===null?null:(int)$point['client_id'],$point['client']);
        if ($key===$clientKey && wquery('SELECT active FROM catalog_entries WHERE id=? FOR SHARE',[$point['id']])->fetchColumn()) return $point;
    }
    return null;
}

function vitrine_trip_unload_selection(array $table,array $record,array $values,int $catalogId,array $input): array {
    $selections=[];$points=[];
    foreach ($input as $item) {
        $point=vitrine_find_unload_point($table,$record,$values,$catalogId,$item['address']);
        if (!$point || isset($points[$point['id']])) {
            throw new ApiError('invalid_unload_points',$point
                ? 'Этот адрес уже добавлен в рейс.' : 'Выберите адрес выгрузки выбранного клиента.');
        }
        $id=(int)$point['id'];
        $points[$id]=$point;
        $selections[]=['pointId'=>$id,'redirected'=>$item['redirected']];
    }
    $view=workspace_trip_unload_view($selections,$points,workspace_unload_additional_phones($points));
    if (mb_strlen($view['value'])>20000) throw new ApiError('invalid_unload_points','Суммарная длина адресов превышает 20 000 символов.');
    return [$selections,$view];
}

function vitrine_cell_metadata(array $metadata,string $column): array {
    return $column==='U2' ? [] : ($metadata[column_number($column)]??[]);
}

function vitrine_catalog_original_value(array $record,string $column): string {
    $baseline=json_decode($record['baseline_json'],true);
    $metadata=$record['metadata_zlib']?blob_json($record['metadata_zlib']):[];
    return workspace_string(display_cell(vitrine_cell_metadata($metadata,$column))??($baseline[$column]??''));
}

function vitrine_derived_catalog_columns(array $links): array {
    $columns=[];
    foreach ($links as $source=>$link) {
        if (isset($link['target'])) $columns[$link['target']]=$link+['field'=>$source];
        foreach (['phone','documents'] as $field) {
            if (isset($link[$field.'Target'])) $columns[$link[$field.'Target']]=['source'=>$link['source'],'empty'=>$link[$field.'Empty'],'field'=>$source];
        }
    }
    return $columns;
}

function vitrine_require_manual_field(array $table,string $column): void {
    if ($table['slug']==='vyvoz' && $column==='DX') {
        throw new ApiError('readonly','Откройте карточку оформителя ЭТрН.',403);
    }
    if ($table['slug']===WORKSPACE_INTERNATIONAL_REQUESTS && in_array($column,WORKSPACE_INTERNATIONAL_REQUEST_DERIVED_FIELDS,true)) {
        throw new ApiError('derived_field','Поле заполняется автоматически.',403);
    }
    if ($table['slug']==='vyvoz' && in_array($column,[WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,WORKSPACE_TRIP_UNLOAD_EDO_COLUMN],true)) {
        throw new ApiError('derived_field','Данные берутся из справочника. Эту ячейку нельзя редактировать.',403);
    }
    if ($table['slug']==='vyvoz' && (in_array($column,WORKSPACE_TRIP_INVOICE_COLUMNS,true) || $column===WORKSPACE_TRIP_IDLE_INVOICE_COLUMN || isset(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS[$column]))) {
        throw new ApiError('readonly',WORKSPACE_TRIP_INVOICE_EDIT_NOTE,403);
    }
    if ($column==='P' && isset(vitrine_catalog_links($table)['P'])) {
        throw new ApiError('derived_field',VITRINE_TRIP_DRIVER_READ_ONLY,403);
    }
    if ($column==='S' && isset(vitrine_catalog_links($table)['S'])) {
        throw new ApiError('readonly',VITRINE_TRIP_CARRIER_READ_ONLY,403);
    }
    if ($column==='Z' && workspace_trip_margin_enabled($table)) {
        throw new ApiError('derived_field','Маржа рассчитывается автоматически. Эту ячейку нельзя редактировать.',403);
    }
    if ($table['slug']==='vyvoz' && isset(WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS[$column])) {
        throw new ApiError('derived_field','Сумма рассчитывается по «Итогу ТО». Эту ячейку нельзя редактировать.',403);
    }
    if (workspace_trip_storage_enabled($table) &&
        (in_array($column,WORKSPACE_TRIP_STORAGE_FIELDS,true) || isset(WORKSPACE_TRIP_TOTAL_FIELDS[$column]))) {
        throw new ApiError('derived_field','Ячейка рассчитывается автоматически.',403);
    }
    if (workspace_trip_services_enabled($table)
        && (in_array($column,WORKSPACE_TRIP_SERVICE_FIELDS,true) || isset(WORKSPACE_TRIP_STORAGE_DATES[$column])
            || !empty(array_column($table['columns'],null,'letter')[$column]['tripServiceSubtotal'])
            || isset(array_column($table['columns'],null,'letter')[$column]['tripServiceOperation']))) {
        throw new ApiError('derived_field',WORKSPACE_TRIP_SERVICE_RESULT_NOTE,403);
    }
    if (($table['slug']==='vyvoz' && $column==='AM') || isset(vitrine_derived_catalog_columns(vitrine_catalog_links($table))[$column])) {
        throw new ApiError('derived_field','Данные берутся из справочника. Эту ячейку нельзя редактировать.',403);
    }
}

function vitrine_generic_catalog_bindings(array $table,bool $readInternational=false): array {
    if (empty($table['is_demo']) && !($readInternational && workspace_international_table($table['slug']??null)) &&
        empty($table['internationalRegisters'])) return [];
    static $bindings=[];
    return $bindings[$table['id']]??=array_map('intval',wquery(
        "SELECT field_key,MIN(catalog_id) FROM catalog_bindings WHERE table_id=? AND field_key NOT IN ('','A') GROUP BY field_key",
        [$table['id']])->fetchAll(PDO::FETCH_KEY_PAIR));
}

function vitrine_international_activity_catalogs(array $table): array {
    if ($table['slug']!==WORKSPACE_INTERNATIONAL_TABLE) return [];
    $bindings=array_intersect_key(vitrine_generic_catalog_bindings($table,true),['L'=>true,'R'=>true]);
    return array_filter($bindings,static fn(int $catalog): bool=>workspace_can('catalog',(string)$catalog,'view',$table['id']));
}

function vitrine_catalog_options(array $t,array $links): array {
    $boundChoices=[];$boundCatalogs=[];$catalogVisibility=[];$entriesByName=[];
    $genericBindings=vitrine_generic_catalog_bindings($t);
    $catalogIds=array_column($links,'id')?:[0];
    $catalogSlots=implode(',',array_fill(0,count($catalogIds),'?'));
    foreach(wquery("SELECT b.field_key,c.id AS catalog_id,e.id AS entry_id,e.name,e.normalized,e.active FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id LEFT JOIN catalog_entries e ON e.catalog_id=c.id AND (e.active=TRUE OR c.kind IN ('clients','terminals-main')) WHERE b.table_id=? AND b.field_key NOT IN ('','A') AND c.kind<>'unload-points' AND (?=TRUE OR c.id IN ($catalogSlots)) ORDER BY e.name,e.id",[$t['id'],(int)($t['is_demo'] || !empty($t['internationalRegisters'])),...$catalogIds])->fetchAll() as $option){
        $key=$option['field_key'];$catalogId=(int)$option['catalog_id'];
        $entryId=(int)$option['entry_id'];
        $linked=($links[$key]['id']??0)===$catalogId;
        if (!$linked && (isset($links[$key]) || ($genericBindings[$key]??null)!==$catalogId)) continue;
        $visible=$catalogVisibility[$catalogId]??=workspace_can('catalog',(string)$catalogId,'view',$t['id']);
        if (!$visible && !$linked) continue;
        if ($linked && $links[$key]['kind']==='edo-counterparties') {
            if (!$visible) continue;
            $boundCatalogs[$key]=$catalogId;
            $boundChoices[$key]??=[];
            $profile=workspace_edo_party_profiles($catalogId)[$entryId]??[];
            if ($option['active'] && ($profile[$links[$key]['role']]??'')==='Да') {
                $label=workspace_edo_party_label($option['name'],$profile);
                $entriesByName[$key][vitrine_catalog_key($label)]=$entryId;
                $boundChoices[$key][$entryId]=$label;
            }
            continue;
        }
        if($linked&&$option['entry_id']!==null)$entriesByName[$key][$option['normalized']]=(int)$option['entry_id'];
        if (!$visible) continue;
        $boundCatalogs[$key]=$catalogId;
        $boundChoices[$key]??=[];
        if($option['active'])$boundChoices[$key][$entryId]=$option['name'];
    }
    foreach (['B','S'] as $key) {
        if (isset($links[$key])) $entriesByName[$key]=vitrine_trip_people_catalog_names($links[$key]['id']);
    }
    if (isset($links['E'])) $entriesByName['E']=($entriesByName['E']??[])+workspace_client_catalog_aliases($links['E']['id']);
    foreach ($boundChoices as $key=>$options) {
        $entries=[];
        foreach ($options as $id=>$option) $entries[]=['id'=>$id,'option'=>$option];
        $boundChoices[$key]=array_column(workspace_directory_order_entries($entries,$boundCatalogs[$key]),'option');
    }
    return [$boundChoices,$boundCatalogs,$entriesByName];
}

function vitrine_update_catalog_value(array $table,array $record,array &$values,string $column,string $value,string $previous,array $user,string $action,string $request,string $operation,bool $requireEdit=true,?string $shown=null,bool $publish=true,bool $forceRevision=false): ?array {
    $old=wquery('SELECT value,revision,active FROM cell_versions WHERE record_id=? AND field_key=? FOR UPDATE',[$record['id'],$column])->fetch();
    $baseline=json_decode($record['baseline_json'],true);
    $metadata=$record['metadata_zlib']?blob_json($record['metadata_zlib']):[];
    $display=display_cell(vitrine_cell_metadata($metadata,$column));
    $original=workspace_string($display??($baseline[$column]??''));
    $before=$old?($old['active']?$old['value']:$original):workspace_string($display??($values[$column]??''));
    $changed=$before!==$value || $previous!==$value;
    if (!$changed && !$forceRevision) return null;
    if ($requireEdit) workspace_require('field',$column,'edit',$table['id']);
    $revision=(int)($old['revision']??0)+1;
    $edited=$value!==$original;
    $values[$column]=$value;
    wquery("INSERT INTO cell_versions(record_id,field_key,value,revision,active) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value),revision=VALUES(revision),active=VALUES(active)",[$record['id'],$column,$value,$revision,(int)$edited]);
    if ($changed) workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>(int)$record['row_num'],'column'=>$column,'label'=>next_label($table['columns'],$column),'before'=>$previous!==$value?$previous:$before,'after'=>$value,'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
    $patch=['tableSlug'=>$table['slug'],'row'=>(int)$record['row_num'],'column'=>$column,'value'=>$shown??$value,'revision'=>$revision,'edited'=>$edited,'original'=>$original,'baseHash'=>hash('sha256',$record['baseline_json']),'actorId'=>$user['id'],'actorName'=>$user['name'],'action'=>$action,'requestId'=>$request,'operationId'=>$operation];
    if ($column==='K') $patch+=['referenceId'=>0,'catalogFill'=>null];
    if ($column==='L' && $table['slug']==='vyvoz') {
        $parts=workspace_unload_contact_preview($patch['value']);
        $patch['unloadContactParts']=$parts;
        $patch['unloadContactPreview']=implode(' · ',array_filter($parts,'strlen'));
    }
    if ($publish) workspace_event('cell.changed',$patch);
    return $patch;
}
function next_label(array $columns,string $key): string {foreach($columns as $f)if($f['letter']===$key)return $f['label'];return $key;}
