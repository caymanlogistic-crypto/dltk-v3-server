<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCarrierRegisterTemplate.php';
require_once __DIR__.'/WorkspaceAnalytics.php';
require_once __DIR__.'/WorkspaceCarrierRegisterDocuments.php';
require_once __DIR__.'/WorkspaceCarrierRegisterReconciliation.php';

function workspace_carrier_registers_access(): array {
    workspace_role_matrix_require('trip.carrier-registers');
    $table=workspace_table('vyvoz');
    foreach (['F','H','S','Y'] as $letter) workspace_require('field',$letter,'view',$table['id']);
    return $table;
}

function workspace_carrier_register_grid(array $table): array {
    $labels=['A'=>'Реестр','B'=>'Перевозчик','C'=>'Период рейсов','D'=>'Статус'];
    $columns=[];
    foreach ($labels as $letter=>$label) $columns[]=['letter'=>$letter,'label'=>$label];
    return ['id'=>$table['id'],'slug'=>'carrier-registers','sourceTable'=>'vyvoz',
        'directoryKey'=>'carrier-registers','title'=>'Реестры перевозчиков','columns'=>$columns];
}

function workspace_carrier_register_manage_all(): bool {
    return in_array('superadmin',workspace_current_role_codes(),true);
}

function workspace_carrier_register_number(int $id): string {
    return 'РП-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);
}

function workspace_carrier_register_date(mixed $value): ?string {
    if (is_string($value) && preg_match('/^\d{1,5}(?:\.0+)?$/D',trim($value))) $value=(int)$value;
    return workspace_analytics_source_date($value);
}

function workspace_carrier_register_carriers(array $table): array {
    $link=vitrine_catalog_links($table)['S']??null;
    if (!$link) throw new ApiError('carrier_directory','Справочник перевозчиков не привязан к «Автовывозу».',409);
    workspace_require('catalog',(string)$link['id'],'view',$table['id']);
    $logists=workspace_carrier_logist_accounts($link['id']);
    $result=[];
    foreach (wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? AND active=TRUE ORDER BY name,id',[$link['id']]) as $carrier) {
        $id=(int)$carrier['id'];
        $result[$id]=['id'=>$id,'name'=>$carrier['name'],'logist'=>(int)($logists[$id]??0)];
    }
    return $result;
}

function workspace_carrier_register_trip_scope(array $raw,array $carrier): bool {
    $roles=workspace_current_role_codes();
    if (array_intersect($roles,['superadmin','admin','directory_senior_logist'])) return true;
    $assigned=(int)($raw['tripLogistAccountId']??0) ?: $carrier['logist'];
    return $assigned===(int)workspace_current_user()['id'];
}

function workspace_carrier_register_trip_query(array $table,array $carrier,string $from,string $to,?array $selected=null): array {
    $condition=$selected===null ? '' : ' AND r.id IN ('.implode(',',array_fill(0,count($selected),'?')).')';
    $records=wquery("SELECT r.id,r.row_num,r.values_json FROM records r
        LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
        LEFT JOIN carrier_trip_register_trips registered ON registered.record_id=r.id
        WHERE r.table_id=? AND r.row_num>1 AND r.archived=FALSE AND ".workspace_archive_row_visible()."
            AND registered.record_id IS NULL AND (ref.entry_id=? OR
            (ref.entry_id IS NULL AND LOWER(TRIM(r.values_json->>'$.S'))=LOWER(?)))".$condition.
            ' ORDER BY r.id'.($selected===null ? '' : ' FOR UPDATE'),
        [$table['id'],$carrier['id'],$carrier['name'],...($selected??[])])->fetchAll();
    $indexed=[];
    foreach ($records as $record) {
        $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $date=workspace_carrier_register_date($raw['F']??null);
        if ($date && $date>=$from && $date<=$to && workspace_carrier_register_trip_scope($raw,$carrier)) {
            $indexed[(int)$record['row_num']]=['id'=>(int)$record['id'],'date'=>$date];
        }
    }
    $result=[];
    $fields=array_fill_keys(['A','E','F','G','H','I','J','K','M','O','P','S','W','Y','CW','CX','DL','DM'],true);
    foreach (array_chunk(array_keys($indexed),200) as $numbers) {
        foreach (vitrine_data($numbers,false,$fields,$table,false)['rows'] as $row) {
            $values=$row['values'];
            $expected=workspace_trip_amount_minor($values['Y']??null);
            if ($expected===null || $expected<=0 || trim((string)($values['H']??''))==='' ||
                preg_match('/отмен/ui',(string)($values['A']??'')) || trim((string)($values['CW']??''))!==''
                || trim((string)($values['CX']??''))!=='') continue;
            $source=$indexed[$row['rowIndex']];
            $result[$source['id']]=$source+['row'=>$row['rowIndex'],'values'=>$values,'rate'=>$expected];
        }
    }
    return $result;
}

function workspace_carrier_register_range(array $source): array {
    $from=workspace_carrier_register_date($source['from']??null);
    $to=workspace_carrier_register_date($source['to']??null);
    if (!$from || !$to || $from>$to) throw new ApiError('dates','Укажите начало и конец периода рейсов.');
    return [$from,$to];
}

function workspace_carrier_register_carrier(array $table,mixed $id): array {
    $carriers=workspace_carrier_register_carriers($table);
    if (!is_scalar($id) || !ctype_digit((string)$id) || !isset($carriers[(int)$id])) {
        throw new ApiError('carrier','Выберите перевозчика.');
    }
    return $carriers[(int)$id];
}

function workspace_carrier_register_minor(mixed $value,bool $blankZero=false): ?int {
    if ($value===null || $value==='') return $blankZero ? 0 : null;
    if (!is_scalar($value) || is_bool($value)) return null;
    $number=workspace_trip_amount_minor(trim((string)$value));
    return $number!==null && $number>=0 && $number<=100_000_000_000 ? $number : null;
}

function workspace_carrier_register_columns_for_report(array $table): array {
    $catalog=(int)wquery("SELECT c.id FROM catalogs c JOIN catalog_bindings b ON b.catalog_id=c.id
        WHERE c.kind='carrier-register-template' AND b.table_id=?",[$table['id']])->fetchColumn();
    if (!$catalog) throw new ApiError('template_missing','Настройте справочник «Шаблон реестра рейсов для перевозчика».',409);
    $state=workspace_carrier_register_state($catalog);
    $columns=workspace_carrier_register_columns($catalog,$state);
    $model=['id'=>0,'slug'=>'catalog-entries','title'=>'Шаблон реестра рейсов для перевозчика',
        'catalogKind'=>'carrier-register-template','catalogId'=>$catalog,'carrierTemplate'=>true,
        'directoryKey'=>'carrier-register-template-'.$catalog,'columns'=>$columns];
    $layout=workspace_grid_initial_columns($columns,workspace_preferences($model));
    $entries=array_column($state,null,'id');
    $result=[];
    foreach ($layout['columns'] as $column) {
        if (empty($column['carrierTemplateDraft']) && !isset($layout['hidden'][$column['letter']])) {
            $entry=$entries[$column['templateEntryId']];
            $result[]=['label'=>$entry['label'],'field'=>$entry['field']];
        }
    }
    if (!$result) throw new ApiError('template_empty','В шаблоне должны быть видимые столбцы.',409);
    return $result;
}

function workspace_carrier_register_create(array $table,array $body): array {
    $carrier=workspace_carrier_register_carrier($table,$body['carrier']??null);
    [$from,$to]=workspace_carrier_register_range($body);
    $selected=$body['trips']??null;
    if (!is_array($selected) || !$selected || count($selected)>500) {
        throw new ApiError('trips','Выберите от 1 до 500 рейсов для реестра.');
    }
    $charges=[];
    foreach ($selected as $line) {
        $id=$line['id']??null;
        if (!is_int($id) || $id<=0 || isset($charges[$id])) {
            throw new ApiError('trips','Проверьте выбранные рейсы.');
        }
        foreach (['idle','overweight'] as $field) {
            $amount=workspace_carrier_register_minor($line[$field]??null,true);
            if ($amount===null) {
                throw new ApiError('trip_charge','Укажите неотрицательную сумму до 1 000 000 000 ₽ с точностью до копеек.',
                    400,['tripId'=>$id,'field'=>$field]);
            }
            $charges[$id][$field]=$amount;
        }
    }
    return workspace_transaction(static function() use ($table,$carrier,$from,$to,$charges): array {
        $trips=workspace_carrier_register_trip_query($table,$carrier,$from,$to,array_keys($charges));
        if (count($trips)!==count($charges)) {
            throw new ApiError('revision_conflict','Список рейсов изменился. Обновите выбор и проверьте суммы.',409);
        }
        foreach ($trips as $id=>&$trip) {
            $trip+=$charges[$id];
            $trip['values']=array_intersect_key($trip['values'],array_flip(['E','F','G','H','I','J','K','M','O','P','W','Y']));
        }
        unset($trip);
        uasort($trips,static fn(array $a,array $b): int=>[$a['date'],$a['row']]<=>[$b['date'],$b['row']]);
        $snapshot=['columns'=>workspace_carrier_register_columns_for_report($table),'trips'=>array_values($trips)];
        $user=(int)workspace_current_user()['id'];
        wquery("INSERT INTO carrier_trip_registers(carrier_id,carrier_name,created_by,date_from,date_to,status,snapshot)
            VALUES(?,?,?,?,?,'prepared',?)",[$carrier['id'],$carrier['name'],$user,$from,$to,wjson($snapshot)]);
        $id=(int)workspace_db()->lastInsertId();
        foreach ($trips as $trip) {
            wquery('INSERT INTO carrier_trip_register_trips(record_id,register_id) VALUES(?,?)',[$trip['id'],$id]);
        }
        workspace_carrier_register_audit($table,$id,'Сформирован',['trips'=>count($trips)]);
        return ['id'=>$id,'number'=>workspace_carrier_register_number((int)$id)];
    },true);
}

function workspace_carrier_register_audit(array $table,int $id,string $action,array $extra=[]): void {
    workspace_audit(['tableId'=>$table['id'],'label'=>'Реестр перевозчика '.workspace_carrier_register_number($id),
        'category'=>'carrier_register','action'=>'edit','after'=>['status'=>$action]+$extra]);
}

function workspace_carrier_register_read(int $id,bool $lock=false): array {
    $record=wquery('SELECT * FROM carrier_trip_registers WHERE id=?'.($lock ? ' FOR UPDATE' : ''),[$id])->fetch();
    if (!$record || (!workspace_carrier_register_manage_all() && (int)$record['created_by']!==(int)workspace_current_user()['id'])) {
        throw new ApiError('not_found','Реестр не найден.',404);
    }
    return $record;
}

function workspace_carrier_register_details(array $table,int $id): array {
    $register=workspace_carrier_register_read($id);
    $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
    $review=$register['review']===null ? null : json_decode($register['review'],true,512,JSON_THROW_ON_ERROR);
    $visible=[];
    foreach ($table['columns'] as $column) {
        if (workspace_vitrine_field_visible($column,$table['id'])) $visible[$column['letter']]=true;
    }
    foreach ($snapshot['trips'] as &$trip) $trip['values']=array_intersect_key($trip['values'],$visible);
    unset($trip);
    $files=wquery('SELECT id,filename,mime,signature,source_key,extracted FROM carrier_trip_register_files
        WHERE register_id=? ORDER BY id DESC',[$id])->fetchAll();
    foreach ($files as &$file) $file['extracted']=$file['extracted'] ? json_decode($file['extracted'],true,512,JSON_THROW_ON_ERROR) : null;
    unset($file);
    $canPost=workspace_role_matrix_can('trip.invoices') && workspace_can('table',(string)$table['id'],'edit',$table['id']);
    $groups=['transport'];
    foreach ($review['lines']??[] as $line) {
        if (($line['idle']??0)>0) {
            $groups[]='idle';
            break;
        }
    }
    foreach ($groups as $group) {
        $invoice=WORKSPACE_TRIP_INVOICE_GROUPS[$group]['provider'];
        foreach ([$invoice['number'],$invoice['amount']] as $field) {
            $canPost=$canPost && isset($visible[$field]) && workspace_trip_invoice_field_allowed($field,'edit',$table['id']);
        }
    }
    return ['id'=>$id,'number'=>workspace_carrier_register_number($id),'carrier'=>$register['carrier_name'],
        'status'=>$register['status'],'revision'=>(int)$register['revision'],'from'=>$register['date_from'],'to'=>$register['date_to'],
        'sentAt'=>$register['sent_at'],'receivedAt'=>$register['received_at'],'postedAt'=>$register['posted_at'],
        'snapshot'=>$snapshot,'review'=>$review,'files'=>$files,'canPost'=>$canPost];
}

function workspace_carrier_register_search_query(): string {
    $query=$_GET['q']??null;
    return is_string($query) ? mb_substr(trim($query),0,160) : '';
}

function workspace_carrier_register_list(string $query): array {
    $conditions=[];
    $parameters=[];
    if (!workspace_carrier_register_manage_all()) {
        $conditions[]='created_by=?';
        $parameters[]=(int)workspace_current_user()['id'];
    }
    if (preg_match('/^(?:рп|rp)\s*[-–—]?\s*([0-9]{6,})$/uiD',$query,$exact)) {
        $conditions[]='CAST(id AS CHAR)=?';
        $parameters[]=ltrim($exact[1],'0');
    } elseif ($query!=='') {
        $patterns=["LOWER(carrier_name) LIKE LOWER(?) ESCAPE '!'"];
        $parameters[]='%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $number=preg_replace('/^(?:рп|rp)\s*[-–—]?\s*/ui','',$query);
        if (is_string($number) && preg_match('/^[0-9]+$/D',$number)) {
            $patterns[]="LPAD(CAST(id AS CHAR),GREATEST(6,CHAR_LENGTH(CAST(id AS CHAR))),'0') LIKE ?";
            $parameters[]='%'.$number.'%';
        }
        $conditions[]='('.implode(' OR ',$patterns).')';
    }
    $where=$conditions ? ' WHERE '.implode(' AND ',$conditions) : '';
    $records=wquery('SELECT id,carrier_name,status,date_from,date_to,created_at FROM carrier_trip_registers'.
        $where.' ORDER BY id DESC LIMIT 201',$parameters)->fetchAll();
    $hasMore=count($records)>200;
    if ($hasMore) array_pop($records);
    foreach ($records as &$record) $record['number']=workspace_carrier_register_number((int)$record['id']);
    unset($record);
    return ['registers'=>$records,'hasMore'=>$hasMore];
}

function workspace_carrier_register_current(array $body): array {
    $id=$body['id']??null;
    if (!is_numeric($id) || (int)$id<=0) throw new ApiError('not_found','Реестр не найден.',404);
    $register=workspace_carrier_register_read((int)$id,true);
    if (in_array($register['status'],['posted','cancelled'],true)) throw new ApiError('closed_register','Реестр уже закрыт.',409);
    if ((int)($body['revision']??0)!==(int)$register['revision']) {
        throw new ApiError('revision_conflict','Реестр изменился. Откройте его заново.',409);
    }
    return $register;
}

function workspace_carrier_register_transition(array $table,array $body,string $action): array {
    return workspace_transaction(static function() use ($table,$body,$action): array {
        $register=workspace_carrier_register_current($body);
        $id=(int)$register['id'];
        if ($action==='sent' && $register['status']==='prepared') {
            wquery("UPDATE carrier_trip_registers SET status='sent',sent_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE id=?",[$id]);
            workspace_carrier_register_audit($table,$id,'Отправлен');
        } elseif ($action==='cancel') {
            wquery("UPDATE carrier_trip_registers SET status='cancelled',revision=revision+1 WHERE id=?",[$id]);
            wquery('DELETE FROM carrier_trip_register_trips WHERE register_id=?',[$id]);
            workspace_carrier_register_audit($table,$id,'Отменён');
        } else {
            throw new ApiError('register_status','Это действие недоступно для текущего статуса.',409);
        }
        return workspace_carrier_register_details($table,$id);
    },true);
}

function workspace_carrier_registers_api(): never {
    $table=workspace_carrier_registers_access();
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD']==='GET') {
        $action=$_GET['action']??'list';
        $id=(int)($_GET['id']??0);
        if ($action==='file') workspace_carrier_register_download($id,(int)($_GET['file']??0));
        if ($action==='trips') {
            [$from,$to]=workspace_carrier_register_range($_GET);
            $carrier=workspace_carrier_register_carrier($table,$_GET['carrier']??null);
            $trips=workspace_carrier_register_trip_query($table,$carrier,$from,$to);
            foreach ($trips as &$trip) $trip['values']=array_intersect_key($trip['values'],array_flip(['A','H','K','M']));
            unset($trip);
            json_response(['trips'=>array_values($trips)]);
        }
        json_response(match ($action) {
            'list'=>workspace_carrier_register_list(workspace_carrier_register_search_query())+
                ['carriers'=>array_values(workspace_carrier_register_carriers($table))],
            'details'=>workspace_carrier_register_details($table,$id),
            'diadoc'=>['documents'=>workspace_carrier_register_diadoc_options($id)],
            default=>throw new ApiError('not_found','Действие не найдено.',404),
        });
    }
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    if (isset($_FILES['document'])) json_response(workspace_carrier_register_upload($table,$_POST,$_FILES['document']));
    $body=wbody();
    $action=$body['action']??'';
    json_response(match ($action) {
        'create'=>workspace_carrier_register_create($table,$body),
        'sent','cancel'=>workspace_carrier_register_transition($table,$body,$action),
        'diadoc'=>workspace_carrier_register_attach_diadoc($table,$body),
        'compare'=>workspace_carrier_register_compare($table,$body),
        'post'=>workspace_carrier_register_post($table,$body),
        default=>throw new ApiError('not_found','Действие не найдено.',404),
    });
}
