<?php
declare(strict_types=1);

require_once __DIR__.'/Vitrine.php';

function workspace_trip_cell_history_sources(array $column,array $columns,array $table): array {
    $letter=$column['letter'];
    $sources=preg_split('/\s+/',trim($column['derivedFrom']??''),-1,PREG_SPLIT_NO_EMPTY);
    if ($letter==='O') $sources=array_merge($sources,['S','P','Q','R']);
    if ($letter==='O' && !isset($columns['P'])) $sources=array_diff($sources,['R']);
    if (isset(WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS[$letter])) {
        $service=WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS[$letter];
        $sources[]='BL';
        $sources[]=WORKSPACE_TRIP_SERVICES[$service][0];
    }
    if (in_array($letter,['BL',...WORKSPACE_TRIP_TERMINAL_TOTAL_COLUMNS,'BV'],true)) {
        $sources=array_merge($sources,['BL',...WORKSPACE_TRIP_STORAGE_FIELDS,...WORKSPACE_TRIP_STORAGE_INPUTS,
            ...WORKSPACE_TRIP_SERVICE_FIELDS]);
    }
    $links=vitrine_catalog_links($table);
    if ($letter===WORKSPACE_TRIP_OBSERVER_EDO_COLUMN && isset($links['AG'])) $sources[]='AG';
    $filter=['table_id'=>$table['id'],'table_slug'=>$table['slug']];
    return array_values(array_filter(array_unique([$letter,...$sources]),static fn(string $source): bool=>
        isset($columns[$source]) && workspace_history_field_visible($filter,$source)));
}

function workspace_trip_cell_history_text(mixed $value): ?string {
    if (is_string($value) || is_int($value) || is_float($value)) return (string)$value;
    if (is_bool($value)) return $value ? 'Да' : 'Нет';
    return null;
}

function workspace_trip_cell_history_values(array $event,string $letter,array $columns): array {
    $before=$event['beforeValue'];
    $after=$event['afterValue'];
    $source=$event['column'];
    $label=$event['columnLabel'] ?: $columns[$source]['label'];
    $operation=WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS[$letter]??null;
    if ($operation!==null && $source!==$letter
        && !in_array($event['category'],['terminal-services','terminal-service-commission','terminal-service-client-price'],true)) {
        return [];
    }
    if ($source==='M') {
        if ($label==='Данные сдачи по рейсу') {
            $values=[];
            foreach (['stock'=>'Сток сдачи','release'=>'Релиз сдачи'] as $key=>$name) {
                if (($before[$key]??'')!==($after[$key]??'')) $values[]=[$name,$before[$key]??null,$after[$key]??null];
            }
            return $values;
        }
        if ($label===$columns['M']['label']) $label='Терминал сдачи';
    }
    if ($event['category']==='terminal-services') {
        $values=[];
        foreach (array_unique([...array_keys((array)$before),...array_keys((array)$after)]) as $id) {
            $code=workspace_trip_service_code($id);
            if (!isset(WORKSPACE_TRIP_SERVICES[$code])) continue;
            [$field,$name]=WORKSPACE_TRIP_SERVICES[$code];
            if (!isset($columns[$field]) || ($operation!==null && $operation!==$code)) continue;
            foreach (['base'=>'Ставка','factor'=>'Количество'] as $key=>$part) {
                $old=$before[$id][$key]??null;
                $new=$after[$id][$key]??null;
                if ($key==='base') {
                    $old=workspace_trip_cell_history_amount($old);
                    $new=workspace_trip_cell_history_amount($new);
                }
                if ($old!==$new) $values[]=[$name.' · '.$part,$old,$new];
            }
        }
        return $values;
    }
    if (in_array($event['category'],['terminal-service-client-price','terminal-service-commission'],true)) {
        $values=[];
        $commission=$event['category']==='terminal-service-commission';
        foreach (array_unique([...array_keys((array)$before),...array_keys((array)$after)]) as $id) {
            $code=workspace_trip_service_code($id);
            if (!isset(WORKSPACE_TRIP_SERVICES[$code])) continue;
            if ($operation!==null && $operation!==$code) continue;
            $old=$before[$id]??null;
            $new=$after[$id]??null;
            if ($old===$new) continue;
            if ($commission) {
                $old=is_int($old) ? workspace_trip_amount_label($old) : null;
                $new=is_int($new) ? workspace_trip_amount_label($new) : null;
            }
            $values[]=[$label.' · '.WORKSPACE_TRIP_SERVICES[$code][1],$old,$new];
        }
        return $values;
    }
    if (in_array($event['category'],['terminal-storage-terminal','terminal-storage-client'],true)) {
        $values=[];
        foreach (array_unique([...array_keys((array)$before),...array_keys((array)$after)]) as $key) {
            $period=substr($key,-2);
            if (!isset($columns[$period])) continue;
            $name=$label.' · '.($period==='BC'?'до выпуска':'после выпуска');
            $old=workspace_trip_cell_history_storage_total($before[$key]??[]);
            $new=workspace_trip_cell_history_storage_total($after[$key]??[]);
            if ($old!==$new) $values[]=[$name,$old,$new];
        }
        return $values;
    }
    if ($source==='Z' && (!isset($columns['X'],$columns['Y']))) return [];
    if ($source==='R') {
        $hasDocuments=static fn(mixed $value): ?bool=>is_array($value)
            ? ($value['hasDocuments']??null) : ($value===null ? null : $value!=='');
        return [[$label,$hasDocuments($before),$hasDocuments($after)]];
    }
    if (str_ends_with($label,' · Формула') && !isset($columns['W'])) return [];
    if ($before===null && $after===null) return [];
    if (is_array($before) || is_array($after)) {
        return [[$label,'Подробности не записаны','Дополнительные данные изменены']];
    }
    if (in_array($source,['X','Y','Z'],true) && $label===$columns[$source]['label']) {
        $before=workspace_trip_cell_history_amount($before);
        $after=workspace_trip_cell_history_amount($after);
    }
    return [[$label,$before,$after]];
}

function workspace_trip_cell_history_amount(mixed $value): ?string {
    $minor=workspace_trip_amount_minor($value);
    return $minor===null ? workspace_trip_cell_history_text($value) : workspace_trip_amount_label($minor);
}

function workspace_trip_cell_history_storage_total(array $lines): ?string {
    if (!$lines) return null;
    $total=0;
    foreach ($lines as $line) $total+=(int)$line['days']*(int)($line['rate']??0);
    return workspace_trip_amount_label($total);
}

function workspace_trip_cell_history(array $parameters): array {
    workspace_role_matrix_require('trip.cell-history');
    $row=filter_var($parameters['row']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $letter=$parameters['column']??null;
    $before=filter_var($parameters['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($row===false || !is_string($letter) || ($before===false && isset($parameters['before']))) {
        throw new ApiError('invalid_cell','Выберите ячейку сохранённого рейса.');
    }
    $archive=($parameters['archive']??null)==='1';
    $table=workspace_table('vyvoz');
    $view=workspace_trip_view_grid($table)['tripView']??'';
    $where=workspace_archive_row_visible();
    $args=[$table['id'],$row,(int)$archive];
    if (!$archive) {
        $where.=' AND '.workspace_active_row_visible();
        array_push($args,'$.'.$table['carrier_column'],$table['carrier_column']);
    }
    $record=wquery("SELECT id FROM records r WHERE r.table_id=? AND r.row_num=? AND r.archived=? AND $where",$args)->fetchColumn();
    if ($record===false) throw new ApiError('not_found','Рейс не найден.',404);

    $data=vitrine_data([$row],$archive,table:$table,includeViewOptions:false,fullArchive:true);
    if (($data['rows'][0]['recordId']??null)!==(int)$record) {
        throw new ApiError('not_found','Рейс не найден.',404);
    }
    $columns=array_column($data['columns'],null,'letter');
    $column=array_column(workspace_trip_view_columns($data['columns'],$view),null,'letter')[$letter]??null;
    if ($column===null || ($letter==='R' && !isset($columns['P']))
        || !workspace_history_field_visible(['table_id'=>$table['id'],'table_slug'=>'vyvoz'],$letter)) {
        throw new ApiError('forbidden','Для этой ячейки нет доступа к истории.',403);
    }
    $sources=workspace_trip_cell_history_sources($column,$columns,$table);
    $trip=$data['rows'][0];
    $hiddenLabels=workspace_trip_cell_history_hidden_labels($table,$trip['catalogBindings']??[]);
    [$events,$cursor]=workspace_trip_cell_history_page($table['id'],(int)$record,$letter,$sources,$columns,
        $hiddenLabels,$before!==false ? $before : null);
    $rowValues=$trip['values'];
    return ['container'=>isset($columns['H']) ? workspace_string($rowValues['H']??'') : '',
        'composite'=>count($sources)>1 || in_array($letter,['B','M','R','Y'],true),
        'events'=>$events,'nextCursor'=>$cursor];
}

function workspace_trip_cell_history_hidden_labels(array $table,array $bindings): array {
    $labels=[];
    if (!isset($bindings['M'])) $labels['M']['Данные сдачи по рейсу']=true;
    if (!workspace_client_order_status_can_view($table)) $labels['B']['Статус заказа']=true;
    foreach (workspace_trip_field_status_directories() as $column=>$definition) {
        if (!workspace_trip_field_status_can($table,$column,'view')) $labels[$column][$definition['label']]=true;
    }
    return $labels;
}

function workspace_trip_cell_history_page(int $table,int $record,string $letter,array $sources,array $columns,
    array $hiddenLabels,?int $before): array {
    $placeholders=implode(',',array_fill(0,count($sources),'?'));
    $events=[];
    $position=$before;
    $fleetDocuments=workspace_fleet_catalog('fleet-drivers')>0;
    $batchSize=50;
    do {
        $args=[$table,$record,...$sources];
        $older=$position===null ? '' : ' AND id<?';
        if ($position!==null) $args[]=$position;
        $rows=wquery("SELECT id,created_at,actor_name,actor_id,table_id,record_id,row_num,field_key,column_label,
                before_value,after_value,action,category,operation_id,'vyvoz' AS table_slug
            FROM change_history WHERE table_id=? AND record_id=? AND field_key IN ($placeholders)$older
            ORDER BY id DESC LIMIT ".$batchSize,$args)->fetchAll();
        foreach ($rows as $raw) {
            $event=isset($hiddenLabels[$raw['field_key']][$raw['column_label']]) ? null
                : workspace_history_event($raw,$fleetDocuments,perService:true);
            $values=$event===null ? [] : workspace_trip_cell_history_values($event,$letter,$columns);
            if ($values && count($events)>=25) return [$events,(string)$position];
            foreach ($values as [$field,$old,$new]) {
                $events[]=['createdAt'=>$event['createdAt'],'actorName'=>$event['actorName'],'field'=>$field,
                    'beforeValue'=>workspace_trip_cell_history_text($old),'afterValue'=>workspace_trip_cell_history_text($new)];
            }
            $position=(int)$raw['id'];
        }
    } while (count($rows)===$batchSize);
    return [$events,null];
}
