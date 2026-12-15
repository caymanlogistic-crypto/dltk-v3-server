<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripServices.php';

const WORKSPACE_TRIP_SERVICES_COPY_FIELDS = [
    'B','BL',...WORKSPACE_TRIP_STORAGE_INPUTS,...WORKSPACE_TRIP_STORAGE_FIELDS,...WORKSPACE_TRIP_SERVICE_FIELDS,
];

function workspace_trip_services_copy_can_view(int $tableId): bool {
    if (workspace_trip_storage_client_catalog($tableId)===null) return false;
    foreach (WORKSPACE_TRIP_SERVICES_COPY_FIELDS as $column) {
        if (!workspace_can('field',$column,'view',$tableId)) return false;
    }
    return true;
}

function workspace_trip_services_copy_version(array $row): string {
    $visibleResult=array_intersect_key($row['values'],array_fill_keys(['BC','BE','BF','BL'],true));
    return hash_hmac('sha256',wjson([
        $row['recordId'],workspace_trip_services_version($row,workspace_trip_services_state($row)),
        $visibleResult,$row['tripServicesClientTotal']??null,$row['tripServicesPendingClientProcessing']??null,
    ]),csrf_token());
}

function workspace_trip_service_copy_context(array $row,int $terminalCatalog,int $clientCatalog): array {
    $values=$row['values'];
    $terminalReference=$row['references']['E']??[];
    $terminal=($terminalReference['catalogId']??null)===$terminalCatalog ? (int)$terminalReference['id']
        : (int)(vitrine_find_catalog_entry($terminalCatalog,workspace_string($values['E']??''),true)['id']??0);
    $client=workspace_trip_services_client_id($row,$clientCatalog);
    $size=vitrine_catalog_key(workspace_string($values['I']??''));
    $mode=workspace_trip_tariff_mode(workspace_string($values['AZ']??''));
    if (!$terminal || !$client || $size==='') {
        throw new ApiError('terminal_copy_context','Для обоих рейсов выберите клиента, терминал и тип контейнера.',422);
    }
    return [$client,$terminal,$size,$mode];
}

function workspace_trip_service_copy_storage_basis(?array $breakdown): ?array {
    if ($breakdown===null) return null;
    return array_map(static function(array $segment): array {
        unset($segment['from'],$segment['through']);
        return $segment;
    },$breakdown['segments']);
}

function workspace_trip_service_copy_days(array $row,array $table,array $access,array $columns,array $terminalStorage): array {
    return [
        workspace_trip_services_days($row,$table,$access,$columns),
        [$terminalStorage['BC']??'',$terminalStorage['BE']??''],
    ];
}

function workspace_trip_services_copy_check(
    array $table,array $columns,array $access,array $source,array $target,int $terminalCatalog,array $profile
): void {
    $sourceStorage=workspace_trip_services_storage_quote($source,$table,$columns);
    $targetStorage=workspace_trip_services_storage_quote($target,$table,$columns);
    foreach (['terminal','client'] as $side) {
        if (workspace_trip_service_copy_storage_basis($sourceStorage[$side]??null)
            !==workspace_trip_service_copy_storage_basis($targetStorage[$side]??null)) {
            throw new ApiError('terminal_copy_storage','У рейсов различается расчёт хранения. Проверьте даты и тарифы.',422);
        }
    }
    if (!isset($sourceStorage['terminal'])) {
        foreach (array_keys(WORKSPACE_TRIP_STORAGE_DATES) as $column) {
            if (($source['values'][$column]??'')!==($target['values'][$column]??'')) {
                throw new ApiError('terminal_copy_storage','Хранение ещё не рассчитано. Для переноса такого расчёта даты терминала должны совпадать.',422);
            }
        }
        if (!empty($source['tripStorageOverrides'])) {
            throw new ApiError('terminal_copy_storage','Сначала заполните даты для расчёта ручных начислений хранения.',422);
        }
    }

    $candidate=$target['values'];
    $services=$source['tripServices'];
    $manualStorage=$source['tripStorageOverrides']??[];
    $calculation=workspace_trip_storage_result($candidate,$target['references'],$terminalCatalog,true,
        clientFreeDays:workspace_trip_storage_client_free_days($profile),overrides:$manualStorage,
        clientSvhFreeDays:workspace_trip_storage_client_free_days($profile,WORKSPACE_CLIENT_SVH_FREE_DAYS),
        storedStorageAmount:$target['tripStoredStorageAmount']??'');
    $sourceDays=workspace_trip_service_copy_days($source,$table,$access,$columns,$source['values']);
    $candidateDays=workspace_trip_service_copy_days($target,$table,$access,$columns,$calculation['days']??[]);
    if ($sourceDays!==$candidateDays || workspace_trip_amount_minor($source['values']['BF']??null)
        !==workspace_trip_amount_minor($calculation['value'])) {
        throw new ApiError('terminal_copy_storage','У рейсов различаются дни или сумма хранения. Перенос отменён.',422);
    }
    $candidate['BF']=$calculation['value'];
    $serviceColumns=array_fill_keys(WORKSPACE_TRIP_SERVICE_FIELDS,'');
    $candidate=array_replace($candidate,$serviceColumns,workspace_trip_services_amounts($services));
    $calculated=workspace_trip_calculation_columns($terminalCatalog,array_column($columns,'letter'),true);
    workspace_trip_apply_totals($candidate,$calculated,true,true);

    $commission=$source['tripServiceCommissionOverrides']??[];
    $clientPrices=$source['tripServiceClientPriceOverrides']??[];
    $clientTotal=($candidate['BL']??'')==='' ? null : workspace_trip_services_client_amount(
        $candidate,$calculation['clientBreakdown']??null,$manualStorage,$services,
        workspace_trip_service_commission_rate($profile),$commission,$clientPrices);
    $pending=!isset($calculation['clientBreakdown']) && ($candidate['BL']??'')!==''
        ? workspace_trip_services_agreed_processing_amount($services,$clientPrices) : null;
    if (workspace_trip_amount_minor($source['values']['BL']??null)!==workspace_trip_amount_minor($candidate['BL']??null)
        || ($source['tripServicesClientTotal']??null)!==$clientTotal
        || workspace_trip_amount_minor($source['tripServicesPendingClientProcessing']??null)!==$pending) {
        throw new ApiError('terminal_copy_total','Итог ТО для нового рейса отличается от исходного. Перенос отменён.',422);
    }
}

function workspace_trip_services_copy_target_guard(array $record,array $target): void {
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $baseline=json_decode($record['baseline_json'],true,512,JSON_THROW_ON_ERROR);
    $metadata=blob_json($record['metadata_zlib']??null);
    $versions=array_column(wquery("SELECT v.*,e.name AS status_name FROM cell_versions v
        LEFT JOIN catalog_entries e ON e.id=v.status_id
        WHERE v.record_id=? AND v.field_key IN ('A','BF','BL','CY','CZ','DA','DB')",[$record['id']])->fetchAll(),null,'field_key');
    if (workspace_trip_delivered_name(workspace_trip_delivered_status($record,$versions['A']??[]))) {
        workspace_role_matrix_require('trip.delivered-other');
    }
    foreach (['BF','BL','CY','CZ','DA','DB'] as $column) {
        $version=$versions[$column]??null;
        $imported=display_cell(vitrine_cell_metadata($metadata,$column));
        $value=$version ? (!empty($version['active']) ? $version['value'] : ($imported??$baseline[$column]??''))
            : ($imported??$values[$column]??'');
        if (trim(workspace_string($value))!=='') {
            throw new ApiError('terminal_copy_target','В рейсе уже сохранён расчёт ТО или указан счёт. Перенос отменён.',409);
        }
    }
    if (workspace_trip_services_state($target) || !empty($target['tripStorageOverrides'])
        || !empty($target['tripServiceCommissionOverrides']) || !empty($target['tripServiceClientPriceOverrides'])) {
        throw new ApiError('terminal_copy_target','В рейсе уже сохранены услуги или начисления ТО. Перенос отменён.',409);
    }
}

function workspace_trip_services_copy(array $body): array {
    $number=$body['row']??null;
    $sourceNumber=$body['source']['row']??null;
    $sourceVersion=$body['source']['version']??null;
    $version=$body['version']??null;
    $request=$body['requestId']??null;
    if (!is_int($number) || $number<1 || !is_int($sourceNumber) || $sourceNumber<1 || $number===$sourceNumber
        || !is_string($sourceVersion) || !preg_match('/^[0-9a-f]{64}$/D',$sourceVersion)
        || !is_string($version) || !preg_match('/^[0-9a-f]{64}$/D',$version)
        || !is_string($request) || !preg_match('/^[a-z0-9-]{8,48}$/Di',$request)) {
        throw new ApiError('terminal_copy_rows','Скопируйте одну ячейку BL и вставьте её в BL другого рейса.',422);
    }
    $user=workspace_current_user();
    $table=workspace_table();
    $tableId=$table['id'];
    if ($table['slug']!=='vyvoz' || !workspace_trip_services_enabled($table)) {
        throw new ApiError('forbidden','Перенос расчёта доступен в Автовывозе.',403);
    }
    workspace_require('table',(string)$tableId,'view',$tableId);
    workspace_require('table',(string)$tableId,'edit',$tableId);
    if (!workspace_trip_services_copy_can_view($tableId)) {
        throw new ApiError('forbidden','Для переноса нужен доступ ко всему расчёту ТО и карточке клиента.',403);
    }
    $clientCatalog=workspace_trip_storage_client_catalog($tableId);

    return workspace_transaction(static function() use ($number,$sourceNumber,$sourceVersion,$version,$request,$user,$table,$tableId,$clientCatalog): array {
        $records=array_column(wquery('SELECT * FROM records WHERE table_id=? AND row_num IN (?,?) AND archived=FALSE ORDER BY id FOR UPDATE',
            [$tableId,$number,$sourceNumber])->fetchAll(),null,'row_num');
        if (count($records)!==2) throw new ApiError('not_found','Один из активных рейсов не найден.',404);
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user['id'],$request])->fetchColumn();
        if ($cached) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);

        $data=vitrine_data([$sourceNumber,$number],false,includeStoredStorageAmount:true);
        $rows=array_column($data['rows'],null,'rowIndex');
        if (!isset($rows[$sourceNumber],$rows[$number])) throw new ApiError('not_found','Один из активных рейсов не найден.',404);
        $source=$rows[$sourceNumber];
        $target=$rows[$number];
        workspace_trip_terminal_fields_require($source['tripTerminalFieldsBlocked']);
        workspace_trip_terminal_fields_require($target['tripTerminalFieldsBlocked']);
        if (!hash_equals(workspace_trip_services_copy_version($source),$sourceVersion)) {
            throw new ApiError('revision_conflict','Исходный расчёт изменился. Скопируйте ячейку BL заново.',409);
        }
        if (!hash_equals(workspace_trip_services_copy_version($target),$version)) {
            throw new ApiError('revision_conflict','Рейс для вставки изменился. Проверьте его и повторите вставку.',409);
        }

        workspace_trip_services_copy_target_guard($records[$number],$target);
        $services=workspace_trip_services_state($source);
        $source['tripServices']=$services;
        $overrides=$source['tripStorageOverrides']??[];
        $commission=$source['tripServiceCommissionOverrides']??[];
        $clientPrices=$source['tripServiceClientPriceOverrides']??[];
        if (!$services && !$overrides) {
            throw new ApiError('terminal_copy_empty','В исходном рейсе нет сохранённых услуг или ручных начислений для переноса.',422);
        }
        $access=workspace_trip_services_access($table);
        workspace_trip_service_validate_variants([], $services);
        foreach (array_keys($services) as $id) {
            $column=WORKSPACE_TRIP_SERVICES[workspace_trip_service_code($id)][0];
            workspace_require('field',$column,'edit',$tableId);
        }
        if ($overrides) workspace_require('field','BF','edit',$tableId);
        if ($commission || $clientPrices) workspace_require('field','BK','edit',$tableId);
        $columns=$data['columns'];
        $terminalCatalog=workspace_trip_storage_catalog($table,$columns,vitrine_catalog_links($table));
        if ($terminalCatalog===null) throw new ApiError('forbidden','Для переноса расчёта нужны права просмотра терминала.',403);
        if (workspace_trip_service_copy_context($source,$terminalCatalog,$clientCatalog)
            !==workspace_trip_service_copy_context($target,$terminalCatalog,$clientCatalog)) {
            throw new ApiError('terminal_copy_context','Для переноса должны совпадать клиент, терминал, тип контейнера и режим ГТД/ВТТ.',422);
        }
        $submittedDates=[];
        foreach (array_keys(WORKSPACE_TRIP_STORAGE_DATES) as $column) {
            $sourceDate=trim(workspace_string($source['values'][$column]??''));
            if ($sourceDate!=='' && trim(workspace_string($target['values'][$column]??''))==='') {
                $submittedDates[$column]=$sourceDate;
            }
        }
        $dates=workspace_trip_services_date_changes($submittedDates,$target['values'],$access);
        $quotedTarget=$target;
        $quotedTarget['values']=array_replace($target['values'],$dates);
        $profile=workspace_trip_services_client_profile($source,$clientCatalog)??[];
        if (($source['values']['BB']??'')!==($quotedTarget['values']['BB']??'')) {
            $rates=workspace_trip_services_rates($quotedTarget,$table,$access)['rates']??[];
            foreach ($services as $id=>$item) {
                if (!isset($item['from']) || !empty($item['modified']['base'])) continue;
                $quote=$rates[workspace_trip_service_code($id)]??[];
                if (($quote['from']??null)!==$item['from'] || ($quote['minor']??null)!==workspace_trip_amount_minor($item['base'])
                    || ($quote['discount']??null)!==($item['discount']??null)) {
                    throw new ApiError('terminal_copy_rates','На дату выпуска нового рейса действуют другие ставки или скидки.',422);
                }
            }
        }
        workspace_trip_services_copy_check($table,$columns,$access,$source,$quotedTarget,$terminalCatalog,$profile);
        $result=workspace_trip_services_persist($table,$records[$number],$target,$access,$services,$dates,
            $overrides,$commission,$clientPrices,$user,$request);
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user['id'],$request,wjson($result)]);
        return $result;
    },true);
}
