<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripExpenseVat.php';
require_once __DIR__.'/WorkspaceTripFormula.php';
require_once __DIR__.'/WorkspaceVitrineCatalogLinks.php';
require_once __DIR__.'/WorkspaceTripDates.php';
require_once __DIR__.'/WorkspaceTripInitialWindow.php';
require_once __DIR__.'/WorkspaceTripStorage.php';
require_once __DIR__.'/WorkspaceTripChargeRates.php';
require_once __DIR__.'/WorkspaceTripServicesCopy.php';
require_once __DIR__.'/WorkspaceTripInvoices.php';
require_once __DIR__.'/WorkspaceTripTransport.php';
require_once __DIR__.'/WorkspaceTripExpenseMax.php';
require_once __DIR__.'/WorkspaceTripExpenseAttempts.php';
require_once __DIR__.'/WorkspaceTripLogist.php';
require_once __DIR__.'/WorkspaceVitrineImportDisplay.php';

const WORKSPACE_AVTOVYVOZ_PAGE_SIZE = 32;

function vitrine_requested_records(array $table,array $wanted,bool $archive,bool $fullArchive=false,int $importDisplayVersion=0): array {
    if (!$wanted) return [];
    $args=[$table['id'],(int)$archive,...$wanted];
    $slots=implode(',',array_fill(0,count($wanted),'?'));
    $where="r.table_id=? AND r.archived=? AND r.row_num IN ($slots)";
    if ($archive) {
        $visible=workspace_archive_row_visible();
        $where.=' AND '.$visible;
        if (!$fullArchive) {
            $archiveOffset=WORKSPACE_MANIFEST_LIMIT-1;
            $where.=" AND r.row_num>=COALESCE((SELECT r.row_num FROM records r
                WHERE r.table_id=? AND r.archived=1 AND $visible ORDER BY r.row_num DESC LIMIT 1 OFFSET $archiveOffset),0)";
            $args[]=$table['id'];
        }
    }
    $order=!$archive && $table['slug']==='vyvoz' ? 'ASC' : 'DESC';
    if ($importDisplayVersion && vitrine_import_display_enabled($importDisplayVersion)) {
        return vitrine_import_display_read('r.id,r.row_num,r.values_json,r.baseline_json','FROM records r',
            "WHERE $where ORDER BY r.row_num $order",$args,true,minimumVersion:$importDisplayVersion)->fetchAll();
    }
    return wquery("SELECT r.* FROM records r WHERE $where ORDER BY r.row_num $order",$args)->fetchAll();
}

function vitrine_trip_driver_card(int $number,bool $archive): array {
    $table=workspace_table();
    if ($table['slug']!=='vyvoz') {
        throw new ApiError('not_found','Карточка рейса недоступна.',404);
    }
    workspace_require('field','O','view',$table['id']);
    $row=vitrine_data([$number],$archive,includeViewOptions:false)['rows'][0]??null;
    if (!$row || $row['rowIndex']!==$number) throw new ApiError('not_found','Рейс не найден.',404);
    return ['sections'=>vitrine_trip_driver_sections($table,$row)];
}

function vitrine_trip_driver_sections(array $table,array $row,?int $selectedDriver=null,?int $selectedCarrier=null): array {
    $canSeeDriver=workspace_can('field','P','view',$table['id']);
    $name=$canSeeDriver ? ($row['values']['P']??'') : '';
    $phones=workspace_can('field','Q','view',$table['id']) ? ($row['values']['Q']??'') : '';
    $transport=[];
    if (workspace_can('field','S','view',$table['id'])) $transport['Перевозчик']=$row['values']['S']??'';
    $transport['Машина']=$row['values']['O']??'';
    if (isset($transport['Перевозчик'])) $transport+=workspace_trip_transport_brands($table,$row,$selectedCarrier);
    $sections=['Автотранспорт'=>$transport];
    if ($canSeeDriver) $sections['Водитель']=['ФИО'=>$name];
    if (workspace_can('field','Q','view',$table['id'])) $sections['Водитель']['Телефоны']=$phones;
    if ($canSeeDriver && workspace_fleet_trip_documents_can_view($table['id'])) {
        $driver=$selectedDriver;
        if ($driver===null) {
            $reference=$row['references']['P']??null;
            $drivers=workspace_fleet_catalog('fleet-drivers');
            $driver=($reference['catalogId']??null)===$drivers ? $reference['id'] : 0;
            if (!$driver && !empty($row['recordId']) && empty($row['edits']['P']['active'])) {
                $driver=(int)wquery("SELECT o.entry_id FROM fleet_trip_origins o JOIN catalog_entries e ON e.id=o.entry_id
                    WHERE o.record_id=? AND o.field_key='P' AND e.catalog_id=?",[$row['recordId'],$drivers])->fetchColumn();
            }
        }
        $documents=$driver ? workspace_fleet_document_state(0,$driver,false)['values'] : null;
        $legacy=null;
        $legacySource=$row['values']['R']??'';
        if (!$driver && $selectedDriver===null && $legacySource!=='') {
            $legacy=workspace_fleet_legacy_trip_documents($legacySource);
            $documents=$legacy['values'];
        }
        if ($documents!==null) {
            $sections['Водитель']['Дата рождения']=$documents['P'];
            $labels=workspace_fleet_document_labels();
            foreach (['Паспорт'=>['J','N','O'],'Водительское удостоверение'=>['K','L','M']] as $section=>$fields) {
                foreach ($fields as $key) $sections[$section][$labels[$key]]=$documents[$key];
            }
            if ($driver) {
                $requisites=workspace_driver_directory_requisites([$driver])[$driver]??[];
                $directoryFields=workspace_driver_directory_fields();
                foreach (['J','N'] as $column) {
                    if (!empty($requisites[$column])) $sections['Паспорт'][$directoryFields[$column][0]]=$requisites[$column];
                }
            }
            $sections['Паспорт']+=$legacy['additional']??[];
            if (($legacy['remaining']??'')!=='') $sections['Документы из рейса']=['Данные'=>$legacy['remaining']];
        }
    }
    return $sections;
}

function vitrine_trip_compact_inputs(array $columns): array {
    $compactInputs=[];
    $labels=array_column($columns,'label','letter');
    foreach (['F'=>['дата','date'],'H'=>['номер ктк','container'],
        'J'=>['вес (брутто)','decimal-weight'],'W'=>['км','distance'],'X'=>['доход','money'],
        'Y'=>['расход','money'],'Z'=>['маржа','money']] as $letter=>[$label,$kind]) {
        if (mb_strtolower(trim($labels[$letter]??''))===$label) $compactInputs[$letter]=$kind;
    }
    if (in_array(mb_strtolower(trim($labels['G']??'')),['время','время загрузки'],true)) $compactInputs['G']='time-range';
    foreach (['AH'=>'cargo-value','AI'=>'cargo-weights'] as $letter=>$kind) {
        if (isset($labels[$letter])) $compactInputs[$letter]=$kind;
    }
    foreach (WORKSPACE_TRIP_STORAGE_DATES as $letter=>$label) {
        if (mb_strtolower(trim($labels[$letter]??''))===$label) $compactInputs[$letter]='date';
    }
    return $compactInputs;
}

function vitrine_filter_cell_metadata(?string $blob,array $indexes): array {
    if (!$blob) return [];
    $json=@gzuncompress($blob);
    if ($json===false) return blob_json($blob);
    // Imported snapshots contain a top-level map of column numbers to cell objects.
    // Skip nested objects and strings so only the requested cells need to be decoded.
    $pattern=<<<'REGEX'
~(?:\A\s*\{|\G,)\s*"(?<index>\d+)"\s*:\s*(?<cell>(?&object))\s*
(?(DEFINE)
    (?<string>"(?:[^"\\]++|\\.)*+")
    (?<object>\{(?:[^"{}]++|(?&string)|(?&object))*+\})
)~xs
REGEX;
    if (!preg_match_all($pattern,$json,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)) {
        return json_decode($json,true,512,JSON_THROW_ON_ERROR);
    }
    [$last,$offset]=end($matches)[0];
    if (trim(substr($json,$offset+strlen($last)))!=='}') return json_decode($json,true,512,JSON_THROW_ON_ERROR);
    $cells=[];
    foreach ($matches as $match) {
        $index=(int)$match['index'][0];
        if (isset($indexes[$index])) $cells[$index]=json_decode($match['cell'][0],true,512,JSON_THROW_ON_ERROR);
    }
    return $cells;
}

function vitrine_pickup_terminal_filter_values(array $table,array $wanted,bool $archive): Generator {
    $slots=implode(',',array_fill(0,count($wanted),'?'));
    $visibility=$archive ? workspace_archive_row_visible() : 'r.row_num>1';
    $order=$archive ? 'DESC' : 'ASC';
    $rows=vitrine_import_display_read("r.row_num,e.name AS reference_name,v.record_id AS has_version,v.active,v.value AS edit,
        IF(e.id IS NULL AND v.record_id IS NULL,JSON_EXTRACT(r.values_json,'$.E'),NULL) AS current_e,
        IF(e.id IS NULL AND v.active=0,JSON_EXTRACT(r.baseline_json,'$.E'),NULL) AS baseline_e",
        "FROM records r
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='E'
        LEFT JOIN record_references rr ON rr.record_id=r.id AND rr.field_key='E'
        LEFT JOIN catalog_entries e ON e.id=rr.entry_id",
        "WHERE r.table_id=? AND r.archived=? AND r.row_num IN ($slots) AND $visibility ORDER BY r.row_num $order",
        [$table['id'],(int)$archive,...$wanted],true,'e.id IS NULL AND (v.record_id IS NULL OR v.active=0)');
    $terminalIndex=column_number('E');
    foreach ($rows as $row) {
        if ($row['reference_name']!==null) {
            $value=$row['reference_name'];
        } elseif ($row['active']) {
            $value=$row['edit'];
        } else {
            $display=isset($row['import_display'])
                ? (json_decode($row['import_display'],true,512,JSON_THROW_ON_ERROR)[$terminalIndex]??null)
                : display_cell(vitrine_cell_metadata(vitrine_filter_cell_metadata($row['metadata_zlib'],[$terminalIndex=>true]),'E'));
            $saved=$row['has_version']===null ? $row['current_e'] : $row['baseline_e'];
            $value=$display ?? json_decode($saved??'null',true);
        }
        yield (int)$row['row_num']=>['E'=>workspace_string($value)];
    }
}

function vitrine_data(?array $requestedRows=null,bool $archive=false,?array $filterColumns=null,?array $table=null,
    bool $includeViewOptions=true,bool $includeTerminalItems=false,bool $includeAnalyticsContext=false,bool $fullArchive=false,
    bool $includeStoredStorageAmount=false,bool $ezzOnly=false,?array $initialPreferences=null,bool $includeDriverNameParts=false): array {
    return workspace_with_access_snapshot(static fn(): array=>
        vitrine_project_data($requestedRows,$archive,$filterColumns,$table,$includeViewOptions,$includeTerminalItems,
            $includeAnalyticsContext,$fullArchive,$includeStoredStorageAmount,$ezzOnly,$initialPreferences,$includeDriverNameParts));
}

function vitrine_project_data(?array $requestedRows,bool $archive,?array $filterColumns,?array $table,
    bool $includeViewOptions,bool $includeTerminalItems=false,bool $includeAnalyticsContext=false,bool $fullArchive=false,
    bool $includeStoredStorageAmount=false,bool $ezzOnly=false,?array $initialPreferences=null,bool $includeDriverNameParts=false): array {
    $t=$table??workspace_table();
    if ($archive || ($_GET['archive']??null)==='all') workspace_require_table_archive($t['slug']);
    $columns=array_values(array_filter($t['columns'],fn($f)=>workspace_vitrine_field_visible($f,$t['id'])));
    if ($ezzOnly) $filterColumns=array_fill_keys(WORKSPACE_EZZ_COLUMNS,true);
    $projecting=$filterColumns!==null;
    $isAvtovyvoz=$t['slug']==='vyvoz';
    $compactInputs=$isAvtovyvoz ? vitrine_trip_compact_inputs($columns)
        : ($t['slug']===WORKSPACE_INTERNATIONAL_TABLE ? array_fill_keys(
            !empty($t['internationalRegisters']) ? ['C','Z','AA','AB','AC','AD','AE','AF','AM','AO'] : ['C'],'documentDate')
            : ($t['slug']===WORKSPACE_INTERNATIONAL_REQUESTS ? ['B'=>'documentDate'] : []));
    $slots=array_column(array_filter($columns,static fn(array $column): bool=>mb_strtolower(trim($column['label']))==='слот'),null,'letter');
    $singleLine=array_fill_keys(array_column(array_filter($columns,
        static fn(array $column): bool=>mb_strtolower(trim($column['label']))==='релиз'),'letter'),true);
    $links=vitrine_catalog_links($t);
    if (!empty($t['internationalRegisters'])) require_once __DIR__.'/WorkspaceInternationalRegisters.php';
    $customerEmails=[];
    if (!$projecting && !empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE) {
        $customerEmails=workspace_international_customer_emails($t);
    }
    $genericBindings=array_diff_key(vitrine_generic_catalog_bindings($t),$links);
    $blockedGeneric=array_filter($genericBindings,
        static fn(int $catalog): bool=>!workspace_can('catalog',(string)$catalog,'view',$t['id']));
    $storageCatalog=workspace_trip_storage_catalog($t,$columns,$links);
    $storageEnabled=workspace_trip_storage_enabled($t);
    $servicesEnabled=workspace_trip_services_enabled($t);
    $terminalTotalColumns=$isAvtovyvoz
        ? array_intersect_key(WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS,array_fill_keys(array_column($columns,'letter'),true)) : [];
    $readInvoiceTotals=in_array($_GET['tripView']??null,['counterparty-settlements','etrn'],true);
    $terminalTotalsRequested=$terminalTotalColumns && ($projecting
        ? array_intersect_key($terminalTotalColumns,$filterColumns)!==[] : $readInvoiceTotals);
    $visibleFields=array_fill_keys(array_column($columns,'letter'),true);
    $readEtrnIssuer=$isAvtovyvoz && !$archive && isset($visibleFields['DX'])
        && in_array($_GET['tripView']??'',['','main','etrn','ezz'],true) && !$ezzOnly;
    if ($readEtrnIssuer) require_once __DIR__.'/WorkspaceTripEtrn.php';
    $readTripLogist=$isAvtovyvoz && isset($visibleFields['AM']) && (!$projecting || isset($filterColumns['AM']));
    $editTripLogist=$readTripLogist && !$projecting && !$archive;
    $invoiceMargins=$isAvtovyvoz && ($projecting || $readInvoiceTotals)
        ? array_intersect_key(WORKSPACE_TRIP_INVOICE_MARGIN_FIELDS,$visibleFields,$filterColumns??$visibleFields) : [];
    $invoiceComparisons=$isAvtovyvoz && !$projecting && ($_GET['tripView']??null)==='counterparty-settlements'
        ? array_diff_key(WORKSPACE_TRIP_INVOICE_GROUPS,['idle'=>true]) : [];
    $invoiceMarginInputs=[];
    foreach ($invoiceMargins as $field=>$margin) {
        $inputs=array_fill_keys($margin['input'],true);
        if (!array_diff_key($inputs,$visibleFields)) $invoiceMarginInputs[$field]=$inputs;
    }
    $servicesAccess=$servicesEnabled && (!$projecting || isset($filterColumns['BL']) || $terminalTotalsRequested)
        ? workspace_trip_services_access($t,$archive) : [];
    $operations=array_filter($columns,static fn(array $column): bool=>isset($column['tripServiceOperation']));
    $serviceExtras=in_array(true,array_column($columns,'tripServiceSubtotal'),true);
    $calculated=$storageEnabled ? workspace_trip_calculation_columns($storageCatalog,array_column($columns,'letter'),$servicesEnabled,$serviceExtras) : [];
    $calculateProjection=$projecting && (array_intersect_key($calculated,$filterColumns)!==[] || $terminalTotalsRequested);
    if ($projecting) {
        $operations=array_intersect_key($operations,$filterColumns);
        if (!$calculateProjection) {
            $storageCatalog=null;
            $calculated=[];
        }
    }
    $fullStorageAccess=!empty($calculated['BF']['field']);
    $numericInputs=$storageEnabled ? WORKSPACE_TRIP_CALC_INPUTS : [];
    $singleLine+=array_fill_keys(array_keys($numericInputs),true);
    if ($isAvtovyvoz) {
        $singleLine+=array_fill_keys(array_keys(WORKSPACE_TRIP_INVOICE_NUMBERS),true);
        $numericInputs+=array_fill_keys(array_keys(WORKSPACE_TRIP_INVOICE_AMOUNTS),'money');
        $numericInputs+=array_fill_keys(array_keys($invoiceMargins),'money');
    }
    $orderStatusEnabled=!$projecting && isset($links['B']) && workspace_can('field','B','view',$t['id'])
        && workspace_client_order_status_can_view($t);
    $fieldColorLists=[];
    foreach ($projecting ? [] : workspace_trip_field_status_directories() as $column=>$details) {
        if (workspace_trip_field_status_can($t,$column,'view')) {
            $fieldColorLists[$column]=['label'=>$details['label'],'directory'=>$details['directory'],
                'statuses'=>workspace_active_client_order_statuses(false,$details['directory'])];
        }
    }
    $derivedByColumn=vitrine_derived_catalog_columns($links);
    $tripVatEnabled=$isAvtovyvoz && workspace_trip_margin_enabled($t);
    $showMargin=(!$projecting || isset($filterColumns['X']) || isset($filterColumns['Y']) || isset($filterColumns['Z']))
        && isset($compactInputs['Z']) && $tripVatEnabled;
    $showMarginColor=!$projecting && $showMargin && isset($visibleFields['F'],$visibleFields['X'],$visibleFields['Y']);
    $marginRules=$showMarginColor ? workspace_margin_rule_editions($t['id']) : [];
    $carrierVatRates=$isAvtovyvoz && isset($visibleFields['Y']) && !$ezzOnly ? workspace_expense_vat_carrier_rates() : [];
    if ($showMargin) {
        $derivedByColumn['Z']=['source'=>'Маржа без НДС','empty'=>'Укажите доход, расход и ставку НДС перевозчика','field'=>'X Y'];
    }
    $derivedByColumn+=$calculated;
    foreach ($invoiceMargins as $field=>$margin) {
        $derivedByColumn[$field]=['source'=>'Счёт клиенту минус счёт от контрагента',
            'empty'=>'Появится, когда указаны обе суммы счетов.','field'=>implode(' ',$margin['input'])];
    }
    $terminalTotalsDerived=[];
    if ($terminalTotalsRequested) {
        $terminalTotalInputs=trim('B BL '.($calculated['BL']['field']??''));
        $terminalTotalEmptyLabels=[
            'DC'=>'Появится после расчёта суммы клиенту в «Итоге ТО».',
            'DD'=>'Появится после расчёта оплаты терминалу в «Итоге ТО».',
            'DE'=>'Появится после расчёта дохода и расхода ТО.',
        ];
        foreach (array_keys($terminalTotalColumns) as $letter) {
            $terminalTotalsDerived[$letter]=['source'=>'Расчёт рейса','empty'=>$terminalTotalEmptyLabels[$letter],
                'field'=>$terminalTotalInputs];
        }
        $derivedByColumn+=$terminalTotalsDerived;
        $numericInputs+=array_fill_keys(array_keys($terminalTotalColumns),'money');
    }
    $documentsColumn=$links['P']['documentsTarget']??null;
    $canViewDocuments=$documentsColumn!==null && (!$projecting || isset($filterColumns[$documentsColumn])) && workspace_fleet_trip_documents_can_view($t['id']);
    $canEditTransport=!$projecting && !$archive && workspace_trip_transport_can_edit($t,$links);
    $canChooseDriver=$canEditTransport && workspace_trip_transport_can_choose_driver($t,$links);
    foreach ($projecting ? [] : array_keys($columns) as $index) {
        $column=&$columns[$index];
        if ($servicesEnabled && (in_array($column['letter'],WORKSPACE_TRIP_SERVICE_FIELDS,true) || isset($column['tripServiceOperation']))) {
            $column['tripServiceResult']=true;
            $column['derivedSource']='Услуги терминала';
            $column['derivedEmptyLabel']=WORKSPACE_TRIP_SERVICE_RESULT_NOTE;
        }
        if ($servicesEnabled && isset(WORKSPACE_TRIP_STORAGE_DATES[$column['letter']])) {
            $column['tripStorageDate']=true;
            $column['readOnly']=WORKSPACE_TRIP_SERVICE_RESULT_NOTE;
        }
        if ($servicesAccess && $column['letter']==='BL') $column['tripServicesCard']=true;
        if ($canEditTransport && $column['letter']==='O') $column['tripTransportCard']=true;
        if ($editTripLogist && $column['letter']==='AM') $column['tripLogistEditor']=true;
        if (($canEditTransport && in_array($column['letter'],['O','S'],true)) ||
            ($canChooseDriver && $column['letter']==='P')) {
            $column['tripTransportEditor']=true;
        }
        if ($isAvtovyvoz && $column['letter']==='O') {
            $column['tripDriverCard']=true;
            $column['tripVehicleDriver']=workspace_can('field','P','view',$t['id']);
        }
        if (isset($links['P']) && $column['letter']==='P') $column['readOnly']=VITRINE_TRIP_DRIVER_READ_ONLY;
        if (isset($links['S']) && $column['letter']==='S') $column['readOnly']=VITRINE_TRIP_CARRIER_READ_ONLY;
        if ($column['letter']===$documentsColumn) {
            $column['export']=false;
            $column['fleetDocumentsVisible']=$canViewDocuments;
        }
        if(isset($derivedByColumn[$column['letter']])){
            $link=$derivedByColumn[$column['letter']];
            $column['derivedSource']=$link['source'];
            $column['derivedEmptyLabel']=$link['empty'];
            $column['derivedFrom']=$link['field'];
            if (($link['kind']??null)==='unload-points') $column['tripUnloadContacts']=true;
        }
    }
    unset($column);
    $dependentLinks=array_filter($links,static fn(array $link): bool=>isset($link['target'])&&
        $link['kind']!=='unload-points' && (!$projecting || isset($filterColumns[$link['target']])) &&
        ($link['target']!==WORKSPACE_TRIP_OBSERVER_EDO_COLUMN || isset($visibleFields[$link['target']])));
    $valueFields=$filterColumns;
    if ($projecting) {
        $valueFields+=$dependentLinks;
        if ($storageEnabled && array_intersect_key($filterColumns,WORKSPACE_TRIP_TERMINAL_FIELDS)) $valueFields['E']=true;
        foreach ($invoiceMarginInputs as $inputs) $valueFields+=$inputs;
        if ($showMargin) $valueFields+=['X'=>true,'Y'=>true];
        if ($calculateProjection) {
            // A narrow filter needs the originals of its inputs, not the unrelated imported cells.
            $valueFields+=['B'=>true]+array_fill_keys(WORKSPACE_TRIP_STORAGE_INPUTS,true);
            foreach ($calculated as $field=>$calculation) {
                $valueFields[$field]=true;
                if ($calculation['field']!=='') $valueFields+=array_fill_keys(explode(' ',$calculation['field']),true);
            }
        }
        if ($operations) $valueFields+=array_fill_keys(WORKSPACE_TRIP_SERVICE_FIELDS,true);
    }
    $valueColumns=$projecting
        ? array_filter($columns,static fn(array $column): bool=>isset($valueFields[$column['letter']])) : $columns;
    $metadataIndexes=$projecting
        ? array_fill_keys(array_map('column_number',array_diff(array_column($valueColumns,'letter'),['U2'])),true) : [];
    $needsManifest=$requestedRows===null || (!$isAvtovyvoz && $filterColumns===null);
    $initialGrid=$requestedRows===null && $isAvtovyvoz && !$archive && (!$projecting || $ezzOnly)
        ? workspace_trip_view_grid($t) : null;
    $preferences=$initialGrid ? ($initialPreferences??workspace_preferences($initialGrid)) : null;
    $manifest=$needsManifest ? workspace_manifest_payload($t,$archive,$preferences['settings']['groupTripsByDate']??null) : ['rowIds'=>[]];
    $rowIds=$manifest['rowIds'];
    $canManageRows=!$projecting && workspace_can('table',(string)$t['id'],'edit',$t['id']);
    $tripRowMenu=!$projecting && workspace_vitrine_supports_row_selection($t['slug'])
        ? workspace_trip_row_menu($canManageRows,$archive) : null;
    if ($tripRowMenu!==null) {
        if ($isAvtovyvoz) $tripRowMenu['history']=false;
        if (workspace_international_table($t['slug'])) $tripRowMenu['archiveToggle']=false;
        if (($_GET['archive']??null)==='all') $tripRowMenu['grey']=$tripRowMenu['delete']=false;
    }
    $height=filter_var($_GET['viewport']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>16384]]) ?: 1024;
    $viewportHint=$initialGrid ? workspace_trip_viewport_hint($initialGrid) : null;
    $documentView=$isAvtovyvoz && in_array($_GET['tripView']??null,['ezz','etrn'],true);
    $firstTodayRow=null;
    if ($initialGrid && $documentView && $viewportHint===null && !empty($manifest['tripDateGroups'])) {
        foreach ($manifest['tripDateGroups'] as $marker) {
            if (!workspace_trip_move_date_valid($marker['key']) || $marker['rowId']===null) continue;
            $firstTodayRow=$marker['rowId'];
            if ($marker['key']>=$manifest['tripDateToday']) break;
        }
    }
    if ($initialGrid && $viewportHint===null && !isset($manifest['tripDateToday']) && $rowIds &&
        !(array)($manifest['columnFilters']??[]) && !array_filter(
            array_map('workspace_vyvoz_filter',['q','tripStatus','tripClient']),static fn(string $filter): bool=>$filter!=='') &&
        workspace_can('field','F','view',$t['id'])) {
        $today=workspace_trip_today()->format('Y-m-d');
        $todayRows=array_intersect($rowIds,workspace_trip_order_members($t,[$today])[$today]);
        $firstTodayRow=reset($todayRows) ?: null;
    }
    $initialWindow=$initialGrid ? workspace_trip_initial_window($manifest,
        $canManageRows && !$documentView && isset($compactInputs['F']) && workspace_can('field','F','edit',$t['id']),
        count($manifest['tripGeneralDrafts']??[]),$viewportHint,$height,$firstTodayRow) : null;
    if ($requestedRows===null && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE && !$archive) {
        $saved=workspace_trip_viewport_hint(['tripView'=>WORKSPACE_INTERNATIONAL_TABLE]);
        $initialWindow=workspace_trip_initial_window($manifest,false,count($manifest['tripGeneralDrafts']??[]),
            $saved??['top'=>30000000],$height,groupByMonth:true)+['openAtEnd'=>$saved===null];
    }
    $initialRows=$initialWindow!==null ? array_column($initialWindow['entries'],'row') : array_slice($rowIds,0,$isAvtovyvoz ? WORKSPACE_AVTOVYVOZ_PAGE_SIZE : 100);
    $wanted=$requestedRows===null ? $initialRows
        : ($archive && $needsManifest ? array_values(array_intersect($requestedRows,$rowIds))
            : array_values(array_unique(array_filter($requestedRows,static fn($id)=>is_int($id)&&($archive||$id>1)))));
    $fullArchive=$archive && ($fullArchive || $needsManifest || $projecting || workspace_column_filters($t));
    $importDisplayVersion=$isAvtovyvoz ? vitrine_import_display_version($metadataIndexes) : 0;
    $records=vitrine_requested_records($t,$wanted,$archive,$fullArchive,$importDisplayVersion);
    if ($initialWindow!==null || ($needsManifest && !empty($manifest['tripDateGroups']))) {
        $recordsByRow=array_column($records,null,'row_num');
        $records=array_values(array_filter(array_map(static fn(int $id)=>$recordsByRow[$id]??null,$wanted)));
    }
    $documentSnapshots=$canViewDocuments ? workspace_fleet_trip_documents_values(array_column($records,'id')) : [];
    $readOnly=[];
    foreach ($columns as $column) {
        if (!$canManageRows || !workspace_can('field',$column['letter'],'edit',$t['id'])) {
            $readOnly[$column['letter']]='Эта ячейка доступна только для просмотра.';
        }
    }
    foreach ($blockedGeneric as $field=>$_) $readOnly[$field]='Нет доступа к справочнику.';
    if ($t['slug']===WORKSPACE_INTERNATIONAL_REQUESTS) foreach (WORKSPACE_INTERNATIONAL_REQUEST_DERIVED_FIELDS as $field) {
        $readOnly[$field]='Заполняется автоматически.';
    }
    $catalog=$projecting && !isset($filterColumns['A']) ? ['statuses'=>[],'palette'=>[]] :
        workspace_status_catalog($t,$t['slug']===WORKSPACE_INTERNATIONAL_TABLE && isset($visibleFields['A']));
    $byId=[];$byName=[];foreach($catalog['statuses'] as &$status){$status['id']=(int)$status['id'];$status['revision']=(int)$status['revision'];$byId[$status['id']]=$status;$byName[vitrine_status_key($status['name'])]=$status;}unset($status);
    foreach ($catalog['historicalStatuses']??[] as $historicalStatus) {
        $historicalStatus['id']=(int)$historicalStatus['id'];
        $historicalStatus['revision']=(int)$historicalStatus['revision'];
        $byId[$historicalStatus['id']]=$historicalStatus;
        $byName[vitrine_status_key($historicalStatus['name'])]??=$historicalStatus;
    }
    unset($catalog['historicalStatuses']);
    $analyticsClientLink=$includeAnalyticsContext && $isAvtovyvoz && isset($filterColumns['B'],$visibleFields['B'],$links['B']) &&
        workspace_can('catalog',(string)$links['B']['id'],'view',$t['id']) ? $links['B'] : null;
    $optionLinks=$projecting ? array_intersect_key($links,$dependentLinks+
        ($calculateProjection || $analyticsClientLink!==null ? ['B'=>true] : [])) : $links;
    [$boundChoices,$boundCatalogs,$entriesByName]=$projecting && !$optionLinks ? [[],[],[]] : vitrine_catalog_options($t,$optionLinks);
    if (!$projecting && !empty($t['internationalRegisters'])) {
        foreach (array_intersect(['C','D','W','T'],array_keys($visibleFields)) as $field) {
            $options=workspace_international_inline_choices($t,$field,$boundChoices);
            if ($options!==null) $boundChoices[$field]=$options;
        }
    }
    $clientCatalog=$servicesAccess && $fullStorageAccess && !empty($calculated['BL']['field'])
        && !array_diff(['BC','BE'],array_column($columns,'letter')) ? workspace_trip_storage_client_catalog($t['id']) : null;
    $clientProfiles=$clientCatalog===null ? [] : workspace_client_requisites($clientCatalog);
    $partyColumns=array_keys(workspace_edo_party_links());
    $sharedCatalogs=$isAvtovyvoz ? array_intersect_key($boundCatalogs,
        array_fill_keys(['B','E','I','M','S','T','U','U2','AZ'],true), array_fill_keys(array_column($columns,'letter'),true)) : [];
    $sharedChoices=[];
    foreach ($sharedCatalogs as $column=>$_) $sharedChoices[$column]=$column;
    foreach ($partyColumns as $field) {
        if (isset($boundCatalogs[$field])) $sharedChoices[$field]=$field;
    }
    foreach (['T','U','U2','AZ',...$partyColumns] as $column) {
        if (isset($links[$column]) && !isset($boundCatalogs[$column])) {
            $readOnly[$column]='Нет доступа к справочнику.';
        }
    }
    $dropoffCatalog=in_array('M',array_column($columns,'letter'),true) ? ($boundCatalogs['M']??null) : null;
    $dropoffOptions=[];
    if ($includeViewOptions && $dropoffCatalog) {
        $dropoffProfiles=workspace_dropoff_profiles($dropoffCatalog);
        foreach (($entriesByName['M']??[]) as $normalized=>$entryId) {
            $dropoffOptions[$normalized]=$dropoffProfiles[$entryId]??[];
        }
    }
    $unloadLink=!$projecting || array_intersect_key(['K'=>true,'L'=>true],$filterColumns,$visibleFields)
        ? ($links['K']??null) : null;
    $readUnloadContacts=!$projecting || isset($filterColumns['L'],$visibleFields['L']);
    $canChooseUnload=!$projecting && $unloadLink && workspace_can('catalog',(string)$unloadLink['id'],'view',$t['id']);
    $unloadPoints=$unloadLink && (!$ezzOnly || workspace_can('catalog',(string)$unloadLink['id'],'view',$t['id']))
        ? workspace_unload_points($unloadLink['id']) : [];
    $unloadEdoAddresses=[];
    if (!$projecting && isset($visibleFields[WORKSPACE_TRIP_UNLOAD_EDO_COLUMN]) && $unloadPoints
        && workspace_can('catalog',(string)$unloadLink['id'],'view',$t['id'])) {
        require_once __DIR__.'/WorkspaceDirectoryAddressNormalization.php';
        $unloadEdoAddresses=workspace_unload_edo_addresses($unloadPoints);
    }
    $unloadPhones=isset($visibleFields['L']) && (!$projecting || isset($filterColumns['L']))
        ? workspace_unload_additional_phones($unloadPoints) : [];
    $unloadOptions=$canChooseUnload ? workspace_unload_options_by_client($unloadPoints,$unloadLink['id']) : [];
    if ($canChooseUnload) $boundCatalogs['K']=$unloadLink['id'];
    $orderedParties=[];
    if ($isAvtovyvoz) {
        foreach (WORKSPACE_TRIP_ORDERED_EDO_PARTIES as $field=>$definition) {
            $link=$links[$field]??null;
            if (($link['kind']??null)!=='edo-counterparties' || !workspace_can('catalog',(string)$link['id'],'view',$t['id'])) continue;
            $target=$link['target'];
            $readNames=isset($visibleFields[$field]) && (!$projecting || isset($filterColumns[$field]));
            $readOperators=isset($visibleFields[$target]) && ($field==='AE' || isset($visibleFields[$field])) &&
                (!$projecting || isset($filterColumns[$target]));
            if (!$readNames && !$readOperators) continue;
            $orderedParties[$field]=$definition+['catalogId'=>$link['id'],'target'=>$target,'readNames'=>$readNames,
                'readOperators'=>$readOperators,'directory'=>workspace_trip_ordered_party_directory($link['id'])];
        }
    }
    $dependentValues=array_map('vitrine_catalog_values',$dependentLinks);
    $logistPeople=$readTripLogist ? workspace_carrier_logist_people() : [];
    $colorLinks=$projecting ? [] : array_filter(array_intersect_key($links,$boundCatalogs),
        static fn(array $link): bool=>vitrine_catalog_uses_cell_fill($link['kind']));
    if (!empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE &&
        isset($boundCatalogs['AU'])) $colorLinks['AU']=['id'=>$boundCatalogs['AU'],'kind'=>'international-order-statuses'];
    $colorCatalogIds=array_column($colorLinks,'id');
    $catalogColors=$colorCatalogIds
        ? wquery('SELECT id,color FROM catalog_entries WHERE catalog_id IN ('.implode(',',array_fill(0,count($colorCatalogIds),'?')).')
            AND color IS NOT NULL',$colorCatalogIds)->fetchAll(PDO::FETCH_KEY_PAIR)
        : [];
    if (isset($colorLinks['AU'])) {
        $orderStatusColors=wquery('SELECT name,color FROM catalog_entries WHERE catalog_id=? AND active=1',
            [$boundCatalogs['AU']])->fetchAll(PDO::FETCH_KEY_PAIR);
        $boundChoices['AU']=array_map(static fn(string $name): array=>['value'=>$name,'label'=>$name,'color'=>$orderStatusColors[$name]??null],
            $boundChoices['AU']??[]);
    }
    if (!$archive && isset($visibleFields['B']) && !empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE) {
        $sharedChoices['B']='B';
    }
    $sharedOptions=[];
    if ($editTripLogist) $sharedChoices['AM']='AM';
    $containerTypeRules=null;
    if ($includeViewOptions) {
        $sharedOptions=array_intersect_key($boundChoices,$sharedCatalogs+array_fill_keys($partyColumns,true));
        if ($editTripLogist) $sharedOptions['AM']=workspace_trip_logist_options($logistPeople);
        if (isset($sharedChoices['B']) && !empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE) {
            $sharedOptions['B']=$manifest['internationalRequestChoices']??workspace_international_request_choices();
        }
        if (isset($sharedOptions['I'],$boundCatalogs['I'])) {
            $catalogId=(int)$boundCatalogs['I'];
            $names=$entriesByName['I']??[];
            $rules=workspace_container_type_rules($catalogId);
            $containerTypeRules=['catalogId'=>$catalogId,'names'=>(object)$names,'rules'=>(object)$rules];
            $sharedOptions['I']=array_map(static function(string $name) use ($names,$rules): array {
                $entryId=$names[vitrine_catalog_key($name)]??0;
                return ['value'=>$name,'label'=>$name,'color'=>$rules[$entryId]['typeColor']??null];
            },$sharedOptions['I']);
        }
        foreach (array_intersect_key($sharedOptions,$colorLinks) as $column=>$labels) {
            $sharedOptions[$column]=array_map(static function(string $label) use ($entriesByName,$catalogColors,$column): array {
                $entryId=$entriesByName[$column][vitrine_catalog_key($label)]??0;
                return ['value'=>$label,'label'=>$label,'color'=>$catalogColors[$entryId]??null];
            },$labels);
        }
    }
    $edits=[];if($records){$ids=array_column($records,'id');foreach(wquery('SELECT * FROM cell_versions WHERE record_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll() as $e)$edits[(int)$e['record_id']][$e['field_key']]=$e;}
    $refs=[];
    if ($records) {
        $referenceBindings=$genericBindings+vitrine_international_activity_catalogs($t);
        $ids=array_column($records,'id');
        $slotsForReferences=implode(',',array_fill(0,count($ids),'?'));
        foreach (wquery("SELECT rr.record_id,rr.field_key,e.id,e.catalog_id,e.name FROM record_references rr
            JOIN catalog_entries e ON e.id=rr.entry_id WHERE rr.record_id IN ($slotsForReferences)",$ids) as $ref) {
            $field=$ref['field_key'];
            $catalogId=(int)$ref['catalog_id'];
            if (isset($blockedGeneric[$field]) ||
                ((isset($genericBindings[$field]) || workspace_international_table($t['slug'])) &&
                    ($referenceBindings[$field]??null)!==$catalogId)) continue;
            $refs[(int)$ref['record_id']][$field]=['id'=>(int)$ref['id'],'catalogId'=>$catalogId,'name'=>$ref['name']];
        }
    }
    $phoneColumn=$links['P']['phoneTarget']??null;
    $driverCatalog=$links['P']['id']??null;
    $readDriverPhones=$phoneColumn!==null && isset($visibleFields[$phoneColumn]) && (!$projecting || isset($filterColumns[$phoneColumn]));
    $readDriverNames=isset($visibleFields['P']) && (!$projecting || isset($filterColumns['P']));
    if ($records && $driverCatalog!==null && ($readDriverPhones || $readDriverNames || $canViewDocuments)) {
        $ids=array_column($records,'id');
        $originPlaceholders=implode(',',array_fill(0,count($ids),'?'));
        foreach (wquery("SELECT o.record_id,e.id,e.catalog_id,e.name FROM fleet_trip_origins o
            JOIN catalog_entries e ON e.id=o.entry_id
            WHERE o.field_key='P' AND e.catalog_id=? AND o.record_id IN ($originPlaceholders)",[$driverCatalog,...$ids]) as $origin) {
            $id=(int)$origin['record_id'];
            if (!isset($refs[$id]['P']) && empty($edits[$id]['P']['active'])) {
                $refs[$id]['P']=['id'=>(int)$origin['id'],'catalogId'=>$driverCatalog,'name'=>$origin['name']];
            }
        }
    }
    $driverIds=[];
    foreach (array_column($refs,'P') as $reference) {
        if ($reference['catalogId']===$driverCatalog) $driverIds[$reference['id']]=$reference['id'];
    }
    $driverPhones=$readDriverPhones ? workspace_fleet_driver_phone_values(array_values($driverIds)) : [];
    $driverDocuments=$canViewDocuments ? workspace_fleet_documents(array_values($driverIds)) : [];
    $driverNameParts=[];
    if ($includeDriverNameParts && $readDriverNames && $driverIds) {
        $driverNameSlots=implode(',',array_fill(0,count($driverIds),'?'));
        $driverNameParts=array_column(wquery("SELECT entry_id,surname,given_name,patronymic FROM fleet_driver_profiles
            WHERE entry_id IN ($driverNameSlots)",array_values($driverIds))->fetchAll(),null,'entry_id');
    }
    $tripDraft=null;
    if ($filterColumns===null && !$documentView && ($isAvtovyvoz || !empty($manifest['tripGeneralDrafts'])) && !$archive && $canManageRows &&
        ($requestedRows===null || min($requestedRows ?: [0])<0)) {
        $empty=wjson(array_fill_keys(array_column($t['columns'],'letter'),''));
        $records[]=['id'=>0,'row_num'=>-1,'values_json'=>$empty,'baseline_json'=>$empty,'metadata_zlib'=>null];
    }
    $rows=[];foreach($records as $r){
        $values=json_decode($r['values_json'],true);$baseline=json_decode($r['baseline_json'],true);
        $etrnIssuer=$values['tripEtrnIssuer']??null;
        unset($values['tripEtrnIssuer']);
        $incomingEtrn=$readEtrnIssuer && workspace_trip_etrn_incoming_only_client($refs[(int)$r['id']]['B']['name']??null,
            workspace_string($values['B']??''));
        $tripVehicleBrands=$values['tripVehicleBrands']??null;
        unset($values['tripVehicleBrands']);
        $imported=isset($r['import_display']) ? json_decode($r['import_display'],true,512,JSON_THROW_ON_ERROR) : null;
        if ($imported!==null) $raw=[];
        else $raw=$projecting ? vitrine_filter_cell_metadata($r['metadata_zlib'],$metadataIndexes) : blob_json($r['metadata_zlib']);
        $kinds=[];$choices=[];
        $storageDates=array_intersect_key($values,WORKSPACE_TRIP_STORAGE_DATES);
        $tripFormulas=$isAvtovyvoz ? array_intersect_key($values['tripFormulas']??[],$compactInputs) : [];
        $tripChargeOptions=$isAvtovyvoz ? ($values['tripChargeOptions']??[]) : [];
        $tripExpenseVatRate=workspace_expense_vat_rate($values['tripExpenseVatRate']??null);
        unset($values['tripExpenseVatRate']);
        $tripServices=$servicesEnabled ? ($values['tripServices']??null) : null;
        $storageOverrides=$servicesEnabled ? ($values['tripStorageOverrides']??[]) : [];
        $commissionOverrides=$servicesEnabled ? ($values['tripServiceCommissionOverrides']??[]) : [];
        $clientPriceOverrides=$servicesEnabled ? ($values['tripServiceClientPriceOverrides']??[]) : [];
        $serviceDateEdits=array_intersect_key($values['tripServiceDateEdits']??[],$servicesAccess,WORKSPACE_TRIP_STORAGE_DATES);
        $manualGrey=workspace_vitrine_supports_row_selection($t['slug']) && ($values['tripManualGrey']??null)===true;
        $logistAccountId=$readTripLogist ? (int)($values['tripLogistAccountId']??0) : 0;
        unset($values['tripLogistAccountId']);
        unset($values['tripFormulas'],$values['tripChargeOptions'],$values['tripServices'],$values['tripStorageOverrides'],
            $values['tripServiceCommissionOverrides'],$values['tripServiceClientPriceOverrides'],
            $values['tripServiceDateEdits'],$values['tripManualGrey']);
        $tripDate=$isAvtovyvoz && !$archive && isset($compactInputs['F']) ? workspace_trip_date_key($values['F']??null) : null;
        $marginDate=$showMarginColor ? workspace_margin_trip_group_date($values) : null;
        $tripAmounts=$showMargin ? array_intersect_key($values,['X'=>true,'Y'=>true]) : [];
        $tripOriginals=$showMargin ? array_intersect_key($baseline,['X'=>true,'Y'=>true]) : [];
        $dropoffDetails=$dropoffCatalog ? ($values['dropoffDetails']??[]) : null;
        $orderStatus=$orderStatusEnabled ? (string)($values['clientOrderStatus']??'') : null;
        $fieldColorStatuses=array_intersect_key($values['fieldColorStatuses']??[],$fieldColorLists);
        $fieldColorFills=[];
        foreach ($fieldColorStatuses as $column=>$code) {
            $fieldColorFills[$column]=$fieldColorLists[$column]['statuses'][$code]['color']??'';
        }
        $tripUnloadPoints=$values['tripUnloadPoints']??[];
        $orderedPartyIds=[];
        $orderedPartyDetails=[];
        foreach (WORKSPACE_TRIP_ORDERED_EDO_PARTIES as $field=>$definition) {
            if ($isAvtovyvoz) {
                $reference=$refs[(int)$r['id']][$field]??null;
                $catalogId=$orderedParties[$field]['catalogId']??null;
                if ($field==='AG' && (!$catalogId || !isset($visibleFields[$field]))) {
                    unset($refs[(int)$r['id']][$field]);
                }
                $orderedPartyIds[$field]=workspace_trip_ordered_party_ids($field,$values,
                    $reference && $reference['catalogId']===$catalogId ? $reference['id'] : 0);
            }
            unset($values[$definition['ids']]);
        }
        $tripUnloadView=$unloadPoint=null;
        unset($values['clientOrderStatus'],$values['dropoffDetails'],$values['fieldColorStatuses'],$values['tripUnloadPoints']);
        foreach($valueColumns as $f){$key=$f['letter'];$cell=vitrine_cell_metadata($raw,$key);
            $display=$imported!==null && $key!=='U2' ? ($imported[column_number($key)]??null) : display_cell($cell);
            if($display!==null){$baseline[$key]=$display;if(!isset($edits[(int)$r['id']][$key]))$values[$key]=$display;}
            if ($projecting) continue;
            $kinds[$key]=$key==='A'?'status':(mb_strtolower(trim($f['label']))==='время'?'time':vitrine_clipboard_kind($cell,$key));
            if(!$raw){$kinds[$key]=match(mb_strtolower($f['label'])){'дата'=>'date','время'=>'time',default=>$key==='A'?'status':'text'};}
            if (isset($compactInputs[$key])) {
                $kinds[$key]=match ($compactInputs[$key]) {
                    'decimal-weight','cargo-weights'=>'weight','documentDate'=>'date','time-range'=>'time',default=>$compactInputs[$key],
                };
            }
            if (isset($calculated[$key])) $kinds[$key]=in_array($key,['BC','BE'],true) ? 'number' : 'money';
            if (isset($numericInputs[$key])) $kinds[$key]=$numericInputs[$key];
            if (!empty($f['tripServiceResult'])) $kinds[$key]='money';
            if ($storageEnabled && $key==='AZ') $kinds[$key]='text';
            if (in_array($key,['E','I','K','M','P','T','U','U2',...$partyColumns],true) && isset($links[$key])) $kinds[$key]='text';
            if (isset($slots[$key])) $kinds[$key]='slot';
            if (isset($singleLine[$key])) $kinds[$key]='text';
            $plainTripText=$isAvtovyvoz && in_array($key,['O','AJ','AK'],true);
            if ($plainTripText) $kinds[$key]='text';
            if (!$plainTripText && ($cell['dataValidation']['condition']['type']??'')==='ONE_OF_LIST') {
                foreach ($cell['dataValidation']['condition']['values']??[] as $o) {
                    if (isset($o['userEnteredValue'])) $choices[$key][]=(string)$o['userEnteredValue'];
                }
            }
        }
        if ($projecting && !$calculateProjection && !$operations) {
            $values=array_intersect_key($values,$valueFields);
            $baseline=array_intersect_key($baseline,$valueFields);
        }
        foreach($values as &$v)$v=workspace_string($v);unset($v);foreach($baseline as &$v)$v=workspace_string($v);unset($v);
        $rowEdits=[];foreach($edits[(int)$r['id']]??[] as $key=>$e){$values[$key]=$e['active']?$e['value']:($baseline[$key]??'');$rowEdits[$key]=['revision'=>(int)$e['revision'],'conflict'=>false,'value'=>$values[$key],'active'=>(bool)$e['active']];}
        if ($isAvtovyvoz) unset($refs[(int)$r['id']]['O']);
        foreach($refs[(int)$r['id']]??[] as $key=>$ref) {
            if (isset($links['P']) && in_array($key,['P',$links['P']['phoneTarget'],$documentsColumn],true)) continue;
            if (isset($orderedParties[$key]) && !empty($orderedPartyIds[$key])) continue;
            $values[$key]=vitrine_catalog_reference_label($ref,$links[$key]??null);
            if (!empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE &&
                in_array($key,['P','Q'],true)) $values[$key]=mb_strtoupper($values[$key]);
        }
        $driverReference=$refs[(int)$r['id']]['P']??null;
        $driverId=$driverReference && $driverReference['catalogId']===$driverCatalog ? $driverReference['id'] : 0;
        if ($readDriverNames && $driverId) $values['P']=$driverReference['name'];
        if ($documentsColumn!==null) {
            if (!$canViewDocuments) {
                unset($values[$documentsColumn],$baseline[$documentsColumn],$rowEdits[$documentsColumn]);
            } elseif (isset($driverDocuments[$driverId])) {
                $values[$documentsColumn]=workspace_fleet_trip_documents_text($driverDocuments[$driverId]);
            } elseif (array_key_exists((int)$r['id'],$documentSnapshots)) {
                $values[$documentsColumn]=$documentSnapshots[(int)$r['id']];
            }
        }
        foreach (array_keys($slots) as $key) {
            if (isset($values[$key])) $values[$key] = vitrine_slot_input($values[$key]) ?? $values[$key];
        }
        foreach ($compactInputs as $key=>$kind) {
            if (isset($values[$key])) $values[$key]=vitrine_compact_display($values[$key],$kind);
        }
        foreach (array_keys($numericInputs) as $key) {
            $minor=workspace_trip_amount_minor($values[$key]??null);
            if ($minor!==null) $values[$key]=workspace_trip_amount_label($minor);
        }
        foreach ($storageDates as $key=>$original) {
            if (!isset($compactInputs[$key]) || isset($rowEdits[$key]) || (!is_int($original) && !is_float($original))) continue;
            $date=workspace_trip_storage_date($original);
            if ($date!==null) $values[$key]=vitrine_compact_display($date,'date');
        }
        $storage=null;
        $storedStorageAmount=$includeStoredStorageAmount && isset($visibleFields['BF']) ? workspace_string($values['BF']??'') : '';
        $clientProfile=[];
        if ($storageCatalog!==null) {
            $rowReferences=$refs[(int)$r['id']]??[];
            $clientId=$clientCatalog===null ? 0 : vitrine_trip_people_source_id($links['B'],$rowReferences['B']??null,
                $entriesByName['B']??[],$values['B']??'');
            $clientProfile=$clientProfiles[$clientId]??[];
            $storage=workspace_trip_storage_result($values,$rowReferences,$storageCatalog,$fullStorageAccess,
                clientFreeDays:workspace_trip_storage_client_free_days($clientProfile),overrides:$storageOverrides,
                clientSvhFreeDays:workspace_trip_storage_client_free_days($clientProfile,WORKSPACE_CLIENT_SVH_FREE_DAYS));
            $values['BF']=$storage['value'];
            $values=array_replace($values,$storage['days']??[]);
        }
        workspace_trip_apply_totals($values,$calculated,$servicesEnabled,$tripServices!==null);
        if ($operations) {
            $services=$tripServices??workspace_trip_services_legacy($values,$tripChargeOptions);
            $values=array_replace($values,workspace_trip_service_operation_amounts($services,$operations));
        }
        if ($phoneColumn!==null) {
            if (isset($driverPhones[$driverId])) $values[$phoneColumn]=$driverPhones[$driverId];
            elseif (isset($values[$phoneColumn])) $values[$phoneColumn]=workspace_fleet_trip_phone_display($values[$phoneColumn]);
        }
        if ($showMargin) {
            foreach (['X','Y'] as $key) {
                $initial=workspace_trip_amount_minor($tripOriginals[$key]??null);
                if ($initial!==null) $baseline[$key]=workspace_trip_amount_label($initial);
                $source=!empty($rowEdits[$key]['active']) ? ($values[$key]??null) : ($tripAmounts[$key]??$values[$key]??null);
                $amount=workspace_trip_amount_minor($source);
                if ($amount!==null) $values[$key]=workspace_trip_amount_label($amount);
            }
            $values['Z']=workspace_trip_margin($values,$tripExpenseVatRate);
        }
        vitrine_apply_catalog_dependents($values,$refs[(int)$r['id']]??[],$dependentLinks,$entriesByName,$dependentValues);
        foreach ($orderedParties as $field=>$party) {
            $ids=$orderedPartyIds[$field];
            if ($party['readNames']) {
                $labels=workspace_trip_ordered_party_labels($ids,$party['directory']);
                if ($labels) $values[$field]=implode(' · ',$labels);
                $orderedPartyDetails[$party['labels']]=$labels;
                $orderedPartyDetails[$party['ids']]=$ids;
                if ($field==='AE') $orderedPartyDetails['multipleConsigneesFill']=workspace_trip_consignee_fill($ids);
            }
            if ($party['readOperators'] && ($field==='AG' || $ids)) {
                $values[$party['target']]=workspace_trip_ordered_party_operators($ids,$party['directory']);
            }
        }
        if ($logistAccountId) $values['AM']=$logistPeople[$logistAccountId]['label']??'';
        if (!$projecting) {
            $choices=array_diff_key(array_replace($choices,$boundChoices),$slots,$singleLine,$compactInputs,$blockedGeneric);
            if ($storageEnabled && !isset($links['AZ'])) $choices['AZ']=TERMINAL_STORAGE_MODES;
        }
        if ($unloadLink) {
            $unloadPoint=$unloadPoints[$refs[(int)$r['id']]['K']['id']??0]??null;
            if ($tripUnloadPoints) {
                $tripUnloadView=workspace_trip_unload_view($tripUnloadPoints,$unloadPoints,$unloadPhones,$readUnloadContacts);
                $values['K']=$tripUnloadView['value'];
                if ($readUnloadContacts) $values['L']=$tripUnloadView['contact'];
            } elseif ($unloadPoint) {
                $values['K']=$unloadPoint['address'];
                if ($readUnloadContacts) $values['L']=workspace_unload_trip_contact($unloadPoint,$unloadPhones[$unloadPoint['id']]??[]);
            }
            if ($unloadEdoAddresses) {
                $selections=$tripUnloadPoints ?: ($unloadPoint ? [['pointId'=>$unloadPoint['id']]] : []);
                $values[WORKSPACE_TRIP_UNLOAD_EDO_COLUMN]=workspace_unload_edo_cell($selections,$unloadEdoAddresses);
            }
            if ($canChooseUnload) {
                $clientName=$values['B']??'';
                $clientId=$refs[(int)$r['id']]['B']['id']??($entriesByName['B'][vitrine_catalog_key($clientName)]??null);
                $choices['K']=workspace_unload_row_options($unloadOptions,$clientId,$clientName);
            }
        }
        $statusId=$edits[(int)$r['id']]['A']['status_id']??null;
        $selectedStatus=$statusId===null ? null : ($byId[$statusId]??null);
        $status=$selectedStatus??($byName[vitrine_status_key($values['A']??'')]??null);
        $tripCancelled=$isAvtovyvoz && !empty($rowEdits['A']['active'])
            && workspace_trip_cancelled_name($selectedStatus['name']??'');
        if ($isAvtovyvoz && !$tripCancelled && workspace_trip_cancelled_name($status['name']??'')) $status=null;
        if ($status) $values['A']=$status['name'];
        $clientTotal=$clientItems=$clientStorage=$pendingClientProcessing=null;
        if ($clientCatalog!==null && ($values['BL']??'')!=='' &&
            (!$projecting || isset($filterColumns['BL']) || $terminalTotalsRequested)) {
            $services=$tripServices??workspace_trip_services_legacy($values,$tripChargeOptions);
            $clientStorage=$storage['clientBreakdown']??null;
            $clientItems=workspace_trip_services_client_items(
                $values,$clientStorage,$storageOverrides,$services,
                workspace_trip_service_commission_rate($clientProfile),$commissionOverrides,$clientPriceOverrides);
            $clientTotal=$clientItems===null ? '—' : workspace_trip_amount_label(array_sum($clientItems));
            if (!$projecting && $clientStorage===null && array_key_exists('BK',$servicesAccess)) {
                $pendingClientProcessing=workspace_trip_services_agreed_processing_amount($services,$clientPriceOverrides);
            }
        }
        if ($terminalTotalsRequested) {
            $income=isset($terminalTotalColumns['DC']) ? $clientTotal : null;
            $expense=isset($terminalTotalColumns['DD']) && !empty($calculated['BL']['field']) ? ($values['BL']??null) : null;
            $values=array_replace($values,array_intersect_key(
                workspace_trip_terminal_total_values($income,$expense),$terminalTotalColumns
            ));
        }
        foreach ($invoiceMargins as $field=>$margin) {
            $values[$field]=isset($invoiceMarginInputs[$field]) ? workspace_trip_invoice_margin($values,$margin['input']) : '';
        }
        $terminalFieldsBlocked=$storageEnabled && workspace_trip_terminal_fields_blocked($values['E']??null);
        $terminalPlaceholders=$terminalFieldsBlocked
            ? array_fill_keys(array_keys(array_intersect_key($visibleFields,WORKSPACE_TRIP_TERMINAL_FIELDS)),
                WORKSPACE_TRIP_TERMINAL_FIELDS_PLACEHOLDER) : [];
        $displayValues=array_replace($values,$terminalPlaceholders);
        if ($readEtrnIssuer) {
            $displayValues['DX']=(int)$r['id']>0 ? WORKSPACE_ETRN_ISSUERS[workspace_trip_etrn_effective_issuer($etrnIssuer,$incomingEtrn)] : '';
        }
        if ($projecting) {
            $projection=array_intersect_key($displayValues,$filterColumns,$visibleFields);
            if (!$terminalFieldsBlocked && $clientTotal!==null && isset($projection['BL'])) $projection['BL'].=' / '.$clientTotal;
            $projectedRow=['rowIndex'=>(int)$r['row_num'],'values'=>$projection];
            if (isset($projection['P'],$driverNameParts[$driverId])) {
                $projectedRow['driverNameParts']=$driverNameParts[$driverId];
            }
            if ($includeAnalyticsContext && $isAvtovyvoz) {
                if (isset($projection['Y'])) $projectedRow['expenseVatSavedRate']=$tripExpenseVatRate;
                if ($analyticsClientLink!==null && isset($projection['B'])) {
                    $projectedRow['marginClientId']=vitrine_trip_people_source_id($analyticsClientLink,
                        $refs[(int)$r['id']]['B']??null,$entriesByName['B']??[],$projection['B']);
                }
            }
            if ($tripUnloadView && isset($projection['K'])) {
                $projectedRow['tripUnloadPoints']=$tripUnloadView['details'];
            }
            if ($ezzOnly) {
                $projectedRow['references']=array_intersect_key($refs[(int)$r['id']]??[],$filterColumns,$visibleFields);
                if ($tripUnloadView && isset($projection['K'])) {
                    unset($tripUnloadView['contact']);
                    $projectedRow['tripUnload']=$tripUnloadView;
                }
            }
            if ($includeTerminalItems && !$terminalFieldsBlocked && $servicesEnabled) {
                $fields=array_fill_keys(['BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true);
                $projectedRow['terminalItems']=[
                    'client'=>isset($projection['DC']) ? array_intersect_key($clientItems??[],$fields,$visibleFields) : [],
                    'terminal'=>array_map('workspace_trip_amount_minor',array_intersect_key($projection,$fields)),
                ];
                if ($clientStorage!==null && isset($projection['DC'],$visibleFields['BF'],$clientItems['BF'])) {
                    [$projectedRow['terminalItems']['clientStorage'],$projectedRow['terminalItems']['clientStorageDays']]=
                        workspace_trip_storage_adjusted_parts($clientStorage,$storageOverrides,'client');
                }
            }
            $rows[]=$projectedRow;
            continue;
        }
        $choices['A']=array_column($catalog['statuses'],'name');
        $catalogFills=[];
        foreach ($colorLinks as $column=>$link) {
            $entryId=$refs[(int)$r['id']][$column]['id']??($entriesByName[$column][vitrine_catalog_key($values[$column]??'')]??0);
            $catalogFills[$column]=$catalogColors[$entryId]??'';
        }
        if ($isAvtovyvoz && isset($visibleFields['K'])) {
            $catalogFills['K']=$tripUnloadView===null ? ($unloadPoint['color']??'') : ($tripUnloadView['color']??'');
        }
        if ($customerEmails && isset($values['E'])) {
            $choices['F']=$customerEmails[vitrine_catalog_key($values['E'])]??[];
        }
        $rows[]=['catalogFills'=>$catalogFills,'references'=>$refs[(int)$r['id']]??[],'catalogBindings'=>$boundCatalogs,'recordId'=>(int)$r['id'],'rowIndex'=>(int)$r['row_num'],'values'=>$displayValues,'originalValues'=>$baseline,'baseHash'=>hash('sha256',$r['baseline_json']),'choices'=>$choices,'kinds'=>$kinds,'compactInputs'=>$compactInputs,'singleLine'=>$singleLine,'edits'=>$rowEdits,'statusId'=>$status['id']??null,'statusColor'=>$status['color']??null,'orderStatus'=>$orderStatus,'tripDate'=>$tripDate,
            'fieldColorStatuses'=>$fieldColorStatuses,'fieldColorFills'=>$fieldColorFills,
            'expenseMarginOverride'=>$isAvtovyvoz && isset($visibleFields['Y']) && !empty($values['tripExpenseMarginOverride']),
            'tripTerminalFieldsBlocked'=>$storageEnabled ? $terminalFieldsBlocked : null]+$orderedPartyDetails;
        if ($readEtrnIssuer && !$incomingEtrn && !isset(WORKSPACE_ETRN_ISSUERS[is_string($etrnIssuer) ? $etrnIssuer : ''])) {
            $rows[array_key_last($rows)]['etrnIssuerDefault']=true;
        }
        if ($tripVatEnabled) {
            $netAmounts=[];
            if (isset($visibleFields['X'])) $netAmounts['X']=workspace_trip_income_net_minor($values['X']??null);
            if (isset($visibleFields['Y'])) $netAmounts['Y']=workspace_trip_expense_net_minor($values['Y']??null,$tripExpenseVatRate);
            $rows[array_key_last($rows)]['tripVatNet']=array_map(
                static fn(?int $amount): ?string=>$amount===null ? null : workspace_trip_amount_label($amount),$netAmounts);
        }
        if ($showMarginColor && $r['id']!==0) {
            $marginClientId=isset($links['B']) ? vitrine_trip_people_source_id($links['B'],$refs[(int)$r['id']]['B']??null,
                $entriesByName['B']??[],workspace_string($values['B']??'')) : 0;
            $rows[array_key_last($rows)]['tripMarginColor']=workspace_trip_margin_color($marginRules,$marginDate,$values,$marginClientId,$tripExpenseVatRate);
        }
        if ($tripVehicleBrands!==null && isset($visibleFields['S'],$visibleFields['O'])) {
            $rows[array_key_last($rows)]['tripVehicleBrands']=$tripVehicleBrands;
        }
        if ($editTripLogist && $r['id']!==0) $rows[array_key_last($rows)]['selectedChoices']['AM']=(string)$logistAccountId;
        if ($invoiceComparisons && $r['id']!==0) {
            foreach ($invoiceComparisons as $group=>$definitions) {
                $sides=array_map(static fn(array $definition): array=>[
                    'amountMinor'=>isset($visibleFields[$definition['amount']])
                        ? workspace_trip_amount_minor($values[$definition['amount']]??null) : null,
                    'expectedMinor'=>isset($visibleFields[$definition['expected']])
                        ? workspace_trip_amount_minor($values[$definition['expected']]??null) : null,
                ],$definitions);
                $rows[array_key_last($rows)]['tripInvoiceComparisons'][$group]=workspace_trip_invoice_sides_comparison($sides);
            }
        }
        if (isset($links['S'])) {
            $expenseCarrier=vitrine_trip_people_source_id(
                $links['S'],$refs[(int)$r['id']]['S']??null,$entriesByName['S']??[],$values['S']??'');
            $rows[array_key_last($rows)]['expenseCarrierSelected']=(bool)$expenseCarrier;
            if (isset($visibleFields['Y'])) {
                $rows[array_key_last($rows)]['expenseVatRate']=$tripExpenseVatRate??($carrierVatRates[$expenseCarrier]??null);
                $rows[array_key_last($rows)]['expenseVatSavedRate']=$tripExpenseVatRate;
                $rows[array_key_last($rows)]['expenseVatNeedsReview']=workspace_expense_vat_needs_review($values['Y']??null,$tripExpenseVatRate);
                $rows[array_key_last($rows)]['expenseVatCarrier']=$expenseCarrier;
            }
        }
        if ($tripUnloadView && isset($visibleFields['K'])) {
            unset($tripUnloadView['contact']);
            $rows[array_key_last($rows)]['tripUnload']=$tripUnloadView;
        }
        if ($tripFormulas) $rows[array_key_last($rows)]['tripFormulas']=$tripFormulas;
        if ($tripChargeOptions) $rows[array_key_last($rows)]['tripChargeOptions']=$tripChargeOptions;
        if ($tripServices!==null && $servicesAccess) $rows[array_key_last($rows)]['tripServices']=$tripServices;
        if ($commissionOverrides && $servicesAccess) $rows[array_key_last($rows)]['tripServiceCommissionOverrides']=$commissionOverrides;
        if ($clientPriceOverrides && $servicesAccess) $rows[array_key_last($rows)]['tripServiceClientPriceOverrides']=$clientPriceOverrides;
        if (!$terminalFieldsBlocked && $clientTotal!==null) $rows[array_key_last($rows)]['tripServicesClientTotal']=$clientTotal;
        if (!$terminalFieldsBlocked && $pendingClientProcessing!==null) {
            $rows[array_key_last($rows)]['tripServicesPendingClientProcessing']=workspace_trip_amount_label($pendingClientProcessing);
            $rows[array_key_last($rows)]['tripServicesStoragePendingNote']=isset($storage['storedTerminalAmount'])
                ? 'Клиенту показана только обработка' : 'Хранение ещё не рассчитано';
        }
        if ($storageOverrides && $servicesAccess) $rows[array_key_last($rows)]['tripStorageOverrides']=$storageOverrides;
        if ($serviceDateEdits) $rows[array_key_last($rows)]['tripServiceDateEdits']=$serviceDateEdits;
        if ($storedStorageAmount!=='') $rows[array_key_last($rows)]['tripStoredStorageAmount']=$storedStorageAmount;
        $derivedLabels=[];
        foreach ($calculated as $field=>$column) {
            if ($column['field']!=='') {
                $derivedLabels[$field]=in_array($field,WORKSPACE_TRIP_STORAGE_FIELDS,true)
                    ? ($storage['label']??$column['empty'])
                    : (($values[$field]??'')==='' ? $column['empty'] : 'Сумма рассчитывается автоматически.');
            }
        }
        foreach ($terminalTotalsDerived as $field=>$column) {
            $derivedLabels[$field]=($values[$field]??'')==='' ? $column['empty'] : 'Сумма рассчитывается автоматически.';
        }
        if ($servicesEnabled) {
            foreach ([...WORKSPACE_TRIP_SERVICE_FIELDS,...array_column($operations,'letter')] as $field) {
                if (isset($kinds[$field])) $derivedLabels[$field]=WORKSPACE_TRIP_SERVICE_RESULT_NOTE;
            }
        }
        if ($terminalFieldsBlocked) {
            $derivedLabels=array_replace($derivedLabels,array_fill_keys(array_keys($terminalPlaceholders),
                WORKSPACE_TRIP_TERMINAL_FIELDS_NOTE));
        }
        if ($derivedLabels) $rows[array_key_last($rows)]['derivedLabels']=$derivedLabels;
        if ($r['id']===0) {
            $tripDraft=array_pop($rows)+['readOnly'=>$readOnly,'sharedChoices'=>$sharedChoices];
            if ($requestedRows!==null) {
                foreach (array_unique($requestedRows) as $id) {
                    if ($id<0 && workspace_vitrine_draft_key($t,$id)) {
                        $rows[]=array_replace($tripDraft,['rowIndex'=>$id]);
                    }
                }
            }
            continue;
        }
        $rows[array_key_last($rows)]+=['rowActions'=>$tripRowMenu===null || in_array(true,$tripRowMenu,true),
            'rowToken'=>$canManageRows ? workspace_table_row_token($r) : null,
            'archived'=>$archive,'readOnly'=>$archive ? [] : $readOnly];
        if (!$isAvtovyvoz && ($tripRowMenu===null || $tripRowMenu['history'])) {
            $rows[array_key_last($rows)]['relatedUrl']='/workspace?section=history&table='.rawurlencode($t['slug']).'&row='.(int)$r['row_num'];
        }
        if (!$archive && workspace_vitrine_supports_row_selection($t['slug'])) {
            $rows[array_key_last($rows)]['tripRowVersion']=$r['updated_at'];
        }
        if ($isAvtovyvoz && isset($visibleFields['A'])) {
            $statusName=$values['A']??'';
            $rows[array_key_last($rows)]['tripCancelled']=$tripCancelled;
            if (!$archive) $rows[array_key_last($rows)]['tripDelivered']=workspace_trip_delivered_name($statusName);
        }
        if ($manualGrey) $rows[array_key_last($rows)]['tripManualGrey']=true;
        if ($dropoffDetails!==null) $rows[array_key_last($rows)]['dropoffDetails']=$dropoffDetails;
        $rows[array_key_last($rows)]['sharedChoices']=$sharedChoices;
    }
    return ['rowIds'=>$rowIds,'columnFilters'=>$manifest['columnFilters']??(object)[],'tripDateGroups'=>$manifest['tripDateGroups']??[],'tripDateToday'=>$manifest['tripDateToday']??null,'columns'=>$columns,'rows'=>$rows,'tripDraft'=>$tripDraft,'lastSuccess'=>null,'sheetTitle'=>$t['title'],'sourceKey'=>'workspace','sheetKey'=>$t['slug'],'table'=>$t,'statuses'=>$catalog['statuses'],'palette'=>$catalog['palette'],'sharedOptions'=>$sharedOptions,'sharedOptionCatalogs'=>$sharedCatalogs,'dropoffOptions'=>$dropoffOptions,'dropoffEnabled'=>(bool)$dropoffCatalog,
        'unloadOptions'=>$unloadOptions,'unloadClients'=>$entriesByName['B']??[],'containerTypeRules'=>$containerTypeRules,
        'orderStatusEnabled'=>$orderStatusEnabled,'fieldColorLists'=>$fieldColorLists,'preferences'=>$preferences,'initialTripWindow'=>$initialWindow,
        'tripGeneralDrafts'=>$manifest['tripGeneralDrafts']??[],'tripRowMenu'=>$tripRowMenu,
        'terminalPickupFilter'=>$manifest['terminalPickupFilter']??null,
        'tripDeliveredOverride'=>$isAvtovyvoz && !$archive && workspace_trip_delivered_can_confirm()];
}

function vitrine_store(array $body,bool $fromTripTransport=false,?array $table=null,?array $deliveryRequest=null,
    bool $rangeDeliveryChecked=false,bool $batchTripDateEvents=false,bool $clearCarrierAssignment=false,
    bool $replaceTripExpense=false,?int $documentBotRecordId=null,bool $resetTripAssignment=false,
    ?string $verifiedEzzExpenseRate=null): array {
    $t=$table??workspace_table();
    if($body['action']==='statuses_list')return workspace_status_catalog($t);
    if($body['action']==='status_save'){
        $catalog=workspace_status_catalog($t);workspace_catalog_save($body+['catalogId'=>$catalog['id']]);return workspace_status_catalog($t);
    }
    if($body['action']!=='save')throw new ApiError('invalid_action','Неизвестное действие.');
    if ($documentBotRecordId!==null && ($t['slug']!=='vyvoz' || $body['row']<2
        || !class_exists(WorkspaceVyvozDocumentBot::class,false) || WorkspaceVyvozDocumentBot::actor()===null
        || !in_array($body['column'],WorkspaceVyvozDocumentBot::MARKS,true))) {
        throw new ApiError('forbidden','Боту доступны отметки существующих рейсов Автовывоза.',403);
    }
    if (!$fromTripTransport || !in_array($body['column'],['P','S'],true)) vitrine_require_manual_field($t,$body['column']);
    workspace_require('table',(string)$t['id'],'edit',$t['id']);workspace_require('field',$body['column'],'edit',$t['id']);$u=workspace_current_user();$request=$body['requestId']??bin2hex(random_bytes(16));
    if(!is_string($request)||!preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D',$request))throw new ApiError('invalid_request','Некорректный идентификатор сохранения.');
    return workspace_transaction(static function() use ($body,$t,$u,$request,$fromTripTransport,$deliveryRequest,$rangeDeliveryChecked,$batchTripDateEvents,$clearCarrierAssignment,$replaceTripExpense,$documentBotRecordId,$resetTripAssignment,$verifiedEzzExpenseRate) {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$u['id'],$request])->fetchColumn();if($cached){return json_decode($cached,true);}
        $activity = !$fromTripTransport && empty($body['tripMove']) ? WorkspaceActivityOperation::$current : null;
        if ($activity !== null) $activity->directTable = true;
        $created=[];
        $createdInTransit=($body['createdInTransit']??false)===true;
        if ($body['row']<0) {
            if (!workspace_vitrine_draft_key($t,$body['row']) || $body['revision']!==0 ||
                $body['reset'] || trim($body['value'])==='') {
                throw new ApiError('invalid_edit','Введите значение для новой строки.');
            }
            $draft=$body['row'];
            $date=workspace_trip_day_draft_value($t,$draft,$body['draftAnchor']??null);
            $pasted=($body['editAction']??null)==='paste';
            $createdInTransit=($body['draftTransit']??false)===true;
            $transitStatus=$createdInTransit ? workspace_trip_transit_draft_status($t,$draft) : null;
            $tripStatus=$body['column']==='A' ? null : $transitStatus;
            $body['row']=workspace_create_record($t,$pasted ? null : $date,
                $pasted && $date!==null ? workspace_trip_date_key($date) : null,tripStatus:$tripStatus);
            $created=['createdRow'=>$body['row']];
            if ($date!==null) {
                workspace_trip_claim_draft_slots($t,[$draft=>['row'=>$body['row'],'slot'=>!empty($body['draftDaySlot'])]],$request);
            }
        }
        $r=$documentBotRecordId===null
            ? wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=FALSE FOR UPDATE',[$t['id'],$body['row']])->fetch()
            : wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND id=? FOR UPDATE',[$t['id'],$body['row'],$documentBotRecordId])->fetch();
        if (!$r) throw new ApiError('not_found','Строка не найдена.',404);
        $old=wquery('SELECT * FROM cell_versions WHERE record_id=? AND field_key=? FOR UPDATE',[$r['id'],$body['column']])->fetch();$revision=$old?(int)$old['revision']:0;
        if($revision!==$body['revision'])throw new ApiError('revision_conflict','Коллега уже изменил эту ячейку. Ваш ввод сохранён; откройте актуальное значение перед повторным сохранением.',409);
        $values=json_decode($r['values_json'],true);$key=$body['column'];$before=$body['currentValue']??($old?$old['value']:workspace_string($values[$key]??''));
        if (isset(WORKSPACE_TRIP_TERMINAL_FIELDS[$key]) && workspace_trip_storage_enabled($t)) {
            $terminal=wquery("SELECT e.name FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id
                WHERE rr.record_id=? AND rr.field_key='E'",[$r['id']])->fetchColumn();
            workspace_trip_terminal_fields_require(workspace_trip_terminal_fields_blocked(
                $terminal===false ? ($values['E']??null) : $terminal));
        }
        if ($documentBotRecordId===null && $t['slug']==='vyvoz' && !isset(WORKSPACE_TRIP_DELIVERED_FIELDS[$key]) &&
            !workspace_role_matrix_can('trip.delivered-other')) {
            $statusVersion=wquery("SELECT v.*,e.name AS status_name FROM cell_versions v
                LEFT JOIN catalog_entries e ON e.id=v.status_id WHERE v.record_id=? AND v.field_key='A'",[$r['id']])->fetch()?:[];
            if (workspace_trip_delivered_name(workspace_trip_delivered_status($r,$statusVersion))) {
                workspace_role_matrix_require('trip.delivered-other');
            }
        }
        if($key==='A'&&!empty($old['status_id'])){$latestName=wquery('SELECT name FROM catalog_entries WHERE id=?',[$old['status_id']])->fetchColumn();if($latestName!==false)$before=$latestName;}
        $protectField=$t['slug']==='vyvoz' && $body['row']>0 && !$created && !$rangeDeliveryChecked
            && isset(WORKSPACE_TRIP_DELIVERED_FIELDS[$key]);
        if ($protectField && (!$fromTripTransport || !empty($body['fieldColorOnly']))) {
            workspace_trip_require_delivered_confirmation($t,[$body['row']=>[$key=>true]],$deliveryRequest,records:[$r]);
        }
        if (!empty($body['fieldColorOnly'])) {
            $result=workspace_save_trip_field_color_only($body,$t,$r,$u,$request,$old,$values);
            if ($result['revision'] !== $revision) $activity?->cell('edit',false);
            wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$u['id'],$request,wjson($result)]);
            return $result;
        }
        $value=$body['reset']?$body['original']:$body['value'];
        if (!empty($t['internationalRegisters'])) {
            require_once __DIR__.'/WorkspaceInternationalRegisters.php';
            if (!$body['reset'] && $value!==workspace_string($values[$key]??'')) {
                $value=workspace_international_register_value($t['slug'],$key,$value);
                if ($value!=='' && (empty($body['legacyCatalogPaste']) || workspace_international_request_staff_field($t['slug'],$key)) &&
                    workspace_international_restricted_choice($t['slug'],$key) &&
                    !in_array($value,workspace_international_inline_choices($t,$key),true)) {
                    throw new ApiError('invalid_reference','Выберите значение из списка.');
                }
            }
        }
        if ($key==='AZ' && !$body['reset'] && workspace_trip_storage_enabled($t)) {
            $mode=workspace_trip_storage_mode($value);
            if (trim($value)!=='' && $mode==='') throw new ApiError('invalid_tariff_mode','Выберите ГТД или ВТТ.');
            $value=$mode;
        }
        if (isset(WORKSPACE_TRIP_CALC_INPUTS[$key]) && !$body['reset'] && workspace_trip_storage_enabled($t)) {
            $value=workspace_trip_calc_input($value);
        }
        $clear=($body['editAction']??null)==='clear';
        $previousCharge=$values['tripChargeOptions'][$key]??null;
        $nextCharge=$previousCharge;
        if ($t['slug']==='vyvoz' && isset(WORKSPACE_TRIP_CHARGE_VARIANTS[$key])) {
            if ($value==='' || $body['reset']) {
                $nextCharge=null;
            } elseif (array_key_exists('tripChargeOption',$body)) {
                $nextCharge=$body['tripChargeOption']?:null;
            }
        }
        $chargeChanged=$previousCharge!==$nextCharge;
        $chargeUndo=$chargeChanged ? ['previousTripChargeOption'=>$previousCharge??''] : [];
        if ($chargeChanged) {
            if ($nextCharge!==null) $values['tripChargeOptions'][$key]=$nextCharge;
            else {
                unset($values['tripChargeOptions'][$key]);
                if (!$values['tripChargeOptions']) unset($values['tripChargeOptions']);
            }
        }
        $formulaField=array_key_exists('tripFormula',$body);
        $previousFormula=$formulaField ? ($values['tripFormulas'][$key]??null) : null;
        $nextFormula=$body['tripFormula']??null;
        $distanceFormula=$key==='Y' && WorkspaceTripFormula::usesDistance($nextFormula);
        if ($distanceFormula) {
            workspace_require('field','W','view',$t['id']);
            $value=workspace_trip_expense_formula_amount($nextFormula,$values['W']??null);
        }
        $formulaChanged=$previousFormula!==$nextFormula;
        $formulaResult=$formulaField ? ['formula'=>$nextFormula] : [];
        if ($formulaChanged) {
            if ($nextFormula!==null) $values['tripFormulas'][$key]=$nextFormula;
            else {
                unset($values['tripFormulas'][$key]);
                if (!$values['tripFormulas']) unset($values['tripFormulas']);
            }
        }
        $fieldColorChange=workspace_trip_field_color_change($t,$key,$values,$body['fieldColorStatus']??null,$clear);
        $reference=null;$binding=null;$entry=null;$links=vitrine_catalog_links($t);$link=$links[$key]??null;
        $historicalCatalog=!empty($body['legacyCatalogPaste']);
        if ($t['slug']==='vyvoz' && $key==='O' && !$fromTripTransport && $value!==workspace_string($values['O']??'')) {
            workspace_trip_transport_require_expense($values);
        }
        if ($t['slug']==='vyvoz' && $key==='O' && $value!=='' && $value!==$before
            && !$fromTripTransport && !$body['reset']) {
            $value=workspace_trip_transport_input($t,$r,$values,$links['S']??null,$value);
        }
        $recalculatedExpense=null;
        $previousExpense=workspace_string($values['Y']??'');
        $expenseFormula=$values['tripFormulas']['Y']??null;
        if ($t['slug']==='vyvoz' && $key==='W' && $value!==$before && !$replaceTripExpense
            && WorkspaceTripFormula::usesDistance($expenseFormula)) {
            workspace_require('field','Y','view',$t['id']);
            workspace_require('field','Y','edit',$t['id']);
            if (!$rangeDeliveryChecked) {
                workspace_trip_require_delivered_confirmation($t,[$body['row']=>['Y'=>true]],$deliveryRequest,records:[$r]);
            }
            $newExpense=workspace_trip_expense_formula_amount($expenseFormula,$value);
            if ($newExpense!==$previousExpense) $recalculatedExpense=$newExpense;
        }
        $checksCarrier=isset($links['S']) && (in_array($key,['S','Y'],true) || $recalculatedExpense!==null);
        $carrierNames=$checksCarrier ? vitrine_trip_people_catalog_names($links['S']['id']) : [];
        $previousCarrier=0;
        if ($checksCarrier) {
            $carrierRef=wquery("SELECT e.id,e.catalog_id AS catalogId FROM record_references rr JOIN catalog_entries e
                ON e.id=rr.entry_id WHERE rr.record_id=? AND rr.field_key='S'",[$r['id']])->fetch()?:null;
            $previousCarrier=vitrine_trip_people_source_id($links['S'],$carrierRef,$carrierNames,workspace_string($values['S']??''));
            if ((($key==='Y' && $value!=='') || $recalculatedExpense!==null) && !$previousCarrier) {
                throw new ApiError('carrier_required',VITRINE_TRIP_EXPENSE_CARRIER_REQUIRED,409);
            }
        }
        $marginEnabled=workspace_trip_margin_enabled($t);
        $previousExpenseMargin=$marginEnabled && $key==='Y' ? workspace_trip_margin($values) : null;
        $expenseVatChanged=false;
        $expenseVatResult=[];
        if ($key==='Y' && $t['slug']==='vyvoz') {
            $previousVat=workspace_expense_vat_rate($values['tripExpenseVatRate']??null);
            $legacyExpense=workspace_expense_vat_needs_review($values['Y']??null,$previousVat);
            if ($legacyExpense && ($value==='' || $body['reset']) &&
                workspace_expense_vat_carrier_rate($previousCarrier)!==null) {
                workspace_expense_vat_require_legacy_logist();
            }
            $nextVat=null;
            if ($value!=='' && !$body['reset']) {
                workspace_trip_expense_require_income($values);
                $copy=$body['copiedExpense']??null;
                $vat=$body['expenseVat']??($copy['vat']??null);
                $sameCarrierCopy=$copy!==null && $vat===($copy['vat']??null) && $previousCarrier===$copy['carrier'];
                $completeLegacy=$legacyExpense && $copy===null && isset($body['expenseVat'])
                    && ($body['editAction']??null)==='edit';
                if ($legacyExpense && !$completeLegacy) {
                    throw new ApiError('expense_vat_confirmation_required',
                        'Откройте «Расход» и подтвердите сумму в редакторе.',409);
                }
                $nextVat=workspace_expense_vat_rate($verifiedEzzExpenseRate)
                    ?? workspace_expense_vat_select($previousCarrier,$previousVat,$vat['rate']??null,$sameCarrierCopy,$completeLegacy);
                $value=workspace_expense_vat_gross($value,$vat['side']??'gross',$nextVat);
            }
            $expenseVatChanged=$previousVat!==$nextVat;
            if ($nextVat===null) unset($values['tripExpenseVatRate']);
            else $values['tripExpenseVatRate']=$nextVat;
            $expenseVatResult=[
                'expenseVatRate'=>$nextVat??workspace_expense_vat_carrier_rate($previousCarrier),
                'expenseVatNeedsReview'=>workspace_expense_vat_needs_review($value,$nextVat),
            ];
            $net=workspace_trip_expense_net_minor($value,$nextVat);
            $expenseVatResult['tripVatNet']=$net===null ? null : workspace_trip_amount_label($net);
        } elseif ($key==='X' && $marginEnabled) {
            $net=workspace_trip_income_net_minor($value);
            $expenseVatResult['tripVatNet']=$net===null ? null : workspace_trip_amount_label($net);
        }
        $expenseMarginRule=null;
        $expenseMarginOverride=false;
        $expenseMarginResult=[];
        $updatesExpense=$key==='Y' && $value!=='' && ($value!==$before || $expenseVatChanged);
        $expenseToCheck=$updatesExpense && !$body['reset'] ? $value : $recalculatedExpense;
        if ($marginEnabled && $key==='Y' && $value!=='' && ($body['reset'] && $updatesExpense || $formulaChanged)) {
            workspace_trip_expense_require_income($values);
        }
        if ($expenseToCheck!==null && $marginEnabled) {
            $marginClientId=0;
            if (isset($links['B'])) {
                $clientReference=wquery('SELECT e.id,e.catalog_id AS catalogId FROM record_references rr
                    JOIN catalog_entries e ON e.id=rr.entry_id WHERE rr.record_id=? AND rr.field_key=?',
                    [$r['id'],'B'])->fetch()?:null;
                $clientCatalogId=(int)$links['B']['id'];
                $marginClientId=($clientReference && (int)$clientReference['catalogId']===$clientCatalogId) ? (int)$clientReference['id']
                    : (int)(vitrine_find_catalog_entry($clientCatalogId,workspace_string($values['B']??''),true)['id']??0);
            }
            $expenseMarginOverride=WorkspaceTripExpenseAttempts::check(
                $t['id'],(int)$r['id'],$u,$request,$values,$expenseToCheck,$expenseMarginRule,$marginClientId);
        }
        $driverField=($link['kind']??null)==='fleet-drivers';
        $previousDriver=$driverField ? (int)wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='P'",[$r['id']])->fetchColumn() : 0;
        $orderedParty=$t['slug']==='vyvoz' && ($link['kind']??null)==='edo-counterparties'
            ? (WORKSPACE_TRIP_ORDERED_EDO_PARTIES[$key]??null) : null;
        $orderedPartyChanged=false;
        $orderedPartyResult=[];
        $copiedUnload=$body['copiedUnload']??null;
        $historicalUnload=false;
        $oldTripUnload=$values['tripUnloadPoints']??[];
        $nextTripUnload=[];
        $tripUnloadView=null;
        $tripUnloadChanged=false;
        $dropoffResult=[];$dropoffChanged=false;
        if ($key==='M' && ($link['kind']??null)==='dropoff-points') {
            $priorPoint=(int)wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='M'",[$r['id']])->fetchColumn();
            if (isset($body['dropoffDetails']) && !vitrine_find_catalog_entry($link['id'],$value) && (!$priorPoint || $value!==$before)) {
                throw new ApiError('invalid_reference',$link['invalid']);
            }
            if ($clear) {
                $previousDropoff=$values['dropoffDetails']??[];
                $nextDropoff=[];
                unset($values['dropoffDetails']);
                $dropoffResult=['dropoffDetails'=>$nextDropoff];
                $dropoffChanged=$previousDropoff!==$nextDropoff;
            } elseif (isset($body['dropoffDetails'])) {
                [$previousDropoff,$nextDropoff]=workspace_dropoff_update_flight($values,$body,$before,(bool)$priorPoint);
                $dropoffResult=['dropoffDetails'=>$nextDropoff];
                $dropoffChanged=$previousDropoff!==$nextDropoff;
            }
        }
        $resetUnload=$key==='K' && $link && $body['reset'];
        if ($resetUnload) {
            $originalClient=workspace_string(json_decode($r['baseline_json'],true)['B']??'');
            $sameClient=vitrine_catalog_key($originalClient)===vitrine_catalog_key(workspace_string($values['B']??''));
            if (!$sameClient) $value='';
        }
        if($link){
            $binding=$link['id'];
            workspace_require('catalog',(string)$binding,'view',$t['id']);
            $party=$link['kind']==='edo-counterparties';
            if ($party) {
                $oldPartyId=(int)wquery('SELECT entry_id FROM record_references WHERE record_id=? AND field_key=?',[$r['id'],$key])->fetchColumn();
                if (!$orderedParty) $partyProfiles=workspace_edo_party_profiles($binding);
            }
            if (isset($body['unloadPoints']) && $key==='K' && $link['kind']==='unload-points') {
                [$nextTripUnload,$tripUnloadView]=vitrine_trip_unload_selection($t,$r,$values,$binding,$body['unloadPoints']);
                $reference=$nextTripUnload[0]['pointId']??null;
                $value=$tripUnloadView['value'];
            } elseif ($orderedParty) {
                $partyDirectory=workspace_trip_ordered_party_directory($binding,fresh:true);
                $previousParties=workspace_trip_ordered_party_ids($key,$values,$oldPartyId);
                $nextParties=[];
                $keepHistorical=$historicalCatalog || !empty($body['legacyTripOrderedParty']);
                if (!$body['reset'] && !$keepHistorical) {
                    if (isset($body['copiedTripOrderedPartyIds'])) {
                        $nextParties=$body['copiedTripOrderedPartyIds'];
                    } elseif (isset($body[$orderedParty['input']]) || $value!=='') {
                        $choices=[];
                        foreach ($partyDirectory as $id=>$option) {
                            if (workspace_trip_ordered_party_available($key,$option) || in_array($id,$previousParties,true)) {
                                $choices[vitrine_catalog_key($option['label'])]=$id;
                            }
                        }
                        foreach ($body[$orderedParty['input']]??[$value] as $label) {
                            $id=$choices[vitrine_catalog_key($label)]??null;
                            if (!$id) throw new ApiError('invalid_reference',$link['invalid']);
                            $nextParties[]=$id;
                        }
                    }
                    $nextParties=workspace_trip_ordered_party_selection($key,$nextParties,$previousParties,$partyDirectory,$link);
                }
                $orderedPartyChanged=$previousParties!==$nextParties;
                if ($orderedPartyChanged) {
                    if ($nextParties) $values[$orderedParty['ids']]=$nextParties;
                    else unset($values[$orderedParty['ids']]);
                }
                $reference=$nextParties[0]??null;
                $partyLabels=workspace_trip_ordered_party_labels($nextParties,$partyDirectory);
                if (!$body['reset'] && !$keepHistorical) $value=implode(' · ',$partyLabels);
                $orderedPartyResult=[$orderedParty['labels']=>$partyLabels];
                if ($key==='AE') $orderedPartyResult['multipleConsigneesFill']=workspace_trip_consignee_fill($nextParties);
            } elseif (!$historicalCatalog && $party && $value!=='' && !$body['reset']) {
                [,, $partyOptions]=vitrine_catalog_options($t,[$key=>$link]);
                $reference=$partyOptions[$key][vitrine_catalog_key($value)]??null;
                if (!$reference) throw new ApiError('invalid_reference',$link['invalid']);
                $partyName=wquery('SELECT name FROM catalog_entries WHERE id=?',[$reference])->fetchColumn();
                $value=workspace_edo_party_label($partyName,$partyProfiles[$reference]);
            } elseif ($driverField && $value!=='' && !$body['reset']) {
                $entry=vitrine_find_trip_driver($binding,$value);
                if (!$entry) {
                    if ($value!==$before) throw new ApiError('invalid_reference',$link['invalid']);
                    $reference=$previousDriver ?: null;
                } else {
                    $reference=$entry['id'];
                    $value=$entry['name'];
                }
            } elseif (!$historicalCatalog && !$party && !$driverField && $value!=='') {
                $unload=$link['kind']==='unload-points';
                $entry=match (true) {
                    $unload=>$body['reset']?null:vitrine_find_unload_point($t,$r,$values,$binding,$value,$copiedUnload['pointId']??0),
                    default=>vitrine_find_catalog_entry($binding,$value),
                };
                if ($unload && $copiedUnload && !$copiedUnload['pointId']) {
                    $clientName=workspace_string($values['B']??'');
                    $clientId=(int)wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='B'",[$r['id']])->fetchColumn();
                    $sourceClient=vitrine_unload_client_key($t,$copiedUnload['client'],$copiedUnload['clientId']);
                    if (($clientName!=='' || $clientId) && vitrine_unload_client_key($t,$clientName,$clientId)!==$sourceClient) {
                        throw new ApiError('invalid_reference',$link['invalid']);
                    }
                    $historicalUnload=!$entry || workspace_unload_primary($entry)!==$copiedUnload['contact'];
                    if ($historicalUnload) $entry=null;
                }
                if($entry){
                    $reference=(int)$entry['id'];
                    $value=$unload?$entry['address']:$entry['name'];
                } elseif ($body['reset'] && in_array($key,['B','S'],true)) {
                    $names=vitrine_trip_people_catalog_names($binding);
                    $reference=$names[vitrine_catalog_key($value)]??null;
                } elseif (!$body['reset'] && ($unload || $value!==$before) &&
                    !$historicalUnload && !($link['kind']==='terminals-main' && !empty($body['legacyTerminalPaste']))) {
                    throw new ApiError('invalid_reference',$link['invalid']);
                }
            }
        } elseif ($binding=vitrine_generic_catalog_bindings($t)[$key]??null) {
            workspace_require('catalog',(string)$binding,'view',$t['id']);
            if ($value!=='') {
                $entry=vitrine_find_catalog_entry($binding,$value);
                $reference=$entry ? (int)$entry['id'] : null;
                $allowsCustom=!$entry && !empty($t['internationalRegisters']) && !$body['reset'] &&
                    workspace_international_catalog_accepts_details($t['slug'],$key,$value,(int)$binding);
                if (!$reference && !$historicalCatalog && !$body['reset'] && !$allowsCustom) {
                    throw new ApiError('invalid_reference','Выберите значение из справочника этой таблицы.');
                }
                if ($entry) $value=workspace_international_table($t['slug']) && in_array($key,['P','Q'],true)
                    ? mb_strtoupper($entry['name']) : $entry['name'];
                elseif ($allowsCustom && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE && in_array($key,['P','Q'],true)) {
                    workspace_require('catalog',(string)$binding,'edit',$t['id']);
                    $name=workspace_catalog_validate_name($value);
                    $reference=workspace_undo_exclude(static function () use ($binding,$name): int {
                        wquery('INSERT INTO catalog_entries(catalog_id,name,normalized) VALUES(?,?,?)',
                            [$binding,$name,vitrine_catalog_key($name)]);
                        return (int)workspace_db()->lastInsertId();
                    });
                    workspace_audit(['tableId'=>$t['id'],'category'=>'catalog','label'=>next_label($t['columns'],$key),
                        'action'=>'create','after'=>['name'=>$name,'_historyCatalogId'=>$binding]]);
                }
            }
        }
        $statusId=$key==='A' ? ($body['statusId']??null) : null;
        $vyvozStatus=$t['slug']==='vyvoz' && $key==='A';
        $tripCancelled=$vyvozStatus && !$body['reset'] && $statusId!==null && workspace_trip_cancelled_name($value);
        $wasCancelled=$vyvozStatus && !empty($old['active']) && !empty($old['status_id']) && workspace_trip_cancelled_name($before);
        $cancellationChanged=$tripCancelled!==$wasCancelled;
        $writeValue=$before!==$value || $cancellationChanged || ($historicalUnload && workspace_string($values[$key]??'')!==$value);
        $carrierResult=[];
        $carrierChanged=false;
        if ($checksCarrier && $key==='S') {
            $nextCarrier=(int)($reference ?: ($carrierNames[vitrine_catalog_key($value)]??0));
            $carrierChanged=$previousCarrier!==$nextCarrier || (!$nextCarrier && $writeValue) || $resetTripAssignment;
            if ($carrierChanged && workspace_expense_vat_needs_review($values['Y']??null,
                workspace_expense_vat_rate($values['tripExpenseVatRate']??null)) &&
                workspace_expense_vat_carrier_rate($previousCarrier)!==null) {
                workspace_expense_vat_require_legacy_logist();
            }
            $carrierResult=['expenseCarrierSelected'=>(bool)$nextCarrier];
        }
        if ($protectField && $fromTripTransport && ($carrierChanged || $writeValue || $fieldColorChange['changed'])) {
            workspace_trip_require_delivered_confirmation($t,[$body['row']=>[$key=>true]],$deliveryRequest,records:[$r]);
        }
        $statusPatch=$vyvozStatus && workspace_can('field','A','view',$t['id'])
            ? ['tripDelivered'=>workspace_trip_delivered_name($value),'tripCancelled'=>$tripCancelled] : [];
        $orderResult=[];
        $orderChanged=false;
        if ($key==='B' && $link && ($clear || workspace_client_order_status_can_view($t))) {
            $oldOrderStatus=(string)($values['clientOrderStatus']??'');
            $nextOrderStatus=$clear ? '' : ($body['orderStatus']??$oldOrderStatus);
            if (workspace_client_order_status_can_view($t)) $orderResult=['orderStatus'=>$nextOrderStatus];
            $orderChanged=$nextOrderStatus!==$oldOrderStatus;
            if ($orderChanged && $nextOrderStatus!=='' && !isset(workspace_active_client_order_statuses(true)[$nextOrderStatus])) {
                throw new ApiError('invalid_order_status','Выберите действующий статус из справочника.');
            }
            if ($orderChanged) {
                if ($nextOrderStatus==='') unset($values['clientOrderStatus']);
                else $values['clientOrderStatus']=$nextOrderStatus;
            }
        }
        $unloadResult=[];
        if ($key==='K' && ($link['kind']??null)==='unload-points') {
            $tripUnloadChanged=$oldTripUnload!==$nextTripUnload;
            if ($nextTripUnload) $values['tripUnloadPoints']=$nextTripUnload;
            else unset($values['tripUnloadPoints']);
            if ($tripUnloadView!==null || $tripUnloadChanged) {
                $unloadResult['tripUnload']=$nextTripUnload ? array_diff_key($tripUnloadView,['contact'=>true]) : null;
            }
        }
        $unloadId=$links['K']['id']??null;
        if ($key==='B' && $unloadId && workspace_can('field','K','view',$t['id'])
            && workspace_can('catalog',(string)$unloadId,'view',$t['id'])) {
            $points=workspace_unload_points($unloadId,$reference ?: null);
            $unloadResult['unloadChoices']=workspace_unload_row_options(
                workspace_unload_options_by_client($points,$unloadId),$reference,$value);
        }
        $active=$tripCancelled || $nextFormula!==null || $nextCharge!==null || (bool)$nextTripUnload ||
            ($orderedParty && !empty($values[$orderedParty['ids']])) || $value!==($body['comparisonOriginal']??$body['original']);
        $action=$body['editAction']??($body['reset']?'reset':'edit');if(!in_array($action,['edit','paste','undo','reset','clear'],true))$action='edit';
        $operation=bin2hex(random_bytes(16));
        $unloadChanged=false;
        if ($key==='B' && $unloadId && ($clear || vitrine_catalog_key($before)!==vitrine_catalog_key($value))) {
            wquery("DELETE FROM record_references WHERE record_id=? AND field_key='K'",[$r['id']]);
            unset($values['tripUnloadPoints']);
            $tripUnloadChanged=(bool)$oldTripUnload;
            foreach (['K','L'] as $column) {
                $patch=vitrine_update_catalog_value($t,$r,$values,$column,'',workspace_string($values[$column]??''),$u,$action,$request,$operation,false);
                $unloadChanged=$unloadChanged || $patch!==null;
                if ($patch && workspace_can('field',$column,'view',$t['id'])) $unloadResult['unloadCells'][]=$patch;
            }
            if ($unloadChanged && isset($body['rangeEdit'])) $unloadResult['unloadChanged']=true;
        }
        $dependentPatch=$phonePatch=null;
        $documentsChanged=false;
        if ($driverField && ($clear || $body['reset'] || $entry || $value!==$before)) {
            $phoneColumn=$link['phoneTarget'];
            $phones=$body['reset'] ? vitrine_catalog_original_value($r,$phoneColumn) : workspace_fleet_driver_phones((int)$reference);
            $phonePatch=vitrine_update_catalog_value($t,$r,$values,$phoneColumn,$phones,
                workspace_string($values[$phoneColumn]??''),$u,$action,$request,$operation,false,workspace_fleet_trip_phone_display($phones));
            $documentsChanged=workspace_fleet_trip_documents_save($t,$r,(int)$reference,$body['reset'],$action,$request,$operation);
        }
        $driverReferenceChanged=$driverField && (int)$reference!==$previousDriver;
        if (!isset($body['fieldColorStatus']) && ($carrierChanged || $driverReferenceChanged || ($driverField && $writeValue)) &&
            isset($values['fieldColorStatuses'][$key])) {
            $fieldColorChange=workspace_trip_field_color_change($t,$key,$values,null,true);
        }
        $keepTripLogist=$t['slug']==='vyvoz' && $key==='S' && !empty($values['tripLogistAccountId']);
        if(!$keepTripLogist&&isset($link['target'])&&($clear||$reference||$historicalUnload||$tripUnloadChanged||$orderedPartyChanged||$value!==$before||(!empty($party)&&$body['reset'])||($key==='K'&&$body['reset']))){
            $shown=null;
            if ($key==='K') {
                $previous=workspace_string($values['L']??'');
                $pointPhones=$entry ? workspace_unload_additional_phones([$entry['id']=>$entry]) : [];
                $next=$tripUnloadView['contact']??($historicalUnload ? $copiedUnload['contact'] :
                    ($resetUnload && $sameClient ? vitrine_catalog_original_value($r,'L') :
                        ($entry ? workspace_unload_trip_contact($entry,$pointPhones[$entry['id']]??[]) : '')));
                // A long route can exceed the TEXT limit of the saved fallback. The linked view still reads every phone.
                if ($nextTripUnload && strlen($next)>65535) {
                    $shown=$next;
                    $next=mb_strcut($next,0,65535,'UTF-8');
                }
            } elseif ($orderedParty) {
                $previous=$key==='AE' && !$previousParties ? vitrine_catalog_original_value($r,$link['target'])
                    : workspace_trip_ordered_party_operators($previousParties,$partyDirectory);
                $next=$key==='AE' && $body['reset'] ? vitrine_catalog_original_value($r,$link['target'])
                    : workspace_trip_ordered_party_operators($nextParties,$partyDirectory);
            } elseif (!empty($party)) {
                $target=$link['target'];
                $previous=$oldPartyId ? workspace_edo_party_operator($partyProfiles[$oldPartyId]??[])
                    : vitrine_catalog_original_value($r,$target);
                $next=$body['reset'] ? vitrine_catalog_original_value($r,$target)
                    : workspace_edo_party_operator($partyProfiles[$reference]??[]);
            } else {
                $entries=vitrine_catalog_values($link);
                if (in_array($link['kind'],['clients','carriers'],true)) {
                    $names=$key==='S' ? $carrierNames : vitrine_trip_people_catalog_names($binding);
                    $previousId=$key==='S' ? $previousCarrier : vitrine_trip_people_source_id($link,
                        wquery("SELECT e.id,e.catalog_id AS catalogId FROM record_references rr JOIN catalog_entries e
                            ON e.id=rr.entry_id WHERE rr.record_id=? AND rr.field_key='B'",[$r['id']])->fetch()?:null,$names,$before);
                    $nextId=$reference ?: (int)($names[vitrine_catalog_key($value)]??0);
                    $previous=$entries[$previousId]??'';
                    $next=$entries[$nextId]??'';
                } else {
                    $previousEntry=vitrine_find_catalog_entry($binding,$before);
                    $previous=$entries[$previousEntry['id']??0]??'';
                    $next=$entries[$reference]??'';
                }
            }
            $dependentPatch=vitrine_update_catalog_value($t,$r,$values,$link['target'],$next,$previous,$u,$action,$request,$operation,
                !$clear&&empty($party)&&$key!=='K'&&$link['target']!=='AM',shown:$shown,forceRevision:$shown!==null && $tripUnloadChanged);
        }
        $catalogStyle=[];
        if ($t['slug']==='vyvoz' && ($link['kind']??null)==='unload-points') {
            $catalogStyle=['catalogFill'=>$tripUnloadView===null ? ($entry['color']??null) : $tripUnloadView['color']];
        } elseif(vitrine_catalog_uses_cell_fill($link['kind']??'') ||
            (!empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE && $key==='AU')){
            if(!$historicalCatalog&&!$entry&&$value!=='')$entry=vitrine_find_catalog_entry($binding,$value,$link['kind']==='terminals-main');
            $catalogStyle=['catalogFill'=>$entry['color']??null];
        }
        $dependentColumn=$dependentPatch ? (array_column($t['columns'],null,'letter')[$link['target']]??['letter'=>$link['target']]) : null;
        $derived=$created+($dependentColumn && workspace_vitrine_field_visible($dependentColumn,$t['id']) ? ['dependentCell'=>$dependentPatch] : []);
        if ($phonePatch && workspace_can('field',$phonePatch['column'],'view',$t['id'])) $derived['dependentCells']=[$phonePatch];
        if ($documentsChanged) $derived['fleetDocumentsChanged']=true;
        if ($carrierChanged && $clearCarrierAssignment) {
            $assignment=workspace_trip_transport_clear_assignment($t,$r,$values,$links['P']??null,$u,$request,$operation);
            if ($assignment['patches']) $derived['dependentCells']=$assignment['patches'];
            if ($assignment['documentsChanged']) $derived['fleetDocumentsChanged']=true;
        }
        $updateMargin=$marginEnabled && ($carrierChanged || $recalculatedExpense!==null || $expenseVatChanged ||
            ($writeValue && in_array($key,['X','Y'],true)));
        $previousMargin=$updateMargin ? ($previousExpenseMargin??workspace_trip_margin($values)) : '';
        if ($carrierChanged) {
            $expenseColor=$resetTripAssignment ? workspace_trip_field_color_change($t,'Y',$values,null,true) : null;
            if ($expenseColor!==null) {
                workspace_trip_field_color_audit($expenseColor,$t,$r,'Y','clear',$request,$operation);
                foreach (['Формула'=>$expenseFormula,'НДС'=>WORKSPACE_EXPENSE_VAT_OPTIONS[$values['tripExpenseVatRate']??'']??null]
                    as $label=>$previousExpenseDetail) {
                    if ($previousExpenseDetail===null || $previousExpenseDetail==='') continue;
                    workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>'Y',
                        'label'=>'Расход · '.$label,'before'=>$previousExpenseDetail,'after'=>'','action'=>'clear',
                        'requestId'=>$request,'operationId'=>$operation]);
                }
            }
            unset($values['tripExpenseMarginOverride'],$values['tripFormulas']['Y'],$values['tripExpenseVatRate']);
            if (($values['tripFormulas']??null)===[]) unset($values['tripFormulas']);
            $expensePatch=vitrine_update_catalog_value($t,$r,$values,'Y','',workspace_string($values['Y']??''),
                $u,'clear',$request,$operation,false,publish:false,forceRevision:true);
            $expensePatch['formula']=null;
            $expensePatch['expenseVatRate']=workspace_expense_vat_carrier_rate($nextCarrier);
            $expensePatch['expenseVatNeedsReview']=false;
            $expensePatch['tripVatNet']=null;
            if ($expenseColor!==null) $expensePatch+=['expenseMarginOverride'=>false]+$expenseColor['result'];
            workspace_event('cell.changed',$expensePatch);
            if (workspace_can('field','Y','view',$t['id'])) $derived['dependentCells'][]=$expensePatch;
        }
        if ($recalculatedExpense!==null) {
            if ($expenseMarginOverride) $values['tripExpenseMarginOverride']=true;
            else unset($values['tripExpenseMarginOverride']);
            $expensePatch=vitrine_update_catalog_value($t,$r,$values,'Y',$recalculatedExpense,$previousExpense,
                $u,$action,$request,$operation,false,publish:false);
            $recalculatedVatRate=$values['tripExpenseVatRate']??null;
            $net=workspace_trip_expense_net_minor($recalculatedExpense,$recalculatedVatRate);
            $expensePatch+=['formula'=>$expenseFormula,'expenseMarginOverride'=>$expenseMarginOverride,
                'expenseVatNeedsReview'=>workspace_expense_vat_needs_review($recalculatedExpense,$recalculatedVatRate),
                'tripVatNet'=>$net===null ? null : workspace_trip_amount_label($net)];
            workspace_event('cell.changed',$expensePatch);
            $derived['dependentCells'][]=$expensePatch;
        }
        if(!$writeValue && !$carrierChanged && !$driverReferenceChanged && !$orderChanged && !$dropoffChanged && !$tripUnloadChanged && !$orderedPartyChanged && !$formulaChanged && !$chargeChanged && !$expenseVatChanged && !$fieldColorChange['changed']){
            $result=['revision'=>$revision,'value'=>$value,'edited'=>$active,'requestId'=>$request]+$derived+$orderResult+$catalogStyle+$unloadResult+$orderedPartyResult+$dropoffResult+$formulaResult+$fieldColorChange['result']+$carrierResult+$statusPatch+$expenseVatResult;
            if ($binding && $reference) {
                wquery('INSERT INTO record_references VALUES(?,?,?) ON DUPLICATE KEY UPDATE entry_id=VALUES(entry_id)',[$r['id'],$key,$reference]);
                $result+=['referenceId'=>$reference,'catalogId'=>(int)$binding];
            }
            $resetDropsReference=$body['reset'] && (!empty($party)||in_array($key,['K','P'],true) ||
                (!$reference&&in_array($key,['B','S'],true)));
            if($link && ($clear||$historicalUnload||$resetDropsReference)){
                wquery('DELETE FROM record_references WHERE record_id=? AND field_key=?',[$r['id'],$key]);
                $result+=['referenceId'=>0,'catalogId'=>(int)$binding];
            }
            if($dependentPatch || $phonePatch || $unloadChanged)wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$r['id']]);
            wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$u['id'],$request,wjson($result)]);return $result;
        }
        $activity?->cell($action,$writeValue);
        $revision++;
        $transitStatusChanged=$vyvozStatus && $writeValue
            && workspace_trip_has_no_pickup_day($values['F']??null,$values['tripClipboardDay']??null)
            && workspace_trip_transit_status($before)!==workspace_trip_transit_status($value);
        if ($writeValue) {
            if ($t['slug']==='vyvoz' && $key==='F') {
                $scheduleTransit=workspace_trip_date_key($value)!==null
                    && ($createdInTransit || workspace_trip_undated_transit_record((int)$r['id'],$values));
                workspace_trip_update_loading_date($values,$value,!empty($body['tripMove']) || $scheduleTransit);
            } else {
                $values[$key]=$value;
                if ($key==='O') unset($values['tripVehicleBrands']);
            }
        }
        if ($t['slug']===WORKSPACE_INTERNATIONAL_REQUESTS && $key==='A' && $writeValue && !$body['reset'] && $action!=='undo') {
            $derived['dependentCells']=workspace_international_request_stage($t,$r,$values,$value,$u,$request,$operation);
        }
        if (!empty($t['internationalRegisters']) && $t['slug']===WORKSPACE_INTERNATIONAL_TABLE &&
            $key==='B' && $writeValue && !$body['reset'] && $action!=='undo') {
            $derived['dependentCells']=workspace_international_fill_from_request($t,$r,$values,$value,$u,$request,$operation);
        }
        if ($key==='Y' && $t['slug']==='vyvoz' && ($writeValue || $expenseVatChanged)) {
            if ($expenseMarginOverride) $values['tripExpenseMarginOverride']=true;
            else unset($values['tripExpenseMarginOverride']);
            $expenseMarginResult=['expenseMarginOverride'=>$expenseMarginOverride];
        }
        if ($key==='AZ' && $writeValue) workspace_trip_services_change_mode($t,$r,$values,$u,$before,$action,$request,$operation);
        if ($updateMargin && ($margin=workspace_trip_margin($values))!==$previousMargin) {
            $marginPatch=vitrine_update_catalog_value($t,$r,$values,'Z',$margin,$previousMargin,$u,$action,$request,$operation,false);
            if ($marginPatch && workspace_can('field','Z','view',$t['id'])) $derived['dependentCells'][]=$marginPatch;
        }
        if($statusId){$valid=wquery("SELECT e.id FROM catalog_entries e JOIN catalog_bindings b ON b.catalog_id=e.catalog_id WHERE e.id=? AND e.active=TRUE AND b.table_id=? AND b.field_key='A'",[$statusId,$t['id']])->fetchColumn();if(!$valid)throw new ApiError('invalid_status','Статус не принадлежит справочнику этой таблицы.');}
        wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$r['id']]);
        wquery('INSERT INTO cell_versions(record_id,field_key,value,revision,active,status_id) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value),revision=VALUES(revision),active=VALUES(active),status_id=VALUES(status_id)',[$r['id'],$key,$value,$revision,(int)$active,$statusId]);
        if($key!=='A' && ($writeValue || $resetTripAssignment || $driverReferenceChanged || $reference || $historicalUnload || $orderedPartyChanged || ($key==='K' && $tripUnloadChanged))){wquery('DELETE FROM record_references WHERE record_id=? AND field_key=?',[$r['id'],$key]);if($reference)wquery('INSERT INTO record_references VALUES(?,?,?)',[$r['id'],$key,$reference]);}
        $label=next_label($t['columns'],$key);
        workspace_trip_field_color_audit($fieldColorChange,$t,$r,$key,$action,$request,$operation);
        if ($orderChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>'B','label'=>'Статус заказа','before'=>workspace_client_order_status($oldOrderStatus)['label'],'after'=>workspace_client_order_status($nextOrderStatus)['label'],'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if (($writeValue || $expenseVatChanged) && $expenseMarginOverride) {
            workspace_trip_expense_max_enqueue($body['row'],$u['name'],$values,$expenseMarginRule['minimum']??null);
        }
        if ($before!==$value) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>$key,'label'=>$label,'before'=>$before,'after'=>$value,'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        elseif ($cancellationChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],
            'column'=>$key,'label'=>$label,'before'=>$wasCancelled ? ['statusId'=>(int)$old['status_id']] : $before,
            'after'=>$tripCancelled ? ['statusId'=>(int)$statusId] : $value,'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        elseif ($orderedPartyChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],
            'column'=>$key,'label'=>$label,'before'=>$previousParties,'after'=>$nextParties,
            'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        elseif ($driverReferenceChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],
            'column'=>$key,'label'=>$label,'before'=>['entryId'=>$previousDriver],'after'=>['entryId'=>(int)$reference],
            'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if ($chargeChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>$key,
            'label'=>$label.' · Вид услуги','before'=>WORKSPACE_TRIP_CHARGE_VARIANTS[$key][$previousCharge??'']??'',
            'after'=>WORKSPACE_TRIP_CHARGE_VARIANTS[$key][$nextCharge??'']??'','action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if ($expenseVatChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],
            'column'=>'Y','label'=>'Расход · НДС','before'=>WORKSPACE_EXPENSE_VAT_OPTIONS[$previousVat??'']??'',
            'after'=>WORKSPACE_EXPENSE_VAT_OPTIONS[$nextVat??'']??'','action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if ($formulaChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>$key,
            'label'=>$label.' · Формула','before'=>$previousFormula??'','after'=>$nextFormula??'','action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if ($tripUnloadChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>'K',
            'label'=>'Точки выгрузки по рейсу','before'=>$oldTripUnload,'after'=>$nextTripUnload,
            'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if ($dropoffChanged) workspace_audit(['tableId'=>$t['id'],'recordId'=>(int)$r['id'],'row'=>$body['row'],'column'=>'M',
            'label'=>'Данные сдачи по рейсу','before'=>array_diff_key($previousDropoff,['legacy'=>true]),
            'after'=>array_diff_key($nextDropoff,['legacy'=>true]),'action'=>$action,'requestId'=>$request,'operationId'=>$operation]);
        if ($key==='M' && !$clear && $value===$before && !$reference && !empty($priorPoint)) $reference=$priorPoint;
        $status=$statusId?wquery('SELECT color FROM catalog_entries WHERE id=?',[$statusId])->fetch():null;
        $rowActionPatch=[];
        if (($t['slug']==='vyvoz' && $key==='A') || workspace_international_table($t['slug'])) {
            $savedRow=wquery('SELECT id,updated_at,archived,values_json FROM records WHERE id=?',[$r['id']])->fetch();
            $rowActionPatch=['rowToken'=>workspace_table_row_token($savedRow),'rowVersion'=>$savedRow['updated_at']];
        }
        $result=['revision'=>$revision,'value'=>$value,'edited'=>$active,'requestId'=>$request,'referenceId'=>(int)($reference??0),'catalogId'=>(int)($binding??0)]+$derived+$orderResult+$catalogStyle+$unloadResult+$orderedPartyResult+$dropoffResult+$formulaResult+$fieldColorChange['result']+$chargeUndo+$carrierResult+$rowActionPatch+$statusPatch+$expenseMarginResult+$expenseVatResult;
        if ($transitStatusChanged) $result['tripTransitChanged']=true;
        $dropoffEvent=$dropoffChanged ? ['dropoffDetails'=>array_diff_key($nextDropoff,['legacy'=>true])] : [];
        $tripMoveEvent=!empty($body['tripMove']) ? ['tripMove'=>true] : [];
        $publishCell=!$batchTripDateEvents || $key!=='F' || $t['slug']!=='vyvoz';
        if ($publishCell) {
            workspace_event('cell.changed',['tableSlug'=>$t['slug'],'row'=>$body['row'],'column'=>$key,'value'=>vitrine_compact_display($value,$body['compactKind']??null),'revision'=>$revision,'edited'=>$active,'statusId'=>$statusId,'statusColor'=>$status['color']??null,'original'=>$body['original'],'baseHash'=>hash('sha256',$r['baseline_json']),'referenceId'=>(int)($reference??0),'catalogId'=>(int)($binding??0),'actorId'=>$u['id'],'actorName'=>$u['name'],'action'=>$action,'requestId'=>$request,'operationId'=>$operation]+$orderResult+$catalogStyle+array_intersect_key($unloadResult,['tripUnload'=>true])+$dropoffEvent+$formulaResult+$fieldColorChange['result']+$carrierResult+$rowActionPatch+$statusPatch+$tripMoveEvent+$expenseMarginResult+$expenseVatResult
                +($orderedPartyChanged ? [($key==='AG' ? 'tripObserversChanged' : 'tripConsigneesChanged')=>true] : []));
        }
        if ($t['slug']==='vyvoz' && !$created && !$fromTripTransport && $action!=='undo'
            && !workspace_trip_values_have_content($values)
            && workspace_trip_values_have_content(json_decode($r['values_json'],true,512,JSON_THROW_ON_ERROR))) {
            if (!empty($body['rangeEdit'])) $result['emptyTripCandidate']=true;
            elseif (workspace_remove_empty_trip($t,$r,$values,$request)) {
                $result+=['removedRow'=>$body['row'],'original'=>$body['original'],
                    'baseHash'=>hash('sha256',$r['baseline_json']),'conflict'=>false,'statusColor'=>null,'statusId'=>null];
            }
        }
        if ($created) workspace_publish_inserted_rows($t,[$body['row']],$u['id'],$request);
        elseif ($publishCell && !isset($result['removedRow']) &&
            ($transitStatusChanged || $key===$t['carrier_column'] || ($t['slug']==='vyvoz' && $key==='F' && empty($body['tripMove'])))) {
            workspace_event('row.changed',['tableSlug'=>$t['slug'],'row'=>$body['row'],'requestId'=>$request]);
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$u['id'],$request,wjson($result)]);return $result;
    });
}
