<?php
declare(strict_types=1);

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
    return hash('sha256',wjson([$roles,$rules]));
}

function workspace_undo_begin(): void {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || empty($_SESSION['user_id'])
        || ($_SERVER['DLTK_UNDO_REQUEST']??false) || !workspace_undo_enabled()) return;
    $actor = workspace_current_user();
    wquery('INSERT INTO workspace_undo_batches(actor_id,authority) VALUES(?,?)',
        [$actor['id'],workspace_undo_authority($actor)]);
    $batch = (string)workspace_db()->lastInsertId();
    wquery('SET @dltk_undo_batch=?',[$batch]);
    $GLOBALS['workspaceUndoBatch'] = $batch;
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
    wquery('DELETE FROM workspace_undo_batches WHERE actor_id=? AND id<?',[$actor['id'],$batch]);
    $outbox = wquery('SELECT COALESCE(MAX(id),0) FROM outbox_events')->fetchColumn();
    $audit = wquery('SELECT COALESCE(MAX(id),0) FROM change_history')->fetchColumn();
    $protected = (int)$changes['protected'];
    wquery('UPDATE workspace_undo_batches SET protected_change=?,check_dependencies=?,outbox_cursor=?,audit_cursor=?
        WHERE id=?',[$protected,(int)$changes['dependencies'],$outbox,$audit,$batch]);
    if ($protected) wquery('DELETE FROM workspace_undo_changes WHERE batch_id=?',[$batch]);
    workspace_event('undo.available',['userId'=>$actor['id']]);
}

function workspace_undo_latest(int $actorId): ?array {
    $batch = wquery('SELECT * FROM workspace_undo_batches WHERE actor_id=? ORDER BY id DESC LIMIT 1',[$actorId])->fetch();
    return $batch ?: null;
}

function workspace_undo_where(string $table,array $row): array {
    $keys = WORKSPACE_UNDO_TABLES[$table] ?? throw new LogicException('Unknown undo table');
    $where = implode(' AND ',array_map(static fn(string $key): string=>workspace_undo_identifier($key).'=?',$keys));
    return [$where,array_map(static fn(string $key): string=>$row[$key],$keys)];
}

function workspace_undo_conflict(): never {
    throw new ApiError('undo_conflict','Данные изменились после сохранения. Отменить действие не удалось.',409);
}

function workspace_undo_requires_reload(array $change): bool {
    if ($change['table_name']==='user_view_preferences') return true;
    if ($change['table_name']!=='workspace_meta') return false;
    $row = json_decode($change['after_row']??$change['before_row'],true,512,JSON_THROW_ON_ERROR);
    return (bool)preg_match('/^(?:grid_color_preset|(?:table|directory|catalog)_(?:layout_defaults|preferences)|terminal_tariff)_/D',$row['key']);
}

function workspace_undo_link_targets(string $table,?array $before,?array $after,array &$targets): void {
    if ($table==='records' && isset($before['values_json'],$after['values_json']) && $before['values_json']!==$after['values_json']) {
        $previousValues = json_decode($before['values_json'],true,512,JSON_THROW_ON_ERROR);
        $currentValues = json_decode($after['values_json'],true,512,JSON_THROW_ON_ERROR);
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
}

function workspace_undo_validate_links(array $targets): void {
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

function workspace_undo_reverse(array $change,array &$versions,array &$touchedRecords,array &$linkTargets,bool $later): void {
    $table = $change['table_name'];
    $name = workspace_undo_identifier($table);
    $before = $change['before_row']===null ? null : json_decode($change['before_row'],true,512,JSON_THROW_ON_ERROR);
    $after = $change['after_row']===null ? null : json_decode($change['after_row'],true,512,JSON_THROW_ON_ERROR);
    [$where,$args] = workspace_undo_where($table,$after??$before);
    $columns = array_map('workspace_undo_identifier',array_keys($after??$before));
    $selected = implode(',',array_map(static fn(string $column): string=>"CAST($column AS CHAR CHARACTER SET utf8mb4) AS $column",$columns));
    $current = wquery("SELECT $selected FROM $name WHERE $where FOR UPDATE",$args)->fetch() ?: null;
    if ($after!==null && $current!==null) {
        ksort($after);
        ksort($current);
    }
    if ($current !== $after) workspace_undo_conflict();
    if ($later) workspace_undo_link_targets($table,$before,$after,$linkTargets);
    foreach (['revision','version','auth_version'] as $field) {
        if (!isset($before[$field],$after[$field])) continue;
        if ($field==='auth_version' && $before[$field]===$after[$field]) continue;
        $key = wjson([$table,$where,$args,$field]);
        $versions[$key] = [$name,$where,$args,$field,max((int)$before[$field],(int)$after[$field],$versions[$key][4]??0),false];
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
        } elseif ($table==='cell_versions') {
            $versions[wjson(['created-cell',...$args])] = [$name,$where,$args,'revision',(int)$after['revision'],true];
            wquery("DELETE FROM $name WHERE $where",$args);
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
    if ($after===null) {
        wquery("INSERT INTO $name (".implode(',',$fields).') VALUES('.
            implode(',',array_fill(0,count($fields),'?')).')',array_values($before));
        return;
    }
    $assignments = implode(',',array_map(static fn(string $column): string=>$column.'=?',$fields));
    wquery("UPDATE $name SET $assignments WHERE $where",[...array_values($before),...$args]);
}

function workspace_undo_apply(string $expected): array {
    $_SERVER['DLTK_UNDO_REQUEST'] = true;
    try {
        return workspace_transaction(static function () use ($expected): array {
            $actor = workspace_current_user();
            $current = workspace_user($actor['id']);
            if (!$current || !$current['active'] || $current['access_paused']
                || (int)$current['auth_version']!==(int)($_SESSION['auth_version']??0)) {
                throw new ApiError('unauthenticated','Войдите в систему.',401);
            }
            $batch = workspace_undo_latest($actor['id']);
            if (!$batch || !hash_equals((string)$batch['id'],$expected)) {
                throw new ApiError('undo_stale','Последнее действие изменилось. Нажмите отмену ещё раз.',409);
            }
            if ((int)$batch['protected_change']) {
                throw new ApiError('undo_unavailable','Изменение пароля нельзя отменить из панели Витрины.',409);
            }
            if (!hash_equals($batch['authority'],workspace_undo_authority($actor))) {
                throw new ApiError('forbidden','Права изменились после сохранения. Отмена недоступна.',403);
            }
            $later = (bool)(wquery('SELECT 1 FROM outbox_events WHERE id>? AND event_type<>? LIMIT 1',[$batch['outbox_cursor'],'undo.available'])->fetchColumn() ||
                 wquery('SELECT 1 FROM change_history WHERE id>? LIMIT 1',[$batch['audit_cursor']])->fetchColumn());
            if ((int)$batch['check_dependencies'] && $later) {
                workspace_undo_conflict();
            }
            $changes = wquery('SELECT * FROM workspace_undo_changes WHERE batch_id=? ORDER BY id DESC',[$batch['id']]);
            $versions = $records = $linkTargets = [];
            $reload = false;
            foreach ($changes as $change) {
                $reload = $reload || workspace_undo_requires_reload($change);
                workspace_undo_reverse($change,$versions,$records,$linkTargets,$later);
            }
            if ($later) workspace_undo_validate_links($linkTargets);
            foreach ($versions as [$table,$where,$args,$field,$revision,$created]) {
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
            }
            wquery('DELETE FROM workspace_undo_batches WHERE id=?',[$batch['id']]);
            $audit = ['category'=>'undo','label'=>'Отмена последнего действия','action'=>'undo'];
            if (count($records)===1) {
                $id = array_key_first($records);
                $record = wquery('SELECT table_id,row_num FROM records WHERE id=?',[$id])->fetch();
                if ($record) $audit += ['tableId'=>$record['table_id'],'row'=>$record['row_num'],'recordId'=>$id];
            }
            workspace_audit($audit);
            workspace_event('workspace.undo',['actorId'=>$actor['id'],'reload'=>$reload]);
            return ['undone'=>true,'reload'=>$reload];
        });
    } catch (PDOException $error) {
        if ($error->getCode()==='23000') workspace_undo_conflict();
        throw $error;
    }
}

function workspace_undo_endpoint(string $method): never {
    $actor = workspace_current_user();
    $enabled = workspace_undo_enabled();
    if ($method==='GET') {
        $batch = $enabled ? workspace_undo_latest($actor['id']) : null;
        json_response(['supported'=>$enabled,'action'=>$batch && !(int)$batch['protected_change']
            && hash_equals($batch['authority'],workspace_undo_authority($actor)) ? (string)$batch['id'] : null]);
    }
    if (!$enabled) throw new ApiError('undo_unavailable','Отмена пока недоступна.',503);
    $action = wbody()['action']??null;
    if (!is_string($action) || !preg_match('/^[1-9][0-9]{0,19}$/D',$action)) {
        throw new ApiError('invalid_undo','Последнее действие не выбрано.');
    }
    json_response(workspace_undo_apply($action));
}
