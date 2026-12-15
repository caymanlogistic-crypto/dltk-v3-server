<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceVitrineCatalogLinks.php';
require_once __DIR__.'/WorkspaceTripQuickTariff.php';

const WORKSPACE_TRIP_SERVICES = [
    'train'=>['BK','Контейнерный поезд','Обработка'],
    'wagon'=>['BK','Повагонная отправка','Обработка'],
    'manual-BK'=>['BK','Ранее внесённое ТО','Обработка'],
    'inspection-10-50'=>['BJ','Осмотр и вытарка 10–50%','Таможенный досмотр'],
    'inspection-50-80'=>['BJ','Осмотр и вытарка 50–80%','Таможенный досмотр'],
    'inspection-100'=>['BJ','Осмотр и вытарка 100%','Таможенный досмотр'],
    'manual-BJ'=>['BJ','Ранее внесённый досмотр','Таможенный досмотр'],
    'crane'=>['BG','Крановые операции на терминале, крановые КФК','Дополнительные услуги'],
    'representative'=>['CJ','Представитель на досмотре, КФК','Дополнительные услуги','представитель на досмотре'],
    'kfk'=>['CK','КФК','Дополнительные услуги','кфк'],
    'documents'=>['BH','Документальное сопровождение за 1 ДТ','Дополнительные услуги'],
    'telegram'=>['CL','Комплексная обработка тары / оформление телеграммы','Дополнительные услуги','комплексная обработка тары'],
    'move-crane'=>['CM','Крановая операция при перемещении в другой сток','Дополнительные услуги','крановая операция при перемещении'],
    'parties'=>['BI','Несколько товарных партий в одном транспортном средстве','Дополнительные услуги'],
    'slot'=>['CN','Отмена или перенос слота клиентом','Дополнительные услуги','отмена перенос слота'],
    'cargo-forwarding'=>['DN','Экспедирование груза','Дополнительные услуги'],
    'paid-slot'=>['DO','Платный слот','Дополнительные услуги'],
];
const WORKSPACE_TRIP_SERVICE_PRIMARY = ['BG'=>'crane','BH'=>'documents','BI'=>'parties','BJ'=>'manual-BJ','BK'=>'manual-BK'];
const WORKSPACE_TRIP_SERVICE_VARIANTS = [
    'train'=>'BK','wagon'=>'BK',
    'inspection-10-50'=>'BJ','inspection-50-80'=>'BJ','inspection-100'=>'BJ',
];
const WORKSPACE_TRIP_SERVICE_AMOUNT_LIMIT = 99999999999999;
const WORKSPACE_TRIP_SERVICE_INPUTS = ['E','I','AZ','BB'];

function workspace_trip_services_enabled(array $table): bool {
    if (!workspace_trip_storage_enabled($table)) return false;
    $columns=array_column($table['columns'],null,'letter');
    if (array_diff([...WORKSPACE_TRIP_CHARGE_FIELDS,...WORKSPACE_TRIP_SERVICE_CATALOG_COLUMNS,'BL'],array_keys($columns))) return false;
    foreach (WORKSPACE_TRIP_SERVICE_CATALOG_COLUMNS as $column) {
        if (empty($columns[$column]['tripService'])) return false;
    }
    return true;
}

function workspace_trip_service_code(string $id): string {
    return explode(':',$id,2)[0];
}

function workspace_trip_service_active_variants(array $services): array {
    $variants=[];
    foreach ($services as $id=>$entry) {
        $code=workspace_trip_service_code($id);
        $group=WORKSPACE_TRIP_SERVICE_VARIANTS[$code]??null;
        if ($group!==null && !in_array(workspace_trip_service_factor($entry['factor']),[null,'0'],true)) {
            $variants[$group][$code]=true;
        }
    }
    return $variants;
}

function workspace_trip_service_validate_variants(array $before,array $after): void {
    $old=workspace_trip_service_active_variants($before);
    foreach (workspace_trip_service_active_variants($after) as $group=>$variants) {
        if (count($variants)>1 && array_diff_key($variants,$old[$group]??[])) {
            $section=WORKSPACE_TRIP_SERVICES[array_key_first($variants)][2];
            throw new ApiError('conflicting_terminal_services','Выберите один вариант в разделе «'.$section.'».');
        }
    }
}

function workspace_trip_service_operation_columns(array $table): array {
    if (!workspace_trip_services_enabled($table)) return [];
    $existing=array_column($table['columns'],null,'letter');
    $columns=[];
    foreach (array_diff_key(WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS,$existing) as $letter=>$code) {
        [$parent,$label]=WORKSPACE_TRIP_SERVICES[$code];
        $columns[]=['letter'=>$letter,'label'=>$label,'tripService'=>true,
            'tripServiceParent'=>$parent,'tripServiceOperation'=>$code];
    }
    return $columns;
}

function workspace_trip_service_operation_amounts(array $services,array $columns): array {
    $byCode=array_column($columns,'letter','tripServiceOperation');
    $totals=[];
    foreach ($services as $id=>$entry) {
        $column=$byCode[workspace_trip_service_code($id)]??null;
        if ($column===null) continue;
        $base=workspace_trip_amount_minor($entry['base']);
        $amount=$base===null ? null : workspace_trip_service_minor($base,$entry['factor']);
        if ($amount!==null) $totals[$column]=($totals[$column]??0)+$amount;
    }
    return array_map('workspace_trip_amount_label',$totals);
}

function workspace_trip_services_access(array $table,bool $archive=false): array {
    if (!workspace_trip_services_enabled($table) || !workspace_can('field','BL','view',$table['id'])) return [];
    $canEdit=!$archive && workspace_can('table',(string)$table['id'],'edit',$table['id']);
    $access=[];
    foreach ([...WORKSPACE_TRIP_SERVICE_FIELDS,...array_keys(WORKSPACE_TRIP_STORAGE_DATES)] as $column) {
        if (workspace_can('field',$column,'view',$table['id'])) {
            $access[$column]=$canEdit && workspace_can('field',$column,'edit',$table['id']);
        }
    }
    if (array_diff_key(WORKSPACE_TRIP_STORAGE_DATES,$access)) {
        foreach (array_intersect_key($access,WORKSPACE_TRIP_STORAGE_DATES) as $column=>$_) $access[$column]=false;
    }
    return $access;
}

/** Stored rates are snapshots. Changing a tariff edition cannot alter a saved charge. */
function workspace_trip_services_legacy(array $values,array $variants): array {
    $services=[];
    foreach (WORKSPACE_TRIP_SERVICE_PRIMARY as $column=>$fallback) {
        $value=workspace_string($values[$column]??'');
        if (trim($value)==='') continue;
        $code=$variants[$column]??$fallback;
        if ((WORKSPACE_TRIP_SERVICES[$code][0]??null)!==$column) $code=$fallback;
        $services[$code]=['base'=>$value,'factor'=>'1','from'=>null];
    }
    return $services;
}

function workspace_trip_service_minor(int $base,string $factor): ?int {
    if (strlen($factor)>20 || !preg_match('/^([0-9]{1,12})(?:[.,]([0-9]{1,6}))?$/D',$factor,$match)) return null;
    $whole=(int)$match[1];
    $fraction=(int)($match[2]??0);
    if ($whole===0 && $fraction===0) return null;
    $absolute=abs($base);
    if ($absolute>intdiv(WORKSPACE_TRIP_SERVICE_AMOUNT_LIMIT,max(1,$whole))) return null;
    $scale=10**strlen($match[2]??'');
    $sum=$absolute*$whole+intdiv($absolute,$scale)*$fraction
        +intdiv(($absolute%$scale)*$fraction+intdiv($scale,2),$scale);
    return $sum>WORKSPACE_TRIP_SERVICE_AMOUNT_LIMIT ? null : ($base<0 ? -$sum : $sum);
}

function workspace_trip_service_factor(string $factor): ?string {
    if (!preg_match('/^([0-9]{1,12})(?:[.,]([0-9]{1,6}))?$/D',$factor,$parts)) return null;
    $whole=(string)(int)$parts[1];
    $fraction=rtrim($parts[2]??'','0');
    return $whole.($fraction==='' ? '' : ','.$fraction);
}

/** Keep field-level marks next to the saved values that they describe. */
function workspace_trip_service_record(array $current,array $previous,array $baseline): array {
    $modified=[];
    foreach ($baseline as $field=>$original) {
        if (!empty($previous['modified'][$field]) || $current[$field]!==$original) $modified[$field]=true;
    }
    if ($modified) $current['modified']=$modified;
    return $current;
}

function workspace_trip_services_amounts(array $services): array {
    $buckets=[];
    foreach ($services as $id=>$entry) {
        if ($entry['base']==='' || workspace_trip_service_factor($entry['factor'])==='0') continue;
        $column=WORKSPACE_TRIP_SERVICES[workspace_trip_service_code($id)][0];
        $base=workspace_trip_amount_minor($entry['base']);
        $buckets[$column][]=$base===null ? $entry['base'] : workspace_trip_service_minor($base,$entry['factor']);
    }
    $amounts=[];
    foreach ($buckets as $column=>$items) {
        // A preexisting unparsed amount can remain untouched until it is replaced in the dialog.
        if (count($items)===1 && is_string($items[0])) {
            $amounts[$column]=$items[0];
            continue;
        }
        $sum=0;
        foreach ($items as $amount) {
            if (!is_int($amount)) {
                throw new ApiError('invalid_terminal_services','Уточните прежнюю сумму перед добавлением услуги в тот же столбец.');
            }
            $sum+=$amount;
        }
        if (abs($sum)>WORKSPACE_TRIP_SERVICE_AMOUNT_LIMIT) {
            throw new ApiError('invalid_terminal_services','Сумма услуг в столбце превышает допустимый размер.');
        }
        $amounts[$column]=workspace_trip_amount_label($sum);
    }
    return $amounts;
}

function workspace_trip_services_rates(array $row,array $table,array $access): array {
    $link=vitrine_catalog_links($table)['E']??null;
    if (($link['kind']??null)!=='terminals-main' || !workspace_can('catalog',(string)$link['id'],'view',$table['id'])) return [];
    foreach (WORKSPACE_TRIP_SERVICE_INPUTS as $field) {
        if (!workspace_can('field',$field,'view',$table['id'])) return [];
    }
    return workspace_trip_services_tariff_rates($row,$link['id'],$access);
}

function workspace_trip_services_tariff_rates(array $row,int $catalogId,array $access): array {
    $date=workspace_trip_storage_date($row['values']['BB']??null);
    if ($date===null) return ['message'=>'Укажите дату выпуска для подстановки ставок.'];
    $context=workspace_trip_charge_context($row,$catalogId,$date);
    if (isset($context['message'])) return $context;
    ['rows'=>$rows,'size'=>$size,'mode'=>$mode,'terminal'=>$terminal]=$context;
    $discountForRate=null;
    if (array_key_exists('BK',$access) && is_int($terminal)) {
        $discounts=workspace_terminal_tariff_discount_history($catalogId);
        $discountForRate=static fn(array $rate): ?array=>
            workspace_terminal_tariff_discount_quote($rate,$terminal,$size,$discounts,$date);
    }
    $candidates=[];
    foreach (WORKSPACE_TRIP_CHARGE_FIELDS as $column) {
        if (!array_key_exists($column,$access)) continue;
        foreach (workspace_trip_charge_options($rows,$column,$size,$mode,$column==='BK' ? $discountForRate : null)['prices'] as $price) {
            $code=$price['option'] ?: WORKSPACE_TRIP_SERVICE_PRIMARY[$column];
            $candidates[$code][]=$price;
        }
    }
    foreach (WORKSPACE_TRIP_SERVICES as $code=>[$column,$label,$section]) {
        $prefix=WORKSPACE_TRIP_SERVICES[$code][3]??null;
        if ($prefix===null || !array_key_exists($column,$access)) continue;
        $byMode=[];
        foreach ($rows as $rate) {
            $service=vitrine_catalog_key($rate['service']);
            if ($rate['section']!=='Терминалы' ||
                ($code==='kfk' ? $service!==$prefix : !str_starts_with($service,$prefix))) continue;
            $byMode[$rate['mode']][]=$rate;
        }
        foreach ($byMode[$mode]??$byMode['Общий']??[] as $rate) {
            $value=$rate['rates'][$size]??null;
            if (!is_numeric($value) || $value<=0 || empty($rate['from'])) continue;
            $minor=(int)round((float)$value*100);
            $candidates[$code][wjson([$minor,$rate['from']])]=[
                'minor'=>$minor,'amount'=>workspace_trip_amount_label($minor),'from'=>$rate['from'],
            ];
        }
    }
    $rates=[];
    foreach ($candidates as $code=>$matches) {
        if (count($matches)===1) $rates[$code]=reset($matches);
    }
    return ['rates'=>$rates,'message'=>$rates ? '' : 'В тарифах нет ставок на дату выпуска для этих услуг.'];
}

function workspace_trip_services_repriced(array $services,array $rates): array {
    foreach ($services as $id=>&$entry) {
        $code=workspace_trip_service_code($id);
        if (str_starts_with($code,'manual-') || !empty($entry['modified']['base'])
            || (empty($entry['from']) && $entry['base']!=='')
            || workspace_trip_service_factor($entry['factor'])==='0') continue;
        $entry['base']=$rates[$code]['amount']??'';
        $entry['from']=$rates[$code]['from']??null;
        unset($entry['discount']);
        if (isset($rates[$code]['discount'])) $entry['discount']=$rates[$code]['discount'];
    }
    unset($entry);
    return $services;
}

function workspace_trip_services_change_mode(
    array $table,array $record,array &$values,array $user,string $before,string $action,string $request,string $operation
): void {
    $current=workspace_trip_tariff_mode(workspace_string($values['AZ']??''));
    $services=$values['tripServices']??[];
    if (!$services || $current==='' || $current===workspace_trip_tariff_mode($before)
        || !workspace_trip_services_enabled($table)) return;

    $link=vitrine_catalog_links($table)['E']??null;
    if (($link['kind']??null)!=='terminals-main') return;
    $entry=wquery("SELECT e.id,e.catalog_id FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id
        WHERE rr.record_id=? AND rr.field_key='E'",[$record['id']])->fetch();
    $references=$entry ? ['E'=>['id'=>(int)$entry['id'],'catalogId'=>(int)$entry['catalog_id']]] : [];
    $quote=workspace_trip_services_tariff_rates(['values'=>$values,'references'=>$references],$link['id'],
        array_fill_keys(WORKSPACE_TRIP_SERVICE_FIELDS,true));
    if (!isset($quote['rates'])) return;
    $updated=workspace_trip_services_repriced($services,$quote['rates']);
    if ($updated===$services) return;

    $beforeAmounts=workspace_trip_services_amounts($services);
    $afterAmounts=workspace_trip_services_amounts($updated);
    foreach (WORKSPACE_TRIP_SERVICE_FIELDS as $column) {
        $previous=$beforeAmounts[$column]??'';
        $amount=$afterAmounts[$column]??'';
        if ($amount!==$previous) {
            vitrine_update_catalog_value($table,$record,$values,$column,$amount,$previous,$user,$action,$request,$operation,false,null,false);
        }
    }
    $values['tripServices']=$updated;
    workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>(int)$record['row_num'],
        'column'=>'BL','label'=>'Ставки услуг при смене ГТД/ВТТ','category'=>'terminal-services','before'=>$services,'after'=>$updated,
        'requestId'=>$request,'operationId'=>$operation]);
}

function workspace_trip_services_state(array $row): array {
    return $row['tripServices']??workspace_trip_services_legacy($row['values'],$row['tripChargeOptions']??[]);
}

function workspace_trip_services_version(array $row,array $services): string {
    $fields=array_fill_keys(['B',...WORKSPACE_TRIP_SERVICE_INPUTS,...WORKSPACE_TRIP_SERVICE_FIELDS],true)
        +WORKSPACE_TRIP_STORAGE_DATES;
    return hash('sha256',wjson([$row['baseHash'],$services,$row['tripStorageOverrides']??[],
        $row['tripServiceCommissionOverrides']??[],$row['tripServiceClientPriceOverrides']??[],
        array_intersect_key($row['values'],$fields),array_intersect_key($row['edits'],$fields)]));
}

function workspace_trip_services_row(int $number,bool $archive): array {
    $data=vitrine_data([$number],$archive,includeStoredStorageAmount:true);
    $row=$data['rows'][0]??null;
    if ($row===null || $row['rowIndex']!==$number) throw new ApiError('not_found','Рейс не найден.',404);
    $access=workspace_trip_services_access($data['table'],$archive);
    if (!$access) throw new ApiError('forbidden','Терминальные услуги недоступны.',403);
    workspace_trip_terminal_fields_require($row['tripTerminalFieldsBlocked']);
    return [$data['table'],$row,$access,$data['columns']];
}

function workspace_trip_services_date_changes(mixed $input,array $values,array $access): array {
    if (!is_array($input)) throw new ApiError('invalid_storage_dates','Проверьте даты хранения.');
    if ($input && array_diff_key(WORKSPACE_TRIP_STORAGE_DATES,$access)) {
        throw new ApiError('forbidden','Для изменения нужна возможность просмотра всех трёх дат хранения.',403);
    }
    $changes=[];
    foreach ($input as $field=>$value) {
        if (!isset(WORKSPACE_TRIP_STORAGE_DATES[$field]) || !is_string($value)) {
            throw new ApiError('invalid_storage_dates','Проверьте даты хранения.');
        }
        if (empty($access[$field])) throw new ApiError('forbidden','Дата доступна только для просмотра.',403);
        $date=vitrine_compact_input($value,'date');
        if ($date===null) throw new ApiError('invalid_storage_dates','Введите действительную дату в формате ДДММГГ.');
        if ($date!==workspace_string($values[$field]??'')) $changes[$field]=$date;
    }
    if (!WORKSPACE_ENFORCE_DATE_RESTRICTIONS) return $changes;
    $proposed=array_replace($values,$changes);
    foreach ([
        ['BA','BB','Дата закрытия должна быть не позже даты выпуска.'],
        ['BB','BD','Дата убытия должна быть не раньше даты выпуска.'],
        ['BA','BD','Дата убытия должна быть не раньше даты закрытия.'],
    ] as [$first,$second,$message]) {
        if (!isset($changes[$first]) && !isset($changes[$second])) continue;
        $start=workspace_trip_storage_date($proposed[$first]??null);
        $end=workspace_trip_storage_date($proposed[$second]??null);
        if ($start!==null && $end!==null && $start>$end) throw new ApiError('invalid_storage_dates',$message);
    }
    return $changes;
}

function workspace_trip_services_days(array $row,array $table,array $access,array $columns): array {
    $visible=array_column($columns,null,'letter');
    $days=[];
    $canSeeBefore=isset($visible['BC']) && isset($access['BA'],$access['BB']);
    $canSeeAfter=isset($visible['BE']) && isset($access['BA'],$access['BB'],$access['BD']);
    if ($canSeeBefore) $days['BC']='';
    if ($canSeeAfter) $days['BE']='';
    if (!$days) return [];
    $values=$row['values'];
    if (!isset($visible['AZ'])) unset($values['AZ']);
    [$closed,$released,$directArrival]=workspace_trip_storage_window_dates($values);
    if ($directArrival && workspace_trip_amount_minor($row['tripStoredStorageAmount']??null)!==null) return $days;
    if ($closed===null || $released===null || $closed>$released) return $days;
    $departed=$canSeeAfter ? workspace_trip_storage_date($row['values']['BD']??null) : null;
    if ($departed!==null && $departed<$released) $departed=null;
    $includeReleaseOnSameDay=$directArrival;
    if (!$directArrival && $closed===$released && $departed!==null && isset($visible['E'])) {
        $catalogId=workspace_trip_storage_catalog($table,$columns,vitrine_catalog_links($table));
        if ($catalogId!==null) {
            $catalog=workspace_trip_storage_tariff_source($catalogId)['catalog'];
            $terminal=workspace_trip_storage_tariff_terminal($values,$row['references']??[],$catalogId,$catalog);
            $includeReleaseOnSameDay=$terminal!==null && workspace_trip_storage_includes_release_day($catalog,$terminal);
        }
    }
    $periods=workspace_terminal_storage_periods($closed,$released,$departed,$includeReleaseOnSameDay);
    foreach (['BC'=>'before_clearance','BE'=>'after_clearance'] as $field=>$stage) {
        if (!isset($days[$field]) || ($field==='BE' && $departed===null)) continue;
        $days[$field]=isset($periods[$stage]) ? (string)($periods[$stage][0]->diff($periods[$stage][1])->days+1) : '0';
    }
    return $days;
}

function workspace_trip_storage_client_catalog(int $tableId): ?int {
    $id=vitrine_catalog_links(['id'=>$tableId,'slug'=>'vyvoz'])['B']['id']??null;
    return $id!==null && workspace_can('field','B','view',$tableId) && workspace_can('catalog',(string)$id,'view',$tableId) ? $id : null;
}

function workspace_trip_storage_client_free_days(array $profile,string $column=WORKSPACE_CLIENT_TERMINAL_FREE_DAYS): ?int {
    $value=filter_var($profile[$column]??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    return $value===false ? null : $value;
}

function workspace_trip_services_client_id(array $row,int $clientCatalog): int {
    $reference=$row['references']['B']??[];
    return ($reference['catalogId']??null)===$clientCatalog ? (int)$reference['id']
        : (int)(vitrine_find_catalog_entry($clientCatalog,workspace_string($row['values']['B']??''),true)['id']??0);
}

function workspace_trip_services_client_profile(array $row,int $clientCatalog): ?array {
    $client=workspace_trip_services_client_id($row,$clientCatalog);
    return $client ? workspace_client_catalog_metadata('client_requisites_'.$client) : null;
}

function workspace_trip_services_client_settings_fields(): array {
    return [
        WORKSPACE_CLIENT_TERMINAL_FREE_DAYS=>'',
        WORKSPACE_CLIENT_SVH_FREE_DAYS=>'',
        WORKSPACE_CLIENT_TERMINAL_COMMISSION=>'',
    ];
}

function workspace_trip_services_client(array $table,array $row,bool $archive): array {
    $name=trim(workspace_string($row['values']['B']??''));
    if ($name==='' || !workspace_can('field','B','view',$table['id'])) return [];
    $client=['name'=>$name];
    $catalogId=workspace_trip_storage_client_catalog($table['id']);
    if ($catalogId===null || !($id=workspace_trip_services_client_id($row,$catalogId))) return $client;
    $client['id']=$id;
    if ($archive || !workspace_can('table',(string)$table['id'],'edit',$table['id'])
        || !workspace_can('catalog',(string)$catalogId,'edit',$table['id'])
        || (int)(workspace_client_grid_catalog()['id']??0)!==$catalogId) return $client;
    $entry=wquery('SELECT name,revision FROM catalog_entries WHERE id=? AND catalog_id=? AND active=TRUE',[$id,$catalogId])->fetch();
    if (!$entry || workspace_row_deleted('catalog_deleted_client_',$id)) return $client;
    $fields=workspace_trip_services_client_settings_fields();
    $profile=workspace_client_catalog_metadata('client_requisites_'.$id);
    $client['name']=$entry['name'];
    $client['settings']=['revision'=>(int)$entry['revision'],'values'=>array_intersect_key($profile,$fields)+$fields];
    return $client;
}

function workspace_trip_services_save_client_settings(array $body): array {
    $number=$body['row']??null;
    $clientId=$body['clientId']??null;
    $revision=$body['revision']??null;
    $values=$body['values']??null;
    $request=$body['requestId']??null;
    if (!is_int($number) || $number<1 || !is_int($clientId) || $clientId<1 || !is_int($revision) || $revision<0
        || !is_array($values) || !$values || array_diff_key($values,workspace_trip_services_client_settings_fields())
        || !is_string($request) || !preg_match('/^[a-z0-9-]{8,48}$/Di',$request)) {
        throw new ApiError('invalid_client_requisites','Проверьте настройки клиента.');
    }
    if (($_GET['archive']??null)==='1') throw new ApiError('forbidden','Настройки клиента доступны только для просмотра.',403);
    $actor=workspace_current_user()['id'];
    $request='trip-client:'.$request;
    return workspace_transaction(static function () use ($number,$clientId,$revision,$values,$request,$actor): array {
        [$table,$row,$access,$columns]=workspace_trip_services_row($number,false);
        $client=workspace_trip_services_client($table,$row,false);
        if (!isset($client['settings'])) throw new ApiError('forbidden','Настройки клиента доступны только для просмотра.',403);
        if ($client['id']!==$clientId) throw new ApiError('revision_conflict','Клиент рейса изменился. Откройте расчёт заново.',409);
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$request])->fetchColumn();
        if ($cached!==false) return (array)json_decode($cached,false,512,JSON_THROW_ON_ERROR);
        $catalogId=workspace_trip_storage_client_catalog($table['id']);
        workspace_catalog_write([
            'id'=>$clientId,'catalogId'=>$catalogId,'name'=>$client['name'],'revision'=>$revision,'active'=>true,
            'clientRequisites'=>$values,
        ]);
        $client=workspace_trip_services_client($table,$row,false);
        $rate=array_key_exists('BK',$access) ? workspace_trip_service_commission_rate($client['settings']['values']) : null;
        $result=['client'=>$client,'storage'=>(object)workspace_trip_services_storage_quote($row,$table,$columns),'commissionRate'=>$rate];
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$request,wjson($result)]);
        return $result;
    },true);
}

function workspace_trip_service_commission_rate(array $profile): int {
    return workspace_trip_amount_minor($profile[WORKSPACE_CLIENT_TERMINAL_COMMISSION]??'')??0;
}

function workspace_trip_service_commission(int $rate,string $factor,?int $override): ?int {
    if (workspace_trip_service_factor($factor)==='0') return 0;
    return $override??workspace_trip_service_minor($rate,$factor);
}

function workspace_trip_services_client_amount(
    array $values,?array $storage,array $overrides,array $services=[],int $commissionRate=0,array $commissionOverrides=[],
    array $clientPriceOverrides=[]
): string {
    $amounts=workspace_trip_services_client_items(
        $values,$storage,$overrides,$services,$commissionRate,$commissionOverrides,$clientPriceOverrides);
    return $amounts===null ? '—' : workspace_trip_amount_label(array_sum($amounts));
}

function workspace_trip_services_agreed_processing_amount(array $services,array $clientPriceOverrides): ?int {
    $amount=null;
    foreach ($clientPriceOverrides as $id=>$override) {
        if (!is_string($id) || (WORKSPACE_TRIP_SERVICE_VARIANTS[workspace_trip_service_code($id)]??null)!=='BK'
            || !isset($services[$id]) || !is_int($override) || $override<0) continue;
        $factor=workspace_trip_service_factor($services[$id]['factor']);
        if ($factor===null || $factor==='0') continue;
        $amount=($amount??0)+$override;
    }
    return $amount;
}

function workspace_trip_services_client_items(
    array $values,?array $storage,array $overrides,array $services,int $commissionRate,array $commissionOverrides,
    array $clientPriceOverrides=[]
): ?array {
    if ($storage===null) return null;
    [$storageAmount]=workspace_trip_storage_adjusted_total($storage,$overrides,'client');
    $amounts=['BF'=>$storageAmount];
    foreach (WORKSPACE_TRIP_SERVICE_FIELDS as $column) {
        $value=trim($values[$column]??'');
        if ($value==='') continue;
        $amount=workspace_trip_amount_minor($value);
        if ($amount===null) return null;
        $amounts[$column]=$amount;
    }
    foreach ($services as $id=>$entry) {
        if ((WORKSPACE_TRIP_SERVICE_VARIANTS[workspace_trip_service_code($id)]??null)!=='BK') continue;
        if (isset($clientPriceOverrides[$id]) && workspace_trip_service_factor($entry['factor'])!=='0') {
            $rate=workspace_trip_amount_minor($entry['base']);
            $terminalAmount=$rate===null ? null : workspace_trip_service_minor($rate,$entry['factor']);
            if ($terminalAmount===null) return null;
            $amounts['BK']=($amounts['BK']??0)+$clientPriceOverrides[$id]-$terminalAmount;
            continue;
        }
        if (isset($entry['discount']['baseMinor']) && workspace_trip_service_factor($entry['factor'])!=='0') {
            $base=workspace_trip_amount_minor($entry['base']);
            $withoutDiscount=workspace_trip_service_minor($entry['discount']['baseMinor'],$entry['factor']);
            $withDiscount=$base===null ? null : workspace_trip_service_minor($base,$entry['factor']);
            if ($withoutDiscount===null || $withDiscount===null) return null;
            $amounts['BK']=($amounts['BK']??0)+$withoutDiscount-$withDiscount;
        }
        $amount=workspace_trip_service_commission($commissionRate,$entry['factor'],$commissionOverrides[$id]??null);
        if ($amount===null) return null;
        $amounts['BK']=($amounts['BK']??0)+$amount;
    }
    return $amounts;
}

function workspace_trip_services_storage_quote(array $row,array $table,array $columns,bool $archive=false): array {
    $links=vitrine_catalog_links($table);
    $catalog=workspace_trip_storage_catalog($table,$columns,$links);
    $visible=array_column($columns,null,'letter');
    if ($catalog===null || array_diff([...WORKSPACE_TRIP_STORAGE_INPUTS,...WORKSPACE_TRIP_STORAGE_FIELDS],array_keys($visible))) return [];
    $clientCatalog=workspace_trip_storage_client_catalog($table['id']);
    $clientVisible=$clientCatalog!==null;
    $edit=!$archive && workspace_can('table',(string)$table['id'],'edit',$table['id'])
        && workspace_can('field','BF','edit',$table['id']);
    $visibleOverrides=$row['tripStorageOverrides']??[];
    if (!$clientVisible) unset($visibleOverrides['client:BC'],$visibleOverrides['client:BE']);
    $clientFreeDays=$clientSvhFreeDays=null;
    $clientMessage='';
    if ($clientVisible) {
        $profile=workspace_trip_services_client_profile($row,$clientCatalog);
        if ($profile!==null) {
            $clientFreeDays=workspace_trip_storage_client_free_days($profile);
            $clientSvhFreeDays=workspace_trip_storage_client_free_days($profile,WORKSPACE_CLIENT_SVH_FREE_DAYS);
            if ($clientFreeDays===null) $clientMessage='Укажите бесплатные дни на терминале в справочнике клиентов.';
        } else {
            $clientMessage='Выберите клиента из справочника.';
        }
    }
    $storage=workspace_trip_storage_result($row['values'],$row['references'],$catalog,true,true,$clientFreeDays,
        clientSvhFreeDays:$clientSvhFreeDays,storedStorageAmount:$row['tripStoredStorageAmount']??'');
    $showTotals=!array_diff(WORKSPACE_TRIP_SERVICE_FIELDS,array_keys($visible));
    return [
        'terminal'=>$storage['breakdown']??null,
        'storedTerminalAmount'=>$storage['storedTerminalAmount']??null,
        'storedTerminalTotal'=>$showTotals && isset($storage['storedTerminalAmount'])
            ? workspace_trip_amount_minor($row['values']['BL']??null) : null,
        'clientVisible'=>$clientVisible,
        'client'=>$storage['clientBreakdown']??null,
        'editable'=>['terminal'=>$edit,'client'=>$edit && $clientVisible],
        'overrides'=>(object)$visibleOverrides,
        'showTotals'=>$showTotals,
        'message'=>isset($storage['breakdown']) ? '' : $storage['label'],
        'clientMessage'=>$storage['clientMessage']??$clientMessage,
    ];
}

function workspace_trip_storage_override_changes(mixed $input,array $before,array $quote): array {
    $message='Укажите целое количество дней и положительную ставку за день хранения.';
    if (!is_array($input) || count($input)>4) throw new ApiError('invalid_storage_charge',$message);
    $after=$before;
    foreach ($input as $key=>$entries) {
        $parts=explode(':',(string)$key);
        if (count($parts)!==2 || !isset(WORKSPACE_TRIP_STORAGE_PERIODS[$parts[1]])) {
            throw new ApiError('invalid_storage_charge',$message);
        }
        $scope=$parts[0];
        if (empty($quote['editable'][$scope])) throw new ApiError('forbidden','Хранение доступно только для просмотра.',403);
        if ($entries===null) {
            unset($after[$key]);
            continue;
        }
        if (!isset($quote[$scope])) throw new ApiError('invalid_storage_charge','Сначала заполните данные для расчёта хранения.');
        if (!is_array($entries) || !$entries || !array_is_list($entries) || count($entries)>100) {
            throw new ApiError('invalid_storage_charge',$message);
        }
        $lines=[];
        $total=0;
        $verifiedRates=[];
        $automatic=[];
        foreach ($before[$key]??[] as $entry) {
            if (!empty($entry['from'])) $verifiedRates[$entry['from']][$entry['rate']]=true;
        }
        foreach ($quote[$scope]['segments'] as $segment) {
            if ($segment['stage']===WORKSPACE_TRIP_STORAGE_PERIODS[$parts[1]] && $segment['rate']>0) {
                $edition=$segment['edition'];
                $rate=(int)$segment['rate'];
                $verifiedRates[$edition][$rate]=true;
                $group=$edition.' '.$rate;
                $automatic[$group]=['days'=>($automatic[$group]['days']??0)+$segment['days'],'rate'=>$rate];
            }
        }
        $automatic=array_values($automatic);
        foreach ($entries as $index=>$entry) {
            if (!is_array($entry)) throw new ApiError('invalid_storage_charge',$message);
            $days=$entry['days']??null;
            $base=$entry['base']??null;
            $rate=is_string($base) && trim($base)!=='' ? workspace_trip_amount_minor($base) : null;
            if (!is_int($days) || $days<0 || $days>WORKSPACE_TRIP_STORAGE_MAX_DAYS || !is_string($base)
                || ($rate===null && trim($base)!=='') || ($rate??0)<0
                || ($days>0 && ($rate??0)<=0)
                || ($rate??0)>intdiv(WORKSPACE_TRIP_STORAGE_OVERRIDE_LIMIT-$total,max(1,$days))) {
                throw new ApiError('invalid_storage_charge',$message);
            }
            $from=$entry['from']??null;
            $from=is_string($from) && isset($verifiedRates[$from][$rate]) ? $from : null;
            $prior=$before[$key][$index]??[];
            $baseline=$prior ?: ($automatic[$index]??['days'=>0,'rate'=>null]);
            $lines[]=workspace_trip_service_record(['days'=>$days,'rate'=>$rate,'from'=>$from],$prior,
                ['days'=>$baseline['days'],'rate'=>$baseline['rate']]);
            $total+=$days*($rate??0);
        }
        if (!isset($before[$key]) && !array_column($lines,'modified')) continue;
        $after[$key]=$lines;
    }
    ksort($after);
    return $after;
}

function workspace_trip_services_preview(array $body): array {
    $number=$body['row']??null;
    if (!is_int($number) || $number<1) throw new ApiError('not_found','Рейс не найден.',404);
    [$table,$row,$access,$columns]=workspace_trip_services_row($number,false);
    $changes=workspace_trip_services_date_changes($body['dates']??[], $row['values'],$access);
    $row['values']=array_replace($row['values'],$changes);
    $days=workspace_trip_services_days($row,$table,$access,$columns);
    return ['days'=>(object)$days,'storage'=>(object)workspace_trip_services_storage_quote($row,$table,$columns),
        'rates'=>(object)(workspace_trip_services_rates($row,$table,$access)['rates']??[])];
}

function workspace_trip_services_date_fields(array $row,array $access): array {
    $dates=[];
    foreach (array_intersect_key($access,WORKSPACE_TRIP_STORAGE_DATES) as $field=>$editable) {
        $revision=$row['tripServiceDateEdits'][$field]??null;
        $dates[$field]=['value'=>workspace_string($row['values'][$field]??''),'editable'=>$editable,
            'modified'=>$revision!==null && $revision===($row['edits'][$field]['revision']??null)];
    }
    return $dates;
}

function workspace_trip_services_read(int $number,bool $archive): array {
    [$table,$row,$access,$columns]=workspace_trip_services_row($number,$archive);
    $services=workspace_trip_services_state($row);
    $quotes=workspace_trip_services_rates($row,$table,$access);
    $items=[];
    foreach (WORKSPACE_TRIP_SERVICES as $code=>[$column,$label,$section]) {
        if (!array_key_exists($column,$access)) continue;
        $saved=array_filter($services,static fn(string $id): bool=>workspace_trip_service_code($id)===$code,ARRAY_FILTER_USE_KEY);
        if (!$saved && str_starts_with($code,'manual-')) continue;
        $items[]=['code'=>$code,'label'=>$label,'section'=>$section,'editable'=>$access[$column],
            'choiceGroup'=>WORKSPACE_TRIP_SERVICE_VARIANTS[$code]??null,
            'manualAmount'=>in_array($column,WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS,true),
            'rate'=>$quotes['rates'][$code]??null,'saved'=>(object)$saved];
    }
    $trip=[];
    foreach (['container'=>'H','terminal'=>'E'] as $key=>$field) {
        if (workspace_can('field',$field,'view',$table['id'])) {
            $trip[$key]=trim(workspace_string($row['values'][$field]??''));
        }
    }
    $dates=workspace_trip_services_date_fields($row,$access);
    $storage=workspace_trip_services_storage_quote($row,$table,$columns,$archive);
    $clientCatalog=array_key_exists('BK',$access) ? workspace_trip_storage_client_catalog($table['id']) : null;
    $profile=$clientCatalog===null ? null : workspace_trip_services_client_profile($row,$clientCatalog);
    $commission=$profile===null ? null : ['rate'=>workspace_trip_service_commission_rate($profile),
        'overrides'=>(object)($row['tripServiceCommissionOverrides']??[]),
        'clientPrices'=>(object)($row['tripServiceClientPriceOverrides']??[])];
    return ['items'=>$items,'trip'=>(object)$trip,'dates'=>(object)$dates,'commission'=>$commission,
        'canViewTariff'=>($trip['terminal']??'')!=='' && workspace_trip_quick_tariff_catalog($table,$archive)!==null,
        'client'=>(object)workspace_trip_services_client($table,$row,$archive),
        'days'=>(object)workspace_trip_services_days($row,$table,$access,$columns),
        'storage'=>(object)$storage,'version'=>workspace_trip_services_version($row,$services),
        'editable'=>in_array(true,$access,true) || in_array(true,$storage['editable']??[],true)];
}

function workspace_trip_service_commission_changes(
    array $edits,array $before,array $services,?array $profile,bool $editable
): array {
    if ($edits && (!$editable || $profile===null)) {
        throw new ApiError('forbidden','Комиссия ТО доступна только для просмотра.',403);
    }
    $after=$before;
    foreach ($edits as $id=>$input) {
        if (!is_string($id) || (WORKSPACE_TRIP_SERVICE_VARIANTS[workspace_trip_service_code($id)]??null)!=='BK'
            || !isset($services[$id]) || !is_string($input)) {
            throw new ApiError('invalid_terminal_commission','Проверьте данные комиссии ТО.');
        }
        if (trim($input)==='') {
            unset($after[$id]);
            continue;
        }
        $amount=workspace_trip_amount_minor($input);
        if ($amount===null || $amount<0) {
            throw new ApiError('invalid_terminal_commission','Введите неотрицательную наценку ТО в рублях.');
        }
        $automatic=workspace_trip_service_commission(workspace_trip_service_commission_rate($profile),$services[$id]['factor'],null);
        if ($amount===$automatic) unset($after[$id]);
        else $after[$id]=$amount;
    }
    foreach ($after as $id=>$_) {
        if (!isset($services[$id]) || workspace_trip_service_factor($services[$id]['factor'])==='0') unset($after[$id]);
    }
    ksort($after);
    return $after;
}

function workspace_trip_service_client_price_changes(
    array $edits,array $before,array $services,bool $editable
): array {
    if ($edits && !$editable) {
        throw new ApiError('forbidden','Сумма обработки для клиента доступна только для просмотра.',403);
    }
    $after=$before;
    foreach ($edits as $id=>$input) {
        if (!is_string($id) || (WORKSPACE_TRIP_SERVICE_VARIANTS[workspace_trip_service_code($id)]??null)!=='BK'
            || !isset($services[$id]) || !is_string($input)) {
            throw new ApiError('invalid_terminal_client_price','Проверьте сумму обработки для клиента.');
        }
        if (trim($input)==='') {
            unset($after[$id]);
            continue;
        }
        $amount=workspace_trip_amount_minor($input);
        $rate=workspace_trip_amount_minor($services[$id]['base']);
        if ($amount===null || $amount<0 || $rate===null || workspace_trip_service_minor($rate,$services[$id]['factor'])===null) {
            throw new ApiError('invalid_terminal_client_price','Укажите ставку терминала и неотрицательную сумму обработки для клиента.');
        }
        $after[$id]=$amount;
    }
    foreach ($after as $id=>$_) {
        if (!isset($services[$id]) || workspace_trip_service_factor($services[$id]['factor'])==='0') unset($after[$id]);
        elseif (workspace_trip_amount_minor($services[$id]['base'])===null) {
            throw new ApiError('invalid_terminal_client_price','Укажите ставку терминала или очистите сумму обработки для клиента.');
        }
    }
    ksort($after);
    return $after;
}

function workspace_trip_services_persist(
    array $table,array $record,array $row,array $access,array $services,array $dates,array $storage,
    array $commission,array $clientPrices,array $user,string $request
): array {
    $number=$row['rowIndex'];
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $operation=bin2hex(random_bytes(12));
    $before=workspace_trip_services_state($row);
    ksort($before);
    $beforeStorage=$row['tripStorageOverrides']??[];
    $beforeCommission=$row['tripServiceCommissionOverrides']??[];
    $beforeClientPrices=$row['tripServiceClientPriceOverrides']??[];
    $amounts=workspace_trip_services_amounts($services);
    $result=['cells'=>[]];
    $writes=$dates;
    if ($commission!==$beforeCommission) {
        if ($commission) $values['tripServiceCommissionOverrides']=$commission;
        else unset($values['tripServiceCommissionOverrides']);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>$number,
            'column'=>'BK','label'=>'Комиссия ТО','category'=>'terminal-service-commission',
            'before'=>$beforeCommission,'after'=>$commission,'requestId'=>$request,'operationId'=>$operation]);
    }
    if ($clientPrices!==$beforeClientPrices) {
        if ($clientPrices) $values['tripServiceClientPriceOverrides']=$clientPrices;
        else unset($values['tripServiceClientPriceOverrides']);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>$number,
            'column'=>'BK','label'=>'Сумма обработки для клиента','category'=>'terminal-service-client-price',
            'before'=>array_map('workspace_trip_amount_label',$beforeClientPrices),
            'after'=>array_map('workspace_trip_amount_label',$clientPrices),'requestId'=>$request,'operationId'=>$operation]);
    }
    if ($storage!==$beforeStorage) {
        if ($storage) $values['tripStorageOverrides']=$storage;
        else unset($values['tripStorageOverrides']);
        foreach (['terminal','client'] as $scope) {
            $keys=array_fill_keys([$scope.':BC',$scope.':BE'],true);
            $prior=array_intersect_key($beforeStorage,$keys);
            $updated=array_intersect_key($storage,$keys);
            if ($prior===$updated) continue;
            workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>$number,
                'column'=>'BF','label'=>$scope==='terminal' ? 'Хранение — терминалу' : 'Хранение — клиенту',
                'category'=>'terminal-storage-'.$scope,'before'=>$prior,'after'=>$updated,
                'requestId'=>$request,'operationId'=>$operation]);
        }
    }
    if ($services!==$before) {
        $values['tripServices']=$services;
        foreach (WORKSPACE_TRIP_SERVICE_FIELDS as $column) {
            if (!empty($access[$column])) $writes[$column]=$amounts[$column]??'';
        }
        workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>$number,
            'column'=>'BL','label'=>'Услуги терминала','category'=>'terminal-services',
            'before'=>$before,'after'=>$services,'requestId'=>$request,'operationId'=>$operation]);
    }
    foreach ($writes as $column=>$value) {
        $patch=vitrine_update_catalog_value($table,$record,$values,$column,$value,
            $row['values'][$column]??'',$user,'edit',$request,$operation,false,null,false);
        if ($patch===null) continue;
        if (isset($dates[$column])) $values['tripServiceDateEdits'][$column]=$patch['revision'];
        $result['cells'][]=$patch;
    }
    wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$record['id']]);
    workspace_event('trip.services.changed',['tableSlug'=>$table['slug'],'row'=>$number]);
    return $result;
}

function workspace_trip_services_save(array $body): array {
    $number=$body['row']??null;
    $request=$body['requestId']??null;
    $version=$body['version']??null;
    $submitted=$body['items']??null;
    $submittedDates=$body['dates']??[];
    $storageEdits=$body['storageEdits']??[];
    $commissionEdits=$body['commissionEdits']??[];
    $clientPriceEdits=$body['clientPriceEdits']??[];
    if (!is_int($number) || $number<1 || !is_string($request) || !preg_match('/^[a-z0-9-]{8,48}$/Di',$request)
        || !is_string($version) || !preg_match('/^[0-9a-f]{64}$/D',$version)
        || !is_array($submitted) || count($submitted)>100
        || !is_array($commissionEdits) || count($commissionEdits)>100
        || !is_array($clientPriceEdits) || count($clientPriceEdits)>100 || array_intersect_key($commissionEdits,$clientPriceEdits)) {
        throw new ApiError('invalid_terminal_services','Проверьте данные терминальных услуг.');
    }
    $user=workspace_current_user();
    $tableId=workspace_table()['id'];
    return workspace_transaction(static function() use (
        $number,$request,$version,$submitted,$submittedDates,$storageEdits,$commissionEdits,$clientPriceEdits,$user,$tableId
    ): array {
        $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=FALSE FOR UPDATE',[$tableId,$number])->fetch();
        if (!$record) throw new ApiError('not_found','Рейс не найден.',404);
        [$table,$row,$access,$columns]=workspace_trip_services_row($number,false);
        if (!in_array(true,$access,true) && !$storageEdits) throw new ApiError('forbidden','Терминальные услуги доступны только для просмотра.',403);
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$user['id'],$request])->fetchColumn();
        if ($cached) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $before=workspace_trip_services_state($row);
        if (!hash_equals(workspace_trip_services_version($row,$before),$version)) {
            throw new ApiError('revision_conflict','Рейс изменился. Откройте окно заново, чтобы сохранить услуги по актуальным данным.',409);
        }

        $services=$before;
        foreach (array_keys($services) as $id) {
            $column=WORKSPACE_TRIP_SERVICES[workspace_trip_service_code($id)][0];
            if ($access[$column]??false) unset($services[$id]);
        }
        $dates=workspace_trip_services_date_changes($submittedDates,$row['values'],$access);
        $quotedRow=$row;
        $quotedRow['values']=array_replace($row['values'],$dates);
        $beforeStorage=$row['tripStorageOverrides']??[];
        $storage=$storageEdits===[] ? $beforeStorage : workspace_trip_storage_override_changes($storageEdits,$beforeStorage,
            workspace_trip_services_storage_quote($quotedRow,$table,$columns));
        $rates=workspace_trip_services_rates($quotedRow,$table,$access)['rates']??[];
        foreach ($submitted as $id=>$item) {
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9-]+(?::[1-9][0-9]{0,2})?$/D',$id) || !is_array($item)) {
                throw new ApiError('invalid_terminal_service','Проверьте список терминальных услуг.');
            }
            $code=workspace_trip_service_code($id);
            $definition=WORKSPACE_TRIP_SERVICES[$code]??null;
            $base=$item['base']??null;
            $factor=$item['factor']??null;
            $manualRate=$item['manualRate']??false;
            $quotedRate=$item['quotedRate']??null;
            if ($definition===null || empty($access[$definition[0]]) || !is_string($base) || !is_string($factor) || !is_bool($manualRate)
                || ($quotedRate!==null && (!is_array($quotedRate) || $manualRate))
                || (str_starts_with($code,'manual-') && !isset($before[$id]))) {
                throw new ApiError('invalid_terminal_service','Проверьте список терминальных услуг.');
            }
            $prior=$before[$id]??[];
            $base=trim($base);
            $priorBase=isset($prior['base']) ? trim($prior['base']) : null;
            $factor=workspace_trip_service_factor($factor);
            if (in_array($definition[0],WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS,true)) {
                if ($id!==$code || $quotedRate!==null || $factor!==($base==='' ? '0' : '1')) {
                    throw new ApiError('invalid_terminal_service','Укажите сумму услуги «'.$definition[1].'».');
                }
                if ($base==='') continue;
            }
            $baseMinor=workspace_trip_amount_minor($base);
            if ($baseMinor===null && $base!=='' &&
                !($base===$priorBase && in_array($factor,['0','1'],true))) {
                throw new ApiError('invalid_terminal_service','Укажите ставку для услуги «'.$definition[1].'».');
            }
            if ($factor===null || ($baseMinor!==null && $factor!=='0' && workspace_trip_service_minor($baseMinor,$factor)===null)) {
                throw new ApiError('invalid_terminal_service','Проверьте коэффициент и сумму услуги «'.$definition[1].'».');
            }
            $normalized=$baseMinor===null ? $base : workspace_trip_amount_label($baseMinor);
            $baselineBase=$priorBase??($rates[$code]['amount']??'');
            $baselineMinor=workspace_trip_amount_minor($baselineBase);
            if ($baselineMinor!==null) $baselineBase=workspace_trip_amount_label($baselineMinor);
            $baselineFactor=workspace_trip_service_factor($prior['factor']??'0');
            if (!$prior && $factor==='0' && $normalized===$baselineBase) continue;
            $rate=$rates[$code]??[];
            $canReprice=$definition[0]==='BK' && isset($dates['BB'],$prior['from']) && empty($prior['modified']['base']);
            $canFillSaved=$definition[0]==='BK' && $priorBase==='' && $factor!=='0';
            $useQuote=!$manualRate && (!$prior || $canReprice || $canFillSaved)
                && $baseMinor!==null && ($rate['minor']??null)===$baseMinor;
            if ($canReprice && !$manualRate && $factor!=='0' && $rate===[]) {
                throw new ApiError('invalid_tariff_context','На новую дату выпуска нет ставки «'.$definition[1].'». Введите ставку вручную или проверьте дату.',422);
            }
            if (($canReprice && !$manualRate && $factor!=='0' && !$useQuote) ||
                ($quotedRate!==null && (!$useQuote || ($quotedRate['from']??null)!==($rate['from']??null) ||
                ($quotedRate['discount']??null)!=($rate['discount']??null)))) {
                throw new ApiError('revision_conflict','Ставка или скидка изменилась. Откройте расчёт заново, чтобы увидеть новую ставку.',409);
            }
            $keepPrior=!$manualRate && !$useQuote && $prior && $normalized===$baselineBase;
            $discount=$useQuote ? ($rate['discount']??null) : ($keepPrior ? ($prior['discount']??null) : null);
            $from=$useQuote ? ($rate['from']??null) : ($keepPrior ? $prior['from'] : null);
            if ($prior && !$manualRate && $normalized===$baselineBase && $factor===$baselineFactor &&
                $from===$prior['from'] && $discount===($prior['discount']??null)) {
                $services[$id]=$prior;
                continue;
            }
            $entry=['base'=>$normalized,'factor'=>$factor,'from'=>$from];
            if ($discount!==null) $entry['discount']=$discount;
            if ($canFillSaved && $useQuote) unset($prior['modified']['base']);
            $services[$id]=workspace_trip_service_record($entry,$prior,
                ['base'=>$useQuote ? $normalized : $baselineBase,'factor'=>$baselineFactor]);
            if ($manualRate) $services[$id]['modified']['base']=true;
        }
        ksort($services);
        ksort($before);
        workspace_trip_service_validate_variants($before,$services);
        $beforeCommission=$row['tripServiceCommissionOverrides']??[];
        $beforeClientPrices=$row['tripServiceClientPriceOverrides']??[];
        $clientCatalog=($commissionEdits || $clientPriceEdits) ? workspace_trip_storage_client_catalog($tableId) : null;
        $profile=$clientCatalog===null ? null : workspace_trip_services_client_profile($row,$clientCatalog);
        $canEditClientPrice=($access['BK']??false) && $profile!==null;
        $clientPrices=workspace_trip_service_client_price_changes(
            $clientPriceEdits+array_fill_keys(array_keys(array_intersect_key($commissionEdits,$beforeClientPrices)),''),$beforeClientPrices,
            $services,$canEditClientPrice);
        $editedLegacyPrices=array_fill_keys(array_keys(array_intersect_key($clientPriceEdits,$beforeCommission)),'');
        $commission=workspace_trip_service_commission_changes(
            $commissionEdits+$editedLegacyPrices,$beforeCommission,$services,$profile,$access['BK']??false);
        $result=$services!==$before || $dates || $storage!==$beforeStorage || $commission!==$beforeCommission || $clientPrices!==$beforeClientPrices
            ? workspace_trip_services_persist($table,$record,$row,$access,$services,$dates,$storage,$commission,$clientPrices,$user,$request)
            : ['cells'=>[]];
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$user['id'],$request,wjson($result)]);
        return $result;
    });
}
