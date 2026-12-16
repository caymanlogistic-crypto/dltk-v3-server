<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceTripDates.php';
require_once __DIR__.'/WorkspaceInternationalAccess.php';

function workspace_history_field_visible(array $event,string $field): bool {
    static $columns=[];
    $slug=$event['table_slug'];
    $tableId=(int)$event['table_id'];
    $columns[$tableId]??=array_column(workspace_table($slug)['columns'],null,'letter');
    if ($slug==='vyvoz' && $field==='R' && !workspace_fleet_trip_documents_can_view($tableId)) return false;
    return workspace_vitrine_field_visible($columns[$tableId][$field]??['letter'=>$field],$tableId);
}

function workspace_history_trip_date_hidden(array $event): bool {
    $dateField=workspace_vitrine_order_date_field($event['table_slug']??null);
    return $dateField!==null && !workspace_history_field_visible($event,$dateField);
}

function workspace_history_dated_draft(mixed $value): bool {
    return (is_int($value) || (is_string($value) && preg_match('/^-\d{9,15}$/D',$value)))
        && workspace_trip_day_draft_date((int)$value)!==null;
}

function workspace_history_row_values(array $event,mixed $value,?bool $hideTripDate=null): mixed {
    if (!is_array($value)) return $value;
    $hideTripDate??=workspace_history_trip_date_hidden($event);
    foreach ($value as $key=>$child) {
        if ($hideTripDate && (in_array($key,['date','day','slots','tripClipboardDay'],true)
            || ($key==='draft' && !(is_int($child) && workspace_trip_is_general_draft($child)))
            || (in_array($key,['row','target'],true) && workspace_history_dated_draft($child)))) {
            unset($value[$key]);
        } elseif (is_string($key) && preg_match('/^[A-Z]{1,3}[0-9]?$/D',$key)
            && !workspace_history_field_visible($event,$key)) {
            unset($value[$key]);
        } elseif ($hideTripDate && $key==='rows' && is_array($child) && array_is_list($child)) {
            $value[$key]=array_values(array_filter($child,static fn(mixed $row): bool=>!workspace_history_dated_draft($row)));
        } elseif (is_array($child)) {
            $value[$key]=workspace_history_row_values($event,$child,$hideTripDate);
        }
    }
    return $value;
}

function workspace_history_entry_catalog(int $entryId): int {
    static $catalogByEntry=[];
    return $catalogByEntry[$entryId]??=(int)wquery('SELECT catalog_id FROM catalog_entries WHERE id=?',[$entryId])->fetchColumn();
}

function workspace_history_order_source_visible(array $source): bool {
    $directory=$source['directory']??'';
    $id=$source['catalogId']??null;
    if (in_array($directory,['entries','clients','flight-statuses','terminal-discounts'],true)) {
        if (!is_int($id) || $id<1) return false;
        $catalog=wquery('SELECT kind FROM catalogs WHERE id=?',[$id])->fetchColumn();
        if (!is_string($catalog)) return false;
        if ($directory==='clients' && $catalog!=='clients') return false;
        if ($directory==='flight-statuses' && !workspace_role_matrix_can('status.trips')) return false;
        if ($directory==='entries' && $catalog==='terminals-main' && !workspace_role_matrix_can('terminal.main')) return false;
        if ($directory==='terminal-discounts' && ($catalog!=='terminals-main'
            || !workspace_role_matrix_can('terminal.discounts'))) return false;
        $tableId=$source['tableId']??null;
        return ($tableId===null || (is_int($tableId) && workspace_can('table',(string)$tableId,'view',$tableId)))
            && workspace_catalog_directory_available($catalog)
            && workspace_can('catalog',(string)$id,'view',$tableId);
    }
    if ($directory==='roles') return workspace_can('system','roles','view');
    if (!is_string($directory) || workspace_role_matrix_status($directory)===null) return false;
    return workspace_history_status_source_visible($directory);
}

function workspace_history_status_source_visible(string $directory): bool {
    try {
        workspace_order_status_require($directory,'view');
        return true;
    } catch (ApiError $error) {
        if (!in_array($error->httpStatus,[403,404],true)) throw $error;
        return false;
    }
}

function workspace_history_unscoped_catalog_visible(): bool {
    static $visible=null;
    if ($visible!==null) return $visible;
    foreach (workspace_role_matrix_rows()['menu'] as $group) foreach (array_keys($group) as $permission) {
        if (preg_match('/^(catalog|terminal|status)\./D',$permission)
            && !workspace_role_matrix_can($permission)) return $visible=false;
    }
    if (!workspace_can('system','roles','view')) return $visible=false;
    foreach (workspace_access_rules(workspace_current_user()['id']) as $rule) {
        if ($rule['effect']==='deny' && in_array($rule['action'],['*','view'],true)
            && in_array($rule['resource_type'],['catalog','system','field','table','*'],true)) return $visible=false;
    }
    return $visible=true;
}

function workspace_history_catalog_visible(array $event,mixed $before,mixed $after): bool {
    $label=$event['column_label']??'';
    if ($event['category']==='catalog-order') {
        if (is_array($after['_historySource']??null)) return workspace_history_order_source_visible($after['_historySource']);
        if ($event['action']==='reorder' && $label==='Порядок строк справочника') return workspace_history_unscoped_catalog_visible();
    }
    $terminalPermission = $event['category']==='management' || $event['category']==='catalog-order'
        ? match ($label) {
            'Тарифы терминалов'=>'terminal.tariffs',
            'Скидка на терминальную обработку','Снятие скидки на терминальную обработку',
            'Отмена запланированной скидки','Порядок строк скидок'=>'terminal.discounts',
            default=>null,
        } : null;
    if ($terminalPermission===null && !in_array($event['category'],['catalog','catalog-order'],true)) return true;
    if ($terminalPermission!==null && !workspace_role_matrix_can($terminalPermission)) return false;

    $values=array_filter([$before,$after],'is_array');
    // A user-defined catalog can have the same title as a virtual status directory.
    $hasCatalogPayload=(bool)array_filter($values,static fn(array $value): bool=>
        is_int($value['_historyCatalogId']??null) || (is_int($value['id']??null) && is_string($value['name']??null)));
    $statusDirectories=['Статусы клиентов'=>'client-order-statuses']
        +array_column(workspace_trip_field_status_directories(),'directory','title');
    if ($event['category']==='catalog' && !$hasCatalogPayload && isset($statusDirectories[$label])) {
        return workspace_history_status_source_visible($statusDirectories[$label]);
    }

    $kind=match ($label) {
        'Менеджеры клиента'=>'clients',
        'Контакты точки выгрузки'=>'unload-points',
        'Документы водителя'=>'fleet-drivers',
        'Транспорт перевозчика'=>'carriers',
        default=>null,
    };
    static $catalogs=[];
    if ($catalogs===[]) {
        $catalogs=[0=>null]+array_column(wquery('SELECT id,title,kind FROM catalogs')->fetchAll(),null,'id');
    }
    $ids=[];
    foreach ($values as $value) {
        $explicitId=$value['_historyCatalogId']??$value['catalogId']??null;
        if (is_int($explicitId)) {
            if (!isset($catalogs[$explicitId])) return false;
            $ids[$explicitId]=true;
        }
        if ($terminalPermission!==null && ctype_digit((string)($value['terminalId']??''))) {
            $catalog=workspace_history_entry_catalog((int)$value['terminalId']);
            if (($catalogs[$catalog]['kind']??null)==='terminals-main') $ids[$catalog]=true;
        }
        $entryId=$value['id']??$value['driverId']??$value['carrierId']??null;
        if (is_int($entryId) && $terminalPermission===null) {
            $catalog=$label==='Справочник' && $event['action']==='create' ? $entryId : workspace_history_entry_catalog($entryId);
            if (isset($catalogs[$catalog]) && ($kind===null || $catalogs[$catalog]['kind']===$kind)) $ids[$catalog]=true;
        }
    }
    if ($terminalPermission!==null && !$ids) {
        // Legacy discount records sometimes store a terminal alias without a catalog identifier.
        foreach ($catalogs as $id=>$catalog) if (($catalog['kind']??null)==='terminals-main') $ids[$id]=true;
        if (!$ids) return false;
    }
    if ($ids===[]) {
        if (!workspace_history_unscoped_catalog_visible()) return false;
        foreach ($catalogs as $id=>$catalog) {
            if ($catalog && (($kind!==null && $catalog['kind']===$kind) || $catalog['title']===$label
                || workspace_catalog_display_title($catalog['kind'],$catalog['title'])===$label)) $ids[$id]=true;
        }
    }
    foreach (array_keys($ids) as $id) {
        $catalog=$catalogs[$id]??null;
        if ($catalog && (($terminalPermission!==null && $catalog['kind']!=='terminals-main')
            || !workspace_catalog_directory_available($catalog['kind'])
            || !workspace_can('catalog',(string)$id,'view',$event['table_id'] ? (int)$event['table_id'] : null))) return false;
    }
    if ($ids) return true;
    if ($kind!==null && !workspace_catalog_directory_available($kind)) return false;
    return workspace_history_unscoped_catalog_visible();
}

function workspace_history_catalog_requisites(mixed $value): mixed {
    if (isset($value['carrierDetails']['kpp']) && !workspace_role_matrix_can('trip.etrn')) {
        unset($value['carrierDetails']['kpp']);
    }
    return $value;
}

function workspace_history_diadoc_posting_details_visible(array $event,mixed $before,mixed $after): bool {
    $lines=$after['lines']??null;
    if ($event['table_slug']!=='vyvoz' || !$event['table_id'] || $before!==null || !is_array($lines) || !$lines) return false;
    $fields=[];
    foreach ($lines as $line) {
        $key=$line['key']??null;
        $columns=match (true) {
            $key==='transport'=>['CW','CX','Y'],
            $key==='idle'=>['DL','DM'],
            in_array($key,['BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true)=>['DA','DB',$key],
            default=>[],
        };
        if (!$columns) return false;
        $fields+=array_fill_keys($columns,true);
    }
    foreach (array_keys($fields) as $field) {
        if (!workspace_history_field_visible($event,$field) || (in_array($field,[...WORKSPACE_TRIP_INVOICE_COLUMNS,'Y'],true)
            && !workspace_trip_invoice_field_allowed($field,'view',(int)$event['table_id']))) return false;
    }
    return true;
}

function workspace_history_diadoc_posting_values(array $event,mixed $before,mixed $after): array {
    if ($event['category']!=='diadoc-rate-posting' || $event['field_key']!==null
        || workspace_history_diadoc_posting_details_visible($event,$before,$after)) return [$before,$after];

    // A summary is indivisible for a viewer who cannot read every corresponding field.
    $summary=['result'=>'posted'];
    if (is_int($after['document']??null) && $after['document']>0) $summary['document']=$after['document'];
    if (($after['serviceActor']??null)==='diadoc-carrier-autopost') $summary['serviceActor']=$after['serviceActor'];
    return [null,$summary];
}

function workspace_history_event(array $r,bool $fleetDocuments,bool $perService=false): ?array {
    if($r['table_id']&&!workspace_can('table',(string)$r['table_id'],'view',(int)$r['table_id']))return null;
    if ($r['category']==='client_invoice' && in_array($r['action'],['save_trip_invoice_draft',
        'refresh_trip_invoice_requisites','trip_invoice_onec','trip_invoice_diadoc',
        'rollback_trip_invoice_onec','rollback_trip_invoice_diadoc'],true)
        && !workspace_role_matrix_can('trip.billing.view')) return null;
    if ($r['category']==='trip-etrn-issuer' && (!workspace_role_matrix_can('trip.etrn')
        || !workspace_history_field_visible($r,'AA') || !workspace_history_field_visible($r,'DX'))) return null;
    if ($r['field_key'] !== null && $r['table_id'] && !workspace_history_field_visible($r,$r['field_key'])) return null;
    if ($r['table_slug']==='vyvoz') {
        if ($r['field_key']==='A' && !workspace_can('field','A','view',(int)$r['table_id'])) return null;
        if (in_array($r['field_key'],[...WORKSPACE_TRIP_INVOICE_COLUMNS,'X','Y'],true) &&
            !workspace_trip_invoice_field_allowed($r['field_key'],'view',(int)$r['table_id'])) return null;
        $serviceFields=match ($r['category']) {
            'terminal-services'=>$perService ? ['BL'] : ['BL',...WORKSPACE_TRIP_SERVICE_FIELDS],
            'terminal-service-commission','terminal-service-client-price'=>['BL','BK'],
            'terminal-storage-terminal','terminal-storage-client'=>['BL',...WORKSPACE_TRIP_STORAGE_FIELDS,...WORKSPACE_TRIP_STORAGE_INPUTS],
            default=>array_intersect([$r['field_key']],[...WORKSPACE_TRIP_SERVICE_FIELDS,...array_keys(WORKSPACE_TRIP_STORAGE_DATES)]),
        };
        foreach ($serviceFields as $field) {
            if (!workspace_can('field',$field,'view',(int)$r['table_id'])) {
                $r['before_value']=$r['after_value']=null;
                break;
            }
        }
        if (in_array($r['category'],['terminal-service-commission','terminal-service-client-price'],true) && $r['before_value']!==null) {
            require_once __DIR__.'/WorkspaceTripServices.php';
            if (workspace_trip_storage_client_catalog((int)$r['table_id'])===null) {
                $r['before_value']=$r['after_value']=null;
            }
        }
        if (in_array($r['category'],['terminal-storage-terminal','terminal-storage-client'],true) && $r['before_value']!==null) {
            require_once __DIR__.'/WorkspaceTripServices.php';
            $tableId=(int)$r['table_id'];
            $terminalCatalog=vitrine_catalog_links(['id'=>$tableId,'slug'=>'vyvoz'])['E']['id']??null;
            if ($terminalCatalog===null || !workspace_can('catalog',(string)$terminalCatalog,'view',$tableId)
                || ($r['category']==='terminal-storage-client' && workspace_trip_storage_client_catalog($tableId)===null)) {
                $r['before_value']=$r['after_value']=null;
            }
        }
    }
    if ($fleetDocuments && $r['table_slug']==='vyvoz' && $r['field_key']==='R'
        && !workspace_fleet_trip_documents_can_view((int)$r['table_id'])) {
        $r['before_value']=$r['after_value']=null;
    }
    $before=workspace_history_catalog_requisites(json_decode($r['before_value']??'null',true));
    $after=workspace_history_catalog_requisites(json_decode($r['after_value']??'null',true));
    if (!workspace_history_catalog_visible($r,$before,$after)) return null;
    [$before,$after]=workspace_history_diadoc_posting_values($r,$before,$after);
    if ($r['category']==='catalog-order' && is_array($after['_historySource']??null)
        && $r['column_label']==='Порядок строк справочника') {
        $after=$after['position'];
    }
    if (is_array($before)) unset($before['_historyCatalogId'],$before['_historySource']);
    if (is_array($after)) unset($after['_historyCatalogId'],$after['_historySource']);
    if ($r['table_id'] && $r['field_key']===null && $r['category']==='row') {
        $hideTripDate=workspace_history_trip_date_hidden($r);
        $before=workspace_history_row_values($r,$before,$hideTripDate);
        $after=workspace_history_row_values($r,$after,$hideTripDate);
        if ($hideTripDate && workspace_history_dated_draft($r['row_num'])) $r['row_num']=null;
    }
    return ['id'=>(int)$r['id'],'createdAt'=>utc_iso($r['created_at']),'actorName'=>$r['actor_name'],'actorId'=>$r['actor_id'],'tableTitle'=>$r['table_title']??'Система / справочники','rowNumber'=>$r['row_num'],'recordId'=>$r['record_id'],'columnLabel'=>$r['column_label'],'column'=>$r['field_key'],'beforeValue'=>$before,'afterValue'=>$after,'action'=>$r['action'],'category'=>$r['category'],'operationId'=>$r['operation_id']];
}
