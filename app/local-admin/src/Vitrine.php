<?php
declare(strict_types=1);

require_once __DIR__.'/Format.php';
require_once __DIR__.'/VitrineClipboard.php';

require_once __DIR__.'/WorkspaceVitrine.php';
require_once __DIR__.'/WorkspaceVitrineTripCopy.php';
require_once __DIR__.'/VitrineRange.php';
require_once __DIR__.'/WorkspaceVitrineQuickCatalog.php';
require_once __DIR__.'/WorkspaceDirectoryExcel.php';
require_once __DIR__.'/WorkspaceClientCatalogGrid.php';
require_once __DIR__.'/IntegrationOnec.php';

function vitrine_column_class(array $column): string {
    if (!empty($column['alignRight'])) return ' registry-ui-number';
    return mb_strtolower(trim($column['label']))==='время' ? ' vitrine-time-column' : '';
}

function vitrine_statuses_endpoint(): never {
    $key = 'workspace';
    if ($_SERVER['REQUEST_METHOD'] === 'GET') json_response(vitrine_store(['action'=>'statuses_list','source'=>$key]));
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError('method','Метод не поддерживается.',405);
    $body = json_decode((string)file_get_contents('php://input',false,null,0,4096),true);
    if (!is_array($body) || !array_key_exists('id',$body) || ($body['id'] !== null && (!is_int($body['id']) || $body['id']<1)) || !is_int($body['revision']??null) || $body['revision']<0 || !is_string($body['name']??null) || mb_strlen($body['name'])>100 || trim($body['name'])==='' || preg_match('/[\x00-\x1F\x7F]/u',$body['name']) || !is_string($body['color']??null)) throw new ApiError('invalid_status','Укажите название до 100 символов и цвет из палитры.');
    json_response(vitrine_store(['action'=>'status_save','source'=>$key,'id'=>$body['id'],'name'=>$body['name'],'color'=>$body['color'],'revision'=>$body['revision']]));
}

function vitrine_edit_row_ids(array $body): array {
    $ids = [$body['row']];
    $sourceRow = $body['paste']['source']['row'] ?? null;
    if (is_int($sourceRow)) $ids[] = $sourceRow;
    return array_values(array_unique($ids));
}

function vitrine_apply_trip_view(array $data,?array $ezzTrips=null): array {
    $data['table']=workspace_trip_view_grid($data['table']);
    if ($data['table']['slug']==='vyvoz') {
        $data['columns']=workspace_trip_view_columns($data['columns'],$data['table']['tripView']??'');
        if (($data['table']['tripView']??null)==='etrn') {
            $data['columns']=array_values(array_filter($data['columns'],static fn(array $column): bool=>
                ($column['letter']!=='EZS' || $data['table']['ezzInEtrn'])
                && workspace_vitrine_field_visible($column,$data['table']['id'])));
            $data=workspace_trip_etrn_rows($data);
            if ($data['table']['ezzInEtrn']) $data=workspace_ezz_project_grid($data,$ezzTrips,inline:true);
        } elseif (($data['table']['tripView']??null)==='ezz') $data=workspace_ezz_project_grid($data,$ezzTrips);
        elseif (!empty($data['table']['ezzInMain'])) {
            $data['columns']=workspace_ezz_main_columns($data['columns']);
            $data=workspace_ezz_project_grid($data,inline:true);
        }
    }
    return $data;
}

function vitrine_rows_endpoint(): never {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new ApiError('method','Доступен только просмотр.',405);
    if (($_GET['tripView']??null)==='ezz' && ($_GET['table']??null)==='vyvoz') {
        workspace_ezz_require(workspace_table('vyvoz'),($_GET['archive']??null)==='1');
        $extras=['statusOptions','quickOptions','tripTransportRow','tripServices','tripCharge','tripDriver',
            'tripClientCopy','fleetDocuments','expenseVat','tripStorage','excelColumns'];
        if (array_intersect_key($_GET,array_fill_keys($extras,true))) {
            throw new ApiError('ezz_grid_only','Запрос относится к другому виду Автовывоза.',404);
        }
    }
    if (isset($_GET['statusOptions'])) vitrine_field_status_options_endpoint();
    if (isset($_GET['quickOptions'])) vitrine_quick_catalog_options();
    if (isset($_GET['tripTransportRow'])) {
        $row=filter_var($_GET['tripTransportRow'],FILTER_VALIDATE_INT);
        if ($row===false || ($_GET['archive']??'')==='1' || vitrine_directory_requested()!==null) {
            throw new ApiError('invalid_rows','Выберите один активный рейс.');
        }
        header('Cache-Control: no-store');
        json_response(workspace_trip_transport_read($row));
    }
    $value = $_GET['ids'] ?? '';
    if (!is_string($value) || !preg_match('/^\d+(?:,\d+){0,99}$/D',$value)) throw new ApiError('invalid_rows','Запрашивайте от 1 до 100 строк.');
    $ids = array_map('intval',explode(',',$value));
    $directory = vitrine_directory_requested();
    if (isset($_GET['quickCatalog'])) vitrine_quick_catalog_validate_directory($_GET['quickCatalog'],$directory);
    if (($_GET['tripServices']??null)==='1' && $directory===null && count($ids)===1 && $ids[0]>0) {
        header('Cache-Control: no-store');
        json_response(workspace_trip_services_read($ids[0],($_GET['archive']??null)==='1'));
    }
    if (isset($_GET['tripCharge'])) {
        $field=$_GET['tripCharge'];
        $table=workspace_table();
        if ($directory!==null || count($ids)!==1 || !is_string($field)
            || !in_array($field,WORKSPACE_TRIP_CHARGE_FIELDS,true) || !workspace_trip_storage_enabled($table)) {
            throw new ApiError('not_found','Тариф доступен для терминальных расходов рейса.',404);
        }
        $catalogId=vitrine_catalog_links($table)['E']['id']??null;
        foreach (['E','I','AZ','BB',$field] as $visible) workspace_require('field',$visible,'view',$table['id']);
        workspace_require('field',$field,'edit',$table['id']);
        if ($catalogId===null) throw new ApiError('not_found','Справочник терминалов не найден.',404);
        workspace_require('catalog',(string)$catalogId,'view',$table['id']);
        $row=vitrine_data($ids,($_GET['archive']??null)==='1')['rows'][0]??null;
        if ($row===null || $row['rowIndex']!==$ids[0]) throw new ApiError('not_found','Рейс не найден.',404);
        header('Cache-Control: no-store');
        $meta=['variants'=>(object)(WORKSPACE_TRIP_CHARGE_VARIANTS[$field]??[]),
            'selected'=>$row['tripChargeOptions'][$field]??null];
        $date=workspace_trip_storage_date($row['values']['BB']??null);
        if ($date===null) json_response(['prices'=>[],'message'=>'Укажите дату выпуска.']+$meta);
        json_response(workspace_trip_charge_rates($row,$catalogId,$field,$date)+$meta);
    }
    if (($_GET['tripDriver']??'')==='1') {
        if ($directory!==null || count($ids)!==1) throw new ApiError('invalid_rows','Выберите один рейс.');
        header('Cache-Control: no-store');
        json_response(vitrine_trip_driver_card($ids[0],($_GET['archive']??null)==='1'));
    }
    if (($_GET['tripClientCopy']??'')==='1') {
        if ($directory!==null || count($ids)!==1 || $ids[0]<1) throw new ApiError('invalid_rows','Выберите один рейс.');
        header('Cache-Control: no-store');
        json_response(vitrine_trip_client_copy($ids[0],($_GET['archive']??null)==='1'));
    }
    if (($_GET['fleetDocuments']??'')==='1') {
        if ($directory!==null || count($ids)!==1) throw new ApiError('invalid_rows','Выберите один рейс.');
        $table=workspace_table();
        if (!isset(vitrine_catalog_links($table)['P']['documentsTarget']) || !workspace_fleet_trip_documents_can_view($table['id'])) {
            throw new ApiError('forbidden','Нет доступа к ПД рейса.',403);
        }
        header('Cache-Control: no-store');
        $value=workspace_fleet_trip_documents_for_row($ids[0],($_GET['archive']??null)==='1');
        if ($value===null) throw new ApiError('not_found','Рейс не найден.',404);
        json_response(['value'=>$value]);
    }
    $data = $directory ? workspace_column_filtered_directory($directory,$ids)
        : vitrine_workspace_view_data($ids,($_GET['archive']??null)==='1',false);
    if (($_GET['expenseVat']??null)==='1') {
        if ($directory!==null || $data['table']['slug']!=='vyvoz' || count($ids)!==1) {
            throw new ApiError('invalid_rows','Выберите один рейс Автовывоза.');
        }
        workspace_require('field','Y','view',$data['table']['id']);
        $trip=$data['rows'][0]??null;
        if ($trip===null || $trip['rowIndex']!==$ids[0]) throw new ApiError('not_found','Рейс не найден.',404);
        json_response(['rate'=>$trip['expenseVatRate']??null]);
    }
    if (($_GET['tripStorage']??null)==='1') {
        if ($directory!==null || (!workspace_trip_storage_enabled($data['table']) && !workspace_trip_margin_enabled($data['table']))) {
            throw new ApiError('not_found','Расчёт хранения доступен в Автовывозе.',404);
        }
        $amounts=$storage=$invoiceComparisons=$terminalFieldsBlocked=$marginColors=[];
        $copyVisible=($_GET['archive']??null)!=='1' && $data['table']['slug']==='vyvoz' &&
            workspace_trip_services_copy_can_view($data['table']['id']);
        foreach ($data['rows'] as $row) {
            $rowId=$row['rowIndex'];
            $terminalFieldsBlocked[$rowId]=$row['tripTerminalFieldsBlocked'];
            if (isset($row['tripMarginColor'])) $marginColors[$rowId]=$row['tripMarginColor'];
            if (isset($row['tripInvoiceComparisons'])) {
                $invoiceComparisons[$rowId]=['groups'=>$row['tripInvoiceComparisons'],'rowVersion'=>$row['tripRowVersion']??null];
            }
            foreach ($row['derivedLabels']??[] as $field=>$label) {
                $amounts[$rowId][$field]=['value'=>$row['values'][$field]??'','label'=>$label];
                if (in_array($field,WORKSPACE_TRIP_SERVICE_FIELDS,true) || $label===WORKSPACE_TRIP_SERVICE_RESULT_NOTE) {
                    $amounts[$rowId][$field]+=['revision'=>$row['edits'][$field]['revision']??0,
                        'edited'=>$row['edits'][$field]['active']??false];
                }
            }
            if (isset($amounts[$rowId]['BL'])) {
                $amounts[$rowId]['BL']['copyVersion']=$copyVisible && !$row['tripTerminalFieldsBlocked'] && $rowId>0
                    ? workspace_trip_services_copy_version($row) : null;
                $amounts[$rowId]['BL']['clientTotal']=$row['tripServicesClientTotal']??null;
                $amounts[$rowId]['BL']['pendingClientProcessing']=$row['tripServicesPendingClientProcessing']??null;
                $amounts[$rowId]['BL']['storagePendingNote']=$row['tripServicesStoragePendingNote']??null;
            }
            foreach (array_intersect_key(WORKSPACE_TRIP_TERMINAL_FIELDS,$row['kinds']) as $field=>$_) {
                $amounts[$rowId][$field]=($amounts[$rowId][$field]??[])+['value'=>$row['values'][$field]??'',
                    'revision'=>$row['edits'][$field]['revision']??0,'edited'=>$row['edits'][$field]['active']??false];
            }
            if (isset($amounts[$rowId]['BF'])) $storage[$rowId]=$amounts[$rowId]['BF'];
        }
        json_response(['storage'=>(object)$storage,'calculations'=>(object)$amounts,'invoiceComparisons'=>(object)$invoiceComparisons,
            'terminalFieldsBlocked'=>(object)$terminalFieldsBlocked,'marginColors'=>(object)$marginColors]);
    }
    $catalogGrid = $data['catalogGrid'] ?? null;
    $columns=$data['columns']; $rows=$data['rows'];
    if (($data['table']['tripView']??null)==='terminal-expenses' && ($_GET['tripExpensesAllColumns']??null)!=='1') {
        // A tab opened before the expansion still has the old headers.
        $columns=workspace_trip_view_columns($columns,'terminal-expenses',false);
    }
    if ($directory===null && $data['table']['slug']==='vyvoz') {
        $columns=workspace_project_trip_api_columns($columns);
    }
    if (($data['table']['catalogKind']??null)==='clients' && ($_GET['clientRequisites']??'')!=='3') {
        // Keep rows aligned with headers in tabs opened before the latest client column.
        $unsupported=match ($_GET['clientRequisites']??'') {
            '2'=>[WORKSPACE_CLIENT_SVH_FREE_DAYS=>true,WORKSPACE_CLIENT_TERMINAL_COMMISSION=>true],
            '1'=>array_diff_key(WORKSPACE_CLIENT_REQUISITE_LABELS,['D'=>true,'E'=>true]),
            default=>WORKSPACE_CLIENT_REQUISITE_LABELS,
        };
        $columns=array_filter($columns,static fn(array $column): bool=>!isset($unsupported[$column['letter']]));
    }
    if (($data['table']['catalogKind']??null)==='terminals-main' && ($_GET['terminalRequisites']??null)!=='1') {
        $columns=array_filter($columns,static fn(array $column): bool=>!isset(WORKSPACE_TERMINAL_REQUISITE_LABELS[$column['letter']]));
    }
    if (($data['table']['catalogKind']??null)==='carriers' && ($_GET['carrierFleetColumns']??null)!=='1') {
        $columns=array_filter($columns,static fn(array $column): bool=>
            $column['letter']!=='F' && !isset(WORKSPACE_CARRIER_REQUISITE_LABELS[$column['letter']]));
    }
    $exportTripValues = $directory===null && $data['table']['slug']==='vyvoz' && array_key_exists('excelColumns',$_GET);
    if ($exportTripValues) {
        $requestedColumns = $_GET['excelColumns'];
        if (!is_string($requestedColumns) || ($requestedColumns!=='' &&
            !preg_match('/^(?:[A-Z]{1,3}|U2)(?:,(?:[A-Z]{1,3}|U2)){0,255}$/D',$requestedColumns))) {
            throw new ApiError('invalid_columns','Проверьте столбцы для выгрузки.');
        }
        $selectedColumns = array_fill_keys(explode(',',$requestedColumns),true);
        $columns = array_filter($columns,static fn(array $column): bool=>
            ($column['export']??true) && isset($selectedColumns[$column['letter']]));
    }
    $escape=static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $columnClass='vitrine_column_class';
    ob_start(); require __DIR__.'/../views/vitrine-rows.php'; $html=ob_get_clean();
    json_response(['html'=>$html,'rowIds'=>array_column($rows,'rowIndex')]);
}

function vitrine_workspace_view_data(?array $ids,bool $archive,bool $includeViewOptions=true): array {
    $table=workspace_table();
    if (workspace_ezz_requested($table)) {
        return workspace_with_access_snapshot(static function () use ($table,$ids,$archive): array {
            workspace_ezz_require($table,$archive);
            $trips=$ids===null ? null : workspace_ezz_trips($table,$ids);
            $grid=workspace_trip_view_layout($table,'ezz');
            $preferences=workspace_preferences($grid);
            $readable=array_filter($grid['columns'],static fn(array $column): bool=>
                workspace_vitrine_field_visible($column,$grid['id']));
            $visible=array_diff(array_column($readable,'letter'),$preferences['settings']['hidden']??[]);
            $extra=array_diff($visible,WORKSPACE_EZZ_COLUMNS);
            $data=vitrine_data($trips===null ? null : array_keys($trips),table:$table,includeViewOptions:false,
                ezzOnly:!$extra,initialPreferences:$preferences);
            $data['preferences']=$preferences;
            return vitrine_apply_trip_view($data,$trips);
        });
    }
    return vitrine_apply_trip_view(vitrine_data($ids,$archive,table:$table,includeViewOptions:$includeViewOptions));
}

function vitrine_validate_single_line(string $value, array $row, string $column): void {
    if (!empty($row['singleLine'][$column]) && preg_match('/\R/u',$value)) {
        throw new ApiError('invalid_single_line','Введите текст одной строкой, без переносов.');
    }
}

function vitrine_require_compact_numeric_range(string $value,string $kind): void {
    if ($kind==='cargo-weights') {
        foreach (explode(' / ',$value,2) as $weight) {
            if ($weight!=='—') vitrine_require_compact_numeric_range($weight,'decimal-weight');
        }
        return;
    }
    if ($kind==='decimal-weight') {
        [$min,$max]=vitrine_compact_integer_bounds('weight');
        $weight=str_replace([' ', ','],['','.'],$value);
        if ($weight!=='' && ($weight<$min || $weight>$max)) {
            throw new ApiError('weight_out_of_range','Введите вес от 1 000 до 50 000 кг.');
        }
        return;
    }
    if ($kind==='cargo-value') {
        if (!vitrine_cargo_value_in_range($value)) {
            throw new ApiError('cargo-value_out_of_range','Введите стоимость груза от 1 000 до 99 999 999 ₽.');
        }
        return;
    }
    $bounds=vitrine_compact_integer_bounds($kind);
    if ($bounds===null || vitrine_compact_integer_in_range($value,$bounds)) return;
    $message=match ($kind) {
        'weight'=>'Введите вес от 1 000 до 50 000.',
        'distance'=>'Введите пробег от 1 до 10 000 км.',
        'money'=>'Введите сумму от 1 000 до 9 999 999.',
        'cargo-places'=>'Введите количество мест от 1 до 10 000.',
    };
    throw new ApiError($kind.'_out_of_range',$message);
}

function vitrine_require_trip_date_limit(string $value): void {
    $normalized = vitrine_compact_input($value,'date');
    if ($normalized === null) {
        throw new ApiError('invalid_date','Введите действительную дату в формате ДДММГГ.');
    }
    if (WORKSPACE_ENFORCE_DATE_RESTRICTIONS && !vitrine_date_in_window($normalized,10,60)) {
        throw new ApiError('trip_date_out_of_range','Дата рейса может быть не раньше чем 10 дней назад и не позже чем через 60 дней от сегодня.');
    }
}

function vitrine_copied_value_matches(array $row,array $source,string $column,string $value): bool {
    return ($source['column']??null)===$column && ($source['value']??null)===$value
        && ($row['values'][$column]??null)===$value && ($row['edits'][$column]['revision']??0)===($source['revision']??null)
        && is_string($source['baseHash']??null) && hash_equals($row['baseHash'],$source['baseHash']);
}

const VITRINE_HISTORICAL_COPY_CATALOGS = [
    'T'=>'assignment-statuses','U'=>'etrn-statuses','AE'=>'edo-counterparties',
];
const VITRINE_IMPORTED_COPY_KINDS = [
    'AO'=>'number','AP'=>'number','AQ'=>'number','AV'=>'boolean','AX'=>'boolean','AY'=>'boolean',
];

function vitrine_verified_trip_copy(array $table,string $column,string $value,mixed $source,array $rows): ?array {
    return $table['slug']==='vyvoz' ? vitrine_verified_table_copy($table,$column,$value,$source,$rows) : null;
}

function vitrine_verified_table_copy(array $table,string $column,string $value,mixed $source,array $rows): ?array {
    if (!is_array($source) || !is_int($source['row']??null) || $source['row']<1 ||
        ($source['table']??$table['slug'])!==$table['slug'] ||
        !workspace_can('field',$column,'view',$table['id'])) return null;
    foreach ($rows as $row) {
        if ($row['rowIndex']===$source['row'] && empty($row['archived']) && vitrine_copied_value_matches($row,$source,$column,$value)) {
            return $row;
        }
    }
    return null;
}

function vitrine_copied_trip_formula(array $table,string $column,string $value,mixed $source,array $rows): ?string {
    if ($table['slug']!=='vyvoz' || !in_array($column,['W','Y'],true) ||
        ($source['column']??null)!==$column || ($source['hasFormula']??null)!==true) return null;
    $row=vitrine_verified_trip_copy($table,$column,$value,$source,$rows);
    $formula=$row['tripFormulas'][$column]??null;
    if ($formula===null || !vitrine_trip_copy_row_visible($table,$row)) {
        throw new ApiError('revision_conflict','Формула исходной ячейки изменилась или недоступна. Скопируйте ячейку заново.',409);
    }
    return $formula;
}

function vitrine_copied_trip_expense(array $table,string $column,string $value,mixed $source,array $rows): ?array {
    if ($table['slug']!=='vyvoz' || $column!=='Y' || ($source['column']??null)!=='Y' ||
        ($source['table']??'vyvoz')!=='vyvoz' || $value==='') return null;
    $row=vitrine_verified_trip_copy($table,'Y',$value,$source,$rows);
    if ($row===null || !vitrine_trip_copy_row_visible($table,$row)) {
        throw new ApiError('revision_conflict','Данные исходного расхода изменились или недоступны. Скопируйте ячейку заново.',409);
    }
    $rate=$row['expenseVatSavedRate']??null;
    return [
        'formula'=>$row['tripFormulas']['Y']??null,
        'vat'=>$rate===null ? null : ['rate'=>$rate,'side'=>'gross'],
        'carrier'=>$row['expenseVatCarrier']??0,
        'status'=>workspace_trip_field_status_can($table,'Y','view') ? ($row['fieldColorStatuses']['Y']??'') : null,
    ];
}

function vitrine_historical_transport_amount(array $table,string $column,string $value,mixed $source,array $rows): ?string {
    if (!in_array($column,['X','Y'],true)) return null;
    $amount=workspace_trip_amount_minor($value);
    [$min,$max]=vitrine_compact_integer_bounds('money');
    if ($amount===null || $amount%100===0 || $amount<$min*100 || $amount>$max*100) return null;
    return vitrine_verified_trip_copy($table,$column,$value,$source,$rows)===null ? null : workspace_trip_amount_label($amount);
}

function vitrine_historical_slot_copy(array $table,string $value,mixed $source,array $rows): bool {
    if (!vitrine_legacy_slot_interval($value)) return false;
    $row=vitrine_verified_trip_copy($table,'C',$value,$source,$rows);
    return ($row['kinds']['C']??null)==='slot' && vitrine_trip_copy_row_visible($table,$row);
}

function vitrine_trip_copy_row_visible(array $table,array $row): bool {
    return (bool)wquery('SELECT 1 FROM records r WHERE r.table_id=? AND r.id=? AND r.archived=0 AND '.
        workspace_archive_row_visible().' AND '.workspace_active_row_visible(),
        [$table['id'],$row['recordId'],'$.'.$table['carrier_column'],$table['carrier_column']])->fetchColumn();
}

function vitrine_historical_catalog_copy(array $table,string $column,string $value,array $source,array $row,array $target,array $link): bool {
    $kind=$link['kind'];
    $binding=$link['id'];
    $generic=$kind==='generic';
    if (($generic ? ($source['table']??null)!==$table['slug'] : isset($row['references'][$column])) ||
        ($row['catalogBindings'][$column]??null)!==$binding || ($target['catalogBindings'][$column]??null)!==$binding ||
        vitrine_verified_table_copy($table,$column,$value,$source,[$row])===null ||
        !vitrine_trip_copy_row_visible($table,$row)) return false;
    if ($kind==='edo-counterparties') {
        [,, $options]=vitrine_catalog_options($table,[$column=>$link]);
        return !isset($options[$column][vitrine_catalog_key($value)]);
    }
    return !vitrine_find_catalog_entry($binding,$value);
}

function vitrine_copied_dropoff_terminal(array $table,int $catalogId,string $value,mixed $source,array $rows): array {
    $row=vitrine_verified_trip_copy($table,'M',$value,$source,$rows);
    $pointId=(int)($row['references']['M']['id']??0);
    if (!$pointId || ($row['catalogBindings']['M']??null)!==$catalogId ||
        !vitrine_trip_copy_row_visible($table,$row) || (int)(vitrine_find_catalog_entry($catalogId,$value)['id']??0)!==$pointId) {
        throw new ApiError('invalid_dropoff','Откройте поле «Сдача» и выберите точку из справочника.');
    }
    return $row;
}

/** Returns server-verified data that travels with a copied cell. */
function vitrine_validate_paste(array $body, array $data, array $target, ?array $sourceRows=null,
    bool $deferDistanceFormula=false): array {
    $column=$body['column'];
    $transportCopy=$data['table']['slug']==='vyvoz' && $body['value']!=='' &&
        workspace_trip_transport_copy_source($body['paste']['source']??null,$column);
    if (!$transportCopy || $column!=='S') vitrine_require_manual_field($data['table'],$column);
    $specialLinks=vitrine_catalog_links($data['table']);
    $genericBinding=isset($specialLinks[$column]) ? null : (vitrine_generic_catalog_bindings($data['table'])[$column]??null);
    if ($genericBinding!==null) workspace_require('catalog',(string)$genericBinding,'view',$data['table']['id']);
    $paste = $body['paste'] ?? null;
    if (!is_array($paste) || !array_key_exists('source',$paste)) throw new ApiError('invalid_clipboard','Не удалось определить содержимое буфера обмена.');
    $weightPaste=vitrine_trip_weight_paste($data['table']['slug'],$column);
    $places=$data['table']['slug']==='vyvoz' && $column==='AJ';
    vitrine_validate_single_line($body['value'],$target,$column);
    if (($specialLinks['M']['kind']??null)==='dropoff-points' && $column==='M' && !empty($target['catalogBindings']['M'])) {
        $sourceRow=vitrine_copied_dropoff_terminal($data['table'],$target['catalogBindings']['M'],
            $body['value'],$paste['source'],$sourceRows??$data['rows']);
        return ['dropoffDetails'=>workspace_dropoff_flight_details($sourceRow['dropoffDetails']??[],isCopy:true)] +
            (isset($data['fieldColorLists']['M']) ? ['fieldColorStatus'=>$sourceRow['fieldColorStatuses']['M']??''] : []);
    }
    $kind = $target['kinds'][$body['column']] ?? 'text';
    $compactKind=$target['compactInputs'][$column]??null;
    $compact=$compactKind!==null;
    if (!$compact && $kind === 'time') $body['value'] = vitrine_time_input($body['value']) ?? $body['value'];
    $value=$body['value'];
    $labels = ['status'=>'Статус','text'=>'Текст','number'=>'Число','date'=>'Дата','datetime'=>'Дата и время','time'=>'Время','slot'=>'Слот','container'=>'Номер КТК','weight'=>'Вес','distance'=>'КМ','money'=>'Сумма','cargo-value'=>'Стоимость груза','cargo-places'=>'Места','boolean'=>'TRUE/FALSE'];
    $sourceRow = null;
    $source = $paste['source'];
    if ($source !== null) {
        if (!is_array($source) || !is_int($source['row']??null) || !is_string($source['column']??null) || !is_int($source['revision']??null) || !is_string($source['baseHash']??null) || !is_string($source['value']??null)) throw new ApiError('invalid_clipboard','Некорректный формат скопированной ячейки.');
        foreach ($sourceRows??$data['rows'] as $row) if ($row['rowIndex']===$source['row']) $sourceRow=$row;
        $sourceKind=$sourceRow['kinds'][$source['column']]??null;
        if (!$weightPaste && !$places && $sourceKind!==null && $sourceKind!==$kind) {
            // An imported cell may have a sheet format where the local field has only a text default.
            $importedValue=$kind==='text' && !$compact && ($target['choices'][$column]??[])===[] &&
                (VITRINE_IMPORTED_COPY_KINDS[$column]??null)===$sourceKind &&
                vitrine_clipboard_accepts($value,$sourceKind) &&
                vitrine_verified_trip_copy($data['table'],$column,$value,$source,[$sourceRow])!==null &&
                vitrine_trip_copy_row_visible($data['table'],$sourceRow);
            if (!$importedValue) {
                throw new ApiError('clipboard_type_mismatch','Форматы ячеек не совпадают: '.$labels[$sourceKind].' → '.$labels[$kind].'. Вставка отменена.');
            }
        }
    }
    if ($weightPaste) {
        vitrine_trip_weight_paste_value($value);
        return [];
    }
    if ($data['table']['slug']==='vyvoz' && isset(WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS[$column])) {
        vitrine_require_manual_field($data['table'],$column);
    }
    if (isset(WORKSPACE_TRIP_CALC_INPUTS[$column]) && workspace_trip_storage_enabled($data['table'])) {
        workspace_trip_calc_input($value);
        return [];
    }
    if ($value!=='' && $data['table']['slug']==='vyvoz' && isset($target['catalogBindings'][$column]) && in_array($column,['E','K'],true)) {
        $verified=$sourceRow!==null && vitrine_copied_value_matches($sourceRow,$source,$column,$value);
        if ($column==='K' && $verified && !empty($sourceRow['tripUnload']['details'])) {
            return ['unloadPoints'=>$sourceRow['tripUnload']['details']];
        }
        if ($column==='K' && $verified && workspace_can('field','L','view',$data['table']['id'])) {
            return ['copiedUnload'=>['client'=>$sourceRow['values']['B']??'','clientId'=>$sourceRow['references']['B']['id']??0,
                'pointId'=>$sourceRow['references']['K']['id']??0,'contact'=>$sourceRow['values']['L']??'']];
        }
        if ($column==='E') {
            if (in_array($value,$target['choices']['E']??[],true)) return [];
            if ($verified) return ['legacyTerminalPaste'=>true];
            throw new ApiError('invalid_reference','Выберите терминал постановки из справочника.');
        }
    }
    if ($compact && workspace_trip_supports_formula($data['table']['slug'],$column) && str_starts_with(ltrim($value),'=')) {
        if ($column==='Y' && WorkspaceTripFormula::usesDistance($value)) {
            workspace_require('field','W','view',$data['table']['id']);
            if ($deferDistanceFormula) return [];
            $value=workspace_trip_expense_formula_amount($value,$target['values']['W']??null);
        } else {
            $value=WorkspaceTripFormula::evaluate($value);
        }
        vitrine_require_compact_numeric_range($value,$kind);
    }
    if ($kind==='slot' && $column==='C' && $sourceRow!==null &&
        vitrine_historical_slot_copy($data['table'],$value,$source,[$sourceRow])) return [];
    if ($transportCopy) {
        if ($sourceRow===null || vitrine_verified_trip_copy($data['table'],$column,$value,$source,[$sourceRow])===null ||
            !vitrine_trip_copy_row_visible($data['table'],$sourceRow)) {
            throw new ApiError('revision_conflict','Данные исходного рейса изменились. Скопируйте ячейку заново.',409);
        }
        return ['copiedTripTransport'=>workspace_trip_transport_copy_values($data['table'],$sourceRow,$source),
            'copiedTripBrands'=>$column==='O' ? workspace_trip_transport_saved_brands($sourceRow) : []];
    }
    $link=$specialLinks[$column]??null;
    $orderedParty=WORKSPACE_TRIP_ORDERED_EDO_PARTIES[$column]??null;
    if ($data['table']['slug']==='vyvoz' && $orderedParty && ($link['kind']??null)==='edo-counterparties' &&
        ($source['column']??null)===$column && ($source['table']??'vyvoz')==='vyvoz') {
        workspace_require('catalog',(string)$link['id'],'view',$data['table']['id']);
        if ($sourceRow===null || vitrine_verified_trip_copy($data['table'],$column,$value,$source,[$sourceRow])===null ||
            !vitrine_trip_copy_row_visible($data['table'],$sourceRow)) {
            throw new ApiError('revision_conflict','Данные исходного рейса изменились. Скопируйте ячейку заново.',409);
        }
        $ids=$sourceRow[$orderedParty['ids']]??[];
        if ($ids) return ['copiedTripOrderedPartyIds'=>$ids];
        if ($column==='AG') return ['legacyTripOrderedParty'=>true];
    }
    $historicalLink=$genericBinding!==null ? ['id'=>$genericBinding,'kind'=>'generic']
        : ($link!==null && $link['kind']===(VITRINE_HISTORICAL_COPY_CATALOGS[$column]??null) ? $link : null);
    if ($value!=='' && $historicalLink!==null) {
        workspace_require('catalog',(string)$historicalLink['id'],'view',$data['table']['id']);
        if ($sourceRow!==null && !in_array($value,$target['choices'][$column]??[],true) &&
            vitrine_historical_catalog_copy($data['table'],$column,$value,$source,$sourceRow,$target,$historicalLink)) {
            return ['legacyCatalogPaste'=>true];
        }
    }
    if ($data['table']['slug']==='vyvoz' && $column==='Y') {
        if ($value!=='') workspace_expense_vat_gross($value,'gross','none');
        return [];
    }
    if (!empty($data['table']['internationalRegisters'])) {
        require_once __DIR__.'/WorkspaceInternationalRegisters.php';
        $value=workspace_international_register_value($data['table']['slug'],$column,$value);
        if ($data['table']['slug']===WORKSPACE_INTERNATIONAL_TABLE && $column==='W') return [];
        if ($value!=='' && workspace_international_restricted_choice($data['table']['slug'],$column) &&
            !in_array($value,$target['choices'][$column]??[],true)) {
            if (!workspace_international_request_staff_field($data['table']['slug'],$column) &&
                $sourceRow!==null && ($source['table']??null)===$data['table']['slug'] &&
                vitrine_verified_table_copy($data['table'],$column,$value,$source,[$sourceRow])!==null &&
                vitrine_trip_copy_row_visible($data['table'],$sourceRow)) {
                return ['legacyCatalogPaste'=>true];
            }
            throw new ApiError('invalid_reference','Выберите значение из списка.');
        }
        if ($value!=='' && $genericBinding!==null &&
            workspace_international_catalog_accepts_details($data['table']['slug'],$column,$value,(int)$genericBinding)) return [];
    }
    $normalized = $compact ? vitrine_compact_input($value,$compactKind) : null;
    if ($compactKind==='documentDate' && $normalized===null && $sourceRow!==null &&
        ($source['table']??null)===$data['table']['slug'] &&
        vitrine_verified_table_copy($data['table'],$column,$value,$source,[$sourceRow])!==null &&
        vitrine_trip_copy_row_visible($data['table'],$sourceRow)) {
        return [];
    }
    if ($compact && $kind==='money' && $normalized===null && $sourceRow!==null
        && vitrine_historical_transport_amount($data['table'],$column,$body['value'],$source,[$sourceRow])!==null) return [];
    if ($normalized !== null) vitrine_require_compact_numeric_range($normalized,$compactKind);
    $accepted = $compact ? $normalized !== null
        : vitrine_clipboard_accepts($body['value'],$kind,$target['choices'][$body['column']]??[]);
    if (!$accepted) throw new ApiError('clipboard_value_mismatch','Значение не подходит для формата «'.$labels[$kind].'» или заданного списка. Вставка отменена.');
    if ($compact && $kind === 'date' && $data['table']['slug']==='vyvoz' &&
        ($column==='F' || isset(WORKSPACE_TRIP_STORAGE_DATES[$column]))) {
        if ($paste['source']===null && !preg_match('/^[0-9]{6}$/D',$body['value'])) {
            throw new ApiError('invalid_date','Вставьте дату шестью цифрами в формате ДДММГГ.');
        }
        if ($column==='F') vitrine_require_trip_date_limit($normalized);
    }
    if ($column==='B' && ($source['column']??null)==='B' &&
        ($source['table']??$data['table']['slug'])===$data['table']['slug'] && !empty($data['orderStatusEnabled'])) {
        $clientSource=vitrine_verified_trip_copy($data['table'],'B',$body['value'],$source,$sourceRows??$data['rows']);
        if ($clientSource===null || !vitrine_trip_copy_row_visible($data['table'],$clientSource)) {
            throw new ApiError('revision_conflict','Данные исходного рейса изменились. Скопируйте ячейку заново.',409);
        }
        return ['orderStatus'=>$clientSource['orderStatus']??''];
    }
    return [];
}

function vitrine_copy_diagnostics_enabled(): bool {
    return in_array(parse_url(runtime_config()['APP_URL'],PHP_URL_HOST),['localhost','127.0.0.1','[::1]'],true);
}

function vitrine_copy_diagnostics(array $body): never {
    if (!vitrine_copy_diagnostics_enabled() || workspace_table()['slug']!=='vyvoz') {
        throw new ApiError('not_found','Страница не найдена.',404);
    }
    $ids=$body['rows']??null;
    $columns=$body['columns']??null;
    if (!is_array($ids) || !$ids || count($ids)>100 ||
        array_filter($ids,static fn($id)=>!is_int($id) || $id<1) ||
        !is_array($columns) || !$columns || count($columns)>100 ||
        array_filter($columns,static fn($column)=>!is_string($column) || !preg_match('/^(?:[A-Z]{1,3}|U2)$/D',$column))) {
        throw new ApiError('invalid_clipboard','Некорректный диапазон.');
    }
    header('Cache-Control: no-store');
    $data=vitrine_data($ids,($_GET['archive']??null)==='1');
    $available=array_column($data['columns'],null,'letter');
    $invalid=[];
    foreach ($data['rows'] as $row) {
        foreach (array_unique($columns) as $column) {
            $value=(string)($row['values'][$column]??'');
            if ($value==='' || !isset($available[$column],$row['kinds'][$column]) ||
                isset($available[$column]['derivedSource']) || isset($row['derivedSources'][$column]) ||
                ($column==='M' && isset($row['catalogBindings']['M']))) continue;
            $source=['row'=>$row['rowIndex'],'column'=>$column,'value'=>$value,
                'revision'=>$row['edits'][$column]['revision']??0,'baseHash'=>$row['baseHash']];
            try {
                vitrine_validate_paste($source+['paste'=>['source'=>$source]],$data,$row,[$row]);
            } catch (ApiError $error) {
                if ($error->httpStatus===400 || $error->httpStatus===422) $invalid[]=['row'=>$row['rowIndex'],'column'=>$column];
            }
        }
    }
    json_response(['invalid'=>$invalid]);
}

function vitrine_paste_check(): never {
    $directory = vitrine_directory_requested();
    if ($directory === 'entries') workspace_catalog_directory_cell(true);
    if ($directory === 'clients') workspace_client_grid_endpoint(true);
    if ($directory === 'employees') workspace_employee_grid_endpoint(true);
    if ($directory !== null && workspace_order_status_directory($directory)!==null) workspace_client_order_status_grid_endpoint(true,$directory);
    if ($directory === 'flight-statuses') workspace_flight_status_grid_endpoint(true);
    if ($directory !== null) throw new ApiError('readonly','Запись доступна только для просмотра.',403);
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    $body=json_decode((string)file_get_contents('php://input',false,null,0,100000),true);
    if (($body['action']??null)==='copyDiagnostics') vitrine_copy_diagnostics($body);
    if (!is_array($body) || !is_int($body['row']??null) || !is_string($body['column']??null) || !is_string($body['value']??null)) throw new ApiError('invalid_clipboard','Некорректные данные для вставки.');
    $data=vitrine_data(vitrine_edit_row_ids($body)); $target=null;
    foreach ($data['rows'] as $row) if ($row['rowIndex']===$body['row']) $target=$row;
    if (!$target || !isset($target['kinds'][$body['column']])) throw new ApiError('clipboard_target_missing','Ячейка не найдена.',404);
    if (($body['action']??null)==='previewExpenseFormula') {
        $table=$data['table'];
        if ($table['slug']!=='vyvoz' || $body['column']!=='Y') {
            throw new ApiError('invalid_formula','Формула расхода доступна в поле Y «Расход».');
        }
        workspace_require('field','Y','edit',$table['id']);
        $expression=$body['value'];
        if (WorkspaceTripFormula::usesDistance($expression)) {
            workspace_require('field','W','view',$table['id']);
            $value=workspace_trip_expense_formula_amount($expression,$target['values']['W']??null);
        } else {
            $value=workspace_expense_vat_gross(WorkspaceTripFormula::evaluate($expression),'gross','none');
        }
        header('Cache-Control: no-store');
        json_response(['gross'=>$value]);
    }
    if ($body['column']==='Y' && $body['value']!=='' && ($target['expenseCarrierSelected']??true)===false) {
        throw new ApiError('carrier_required',VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED,409);
    }
    $source=$body['paste']['source']??null;
    $expense=vitrine_copied_trip_expense($data['table'],$body['column'],$body['value'],$source,$data['rows']);
    $formula=$expense!==null ? $expense['formula']
        : vitrine_copied_trip_formula($data['table'],$body['column'],$body['value'],$source,$data['rows']);
    vitrine_validate_paste($formula===null ? $body : array_replace($body,['value'=>$formula]),$data,$target);
    $result=['accepted'=>true];
    if ($expense!==null) $result['copiedExpense']=['rate'=>$expense['vat']['rate']??null,'status'=>$expense['status']];
    if ($formula!==null) {
        $result['editorValue']=$formula;
    } elseif (vitrine_trip_weight_paste($data['table']['slug'],$body['column'])) {
        $result['editorValue']=vitrine_trip_weight_paste_value($body['value']);
    } elseif (in_array($target['compactInputs'][$body['column']]??null,['cargo-weights','cargo-value'],true)) {
        $result['editorValue']=vitrine_compact_input($body['value'],$target['compactInputs'][$body['column']]);
    }
    json_response($result);
}

function vitrine_save_cell(): never {
    try {
        vitrine_save_cell_request();
    } catch (ApiError $error) {
        if ($error->publicCode==='margin_rule_rejected') WorkspaceTripExpenseAttempts::saveRejection();
        throw $error;
    }
}

function vitrine_save_cell_request(): never {
    if (($_GET['table']??null)==='vyvoz' && ($_GET['tripView']??null)==='etrn') {
        throw new ApiError('readonly','Заполняйте Титул 1 в черновике.',403);
    }
    if (($_GET['table']??null)==='vyvoz' && ($_GET['tripView']??null)==='ezz') {
        throw new ApiError('readonly','Заполняйте заказ-заявку в карточке ЭЗЗ.',403);
    }
    $directory = vitrine_directory_requested();
    if ($directory==='integrations') throw new ApiError('readonly','Используйте настройки интеграции.',403);
    if ($directory==='crone') throw new ApiError('readonly','Используйте настройки задания в его строке.',403);
    if ($directory==='database-dumps') throw new ApiError('readonly','Дамп БД доступен для просмотра и скачивания.',403);
    if ($directory==='onec-data' || $directory==='contracts') throw new ApiError('readonly','Данные 1С доступны для просмотра.',403);
    if ($directory==='kontur-data') throw new ApiError('readonly','Данные Контур.Логистики доступны для просмотра.',403);
    if ($directory==='diadoc-data') throw new ApiError('readonly','Данные Контур.Диадока доступны для просмотра.',403);
    if (isset($_GET['quickOrder'])) vitrine_quick_catalog_reorder();
    if (isset($_GET['tripOrder'])) {
        require_once __DIR__.'/WorkspaceTripRowOrder.php';
        workspace_trip_row_reorder();
    }
    if ($directory==='terminal-discounts') {
        if (($_SERVER['REQUEST_METHOD']??null)==='POST') {
            $body=wbody();
            $action=$body['action']??null;
            if ($action==='check_discount_row' || $action==='change_discount_row') {
                require_once __DIR__.'/WorkspaceTerminalTariffDiscounts.php';
                workspace_terminal_tariff_discount_row_change($body,$action==='check_discount_row');
            }
        }
        throw new ApiError('readonly','Откройте скидку из ячейки.',403);
    }
    if ($directory !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $directoryBody = wbody();
        if ($directory==='entries' && ($directoryBody['action']??null)==='pasteRange'
            && in_array(workspace_catalog_directory_model()['catalogKind'],['edo-counterparties','carriers'],true)) {
            throw new ApiError('readonly','Заполняйте поля в карточке записи.',403);
        }
        if (in_array($directoryBody['action']??null,['pasteRange','undoRange'],true)) {
            json_response(vitrine_save_range($directory,$directoryBody));
        }
        if (isset($directoryBody['action'])) workspace_directory_rows_endpoint($directory,$directoryBody);
    }
    if ($directory === 'entries') workspace_catalog_directory_cell();
    if ($directory === 'clients') workspace_client_grid_endpoint();
    if ($directory === 'employees') workspace_employee_grid_endpoint();
    if ($directory !== null && workspace_order_status_directory($directory)!==null) workspace_client_order_status_grid_endpoint(false,$directory);
    if ($directory === 'flight-statuses') workspace_flight_status_grid_endpoint();
    if ($directory !== null) throw new ApiError('readonly','Запись доступна только для просмотра.',403);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new ApiError('method','Метод не поддерживается.',405);
    $raw = file_get_contents('php://input', false, null, 0, 100000);
    $body = json_decode((string)$raw, true);
    if (is_array($body) && class_exists(DiagnosticsRequest::class, false)) DiagnosticsRequest::$active?->classify($body);
    if (in_array($body['action']??null,['readTripInvoices','saveTripInvoices'],true)) {
        header('Cache-Control: no-store');
        json_response($body['action']==='readTripInvoices' ? workspace_trip_invoices_read($body) : workspace_trip_invoices_save($body));
    }
    if (($body['action']??null)==='previewTripStorage') json_response(workspace_trip_services_preview($body));
    if (($body['action']??null)==='copyTripServices') json_response(workspace_trip_services_copy($body));
    if (($body['action']??null)==='saveTripServices') json_response(workspace_trip_services_save($body));
    if (($body['action']??null)==='saveTripServiceClientSettings') json_response(workspace_trip_services_save_client_settings($body));
    if (($body['action']??null)==='readTripServiceTariff') json_response(workspace_trip_quick_tariff_read($body));
    if (($body['action']??null)==='saveTripServiceTariff') {
        throw new ApiError('readonly','Тарифы в карточке рейса доступны только для просмотра.',403);
    }
    if (($body['action']??null)==='previewTripTransport') {
        header('Cache-Control: no-store');
        json_response(workspace_trip_transport_preview($body));
    }
    if (($body['action']??null)==='addTripTransportOption') json_response(workspace_trip_transport_add_option($body));
    if (in_array($body['action']??null,['clearCancelledTripTransport','clearTripTransportAndExpense'],true)) {
        json_response(workspace_trip_transport_clear($body,$body['action']==='clearTripTransportAndExpense'));
    }
    if (($body['action']??null)==='saveTripTransport') json_response(workspace_trip_transport_save($body));
    if (($body['action']??null)==='saveTripLogist') json_response(workspace_trip_logist_save($body));
    if (in_array($body['action']??null,['pasteRange','clearRange','undoRange'],true)) json_response(vitrine_save_range(null,$body));
    if (($body['action']??null)==='deleteRows') json_response(workspace_delete_selected_table_rows($body));
    if (($body['action']??null)==='setRowGrey') json_response(workspace_set_trip_row_grey($body));
    if (is_array($body) && isset($body['action'])) json_response(workspace_table_row_action($body));
    if (isset($body['paste']['source']) && is_string($body['value']??null) && is_string($body['column']??null) && (match ($body['column']) {
        'B'=>($body['paste']['source']['column']??null)==='B',
        'C'=>vitrine_legacy_slot_interval($body['value']),
        'M'=>$body['value']!=='',
        'AG'=>($body['paste']['source']['column']??null)==='AG',
        'O','S'=>workspace_trip_transport_copy_source($body['paste']['source'],$body['column']),
        'W'=>($body['paste']['source']['hasFormula']??null)===true,
        'Y'=>($body['paste']['source']['column']??null)==='Y',
        'X'=>vitrine_compact_input($body['value'],'money')===null,
        default=>$body['value']!=='' && (isset(VITRINE_HISTORICAL_COPY_CATALOGS[$body['column']])
            || isset(VITRINE_IMPORTED_COPY_KINDS[$body['column']])),
    } || ($body['column']===WORKSPACE_INTERNATIONAL_ORDER_DATE &&
        ($body['paste']['source']['table']??null)===WORKSPACE_INTERNATIONAL_TABLE) ||
        ($body['value']!=='' && isset(vitrine_generic_catalog_bindings(workspace_table())[$body['column']])))) {
        // Validate the source under the same writer lock as the destination save, as for a range paste.
        json_response(workspace_transaction(static fn(): array=>vitrine_table_cell($body),true));
    }
    json_response(vitrine_table_cell($body));
}

function vitrine_table_cell(mixed $body, ?array $data=null, ?array $pasteSourceRows=null,
    bool $batchTripDateEvents=false,?Closure $collectCarrierEffect=null,bool $replaceTripExpense=false,
    bool $createdInTransit=false): array {
    if (!is_array($body) || !is_int($body['row'] ?? null) || !is_string($body['column'] ?? null) || !is_string($body['value'] ?? null) || mb_strlen($body['value'])>20000 || !is_int($body['revision'] ?? null) || $body['revision']<0 || !is_string($body['baseHash'] ?? null) || !is_bool($body['reset'] ?? null)) throw new ApiError('invalid_edit','Некорректные данные ячейки или текст длиннее 20 000 символов.');
    $rangeEdit = $data !== null;
    $transportCopy=!$body['reset'] && $body['value']!=='' && workspace_trip_transport_copy_source($body['paste']['source']??null,$body['column']);
    $deliveryRequest=!$rangeEdit && (isset(WORKSPACE_TRIP_DELIVERED_FIELDS[$body['column']]) || $body['column']==='W' || $transportCopy)
        ? workspace_trip_delivered_request('cell',$body) : null;
    $data ??= vitrine_data(vitrine_edit_row_ids($body));
    if (!in_array($body['column'], array_column($data['columns'],'letter'),true)) throw new ApiError('invalid_column','Столбец не найден.',404);
    if (!$rangeEdit && class_exists(DiagnosticsRequest::class, false)) DiagnosticsRequest::$active?->setField($body['column']);
    $current = null;
    foreach ($data['rows'] as $row) if ($row['rowIndex'] === $body['row']) $current = $row;
    if ($current === null) {
        $request=$body['requestId']??null;
        if (!$rangeEdit && $data['table']['slug']==='vyvoz' && is_string($request)
            && preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D',$request)) {
            $saved=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',
                [workspace_current_user()['id'],$request])->fetchColumn();
            $result=$saved ? json_decode($saved,true) : null;
            if (($result['removedRow']??null)===$body['row']) return $result;
        }
        throw new ApiError('row_not_visible','Строка больше не входит в текущую выборку. Обновите страницу.',409);
    }
    $dayDraft=workspace_trip_day_draft_date($body['row'])!==null;
    $clear=($body['editAction']??null)==='clear';
    if ($clear && ($body['value']!=='' || $body['reset'] || isset($body['paste']) ||
        array_key_exists('dropoffDetails',$body) || array_key_exists('unloadPoints',$body) || array_key_exists('orderStatus',$body) || array_key_exists('fieldColorStatus',$body))) {
        throw new ApiError('invalid_edit','Проверьте запрос на очистку ячейки.');
    }
    if (!$transportCopy || $body['column']!=='S' || $data['table']['slug']!=='vyvoz') {
        vitrine_require_manual_field($data['table'],$body['column']);
    }
    $fieldColorEdit=[];
    if (array_key_exists('fieldColorStatus',$body)) {
        if (!is_string($body['fieldColorStatus']) || !workspace_trip_field_status_can($data['table'],$body['column'],'view')) {
            throw new ApiError('invalid_order_status','Статус поля недоступен.',403);
        }
        if ($body['column']==='M' && isset($body['paste'])) {
            throw new ApiError('invalid_clipboard','Некорректный формат скопированной ячейки.');
        }
        $fieldColorEdit=['fieldColorStatus'=>$body['fieldColorStatus']];
    }
    if (array_key_exists('fieldColorOnly',$body)) {
        if ($body['fieldColorOnly']!==true || !$fieldColorEdit || $body['row']<=0 || $body['reset'] || $clear ||
            isset($body['paste']) || array_key_exists('dropoffDetails',$body) || array_key_exists('unloadPoints',$body)) {
            throw new ApiError('invalid_order_status','Проверьте данные статуса поля.');
        }
        $result=vitrine_store(['action'=>'save','row'=>$body['row'],'column'=>$body['column'],'revision'=>$body['revision'],
            'original'=>$current['originalValues'][$body['column']]??'','requestId'=>$body['requestId']??null,
            'currentValue'=>$current['values'][$body['column']]??'','fieldColorOnly'=>true]+$fieldColorEdit,
            table:$data['table'],deliveryRequest:$deliveryRequest,rangeDeliveryChecked:$rangeEdit);
        return $result+['original'=>$current['originalValues'][$body['column']]??'','baseHash'=>$current['baseHash'],'conflict'=>false];
    }
    $tripExpense=$data['table']['slug']==='vyvoz' && $body['column']==='Y';
    $expenseVatInput=null;
    if (array_key_exists('expenseVat',$body)) {
        if (!$tripExpense || $body['reset'] || $clear) {
            throw new ApiError('invalid_expense_vat','НДС задаётся при записи расхода по рейсу.');
        }
        $expenseVatInput=workspace_expense_vat_input($body['expenseVat']);
    }
    $compactKind = $current['compactInputs'][$body['column']] ?? null;
    $copiedExpense=$copiedFormula=null;
    if (!$body['reset'] && !$clear) {
        $source=$body['paste']['source']??null;
        $sources=$pasteSourceRows??$data['rows'];
        $copiedExpense=vitrine_copied_trip_expense($data['table'],$body['column'],$body['value'],$source,$sources);
        $copiedFormula=$copiedExpense!==null ? $copiedExpense['formula']
            : vitrine_copied_trip_formula($data['table'],$body['column'],$body['value'],$source,$sources);
    }
    if ($copiedExpense!==null && $copiedExpense['status']!==null) {
        $fieldColorEdit+=['fieldColorStatus'=>$copiedExpense['status']];
    }
    $submittedValue=$copiedFormula??$body['value'];
    $weightPaste=isset($body['paste']) && !$body['reset'] && vitrine_trip_weight_paste($data['table']['slug'],$body['column']);
    if ($weightPaste) $body['value']=vitrine_trip_weight_paste_value($submittedValue);
    $formulaField=workspace_trip_supports_formula($data['table']['slug'],$body['column']);
    $formula=$formulaField && !$weightPaste && !$body['reset'] && !$clear && str_starts_with(ltrim($submittedValue),'=')
        ? trim($submittedValue) : null;
    // Resolve linked expense formulas under the row lock, using the current mileage.
    $distanceFormula=$body['column']==='Y' && WorkspaceTripFormula::usesDistance($formula);
    $numericInput=$formula===null || $distanceFormula ? $submittedValue : WorkspaceTripFormula::evaluate($formula);
    if ($formula!==null && !$distanceFormula && $compactKind!==null) vitrine_require_compact_numeric_range($numericInput,$compactKind);
    $compactInteger=$compactKind!==null && vitrine_compact_integer_bounds($compactKind)!==null;
    $pasteData = null;
    if ($tripExpense && !$body['reset'] && !$clear && !$distanceFormula) {
        $body['value']=trim($numericInput);
    } elseif (!$distanceFormula && !$weightPaste && !$clear && !$body['reset'] && $compactKind !== null) {
        $normalized = vitrine_compact_input($numericInput,$compactKind);
        if ($normalized===null && $compactKind==='documentDate' && isset($body['paste']['source'])) {
            $pasteData=vitrine_validate_paste($body,$data,$current,$pasteSourceRows);
        }
        $historicalAmount=$normalized===null && $compactKind==='money' && $formula===null
            ? vitrine_historical_transport_amount($data['table'],$body['column'],$numericInput,
                $body['paste']['source']??null,$pasteSourceRows??$data['rows']) : null;
        if ($normalized === null && $historicalAmount===null && $pasteData===null &&
            ((in_array($compactKind,['container','decimal-weight','cargo-value'],true) || $compactInteger)
            || $body['value'] !== ($current['values'][$body['column']] ?? ''))) {
            $message = match ($compactKind) {
                'documentDate'=>'Введите действительную дату в формате ДД.ММ.ГГГГ.',
                'container'=>'Введите номер ISO 6346: три латинские буквы, U и семь цифр. Проверьте последнюю цифру.',
                'weight'=>'Введите вес целым числом, только цифрами.',
                'decimal-weight'=>'Введите один вес с точностью до двух знаков после запятой.',
                'cargo-weights'=>'Введите вес груза с точностью до трёх знаков после запятой.',
                'distance'=>'Введите пробег целым числом, только цифрами.',
                'money'=>'Введите сумму целым числом, только цифрами.',
                'cargo-value'=>'Введите стоимость груза в рублях, до двух знаков после запятой.',
                'cargo-places'=>'Введите количество мест целым числом, только цифрами.',
                'date'=>'Введите действительную дату в формате ДДММГГ.',
                'time'=>'Введите время в формате ЧЧММ. Часы 00–23, минуты 00–59.',
                'time-range'=>'Введите время, например 08:00, или период 08:00–20:00.',
            };
            throw new ApiError(match ($compactKind) {
                'decimal-weight','cargo-weights'=>'invalid_weight','documentDate'=>'invalid_date','time-range'=>'invalid_time',
                default=>'invalid_'.$compactKind,
            },$message);
        }
        if ($normalized !== null) {
            if (!(in_array($compactKind,['decimal-weight','cargo-weights'],true) && ($body['editAction']??null)==='undo')) {
                vitrine_require_compact_numeric_range($normalized,$compactKind);
            }
            $body['value'] = $normalized;
        } elseif ($historicalAmount!==null) {
            $body['value'] = $historicalAmount;
        }
    } elseif (!$clear && !$body['reset'] && ($current['kinds'][$body['column']] ?? '') === 'time') {
        $normalized = vitrine_time_input($body['value']);
        if ($normalized === null && $body['value'] !== ($current['values'][$body['column']] ?? '')) throw new ApiError('invalid_time','Введите время: 800 или 0800 → 08:00. Часы 00–23, минуты 00–59.');
        if ($normalized !== null) $body['value'] = $normalized;
    }
    $original = $current['originalValues'][$body['column']] ?? '';
    if (!$clear && $compactKind==='date' && $data['table']['slug']==='vyvoz' && $body['column']==='F') {
        vitrine_require_trip_date_limit($body['reset'] ? $original : $body['value']);
    }
    if (!$clear && ($current['kinds'][$body['column']] ?? '') === 'slot') {
        $normalized = vitrine_slot_input($body['reset'] ? $original : $body['value']);
        if ($normalized === null && !$body['reset'] && $body['column']==='C' && $data['table']['slug']==='vyvoz' &&
            isset($body['paste']['source']) && vitrine_legacy_slot_interval($body['value'])) {
            $pasteData=vitrine_validate_paste($body,$data,$current,$pasteSourceRows);
        } elseif ($normalized === null) {
            throw new ApiError('invalid_slot','Введите часы и дату или два соседних дня, например 08–09/12/26.');
        } else {
            $body['value'] = $normalized;
        }
    }
    if (!$body['reset'] && $pasteData===null) {
        if (isset($body['paste'])) {
            $pastedValue=$formula!==null && !$distanceFormula ? $body['value'] : $submittedValue;
            $pasteData=vitrine_validate_paste(array_replace($body,['value'=>$pastedValue]),$data,$current,$pasteSourceRows,$distanceFormula);
        }
        else vitrine_validate_single_line($body['value'],$current,$body['column']);
    }
    $statusId = null;
    if ($body['column']==='A' && !$body['reset'] && $body['value']!=='') {
        foreach ($data['statuses'] as $status) if (vitrine_status_key($status['name'])===vitrine_status_key($body['value'])) { $statusId=$status['id']; $body['value']=$status['name']; }
        if ($statusId===null && $body['value']!==$original && $body['value']!==($current['values']['A']??'')) {
            throw new ApiError('unknown_status',workspace_international_table($data['table']['slug'])
                ? 'Выберите статус из списка.' : 'Выберите статус из справочника или добавьте новый в «Цвета ячеек → Статусы».');
        }
    }
    $orderEdit=[];
    if (array_key_exists('orderStatus',$body)) {
        $code=$body['orderStatus'];
        if ($body['column']!=='B' || !isset(vitrine_catalog_links($data['table'])['B']) || !workspace_client_order_status_can_view($data['table'])) {
            throw new ApiError('invalid_order_status','Статус заказа доступен в поле B «Клиент».',403);
        }
        if (!is_string($code) || ($code!=='' && !isset(workspace_active_client_order_statuses()[$code]))) {
            throw new ApiError('invalid_order_status','Выберите статус из справочника.');
        }
        if (!isset($pasteData['orderStatus'])) $orderEdit=['orderStatus'=>$code];
    }
    $comparison = ($pasteData??[]) + ($rangeEdit ? ['rangeEdit'=>true] : []);
    if ($dayDraft) {
        $comparison['draftAnchor']=$body['draftAnchor']??null;
        $comparison['draftDaySlot']=($body['draftDaySlot']??null)===true;
    }
    if ($body['row']<0 && ($body['draftTransit']??false)===true) $comparison['draftTransit']=true;
    if ($createdInTransit) $comparison['createdInTransit']=true;
    if ($formulaField) $comparison['tripFormula']=$formula;
    if ($copiedExpense!==null) $comparison['copiedExpense']=$copiedExpense;
    if ($expenseVatInput!==null) {
        if ($formula!==null && $expenseVatInput['side']!=='gross') {
            throw new ApiError('invalid_expense_vat','Формулу расхода введите в поле «Расход с НДС».');
        }
        $comparison['expenseVat']=$expenseVatInput;
    }
    if (array_key_exists('tripChargeOption',$body)) {
        $option=$body['tripChargeOption'];
        $variants=WORKSPACE_TRIP_CHARGE_VARIANTS[$body['column']]??null;
        if ($data['table']['slug']!=='vyvoz' || $body['reset'] || $clear
            || $variants===null || !is_string($option) || ($option!=='' && !isset($variants[$option]))) {
            throw new ApiError('invalid_trip_charge','Выберите вид услуги из списка.');
        }
        $comparison['tripChargeOption']=$option;
    }
    if (!$clear && $data['table']['slug']==='vyvoz' && $body['column']==='M' && !empty($current['catalogBindings']['M']) &&
        $pasteData===null && !array_key_exists('dropoffDetails',$body)) {
        throw new ApiError('invalid_dropoff','Откройте поле «Сдача» и выберите точку из справочника.');
    }
    if (array_key_exists('dropoffDetails',$body)) {
        if ($data['table']['slug']!=='vyvoz' || $body['column']!=='M' || $body['reset'] ||
            isset($body['paste']) || empty($current['catalogBindings']['M']) || $body['value']==='') {
            throw new ApiError('invalid_dropoff','Выберите точку сдачи.');
        }
        $comparison['dropoffDetails']=workspace_dropoff_flight_details($body['dropoffDetails']);
    }
    foreach (WORKSPACE_TRIP_ORDERED_EDO_PARTIES as $column=>$definition) {
        $input=$definition['input'];
        if (!array_key_exists($input,$body)) continue;
        $binding=$data['table']['slug']==='vyvoz' ? (vitrine_catalog_links($data['table'])[$column]??null) : null;
        if (($binding['kind']??null)!=='edo-counterparties' || $body['column']!==$column || $body['reset'] || $clear || isset($body['paste'])) {
            $name=workspace_trip_edo_party_names($column)['field'];
            throw new ApiError($column==='AG' ? 'invalid_observers' : 'invalid_consignees',
                'Откройте поле «'.$name.'» и выберите записи.');
        }
        workspace_require('catalog',(string)$binding['id'],'view',$data['table']['id']);
        $comparison[$input]=workspace_trip_ordered_party_input($column,$body[$input]);
    }
    if (array_key_exists('unloadPoints',$body)) {
        if ($data['table']['slug']!=='vyvoz' || $body['column']!=='K' || $body['reset'] ||
            isset($body['paste']) || empty($current['catalogBindings']['K'])) {
            throw new ApiError('invalid_unload_points','Откройте поле «Выгрузка» и выберите точки.');
        }
        $comparison['unloadPoints']=workspace_trip_unload_input($body['unloadPoints']);
    }
    if ($compactInteger || in_array($compactKind,['decimal-weight','cargo-weights','cargo-value'],true)) $comparison['comparisonOriginal']=$body['reset']
        ? $original : (vitrine_compact_input($original,$compactKind)??$original);
    if (isset($pasteData['copiedTripTransport'])) {
        $result=workspace_trip_transport_copy_save($data['table'],$current,$body,$pasteData['copiedTripTransport'],
            $deliveryRequest,$rangeEdit,$pasteData['copiedTripBrands'],$collectCarrierEffect);
    } else {
        $result = vitrine_store(['action'=>'save','source'=>$data['sourceKey'],'sheet'=>$data['sheetKey'],'row'=>$body['row'],'column'=>$body['column'],'value'=>$body['value'],'revision'=>$body['revision'],'reset'=>$body['reset'],'original'=>$original,'baseHash'=>$body['baseHash'],'statusId'=>$statusId,'requestId'=>$body['requestId']??null,'editAction'=>$body['editAction']??($body['reset']?'reset':(isset($body['paste'])?'paste':'edit')),'currentValue'=>$current['values'][$body['column']]??'','compactKind'=>$compactKind]+$orderEdit+$fieldColorEdit+$comparison,table:$rangeEdit ? $data['table'] : null,
            deliveryRequest:$deliveryRequest,rangeDeliveryChecked:$rangeEdit,batchTripDateEvents:$batchTripDateEvents,
            replaceTripExpense:$replaceTripExpense);
    }
    $result['value']=vitrine_compact_display($result['value'],$compactKind);
    if (($current['kinds'][$body['column']] ?? '') === 'slot') {
        $result['value'] = vitrine_slot_input($result['value']) ?? $result['value'];
    }
    if (!empty($result['fleetDocumentsChanged']) && workspace_fleet_trip_documents_can_view($data['table']['id'])) {
        header('Cache-Control: no-store');
        $result['fleetDocumentValue']=workspace_fleet_trip_documents_for_row($result['createdRow']??$body['row'],false)??'';
    }
    $statusColor = null; $resultStatusId = null;
    if ($body['column']==='A') foreach ($data['statuses'] as $status) {
        if (vitrine_status_key($status['name'])!==vitrine_status_key($result['value']) ||
            ($data['table']['slug']==='vyvoz' && workspace_trip_cancelled_name($status['name']) && empty($result['tripCancelled']))) continue;
        $statusColor=$status['color'];
        $resultStatusId=$status['id'];
    }
    return $result + ['original'=>$original,'baseHash'=>$current['baseHash'],'conflict'=>false,'statusColor'=>$statusColor,'statusId'=>$resultStatusId];
}

function render_vitrine(bool $roleMatrixView=false,bool $analyticsView=false,?string $onecView=null,bool $ipReportsView=false,bool $terminalInvoiceView=false,bool $carrierRegisterView=false,bool $terminalReceivedView=false,?string $diadocInvoiceTab=null,bool $invoiceTemplatesView=false,?array $tripRegistrySource=null,bool $diadocInvoiceInbox=false): void {
    $tripRegistryView=$tripRegistrySource!==null;
    if (!$tripRegistryView && !$roleMatrixView && !$analyticsView && !$ipReportsView && !$terminalInvoiceView && !$carrierRegisterView && $onecView===null && !isset($_GET['catalog'])
        && ($_GET['table']??'vyvoz')==='vyvoz' && ($_GET['tripView']??null)==='etrn') {
        require_once __DIR__.'/WorkspaceTripEtrn.php';
        workspace_trip_etrn_require(workspace_table('vyvoz'));
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        throw new ApiError('method_not_allowed', 'Доступен только просмотр.', 405);
    }
    $billingView=!$tripRegistryView && !$invoiceTemplatesView && !$terminalInvoiceView && !$carrierRegisterView && $onecView===null
        && !$roleMatrixView && !$analyticsView && !$ipReportsView
        && ($_GET['table']??null)==='vyvoz' && ($_GET['tripView']??null)==='client-billing'
        && !isset($_GET['catalog']) && !isset($_GET['quickCatalog']);
    if ($billingView) workspace_role_matrix_require('trip.billing.view');
    $tripViewFragment=!$tripRegistryView && !$invoiceTemplatesView && !$terminalInvoiceView && !$carrierRegisterView && $onecView===null && !$analyticsView && !$ipReportsView && !$billingView
        && ($_SERVER['HTTP_ACCEPT']??'')==='application/vnd.dltk.trip-view+json';
    if ($tripViewFragment) {
        $requested=$_GET['tripView']??null;
        if (($_GET['table']??null)!=='vyvoz' || isset($_GET['catalog']) || isset($_GET['quickCatalog'])
            || !is_string($requested) || ($requested!=='main' && !isset(WORKSPACE_TRIP_VIEW_COLUMNS[$requested]))) {
            throw new ApiError('invalid_trip_view','Не найден выбранный вид Автовывоза.',404);
        }
        header('Cache-Control: no-store');
    }
    if (!$tripRegistryView && !$terminalInvoiceView && !$carrierRegisterView && !$roleMatrixView && !$analyticsView
        && !$ipReportsView && $onecView===null && !isset($_GET['catalog']) && !isset($_GET['quickCatalog'])
        && ($_GET['tripView']??null)==='ezz' && ($_GET['table']??null)==='vyvoz') {
        workspace_ezz_require(workspace_table('vyvoz'),($_GET['archive']??null)==='1');
    }
    header('Vary: Accept',false);
    $eventCursor=workspace_realtime_restricted() ? 0
        : (int)wquery('SELECT COALESCE(MAX(id),0) FROM outbox_events')->fetchColumn();
    $error = null;
    $data = ['columns'=>[], 'rows'=>[], 'lastSuccess'=>null, 'sheetTitle'=>'ВЫВОЗ'];
    $directory = match(true) {
        $onecView!==null=>$onecView, $roleMatrixView=>'role-access', $analyticsView=>'analytics', $ipReportsView=>'ip-reports',
        $invoiceTemplatesView=>'invoice-templates', ($tripRegistryView || $terminalInvoiceView || $carrierRegisterView || $billingView)=>null,
        default=>vitrine_directory_requested(),
    };
    $embeddedCatalog = !$tripRegistryView && !$invoiceTemplatesView && !$terminalInvoiceView && !$carrierRegisterView && $onecView===null && !$analyticsView && !$ipReportsView && isset($_GET['quickCatalog']);
    if ($embeddedCatalog) {
        vitrine_quick_catalog_validate_directory($_GET['quickCatalog'],$directory);
        if ($_GET['quickCatalog']==='K' && !isset($_GET['client'])) {
            throw new ApiError('invalid_unload_client','Откройте точки выгрузки для выбранного клиента.');
        }
        app_frame_headers(true);
    }
    if ($directory==='entries' && is_scalar($_GET['id']??null)) {
        $kind=wquery('SELECT kind FROM catalogs WHERE id=?',[(int)$_GET['id']])->fetchColumn();
        $analyticsWeek=$_GET['analyticsWeek']??null;
        if (!$embeddedCatalog && $kind==='margin-rules' && workspace_trip_move_date_valid($analyticsWeek)
            && workspace_role_matrix_can('analytics.view')
            && vitrine_analytics_margin_catalog(vitrine_bound_catalog_menu(workspace_tables()))===(int)$_GET['id']) {
            header('Cache-Control: no-store');
            header('Location: '.app_url_path('/analytics?report=exceptions&date='.$analyticsWeek.'&editMarginRules=1'),true,302);
            return;
        }
        if (is_string($kind) && workspace_fleet_retired_kind($kind)) {
            $catalogKind=in_array($kind,['drivers-detailed','drivers-legacy'],true) ? 'fleet-drivers' : 'carriers';
            $url='/vitrine?catalog=entries&id='.workspace_fleet_catalog($catalogKind);
            header('Location: '.app_url_path($url),true,302);
            return;
        }
    }
    try {
        if ($tripRegistryView) {
            $data=trip_registry_page($tripRegistrySource);
        } elseif ($terminalInvoiceView) {
            require_once __DIR__.'/WorkspaceTerminalInvoiceGrids.php';
            $data['table']=terminal_invoice_grid(isset($_GET['id']),$terminalReceivedView,$diadocInvoiceTab==='terminals');
            $data['preferences']=terminal_invoice_preferences($data['table']);
            $data['columns']=$data['table']['columns'];
            $data['palette']=workspace_palette();
        } elseif ($carrierRegisterView) {
            $data['table']=workspace_carrier_register_grid(workspace_table('vyvoz'),$diadocInvoiceTab);
            if (in_array($diadocInvoiceTab,['carriers','sent','archive'],true)) $data['preferences']=workspace_carrier_register_preferences($data['table']);
            $data['columns']=$data['table']['columns'];
            $data['palette']=workspace_palette();
        } elseif ($roleMatrixView) {
            $data['table']=['id'=>0,'slug'=>'role-access','title'=>'Права доступа','directoryKey'=>'role-access','columns'=>[]];
        } elseif ($analyticsView) {
            $data['table']=['id'=>0,'slug'=>'analytics','title'=>'Сводный отчёт','directoryKey'=>'analytics','columns'=>[]];
        } elseif ($invoiceTemplatesView) {
            $data['invoiceTemplates']=client_invoice_page($_GET);
            $data['table']=$data['invoiceTemplates']['baseState']!==null
                ? client_invoice_base_grid($data['invoiceTemplates']['editorClient']) : client_invoice_list_grid();
            $data['columns']=$data['table']['columns'];
            $data['preferences']=workspace_preferences($data['table']);
        } elseif ($ipReportsView) {
            $data['table']=['id'=>0,'slug'=>'ip-reports','title'=>'ИП','directoryKey'=>'ip-reports','columns'=>[]];
            require_once __DIR__.'/WorkspaceIpReports.php';
            $redirect=workspace_ip_retired_expense_url($_GET);
            if ($redirect!==null) {
                header('Location: '.app_url_path($redirect),true,302);
                return;
            }
            $ipReport=workspace_ip_reports_page($_GET);
        } elseif ($billingView) {
            require_once __DIR__.'/WorkspaceTripBilling.php';
            $data=trip_billing_page($_GET);
        } elseif ($directory) {
            $data = workspace_column_filtered_directory($directory);
        } else {
            if (array_key_exists('archive',$_GET) && workspace_international_table(workspace_requested_table_slug())) {
                $table=workspace_table();
                $query=$_GET;
                unset($query['archive']);
                $query['table']=$table['slug'];
                header('Location: '.app_url_path('/vitrine?'.http_build_query($query)),true,302);
                return;
            }
            $data = vitrine_workspace_view_data(null,($_GET['archive']??null)==='1');
        }
        if (($data['table']['catalogKind']??null)==='terminals-main' && ($_GET['tariffs']??null)==='1') {
            if (($_GET['storage']??null)==='1') {
                header('Location: '.app_url_path('/vitrine?table=vyvoz'),true,302);
                return;
            }
            $catalogId=(int)$data['table']['catalogId'];
            require_once __DIR__.'/WorkspaceTerminalTariffs.php';
            $data['terminalTariffs']=workspace_terminal_tariffs($catalogId,$_GET);
            $data['table']=workspace_terminal_tariff_grid($data['table'],$data['terminalTariffs']['terminalOptions']);
            $data['columns']=[];
            $data['rows']=$data['rowIds']=[];
            $data['catalogGrid']['canEdit']=false;
            $data['catalogGrid']['relatedLabel']=null;
        }
    }
    catch (Throwable $e) {
        if ($tripViewFragment || (!$embeddedCatalog && $e instanceof ApiError
            && $e->publicCode==='forbidden' && $e->httpStatus===403 && ($billingView || app_is_html_navigation()))) throw $e;
        http_response_code($directory && $e instanceof ApiError ? $e->httpStatus : 503);
        $error = $e instanceof ApiError ? $e->publicMessage : 'Не удалось прочитать данные. Проверьте доступность локальной базы и обновите страницу.';
    }
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__.'/../views/vitrine.php';
}
