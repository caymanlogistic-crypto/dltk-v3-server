<?php
declare(strict_types=1);

function workspace_carrier_register_state(int $id): array {
    $entries=wquery("SELECT id,name,revision FROM catalog_entries
        WHERE catalog_id=? AND active=TRUE ORDER BY name,id",[$id])->fetchAll();
    $entries=workspace_directory_order_entries($entries,$id);
    $fields=workspace_client_catalog_metadata('carrier_register_template_fields_'.$id);
    return array_values(array_map(static fn(array $entry): array=>[
        'id'=>(int)$entry['id'],
        'label'=>$entry['name'],'revision'=>(int)$entry['revision'],
        'field'=>($fields[$entry['id']]??'')==='unloading-date' ? 'F' : ($fields[$entry['id']]??''),
    ],$entries));
}

function workspace_carrier_register_choices(): array {
    $table=workspace_table('vyvoz');
    $labels=[
        'E'=>'Постановка','F'=>'Дата рейса','G'=>'Время','H'=>'Номер КТК','I'=>'Тип контейнера',
        'J'=>'Вес (брутто)','K'=>'Выгрузка','M'=>'Сдача','O'=>'АМ','P'=>'ФИО','W'=>'КМ','Y'=>'Расход',
        'DM'=>'Сумма полученного счёта за простой',
    ];
    $options=[''=>'Не выбрано','number'=>'Номер по порядку','idle-overweight'=>'Простой + перевес'];
    foreach ($labels as $key=>$label) {
        if (workspace_can('field',$key,'view',$table['id'])) $options[$key]=$key.' · '.$label;
    }
    return $options;
}

function workspace_carrier_register_columns(int $id,array $active): array {
    $ids=wquery('SELECT id FROM catalog_entries WHERE catalog_id=? ORDER BY id',[$id])->fetchAll(PDO::FETCH_COLUMN);
    $position=array_flip($ids);
    return array_map(static fn(array $column): array=>[
        'letter'=>column_letter($position[$column['id']]+1),
        'label'=>'','templateEntryId'=>$column['id'],
    ],$active);
}

function workspace_carrier_register_grid_data(array $model,?array $requested): array {
    $id=$model['catalogId'];
    $entries=array_column(workspace_carrier_register_state($id),null,'id');
    $options=workspace_carrier_register_choices();
    $canEdit=workspace_catalog_matrix_can_edit($model['catalogKind']) && workspace_can('catalog',(string)$id,'edit');
    $rows=[
        1=>['rowIndex'=>1,'rowLabel'=>'Заголовок','values'=>[]],
        2=>['rowIndex'=>2,'rowLabel'=>'Источник','values'=>[]],
    ];
    foreach ($model['columns'] as $column) {
        $entry=$entries[$column['templateEntryId']];
        $letter=$column['letter'];
        $rows[1]['values'][$letter]=$entry['label'];
        $rows[2]['values'][$letter]=$options[$entry['field']]??'Поле недоступно';
        $rows[2]['choices'][$letter]=array_values($options);
        $rows[2]['requiredChoices'][$letter]=true;
        foreach ($rows as &$row) {
            $row['edits'][$letter]=['revision'=>$entry['revision'],
                'baseHash'=>workspace_catalog_directory_hash($id,$entry['id'])];
            $row['singleLine'][$letter]=true;
        }
        unset($row);
    }
    $ids=$entries ? [1,2] : [];
    return ['table'=>$model,'columns'=>$model['columns'],'rowIds'=>$ids,
        'rows'=>array_values(array_intersect_key($rows,array_flip($requested??$ids))),
        'catalogGrid'=>['id'=>$id,'archive'=>false,'showAll'=>false,'search'=>'',
            'canEdit'=>$canEdit,'canAdd'=>false,'canReorder'=>false,'draftFields'=>[]],
        'palette'=>workspace_palette()];
}

function workspace_carrier_register_cell(array $model,array $body,bool $check): array {
    $id=$model['catalogId'];
    $row=$body['row']??null;
    $value=$body['value']??null;
    $key=$body['column']??null;
    $columns=array_column($model['columns'],null,'letter');
    if (!in_array($row,[1,2],true) || !is_string($key) || !isset($columns[$key]) || !is_string($value)) {
        throw new ApiError('invalid_edit','Проверьте данные ячейки.');
    }
    $entryId=$columns[$key]['templateEntryId'];
    $base=workspace_catalog_directory_hash($id,$entryId);
    $field=null;
    if ($row===1) $value=workspace_catalog_validate_name($value);
    else {
        $options=workspace_carrier_register_choices();
        $field=array_search($value,$options,true);
        if ($field===false) throw new ApiError('invalid_template_field','Выберите доступное поле «Автовывоза».');
    }
    if ($check) return ['accepted'=>true];
    return workspace_transaction(static function () use ($id,$entryId,$base,$body,$row,$value,$field): array {
        $before=array_column(workspace_carrier_register_state($id),null,'id')[$entryId]??null;
        if (!$before || ($body['baseHash']??null)!==$base || ($body['revision']??null)!==$before['revision']) {
            workspace_directory_conflict();
        }
        $revision=$before['revision'];
        $change=$row===1 ? ['label'=>$value] : ['field'=>$field];
        $after=array_replace($before,$change);
        if ($after!==$before) {
            if ($row===1) {
                $normalized=vitrine_catalog_key($value);
                $duplicate=wquery('SELECT 1 FROM catalog_entries WHERE catalog_id=? AND normalized=? AND id<>?',
                    [$id,$normalized,$entryId])->fetchColumn();
                if ($duplicate) throw new ApiError('duplicate_entry','Такой заголовок уже есть в шаблоне.',409);
                wquery('UPDATE catalog_entries SET name=?,normalized=? WHERE catalog_id=? AND id=?',
                    [$value,$normalized,$id,$entryId]);
            } else {
                $meta='carrier_register_template_fields_'.$id;
                $fields=workspace_client_catalog_metadata($meta);
                $fields[$entryId]=$field;
                wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$meta,wjson($fields)]);
            }
            wquery('UPDATE catalog_entries SET revision=revision+1 WHERE catalog_id=? AND id=?',[$id,$entryId]);
            $revision++;
            workspace_audit(['category'=>'catalog','label'=>'Шаблон реестра рейсов для перевозчика',
                'before'=>$before,'after'=>$after+['_historyCatalogId'=>$id]]);
            workspace_event('directory.changed',['key'=>$id]);
        }
        return ['revision'=>$revision,'value'=>$value,'original'=>$value,'baseHash'=>$base,'edited'=>false];
    });
}

function workspace_carrier_register_order(array $model,array $letters): array {
    $id=$model['catalogId'];
    workspace_require('catalog',(string)$id,'edit');
    if (!workspace_catalog_matrix_can_edit($model['catalogKind'])) {
        throw new ApiError('forbidden','Справочник доступен только для просмотра.',403);
    }
    $current=workspace_carrier_register_state($id);
    $columns=workspace_carrier_register_columns($id,$current);
    $byLetter=array_column($columns,null,'letter');
    if (count($letters)!==count($byLetter) || count(array_unique($letters))!==count($letters)
        || array_diff($letters,array_keys($byLetter))) {
        throw new ApiError('revision_conflict','Состав шаблона изменился. Обновите страницу.',409);
    }
    $ordered=array_map(static fn(string $letter): array=>$byLetter[$letter],$letters);
    $before=array_column($current,'id');
    $order=array_column($ordered,'templateEntryId');
    if ($order!==$before) {
        wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
            [workspace_directory_row_order_key($id),wjson($order)]);
        workspace_audit(['category'=>'catalog','label'=>'Порядок столбцов реестра для перевозчика',
            'before'=>$before,'after'=>['order'=>$order,'_historyCatalogId'=>$id]]);
        workspace_event('directory.changed',['key'=>$id]);
    }
    return $ordered;
}

function workspace_carrier_register_template(): never {
    $model=workspace_catalog_directory_model();
    if ($model['catalogKind']!=='carrier-register-template') {
        throw new ApiError('not_found','Шаблон реестра не найден.',404);
    }
    $id=$model['catalogId'];
    if ($_SERVER['REQUEST_METHOD']!=='GET') throw new ApiError('method','Метод не поддерживается.',405);
    $columns=workspace_carrier_register_state($id);
    if (!$columns) throw new ApiError('empty_template','Добавьте в шаблон хотя бы один столбец.',422);
    json_response(['columns'=>$columns]);
}
