<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceAnalyticsPeriod.php';
require_once __DIR__.'/WorkspaceVitrine.php';
require_once __DIR__.'/WorkspaceTableRowActions.php';
require_once __DIR__.'/WorkspaceAnalyticsExpenseAttempts.php';
require_once __DIR__.'/WorkspaceAnalyticsDiadocReviews.php';

const WORKSPACE_ANALYTICS_REPORTS = [
    'summary'=>'Сводка',
    'completed'=>'Сдано', 'income'=>'Расчётный доход', 'cost'=>'Прямые расходы', 'margin'=>'Маржа рейсов',
    'activity'=>'Время работы в ЛК', 'clients'=>'Клиенты',
    'carriers'=>'Перевозчики', 'managers'=>'Менеджеры', 'logists'=>'Логисты',
    'logist-transfers'=>'Кто за кого работает', 'terminals'=>'Терминалы',
    'receivables'=>'Дебиторка и лимиты',
    'diadoc-discrepancies'=>'Входящие счета с расхождениями',
    'invoices'=>'Сверка счетов', 'incomplete'=>'Неполный расчёт', 'operations'=>'Операции', 'trip'=>'Рейс',
    'exceptions'=>'Исключения по марже', 'expense-attempts'=>'Подбор ставки',
];
const WORKSPACE_ANALYTICS_FIRST_LOADING_DAY='2026-12-09';
const WORKSPACE_ANALYTICS_PRIORITY_CLIENTS=['горенье бт'=>0,'хар'=>1,'хаир'=>2];
const WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_CLIENTS=['хар'=>true,'горенье бт'=>true];
const WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_HEADERS=['Загрузка','Рейсов','ХАР + Горенье','Остальные','Доход','Расход','Маржа'];
const WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_COLUMNS=['c0','c1','c6','c7','c3','c4','c5'];
const WORKSPACE_ANALYTICS_TERMINAL_NOTE='В отчёт входят рейсы с «(Д)» и ненулевой маржой ТО. Суммы без НДС.';
const WORKSPACE_ANALYTICS_FREIGHT_NOTE='В денежные итоги входят рейсы с доходом и расходом без НДС.';
const WORKSPACE_ANALYTICS_MANAGER_TRIP_COLUMNS=['c0','c1','c2','c3','c8','c4','c5','c6','c7'];
const WORKSPACE_ANALYTICS_COLUMN_PARTS=['main','detail','primary','secondary','loadingDay','activityDate','activityHourDay',
    'trip-main','trip-terminal','trip-settlements','appendix','appendix-terminal','appendix-settlements'];
const WORKSPACE_ANALYTICS_MANAGER_TRIP_HEADERS=['Рейс','Загрузка','Контейнер','Клиент','Перевозчик','Статус','Доход','Расход','Маржа'];

function workspace_analytics_logist_transfers_enabled(): bool {
    return (runtime_config()['OWNER_ANALYTICS_LOGIST_TRANSFERS_ENABLED']??'')==='1';
}

function workspace_analytics_width_preferences(array $query,?array $body): array {
    $direction=workspace_analytics_selection($query,'direction');
    $report=workspace_analytics_selection($query,'report');
    $part=workspace_analytics_selection($query,'part');
    $lastColumn=$part==='divider' ? 0 : 23;
    if ($direction==='ip') {
        require_once __DIR__.'/WorkspaceIpReports.php';
        $weights=WORKSPACE_IP_REPORT_COLUMN_WEIGHTS[$report][$part]??null;
        if ($weights===null) throw new ApiError('analytics_widths','Таблица отчёта не найдена.',404);
        workspace_role_matrix_require('ip.reports.view');
        $lastColumn=count($weights)-1;
    } elseif (!in_array($direction,['freight','terminal'],true) || !isset(WORKSPACE_ANALYTICS_REPORTS[$report]) ||
        !in_array($part,[...WORKSPACE_ANALYTICS_COLUMN_PARTS,'divider'],true)) {
        throw new ApiError('analytics_widths','Таблица отчёта не найдена.',404);
    } else {
        workspace_analytics_require_tab(workspace_analytics_access_scope(),$direction,$report);
    }
    $hasPersonalOrder=$direction==='freight' && $report==='managers' && $part==='secondary' &&
        ($query['layoutScope']??null)!=='system';
    $writeOrder=false;
    if ($body!==null) {
        $changes=$body['changes']??null;
        if (array_keys($body)!==['changes'] || !is_array($changes)) {
            throw new ApiError('analytics_widths','Проверьте настройки столбцов отчёта.');
        }
        if ($hasPersonalOrder && array_keys($changes)===['order']) {
            $writeOrder=true;
            $order=$changes['order'];
            $expected=WORKSPACE_ANALYTICS_MANAGER_TRIP_COLUMNS;
            workspace_analytics_require_column_order($order,$expected);
        } elseif (array_keys($changes)!==['widths']) {
            throw new ApiError('analytics_widths','Допустимо менять только ширину столбцов отчёта.');
        }
    }
    $grid=['slug'=>'analytics','directoryKey'=>implode('_',['analytics',$direction,$report,$part]),
        'columns'=>array_map(static fn(int $index): array=>['letter'=>'c'.$index],range(0,$lastColumn))];
    $preferences=workspace_preferences($grid,$writeOrder ? null : $body);
    $result=['widths'=>(object)$preferences['settings']['widths'],
        'defaults'=>(object)($preferences['layoutDefaults']['settings']['widths']??[])];
    if ($hasPersonalOrder) {
        $result['order']=workspace_analytics_personal_column_order($grid['directoryKey'].'_order',
            WORKSPACE_ANALYTICS_MANAGER_TRIP_COLUMNS,$writeOrder ? $body : null);
    }
    return $result;
}

function workspace_analytics_require_column_order(mixed $order,array $columns): void {
    if (!is_array($order) || !array_is_list($order) || count($order)!==count($columns) ||
        array_filter($order,static fn(mixed $key): bool=>!in_array($key,$columns,true)) ||
        count(array_unique($order))!==count($columns)) {
        throw new ApiError('analytics_widths','Укажите все столбцы таблицы без повторов.');
    }
}

function workspace_analytics_personal_column_order(string $directoryKey,array $columns,?array $body,?string $legacyAttemptKey=null): array {
    $grid=['slug'=>'analytics','directoryKey'=>$directoryKey,'personalLayoutForAdmin'=>true,
        'columns'=>array_map(static fn(string $key): array=>['letter'=>$key],$columns)];
    $personal=$body!==null ? workspace_preferences($grid,$body)['layoutOverrides']
        : workspace_layout_overrides($grid,workspace_read_preferences($grid,(int)workspace_current_user()['id']));
    if (!isset($personal['order']) && $legacyAttemptKey!==null) {
        $legacy=array_replace($grid,['directoryKey'=>$legacyAttemptKey,'columnOrderVersion'=>1,'columnOrderAfter'=>['c2'=>['c8']]]);
        $saved=workspace_read_preferences($legacy,(int)workspace_current_user()['id']);
        $personal=workspace_layout_overrides($legacy,$saved);
    }
    return $personal['order']??$columns;
}

function workspace_analytics_column_shape(array $headers,array $columns): string {
    if ($headers===WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_HEADERS && $columns===WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_COLUMNS) {
        // Keep the existing personal column order after renaming this summary column.
        $headers[2]='ХАР+ХАИР+ГОРИНЬЕ';
    }
    if ($headers===WORKSPACE_ANALYTICS_DIADOC_HEADERS && $columns===WORKSPACE_ANALYTICS_DIADOC_COLUMNS) {
        $headers[0]='Дата счёта';
    }
    return substr(hash('sha256',wjson([$headers,$columns])),0,24);
}

function workspace_analytics_order_directory_key(string $direction,string $report,string $part,string $shape): string {
    if ($direction==='freight' && $report==='managers' && $part==='secondary' &&
        $shape===workspace_analytics_column_shape(WORKSPACE_ANALYTICS_MANAGER_TRIP_HEADERS,WORKSPACE_ANALYTICS_MANAGER_TRIP_COLUMNS)) {
        return 'analytics_freight_managers_secondary_order';
    }
    // The preference writer adds its own prefix to the 100-character workspace key.
    return 'analytics_order_'.substr(hash('sha256',wjson([$direction,$report,$part,$shape])),0,32);
}

function workspace_analytics_column_proof(string $direction,string $report,string $shape,array $columns): ?string {
    $secret=vitrine_tab_lock_secret();
    return $secret==='' ? null : hash_hmac('sha256',
        wjson(['analytics-column-order-v1',(int)workspace_current_user()['id'],$direction,$report,$shape,$columns]),$secret);
}

function workspace_analytics_add_column_layout(array $detail,string $direction,string $report): array {
    if (count($detail['headers'])>1) {
        $columns=$detail['columnKeys']??array_map(static fn(int $index): string=>'c'.$index,array_keys($detail['headers']));
        $shape=workspace_analytics_column_shape($detail['headers'],$columns);
        $proof=workspace_analytics_column_proof($direction,$report,$shape,$columns);
        if ($proof!==null) $detail['columnOrder']=compact('direction','report','shape','columns','proof');
    }
    if (isset($detail['appendix'])) $detail['appendix']=workspace_analytics_add_column_layout($detail['appendix'],$direction,$report);
    return $detail;
}

function workspace_analytics_column_order_preferences(array $query,?array $body): array {
    $direction=workspace_analytics_selection($query,'direction');
    $report=workspace_analytics_selection($query,'report');
    $part=workspace_analytics_selection($query,'part');
    $shape=workspace_analytics_selection($query,'shape');
    $proof=workspace_analytics_selection($query,'proof');
    $columnList=workspace_analytics_selection($query,'columns');
    if (!in_array($direction,['freight','terminal'],true) || !isset(WORKSPACE_ANALYTICS_REPORTS[$report]) ||
        !in_array($part,WORKSPACE_ANALYTICS_COLUMN_PARTS,true) || !is_string($shape) || !preg_match('/^[a-f0-9]{24}$/D',$shape) ||
        !is_string($columnList) || !preg_match('/^c[0-9]{1,2}(?:,c[0-9]{1,2}){1,23}$/D',$columnList) ||
        ($query['layoutScope']??null)==='system') {
        throw new ApiError('analytics_order','Таблица отчёта не найдена.',404);
    }
    workspace_analytics_require_tab(workspace_analytics_access_scope(),$direction,$report);
    if ($report==='activity') workspace_activity_require_report();
    if ($report==='carriers') workspace_require('field','S','view',workspace_table('vyvoz')['id']);
    if (in_array($report,['logist-transfers','expense-attempts'],true)) {
        $table=workspace_table('vyvoz');
        $visible=workspace_role_matrix_can('journal.history') && ($report==='logist-transfers'
            ? workspace_analytics_logist_transfers_enabled()
                && workspace_history_field_visible(['table_slug'=>$table['slug'],'table_id'=>$table['id']],'AM')
            : workspace_can('field','Y','view',$table['id']));
        if (!$visible) throw new ApiError('analytics_access','Нет доступа к этому отчёту.',403);
    }
    $columns=explode(',',$columnList);
    $expected=workspace_analytics_column_proof($direction,$report,$shape,$columns);
    if ($expected===null || !is_string($proof) || !hash_equals($expected,$proof)) {
        throw new ApiError('analytics_order','Обновите отчёт и повторите изменение.',409);
    }
    if ($body!==null) {
        $changes=$body['changes']??null;
        if (array_keys($body)!==['changes'] || !is_array($changes) || array_keys($changes)!==['order']) {
            throw new ApiError('analytics_order','Допустимо менять только порядок столбцов отчёта.');
        }
        workspace_analytics_require_column_order($changes['order'],$columns);
    }
    $key=workspace_analytics_order_directory_key($direction,$report,$part,$shape);
    $legacyAttemptKey=null;
    if ($body===null && $report==='expense-attempts' && $part==='main' && $columns===WORKSPACE_ANALYTICS_EXPENSE_ATTEMPT_COLUMNS) {
        $legacyHeaders=array_values(array_diff(WORKSPACE_ANALYTICS_EXPENSE_ATTEMPT_HEADERS,['Перевозчик']));
        $legacyColumns=array_values(array_diff($columns,['c8']));
        $legacyShape=workspace_analytics_column_shape($legacyHeaders,$legacyColumns);
        $legacyAttemptKey=workspace_analytics_order_directory_key($direction,$report,$part,$legacyShape);
    }
    return ['order'=>workspace_analytics_personal_column_order($key,$columns,$body,$legacyAttemptKey)];
}

function workspace_analytics_date(string $value): string {
    return implode('.',array_reverse(explode('-',$value)));
}

function workspace_analytics_status(?string $projected,?string $stored,bool $edited): ?string {
    if (!$edited && !workspace_trip_delivered_name($projected??'') && workspace_trip_delivered_name($stored??'')) {
        return 'Сдан · исходный статус';
    }
    return $projected;
}

function workspace_analytics_trip_cancelled(array $record): bool {
    $status=!empty($record['status_edited'])
        ? ($record['selected_status']??$record['edited_status']??'')
        : ($record['raw_status']??'');
    if (!is_string($status)) return false;
    return workspace_trip_cancelled_name($status) ||
        in_array(vitrine_status_key($status),['отменен','отменён'],true);
}

function workspace_analytics_money(?int $minor): ?string {
    if ($minor===null) return null;
    $rubles=abs(intdiv($minor,100))+(abs($minor%100)>=50 ? 1 : 0);
    $sign=$minor<0 && $rubles!==0 ? '-' : '';
    return $sign.vitrine_compact_input((string)$rubles,'money').' ₽';
}

function workspace_analytics_rate(int $margin,int $income): ?string {
    return $income===0 ? null : number_format($margin/$income*100,1,',',' ').' %';
}

function workspace_analytics_real_trip_sql(): string {
    return "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.V')),'') NOT LIKE 'QAVYVOZ261203%'";
}

function workspace_analytics_loading_group(array $record): ?string {
    if ($record['blank_values']!==null && !(bool)$record['has_reference']) {
        $values=json_decode($record['blank_values'],true,flags:JSON_THROW_ON_ERROR);
        unset($values['F']);
        if (!workspace_trip_values_have_content($values)) return null;
    }
    $day=workspace_trip_record_group($record);
    return workspace_trip_move_date_valid($day) && $day>=WORKSPACE_ANALYTICS_FIRST_LOADING_DAY ? $day : null;
}

function workspace_analytics_source_date(mixed $value): ?string {
    if ((is_int($value) || is_float($value)) && $value>=1 && $value<=100000) {
        return (new DateTimeImmutable('1899-12-30',new DateTimeZone('UTC')))->modify('+'.(int)$value.' days')->format('Y-m-d');
    }
    return workspace_margin_calendar_date($value);
}

function workspace_analytics_trip_candidates(array $table,?array $ids=null): iterable {
    $activeVisible=workspace_active_row_visible();
    $archiveVisible=workspace_archive_row_visible();
    $realTrip=workspace_analytics_real_trip_sql();
    $intentionalBlank="r.values_json->>'$.tripIntentionalBlank'='true'";
    $args=[$table['id'],'$.'.$table['carrier_column'],$table['carrier_column']];
    foreach ($ids===null ? [null] : array_chunk($ids,250) as $batch) {
        $selection=$batch===null ? '' : ' AND r.id IN ('.implode(',',array_fill(0,count($batch),'?')).')';
        yield from wquery("SELECT r.id,r.row_num,r.archived,JSON_EXTRACT(r.values_json,'$.F') AS trip_date,
            JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripClipboardDay')) AS placement,
            IF($intentionalBlank,r.values_json,NULL) AS blank_values,
            IF($intentionalBlank,EXISTS(SELECT 1 FROM record_references ref WHERE ref.record_id=r.id),FALSE) AS has_reference,
            JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.A')) AS raw_status, COALESCE(v.active,0) AS status_edited,
            v.value AS edited_status, status_entry.name AS selected_status,
            JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripExpenseMarginOverride'))='true' AS margin_override
            FROM records r LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
            LEFT JOIN catalog_entries status_entry ON status_entry.id=v.status_id AND status_entry.active=TRUE
            WHERE r.table_id=? AND r.row_num>1 AND $archiveVisible AND (r.archived OR $activeVisible) AND $realTrip$selection
            ORDER BY r.row_num",[...$args,...($batch??[])]);
    }
}

function workspace_analytics_indexed_trip_days(array $table,string $from,string $to,?string $diagnosticTripId): ?array {
    if ($table['carrier_column']!=='S' || !workspace_trip_order_index_visible()) return null;
    try {
        $projection=workspace_trip_projected_order_records(
            'FROM records r FORCE INDEX (idx_vyvoz_order_scan) WHERE r.table_id=? AND r.row_num>1',[$table['id']]);
    } catch (PDOException $error) {
        if (($error->errorInfo[1]??null)!==1176) throw $error;
        return null;
    }
    // The covering index supplies dates; status, visibility and blanks are checked on the actual records.
    $ids=$byDay=$parsed=[];
    foreach ($projection as $row) {
        $placement=$row['placement']??'';
        $raw=$row['trip_date']??'null';
        $day=$parsed[$placement][$raw]??=workspace_trip_record_group($row);
        $id=(int)$row['id'];
        if ((string)$id===$diagnosticTripId || ($day>=$from && $day<=$to)) $ids[$id]=$id;
        if ($day>=WORKSPACE_ANALYTICS_FIRST_LOADING_DAY && workspace_trip_move_date_valid($day)) $byDay[$day][]=$id;
    }
    ksort($byDay,SORT_STRING);
    $firstLoadingDay=workspace_analytics_visible_loading_day($table,$byDay);
    $latestLoadingDay=$firstLoadingDay===null || $firstLoadingDay===array_key_last($byDay)
        ? $firstLoadingDay : workspace_analytics_visible_loading_day($table,array_reverse($byDay,true));
    return ['ids'=>array_values($ids),'firstLoadingDay'=>$firstLoadingDay,'latestLoadingDay'=>$latestLoadingDay];
}

function workspace_analytics_visible_loading_day(array $table,array $byDay): ?string {
    // Batch days together so a long run of hidden or cancelled trips does not cost one query per day.
    $batch=[];
    foreach ($byDay as $day=>$ids) {
        foreach ($ids as $id) {
            $batch[$id]=$day;
            if (count($batch)<250) continue;
            $visible=workspace_analytics_first_visible_in_batch($table,$batch);
            if ($visible!==null) return $visible;
            $batch=[];
        }
    }
    return $batch ? workspace_analytics_first_visible_in_batch($table,$batch) : null;
}

function workspace_analytics_first_visible_in_batch(array $table,array $batch): ?string {
    $visible=[];
    foreach (workspace_analytics_trip_candidates($table,array_keys($batch)) as $record) {
        $id=(int)$record['id'];
        if (!workspace_analytics_trip_cancelled($record) && workspace_analytics_loading_group($record)===$batch[$id]) {
            $visible[$id]=true;
        }
    }
    // Candidates come in grid order, whereas the index batch is sorted by date.
    foreach ($batch as $id=>$day) if (isset($visible[$id])) return $day;
    return null;
}

function workspace_analytics_trip_source(array $table,string $from,string $to,?int $recordId=null,?string $diagnosticTripId=null): array {
    workspace_require('field','F','view',$table['id']);
    $indexed=$recordId===null ? workspace_analytics_indexed_trip_days($table,$from,$to,$diagnosticTripId) : null;
    $candidateIds=$recordId===null ? ($indexed['ids']??null) : [$recordId];
    $candidates=workspace_analytics_trip_candidates($table,$candidateIds);
    $byArchive=[[],[]];
    $firstLoadingDay=$indexed['firstLoadingDay']??null;
    $latestLoadingDay=$indexed['latestLoadingDay']??null;
    $missingTripReason = 'trip_unavailable';
    foreach ($candidates as $candidate) {
        $tracksTrip = $diagnosticTripId !== null && (string)$candidate['id'] === $diagnosticTripId;
        if (workspace_analytics_trip_cancelled($candidate)) {
            if ($tracksTrip) $missingTripReason = 'trip_cancelled';
            continue;
        }
        $day=workspace_analytics_loading_group($candidate);
        if ($tracksTrip && ($day === null || $day < $from || $day > $to)) $missingTripReason = 'trip_outside_period';
        if ($day===null) continue;
        if ($firstLoadingDay===null || $day<$firstLoadingDay) $firstLoadingDay=$day;
        if ($latestLoadingDay===null || $day>$latestLoadingDay) $latestLoadingDay=$day;
        if ($recordId===null && ($day<$from || $day>$to)) continue;
        $candidate['day']=$day;
        $byArchive[(int)$candidate['archived']][(int)$candidate['row_num']]=$candidate;
    }
    $letters=['A','B','C','E','F','H','S','AL','AM','X','Y','BF','BG','BH','BI','BJ','BK','CJ','CK','CL','CM','CN','DC','DD'];
    $letters=array_merge($letters,array_keys(WORKSPACE_TRIP_INVOICE_NUMBERS),array_keys(WORKSPACE_TRIP_INVOICE_AMOUNTS));
    $fields=array_fill_keys($letters,true);
    $canViewStatus=workspace_can('field','A','view',$table['id']);
    $canViewExpense=workspace_can('field','Y','view',$table['id']);
    $trips=[];
    foreach ($byArchive as $archive=>$candidatesByRow) {
        foreach (array_chunk(array_keys($candidatesByRow),250) as $numbers) {
            $projection=vitrine_data($numbers,(bool)$archive,$fields,$table,false,includeAnalyticsContext:true);
            foreach ($projection['rows'] as $row) {
                $candidate=$candidatesByRow[$row['rowIndex']];
                $values=$row['values'];
                $status=workspace_analytics_status($values['A']??null,$canViewStatus ? $candidate['raw_status'] : null,
                    (bool)$candidate['status_edited']);
                if ($status!==null) $values['A']=$status;
                $trips[]=workspace_analytics_trip_economics($values,$row['expenseVatSavedRate']??null)+[
                    'id'=>(int)$candidate['id'],'row'=>$row['rowIndex'],'archive'=>(bool)$archive,'date'=>$candidate['day'],
                    'marginClientId'=>$row['marginClientId']??0,
                    'sourceDate'=>workspace_analytics_source_date(json_decode($candidate['trip_date']??'null',true)),
                    'done'=>workspace_trip_delivered_name($status??'') || $status==='Сдан · исходный статус',
                    'override'=>$canViewExpense && (bool)$candidate['margin_override'],
                    'values'=>$values,
                ];
            }
        }
    }
    $groups=[];
    foreach ($trips as $trip) if (!$trip['archive']) $groups[$trip['date']][]=$trip['row'];
    $order=array_map('array_flip',workspace_trip_row_order_apply($groups,$table['id']));
    usort($trips,static fn(array $a,array $b): int=>
        [$a['date'],$a['archive'],$order[$a['date']][$a['row']]??$a['row']]
        <=>[$b['date'],$b['archive'],$order[$b['date']][$b['row']]??$b['row']]);
    return compact('trips','firstLoadingDay','latestLoadingDay','missingTripReason');
}

function workspace_analytics_trip_economics(array $values,mixed $expenseVatRate): array {
    $income=workspace_trip_income_net_minor($values['X']??null);
    $cost=workspace_trip_expense_net_minor($values['Y']??null,$expenseVatRate);
    $freight=$income!==null && $cost!==null ? $income-$cost : null;
    $expenseVatPending=workspace_expense_vat_needs_review($values['Y']??null,workspace_expense_vat_rate($expenseVatRate));
    $terminalIncome=workspace_analytics_terminal_net_minor(workspace_trip_amount_minor($values['DC']??null));
    $terminalCost=workspace_analytics_terminal_net_minor(workspace_trip_amount_minor($values['DD']??null));
    $terminal=$terminalIncome!==null && $terminalCost!==null ? $terminalIncome-$terminalCost : null;
    return ['amounts'=>['X'=>$income,'Y'=>$cost,'DC'=>$terminalIncome,'DD'=>$terminalCost,
        'BF'=>workspace_analytics_terminal_net_minor(workspace_trip_amount_minor($values['BF']??null))],
        'freight'=>$freight,'freightRatesPresent'=>$income!==null && workspace_trip_amount_minor($values['Y']??null)!==null,
        'expenseVatPending'=>$expenseVatPending,'terminal'=>$terminal];
}

function workspace_analytics_terminal_net_minor(?int $gross): ?int {
    return $gross===null ? null : workspace_trip_gross_to_net_minor($gross,22);
}

function workspace_analytics_pending_expense_vat_note(array $trips): string {
    $pending=count(array_filter(array_column($trips,'expenseVatPending')));
    return $pending ? 'Рейсов с расходом, ожидающим подтверждения НДС: '.$pending.'.' : '';
}

function workspace_analytics_totals(array $trips): array {
    $totals=['done'=>0,'income'=>0,'cost'=>0,'freight'=>0,'freightCount'=>0,
        'terminal'=>0,'terminalCount'=>0,'terminalIncome'=>0,'terminalCost'=>0];
    foreach ($trips as $trip) {
        $totals['done']+=(int)$trip['done'];
        if ($trip['freight']!==null) {
            ++$totals['freightCount'];
            $totals['freight']+=$trip['freight'];
            $totals['income']+=$trip['amounts']['X'];
            $totals['cost']+=$trip['amounts']['Y'];
        }
        if ($trip['terminal']!==null) {
            ++$totals['terminalCount'];
            $totals['terminal']+=$trip['terminal'];
            $totals['terminalIncome']+=$trip['amounts']['DC'];
            $totals['terminalCost']+=$trip['amounts']['DD'];
        }
    }
    return $totals+['margin'=>$totals['income']-$totals['cost']];
}

function workspace_analytics_groups(array $trips,string $letter): array {
    $groups=[];
    foreach ($trips as $trip) $groups[(string)($trip['values'][$letter]??'')][]=$trip;
    uasort($groups,static fn(array $a,array $b): int=>count($b)<=>count($a));
    return $groups;
}

function workspace_analytics_drill(string $text,array $query): array { return ['text'=>$text,'query'=>$query]; }

function workspace_analytics_event_time(string $utc): DateTimeImmutable {
    return (new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(workspace_activity_moscow());
}

function workspace_analytics_freight_trips(array $trips): array {
    return array_values(array_filter($trips,static fn(array $trip): bool=>$trip['freightRatesPresent']));
}

function workspace_analytics_client_order(array $rows,int $column,?int $countColumn=null): array {
    $collator=class_exists(Collator::class) ? Collator::create('ru_RU') : null;
    $client=static function(array $row) use ($column): string {
        $cell=$row[$column]??'';
        $name=is_array($cell) ? ($cell['query']['secondary']??$cell['query']['primary']??$cell['text']) : (string)$cell;
        return vitrine_status_key($name);
    };
    usort($rows,static function(array $a,array $b) use ($client,$countColumn,$collator): int {
        if ($countColumn!==null && ($byCount=$b[$countColumn]<=>$a[$countColumn])!==0) return $byCount;
        $left=$client($a);
        $right=$client($b);
        $leftRank=WORKSPACE_ANALYTICS_PRIORITY_CLIENTS[$left]??($left==='' ? 4 : 3);
        $rightRank=WORKSPACE_ANALYTICS_PRIORITY_CLIENTS[$right]??($right==='' ? 4 : 3);
        $rank=$leftRank<=>$rightRank;
        if ($rank!==0) return $rank;
        $localeOrder=$collator?->compare($left,$right);
        return is_int($localeOrder) ? $localeOrder : strcmp(str_replace('ё','е',$left),str_replace('ё','е',$right));
    });
    return $rows;
}

function workspace_analytics_table(string $title,array $headers,array $rows,string $note,array $numericColumns,array $footer,
    bool $sortByClient=true,?int $clientCountColumn=null): array {
    $clientColumn=array_search('Клиент',$headers,true);
    if ($sortByClient && $clientColumn!==false && count($rows)>1) {
        $rows=workspace_analytics_client_order($rows,$clientColumn,$clientCountColumn);
    }
    $footer=array_replace(array_fill(0,count($headers),''),$footer);
    return compact('title','headers','rows','note','numericColumns','footer');
}

function workspace_analytics_money_totals(array $rows,int $columns): array {
    $totals=[];
    for ($index=0;$index<$columns;++$index) {
        $amounts=array_filter(array_column($rows,$index),static fn($amount): bool=>$amount!==null);
        $totals[]=workspace_analytics_money($amounts ? array_sum($amounts) : null);
    }
    return $totals;
}

function workspace_analytics_scope_money(array $totals,bool $terminal): array {
    $metrics=$terminal ? ['terminalIncome','terminalCost','terminal'] : ['income','cost','margin'];
    $count=$totals[$terminal ? 'terminalCount' : 'freightCount'];
    return array_map(static fn(string $metric): ?string=>workspace_analytics_money($count ? $totals[$metric] : null),$metrics);
}

function workspace_analytics_terminal_trips(array $trips): array {
    return array_filter($trips,static function(array $trip): bool {
        $placement=trim($trip['values']['E']??'');
        return $trip['terminal']!==null && $trip['terminal']!==0
            && $placement!=='' && !workspace_trip_terminal_fields_blocked($placement);
    });
}

function workspace_analytics_loading_metrics(array $trips,array $totals,bool $terminal): array {
    $tripCount=count($trips);
    $money=workspace_analytics_scope_money($totals,$terminal);
    if ($terminal) {
        $clientCount=count(array_diff_key(workspace_analytics_groups($trips,'B'),[''=>true]));
        return [$tripCount,$clientCount,...$money];
    }
    $groupCount=count(array_filter($trips,static fn(array $trip): bool=>
        isset(WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_CLIENTS[vitrine_status_key((string)($trip['values']['B']??''))])));
    return [$tripCount,$groupCount,$tripCount-$groupCount,...$money];
}

function workspace_analytics_day_cell(DateTimeImmutable $day,string $today,?array $query): array {
    $key=$day->format('Y-m-d');
    $isToday=$key===$today;
    $weekdays=['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
    $text=workspace_analytics_date($key).' · '.$weekdays[(int)$day->format('N')-1];
    $cell=['text'=>$text.($isToday ? ' · СЕГОДНЯ' : '')];
    if ($query!==null) $cell['query']=$query;
    if ($isToday) $cell['emphasized']=true;
    return $cell;
}

function workspace_analytics_loading_week(DateTimeImmutable $start,DateTimeImmutable $end,array $trips,array $totals,
    bool $terminal=false,bool $weekly=true): array {
    $rows=[];
    $today=workspace_trip_today()->format('Y-m-d');
    if ($trips) {
        $groups=[];
        foreach ($trips as $trip) $groups[$trip['date']][]=$trip;
        for ($date=$start; $date<=$end; $date=$date->modify('+1 day')) {
            $day=$date->format('Y-m-d');
            if ($day<WORKSPACE_ANALYTICS_FIRST_LOADING_DAY) continue;
            $group=$groups[$day]??[];
            if ($terminal && !$group) continue;
            $rows[]=[
                workspace_analytics_day_cell($date,$today,['loadingDay'=>$day]),
                ...workspace_analytics_loading_metrics($group,workspace_analytics_totals($group),$terminal),
            ];
        }
    }
    $headers=$terminal ? ['Загрузка','Рейсов','Клиентов','Клиенту','Терминалу','Маржа ТО']
        : WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_HEADERS;
    $table=workspace_analytics_table($terminal ? 'Терминальная обработка по дням загрузки' : 'Автовывоз по дням загрузки',
        $headers,$rows,$terminal ? WORKSPACE_ANALYTICS_TERMINAL_NOTE : WORKSPACE_ANALYTICS_FREIGHT_NOTE,
        range(1,count($headers)-1),[$weekly ? 'Итого за неделю' : 'Итого за период',...workspace_analytics_loading_metrics($trips,$totals,$terminal)]);
    if (!$terminal) $table['columnKeys']=WORKSPACE_ANALYTICS_FREIGHT_SUMMARY_COLUMNS;
    return $table;
}

function workspace_analytics_trip_link(array $trip,string $view=''): array {
    $params=['report'=>'trip','trip'=>(string)$trip['id']];
    if ($view!=='') $params['view']=$view;
    return workspace_analytics_drill('№'.$trip['row'],$params);
}

function workspace_analytics_summary(DateTimeImmutable $start,DateTimeImmutable $end,array $trips,array $totals,
    ?string $loadingDay,bool $terminal,bool $weekly=true): array {
    if ($loadingDay===null) return workspace_analytics_loading_week($start,$end,$trips,$totals,$terminal,$weekly);
    $title='Рейсы · '.workspace_trip_date_group_label($loadingDay);
    $dayTrips=array_filter($trips,static fn(array $trip): bool=>$trip['date']===$loadingDay);
    return $terminal ? workspace_analytics_terminal_table($title,$dayTrips)
        : workspace_analytics_trip_table($title,$dayTrips,'carrier');
}

function workspace_analytics_trip_table(string $title,array $trips,string $mode='margin'): array {
    $managerTrips=$mode==='manager-trips';
    $headers=['Рейс','Загрузка','Контейнер','Клиент',...($managerTrips ? ['Перевозчик'] : []),'Статус'];
    [$extra,$moneyHeaders]=match($mode) {
        'operations'=>[['Слот','Перевозчик','Логист'],[]],
        'incomplete'=>[['Не заполнено'],[]],
        'income'=>[[],['Доход']],
        'cost'=>[[],['Расход']],
        'freight'=>[['Перевозчик'],['Доход','Расход','Маржа']],
        'carrier','manager-trips'=>[[],['Доход','Расход','Маржа']],
        'terminal'=>[[],['Клиенту','Терминалу','Маржа ТО','Хранение']],
        default=>[[],['Маржа']],
    };
    $rows=$moneyRows=[];
    foreach ($trips as $trip) {
        $v=$trip['values']; $a=$trip['amounts'];
        $freight=$trip['freight'];
        $amounts=match($mode) {
            'operations','incomplete'=>[],
            'income'=>[$freight===null ? null : $a['X']],
            'cost'=>[$freight===null ? null : $a['Y']],
            'freight','carrier','manager-trips'=>$freight===null ? [null,null,null] : [$a['X'],$a['Y'],$freight],
            'terminal'=>[$a['DC'],$a['DD'],$trip['terminal'],$a['BF']],
            default=>[$freight],
        };
        $moneyRows[]=$amounts;
        $rows[]=[workspace_analytics_trip_link($trip,$mode==='terminal' ? 'terminal' : ''),workspace_analytics_date($trip['date']),$v['H']??null,$v['B']??null,
            ...($managerTrips ? [$v['S']??null] : []),
            ($v['A']??'').($trip['archive'] ? ' · Архив' : ''),...match($mode) {
                'operations'=>[$v['C']??null,$v['S']??null,$v['AM']??null],
                'incomplete'=>[implode(', ',array_keys(array_filter(['Доход перевозки'=>$a['X'],
                    (!empty($trip['expenseVatPending']) ? 'Подтверждение НДС расхода' : 'Расход перевозки')=>$a['Y']],
                    static fn($value): bool=>$value===null)))],
                'freight'=>[$v['S']??null],
                default=>[],
            },...array_map('workspace_analytics_money',$amounts)];
    }
    $moneyStart=count($headers)+count($extra);
    $note=match($mode) {
        'carrier','manager-trips','freight','income','cost','margin'=>WORKSPACE_ANALYTICS_FREIGHT_NOTE,
        'terminal'=>WORKSPACE_ANALYTICS_TERMINAL_NOTE,
        default=>'',
    };
    return workspace_analytics_table($title,[...$headers,...$extra,...$moneyHeaders],$rows,$note,
        $moneyHeaders ? range($moneyStart,$moneyStart+count($moneyHeaders)-1) : [],
        ['Итого · рейсов: '.count($trips),...array_fill(1,$moneyStart-1,''),...workspace_analytics_money_totals($moneyRows,count($moneyHeaders))])
        +($managerTrips ? ['columnKeys'=>WORKSPACE_ANALYTICS_MANAGER_TRIP_COLUMNS] : []);
}

function workspace_analytics_business_metrics(array $trips,string $mode): array {
    if ($mode==='freight') {
        [$rated,$income,$cost]=workspace_analytics_freight_totals($trips);
        $margin=$income-$cost;
        return [count($trips),workspace_analytics_money($rated ? $margin : null),
            workspace_analytics_money($rated ? (int)round($margin/$rated) : null),
            workspace_analytics_rate($margin,$income)];
    }
    $t=workspace_analytics_totals($trips);
    if ($mode==='terminal') {
        return [count($trips),...workspace_analytics_scope_money($t,true),workspace_analytics_rate($t['terminal'],$t['terminalIncome'])];
    }
    return [count($trips),$t['done'],
        ...workspace_analytics_scope_money($t,false),workspace_analytics_rate($t['margin'],$t['income'])];
}

function workspace_analytics_dimension_missing(string $column): string {
    return match($column) {
        'AL'=>'Менеджер не указан',
        'AM'=>'Логист не указан',
        'S'=>'Перевозчик не указан',
        'E'=>'Терминал не указан',
        default=>'Клиент не указан',
    };
}

function workspace_analytics_hair_manager_client(array $table,array $trips,string $primary): ?string {
    $pair=['густ инесса','левина яна'];
    $managers=array_map('vitrine_catalog_key',explode(',',$primary));
    sort($managers,SORT_STRING);
    if (!$trips || $managers!==$pair ||
        !workspace_can('field','B','view',$table['id']) || !workspace_can('field','AL','view',$table['id'])) return null;
    if (!workspace_catalog_directory_available('clients') || !($catalog=workspace_client_grid_catalog()) ||
        !workspace_can('catalog',(string)$catalog['id'],'view',$table['id'])) return null;

    $client=wquery("SELECT id,name FROM catalog_entries
        WHERE catalog_id=? AND normalized=? AND active=TRUE",[$catalog['id'],'хаир'])->fetch();
    if (!$client || vitrine_catalog_key($client['name'])!=='хаир' ||
        workspace_row_deleted('catalog_deleted_client_',(int)$client['id'])) return null;

    $visibleClients=[];
    foreach ($trips as $trip) {
        $id=(int)($trip['marginClientId']??0);
        if ($id===(int)$client['id'] || vitrine_catalog_key($trip['values']['B']??'')==='хаир') return null;
        if ($id>0) $visibleClients[$id]=true;
    }
    if (!$visibleClients) return null;

    $clientIds=[(int)$client['id'],...array_keys($visibleClients)];
    $links=workspace_client_account_managers_enabled()
        ? workspace_client_account_manager_links((int)$catalog['id'],$clientIds)
        : workspace_client_manager_links((int)$catalog['id'],$clientIds);
    $assigned=[];
    $target=[];
    foreach ($links as $link) {
        $id=(int)$link['manager_id'];
        if ((int)$link['client_id']===(int)$client['id']) {
            $key=vitrine_catalog_key($link['name']);
            if (in_array($key,$pair,true)) $target[$key][]=$id;
        } else {
            $assigned[(int)$link['client_id']][]=$id;
        }
    }
    if (count($target)!==2 || count($target[$pair[0]])!==1 || count($target[$pair[1]])!==1) return null;
    $expected=[$target[$pair[0]][0],$target[$pair[1]][0]];
    sort($expected,SORT_NUMERIC);
    foreach ($assigned as $ids) {
        sort($ids,SORT_NUMERIC);
        if ($ids===$expected) return $client['name'];
    }
    return null;
}

function workspace_analytics_business_table(string $report,array $trips,?string $primary,?string $secondary,
    bool $terminal=false,?array $sourceTable=null): array {
    [$dimension,$child,$heading,$childHeading]=match($report) {
        'clients'=>['B',null,'Клиент',null],
        'managers'=>['AL','B','Менеджер','Клиент'],
        'logists'=>['AM','S','Логист','Перевозчик'],
        'terminals'=>['E',null,'Терминал',null],
    };
    $trips=$primary===null ? $trips : (workspace_analytics_groups($trips,$dimension)[$primary]??[]);
    $title=$primary===null ? WORKSPACE_ANALYTICS_REPORTS[$report] : ($primary==='' ? workspace_analytics_dimension_missing($dimension) : $primary);
    $mode=$terminal ? 'terminal' : ($report==='logists' ? 'freight' : 'margin');
    if ($primary!==null && ($child===null || $secondary!==null)) {
        if ($secondary!==null && $child!==null) $trips=workspace_analytics_groups($trips,$child)[$secondary]??[];
        $label=$secondary===null ? $title : $title.' · '.($secondary==='' ? workspace_analytics_dimension_missing($child) : $secondary);
        return $terminal ? workspace_analytics_terminal_table($label,$trips)
            : workspace_analytics_trip_table($label,$trips,match($report) {
                'managers'=>'manager-trips',
                'logists'=>'freight',
                default=>'carrier',
            });
    }
    $groupColumn=$primary===null ? $dimension : $child;
    $columns=[$primary===null ? $heading : $childHeading,'Рейсы'];
    $columns=array_merge($columns,match($mode) {
        'freight'=>['Маржа','Маржа / рейс','Маржа, %'],
        'terminal'=>['Клиенту','Терминалу','Маржа ТО','Маржа, %'],
        default=>['Сдано','Доход','Расход','Маржа','Маржа, %'],
    });
    $rows=[];
    foreach (workspace_analytics_groups($trips,$groupColumn) as $name=>$group) {
        $name=(string)$name;
        $query=$primary===null ? ['primary'=>$name] : ['primary'=>$primary,'secondary'=>$name];
        $rows[]=[workspace_analytics_drill($name==='' ? workspace_analytics_dimension_missing($groupColumn) : $name,$query),
            ...workspace_analytics_business_metrics($group,$mode)];
    }
    if ($sourceTable!==null && $report==='managers' && !$terminal && $primary!==null &&
        ($client=workspace_analytics_hair_manager_client($sourceTable,$trips,$primary))!==null) {
        $zero=workspace_analytics_money(0);
        $rows[]=[$client,0,0,$zero,$zero,$zero,null];
    }
    $note=$terminal ? WORKSPACE_ANALYTICS_TERMINAL_NOTE
        : match($report) {
        'managers'=>WORKSPACE_ANALYTICS_FREIGHT_NOTE.' Используются текущие назначения в AL. Совместное назначение показано одной строкой.',
        'logists'=>WORKSPACE_ANALYTICS_FREIGHT_NOTE.' Процент показывает долю маржи в доходе.',
        default=>WORKSPACE_ANALYTICS_FREIGHT_NOTE,
    };
    return workspace_analytics_table($title,$columns,$rows,$note,range(1,count($columns)-1),
        ['Итого',...workspace_analytics_business_metrics($trips,$mode)],clientCountColumn:1);
}

function workspace_analytics_freight_totals(array $trips): array {
    $rated=$income=$cost=0;
    foreach ($trips as $trip) {
        if ($trip['freight']===null) continue;
        ++$rated;
        $income+=$trip['amounts']['X'];
        $cost+=$trip['amounts']['Y'];
    }
    return [$rated,$income,$cost];
}

function workspace_analytics_carrier_metrics(array $trips,int $periodCount): array {
    [$rated,$income,$cost]=workspace_analytics_freight_totals($trips);
    $count=count($trips);
    $margin=$income-$cost;
    return [$count,workspace_analytics_rate($count,$periodCount),
        ...array_map('workspace_analytics_money',$rated ? [$income,$cost,$margin] : [null,null,null]),
        workspace_analytics_rate($margin,$income)];
}

function workspace_analytics_carriers(array $trips,?string $carrier,bool $weekly=true): array {
    $groups=workspace_analytics_groups($trips,'S');
    $missing=workspace_analytics_dimension_missing('S');
    if ($carrier!==null) {
        return workspace_analytics_trip_table($carrier==='' ? $missing : $carrier,$groups[$carrier]??[],'carrier');
    }
    $periodCount=count($trips);
    $rows=[];
    foreach ($groups as $name=>$group) {
        $name=(string)$name;
        $rows[]=[workspace_analytics_drill($name==='' ? $missing : $name,['primary'=>$name]),
            ...workspace_analytics_carrier_metrics($group,$periodCount)];
    }
    return workspace_analytics_table('Перевозчики',
        ['Перевозчик','Рейсов','Доля, %','Доход','Расход','Маржа','Маржа, %'],
        $rows,($weekly ? 'Доля от рейсов недели' : 'Доля от рейсов периода').' с обеими ставками перевозки. '.WORKSPACE_ANALYTICS_FREIGHT_NOTE,
        range(1,6),[$weekly ? 'Итого за неделю' : 'Итого за период',...workspace_analytics_carrier_metrics($trips,$periodCount)]);
}

function workspace_analytics_logist_transfers(array $table,DateTimeImmutable $start,DateTimeImmutable $end,?int $eventId=null): array {
    $utc=new DateTimeZone('UTC');
    $args=[$table['id'],$start->setTimezone($utc)->format('Y-m-d H:i:s'),
        $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        '$.'.$table['carrier_column'],$table['carrier_column']];
    $eventFilter='';
    if ($eventId!==null) {
        $eventFilter=' AND h.id=?';
        $args[]=$eventId;
    }
    $archiveVisible=workspace_archive_row_visible();
    $activeVisible=workspace_active_row_visible();
    $realTrip=workspace_analytics_real_trip_sql();
    $before='TRIM(JSON_UNQUOTE(h.before_value))';
    $after='TRIM(JSON_UNQUOTE(h.after_value))';
    $intentionalBlank="r.values_json->>'$.tripIntentionalBlank'='true'";
    $events=wquery("SELECT h.id,r.id AS record_id,r.row_num,h.actor_name,h.created_at,
          JSON_EXTRACT(r.values_json,'$.F') AS trip_date,
          JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripClipboardDay')) AS placement,
          IF($intentionalBlank,r.values_json,NULL) AS blank_values,
          IF($intentionalBlank,EXISTS(SELECT 1 FROM record_references ref WHERE ref.record_id=r.id),FALSE) AS has_reference,
          JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.A')) AS raw_status, COALESCE(v.active,0) AS status_edited,
          v.value AS edited_status, status_entry.name AS selected_status,
          $before AS previous_logist,$after AS new_logist
        FROM change_history h JOIN records r ON r.id=h.record_id AND r.table_id=h.table_id
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries status_entry ON status_entry.id=v.status_id AND status_entry.active=TRUE
        WHERE h.table_id=? AND h.created_at>=? AND h.created_at<? AND h.field_key='AM' AND h.category='cell'
          AND h.row_num>1 AND r.row_num>1 AND $archiveVisible AND (r.archived OR $activeVisible) AND $realTrip
          AND JSON_TYPE(h.before_value)='STRING' AND JSON_TYPE(h.after_value)='STRING'
          AND $before<>'' AND $after<>'' AND LOWER($before)<>LOWER($after)$eventFilter
        ORDER BY h.created_at DESC,h.id DESC",$args)->fetchAll();
    return array_values(array_filter($events,static fn(array $event): bool=>
        !workspace_analytics_trip_cancelled($event) && workspace_analytics_loading_group($event)!==null));
}

function workspace_analytics_transfer_time(array $event): string {
    return (new DateTimeImmutable($event['created_at'],new DateTimeZone('UTC')))
        ->setTimezone(workspace_activity_moscow())->format('d.m.Y H:i');
}

function workspace_analytics_logist_transfer_table(array $events): array {
    $rows=[];
    foreach ($events as $event) {
        $query=$event['record_id']===null ? ['primary'=>(string)$event['id']]
            : ['report'=>'trip','trip'=>(string)$event['record_id'],'transfer'=>(string)$event['id']];
        $trip=workspace_analytics_drill('№'.$event['row_num'],$query);
        $rows[]=[workspace_analytics_transfer_time($event),$event['actor_name'],$trip,$event['previous_logist'],$event['new_logist']];
    }
    return workspace_analytics_table(WORKSPACE_ANALYTICS_REPORTS['logist-transfers'],
        ['Когда, МСК','Кто переназначил','Рейс','С логиста','На логиста'],$rows,
        'Переназначения рейсов между логистами за выбранную неделю.',[],['Итого · переназначений: '.count($rows)])
        +['emptyMessage'=>'За выбранную неделю переназначений между логистами нет.'];
}

function workspace_analytics_logist_transfer_detail(array $event): array {
    return workspace_analytics_table('Переназначение рейса №'.$event['row_num'],['Поле','Значение'],[
        ['Когда, МСК',workspace_analytics_transfer_time($event)],
        ['Кто переназначил',$event['actor_name']],
        ['С логиста',$event['previous_logist']],
        ['На логиста',$event['new_logist']],
    ],'Номер рейса и назначения взяты из журнала изменений.',[],['Итого · переназначений',1]);
}

function workspace_analytics_terminal_table(string $title,array $trips): array {
    $totals=workspace_analytics_totals($trips);
    $rows=[];
    foreach ($trips as $trip) {
        $v=$trip['values'];
        $rows[]=[workspace_analytics_trip_link($trip,'terminal'),workspace_analytics_date($trip['date']),
            $v['H']??null,$v['B']??null,$v['E']??null,workspace_analytics_money($trip['amounts']['DC']),
            workspace_analytics_money($trip['amounts']['DD']),workspace_analytics_money($trip['terminal'])];
    }
    return workspace_analytics_table($title,
        ['Рейс','Загрузка','Контейнер','Клиент','Постановка','Клиенту','Терминалу','Маржа ТО'],$rows,
        WORKSPACE_ANALYTICS_TERMINAL_NOTE,[5,6,7],
        ['Итого · рейсов: '.count($trips),'','','','',...workspace_analytics_scope_money($totals,true)]);
}

function workspace_analytics_exceptions(array $table,array $trips): array {
    $flagged=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['override']));
    if (!$flagged) return [];
    $marginCatalogs=array_filter(vitrine_bound_catalog_menu([$table]),
        static fn(array $catalog): bool=>$catalog['kind']==='margin-rules');
    $editions=workspace_margin_rule_editions($table['id'],array_column($marginCatalogs,'id'));
    $edits=[];
    if (workspace_role_matrix_can('journal.history')) {
        $ids=array_column($flagged,'id');
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $events=wquery("SELECT record_id,id,actor_name,created_at FROM (
            SELECT record_id,id,actor_name,created_at,
                ROW_NUMBER() OVER (PARTITION BY record_id ORDER BY created_at DESC,id DESC) AS position
            FROM change_history WHERE table_id=? AND field_key='Y' AND record_id IN ($marks)
            AND NOT (before_value <=> after_value)
        ) AS ranked WHERE position=1",[$table['id'],...$ids])->fetchAll();
        $edits=array_column($events,null,'record_id');
    }
    $result=[];
    foreach ($flagged as $trip) {
        $income=$trip['amounts']['X']; $minimum=$ruleDate=null;
        if ($income!==null) {
            $edition=workspace_margin_rule_for_date($editions,$trip['date'],$trip['marginClientId']);
            if ($edition!==null) {
                $minimum=workspace_margin_rule_minimum($income,$edition['profile']);
                $ruleDate=$edition['starts'];
            }
        }
        $result[]=$trip+['minimum'=>$minimum,'ruleDate'=>$ruleDate,'limit'=>$minimum===null ? null : $income-$minimum,
            'gap'=>$minimum===null || $trip['freight']===null ? null : max(0,$minimum-$trip['freight']),
            'lastEdit'=>$edits[$trip['id']]??null];
    }
    usort($result,static fn(array $a,array $b): int=>
        [$b['lastEdit']['created_at']??'',(int)($b['lastEdit']['id']??0)]
        <=>[$a['lastEdit']['created_at']??'',(int)($a['lastEdit']['id']??0)]);
    return $result;
}

function workspace_analytics_exception_table(array $exceptions,string $today): array {
    $rows=$moneyRows=[];
    foreach ($exceptions as $trip) {
        $last=$trip['lastEdit'];
        $edited=$last ? workspace_analytics_event_time($last['created_at']) : null;
        $link=workspace_analytics_trip_link($trip,'exception');
        if ($edited?->format('Y-m-d')===$today) $link['today']=true;
        $amounts=[$trip['limit'],$trip['amounts']['Y'],$trip['minimum'],$trip['freight'],$trip['gap']];
        if ($trip['freight']!==null) $moneyRows[]=$amounts;
        $rows[]=[$link,workspace_analytics_date($trip['date']),$trip['values']['B']??null,$trip['values']['S']??null,
            ...array_map('workspace_analytics_money',$amounts),$trip['ruleDate']===null ? null : workspace_analytics_date($trip['ruleDate']),
            $last['actor_name']??null,$edited?->format('d.m.Y H:i')];
    }
    // Keep the saved width of each existing column when inserting the carrier.
    $columnKeys=['c0','c1','c2','c11','c3','c4','c5','c6','c7','c8','c9','c10'];
    return workspace_analytics_table('Рейсы с исключением по минимальной марже',
        ['Рейс','Загрузка','Клиент','Перевозчик','Лимит','Расход','Мин. маржа','Маржа',
            'До порога','Редакция','Автор','Правка'],$rows,
        'Суммы без НДС. В выборке рейсы с сохранённой отметкой исключения. Редакция правила определяется по дате дневной группы в колонке «Загрузка». Сверху последние правки расхода по МСК.',
        [4,5,6,7,8],['Итого · рейсов: '.count($exceptions),'','','',...workspace_analytics_money_totals($moneyRows,5)],sortByClient:false)
        +compact('columnKeys');
}

const WORKSPACE_ANALYTICS_INVOICE_FILTERS=['different'=>'Сумма расходится','missing'=>'Нет номера или суммы',
    'matched'=>'Сумма совпадает','noReference'=>'Нет суммы для сверки'];
const WORKSPACE_ANALYTICS_INVOICE_NOTE='Сверка использует исходные суммы рейса и счетов.';

function workspace_analytics_invoices(array $table,array $trips): array {
    $groups=[
        ['Клиенту · перевозка','CU','CV','X'],['От перевозчика','CW','CX','Y'],
    ];
    $result=array_fill_keys(array_keys(WORKSPACE_ANALYTICS_INVOICE_FILTERS),['rows'=>[],'money'=>[]]);
    foreach ($groups as [$label,$numberKey,$amountKey,$expectedKey]) {
        if (!workspace_trip_invoice_field_allowed($numberKey,'view',$table['id']) ||
            !workspace_trip_invoice_field_allowed($amountKey,'view',$table['id'])) continue;
        foreach ($trips as $trip) {
            if (!$trip['done']) continue;
            $v=$trip['values'];
            $number=trim($v[$numberKey]??'');
            $actual=workspace_trip_amount_minor($v[$amountKey]??null);
            $expected=workspace_trip_amount_minor($v[$expectedKey]??null);
            if ($number==='' && $actual===null && ($expected===null || $expected===0)) continue;
            $delta=$expected===null || $actual===null ? null : $actual-$expected;
            $key=match(true) {
                $number==='' || $actual===null=>'missing',
                $delta===null=>'noReference',
                $delta===0=>'matched',
                default=>'different',
            };
            $amounts=[$expected,$actual,$delta];
            $result[$key]['money'][]=$amounts;
            $result[$key]['rows'][]=[workspace_analytics_trip_link($trip),$v['H']??null,$v['B']??null,$label,
                workspace_analytics_drill($number!=='' ? $number : 'Номер не внесён',
                    ['report'=>'trip','trip'=>(string)$trip['id'],'view'=>'invoice','side'=>$numberKey]),
                ...array_map('workspace_analytics_money',$amounts)];
        }
    }
    return $result;
}

function workspace_analytics_terminal_items(array $table,array $trip): array {
    $fields=array_fill_keys(['DC','BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true);
    $projection=vitrine_data([$trip['row']],$trip['archive'],$fields,$table,false,true);
    $items=$projection['rows'][0]['terminalItems']??[];
    $labels=['Хранение'=>['BF'],'Обработка'=>['BK'],'Таможенный досмотр'=>['BJ'],
        'Дополнительные услуги'=>WORKSPACE_TRIP_SERVICE_EXTRAS_FIELDS];
    $rows=[];
    $grossTotals=['client'=>0,'terminal'=>0];
    foreach ($labels as $label=>$keys) {
        $columns=array_fill_keys($keys,true);
        $row=[$label];
        foreach (['client','terminal'] as $side) {
            $amounts=array_filter(array_intersect_key($items[$side]??[],$columns),static fn($amount): bool=>$amount!==null);
            if (!$amounts) {
                $row[]=null;
                continue;
            }
            // Allocate any rounding kopeck across the groups so the displayed amounts add to the net total.
            $last=workspace_analytics_terminal_net_minor($grossTotals[$side]);
            $grossTotals[$side]+=array_sum($amounts);
            $row[]=workspace_analytics_money(workspace_analytics_terminal_net_minor($grossTotals[$side])-$last);
        }
        $rows[]=$row;
    }
    return workspace_analytics_table('Начисления',['Статья','Клиенту','Терминалу'],$rows,
        'Суммы без НДС.',[1,2],['Итого по услугам',workspace_analytics_money($trip['amounts']['DC']),
            workspace_analytics_money($trip['amounts']['DD'])]);
}

function workspace_analytics_invoice_groups(bool $terminal): array {
    $keys=$terminal ? ['terminal'] : ['transport','idle'];
    return array_intersect_key(WORKSPACE_TRIP_INVOICE_GROUPS,array_flip($keys));
}

function workspace_analytics_trip_settlements(array $table,array $trip,bool $terminal): array {
    $rows=[];
    $margin=null;
    $v=$trip['values'];
    $labels=['transport'=>['Перевозка · клиенту','Перевозка · от перевозчика'],
        'terminal'=>['ТО · клиенту','ТО · от терминала'],
        'idle'=>['Простой · клиенту','Простой · от контрагента']];
    foreach (workspace_analytics_invoice_groups($terminal) as $group=>$sides) {
        $invoiced=[];
        foreach ($sides as $party=>$fields) {
            $viewNumber=workspace_trip_invoice_field_allowed($fields['number'],'view',$table['id']);
            $viewAmount=workspace_trip_invoice_field_allowed($fields['amount'],'view',$table['id']);
            if (!$viewNumber && !$viewAmount) continue;
            $number=$viewNumber ? ($v[$fields['number']]??null) : null;
            $actual=$viewAmount ? workspace_trip_amount_minor($v[$fields['amount']]??null) : null;
            $expected=workspace_trip_amount_minor($v[$fields['expected']??'']??null);
            $delta=$actual===null || $expected===null ? null : $actual-$expected;
            $invoiced[$party]=$actual;
            $rows[]=[$labels[$group][$party==='client' ? 0 : 1],$number,
                ...array_map('workspace_analytics_money',[$expected,$actual,$delta])];
        }
        if ($group==='terminal' && isset($invoiced['client'],$invoiced['provider'])) {
            $margin=workspace_analytics_terminal_net_minor($invoiced['client'])-
                workspace_analytics_terminal_net_minor($invoiced['provider']);
        }
    }
    $note=WORKSPACE_ANALYTICS_INVOICE_NOTE;
    if (!$terminal) $note.=' Для маржи по счетам требуются данные о НДС в каждом счёте.';
    $footer=$terminal ? ['Итого · маржа по счетам без НДС','','',workspace_analytics_money($margin),''] : [];
    return workspace_analytics_table('Счета по рейсу',['Услуга / сторона','Номер счёта','Расчёт','По счёту','Отклонение'],
        $rows,$note,[2,3,4],$footer)
        +['emptyMessage'=>'Для этого рейса нет доступных счетов.'];
}

function workspace_analytics_unload_address(array $row): string {
    $addresses=array_map(static fn(array $point): string=>
        ($point['redirected'] ? 'ПЕРАДР ' : '').$point['address'],$row['tripUnloadPoints']??[]);
    return $addresses ? implode(', ',$addresses) : trim(workspace_string($row['values']['K']??''));
}

function workspace_analytics_trip_detail(array $table,array $trip,string $view,?string $side,?array $exception,?string $cardView,
    bool $terminal,bool $scoped=false): array {
    $mainView=$terminal ? 'terminal' : 'main';
    $sections=[$mainView=>$terminal ? 'terminal-expenses' : '', 'settlements'=>'counterparty-settlements'];
    if ($scoped && (!in_array($view,$terminal ? ['','terminal'] : [''],true) ||
        $side!==null || ($cardView!==null && !isset($sections[$cardView])))) {
        throw new ApiError('analytics_access','Нет доступа к этому разделу карточки рейса.',403);
    }
    if ($cardView===($terminal ? 'main' : 'terminal')) $cardView=null;
    $views=[];
    foreach ($sections as $key=>$tripView) {
        if (workspace_role_matrix_can(workspace_role_matrix_trip_view($tripView))) $views[$key]=WORKSPACE_TRIP_VIEW_LABELS[$tripView];
    }
    if ($cardView!==null && !array_key_exists($cardView,$sections)) {
        throw new ApiError('analytics_trip_view','Раздел карточки рейса не найден.',404);
    }
    if (!$views || ($cardView!==null && !isset($views[$cardView]))) {
        throw new ApiError('forbidden','Раздел карточки рейса недоступен для вашей роли.',403);
    }
    $preferred=$cardView??($view==='invoice' ? 'settlements' : $mainView);
    $active=isset($views[$preferred]) ? $preferred : array_key_first($views);
    $v=$trip['values']; $a=$trip['amounts'];
    $labels=['A'=>'Статус','B'=>'Клиент','E'=>'Постановка','K'=>'Точки выгрузки','H'=>'Контейнер','S'=>'Перевозчик'];
    if ($active==='main') $labels+=['AL'=>'Менеджер','AM'=>'Логист'];
    $rows=[['День загрузки',workspace_analytics_date($trip['date'])]];
    if ($trip['sourceDate']!==$trip['date']) {
        $rows[]=['Дата рейса в F',$trip['sourceDate']===null ? ($v['F']??null) : workspace_analytics_date($trip['sourceDate'])];
    }
    foreach ($labels as $key=>$label) {
        if ($key==='K') {
            $unload=vitrine_data([$trip['row']],$trip['archive'],['K'=>true],$table,false);
            if (in_array('K',array_column($unload['columns'],'letter'),true)) {
                $rows[]=[$label,['text'=>workspace_analytics_unload_address($unload['rows'][0]??[]),'wrap'=>true]];
            }
        } else {
            $rows[]=[$label,$v[$key]??null];
        }
    }
    $footer=['Итого',''];
    $note='Суммы без НДС.';
    if ($active==='main' && $view==='exception' && $exception!==null) {
        $rows[]=['Доход перевозки',workspace_analytics_money($a['X'])];
        $rows[]=['Допустимый расход',workspace_analytics_money($exception['limit'])];
        $rows[]=['Фактический расход',workspace_analytics_money($a['Y'])];
        $rows[]=['Минимальная маржа',workspace_analytics_money($exception['minimum'])];
        $rows[]=['Фактическая маржа',workspace_analytics_money($trip['freight'])];
        $footer=['Итого · до порога',workspace_analytics_money($exception['gap'])];
        $rows[]=['Редакция правила',$exception['ruleDate']===null ? null : workspace_analytics_date($exception['ruleDate'])];
    } elseif ($active==='settlements' && $view==='invoice' && $cardView===null) {
        foreach (workspace_analytics_invoice_groups($terminal) as $group=>$sides) {
            if ($group==='idle') continue;
            foreach ($sides as $fields) {
                if ($fields['number']!==$side) continue;
                $actual=workspace_trip_amount_minor($v[$fields['amount']]??null);
                $expected=workspace_trip_amount_minor($v[$fields['expected']??'']??null);
                $rows[]=[WORKSPACE_TRIP_INVOICE_NUMBERS[$fields['number']],$v[$fields['number']]??null];
                $rows[]=['Расчётная сумма',workspace_analytics_money($expected)];
                $rows[]=['Сумма по счёту',workspace_analytics_money($actual)];
                $footer=['Итого · разница',workspace_analytics_money($expected===null || $actual===null ? null : $actual-$expected)];
            }
        }
        $note=WORKSPACE_ANALYTICS_INVOICE_NOTE;
    } elseif ($active==='main') {
        foreach (['X'=>'Доход перевозки','Y'=>'Расход перевозки'] as $key=>$label) {
            $rows[]=[$label,workspace_analytics_money($a[$key])];
        }
        $footer=['Итого · маржа перевозки',workspace_analytics_money($trip['freight'])];
    } elseif ($active==='terminal') {
        $rows[]=['Начислено клиенту за ТО',workspace_analytics_money($a['DC'])];
        $rows[]=['Расходы на ТО',workspace_analytics_money($a['DD'])];
        $footer=['Итого · маржа ТО',workspace_analytics_money($trip['terminal'])];
    } elseif ($active==='settlements') {
        $note='';
    }
    if ($active==='main' && !empty($trip['expenseVatPending'])) $note.=' НДС расхода ожидает подтверждения.';
    $detail=workspace_analytics_table('Рейс №'.$trip['row'],['Поле','Значение'],$rows,$note,[],$footer);
    if ($active==='terminal') $detail['appendix']=workspace_analytics_terminal_items($table,$trip);
    if ($active==='settlements') $detail['appendix']=workspace_analytics_trip_settlements($table,$trip,$terminal);
    if ($views) $detail+=['tripViews'=>$views,'activeTripView'=>$active];
    return $detail;
}

const WORKSPACE_ANALYTICS_DEPARTMENTS=[
    'Отдел менеджеров'=>['manager','directory_senior_manager'],
    'Отдел логистики'=>['logist','directory_senior_logist'],
    'Диспетчеры'=>['dispatcher'],
    'Международные перевозки'=>[WORKSPACE_INTERNATIONAL_SENIOR_MANAGER],
    'Руководство'=>['head','directory_analytics'],
    'Администрирование'=>['admin','superadmin'],
];
const WORKSPACE_ANALYTICS_ACTIVITY_FIELDS=['totalSeconds','readingSeconds','activeSeconds','operations'];

function workspace_analytics_department(array $roles): string {
    if (in_array('dispatcher',$roles,true)) return 'Диспетчеры';
    $groups=[];
    foreach (WORKSPACE_ANALYTICS_DEPARTMENTS as $group=>$codes) {
        if (array_intersect($codes,$roles)) $groups[]=$group;
    }
    return $groups ? implode(' / ',$groups) : 'Отдел не назначен';
}

function workspace_analytics_activity_ids(string $value): array {
    $ids=array_filter(array_map('trim',explode(',',$value)),static fn(string $id): bool=>ctype_digit($id) && (int)$id>0);
    return array_values(array_unique(array_map('intval',$ids)));
}

function workspace_analytics_activity_accounts(array $people,array $excluded,array $merged): array {
    $merged=array_diff($merged,$excluded);
    $combined=$merged ? min($merged) : null;
    $accounts=[];
    foreach ($people as $person) {
        $id=(int)$person['userId'];
        if (in_array($id,$excluded,true)) continue;
        $key=in_array($id,$merged,true) ? $combined : $id;
        if (!isset($accounts[$key])) {
            $accounts[$key]=array_replace($person,['userId'=>$key,'sourceIds'=>[$id]]);
            continue;
        }
        $accounts[$key]['sourceIds'][]=$id;
        foreach (WORKSPACE_ANALYTICS_ACTIVITY_FIELDS as $field) $accounts[$key][$field]+=$person[$field];
    }
    return array_values($accounts);
}

function workspace_analytics_activity_hours(array $ids,DateTimeImmutable $from,DateTimeImmutable $to,int $since): array {
    $result=[];
    foreach ($ids as $id) {
        foreach (workspace_activity_hour_details([$id],$from,$to,$since) as $hour) {
            $key=$hour['hour'];
            if (!isset($result[$key])) {
                $result[$key]=$hour;
                continue;
            }
            $result[$key]['firstSecond']=min($result[$key]['firstSecond'],$hour['firstSecond']);
            $result[$key]['lastSecond']=max($result[$key]['lastSecond'],$hour['lastSecond']);
            $result[$key]['readingSeconds']+=$hour['readingSeconds'];
            $result[$key]['activeSeconds']+=$hour['activeSeconds'];
        }
    }
    ksort($result);
    return array_values($result);
}

function workspace_analytics_activity_rows(array $people,?string $department=null): array {
    $rows=[];
    foreach ($people as $person) {
        $id=(string)$person['userId'];
        $query=$department===null ? ['primary'=>$id] : ['primary'=>$department,'secondary'=>$id];
        $row=[workspace_analytics_drill($person['name'],$query)];
        foreach (WORKSPACE_ANALYTICS_ACTIVITY_FIELDS as $field) $row[]=$person[$field];
        $rows[]=$row;
    }
    return $rows;
}

function workspace_analytics_activity_groups(array $groups,string $note,string $title='Время работы сотрудников'): array {
    $rows=[];
    $rowGroups=[];
    foreach ($groups as $department=>$people) {
        $members=workspace_analytics_activity_rows($people);
        $rows=array_merge($rows,$members);
        $rowGroups[]=['title'=>$department,'count'=>count($members),
            'footer'=>['Итого · сотрудников: '.count($members),
                ...array_map(static fn(int $index): int=>array_sum(array_column($members,$index)),[1,2,3,4])]];
    }
    $detail=workspace_analytics_activity_table($title,['Сотрудник'],$rows,$note,1,
        totalLabel:'Общий итог · сотрудников: '.count($rows));
    return $detail+['rowGroups'=>$rowGroups];
}

function workspace_analytics_activity_page_groups(array $groups,int $offset,int $size): array {
    $result=[];
    $start=0;
    foreach ($groups as $group) {
        $end=$start+$group['count'];
        $visible=min($end,$offset+$size)-max($start,$offset);
        if ($visible>0) {
            $group['count']=$visible;
            if ($end>$offset+$size) unset($group['footer']);
            $result[]=$group;
        }
        $start=$end;
    }
    return $result;
}

function workspace_analytics_activity_table(string $title,array $leading,array $rows,string $note,int $numericStart,
    bool $operations=true,bool $hasCoverage=true,string $totalLabel='Итого'): array {
    $headers=[...$leading,'Всего в ЛК','Просмотр','Активно'];
    if ($operations) $headers[]='Операций';
    $numeric=range($numericStart,count($headers)-1);
    $footer=[$totalLabel,...array_fill(1,$numericStart-1,'')];
    foreach ($numeric as $index) {
        $footer[]=$hasCoverage ? array_sum(array_column($rows,$index)) : null;
    }
    $table=workspace_analytics_table($title,$headers,$rows,$note,$numeric,$footer);
    $table['durationColumns']=range(count($leading),count($leading)+2);
    return $table;
}

// Read each source once for the whole interval. Activity collection started
// after Moscow switched to UTC+3. Use the same bit precedence as workspace_activity_summary.
function workspace_analytics_activity_days(DateTimeImmutable $from,DateTimeImmutable $until,?array $ids=null): array {
    $days=[];
    if ($ids===[]) return $days;
    $filter=$ids===null ? '' : ' AND user_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
    $minutes=wquery('SELECT FLOOR((minute_start+10800)/86400) day_number,user_id,
            SUM(BIT_COUNT(active_mask)) active_seconds,SUM(BIT_COUNT(reading_mask & ~active_mask)) reading_seconds
        FROM workspace_activity_minutes WHERE minute_start>=? AND minute_start<?'.$filter.' GROUP BY day_number,user_id',
        [$from->getTimestamp(),$until->getTimestamp(),...($ids??[])]);
    foreach ($minutes as $row) {
        $key=gmdate('Y-m-d',(int)$row['day_number']*86400);
        $id=(int)$row['user_id'];
        $reading=(int)$row['reading_seconds'];
        $active=(int)$row['active_seconds'];
        $days[$key][$id]=['userId'=>$id,'readingSeconds'=>$reading,'activeSeconds'=>$active,
            'totalSeconds'=>$reading+$active,'operations'=>0];
    }
    $operations=wquery('SELECT work_date,user_id,SUM(operations) operations FROM workspace_activity_operation_days
        WHERE work_date>=? AND work_date<?'.$filter.' GROUP BY work_date,user_id',
        [$from->format('Y-m-d'),$until->format('Y-m-d'),...($ids??[])]);
    foreach ($operations as $row) {
        $key=$row['work_date'];
        $id=(int)$row['user_id'];
        $days[$key][$id]??=['userId'=>$id,'readingSeconds'=>0,'activeSeconds'=>0,'totalSeconds'=>0];
        $days[$key][$id]['operations']=(int)$row['operations'];
    }
    return $days;
}

function workspace_analytics_activity_week(DateTimeImmutable $start,DateTimeImmutable $end,int $since,array $excluded,array $merged,
    bool $weekly=true): array {
    $today=workspace_trip_today();
    $rows=[];
    $activeAccounts=[];
    $hasCoverage=false;
    $todayKey=$today->format('Y-m-d');
    $days=$since>0 && $since<$end->modify('+1 day')->getTimestamp() && $start<=$today
        ? workspace_analytics_activity_days($start,min($today,$end)->modify('+1 day')) : [];
    for ($day=$start;$day<=$end;$day=$tomorrow) {
        $tomorrow=$day->modify('+1 day');
        $key=$day->format('Y-m-d');
        $link=workspace_analytics_day_cell($day,$todayKey,['activityDate'=>$key]);
        if ($day>$today || $since===0 || $tomorrow->getTimestamp()<=$since) {
            $rows[]=[$link,null,null,null,null,null];
            continue;
        }
        $hasCoverage=true;
        $people=workspace_analytics_activity_accounts($days[$key]??[],$excluded,$merged);
        $active=0;
        foreach ($people as $person) {
            if ($person['totalSeconds']===0 && $person['operations']===0) continue;
            ++$active;
            $activeAccounts[$person['userId']]=true;
        }
        $rows[]=[$link,$active,...array_map(static fn(string $field): int=>array_sum(array_column($people,$field)),
            WORKSPACE_ANALYTICS_ACTIVITY_FIELDS)];
    }
    $label=$start->format('d.m.Y').' – '.$end->format('d.m.Y');
    $detail=workspace_analytics_activity_table('Работа в ЛК по дням',['День, МСК','Активные'],$rows,'',1,
        hasCoverage:$hasCoverage,totalLabel:$weekly ? 'Итого за неделю' : 'Итого за период');
    $detail['footer'][1]=$hasCoverage ? count($activeAccounts) : null;
    return ['total'=>$detail['footer'][2],'label'=>$label,'detail'=>$detail];
}

function workspace_analytics_activity_employee(array $person,DateTimeImmutable $from,DateTimeImmutable $to,int $since,
    string $period,?string $hourDay,array $selection,string $note): array {
    $ids=$person['sourceIds'];
    if ($hourDay!==null) {
        $from=new DateTimeImmutable($hourDay,workspace_activity_moscow());
        $to=$from->modify('+1 day');
    }
    $rows=[];
    if ($period==='day' || $hourDay!==null) {
        $hours=workspace_analytics_activity_hours($ids,$from,$to,$since);
        $zone=workspace_activity_moscow();
        foreach ($hours as $hour) {
            $first=(new DateTimeImmutable('@'.$hour['firstSecond']))->setTimezone($zone)->format('H:i:s');
            $last=(new DateTimeImmutable('@'.$hour['lastSecond']))->setTimezone($zone)->format('H:i:s');
            $rows[]=[substr($hour['hour'],11,5),$first,$last,$hour['activeSeconds']+$hour['readingSeconds'],
                $hour['readingSeconds'],$hour['activeSeconds']];
        }
        return workspace_analytics_activity_table($person['name'].' · '.workspace_analytics_date($from->format('Y-m-d')),
            ['Час, МСК','Первая отметка','Последняя отметка'],$rows,$note,3,false);
    }
    $today=workspace_trip_today();
    $daily=workspace_analytics_activity_days($from,min($to,$today->modify('+1 day')),$ids);
    $todayKey=$today->format('Y-m-d');
    for ($day=$from;$day<$to;$day=$day->modify('+1 day')) {
        $key=$day->format('Y-m-d');
        if ($day>$today || $day->modify('+1 day')->getTimestamp()<=$since) {
            $rows[]=[workspace_analytics_day_cell($day,$todayKey,null),null,null,null,null];
            continue;
        }
        $records=$daily[$key]??[];
        $rows[]=[workspace_analytics_day_cell($day,$todayKey,$selection+['activityHourDay'=>$key]),
            ...array_map(static fn(string $field): int=>array_sum(array_column($records,$field)),WORKSPACE_ANALYTICS_ACTIVITY_FIELDS)];
    }
    return workspace_analytics_activity_table($person['name'].' · По дням',['День, МСК'],$rows,$note,1);
}

function workspace_analytics_activity(string $date,string $period,?string $primary,?string $secondary,bool $details,
    string $scope='employees',?string $hourDay=null,?DateTimeImmutable $end=null): array {
    $today=workspace_trip_today()->format('Y-m-d');
    $day=new DateTimeImmutable($date,workspace_activity_moscow());
    if ($period==='week' && $end===null) [$day,$end]=workspace_analytics_week($day);
    $sinceDay=$day;
    $untilDay=$period==='day' ? $day : ($end??$day);
    $since=workspace_activity_since();
    $config=runtime_config();
    $excluded=workspace_analytics_activity_ids($config['OWNER_ANALYTICS_ACTIVITY_EXCLUDED_IDS']??'');
    $merged=workspace_analytics_activity_ids($config['OWNER_ANALYTICS_ACTIVITY_MERGED_IDS']??'');
    if ($details && $scope==='employees' && $primary===null && $period!=='day') {
        return workspace_analytics_activity_week($sinceDay,$untilDay,$since,$excluded,$merged,$period==='week');
    }
    $leading=$scope==='departments' ? ['Отдел','Пользователей'] : ['Сотрудник'];
    $label=$sinceDay->format('d.m.Y').($period!=='day' ? ' – '.$untilDay->format('d.m.Y') : '');
    $title=$period==='day' ? 'Сотрудники · '.workspace_trip_date_group_label($date) : 'Время работы сотрудников';
    $result=['total'=>null,'label'=>$label];
    if ($sinceDay->format('Y-m-d')>$today || $untilDay->format('Y-m-d')<WORKSPACE_ANALYTICS_FIRST_DATE) {
        if ($details) $result['detail']=workspace_analytics_activity_table($title,$leading,[],
            $label.' · МСК · Сбор за выбранный период ещё не начался.',1,hasCoverage:false);
        return $result;
    }
    $from=$sinceDay;
    $to=$untilDay->modify('+1 day');
    $summary=workspace_activity_summary($day,$from,$to,$since,perAccount:true);
    $people=workspace_analytics_activity_accounts($summary['employees'],$excluded,$merged);
    $result['total']=$summary['hasCoverage'] ? array_sum(array_column($people,'totalSeconds')) : null;
    if (!$details) return $result;

    if (!$summary['hasCoverage']) {
        $message=$summary['startedAt'] ? 'Выбранный период предшествует началу сбора данных.' : 'Сбор времени ещё не начат.';
        return $result+['detail'=>workspace_analytics_activity_table($title,$leading,[],
            $label.' · МСК · '.$message,1,hasCoverage:false)];
    }
    $note=$label.' · МСК';
    if ($summary['startedAt'] && substr($summary['startedAt'],0,10)>=$summary['from']) {
        $note.=' · Сбор начат '.workspace_analytics_date(substr($summary['startedAt'],0,10));
    }
    $groups=[];
    $roles=[];
    foreach (wquery('SELECT ur.user_id,r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id ORDER BY r.id')->fetchAll() as $row) {
        $roles[(int)$row['user_id']][]=$row['code'];
    }
    foreach ($people as $person) {
        $personRoles=[];
        foreach ($person['sourceIds'] as $id) array_push($personRoles,...($roles[$id]??[]));
        $department=workspace_analytics_department($personRoles);
        $groups[$department][]=$person;
    }
    $order=array_flip(array_keys(WORKSPACE_ANALYTICS_DEPARTMENTS));
    uksort($groups,static fn(string $a,string $b): int=>
        [$order[explode(' / ',$a,2)[0]]??count($order),$a]
        <=>[$order[explode(' / ',$b,2)[0]]??count($order),$b]);
    if ($scope==='departments' && $primary===null) {
        $rows=[];
        foreach ($groups as $name=>$members) {
            $rows[]=[workspace_analytics_drill($name,['primary'=>$name]),count($members),
                ...array_map(static fn(string $field): int=>array_sum(array_column($members,$field)),WORKSPACE_ANALYTICS_ACTIVITY_FIELDS)];
        }
        $detail=workspace_analytics_activity_table('Время работы по отделам',$leading,$rows,$note,1);
    } elseif ($scope==='employees' && $primary===null) {
        $detail=workspace_analytics_activity_groups($groups,$note,$title);
    } elseif ($scope==='departments' && $secondary===null) {
        $rows=workspace_analytics_activity_rows($groups[$primary]??[],$primary);
        $detail=workspace_analytics_activity_table($primary,['Сотрудник'],$rows,$note,1,
            totalLabel:'Итого · сотрудников: '.count($rows));
    } else {
        $members=$scope==='employees' ? $people : ($groups[$primary]??[]);
        $id=$scope==='employees' ? $primary : $secondary;
        $person=array_column($members,null,'userId')[$id]??null;
        if (!$person && is_string($id) && ctype_digit($id)) {
            foreach ($members as $candidate) {
                if (in_array((int)$id,$candidate['sourceIds'],true)) {
                    $person=$candidate;
                    break;
                }
            }
        }
        if (!$person) throw new ApiError('analytics_employee','Сотрудник не найден в выбранном периоде.',404);
        if ($hourDay!==null && ($period==='day' || $hourDay<$from->format('Y-m-d') || $hourDay>=$to->format('Y-m-d') ||
            $hourDay>$today)) {
            throw new ApiError('analytics_activity_day','Выберите день активности в пределах периода.',422);
        }
        $selection=$scope==='employees' ? ['primary'=>$primary] : ['primary'=>$primary,'secondary'=>$secondary];
        $detail=workspace_analytics_activity_employee($person,$from,$to,$since,$period,$hourDay,$selection,$note);
    }
    return $result+['detail'=>$detail];
}

function workspace_analytics_selection(array $query,string $key): ?string {
    $value=$query[$key]??null;
    return is_string($value) && mb_strlen($value)<=512 ? $value : null;
}

function workspace_analytics_operations(array $trips,string $filter,bool $terminal,bool $weekly=true): array {
    if ($terminal) {
        $options=['storage'=>'Начислено хранение'];
        $trips=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['amounts']['BF']>0));
        return workspace_analytics_trip_table($options['storage'],$trips,'terminal')+['options'=>$options,'selectedOption'=>'storage'];
    }
    $options=['all'=>$weekly ? 'Все рейсы недели' : 'Все рейсы периода',
        'upcoming'=>$weekly ? 'Рейсы недели' : 'Рейсы периода','slot'=>'Слот пуст или запрошен',
        'carrier'=>'Без перевозчика'];
    if (!isset($options[$filter])) $filter='upcoming';
    $trips=array_values(array_filter($trips,static fn(array $trip): bool=>$filter==='all' || !$trip['archive'] && match($filter) {
        'slot'=>!$trip['done'] && in_array(vitrine_status_key($trip['values']['C']??''),['','слот?','слот ?'],true),
        'carrier'=>!$trip['done'] && trim($trip['values']['S']??'')==='',
        default=>true,
    }));
    return workspace_analytics_trip_table($options[$filter],$trips,'operations')+['options'=>$options,'selectedOption'=>$filter];
}

function workspace_analytics_period_for_report(array $query,DateTimeImmutable $today,?string $initial,?string $firstDay,
    array $requested): array {
    // When leaving an earlier-starting report, preserve its visible dates as an explicit range.
    if (in_array($requested['analyticsPeriod'],['month','twoMonths','quarter'],true)
        && ($firstDay===null || substr($requested['from'],0,7)<substr($firstDay,0,7))
        && ($query['analyticsTo']??null)===$requested['to'] && workspace_analytics_valid_date($query['analyticsFrom']??null)
        && $query['analyticsFrom']>=$requested['from'] && $query['analyticsFrom']<=$requested['to']) {
        $query['analyticsPeriod']='custom';
        $query['date']=$query['analyticsFrom'];
    }
    return workspace_analytics_period($query,$today,$initial,$firstDay);
}

function workspace_analytics_report(array $query): array {
    $selected=workspace_analytics_selection($query,'report')??'summary';
    if (!isset(WORKSPACE_ANALYTICS_REPORTS[$selected])) throw new ApiError('analytics_report','Отчёт не найден.',404);
    $transferKey=$selected==='trip' ? ($query['transfer']??null) : null;
    $requestsTransfers=$selected==='logist-transfers' || $transferKey!==null;
    $transfersEnabled=workspace_analytics_logist_transfers_enabled();
    if ($requestsTransfers && !$transfersEnabled) {
        throw new ApiError('analytics_report','Раздел скрыт.',404);
    }
    $terminal=$selected!=='receivables' && (($query['direction']??null)==='terminal' || $selected==='terminals');
    if ($terminal && $selected==='logists') {
        $selected='managers';
        unset($query['primary'],$query['secondary'],$query['page']);
    }
    $direction=$terminal ? 'terminal' : 'freight';
    $access=workspace_analytics_access_scope();
    $scoped=$access!==null;
    $accessReport=$selected==='trip' ? (workspace_analytics_selection($query,'sourceReport')??'') : $selected;
    workspace_analytics_require_tab($access,$direction,$accessReport);
    $showDiadocReviews=!$terminal && !$scoped && workspace_analytics_diadoc_workflow_available();
    if ($selected==='diadoc-discrepancies' && !$showDiadocReviews) {
        throw new ApiError('analytics_report','Отчёт не найден.',404);
    }
    $terminalReports=['summary','clients','terminals','managers','trip'];
    $terminalStorage=$selected==='operations' && ($query['filter']??null)==='storage';
    if ($terminal && ($requestsTransfers || (!$terminalStorage && !in_array($selected,$terminalReports,true)))) {
        throw new ApiError('analytics_report','Отчёт не найден.',404);
    }
    $now=workspace_trip_today();
    $today=$now->format('Y-m-d');
    $initial=runtime_config()['OWNER_ANALYTICS_FIRST_WEEK']??null;
    if (!is_string($initial)) $initial=null;
    if (($query['analyticsPeriod']??null)==='day') throw new ApiError('analytics_period','Выберите период отчёта.',422);
    $requested=workspace_analytics_period($query,$now,$initial);
    $table=workspace_table('vyvoz');
    $canSeeTransfers=!$scoped && $transfersEnabled && workspace_role_matrix_can('journal.history')
        && workspace_history_field_visible(['table_slug'=>$table['slug'],'table_id'=>$table['id']],'AM');
    if ($requestsTransfers && !$canSeeTransfers) {
        throw new ApiError('forbidden','История переназначений недоступна для вашей роли.',403);
    }
    $diadocInvoice=null;
    if ($selected==='diadoc-discrepancies' && array_key_exists('primary',$query)) {
        $diadocInvoice=filter_var($query['primary'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($diadocInvoice===false) throw new ApiError('analytics_invoice','Выберите счёт из отчёта.',422);
    }
    $canSeeExpenseAttempts=!$scoped && workspace_role_matrix_can('journal.history')
        && workspace_can('field','Y','view',$table['id']);
    if ($selected==='expense-attempts' && !$canSeeExpenseAttempts) {
        throw new ApiError('forbidden','История подбора ставки недоступна для вашей роли.',403);
    }
    $tripId = $selected === 'trip' ? workspace_analytics_selection($query,'trip') : null;
    $diagnosticRequest = class_exists(DiagnosticsRequest::class, false) ? DiagnosticsRequest::$active : null;
    ['trips'=>$periodTrips,'firstLoadingDay'=>$firstLoadingDay,'latestLoadingDay'=>$latestLoadingDay,'missingTripReason'=>$missingTripReason]
        = workspace_analytics_trip_source($table,$requested['from'],$requested['to'],diagnosticTripId:$diagnosticRequest === null ? null : $tripId);
    // Apply availability only after the normal visibility and cancellation checks.
    // The source already excludes trips before the first eligible loading day.
    if ($selected==='diadoc-discrepancies') {
        // Documents are selected by transfer time, independently of visible trips.
        // Do not search or expose historical, potentially hidden, invoice lines here.
        $firstLoadingDay=WORKSPACE_ANALYTICS_FIRST_LOADING_DAY;
    } elseif ($selected==='activity') {
        workspace_activity_require_report();
        $since=workspace_activity_since();
        $firstLoadingDay=$since>0 ? (new DateTimeImmutable('@'.$since))->setTimezone(workspace_activity_moscow())->format('Y-m-d') : null;
    }
    if ($firstLoadingDay!==null && $firstLoadingDay>$today) $firstLoadingDay=null;
    $period=workspace_analytics_period_for_report($query,$now,$initial,$firstLoadingDay,$requested);
    $weekly=$period['analyticsPeriod']==='week';
    $activityPeriod=$selected==='activity' && ($query['activityPeriod']??null)==='day' ? 'day' : $period['analyticsPeriod'];
    ['date'=>$date,'from'=>$from,'to'=>$to]=$period;
    $panelRequest=($query['panel']??null)==='1';
    $diadocReviews=$showDiadocReviews && (!$panelRequest || $selected==='diadoc-discrepancies')
        ? workspace_analytics_diadoc_reviews(
            workspace_analytics_diadoc_workflow_rows($from,$to,$table,$diadocInvoice),
            $today,$table,$diadocInvoice,includeDetail:$selected==='diadoc-discrepancies',weekly:$weekly) : null;
    $start=new DateTimeImmutable($from,workspace_activity_moscow());
    $end=new DateTimeImmutable($to,workspace_activity_moscow());
    $loadingDay=$query['loadingDay']??null;
    if ($loadingDay!==null && (!is_string($loadingDay) || workspace_margin_calendar_date($loadingDay)!==$loadingDay ||
        $loadingDay<$from || $loadingDay>$to)) {
        throw new ApiError('analytics_loading_day','Выберите день загрузки в пределах периода.',422);
    }
    $freightTrips=workspace_analytics_freight_trips($periodTrips);
    $trips=$terminal ? workspace_analytics_terminal_trips($periodTrips) : $freightTrips;
    $done=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['done']));
    $incomplete=array_values(array_filter($periodTrips,static fn(array $trip): bool=>$trip['freight']===null));
    $totals=workspace_analytics_totals($trips);
    $exceptions=$scoped ? [] : workspace_analytics_exceptions($table,$periodTrips);
    $todayExceptions=count(array_filter($exceptions,static fn(array $trip): bool=>$trip['lastEdit']!==null
        && workspace_analytics_event_time($trip['lastEdit']['created_at'])->format('Y-m-d')===$today));
    $todayCounts=['exceptions'=>$todayExceptions];
    $primary=workspace_analytics_selection($query,'primary');
    $secondary=workspace_analytics_selection($query,'secondary');
    $scope=workspace_analytics_selection($query,'activityScope');
    $activityScope=$scope==='departments' || ($scope===null && $primary!==null && !ctype_digit($primary))
        ? 'departments' : 'employees';
    $activityDay=workspace_analytics_selection($query,'activityDay');
    $activityDate=$activityPeriod==='day' ? min($to,max($date,$from)) : $from;
    $activitySelection=$query['activityDate']??null;
    $activityHourDay=workspace_analytics_selection($query,'activityHourDay');
    if ($selected==='activity') {
        if ($activitySelection!==null) {
            if (!is_string($activitySelection) || workspace_margin_calendar_date($activitySelection)!==$activitySelection ||
                $activitySelection<$from || $activitySelection>$to) {
                throw new ApiError('analytics_activity_day','Выберите день активности в пределах периода.',422);
            }
            $activityDate=$activitySelection;
            $activityPeriod='day';
        } elseif ($activityDay!==null) {
            if (!$weekly || !preg_match('/^[1-7]$/D',$activityDay)) throw new ApiError('analytics_activity_day','Выберите день недели.',422);
            $activityDate=$start->modify('+'.((int)$activityDay-1).' days')->format('Y-m-d');
            $activityPeriod='day';
        }
        if ($activityHourDay!==null && workspace_margin_calendar_date($activityHourDay)!==$activityHourDay) {
            throw new ApiError('analytics_activity_day','Выберите действительный день активности.',422);
        }
    }
    $choices=[...WORKSPACE_ANALYTICS_REPORTS];
    unset($choices['trip']);
    if (!$canSeeTransfers) unset($choices['logist-transfers']);
    if (!$showDiadocReviews) unset($choices['diadoc-discrepancies']);
    if (!$canSeeExpenseAttempts) unset($choices['expense-attempts']);
    if ($terminal) $choices=array_intersect_key($choices,array_flip([...$terminalReports,'activity','receivables']));
    else unset($choices['terminals']);
    if ($scoped) unset($choices['receivables']);
    if (!workspace_can('field','S','view',$table['id'])) {
        unset($choices['carriers']);
        if ($selected==='carriers') workspace_require('field','S','view',$table['id']);
    }
    $gaps=array_filter(array_column($exceptions,'gap'),static fn($gap): bool=>$gap!==null);
    [$income,$cost,$margin]=workspace_analytics_scope_money($totals,$terminal);
    $cards=[
        'completed'=>[count($done),'По дню загрузки'],
        'income'=>[$income,'Без НДС'],
        'cost'=>[$cost,'Без НДС'],
        'margin'=>[$margin,$terminal ? workspace_analytics_rate($totals['terminal'],$totals['terminalIncome'])
            : workspace_analytics_rate($totals['margin'],$totals['income'])],
        'exceptions'=>[count($exceptions),$gaps ? 'До порога '.workspace_analytics_money(array_sum($gaps)) : null],
    ];
    if ($diadocReviews!==null && !$panelRequest) {
        $cards['diadoc-discrepancies']=[$diadocReviews['count'],null];
        $todayCounts['diadoc-discrepancies']=$diadocReviews['todayCount'];
    }
    $activity=null;
    if ($scoped || !workspace_activity_can_report()) {
        unset($choices['activity']);
        if ($selected==='activity') workspace_activity_require_report();
    } elseif (!$terminal) {
        $activity=workspace_analytics_activity($activityDate,$activityPeriod,$primary,$secondary,$selected==='activity',
            $activityScope,$activityHourDay,$end);
        $cards['activity']=[null,$activity['label'].' · МСК'];
    }
    $dimensions=$terminal ? ['clients'=>'B','managers'=>'AL'] : ['clients'=>'B','managers'=>'AL','logists'=>'AM'];
    foreach ($dimensions as $report=>$letter) {
        $cards[$report]=[count(array_diff_key(workspace_analytics_groups($trips,$letter),[''=>true])),
            $report==='clients' ? count($trips).' рейсов за период' : null];
    }
    if ($terminal) $cards['terminals']=[count(workspace_analytics_groups($trips,'E')),null];
    if ($scoped) {
        $choices=array_intersect_key($choices,array_fill_keys($access[$direction],true));
        $cards=$todayCounts=[];
    }
    $filter=workspace_analytics_selection($query,'filter');
    if ($selected==='receivables') {
        require_once __DIR__.'/WorkspaceAnalyticsReceivables.php';
        $detail=workspace_receivables_table($query);
    } elseif ($selected==='invoices') {
        $invoices=workspace_analytics_invoices($table,$freightTrips);
        if (!isset($invoices[$filter??''])) $filter='different';
        $detail=workspace_analytics_table(WORKSPACE_ANALYTICS_INVOICE_FILTERS[$filter],
            ['Рейс','Контейнер','Клиент','Сторона','Счёт','Расчёт','По счёту','Разница'],$invoices[$filter]['rows'],
            WORKSPACE_ANALYTICS_INVOICE_NOTE.' Разница рассчитана как сумма по счёту минус расчётная сумма.',[5,6,7],
            ['Итого · позиций: '.count($invoices[$filter]['rows']),'','','','',...workspace_analytics_money_totals($invoices[$filter]['money'],3)]);
        $options=[];
        foreach (WORKSPACE_ANALYTICS_INVOICE_FILTERS as $key=>$label) $options[$key]=$label.' ('.count($invoices[$key]['rows']).')';
        $detail+=['options'=>$options,'selectedOption'=>$filter];
    } elseif ($selected==='trip') {
        $id=$tripId;
        $trip=array_column($terminal || $scoped ? $trips : $periodTrips,null,'id')[$id]??null;
        $transfer=null;
        if ($transferKey!==null) {
            $eventId=filter_var($transferKey,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $transfer=$eventId ? (workspace_analytics_logist_transfers($table,$start,$end,$eventId)[0]??null) : null;
            if (!$transfer || $transfer['record_id']===null || (string)$transfer['record_id']!==$id) {
                throw new ApiError('analytics_transfer','Переназначение не найдено в выбранном периоде.',404);
            }
            if (!$trip) {
                $trip=workspace_analytics_trip_source($table,$from,$to,(int)$transfer['record_id'])['trips'][0]??null;
            }
        }
        if (!$trip || ($loadingDay!==null && $trip['date']!==$loadingDay)) {
            $diagnosticRequest?->setFailureReason($trip ? 'trip_outside_period' : $missingTripReason);
            throw new ApiError('analytics_trip','Рейс не найден в выбранном периоде.',404);
        }
        $exception=array_column($exceptions,null,'id')[$tripId]??null;
        $detail=workspace_analytics_trip_detail($table,$trip,workspace_analytics_selection($query,'view')??'',
            workspace_analytics_selection($query,'side'),$exception,workspace_analytics_selection($query,'cardView'),$terminal,$scoped);
        if ($transfer!==null) {
            $detail['note']=workspace_analytics_transfer_time($transfer).' МСК · '.$transfer['actor_name'].' · '
                .$transfer['previous_logist'].' → '.$transfer['new_logist'];
        }
    } elseif ($selected==='logist-transfers' && $primary!==null) {
        $eventId=filter_var($primary,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $event=$eventId ? (workspace_analytics_logist_transfers($table,$start,$end,$eventId)[0]??null) : null;
        if (!$event) throw new ApiError('analytics_transfer','Переназначение не найдено в выбранном периоде.',404);
        $detail=workspace_analytics_logist_transfer_detail($event);
    } else {
        $detail=match($selected) {
            'summary'=>workspace_analytics_summary($start,$end,$trips,$totals,$loadingDay,$terminal,$weekly),
            'completed'=>workspace_analytics_trip_table('Сданные рейсы',$done),
            'income','cost','margin'=>workspace_analytics_trip_table(WORKSPACE_ANALYTICS_REPORTS[$selected],$trips,$selected),
            'incomplete'=>workspace_analytics_trip_table('Рейсы с неполным расчётом',$incomplete,'incomplete'),
            'operations'=>workspace_analytics_operations($terminal ? $trips : $periodTrips,$filter??'upcoming',$terminal,$weekly),
            'exceptions'=>workspace_analytics_exception_table($exceptions,$today),
            'diadoc-discrepancies'=>$diadocReviews['detail'],
            'expense-attempts'=>workspace_analytics_expense_attempts($table,$periodTrips,$primary,$today,$weekly),
            'activity'=>$activity['detail'],
            'carriers'=>workspace_analytics_carriers($trips,$primary,$weekly),
            'logist-transfers'=>workspace_analytics_logist_transfer_table(workspace_analytics_logist_transfers($table,$start,$end)),
            default=>workspace_analytics_business_table($selected,$trips,$primary,$secondary,$terminal,$table),
        };
    }
    if ($canSeeExpenseAttempts) {
        [$count,$todayAttempts]=$detail['expenseAttemptCounts']
            ?? workspace_analytics_expense_attempt_counts(array_column($periodTrips,'id'),$today);
        $cards['expense-attempts']=[$count,null];
        $todayCounts['expense-attempts']=$todayAttempts;
    }
    if (!$terminal && in_array($selected,['summary','incomplete'],true)) {
        $pendingTrips=$loadingDay===null ? $periodTrips
            : array_filter($periodTrips,static fn(array $trip): bool=>$trip['date']===$loadingDay);
        $detail['note']=trim(($detail['note']??'').' '.workspace_analytics_pending_expense_vat_note($pendingTrips));
    }
    if (!$detail['rows']) {
        if ($terminal) $detail['emptyMessage']??='В выборке нет рейсов с ненулевой маржой ТО.';
        elseif (in_array($selected,['summary','clients','carriers','managers','logists'],true)) {
            $detail['emptyMessage']??='В выборке нет рейсов с обеими ставками перевозки.';
        }
    }
    $detail['count']=count($detail['rows']);
    $pageSize=50;
    $page=filter_var($query['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
    $detail['pages']=max(1,(int)ceil($detail['count']/$pageSize));
    $detail['page']=min($page,$detail['pages']);
    $offset=($detail['page']-1)*$pageSize;
    $detail['rows']=array_slice($detail['rows'],$offset,$pageSize);
    if (isset($detail['rowGroups'])) {
        $detail['rowGroups']=workspace_analytics_activity_page_groups($detail['rowGroups'],$offset,$pageSize);
    }
    $detail=workspace_analytics_add_column_layout($detail,$direction,$accessReport!=='' ? $accessReport : $selected);
    return $period+[
        'labels'=>$choices,'selected'=>$selected,'cards'=>$cards,'todayCounts'=>$todayCounts,'detail'=>$detail,
        'accessibleReports'=>$access,
        'sharing'=>workspace_analytics_sharing_controls($direction,$selected)]
        +($scoped ? [] : ['latestDate'=>WORKSPACE_ANALYTICS_LAST_DATE,'latestLoadingDay'=>$latestLoadingDay,
            'activityScope'=>$activityScope,'activityDay'=>$activityDay,'tripCount'=>count($trips),'activitySeconds'=>$activity['total']??null]);
}
