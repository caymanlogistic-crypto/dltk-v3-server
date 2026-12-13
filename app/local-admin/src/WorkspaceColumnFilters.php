<?php
declare(strict_types=1);

function workspace_column_filter_columns(array $grid): array {
    $columns=[];
    foreach ($grid['columns'] as $column) {
        $field=$column['letter'];
        if ($grid['id'] && (!workspace_vitrine_field_visible($column,$grid['id']) ||
            ($grid['slug']==='vyvoz' && $field==='R' && !workspace_fleet_trip_documents_can_view($grid['id'])))) continue;
        if (($column['filter']??true)===false || ($column['kind']??null)==='terminal-price-action' ||
            ($grid['slug']==='catalog-employees' && $field==='C')) continue;
        $columns[$field]=$column['label'];
    }
    return $columns;
}

function workspace_column_filter_prefix(array $grid): string {
    $scope=$grid['id'] ? 'table-'.$grid['id'] : (isset($grid['catalogId']) ? 'catalog-'.$grid['catalogId'] : $grid['slug']);
    if (($grid['tripView']??null)==='ezz') $scope.='-ezz';
    return 'column-filter:'.workspace_current_user()['id'].':'.$scope.':';
}

function workspace_column_filters(array $grid): array {
    $prefix=workspace_column_filter_prefix($grid);
    $rows=wquery('SELECT `key`,value FROM workspace_meta WHERE `key` LIKE ? ORDER BY `key`',[$prefix.'%'])->fetchAll();
    if (!$rows) return [];
    $columns=workspace_column_filter_columns($grid);
    $filters=[];
    foreach ($rows as $row) {
        $field=substr($row['key'],strlen($prefix));
        if (!array_key_exists($field,$columns)) continue;
        $conditions=workspace_column_filter_conditions(json_decode($row['value'],true));
        if ($conditions) $filters[$field]=count($conditions)===1 ? $conditions[0] : $conditions;
    }
    return $filters;
}

function workspace_column_filter_display(array $grid,string $field,mixed $value): string {
    $text=is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : workspace_string($value);
    if ($grid['slug']==='vyvoz' && in_array($field,['AL','AM'],true)) $text=workspace_account_short_names($text);
    return trim(preg_replace('/\s+/u',' ',$text)??$text);
}

function workspace_column_filter_search_key(string $value): string {
    return str_replace('ё','е',mb_strtolower($value));
}

function workspace_column_filter_conditions(array $filter): array {
    if (array_is_list($filter)) return $filter;
    $alternatives=$filter['alternatives']??[];
    if (!is_array($alternatives) || !array_is_list($alternatives)) throw new ApiError('invalid_filter','Укажите значение фильтра.');
    unset($filter['alternatives']);
    return [$filter,...$alternatives];
}

function workspace_column_filter_validate(mixed $condition): array {
    if (!is_array($condition) || !in_array($condition['mode']??null,['contains','equals'],true) ||
        !is_string($condition['value']??null) || mb_strlen($condition['value'])>20000) {
        throw new ApiError('invalid_filter','Укажите значение фильтра длиной до 20 000 символов.');
    }
    $mode=$condition['mode'];
    $value=trim(preg_replace('/\s+/u',' ',$condition['value'])??$condition['value']);
    if ($mode==='contains' && $value==='') throw new ApiError('invalid_filter','Введите текст для поиска.');
    return ['mode'=>$mode,'value'=>$value];
}

function workspace_column_filter_condition_key(array $condition): string {
    $value=$condition['mode']==='contains' ? workspace_column_filter_search_key($condition['value']) : $condition['value'];
    return wjson([$condition['mode'],$value]);
}

function workspace_write_column_filter(string $key,array $conditions): void {
    if (!$conditions) {
        wquery('DELETE FROM workspace_meta WHERE `key`=?',[$key]);
        return;
    }
    // The previous release can still read the primary condition after a rollback.
    $stored=array_shift($conditions);
    if ($conditions) $stored['alternatives']=array_values($conditions);
    wquery('INSERT INTO workspace_meta(`key`,value) VALUES (?,?) AS incoming ON DUPLICATE KEY UPDATE value=incoming.value',
        [$key,wjson($stored)]);
}

function workspace_remove_column_filter_condition(string $key,array $condition): void {
    $remove=workspace_column_filter_condition_key($condition);
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $stored=wquery('SELECT value FROM workspace_meta WHERE `key`=? FOR UPDATE',[$key])->fetchColumn();
        if ($stored!==false) {
            $conditions=workspace_column_filter_conditions(json_decode($stored,true));
            $remaining=array_filter($conditions,static fn(array $item): bool=>workspace_column_filter_condition_key($item)!==$remove);
            if ($remaining!==$conditions) workspace_write_column_filter($key,$remaining);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function workspace_column_filter_matches(array $grid,array $values,array $filters): bool {
    foreach ($filters as $field=>$filter) {
        $value=workspace_column_filter_display($grid,$field,$values[$field]??'');
        $searchValue=null;
        foreach (workspace_column_filter_conditions($filter) as $condition) {
            $matches=$condition['mode']==='equals' ? $value===$condition['value'] :
                str_contains($searchValue??=workspace_column_filter_search_key($value),workspace_column_filter_search_key($condition['value']));
            if ($matches) continue 2;
        }
        return false;
    }
    return true;
}

function workspace_direct_trip_filter_values(array $table,array $ids,array $columns,bool $archive=false): Generator {
    $fields=['r.row_num'];
    $joins=['FROM records r'];
    $needsMetadata=[];
    $indexes=[];
    // Direct labels and text have no calculated or dependent values to project.
    foreach (array_keys($columns) as $field) {
        $edit='v_'.$field;
        $ref='rr_'.$field;
        $entry='e_'.$field;
        $needs="($entry.id IS NULL AND ($edit.record_id IS NULL OR $edit.active=0))";
        $needsMetadata[]=$needs;
        $fields[]="COALESCE($entry.name,IF($edit.active=1,$edit.value,NULL)) AS live_$field";
        $fields[]="IF($needs,JSON_EXTRACT(IF($edit.record_id IS NULL,r.values_json,r.baseline_json),'$.$field'),NULL) AS saved_$field";
        $joins[]="LEFT JOIN cell_versions $edit ON $edit.record_id=r.id AND $edit.field_key='$field'";
        $joins[]="LEFT JOIN record_references $ref ON $ref.record_id=r.id AND $ref.field_key='$field'";
        $joins[]="LEFT JOIN catalog_entries $entry ON $entry.id=$ref.entry_id";
        $indexes[$field]=column_number($field);
    }
    $metadataIndexes=array_fill_keys($indexes,true);
    $minimumVersion=vitrine_import_display_version($metadataIndexes);
    $commentOnly=array_keys($columns)===['V'];
    $fieldSql=implode(',', $fields);
    $fromSql=implode("\n", $joins);
    $metadataSql=implode(' OR ', $needsMetadata);
    $visibility=$archive ? workspace_archive_row_visible() : 'r.row_num>1';
    $order=$archive ? 'DESC' : 'ASC';
    $archived=(int)$archive;
    foreach (array_chunk($ids,192) as $batch) {
        $slots=implode(',',array_fill(0,count($batch),'?'));
        $where="WHERE r.table_id=? AND r.archived=$archived AND $visibility AND r.row_num IN ($slots) ORDER BY r.row_num $order";
        $args=[$table['id'],...$batch];
        $rows=$commentOnly ? vitrine_import_comment_display_read($fieldSql,$fromSql,$where,$args,$metadataSql) : null;
        $rows ??= vitrine_import_display_read($fieldSql,$fromSql,$where,$args,$minimumVersion>0,$metadataSql,max(1,$minimumVersion));
        while ($row=$rows->fetch()) {
            $import=isset($row['import_display']) ? json_decode($row['import_display'],true,512,JSON_THROW_ON_ERROR) : null;
            $raw=$import===null ? vitrine_filter_cell_metadata($row['metadata_zlib'],$metadataIndexes) : [];
            $values=[];
            foreach ($indexes as $field=>$index) {
                $display=$row['import_comment']??($import===null ? display_cell($raw[$index]??[]) : ($import[$index]??null));
                $values[$field]=workspace_string($row['live_'.$field]??$display??json_decode($row['saved_'.$field]??'null',true));
            }
            yield (int)$row['row_num']=>$values;
        }
    }
}

function workspace_column_filter_table_values(array $table,array $ids,bool $archive,array $columns): Generator {
    require_once __DIR__.'/Vitrine.php';
    if ($table['slug']==='vyvoz' && array_keys($columns)===['V'] &&
        mb_strtolower(trim(workspace_column_filter_columns($table)['V']??''))==='комментарий') {
        yield from workspace_direct_trip_filter_values($table,$ids,$columns,$archive);
        return;
    }
    if ($table['slug']==='vyvoz' && !$archive && isset($columns['E']) && count($columns)>1
        && !array_diff_key($columns,['B'=>true,'E'=>true,'I'=>true])
        && !array_diff_key($columns,workspace_column_filter_columns($table))
        && (vitrine_catalog_links($table)['E']['kind']??null)==='terminals-main') {
        yield from workspace_direct_trip_filter_values($table,$ids,$columns);
        return;
    }
    if ($table['slug']==='vyvoz' && array_keys($columns)===['E'] &&
        isset(workspace_column_filter_columns($table)['E']) &&
        (vitrine_catalog_links($table)['E']['kind']??null)==='terminals-main') {
        foreach (array_chunk($ids,192) as $batch) yield from vitrine_pickup_terminal_filter_values($table,$batch,$archive);
        return;
    }
    foreach (array_chunk($ids,192) as $batch) {
        foreach (vitrine_data($batch,$archive,$columns,$table)['rows'] as $row) {
            yield $row['rowIndex']=>$row['values'];
        }
    }
}

function workspace_filter_table_rows(array $table,array $ids,bool $archive,array $filters): array {
    if ($table['slug']==='vyvoz' && count($filters)>1 && count($ids)>192 &&
        isset($filters['V']) && mb_strtolower(trim(workspace_column_filter_columns($table)['V']??''))==='комментарий') {
        // Read the narrow comment projection first so a selective filter avoids full row calculations.
        // Both passes must read the same row versions if another user edits a matching trip.
        $db=workspace_db();
        $ownsSnapshot=!$db->inTransaction();
        if ($ownsSnapshot) $db->beginTransaction();
        try {
            $ids=workspace_match_filter_rows($table,$ids,$archive,['V'=>$filters['V']]);
            unset($filters['V']);
            $result=$ids ? workspace_match_filter_rows($table,$ids,$archive,$filters) : [];
            if ($ownsSnapshot) $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($ownsSnapshot && $db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
    return workspace_match_filter_rows($table,$ids,$archive,$filters);
}

function workspace_match_filter_rows(array $table,array $ids,bool $archive,array $filters): array {
    $matching=[];
    foreach (workspace_column_filter_table_values($table,$ids,$archive,$filters) as $id=>$values) {
        if (workspace_column_filter_matches($table,$values,$filters)) $matching[$id]=true;
    }
    return array_values(array_filter($ids,static fn(int $id): bool=>isset($matching[$id])));
}

function workspace_column_filtered_directory(string $directory,?array $requestedRows=null): array {
    $grid=workspace_directory_grid_model($directory);
    $filters=workspace_column_filters($grid);
    $data=workspace_directory_grid_data($directory,$requestedRows,complete:(bool)$filters);
    $data['columnFilters']=(object)$filters;
    if (!$filters) return $data;
    require_once __DIR__.'/Vitrine.php';
    $allowed=$requestedRows===null ? null : array_fill_keys($requestedRows,true);
    $rows=$data['rows'];
    $data['rowIds']=$data['rows']=[];
    foreach ($rows as $row) {
        if (!workspace_column_filter_matches($grid,$row['values'],$filters)) continue;
        $id=$row['rowIndex'];
        $data['rowIds'][]=$id;
        if ($allowed===null ? count($data['rows'])>=100 : !isset($allowed[$id])) continue;
        $row['rowLabel']=count($data['rowIds']);
        $data['rows'][]=$row;
    }
    return $data;
}

function workspace_column_filters_endpoint(string $method): never {
    require_once __DIR__.'/Vitrine.php';
    $directory=vitrine_directory_requested();
    $grid=$directory===null ? workspace_table() : workspace_directory_grid_model($directory);
    $archive=($_GET['archive']??null)==='1';
    $ezz=$directory===null && workspace_ezz_requested($grid);
    if ($ezz) {
        workspace_ezz_require($grid,$archive);
        $grid=workspace_trip_view_layout($grid,'ezz');
    }
    $body=$method==='POST' ? wbody() : [];
    $field=$method==='POST' ? ($body['column']??null) : ($_GET['column']??null);
    header('Cache-Control: no-store');
    $prefix=workspace_column_filter_prefix($grid);
    if ($method==='POST' && ($body['clearAll']??false)===true) {
        wquery('DELETE FROM workspace_meta WHERE `key` LIKE ?',[$prefix.'%']);
        json_response(['columnFilters'=>(object)[]]);
    }
    if (!is_string($field) || !array_key_exists($field,workspace_column_filter_columns($grid))) {
        throw new ApiError('invalid_column','Для этого столбца фильтр недоступен.',403);
    }
    if ($method==='GET') {
        $options=[];
        if ($directory===null) {
            $ids=$ezz ? workspace_ezz_allowed_rows($grid,true)
                : workspace_manifest($grid,$archive,fullPeriod:true,ignoreToolbar:true);
            $values=workspace_column_filter_table_values($grid,$ids,$archive,[$field=>true]);
        } else {
            $data=workspace_directory_grid_data($directory,complete:true,ignoreToolbar:true);
            $values=array_column($data['rows'],'values');
        }
        foreach ($values as $row) {
            $text=workspace_column_filter_display($grid,$field,$row[$field]??'');
            $options[$text]=$text;
        }
        $options=array_values($options);
        sort($options,SORT_NATURAL|SORT_FLAG_CASE);
        json_response(['values'=>$options]);
    }
    if (array_key_exists('removeCondition',$body)) {
        workspace_remove_column_filter_condition($prefix.$field,workspace_column_filter_validate($body['removeCondition']));
        json_response(['columnFilters'=>(object)workspace_column_filters($grid)]);
    }
    if (!array_key_exists('filter',$body)) throw new ApiError('invalid_filter','Укажите значение фильтра.');
    $filter=$body['filter'];
    if ($filter!==null && (!is_array($filter) || !$filter)) throw new ApiError('invalid_filter','Укажите значение фильтра.');
    $conditions=[];
    foreach (workspace_column_filter_conditions($filter??[]) as $condition) {
        $condition=workspace_column_filter_validate($condition);
        $conditions[workspace_column_filter_condition_key($condition)]??=$condition;
    }
    workspace_write_column_filter($prefix.$field,$conditions);
    json_response(['columnFilters'=>(object)workspace_column_filters($grid)]);
}
