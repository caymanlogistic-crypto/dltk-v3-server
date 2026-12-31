<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripExpenseMax.php';
require_once __DIR__.'/WorkspaceMarginRules.php';

const WORKSPACE_UNDO_LIMIT = 20;
const WORKSPACE_UNDO_BROADCAST_ROW_LIMIT = 500;
const WORKSPACE_UNDO_BROADCAST_RANGE_LIMIT = 6000;

// Only business data and saved view settings participate. Audit, outbox,
// request deduplication and credentials have their own lifecycles.
const WORKSPACE_UNDO_TABLES = [
    'catalog_bindings'=>['catalog_id','table_id','field_key'],
    'catalog_entries'=>['id'],
    'catalogs'=>['id'],
    'cell_versions'=>['record_id','field_key'],
    'client_account_manager_links'=>['client_id','position'],
    'client_manager_links'=>['client_id','manager_id'],
    'fleet_driver_documents'=>['driver_id'],
    'fleet_driver_profiles'=>['entry_id'],
    'fleet_trailer_profiles'=>['plate_key'],
    'fleet_trip_documents'=>['record_id'],
    'fleet_trip_origins'=>['record_id','field_key'],
    'fleet_vehicle_profiles'=>['entry_id'],
    'fleet_vehicle_trailers'=>['vehicle_id'],
    'manager_profiles'=>['entry_id'],
    'record_references'=>['record_id','field_key'],
    'records'=>['id'],
    'roles'=>['id'],
    'trip_carrier_idle_plan'=>['record_id'],
    'unload_point_contacts'=>['id'],
    'unload_point_origins'=>['record_id'],
    'unload_points'=>['entry_id'],
    'user_roles'=>['user_id','role_id'],
    'user_view_preferences'=>['user_id','table_id'],
    'users'=>['id'],
    'workspace_meta'=>['key'],
];

function workspace_undo_identifier(string $name): string {
    if (!preg_match('/^[a-z][a-z0-9_]*$/D',$name)) throw new LogicException('Invalid undo column');
    return '`'.$name.'`';
}

function workspace_undo_enabled(): bool {
    static $enabled;
    return $enabled ??= (bool)wquery("SELECT 1 FROM workspace_meta WHERE `key`='user_undo_v1'")->fetchColumn();
}

function workspace_undo_authority(array $actor): string {
    $rules = array_map('wjson',workspace_access_rules($actor['id']));
    $roles = workspace_current_role_codes();
    sort($rules);
    sort($roles);
    $authority=[$roles,$rules];
    if ($delta=workspace_role_matrix_undo_delta($roles)) $authority[]=$delta;
    return hash('sha256',wjson($authority));
}

function workspace_undo_begin(): void {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || empty($_SESSION['user_id'])
        || ($_SERVER['DLTK_UNDO_REQUEST']??false) || !workspace_undo_enabled()) return;
    $actor = workspace_current_user();
    $GLOBALS['workspaceUndoBatch'] = workspace_undo_capture($actor['id'],workspace_undo_authority($actor));
}

function workspace_undo_capture(int $actorId,string $authority): string {
    wquery('INSERT INTO workspace_undo_batches(actor_id,authority) VALUES(?,?)',[$actorId,$authority]);
    $id = (string)workspace_db()->lastInsertId();
    wquery('SET @dltk_undo_batch=?',[$id]);
    return $id;
}

/** Determine the owner from the saved changes, including batches created before scopes existed. */
function workspace_undo_scope_table_id(int|string $batch): int {
    $tables=$records=[];
    $vyvozScope=false;
    foreach (wquery('SELECT table_name,before_row,after_row FROM workspace_undo_changes WHERE batch_id=?',[$batch]) as $change) {
        foreach (array_unique(array_filter([$change['before_row'],$change['after_row']])) as $image) {
            $row=json_decode($image,true,512,JSON_THROW_ON_ERROR);
            switch ($change['table_name']) {
                case 'records':
                case 'user_view_preferences':
                    $tables[(int)$row['table_id']]=true;
                    break;
                case 'cell_versions':
                case 'record_references':
                case 'fleet_trip_documents':
                case 'fleet_trip_origins':
                case 'trip_carrier_idle_plan':
                case 'unload_point_origins':
                    $records[(int)$row['record_id']]=true;
                    break;
                case 'workspace_meta':
                    $key=$row['key'];
                    if (preg_match('/^trip-(?:row-order|general-drafts|vacated-slot)-(\d+)(?:-|$)/D',$key,$match)
                        || preg_match('/^table_(?:layout|width)_defaults_(\d+)$/D',$key,$match)) {
                        $tables[(int)$match[1]]=true;
                    } elseif (preg_match('/^directory_deleted_record_(\d+)$/D',$key,$match)) {
                        $records[(int)$match[1]]=true;
                    } elseif (preg_match('/^grid_color_preset_\d+$/D',$key)) {
                        // A personal preset can accompany a table layout without changing its scope.
                    } elseif (preg_match('/^carrier_vat_\d+$/D',$key)
                        || preg_match('/^directory_(?:(?:layout|width)_defaults|preferences_\d+)_vyvoz-(?:terminal-expenses|counterparty-settlements)$/D',$key)) {
                        $vyvozScope=true;
                    } else {
                        return 0;
                    }
                    break;
                default:
                    return 0;
            }
        }
    }
    if ($vyvozScope) $tables[(int)wquery("SELECT id FROM table_definitions WHERE slug='vyvoz'")->fetchColumn()]=true;
    foreach (array_chunk(array_keys($records),500) as $ids) {
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        foreach (wquery("SELECT id,table_id FROM records WHERE id IN ($placeholders)",$ids) as $record) {
            $tables[(int)$record['table_id']]=true;
            unset($records[(int)$record['id']]);
        }
    }
    return !$records && count($tables)===1 ? array_key_first($tables) : 0;
}

function workspace_undo_exclude(callable $write): mixed {
    $batch=$GLOBALS['workspaceUndoBatch']??null;
    if ($batch===null) return $write();
    wquery('SET @dltk_undo_batch=NULL');
    try { return $write(); }
    finally { wquery('SET @dltk_undo_batch=?',[$batch]); }
}

function workspace_undo_finish(): void {
    $batch = $GLOBALS['workspaceUndoBatch']??null;
    if ($batch===null) return;
    unset($GLOBALS['workspaceUndoBatch']);
    wquery('SET @dltk_undo_batch=NULL');
    $changes = wquery("SELECT COUNT(*) AS count,MAX(protected_change) AS protected,
        MAX(check_dependencies AND NOT (table_name='catalog_entries' AND before_row IS NULL)) AS dependencies
        FROM workspace_undo_changes WHERE batch_id=?",[$batch])->fetch();
    if (!(int)$changes['count']) {
        wquery('DELETE FROM workspace_undo_batches WHERE id=?',[$batch]);
        return;
    }

    $actor = workspace_current_user();
    $outbox = wquery('SELECT COALESCE(MAX(id),0) FROM outbox_events')->fetchColumn();
    $audit = wquery('SELECT COALESCE(MAX(id),0) FROM change_history')->fetchColumn();
    $protected = (int)$changes['protected'];
    $scopeTableId=$protected ? 0 : workspace_undo_scope_table_id($batch);
    wquery('UPDATE workspace_undo_batches SET protected_change=?,check_dependencies=?,outbox_cursor=?,audit_cursor=?,scope_table_id=?
        WHERE id=?',[$protected,(int)$changes['dependencies'],$outbox,$audit,$scopeTableId,$batch]);
    if ($protected) {
        wquery('DELETE FROM workspace_undo_batches WHERE actor_id=? AND id<?',[$actor['id'],$batch]);
        wquery('DELETE FROM workspace_undo_changes WHERE batch_id=?',[$batch]);
    } else {
        wquery('DELETE FROM workspace_undo_batches WHERE actor_id=? AND scope_table_id=? AND undone=TRUE',[$actor['id'],$scopeTableId]);
        $offset = WORKSPACE_UNDO_LIMIT - 1;
        $oldest = wquery("SELECT id FROM workspace_undo_batches WHERE actor_id=? AND scope_table_id=?
            ORDER BY id DESC LIMIT 1 OFFSET $offset",[$actor['id'],$scopeTableId])->fetchColumn();
        if ($oldest) wquery('DELETE FROM workspace_undo_batches WHERE actor_id=? AND scope_table_id=? AND id<?',
            [$actor['id'],$scopeTableId,$oldest]);
    }
    workspace_event('undo.available',['userId'=>$actor['id'],'scopeTableId'=>$scopeTableId]);
}

function workspace_undo_active_batches(int $scopeTableId): string {
    if ($scopeTableId!==0 && !in_array($scopeTableId,workspace_international_resources()['tables'],true)) return '';
    // Keep undo for soft deletion, which also changes the record's archived flag.
    return " AND NOT EXISTS (
        SELECT 1 FROM workspace_undo_changes row_change
        JOIN table_definitions t ON t.id=JSON_VALUE(row_change.before_row,'$.table_id')
        WHERE row_change.batch_id=workspace_undo_batches.id AND row_change.table_name='records'
        AND t.slug IN ('international','international-requests')
        AND JSON_VALUE(row_change.before_row,'$.archived')<>JSON_VALUE(row_change.after_row,'$.archived')
        AND NOT EXISTS (
            SELECT 1 FROM workspace_undo_changes marker
            WHERE marker.batch_id=row_change.batch_id AND marker.table_name='workspace_meta'
            AND COALESCE(JSON_VALUE(marker.before_row,'$.key'),JSON_VALUE(marker.after_row,'$.key'))
                =CONCAT('directory_deleted_record_',JSON_VALUE(row_change.before_row,'$.id'))
        )
    )";
}

function workspace_undo_batch(int $actorId,int $scopeTableId,bool $redo): ?array {
    $order = $redo ? 'ASC' : 'DESC';
    $active=workspace_undo_active_batches($scopeTableId);
    $batch = wquery("SELECT * FROM workspace_undo_batches WHERE actor_id=? AND scope_table_id=? AND undone=?$active ORDER BY id $order LIMIT 1",
        [$actorId,$scopeTableId,(int)$redo])->fetch();
    return $batch ?: null;
}

function workspace_undo_token(array $batch): string {
    return (string)$batch['id'].($batch['transition'] ? ':'.$batch['transition'] : '');
}

function workspace_undo_status(array $actor,int $scopeTableId): array {
    $authority = workspace_undo_authority($actor);
    $undo = $redo = null;
    $history = [];
    $active=workspace_undo_active_batches($scopeTableId);
    $batches = wquery("SELECT * FROM workspace_undo_batches WHERE actor_id=? AND scope_table_id=?$active ORDER BY id DESC",[$actor['id'],$scopeTableId]);
    foreach ($batches as $batch) {
        $history[] = ['id'=>(string)$batch['id'],'undone'=>(bool)$batch['undone']];
        if ((int)$batch['undone']) $redo = $batch;
        else $undo ??= $batch;
    }
    $available = static function (?array $batch) use ($authority): ?string {
        return $batch && !(int)$batch['protected_change'] && hash_equals($batch['authority'],$authority)
            ? workspace_undo_token($batch) : null;
    };
    return ['action'=>$available($undo),'redo'=>$available($redo),'history'=>$history,'limit'=>WORKSPACE_UNDO_LIMIT];
}

function workspace_undo_where(string $table,array $row): array {
    $keys = WORKSPACE_UNDO_TABLES[$table] ?? throw new LogicException('Unknown undo table');
    $where = implode(' AND ',array_map(static fn(string $key): string=>workspace_undo_identifier($key).'=?',$keys));
    return [$where,array_map(static fn(string $key): string=>$row[$key],$keys)];
}

function workspace_undo_conflict(): never {
    throw new ApiError('undo_conflict','Данные изменились после сохранения. Действие не выполнено.',409);
}

function workspace_undo_image(?string $json): ?array {
    $row = $json===null ? null : json_decode($json,true,512,JSON_THROW_ON_ERROR);
    if ($row!==null) ksort($row);
    return $row;
}

function workspace_undo_snapshot(string $table,array $shape): ?array {
    [$where,$args] = workspace_undo_where($table,$shape);
    $columns = array_map('workspace_undo_identifier',array_keys($shape));
    $selected = implode(',',array_map(static fn(string $column): string=>"CAST($column AS CHAR CHARACTER SET utf8mb4) AS $column",$columns));
    $name = workspace_undo_identifier($table);
    $current = wquery("SELECT $selected FROM $name WHERE $where FOR UPDATE",$args)->fetch() ?: null;
    if ($current!==null) ksort($current);
    return $current;
}

function workspace_undo_requires_reload(array $change): bool {
    if ($change['table_name']==='user_view_preferences') return true;
    if ($change['table_name']!=='workspace_meta') return false;
    $row = json_decode($change['after_row']??$change['before_row'],true,512,JSON_THROW_ON_ERROR);
    return (bool)preg_match('/^(?:grid_color_preset|(?:table|directory|catalog)_(?:layout_defaults|preferences)|terminal_tariff)_/D',$row['key']);
}

/** Catalog Undo uses the global stack, but operations on private catalogs still have a private audience. */
function workspace_undo_international_catalog_change(array $change,int $internationalId): bool {
    if (!$internationalId) return false;
    foreach (array_unique(array_filter([$change['before_row'],$change['after_row']])) as $image) {
        $row=json_decode($image,true,512,JSON_THROW_ON_ERROR);
        switch ($change['table_name']) {
            case 'catalog_bindings':
                if (in_array((int)$row['table_id'],workspace_international_resources()['tables'],true)) return true;
                break;
            case 'catalogs':
            case 'catalog_entries':
                $catalog=(int)($change['table_name']==='catalogs' ? $row['id'] : $row['catalog_id']);
                if (workspace_international_catalog_owner($catalog)>0) return true;
                break;
            case 'workspace_meta':
                if (preg_match('/^(?:catalog_(?:layout|width)_defaults|catalog_preferences_\d+|directory_excel_order)_(\d+)$/D',
                    $row['key'],$match) && workspace_international_catalog_owner((int)$match[1])>0) return true;
                break;
        }
    }
    return false;
}

/** Record only affected views and the rows they need to invalidate. */
function workspace_undo_collect_view_change(array &$impact,array $change,int $actorId): void {
    $table=$change['table_name'];
    $row=json_decode($change['after_row']??$change['before_row'],true,512,JSON_THROW_ON_ERROR);
    switch ($table) {
        case 'records':
            $impact['rows'][(int)$row['table_id']][(int)$row['row_num']]=true;
            $impact['recordIds'][(int)$row['id']]=true;
            return;
        case 'cell_versions':
        case 'record_references':
        case 'fleet_trip_documents':
        case 'fleet_trip_origins':
        case 'trip_carrier_idle_plan':
        case 'unload_point_origins':
            $impact['relatedRecords'][(int)$row['record_id']]=true;
            return;
        case 'fleet_driver_profiles':
        case 'fleet_driver_documents':
            $impact['driverIds'][(int)($row['driver_id']??$row['entry_id'])]=true;
            return;
        case 'user_view_preferences':
            if ((int)$row['user_id']===$actorId) $impact['personalLayouts']['table_layout_defaults_'.$row['table_id']]=true;
            return;
        case 'catalog_entries':
            $impact['statusCandidates'][(int)$row['catalog_id']]=true;
            break;
        case 'roles':
        case 'user_roles':
        case 'users':
            $impact['permissions']=true;
            break;
        case 'workspace_meta':
            $key=$row['key'];
            $statusDirectories=['client-order-statuses',...array_column(workspace_trip_field_status_directories(),'directory')];
            foreach ($statusDirectories as $directory) {
                if ($key===str_replace('-','_',$directory) || $key===workspace_directory_row_order_key($directory)) {
                    $impact['statusDirectories'][$directory]=true;
                    return;
                }
            }
            if (preg_match('/^trip-(?:row-order|general-drafts|vacated-slot)-(\d+)(?:-|$)/D',$key,$match)) {
                $impact['structure'][(int)$match[1]]=true;
                return;
            }
            if (preg_match('/^(?:table|directory|catalog)_layout_defaults_.+/D',$key)) {
                $impact['systemLayouts'][$key]=true;
                return;
            }
            if (preg_match('/^(directory|catalog)_preferences_(\d+)_(.+)$/D',$key,$match)) {
                if ((int)$match[2]===$actorId) $impact['personalLayouts'][$match[1].'_layout_defaults_'.$match[3]]=true;
                return;
            }
            if ($key==='grid_color_preset_default') {
                $impact['systemColor']=true;
                return;
            }
            if ($key==='grid_color_preset_'.$actorId) {
                $impact['personalColor']=true;
                return;
            }
            if (preg_match('/^terminal_tariff_(?:revision|discounts|aliases)_(\d+)(?:_|$)/D',$key,$match)) {
                $impact['tariffs'][(int)$match[1]]=true;
                return;
            }
            if (preg_match('/^directory_deleted_record_(\d+)$/D',$key,$match)) {
                $impact['relatedRecords'][(int)$match[1]]=true;
                return;
            }
            if (preg_match('/^directory_excel_order_(\d+)$/D',$key,$match)) $impact['statusCandidates'][(int)$match[1]]=true;
            if (str_starts_with($key,'employee_access_paused_')) $impact['permissions']=true;
    }
    $impact['grid']=true;
}

function workspace_undo_broadcast_rows(array $numbers): array {
    if (!$numbers) return [];
    if (count($numbers)<=WORKSPACE_UNDO_BROADCAST_ROW_LIMIT) return ['rowIds'=>$numbers];
    sort($numbers,SORT_NUMERIC);
    $start=$end=$numbers[0];
    $ranges=[];
    for ($index=1;$index<count($numbers);$index++) {
        $number=$numbers[$index];
        if ($number===$end+1) {
            $end=$number;
            continue;
        }
        $ranges[]=[$start,$end];
        if (count($ranges)>=WORKSPACE_UNDO_BROADCAST_RANGE_LIMIT) return [];
        $start=$end=$number;
    }
    $ranges[]=[$start,$end];
    return ['rowIdRanges'=>$ranges];
}

function workspace_undo_view_change(array $impact,?string $scope): array {
    $unmapped=array_keys(array_diff_key($impact['relatedRecords']??[],$impact['recordIds']??[]));
    foreach (array_chunk($unmapped,500) as $ids) {
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        foreach (wquery("SELECT table_id,row_num FROM records WHERE id IN ($placeholders)",$ids) as $row) {
            $impact['rows'][(int)$row['table_id']][(int)$row['row_num']]=true;
        }
    }
    $structure=$impact['structure']??[];
    $rows=$impact['rows']??[];
    $tableIds=array_keys($structure+$rows);
    $tables=$refreshRows=[];
    if ($tableIds) {
        $placeholders=implode(',',array_fill(0,count($tableIds),'?'));
        foreach (wquery("SELECT id,slug FROM table_definitions WHERE id IN ($placeholders)",$tableIds) as $table) {
            $id=(int)$table['id'];
            $numbers=array_keys($rows[$id]??[]);
            $change=['slug'=>$table['slug'],'rowsChanged'=>!empty($numbers)];
            if ($table['slug']==='vyvoz' && empty($impact['grid']) && $numbers && !wquery('SELECT 1 FROM access_rules LIMIT 1')->fetchColumn()) {
                $change+=workspace_undo_broadcast_rows($numbers);
            }
            $tables[]=$change;
            if ($scope===$table['slug'] && workspace_can('table',(string)$id,'view',$id)) {
                $refreshRows=$numbers;
            }
        }
    }
    $statusTables=[];
    foreach (array_chunk(array_keys($impact['statusCandidates']??[]),500) as $catalogIds) {
        $placeholders=implode(',',array_fill(0,count($catalogIds),'?'));
        foreach (wquery("SELECT DISTINCT t.slug FROM catalog_bindings b
            JOIN table_definitions t ON t.id=b.table_id JOIN catalogs c ON c.id=b.catalog_id
            WHERE b.field_key='A' AND c.kind='status' AND c.id IN ($placeholders)",$catalogIds) as $table) {
            $statusTables[$table['slug']]=true;
        }
    }
    return [[
        'grid'=>$impact['grid']??false,
        'permissions'=>$impact['permissions']??false,
        'tables'=>$tables,
        'statusTables'=>array_keys($statusTables),
        'statusDirectories'=>array_keys($impact['statusDirectories']??[]),
        'systemLayouts'=>array_keys($impact['systemLayouts']??[]),
        'personalLayouts'=>array_keys($impact['personalLayouts']??[]),
        'systemColor'=>$impact['systemColor']??false,
        'personalColor'=>$impact['personalColor']??false,
        'tariffs'=>array_keys($impact['tariffs']??[]),
        'driverIds'=>array_keys($impact['driverIds']??[]),
    ],$refreshRows];
}

function workspace_undo_link_targets(string $table,?array $before,?array $after,array &$targets): void {
    if ($table==='workspace_meta' && str_starts_with($key=($before??$after)['key']??'','edo_party_')) {
        $previousParty=json_decode($before['value']??'null',true,512,JSON_THROW_ON_ERROR)??[];
        $currentParty=json_decode($after['value']??'null',true,512,JSON_THROW_ON_ERROR)??[];
        $previous=$previousParty['operatorCode']??'';
        $current=$currentParty['operatorCode']??'';
        foreach (array_intersect_key(workspace_edo_party_links(),WORKSPACE_TRIP_ORDERED_EDO_PARTIES) as $field=>[$role]) {
            if (($previousParty[$role]??null)!==($currentParty[$role]??null)) {
                $targets['orderedPartyRoles'][$field][(int)substr($key,strlen('edo_party_'))]=$previousParty[$role]??'Нет';
            }
        }
        if ($previous!==$current) $targets['edoOperators'][$key]=$previous;
    }
    if ($table==='records' && isset($before['values_json'],$after['values_json']) && $before['values_json']!==$after['values_json']) {
        $previousValues = json_decode($before['values_json'],true,512,JSON_THROW_ON_ERROR);
        $currentValues = json_decode($after['values_json'],true,512,JSON_THROW_ON_ERROR);
        foreach (array_keys(WORKSPACE_TRIP_ORDERED_EDO_PARTIES) as $field) {
            $previousParties=workspace_trip_ordered_party_ids($field,$previousValues);
            $currentParties=workspace_trip_ordered_party_ids($field,$currentValues);
            foreach (array_diff($currentParties,$previousParties) as $id) unset($targets['orderedParties'][$field][$before['id'].':'.$id]);
            foreach (array_diff($previousParties,$currentParties) as $id) $targets['orderedParties'][$field][$before['id'].':'.$id]=$id;
        }
        $previousPoints=array_column($previousValues['tripUnloadPoints']??[],'pointId');
        $currentPoints=array_column($currentValues['tripUnloadPoints']??[],'pointId');
        foreach (array_diff($currentPoints,$previousPoints) as $id) unset($targets['entries']['unload:'.$before['id'].':'.$id]);
        foreach (array_diff($previousPoints,$currentPoints) as $id) $targets['entries']['unload:'.$before['id'].':'.$id]=$id;
        $directories = ['B'=>'client-order-statuses']+array_map(
            static fn(array $details): string=>$details['directory'],workspace_trip_field_status_directories());
        foreach ($directories as $column=>$directory) {
            $key = $column==='B' ? 'clientOrderStatus' : 'fieldColorStatuses';
            $previous = $column==='B' ? ($previousValues[$key]??'') : ($previousValues[$key][$column]??'');
            $current = $column==='B' ? ($currentValues[$key]??'') : ($currentValues[$key][$column]??'');
            if ($previous!==$current) $targets['statuses'][$before['id'].':'.$column] = [$directory,$previous];
        }
    }
    [$column,$type] = match ($table) {
        'record_references','fleet_trip_origins','unload_point_origins'=>['entry_id','entries'],
        'cell_versions'=>['status_id','entries'],
        'fleet_vehicle_profiles'=>['driver_id','entries'],
        'unload_points'=>['client_id','entries'],
        'client_manager_links'=>['manager_id','entries'],
        'client_account_manager_links'=>['account_id','users'],
        default=>[null,null],
    };
    if ($column===null) return;
    $previous = $before[$column]??null;
    if ($previous===($after[$column]??null)) return;
    [,$keys] = workspace_undo_where($table,$before??$after);
    $target = wjson([$table,$keys]);
    if ($previous===null) unset($targets[$type][$target]);
    else $targets[$type][$target] = (int)$previous;
    if ($table==='record_references' && isset(WORKSPACE_TRIP_ORDERED_EDO_PARTIES[$field=($before??$after)['field_key']])) {
        if ($previous===null) unset($targets['orderedParties'][$field][$target]);
        else $targets['orderedParties'][$field][$target]=(int)$previous;
    }
}

function workspace_undo_validate_links(array $targets): void {
    foreach ($targets['orderedPartyRoles']??[] as $field=>$entries) {
        foreach ($entries as $id=>$role) {
            if ($role!=='Да' && workspace_trip_ordered_party_usage($id,$field)) workspace_undo_conflict();
        }
    }
    foreach ($targets['orderedParties']??[] as $field=>$entries) {
        $role=workspace_edo_party_links()[$field][0];
        foreach (array_chunk(array_unique(array_values($entries)),100) as $ids) {
            $placeholders=implode(',',array_fill(0,count($ids),'?'));
            $available=(int)wquery("SELECT COUNT(*) FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
                LEFT JOIN workspace_meta m ON m.`key`=CONCAT('edo_party_',e.id)
                WHERE e.active AND (c.kind<>'edo-counterparties' OR JSON_UNQUOTE(JSON_EXTRACT(m.value,?))='Да')
                    AND e.id IN ($placeholders)",['$.'.$role,...$ids])->fetchColumn();
            if ($available!==count($ids)) workspace_undo_conflict();
        }
    }
    if (!empty($targets['edoOperators'])) {
        $available=workspace_edo_operator_names();
        foreach ($targets['edoOperators'] as $code) {
            if ($code!=='' && !isset($available[$code])) workspace_undo_conflict();
        }
    }
    foreach (array_chunk(array_unique(array_values($targets['entries']??[])),100) as $ids) {
        $placeholders = implode(',',array_fill(0,count($ids),'?'));
        $available = (int)wquery("SELECT COUNT(*) FROM catalog_entries e WHERE e.active AND e.id IN ($placeholders)
            AND NOT EXISTS (SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))",$ids)->fetchColumn();
        if ($available!==count($ids)) workspace_undo_conflict();
    }
    foreach (array_unique($targets['users']??[]) as $id) {
        $employee = workspace_employee_records($id)[0]??null;
        if (!$employee || !workspace_client_account_manager_eligible($employee)) workspace_undo_conflict();
    }
    foreach ($targets['statuses']??[] as [$directory,$code]) {
        if ($code!=='' && !(workspace_client_order_statuses(false,$directory)[$code]['active']??false)) {
            workspace_undo_conflict();
        }
    }
}

function workspace_undo_trip_move_context(array $batch): ?array {
    $origin=wquery("SELECT h.id,h.table_id,h.row_num,h.request_id,h.before_value,h.after_value
        FROM change_history h JOIN table_definitions t ON t.id=h.table_id
        WHERE h.id=? AND h.actor_id=? AND t.slug='vyvoz' AND h.category='row' AND h.action='reorder'
        AND h.record_id IS NOT NULL AND h.request_id IS NOT NULL",[$batch['audit_cursor'],$batch['actor_id']])->fetch();
    if (!$origin) return null;
    require_once __DIR__.'/WorkspaceTripDates.php';
    $from=json_decode($origin['before_value'],true,512,JSON_THROW_ON_ERROR)['date']??null;
    $to=json_decode($origin['after_value'],true,512,JSON_THROW_ON_ERROR)['date']??null;
    if ($from===$to || !workspace_trip_move_date_valid($from) || !workspace_trip_move_date_valid($to)) return null;
    $event=wquery("SELECT payload FROM outbox_events WHERE id=? AND event_type='trip.row.reordered'",[$batch['outbox_cursor']])->fetchColumn();
    if ($event===false) return null;
    $payload=json_decode($event,true,512,JSON_THROW_ON_ERROR);
    $row=(int)$origin['row_num'];
    $target=$payload['target']??null;
    if (($payload['requestId']??null)!==$origin['request_id'] || ($payload['row']??null)!==$row || !is_int($target) || $target<2) return null;
    // A later same-day move changes the order tape without changing the saved record revision.
    if (wquery("SELECT 1 FROM change_history WHERE table_id=? AND row_num IN (?,?) AND id>?
        AND category='row' AND action='reorder' AND record_id IS NOT NULL LIMIT 1",
        [$origin['table_id'],$row,$target,$origin['id']])->fetchColumn()) return null;
    $saved=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',
        [$batch['actor_id'],$origin['request_id']])->fetchColumn();
    if ($saved===false) return null;
    $groups=json_decode($saved,true,512,JSON_THROW_ON_ERROR)['groups']??[];
    $sourceGroup=$groups['before'][$from]??[];
    $targetGroup=$groups['before'][$to]??[];
    $finalGroup=$groups['after'][$to]??[];
    $destination=array_search($row,$finalGroup,true);
    $anchor=array_search($target,$finalGroup,true);
    if (!in_array($row,$sourceGroup,true) || !in_array($target,$targetGroup,true) ||
        $destination===false || $anchor===false || abs($destination-$anchor)!==1) return null;
    return ['auditId'=>$origin['id'],'tableId'=>(int)$origin['table_id'],'row'=>$row,'target'=>$target,
        'from'=>$from,'to'=>$to,'sourceGroup'=>$sourceGroup,'targetGroup'=>$targetGroup,'direction'=>$destination-$anchor];
}

/** Complex slot data is replayed only by the original exact-snapshot path. */
function workspace_undo_compact_trip_rank(?array $image): ?array {
    if ($image===null) return [];
    $rank=json_decode($image['value'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($rank) || !array_is_list($rank) || count($rank)!==count(array_unique($rank,SORT_REGULAR))) return null;
    foreach ($rank as $row) if (!is_int($row) || $row<2) return null;
    return $rank;
}

/** Earlier moves can supply the original position of peers whose rows have since returned to this day. */
function workspace_undo_trip_origin_sides(array $move,array $unknown): array {
    $sides=[];
    foreach (array_chunk($unknown,200) as $ids) {
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $history=wquery("SELECT h.row_num,d.result FROM change_history h
            JOIN request_deduplication d ON d.user_id=h.actor_id AND d.request_id=h.request_id
            WHERE h.table_id=? AND h.id<? AND h.category='row' AND h.action='reorder'
            AND h.before_value->>'$.date'=? AND h.row_num IN ($placeholders) ORDER BY h.id DESC LIMIT 512",
            [$move['tableId'],$move['auditId'],$move['from'],...$ids]);
        foreach ($history as $item) {
            $peer=(int)$item['row_num'];
            if (isset($sides[$peer])) continue;
            $before=json_decode($item['result'],true,512,JSON_THROW_ON_ERROR)['groups']['before'][$move['from']]??[];
            $peerPosition=array_search($peer,$before,true);
            $rowPosition=array_search($move['row'],$before,true);
            if ($peerPosition!==false && $rowPosition!==false) $sides[$peer]=$peerPosition<=>$rowPosition;
        }
    }
    return $sides;
}

function workspace_undo_trip_origin_position(array $current,array $basis,int $row,array $sides): ?int {
    $original=array_search($row,$basis,true);
    if ($original===false) return null;
    foreach ($basis as $index=>$peer) if ($peer!==$row) $sides[$peer]=$index<=>$original;
    $left=-1;
    $right=count($current);
    foreach ($current as $index=>$peer) {
        $side=$sides[$peer]??0;
        if ($side<0) $left=max($left,$index);
        elseif ($side>0) $right=min($right,$index);
    }
    if ($left>=$right || ($current && $left<0 && $right===count($current))) return null;
    return $right<count($current) ? $right : $left+1;
}

function workspace_undo_trip_target_position(array $current,array $basis,int $target,int $row,int $direction,bool $insert): ?int {
    $anchor=array_search($target,$current,true);
    if ($anchor===false) return null;
    if (!$insert) return ($current[$anchor+$direction]??null)===$row ? $anchor+$direction : null;
    $original=array_search($target,$basis,true);
    if ($original===false) return null;
    $remaining=array_fill_keys($current,true);
    $peer=null;
    for ($index=$original+$direction;isset($basis[$index]);$index+=$direction) {
        if (isset($remaining[$basis[$index]])) {
            $peer=$basis[$index];
            break;
        }
    }
    return ($current[$anchor+$direction]??null)===$peer ? $anchor+(int)($direction>0) : null;
}

function workspace_undo_trip_merge_rank(array $move,bool $redo,array $shape,?array $before,?array $expected,?array $current): ?array {
    $key=$shape['key'];
    $prefix=workspace_trip_row_order_prefix($move['tableId']);
    $isDestination=$key===$prefix.$move['to'];
    if (!$isDestination && $key!==$prefix.$move['from']) return null;
    $rank=workspace_undo_compact_trip_rank($current);
    $prior=workspace_undo_compact_trip_rank($before);
    $saved=workspace_undo_compact_trip_rank($expected);
    if ($rank===null || $prior===null || $saved===null) return null;
    $row=$move['row'];
    $present=array_search($row,$rank,true);
    $insert=$redo===$isDestination;
    if ($insert!==($present===false)) return null;
    if ($isDestination) {
        $target=$move['target'];
        $targetRecord=wquery("SELECT JSON_EXTRACT(values_json,'$.F') AS trip_date,
            JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.tripClipboardDay')) AS placement
            FROM records WHERE table_id=? AND row_num=? AND archived=FALSE",[$move['tableId'],$target])->fetch();
        if (!$targetRecord || workspace_trip_record_group($targetRecord)!==$move['to']) return null;
        $basis=in_array($target,$saved,true) ? $saved : $move['targetGroup'];
        $position=workspace_undo_trip_target_position($rank,$basis,$target,$row,$move['direction'],$insert);
    } elseif ($insert) {
        $basis=in_array($row,$prior,true) ? $prior : $move['sourceGroup'];
        $unknown=array_values(array_diff($rank,$basis));
        $position=workspace_undo_trip_origin_position($rank,$basis,$row,workspace_undo_trip_origin_sides($move,$unknown));
    } else {
        $position=$present;
    }
    if ($position===null) return null;
    array_splice($rank,$position,$insert ? 0 : 1,$insert ? [$row] : []);
    return ['key'=>$key,'value'=>wjson($rank)];
}

function workspace_undo_reverse(array $change,array &$versions,array &$touchedRecords,array &$linkTargets,
    array &$restored,bool $later,?array &$previous,array $batch,bool $redo,?array &$moveContext): void {
    $table = $change['table_name'];
    $name = workspace_undo_identifier($table);
    $before = workspace_undo_image($change['before_row']);
    $after = workspace_undo_image($change['after_row']);
    $shape = $after??$before;
    [$where,$args] = workspace_undo_where($table,$shape);
    $current = workspace_undo_snapshot($table,$shape);
    $expected = $change['expected_row']===null ? $after : workspace_undo_image($change['expected_row']);
    if ($current !== $expected) {
        if ($table!=='workspace_meta' || !str_starts_with($shape['key'],'trip-row-order-')) workspace_undo_conflict();
        $moveContext ??= workspace_undo_trip_move_context($batch)??[];
        $before=$moveContext ? workspace_undo_trip_merge_rank($moveContext,$redo,$shape,$before,$expected,$current) : null;
        if ($before===null) workspace_undo_conflict();
    }
    if ($table==='catalog_entries' && $current!==null) workspace_trip_require_delivered_status_entry($current,$before);
    if ($table==='records' && $before!==null && !(int)$before['archived']) {
        $previousValues=workspace_undo_image($current['values_json']??null);
        $nextValues=workspace_undo_image($before['values_json']);
        $nextExpense=workspace_trip_amount_minor($nextValues['Y']??null);
        $amountChanged=$nextExpense!==workspace_trip_amount_minor($previousValues['Y']??null);
        $rateChanged=($nextValues['tripExpenseVatRate']??null)!==($previousValues['tripExpenseVatRate']??null);
        $formulaChanged=($nextValues['tripFormulas']['Y']??null)!==($previousValues['tripFormulas']['Y']??null);
        if ($nextExpense!==null && ($amountChanged || $rateChanged || $formulaChanged)
            && wquery('SELECT slug FROM table_definitions WHERE id=?',[$before['table_id']])->fetchColumn()==='vyvoz') {
            workspace_trip_expense_require_income($nextValues);
            if (($amountChanged || $rateChanged) && !empty($nextValues['tripExpenseMarginOverride'])) {
                if (!workspace_trip_can_override_minimum_margin()) {
                    throw new ApiError('margin_rule_override_forbidden','Восстановить расход с маржой ниже минимума может старший логист.',403);
                }
                $actor=workspace_current_user();
                $clientName=workspace_string($nextValues['B']??'');
                $referenceRecordId=$clientName===workspace_string($previousValues['B']??'') ? (int)$before['id'] : null;
                $clientLink=vitrine_catalog_links(['id'=>(int)$before['table_id'],'slug'=>'vyvoz'])['B']??null;
                $clientId=$clientLink ? workspace_margin_rule_trip_client_id((int)$clientLink['id'],$clientName,$referenceRecordId) : 0;
                $rule=workspace_margin_trip_group_date($nextValues)===null ? null
                    : workspace_margin_rule_expense_limit((int)$before['table_id'],$nextValues,$clientId);
                workspace_trip_expense_max_enqueue((int)$before['row_num'],$actor['name'],$nextValues,$rule['minimum']??null);
            }
        }
    }
    $key = wjson([$table,$args]);
    $restored[$table][$key] = $before;
    if ($previous!==null && in_array($table,['records','cell_versions'],true)
        && !array_key_exists($key,$previous[$table]??[])) {
        $previous[$table][$key] = $current;
    }
    if ($later) workspace_undo_link_targets($table,$before,$current,$linkTargets);
    foreach (['revision','version','auth_version'] as $field) {
        if (!isset($before[$field]) && !isset($current[$field])) continue;
        if ($field==='auth_version' && (!isset($before[$field],$current[$field]) || $before[$field]===$current[$field])) continue;
        $versionKey = $key.':'.$field;
        $highest = max((int)($before[$field]??0),(int)($current[$field]??0),$versions[$versionKey][4]??0);
        $versions[$versionKey] = [$name,$where,$args,$field,$highest,$table==='cell_versions' && $before===null];
    }
    if ($table==='records') $touchedRecords[(int)($after??$before)['id']] = true;
    if ($before === null) {
        // Record and user IDs can already be referenced by the append-only audit.
        if ($table==='records') {
            wquery("UPDATE $name SET archived=TRUE WHERE $where",$args);
            workspace_mark_row_deleted('directory_deleted_record_',(int)$after['id']);
        } elseif ($table==='users') {
            $retiredLogin = 'undo-'.$after['id'].'-'.bin2hex(random_bytes(6)).'@deleted.invalid';
            wquery("UPDATE $name SET login=?,active=FALSE,auth_version=auth_version+1 WHERE $where",[$retiredLogin,...$args]);
            workspace_mark_row_deleted('directory_deleted_user_',(int)$after['id']);
        } else {
            if ($later && $table==='catalog_entries') {
                $kind = (string)wquery('SELECT kind FROM catalogs WHERE id=?',[$after['catalog_id']])->fetchColumn();
                try {
                    workspace_assert_catalog_entry_unused($kind,(int)$after['catalog_id'],$after);
                } catch (ApiError $error) {
                    if ($error->httpStatus===409) workspace_undo_conflict();
                    throw $error;
                }
            }
            wquery("DELETE FROM $name WHERE $where",$args);
        }
        return;
    }
    $fields = array_map('workspace_undo_identifier',array_keys($before));
    if ($current===null) {
        wquery("INSERT INTO $name (".implode(',',$fields).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($before));
        return;
    }
    $assignments = implode(',',array_map(static fn(string $column): string=>$column.'=?',$fields));
    wquery("UPDATE $name SET $assignments WHERE $where",[...array_values($before),...$args]);
}

// A replay creates fresh revisions. Only update the nearest matching saved
// expectation for the same row, and only if it matches the exact old image.
function workspace_undo_rebase(array $batch,bool $redo,array $restored,array $actual): void {
    foreach ($restored as $table=>$rows) {
        $order = $redo ? 'ASC' : 'DESC';
        $changes = wquery("SELECT c.id,c.before_row,c.after_row,c.expected_row
            FROM workspace_undo_batches b JOIN workspace_undo_changes c ON c.batch_id=b.id
            WHERE b.actor_id=? AND b.undone=? AND b.id ".($redo ? '>' : '<')."? AND c.table_name=?
            ORDER BY b.id $order,c.id DESC",[$batch['actor_id'],(int)$redo,$batch['id'],$table]);
        foreach ($changes as $change) {
            $after = workspace_undo_image($change['after_row']);
            [,$args] = workspace_undo_where($table,$after??workspace_undo_image($change['before_row']));
            $key = wjson([$table,$args]);
            if (!array_key_exists($key,$rows) || !array_key_exists($key,$actual)) continue;
            $expected = $change['expected_row']===null ? $after : workspace_undo_image($change['expected_row']);
            if ($expected===$rows[$key] && $expected!==$actual[$key]) {
                wquery('UPDATE workspace_undo_changes SET expected_row=? WHERE id=?',[wjson($actual[$key]),$change['id']]);
            }
            unset($rows[$key]);
            if (!$rows) break;
        }
    }
}

function workspace_undo_replace_tape(array $batch,string $capture,array $versions,array $records): array {
    $normalized = [];
    foreach ($versions as [$table,$where,$args,$field,$revision,$created]) {
        $name = trim($table,'`');
        $normalized[wjson([$name,$args])] = true;
        if ($created) {
            wquery("INSERT INTO cell_versions(record_id,field_key,value,revision,active,status_id)
                SELECT id,?,'',?,FALSE,NULL FROM records WHERE id=? AND archived=FALSE
                ON DUPLICATE KEY UPDATE revision=GREATEST(cell_versions.revision,?)",
                [$args[1],$revision+1,$args[0],$revision+1]);
            continue;
        }
        $column = workspace_undo_identifier($field);
        wquery("UPDATE $table SET $column=? WHERE $where",[$revision+1,...$args]);
    }
    foreach (array_keys($records) as $record) {
        wquery('UPDATE records SET updated_at=UTC_TIMESTAMP(6) WHERE id=?',[$record]);
        $normalized[wjson(['records',[(string)$record]])] = true;
    }
    $actual = [];
    $changes = wquery('SELECT id,table_name,before_row,after_row FROM workspace_undo_changes WHERE batch_id=? ORDER BY id DESC',[$capture]);
    foreach ($changes as $change) {
        $table = $change['table_name'];
        $after = workspace_undo_image($change['after_row']);
        $shape = $after??workspace_undo_image($change['before_row']);
        [,$args] = workspace_undo_where($table,$shape);
        $key = wjson([$table,$args]);
        if (array_key_exists($key,$actual)) continue;
        $actual[$key] = isset($normalized[$key]) ? workspace_undo_snapshot($table,$shape) : $after;
        if ($actual[$key]!==$after) {
            wquery('UPDATE workspace_undo_changes SET after_row=? WHERE id=?',
                [$actual[$key]===null ? null : wjson($actual[$key]),$change['id']]);
        }
    }
    wquery('DELETE FROM workspace_undo_changes WHERE batch_id=?',[$batch['id']]);
    wquery('UPDATE workspace_undo_changes SET batch_id=? WHERE batch_id=?',[$batch['id'],$capture]);
    wquery('DELETE FROM workspace_undo_batches WHERE id=?',[$capture]);
    return $actual;
}

function workspace_undo_has_later_writes(array $batch): bool {
    $actor=(string)$batch['actor_id'];
    $scope=(string)$batch['scope_table_id'];
    return (bool)(wquery("SELECT 1 FROM outbox_events WHERE id>? AND (
        (event_type<>'undo.available' AND
            COALESCE(payload->>'$._undoActor',IF(event_type='workspace.undo',payload->>'$.actorId',NULL),'')<>?)
        OR (event_type IN ('undo.available','workspace.undo')
            AND COALESCE(payload->>'$.actorId',payload->>'$.userId')=?
            AND payload->>'$.scopeTableId'<>?)) LIMIT 1",
        [$batch['outbox_cursor'],$actor,$actor,$scope])->fetchColumn()
        || wquery('SELECT 1 FROM change_history WHERE id>? AND NOT (actor_id <=> ?) LIMIT 1',
            [$batch['audit_cursor'],$actor])->fetchColumn()
        // Old events have no scope. Batches assigned during migration can still reveal a dependency.
        || wquery('SELECT 1 FROM workspace_undo_batches WHERE actor_id=? AND id>? AND scope_table_id<>? LIMIT 1',
            [$actor,$batch['id'],$scope])->fetchColumn());
}

function workspace_undo_markup_rows(int|string $batchId): array {
    return array_map('intval',wquery("SELECT DISTINCT after_row->>'$.row_num' AS row_num
        FROM workspace_undo_changes
        WHERE batch_id=? AND table_name='records' AND before_row->>'$.archived'='0' AND after_row->>'$.archived'='0'
        AND after_row->>'$.table_id'=(SELECT id FROM table_definitions WHERE slug='vyvoz')
        AND (NOT (JSON_EXTRACT(before_row->>'$.values_json','$.tripServiceCommissionOverrides') <=>
            JSON_EXTRACT(after_row->>'$.values_json','$.tripServiceCommissionOverrides'))
        OR NOT (JSON_EXTRACT(before_row->>'$.values_json','$.tripServiceClientPriceOverrides') <=>
            JSON_EXTRACT(after_row->>'$.values_json','$.tripServiceClientPriceOverrides')))",[$batchId])->fetchAll(PDO::FETCH_COLUMN));
}

function workspace_undo_markup_totals(array $rows): array {
    if (!$rows) return [];
    require_once __DIR__.'/Vitrine.php';
    $table = workspace_table('vyvoz');
    $totals = [];
    // Use the display projection so a row returning through a filter can flash without a previous cell on screen.
    foreach (array_chunk($rows,100) as $chunk) {
        foreach (vitrine_data($chunk,false,['BL'=>true,'DC'=>true,'DD'=>true,'DE'=>true],$table)['rows'] as $row) {
            $totals[$row['rowIndex']] = $row['values'];
        }
    }
    return $totals;
}

function workspace_undo_trip_flash_slots(int $tableId,array $removed,array $actual,array $origin): array {
    if (!$removed || !workspace_can('field','F','view',$tableId)) return [];
    require_once __DIR__.'/WorkspaceTripDates.php';
    $positions = [];
    foreach ($removed as $id=>$row) {
        $key = wjson(['workspace_meta',["trip-vacated-slot-$tableId-$id"]]);
        $vacated = json_decode($actual[$key]['value']??'null',true);
        if (isset($vacated['day'],$vacated['slot'])) $positions[$row] = $vacated;
    }
    if (count($positions)<count($removed) && ($origin['request_id']??null)!==null) {
        // A new trip claimed a specific draft before it existed as a saved row.
        $audits = wquery("SELECT after_value FROM change_history WHERE id<=? AND table_id=? AND actor_id=?
            AND request_id=? AND category='row' AND action='reorder' AND record_id IS NULL",
            [$origin['id'],$tableId,$origin['actor_id'],$origin['request_id']]);
        $removedNumbers = array_fill_keys($removed,true);
        foreach ($audits as $audit) {
            $claim = json_decode($audit['after_value'],true);
            if (!is_string($claim['day']??null) || !is_array($claim['slots']??null)) continue;
            foreach ($claim['slots'] as $slot=>$row) {
                if (is_int($row) && isset($removedNumbers[$row])) $positions[$row]??=['day'=>$claim['day'],'slot'=>$slot];
            }
        }
    }
    $slots = [];
    foreach ($positions as $row=>['day'=>$day,'slot'=>$slot]) {
        if (!workspace_trip_move_date_valid($day) || !is_int($slot) || $slot<1 || $slot>9999999) continue;
        $draft = -(int)(str_replace('-','',$day).str_pad((string)$slot,$slot<=10 ? 2 : 4,'0',STR_PAD_LEFT));
        if (workspace_trip_day_draft_date($draft)===$day) $slots[] = ['row'=>$row,'draft'=>$draft];
    }
    return $slots;
}

function workspace_undo_flash_targets(string $scope,array $previous,array $actual,array $markupBefore,array $batch): array {
    $targets = ['restoredCells'=>[],'restoredSlots'=>[]];
    $tableId = (int)wquery('SELECT id FROM table_definitions WHERE slug=?',[$scope])->fetchColumn();
    if ($tableId<1 || !workspace_can('table',(string)$tableId,'view',$tableId)) return $targets;
    $origin = $scope==='vyvoz' ? (wquery('SELECT id,actor_id,record_id,request_id,category,action FROM change_history
        WHERE id=? AND actor_id=? AND table_id=?',[$batch['audit_cursor'],$batch['actor_id'],$tableId])->fetch() ?: []) : [];
    $moved=[];
    if (($origin['category']??null)==='row' && $origin['action']==='reorder' && $origin['record_id']!==null) {
        $moved[(int)$origin['record_id']]=true;
        if ($origin['request_id']!==null) {
            $ids=wquery("SELECT record_id FROM change_history WHERE id<? AND table_id=? AND actor_id=? AND request_id=?
                AND category='row' AND action='reorder' AND record_id IS NOT NULL",
                [$origin['id'],$tableId,$origin['actor_id'],$origin['request_id']])->fetchAll(PDO::FETCH_COLUMN);
            $moved+=array_fill_keys($ids,true);
        }
    }
    $markupAfter = workspace_undo_markup_totals(array_keys($markupBefore));
    $changed = $restoredRows = $removedRows = $manualGrey = [];
    foreach ($previous['records']??[] as $key=>$before) {
        $after = $actual[$key]??null;
        if ($after===null || (int)$after['table_id']!==$tableId) continue;
        $id = (int)$after['id'];
        $old = json_decode($before['values_json']??'{}',true,512,JSON_THROW_ON_ERROR);
        $new = json_decode($after['values_json'],true,512,JSON_THROW_ON_ERROR);
        if (($old['tripManualGrey']??false)!==($new['tripManualGrey']??false)) $manualGrey[$id]=true;
        foreach (array_unique([...array_keys($old),...array_keys($new)]) as $column) {
            if (preg_match('/^(?:[A-Z]{1,3}|U2)$/D',(string)$column) &&
                ($old[$column]??'')!==($new[$column]??'')) $changed[$id][$column] = true;
        }
        if ($scope==='vyvoz') foreach (WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS as $column=>$field) {
            [$income,$cost]=$field['input'];
            if (!isset($changed[$id][$income]) && !isset($changed[$id][$cost])) continue;
            if (workspace_can('field',$income,'view',$tableId) && workspace_can('field',$cost,'view',$tableId) &&
                workspace_trip_invoice_margin($old,$field['input'])!==workspace_trip_invoice_margin($new,$field['input'])) {
                $changed[$id][$column]=true;
            }
        }
        foreach (workspace_trip_field_status_directories() as $column=>$definition) {
            if (($old['fieldColorStatuses'][$column]??'')!==($new['fieldColorStatuses'][$column]??'')
                && workspace_can('system',$definition['directory'],'view',$tableId)) $changed[$id][$column] = true;
        }
        if (($old['clientOrderStatus']??'')!==($new['clientOrderStatus']??'')
            && workspace_can('system','client-order-statuses','view',$tableId)) $changed[$id]['B'] = true;
        $number = (int)$after['row_num'];
        foreach ($markupAfter[$number]??[] as $column=>$value) {
            if (($markupBefore[$number][$column]??'')!==$value) $changed[$id][$column] = true;
        }
        if ($before===null || (bool)$before['archived']!==(bool)$after['archived']) $restoredRows[$id] = true;
        if ($before!==null && !(bool)$before['archived'] && (bool)$after['archived']) $removedRows[$id] = $number;
    }
    foreach ($previous['cell_versions']??[] as $key=>$before) {
        $after = $actual[$key]??null;
        if (($before['value']??'')===($after['value']??'') &&
            ($before['status_id']??null)===($after['status_id']??null) &&
            (bool)($before['active']??false)===(bool)($after['active']??false)) continue;
        $cell = $after??$before;
        $changed[(int)$cell['record_id']][$cell['field_key']] = true;
    }
    if ($scope==='vyvoz') {
        $targets['restoredSlots'] = workspace_undo_trip_flash_slots($tableId,$removedRows,$actual,$origin);
        if (($origin['category']??null)==='row' && in_array($origin['action'],['delete','reorder'],true) &&
            ($origin['request_id']??null)!==null) {
            $virtual=wquery("SELECT before_value,after_value FROM change_history WHERE id<=? AND table_id=? AND actor_id=?
                AND request_id=? AND record_id IS NULL AND category='row' AND action IN ('delete','reorder')",
                [$origin['id'],$tableId,$origin['actor_id'],$origin['request_id']]);
            foreach ($virtual as $audit) {
                $before=json_decode($audit['before_value']??'null',true);
                $after=json_decode($audit['after_value']??'null',true);
                $draft=$before['draft']??$after['draft']??null;
                if (is_int($draft) && $draft<0) $targets['restoredSlots'][]=['row'=>$draft,'draft'=>$draft];
            }
        }
    }
    $visible = [];
    $ids = array_keys($changed+$restoredRows+$manualGrey+$moved);
    if (!$ids) return $targets;
    $definition = array_column(workspace_table($scope)['columns'],null,'letter');
    $listed = workspace_archive_row_visible();
    foreach (array_chunk($ids,100) as $chunk) {
        $placeholders = implode(',',array_fill(0,count($chunk),'?'));
        $rows = wquery("SELECT r.id,r.row_num FROM records r WHERE r.table_id=? AND r.id IN ($placeholders) AND $listed",
            [$tableId,...$chunk]);
        foreach ($rows as $record) {
            $columns = [];
            foreach (array_keys($changed[(int)$record['id']]??[]) as $column) {
                if ($visible[$column]??=(isset($definition[$column])
                    && workspace_vitrine_field_visible($definition[$column],$tableId)
                    && ($column!=='R' || workspace_fleet_trip_documents_can_view($tableId)))) $columns[] = $column;
            }
            $id = (int)$record['id'];
            $restored = isset($restoredRows[$id]);
            $fullRow = $scope==='vyvoz' && ($restored || isset($manualGrey[$id]) || isset($moved[$id]));
            if ($columns || $restored || $fullRow) {
                $targets['restoredCells'][] = ['row'=>(int)$record['row_num'],'columns'=>$columns,
                    'restored'=>$restored,'fullRow'=>$fullRow];
            }
        }
    }
    return $targets;
}

/** Fields genuinely affected by reversing the action. Active/archive transitions are row actions. */
function workspace_undo_delivered_targets(iterable $changes): array {
    $records=$images=[];
    $recordState=static function(?array $entry): ?array {
        if ($entry===null) return null;
        $values=json_decode($entry['values_json'],true,512,JSON_THROW_ON_ERROR);
        return ['archived'=>(bool)$entry['archived'],'values'=>array_intersect_key($values,WORKSPACE_TRIP_DELIVERED_FIELDS),
            'formulas'=>array_intersect_key($values['tripFormulas']??[],WORKSPACE_TRIP_DELIVERED_FIELDS),
            'fieldColors'=>array_intersect_key($values['fieldColorStatuses']??[],WORKSPACE_TRIP_DELIVERED_FIELDS),
            'orderStatus'=>$values['clientOrderStatus']??null];
    };
    foreach ($changes as $change) {
        $table=$change['table_name'];
        $before=workspace_undo_image($change['before_row']);
        $after=workspace_undo_image($change['after_row']);
        $shape=$after??$before;
        if ($table==='records') {
            $rowId=(int)$shape['id'];
            if (!isset($records[$rowId])) $records[$rowId]=['after'=>$recordState($after)];
            $records[$rowId]['before']=$recordState($before);
            continue;
        }
        $column=$shape['field_key']??null;
        if (!isset(WORKSPACE_TRIP_DELIVERED_FIELDS[$column])) continue;
        $rowId=(int)$shape['record_id'];
        $keys=$table==='cell_versions' ? ['value'=>true,'active'=>true,'status_id'=>true] : ['entry_id'=>true];
        if (!isset($images[$rowId][$column][$table])) {
            $images[$rowId][$column][$table]=['after'=>array_intersect_key($after??[],$keys)];
        }
        $images[$rowId][$column][$table]['before']=array_intersect_key($before??[],$keys);
    }
    $targets=[];
    foreach ($images as $rowId=>$columns) foreach ($columns as $column=>$tables) {
        foreach ($tables as $states) {
            if ($states['before']!=$states['after']) $targets[$rowId][$column]=true;
        }
    }
    foreach ($records as $rowId=>['before'=>$before,'after'=>$after]) {
        if ($before===null || $after===null || $before['archived']!==$after['archived']) {
            unset($targets[$rowId]);
            continue;
        }
        foreach (array_keys(WORKSPACE_TRIP_DELIVERED_FIELDS) as $column) {
            if (($before['values'][$column]??null)!==($after['values'][$column]??null) ||
                ($before['formulas'][$column]??null)!==($after['formulas'][$column]??null) ||
                ($before['fieldColors'][$column]??null)!==($after['fieldColors'][$column]??null)) $targets[$rowId][$column]=true;
        }
        if ($before['orderStatus']!==$after['orderStatus']) $targets[$rowId]['B']=true;
    }
    return $targets;
}

function workspace_undo_delivery_statuses(int $tableId,array $recordIds): array {
    if (!$recordIds) return [];
    $slots=implode(',',array_fill(0,count($recordIds),'?'));
    $result=[];
    foreach (wquery("SELECT r.id,r.row_num,r.values_json,r.baseline_json,r.metadata_zlib,
            v.record_id AS has_version,v.value,v.active,e.name AS status_name
        FROM records r LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries e ON e.id=v.status_id AND e.active=TRUE AND e.catalog_id=(
            SELECT c.id FROM catalogs c JOIN catalog_bindings b ON b.catalog_id=c.id
            WHERE b.table_id=r.table_id AND b.field_key='A' AND c.kind='status' LIMIT 1)
        WHERE r.table_id=? AND r.archived=FALSE AND r.id IN ($slots)",[$tableId,...$recordIds]) as $record) {
        $result[(int)$record['id']]=[
            'row'=>(int)$record['row_num'],
            'status'=>workspace_trip_delivered_status($record,$record['has_version']===null ? [] : $record),
        ];
    }
    return $result;
}

function workspace_undo_apply(string $expected,bool $redo,?string $scope=null,?array $deliveryRequest=null): array {
    $_SERVER['DLTK_UNDO_REQUEST'] = true;
    try {
        return workspace_transaction(static function () use ($expected,$redo,$scope,$deliveryRequest): array {
            $actor = workspace_current_user();
            $current = workspace_user($actor['id']);
            if (!$current || !$current['active'] || $current['access_paused']
                || (int)$current['auth_version']!==(int)($_SESSION['auth_version']??0)) {
                throw new ApiError('unauthenticated','Войдите в систему.',401);
            }
            $scopeTableId=$scope===null ? 0 : workspace_table($scope)['id'];
            $batch = workspace_undo_batch($actor['id'],$scopeTableId,$redo);
            if (!$batch || !hash_equals(workspace_undo_token($batch),$expected)) {
                throw new ApiError('undo_stale','История действий изменилась. Повторите попытку.',409);
            }
            if ((int)$batch['protected_change']) {
                throw new ApiError('undo_unavailable','Изменение пароля нельзя отменить из панели Витрины.',409);
            }
            if (!hash_equals($batch['authority'],workspace_undo_authority($actor))) {
                throw new ApiError('forbidden','Права изменились после сохранения. Действие недоступно.',403);
            }
            $later = workspace_undo_has_later_writes($batch);
            if ((int)$batch['check_dependencies'] && $later) {
                workspace_undo_conflict();
            }
            $deliveryChanges=wquery("SELECT table_name,before_row,after_row FROM workspace_undo_changes
                WHERE batch_id=? AND table_name IN ('records','cell_versions','record_references') ORDER BY id DESC",[$batch['id']]);
            $deliveryTargets=workspace_undo_delivered_targets($deliveryChanges);
            $deliveryBefore=[];
            if ($deliveryTargets) {
                $tripTableId=wquery("SELECT id FROM table_definitions WHERE slug='vyvoz'")->fetchColumn();
                // The batch's unchanged authority already covers the original operation, including derived cells.
                if ($tripTableId!==false) {
                    workspace_trip_require_delivered_confirmation(
                        ['id'=>(int)$tripTableId,'slug'=>'vyvoz'],$deliveryTargets,$deliveryRequest,byId:true,fieldRights:false);
                    $deliveryIds=array_keys(array_filter($deliveryTargets,static fn(array $fields): bool=>isset($fields['A'])));
                    $deliveryBefore=workspace_undo_delivery_statuses((int)$tripTableId,$deliveryIds);
                }
            }
            $markupBefore = $scope==='vyvoz' ? workspace_undo_markup_totals(workspace_undo_markup_rows($batch['id'])) : [];
            $changes = wquery('SELECT * FROM workspace_undo_changes WHERE batch_id=? ORDER BY id DESC',[$batch['id']]);
            foreach ($changes->fetchAll() as $change) {
                if ($change['table_name']!=='workspace_meta') continue;
                $row=json_decode($change['after_row']??$change['before_row'],true,512,JSON_THROW_ON_ERROR);
                // Undo and redo start a new interval. Earlier arrivals retain their own mapping.
                if (preg_match('/^terminal_requisites_(\d+)$/D',$row['key']??'',$match)) {
                    require_once __DIR__.'/WorkspaceTerminalReceived.php';
                    terminal_received_preserve_undo((int)$match[1],workspace_undo_image($change['before_row']));
                }
                if (($row['key']??null)===WORKSPACE_ROLE_MATRIX_KEY) {
                    throw new ApiError('undo_unavailable','Измените права в разделе «Права доступа».',409);
                }
            }
            $capture = workspace_undo_capture($actor['id'],$batch['authority']);
            $changes->execute();
            $versions = $records = $linkTargets = $restored = $viewImpact = [];
            $previous = $scope!==null ? [] : null;
            $reload = false;
            $moveContext=null;
            $internationalId=workspace_international_resources()['table'];
            $privateCatalog=false;
            foreach ($changes as $change) {
                $privateCatalog=$privateCatalog || workspace_undo_international_catalog_change($change,$internationalId);
                $reload = $reload || workspace_undo_requires_reload($change);
                workspace_undo_collect_view_change($viewImpact,$change,(int)$actor['id']);
                workspace_undo_reverse($change,$versions,$records,$linkTargets,$restored,$later,$previous,$batch,$redo,$moveContext);
            }
            wquery('SET @dltk_undo_batch=NULL');
            if ($later) workspace_undo_validate_links($linkTargets);
            $actual = workspace_undo_replace_tape($batch,$capture,$versions,$records);
            workspace_undo_rebase($batch,$redo,$restored,$actual);
            wquery('UPDATE workspace_undo_batches SET undone=?,transition=transition+1 WHERE id=?',[(int)!$redo,$batch['id']]);
            $audit = ['category'=>'undo','label'=>$redo ? 'Возврат отменённого действия' : 'Отмена последнего действия',
                'action'=>$redo ? 'redo' : 'undo'];
            if ($scopeTableId>0 || $privateCatalog) $audit['tableId']=$privateCatalog ? $internationalId : $scopeTableId;
            if (count($records)===1 && !$privateCatalog) {
                $id = array_key_first($records);
                $record = wquery('SELECT table_id,row_num FROM records WHERE id=?',[$id])->fetch();
                if ($record) $audit += ['tableId'=>$record['table_id'],'row'=>$record['row_num'],'recordId'=>$id];
            }
            workspace_audit($audit);
            if ($deliveryBefore) {
                foreach (workspace_undo_delivery_statuses((int)$tripTableId,array_keys($deliveryBefore)) as $id=>$state) {
                    $before=$deliveryBefore[$id]['status'];
                    $after=$state['status'];
                    if (workspace_trip_delivered_name($before)===workspace_trip_delivered_name($after)) continue;
                    workspace_audit(['tableId'=>(int)$tripTableId,'recordId'=>$id,'row'=>$state['row'],
                        'column'=>'A','label'=>'Статус','before'=>$before,'after'=>$after,'action'=>$audit['action']]);
                }
            }
            [$viewChange,$refreshRows]=workspace_undo_view_change($viewImpact,$scope);
            $event=['actorId'=>$actor['id'],'scopeTableId'=>$scopeTableId,'reload'=>$reload,'viewChange'=>$viewChange];
            if ($privateCatalog) $event['_internationalPrivate']=true;
            $eventId=workspace_event('workspace.undo',$event);
            $targets = $previous===null ? ['restoredCells'=>[],'restoredSlots'=>[]]
                : workspace_undo_flash_targets($scope,$previous,$actual,$markupBefore,$batch);
            return [$redo ? 'redone' : 'undone'=>true,'eventId'=>$eventId,
                'reload'=>$reload,'viewChange'=>$viewChange,'refreshRows'=>$refreshRows]+
                $targets+workspace_undo_status($actor,$scopeTableId);
        });
    } catch (PDOException $error) {
        if ($error->getCode()==='23000') workspace_undo_conflict();
        throw $error;
    }
}

/** Old Vitrine assets omitted the table from the status URL. Catalogs remain unscoped. */
function workspace_undo_legacy_scope(string $referer,string $appUrl,string $vitrinePath): ?string {
    $source=parse_url($referer);
    $app=parse_url($appUrl);
    if (!is_array($source) || !is_array($app) || isset($source['user']) || isset($source['pass'])
        || ($source['path']??null)!==$vitrinePath
        || !in_array($source['scheme']??null,['http','https'],true)
        || ($source['scheme']??null)!==($app['scheme']??null)
        || strtolower($source['host']??'')!==strtolower($app['host']??'')) return null;
    $standardPort=$source['scheme']==='https' ? 443 : 80;
    if (($source['port']??$standardPort)!==($app['port']??$standardPort)) return null;
    parse_str($source['query']??'',$params);
    if (isset($params['catalog']) || isset($params['quickCatalog'])) return null;
    return ($params['table']??'vyvoz')==='vyvoz' ? 'vyvoz' : null;
}

function workspace_undo_endpoint(string $method): never {
    $actor = workspace_current_user();
    $enabled = workspace_undo_enabled();
    $requestedScope=$_GET['table']??null;
    if ($requestedScope!==null && (!is_string($requestedScope) || !preg_match('/^[a-z0-9-]{1,80}$/D',$requestedScope))) {
        throw new ApiError('invalid_undo','Выберите таблицу для истории действий.');
    }
    $legacyScope=$requestedScope===null
        ? workspace_undo_legacy_scope((string)($_SERVER['HTTP_REFERER']??''),runtime_config()['APP_URL'],app_url_path('/vitrine'))
        : null;
    if ($method==='GET') {
        $scope=$requestedScope??$legacyScope;
        $scopeTableId=$scope===null ? 0 : workspace_table($scope)['id'];
        json_response(['supported'=>$enabled]+($enabled ? workspace_undo_status($actor,$scopeTableId) : ['action'=>null,'redo'=>null]));
    }
    if (!$enabled) throw new ApiError('undo_unavailable','Отмена пока недоступна.',503);
    $body = wbody();
    $action = $body['action']??null;
    $direction = $body['direction']??'undo';
    if (!in_array($direction,['undo','redo'],true) || !is_string($action) ||
        !preg_match('/^[1-9][0-9]{0,19}(?::[1-9][0-9]{0,19})?$/D',$action)) {
        throw new ApiError('invalid_undo','Последнее действие не выбрано.');
    }
    $scope=$body['table']??$requestedScope??$legacyScope;
    if ($scope!==null && (!is_string($scope) || !preg_match('/^[a-z0-9-]{1,80}$/D',$scope)
        || ($requestedScope!==null && $scope!==$requestedScope))) {
        throw new ApiError('invalid_undo','Выберите таблицу для истории действий.');
    }
    json_response(workspace_undo_apply($action,$direction==='redo',$scope,workspace_trip_delivered_request('undo',$body)));
}
