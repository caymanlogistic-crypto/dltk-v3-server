<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCarrierRegisterTemplate.php';
require_once __DIR__.'/WorkspaceAnalytics.php';
require_once __DIR__.'/WorkspaceCarrierRegisterDocuments.php';
require_once __DIR__.'/WorkspaceCarrierRegisterReconciliation.php';
require_once __DIR__.'/WorkspaceCarrierInvoices.php';
require_once __DIR__.'/WorkspaceCarrierInvoicePreview.php';
require_once __DIR__.'/WorkspaceCarrierInvoicePayments.php';
require_once __DIR__.'/WorkspaceCarrierInvoiceDiadoc.php';
require_once __DIR__.'/WorkspaceCarrierInbox.php';

function workspace_carrier_registers_access(): array {
    workspace_role_matrix_require(workspace_carrier_invoices_view() ? 'trip.carrier-invoices' : 'trip.carrier-registers');
    $table=workspace_table('vyvoz');
    foreach (['F','H','S','Y'] as $letter) workspace_require('field',$letter,'view',$table['id']);
    return $table;
}

function workspace_carrier_register_grid(array $table,?string $invoiceBucket=null): array {
    $tab=workspace_carrier_register_tab();
    $showResponsible=$invoiceBucket==='carriers' && diadoc_rate_full_archive_allowed();
    $labels=match ($tab) {
        'incoming'=>['A'=>'Документ','B'=>'Дата в Диадоке','C'=>'Перевозчик','D'=>'Вид документа','E'=>'Возможный рейс','F'=>'Распознавание'],
        'invoices'=>['A'=>'Счёт','B'=>'Дата счёта','C'=>'Перевозчик','D'=>'Реестр','E'=>'Сумма','F'=>'Сверка','G'=>'Оплачено','H'=>'Остаток'],
        'adjustments'=>['A'=>'Счёт','B'=>'Перевозчик','C'=>'Сумма счёта','D'=>'Прежняя согласованная сумма',
            'E'=>'Новая принятая сумма','F'=>'Принял','G'=>'Дата и время','H'=>'Причина'],
        default=>['A'=>'Реестр','B'=>'Перевозчик','C'=>'Период','D'=>'Рейсов','E'=>'Сумма','F'=>'Статус','G'=>'Счёт'],
    };
    if ($invoiceBucket!==null) {
        $labels=['A'=>'Счёт','J'=>'УПД/Акт','K'=>'Реестр','L'=>'Сумма счёта','B'=>'Дата в Диадоке',
            'C'=>$invoiceBucket==='carriers' ? 'Перевозчик' : 'Поставщик','E'=>'ИНН поставщика'];
        if ($invoiceBucket==='unclassified') $labels['G']='Решение';
        if (in_array($invoiceBucket,DIADOC_INVOICE_OVERVIEW_TABS,true)) $labels['G']='Категория';
        if ($invoiceBucket==='carriers') {
            $labels['G']='Дата перевозки · контейнер';
            $labels['H']='Услуги по рейсам новой базы';
            if ($showResponsible) {
                $labels=array_slice($labels,0,6,true)+['I'=>'Ответственный менеджер']+array_slice($labels,6,null,true);
            }
        }
    }
    $columns=[];
    foreach ($labels as $letter=>$label) $columns[]=['letter'=>$letter,'label'=>$label];
    $slug=$invoiceBucket!==null ? 'diadoc-invoice-'.$invoiceBucket
        : match ($tab) {'incoming'=>'carrier-received-inbox','invoices'=>'carrier-invoices','adjustments'=>'carrier-invoice-adjustments',default=>'carrier-registers'};
    return ['id'=>$table['id'],'slug'=>$slug,'sourceTable'=>'vyvoz',
        'directoryKey'=>$slug,'title'=>$invoiceBucket!==null && in_array($invoiceBucket,DIADOC_INVOICE_OVERVIEW_TABS,true)
            ? DIADOC_INVOICE_CONNECTION_TABS[$invoiceBucket]
            : match ($tab) {'incoming'=>'Полученные счета','invoices'=>'Счета перевозчиков','adjustments'=>'Согласованные превышения',default=>'Реестры перевозчиков'},
        'columns'=>$columns]+($invoiceBucket!==null ? ['columnOrderVersion'=>5,
            'columnOrderAfter'=>['A'=>['J','K','L']]+($invoiceBucket==='carriers' ? ['G'=>['H']] : [])
                +($showResponsible ? ['C'=>['I']] : [])] : []);
}

function workspace_carrier_register_preferences(array $grid,?array $body=null): array {
    $preferences=workspace_preferences($grid,$body);
    if (str_starts_with($grid['slug'],'diadoc-invoice-')) {
        $widths=$preferences['layoutDefaults']['settings']['widths']??[];
        $preferences['layoutDefaults']['settings']['widths']=$widths+['J'=>175,'K'=>145,'L'=>188];
    }
    if ($grid['slug']==='diadoc-invoice-carriers') {
        $widths=$preferences['layoutDefaults']['settings']['widths']??[];
        $preferences['layoutDefaults']['settings']['widths']=$widths+['G'=>312,'H'=>228]
            +(in_array('I',array_column($grid['columns'],'letter'),true) ? ['I'=>208] : []);
    }
    return $preferences;
}

function workspace_carrier_register_tab(): string {
    return match ($_GET['tab']??null) {
        'incoming'=>'incoming','invoices'=>'invoices','registers'=>'registers','adjustments'=>'adjustments',
        default=>!workspace_carrier_invoices_view() || str_contains($_SERVER['REQUEST_URI']??'','carrier-registers')
            || (!isset($_GET['id']) && !isset($_GET['diadoc'])
                && workspace_carrier_invoice_can_prepare() && !workspace_role_matrix_can('trip.carrier-invoice-review'))
            ? 'registers' : 'invoices',
    };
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
    $profiles=workspace_carrier_invoices_view() ? array_column(
        wquery('SELECT carrier_id,uses_register FROM carrier_invoice_profiles')->fetchAll(),'uses_register','carrier_id') : [];
    $result=[];
    foreach (wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? AND active=TRUE ORDER BY name,id',[$link['id']]) as $carrier) {
        $id=(int)$carrier['id'];
        $result[$id]=['id'=>$id,'name'=>$carrier['name'],'logist'=>(int)($logists[$id]??0),'usesRegister'=>!empty($profiles[$id])];
    }
    return $result;
}

function workspace_carrier_register_preparation_carriers(array $table): array {
    $carriers=workspace_carrier_register_carriers($table);
    if (!workspace_carrier_invoices_view()) return $carriers;
    if (!workspace_carrier_invoice_can_prepare()) return [];
    return array_filter($carriers,
        static fn(array $carrier): bool=>$carrier['usesRegister'] && $carrier['logist']);
}

function workspace_carrier_register_trip_scope(array $raw,array $carrier): bool {
    if (workspace_carrier_invoices_view() && (workspace_carrier_invoice_can_prepare() ||
        (workspace_role_matrix_can('trip.carrier-invoice-review') && $carrier['logist']===(int)workspace_current_user()['id']))) return true;
    $roles=workspace_current_role_codes();
    if (array_intersect($roles,['superadmin','admin','directory_senior_logist'])) return true;
    $assigned=(int)($raw['tripLogistAccountId']??0) ?: $carrier['logist'];
    return $assigned===(int)workspace_current_user()['id'];
}

function workspace_carrier_register_trip_query(array $table,array $carrier,string $from,string $to,?array $selected=null,
    ?array $containers=null,?string $search=null): array {
    return workspace_carrier_register_trip_groups($table,[$carrier['id']=>$carrier],$from,$to,$selected,$containers,$search)[$carrier['id']]??[];
}

function workspace_carrier_register_trip_groups(array $table,array $carriers,string $from,string $to,?array $selected=null,
    ?array $containers=null,?string $search=null): array {
    if (!$carriers || $selected===[]) return [];
    $profiles=implode(',',array_fill(0,count($carriers),'?'));
    $condition=$selected===null ? '' : ' AND r.id IN ('.implode(',',array_fill(0,count($selected),'?')).')';
    $records=wquery("SELECT r.id,r.row_num,r.values_json,carrier.id AS carrier_id FROM records r
        LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
        LEFT JOIN carrier_trip_register_trips registered ON registered.record_id=r.id
        JOIN catalog_entries carrier ON carrier.id IN ($profiles) AND (ref.entry_id=carrier.id OR
            (ref.entry_id IS NULL AND LOWER(TRIM(r.values_json->>'$.S'))=LOWER(carrier.name) COLLATE utf8mb4_bin))
        WHERE r.table_id=? AND r.row_num>1 AND r.archived=FALSE AND ".workspace_archive_row_visible()."
            AND registered.record_id IS NULL".$condition.
            ' ORDER BY r.id'.($selected===null ? '' : ' FOR UPDATE OF r, ref, registered'),
        [...array_keys($carriers),$table['id'],...($selected??[])])->fetchAll();
    $indexed=[];
    foreach ($records as $record) {
        $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $date=workspace_carrier_register_date($raw['F']??null);
        $container=workspace_carrier_register_container($raw['H']??null);
        if ($containers!==null && !isset($containers[$container])) continue;
        if ($search!==null && !(ctype_digit($search) && (int)$search===(int)$record['row_num'])
            && (strlen($search)<4 || !str_contains($container,$search))) continue;
        $carrierId=(int)$record['carrier_id'];
        if ($date && $date>=$from && $date<=$to && workspace_carrier_register_trip_scope($raw,$carriers[$carrierId])) {
            $number=(int)$record['row_num'];
            $indexed[$number]??=['id'=>(int)$record['id'],'date'=>$date,'carriers'=>[]];
            $indexed[$number]['carriers'][]=$carrierId;
        }
    }
    if ($search!==null) $indexed=array_slice($indexed,0,50,true);
    $result=[];
    $fields=array_fill_keys(['A','E','F','G','H','I','J','K','M','O','P','S','W','Y','CW','CX','DL','DM'],true);
    foreach (array_chunk(array_keys($indexed),200) as $numbers) {
        foreach (vitrine_data($numbers,false,$fields,$table,false)['rows'] as $row) {
            $values=$row['values'];
            $expected=workspace_trip_amount_minor($values['Y']??null);
            if ($expected===null || $expected<=0 || trim((string)($values['H']??''))==='' ||
                preg_match('/отмен/ui',(string)($values['A']??'')) || trim((string)($values['CW']??''))!==''
                || trim((string)($values['CX']??''))!=='') continue;
            ['carriers'=>$eligible,'id'=>$id,'date'=>$date]=$indexed[$row['rowIndex']];
            foreach ($eligible as $carrierId) {
                $result[$carrierId][$id]=['id'=>$id,'date'=>$date,'row'=>$row['rowIndex'],'values'=>$values,'rate'=>$expected];
            }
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
    [$layout,$entries]=workspace_carrier_register_report_layout($table);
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
    if (workspace_carrier_invoices_view()) workspace_carrier_invoice_require_preparation($carrier);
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
        if (workspace_carrier_invoices_view() && empty(workspace_carrier_invoice_profile($carrier['id'],true)['uses_register'])) {
            throw new ApiError('carrier_register_policy','Перевозчик не работает по нашему реестру.',409);
        }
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
    $owned=$record && (int)$record['created_by']===(int)workspace_current_user()['id'];
    $authorized=$owned || workspace_carrier_register_manage_all();
    if ($record && workspace_carrier_invoices_view()) {
        $authorized=workspace_carrier_register_manage_all() || workspace_carrier_invoice_can_adjust()
            || ($owned && (!(int)$record['carrier_id']
                || (workspace_carrier_invoice_can_prepare() && !workspace_carrier_invoice_intake($id))))
            || workspace_carrier_invoice_can_review(workspace_table('vyvoz'),$record);
    }
    if (!$record || !$authorized) {
        throw new ApiError('not_found','Реестр не найден.',404);
    }
    return $record;
}

function workspace_carrier_register_details(array $table,int $id): array {
    $register=workspace_carrier_register_read($id);
    $snapshot=json_decode($register['snapshot'],true,512,JSON_THROW_ON_ERROR);
    $review=$register['review']===null ? null : json_decode($register['review'],true,512,JSON_THROW_ON_ERROR);
    if ($review && !workspace_can('field','Z','view',$table['id'])) unset($review['margins']);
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
    $data=['id'=>$id,'number'=>workspace_carrier_register_number($id),'carrier'=>$register['carrier_name'],
        'status'=>$register['status'],'revision'=>(int)$register['revision'],'from'=>$register['date_from'],'to'=>$register['date_to'],
        'sentAt'=>$register['sent_at'],'receivedAt'=>$register['received_at'],'postedAt'=>$register['posted_at'],
        'snapshot'=>$snapshot,'review'=>$review,'files'=>$files,'canPost'=>$canPost];
    if (!workspace_carrier_invoices_view()) return $data;
    $invoice=workspace_carrier_invoice_info($id);
    $standalone=workspace_carrier_invoice_intake($id);
    $canReview=workspace_carrier_invoice_can_review($table,$register);
    return array_replace($data,[
        'invoice'=>$invoice ? ['number'=>$invoice['invoice_number'],'date'=>$invoice['invoice_date'],'total'=>(int)$invoice['total_minor']] : null,
        'preview'=>!$review && !in_array($register['status'],['posted','cancelled'],true)
            ? workspace_carrier_invoice_preview($table,$register,$snapshot,$files,$invoice,$standalone,$canReview) : null,
        'standalone'=>$standalone,
        'carrierId'=>(int)$register['carrier_id'],
        'canAssign'=>false,
        'canCompareSnapshot'=>false,
        'canPrepare'=>false,
        'canReview'=>false,
        'canPost'=>false,
        'requiresCurrentReview'=>$review && (!$invoice || empty($review['tripRevisions'])),
        'canAdjust'=>false,
        'acceptedWithAdjustment'=>$register['status']==='posted'
            && (bool)wquery('SELECT 1 FROM carrier_invoice_adjustments WHERE register_id=?',[$id])->fetchColumn(),
        'canSeePayments'=>workspace_role_matrix_can('trip.carrier-invoice-payments'),
    ]);
}

function workspace_carrier_register_search_query(): string {
    $query=$_GET['q']??null;
    return is_string($query) ? mb_substr(trim($query),0,160) : '';
}

function workspace_carrier_register_list(string $query): array {
    $conditions=[];
    $parameters=[];
    $invoices=workspace_carrier_invoices_view();
    $invoiceList=$invoices && workspace_carrier_register_tab()==='invoices';
    if (!workspace_carrier_register_manage_all() && (!$invoices || !workspace_carrier_invoice_can_adjust())) {
        $owner=[$invoices ? '(r.created_by=? AND (r.carrier_id=0'.
            (workspace_carrier_invoice_can_prepare() ? ' OR n.register_id IS NULL' : '').'))' : 'r.created_by=?'];
        $parameters[]=(int)workspace_current_user()['id'];
        if ($invoices && workspace_role_matrix_can('trip.carrier-invoice-review')) {
            $user=(int)workspace_current_user()['id'];
            $carriers=array_filter(workspace_carrier_register_carriers(workspace_table('vyvoz')),
                static fn(array $carrier): bool=>$carrier['logist']===$user);
            if ($carriers) {
                $owner[]='r.carrier_id IN ('.implode(',',array_fill(0,count($carriers),'?')).')';
                array_push($parameters,...array_keys($carriers));
            }
        }
        $conditions[]='('.implode(' OR ',$owner).')';
    }
    if ($invoiceList) $conditions[]="(i.register_id IS NOT NULL OR JSON_EXTRACT(r.review,'$.invoice') IS NOT NULL
        OR (n.register_id IS NOT NULL AND r.status<>'cancelled'))";
    if ($invoices) $conditions[]='NOT EXISTS(SELECT 1 FROM carrier_invoice_aliases z WHERE z.source_id=r.id)';
    if ($invoices && !$invoiceList) $conditions[]='n.register_id IS NULL';
    if (preg_match('/^(?:рп|rp)\s*[-–—]?\s*([0-9]{6,})$/uiD',$query,$exact)) {
        $conditions[]='CAST(r.id AS CHAR)=?';
        $parameters[]=ltrim($exact[1],'0');
    } elseif ($query!=='') {
        $pattern='%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $patterns=["LOWER(r.carrier_name) LIKE LOWER(?) ESCAPE '!'"];
        $parameters[]=$pattern;
        if ($invoices) {
            $patterns[]="LOWER(COALESCE(i.invoice_number,JSON_UNQUOTE(JSON_EXTRACT(r.review,'$.invoice')))) LIKE LOWER(?) ESCAPE '!'";
            $parameters[]=$pattern;
        }
        $number=preg_replace('/^(?:рп|rp)\s*[-–—]?\s*/ui','',$query);
        if (is_string($number) && preg_match('/^[0-9]+$/D',$number)) {
            $patterns[]="LPAD(CAST(r.id AS CHAR),GREATEST(6,CHAR_LENGTH(CAST(r.id AS CHAR))),'0') LIKE ?";
            $parameters[]='%'.$number.'%';
        }
        $conditions[]='('.implode(' OR ',$patterns).')';
    }
    $where=$conditions ? ' WHERE '.implode(' AND ',$conditions) : '';
    $records=wquery('SELECT r.id,r.carrier_name,r.status,r.date_from,r.date_to,r.created_at'.
        ($invoices ? ',r.snapshot,r.review,i.invoice_number,i.invoice_date,i.total_minor,n.register_id IS NOT NULL AS standalone,
            EXISTS(SELECT 1 FROM carrier_invoice_adjustments aa WHERE aa.register_id=r.id) AS adjusted,
            (SELECT COALESCE(SUM(a.amount_minor),0) FROM carrier_invoice_allocations a
                JOIN onec_data_records p ON p.resource=\'debits\' AND p.record_key=a.payment_key
                AND p.source_present=TRUE AND p.payload_hash=a.payment_hash WHERE a.register_id=r.id) AS paid_minor' : '').
        ' FROM carrier_trip_registers r'.($invoices ? ' LEFT JOIN carrier_register_invoices i ON i.register_id=r.id
            LEFT JOIN carrier_invoice_intake n ON n.register_id=r.id' : '').
        $where.' ORDER BY r.id DESC LIMIT 201',$parameters)->fetchAll();
    $hasMore=count($records)>200;
    if ($hasMore) array_pop($records);
    foreach ($records as &$record) {
        $record['number']=workspace_carrier_register_number((int)$record['id']);
        if (!$invoices) continue;
        $snapshot=json_decode($record['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $review=$record['review'] ? json_decode($record['review'],true,512,JSON_THROW_ON_ERROR) : [];
        $record['tripCount']=count($snapshot['trips']);
        $record['registerAmount']=array_sum(array_map(static fn(array $trip): int=>
            $trip['rate']+$trip['idle']+$trip['overweight'],$snapshot['trips']));
        $record['invoice_number']??=$review['invoice']??null;
        $record['invoice_date']??=$review['invoiceDate']??null;
        $record['total_minor']??=$review['total']??null;
        if (!workspace_role_matrix_can('trip.carrier-invoice-payments')) unset($record['paid_minor']);
        unset($record['snapshot'],$record['review']);
    }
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
        if (workspace_carrier_invoices_view() && (!workspace_carrier_invoice_can_prepare()
            || (!workspace_carrier_register_manage_all() && (int)$register['created_by']!==(int)workspace_current_user()['id']))) {
            throw new ApiError('forbidden','Изменить статус может автор реестра.',403);
        }
        $id=(int)$register['id'];
        if ($action==='sent' && $register['status']==='prepared') {
            wquery("UPDATE carrier_trip_registers SET status='sent',sent_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE id=?",[$id]);
            workspace_carrier_register_audit($table,$id,'Отправлен');
        } elseif ($action==='cancel') {
            wquery("UPDATE carrier_trip_registers SET status='cancelled',revision=revision+1 WHERE id=?",[$id]);
            wquery('DELETE FROM carrier_trip_register_trips WHERE register_id=?',[$id]);
            if (workspace_carrier_invoices_view()) {
                wquery('UPDATE carrier_register_invoices SET identity_hash=? WHERE register_id=?',
                    [hash('sha256','cancelled:'.$id),$id]);
            }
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
        if ($action==='trip-counts') {
            workspace_role_matrix_require('trip.carrier-invoice-prepare');
            [$from,$to]=workspace_carrier_register_range($_GET);
            $carriers=workspace_carrier_register_preparation_carriers($table);
            $counts=array_replace(array_fill_keys(array_keys($carriers),0),
                array_map('count',workspace_carrier_register_trip_groups($table,$carriers,$from,$to)));
            json_response(['counts'=>(object)$counts]);
        }
        if ($action==='trips') {
            [$from,$to]=workspace_carrier_register_range($_GET);
            $carrier=workspace_carrier_register_carrier($table,$_GET['carrier']??null);
            if (workspace_carrier_invoices_view()) workspace_carrier_invoice_require_preparation($carrier);
            $trips=workspace_carrier_register_trip_query($table,$carrier,$from,$to);
            foreach ($trips as &$trip) $trip['values']=array_intersect_key($trip['values'],array_flip(['A','H','K','M']));
            unset($trip);
            json_response(['trips'=>array_values($trips)]);
        }
        json_response(match ($action) {
            'list'=>workspace_carrier_register_list(workspace_carrier_register_search_query())+
                ['carriers'=>array_values(workspace_carrier_register_preparation_carriers($table)),
                    'invoiceCarriers'=>workspace_role_matrix_can('trip.carrier-invoice-review') ? array_values(array_filter(
                        workspace_carrier_register_carriers($table),static fn(array $carrier): bool=>workspace_carrier_register_manage_all()
                            || $carrier['logist']===(int)workspace_current_user()['id'])) : []],
            'details'=>workspace_carrier_register_details($table,(int)(wquery(
                'SELECT register_id FROM carrier_invoice_aliases WHERE source_id=?',[$id])->fetchColumn()?:$id)),
            'diadoc'=>['documents'=>workspace_carrier_register_diadoc_options($id)],
            'adjustments'=>workspace_carrier_invoice_adjustments($id ?: null),
            'payments'=>workspace_carrier_payment_rows($id),
            'manual-trips'=>['trips'=>workspace_carrier_invoice_search_manual_trips($table,$id,workspace_carrier_register_search_query())],
            'diadoc-notices'=>['notices'=>workspace_carrier_invoice_diadoc_notices($table)],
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
        'save-header'=>workspace_carrier_invoices_view() ? workspace_carrier_invoice_save_header($table,$body) :
            throw new ApiError('not_found','Действие не найдено.',404),
        'assign-intake'=>workspace_carrier_invoice_assign_intake($table,$body),
        'open-diadoc-invoice'=>workspace_carrier_invoice_diadoc_open($table,$body),
        'accept-adjustment'=>workspace_carrier_register_post($table,$body,true),
        'allocate-payment'=>workspace_carrier_payment_allocate($body),
        'auto-payment'=>workspace_carrier_payment_allocate($body,true),
        default=>throw new ApiError('not_found','Действие не найдено.',404),
    });
}
