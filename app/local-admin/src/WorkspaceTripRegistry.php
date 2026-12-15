<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCarrierRegisterTemplate.php';
require_once __DIR__.'/WorkspaceAnalytics.php';

function trip_registry_source(): array {
    if (!trip_registry_allowed()) throw new ApiError('forbidden','Нет доступа к реестру рейсов.',403);
    $table=workspace_table('vyvoz');
    foreach (['F','S'] as $field) workspace_require('field',$field,'view',$table['id']);
    $link=vitrine_catalog_links($table)['S']??null;
    if (!$link) throw new ApiError('carrier_directory','Справочник перевозчиков не привязан к «Автовывозу».',409);
    workspace_require('catalog',(string)$link['id'],'view',$table['id']);
    return $table+['carrierCatalog'=>(int)$link['id']];
}

function trip_registry_grid(array $table): array {
    $template=workspace_carrier_register_report_layout($table,optional:true);
    if ($template) {
        [$layout,$entries]=$template;
    } else {
        // На установках без справочника используем исходный образец. Ничего не создаём в БД.
        $layout=['columns'=>[],'hidden'=>[]];
        $entries=[];
        foreach (['number'=>'#','E'=>'Постановка','F'=>'Дата выгрузки','G'=>'Время','H'=>'Номер ктк',
            'I'=>'Тип','J'=>'Вес','K'=>'Выгрузка','M'=>'Сдача','O'=>'АМ','P'=>'ФИО','Y'=>'Ставка',
            'idle-overweight'=>'Простой'] as $field=>$label) {
            $entries[$field]=compact('field','label');
            $layout['columns'][]=['letter'=>column_letter(count($entries)),'templateEntryId'=>$field];
        }
    }
    $available=[];
    foreach ($table['columns'] as $column) {
        if (($column['export']??true) && workspace_vitrine_field_visible($column,$table['id'])) {
            $available[$column['letter']]=$column;
        }
    }
    if (workspace_can('field','DW','view',$table['id'])) $available['DW']=['label'=>'Рейс'];
    $columns=$hidden=[];
    foreach ($layout['columns'] as $item) {
        if (!empty($item['carrierTemplateDraft'])) continue;
        $entry=$entries[$item['templateEntryId']];
        $field=$entry['field'];
        if (!isset($available[$field]) && !in_array($field,['number','idle-overweight',''],true)) continue;
        // Шаблон может содержать несколько заголовков с одним источником.
        $letter=isset($available[$field]) && !isset($columns[$field]) ? $field : 'T'.$item['letter'];
        $columns[$letter]=['letter'=>$letter,'label'=>$entry['label'],'field'=>$field];
        if (isset($layout['hidden'][$item['letter']])) $hidden[]=$letter;
    }
    if (!array_diff(array_keys($columns),$hidden)) {
        throw new ApiError('template_empty','В шаблоне реестра нет доступных видимых столбцов.',409);
    }
    foreach (array_diff_key($available,$columns) as $letter=>$column) {
        $columns[$letter]=['letter'=>$letter,'label'=>$column['label'],'field'=>$letter];
        $hidden[]=$letter;
    }
    return ['id'=>0,'slug'=>'trip-registry','directoryKey'=>'trip-registry','sourceTable'=>'vyvoz',
        'title'=>'Реестр рейсов','defaultHiddenColumns'=>$hidden,'columns'=>array_values($columns)];
}

function trip_registry_preferences(array $grid,?array $body=null): array {
    $preferences=workspace_preferences($grid,$body);
    $defaults=['number'=>104,'E'=>156,'F'=>128,'G'=>92,'H'=>132,'I'=>90,'J'=>94,'K'=>210,
        'M'=>156,'O'=>120,'P'=>174,'Y'=>114,'idle-overweight'=>114,'DW'=>94];
    $widths=$preferences['layoutDefaults']['settings']['widths']??[];
    foreach ($grid['columns'] as $column) {
        if (isset($defaults[$column['field']])) $widths[$column['letter']]??=$defaults[$column['field']];
    }
    $preferences['layoutDefaults']['settings']['widths']=$widths;
    return $preferences;
}

function trip_registry_page(array $table): array {
    $grid=trip_registry_grid($table);
    $carriers=wquery("SELECT id,name FROM catalog_entries WHERE catalog_id=? AND active=TRUE ORDER BY name,id",
        [$table['carrierCatalog']])->fetchAll();
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
    return ['table'=>$grid,'columns'=>$grid['columns'],'preferences'=>trip_registry_preferences($grid),
        'carriers'=>$carriers,'start'=>$today->format('Y-m-01'),'end'=>$today->format('Y-m-t')];
}

function trip_registry_rows(array $table,array $query): array {
    $start=$query['start']??null;
    $end=$query['end']??null;
    if (!workspace_trip_move_date_valid($start) || !workspace_trip_move_date_valid($end) || $start>$end) {
        throw new ApiError('dates','Укажите начало и конец периода в хронологическом порядке.');
    }
    $carrier=$query['carrier']??'';
    $filter='';
    $args=[$table['id'],'$.'.$table['carrier_column'],$table['carrier_column']];
    if ($carrier!=='') {
        $name=is_string($carrier) && ctype_digit($carrier)
            ? wquery('SELECT name FROM catalog_entries WHERE catalog_id=? AND id=? AND active=TRUE',
                [$table['carrierCatalog'],$carrier])->fetchColumn() : false;
        if (!$name) throw new ApiError('carrier','Выберите перевозчика из списка.');
        $filter=" AND (ref.entry_id=? OR (ref.entry_id IS NULL AND LOWER(TRIM(r.values_json->>'$.S'))=LOWER(?) COLLATE utf8mb4_bin))";
        array_push($args,(int)$carrier,$name);
    }
    $columns=array_column(trip_registry_grid($table)['columns'],'field','letter');
    $letters=is_string($query['columns']??null) ? explode(',',$query['columns']) : [];
    if (!$letters || array_diff($letters,array_keys($columns))) {
        throw new ApiError('columns','Проверьте доступные столбцы и обновите реестр.');
    }
    $visible=array_intersect_key($columns,array_flip($letters));
    $fields=array_fill_keys(array_diff($visible,['number','idle-overweight','']),true);
    $records=wquery("SELECT r.id,r.row_num,r.values_json->>'$.F' AS trip_date,
        IF(r.values_json->>'$.tripIntentionalBlank'='true',r.values_json,NULL) AS blank_values,
        EXISTS(SELECT 1 FROM record_references link WHERE link.record_id=r.id) AS has_reference
        FROM records r LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
        WHERE r.table_id=? AND r.row_num>1 AND r.archived=FALSE AND ".workspace_archive_row_visible()."
        AND ".workspace_active_row_visible().$filter." ORDER BY r.row_num",$args);
    $index=[];
    foreach ($records as $record) {
        if ($record['blank_values']!==null && !$record['has_reference']) {
            $values=json_decode($record['blank_values'],true,flags:JSON_THROW_ON_ERROR);
            unset($values['F']);
            if (!workspace_trip_values_have_content($values)) continue;
        }
        $raw=$record['trip_date'];
        $day=workspace_analytics_source_date(is_numeric($raw) ? (float)$raw : $raw);
        if ($day && $day>=$start && $day<=$end) {
            $index[(int)$record['row_num']]=['id'=>(int)$record['id'],'date'=>$day,'row'=>(int)$record['row_num']];
        }
    }
    $rows=[];
    foreach (array_chunk(array_keys($index),250) as $numbers) {
        foreach (vitrine_data($numbers,false,$fields+['F'=>true],$table,false)['rows'] as $row) {
            $trip=$index[$row['rowIndex']];
            $values=array_intersect_key($row['values'],$fields);
            if (isset($fields['DW'])) $values['DW']=$trip['row'];
            if (isset($fields['Y'])) $trip['rate']=workspace_trip_amount_minor($values['Y']??null);
            $rows[]=$trip+['values'=>$values];
        }
    }
    usort($rows,static fn(array $a,array $b): int=>[$a['date'],$a['row']]<=>[$b['date'],$b['row']]);
    return ['rows'=>$rows];
}
