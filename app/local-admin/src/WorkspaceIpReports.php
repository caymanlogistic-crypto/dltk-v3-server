<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationIpReports.php';
require_once __DIR__.'/WorkspaceTripMargin.php';

const WORKSPACE_IP_RENT_FIRST_MONTH='2026-10';
const WORKSPACE_IP_REPORT_CACHE_SECONDS=15;
const WORKSPACE_IP_EXPENSE_INVOICES_PANEL_WIDTH=684;
const WORKSPACE_IP_RENT_INVOICES_PANEL_WIDTH=608;
const WORKSPACE_IP_RENT_AMOUNTS=['issued_amount','paid_amount','balance','waiting_amount','overdue_amount','review_amount'];
const WORKSPACE_IP_REPORTS=[
    'vacant-areas'=>'Свободные площади',
    'variable-expenses'=>'Переменные расходы',
    'monthly-rent-invoices'=>'Счета за аренду',
];
const WORKSPACE_IP_EXPENSE_REPORTS=['variable-expenses-part-one','variable-expenses-part-two'];
const WORKSPACE_IP_REPORT_COLUMN_WEIGHTS=[
    'vacant-areas'=>['objects'=>[10,12,6,9,24,21,14,9]],
    'variable-expenses'=>[
        'months'=>[16,21,21,21,21],
        'divider'=>[100],
        'summary'=>[49,17,17,17],
        'payments'=>[49,17,17,17],
        'invoices'=>[23,6,12,17,10,10,12,10],
    ],
    'monthly-rent-invoices'=>[
        'months'=>[13,10,11,11,13,11,11],
        'divider'=>[100],
        'month-issuance'=>[70,30],
        'month-payments'=>[70,30],
        'month-invoices'=>[15,14,24,16,17,14],
        'invoices'=>[10,11,11,9,14,15,15,13,9,10,12,11,11,8],
        'review'=>[10,12,22,12,44],
    ],
];

function workspace_ip_report_invoices_by_tenant(array $rows,string $statusField,string $paidStatus): array {
    $name=static fn(array $row): string=>str_replace('ё','е',mb_strtolower(trim((string)($row['tenant']??'')),'UTF-8'));
    usort($rows,static function(array $left,array $right) use ($statusField,$paidStatus,$name): int {
        $paymentOrder=(($left[$statusField]??null)===$paidStatus)<=>(($right[$statusField]??null)===$paidStatus);
        if ($paymentOrder!==0) return $paymentOrder;

        $leftName=$name($left);
        $rightName=$name($right);
        return (($leftName==='')<=>($rightName==='')) ?: strcmp($leftName,$rightName);
    });
    return $rows;
}

function workspace_ip_reports_request(string $suffix=''): array {
    [$keys,$version]=workspace_ip_reports_connection();
    return integration_ip_reports_get($keys,$suffix,$version!==0);
}

function workspace_ip_reports_connection(): array {
    require_once __DIR__.'/Integrations.php';
    $settings=integrations_read()[INTEGRATION_IP_REPORTS_PROVIDER];
    if ($settings['version']!==0) {
        if (!$settings['enabled']) throw new ApiError('ip_reports_disabled','Интеграция ИП Яковлев приостановлена.',503);
        return [$settings['keys'],$settings['version']];
    }
    $config=runtime_config();
    $keys=['apiUrl'=>rtrim($config['IP_REPORTS_API_URL']??'','/'),'token'=>$config['IP_REPORTS_API_TOKEN']??''];
    if ($keys['apiUrl']==='' || $keys['token']==='') {
        throw new ApiError('ip_reports_unconfigured','Подключение к отчётам ИП ещё не настроено.',503);
    }
    return [$keys,0];
}

function workspace_ip_retired_expense_url(array $query): ?string {
    if (!in_array($query['report']??null,WORKSPACE_IP_EXPENSE_REPORTS,true)) return null;
    $summary=['report'=>'variable-expenses'];
    if (workspace_ip_report_is_month($query['month']??null)) $summary['month']=$query['month'];
    return '/ip-reports?'.http_build_query($summary);
}

function workspace_ip_reports_page(array $query,?callable $read=null,bool $verifyCatalog=false): array {
    $read??=$verifyCatalog ? static fn(string $suffix=''): array=>workspace_ip_reports_request($suffix)
        : 'workspace_ip_reports_request';
    $report=$query['report']??array_key_first(WORKSPACE_IP_REPORTS);
    $month=$query['month']??null;
    if (!is_string($report) || !isset(WORKSPACE_IP_REPORTS[$report])) {
        throw new ApiError('ip_report_not_found','Отчёт не найден.',404);
    }
    $rent=$report==='monthly-rent-invoices';
    $expense=$report==='variable-expenses';
    if (!$rent && $month!==null && (!$expense || !workspace_ip_report_is_month($month))) {
        throw new ApiError('ip_report_month','Выберите доступный месяц.',422);
    }
    if (!$rent && (isset($query['from']) || isset($query['to']))) {
        throw new ApiError('ip_report_period','Укажите месяцы начала и конца периода.',422);
    }

    $monthSummaries=[];
    try {
        $definition=$verifyCatalog ? workspace_ip_report_definition($read(),$report) : null;
        if ($rent) return ['report'=>$report,'data'=>workspace_ip_rent_all_months($read)];
        $months=[];
        if ($expense) {
            $month??=$definition['parameters']['month']['default']??null;
            [$data,$applied]=workspace_ip_expense_result($read,$month);
            $month=$applied['month'];
            if (array_key_exists('available_months',$data)) {
                $months=$data['available_months'];
            } else {
                $definition??=workspace_ip_report_definition($read(),$report);
                $months=$definition['parameters']['month']['values']??null;
            }
            if (!workspace_ip_report_months_valid($months,$month)) {
                throw new IntegrationServiceError('response','Источник не предоставил расчётные месяцы.');
            }
            foreach ($months as $availableMonth) {
                if ($verifyCatalog || ($query['view']??null)==='month' || isset($monthSummaries[$availableMonth])) continue;
                $monthData=$availableMonth===$month ? $data : workspace_ip_expense_result($read,$availableMonth)[0];
                $monthSummaries[$availableMonth]=['totals'=>$monthData['totals'],'collections'=>$monthData['collections'],
                    'notes'=>workspace_ip_report_source_notes($monthData['missing_sources'])];
            }
            ksort($monthSummaries);
        } else {
            $data=workspace_ip_report_data($read,$report,[]);
        }
    } catch (IntegrationServiceError $error) {
        $message=match ($error->kind) {
            'credentials'=>'Источник отклонил доступ к отчёту ИП.',
            'configuration'=>'Проверьте серверное подключение к отчётам ИП.',
            default=>'Источник отчётов ИП временно недоступен. Обновите страницу позднее.',
        };
        throw new ApiError('ip_report_unavailable',$message,503);
    }

    return compact('report','month','months','data','monthSummaries');
}

function workspace_ip_report_is_month(mixed $value): bool {
    return is_string($value) && preg_match('/^(?!0000)[0-9]{4}-(0[1-9]|1[0-2])$/D',$value)===1;
}

function workspace_ip_report_months_valid(mixed $months,string $month): bool {
    if (!is_array($months) || !array_is_list($months) || !in_array($month,$months,true)) return false;
    foreach ($months as $availableMonth) if (!workspace_ip_report_is_month($availableMonth)) return false;
    return true;
}

function workspace_ip_report_definition(array $catalog,string $report): array {
    if (($catalog['api_version']??null)!==1 || !is_array($catalog['reports']??null)
        || !array_is_list($catalog['reports'])) throw new IntegrationServiceError('response','Некорректный каталог отчётов.');
    foreach ($catalog['reports'] as $entry) {
        if (!is_array($entry) || !is_string($entry['id']??null)) {
            throw new IntegrationServiceError('response','Некорректная запись каталога отчётов.');
        }
    }
    $reports=array_column($catalog['reports'],null,'id');
    if (!isset($reports[$report])) throw new ApiError('ip_report_unlisted','Источник пока не предоставил этот отчёт.',503);
    if (($reports[$report]['schema_version']??null)!==1) {
        throw new IntegrationServiceError('response','Неподдерживаемая версия отчёта.');
    }
    return $reports[$report];
}

function workspace_ip_expense_result(callable $read,?string $month): array {
    $parameters=$month===null ? [] : ['month'=>$month];
    $parameters['amount_basis']='net';
    try {
        return workspace_ip_report_result($read,'variable-expenses',$parameters);
    } catch (IntegrationServiceError $error) {
        if ($month!==null && $error->httpStatus===422) {
            throw new ApiError('ip_report_month','Отчёт за этот месяц пока недоступен.',422);
        }
        throw $error;
    }
}

function workspace_ip_report_data(callable $read,string $report,array $parameters): array {
    return workspace_ip_report_result($read,$report,$parameters)[0];
}

function workspace_ip_report_result(callable $read,string $report,array $parameters): array {
    $sourceBasis=match ($report) {
        'vacant-areas'=>'legacy',
        'monthly-rent-invoices'=>'onec',
        default=>'erp',
    };
    $parameters['source_basis']=$sourceBasis;
    $suffix='/'.$report.'?'.http_build_query($parameters);
    $cache=null;
    $response=null;
    if ($read==='workspace_ip_reports_request') {
        [$keys,$version]=workspace_ip_reports_connection();
        [$url,$token]=integration_ip_reports_credentials($keys,$version!==0);
        $slot=$parameters['month']??$parameters['from']??'default';
        $path=private_dir().'/ip-report-'.$report.'-'.$slot.'.json';
        $sourceKey=hash('sha256',implode("\0",[$url,$token,$version]));
        $bypass=str_contains(strtolower($_SERVER['HTTP_CACHE_CONTROL']??''),'no-cache');
        $cached=$bypass ? null : workspace_ip_report_cached_entry($path,$sourceKey,$suffix);
        if (!$bypass && $report==='variable-expenses' && isset($parameters['month'])) {
            $defaultPath=private_dir().'/ip-report-variable-expenses-default.json';
            $defaultSuffix='/'.$report.'?'.http_build_query(array_diff_key($parameters,['month'=>true]));
            $default=workspace_ip_report_cached_entry($defaultPath,$sourceKey,$defaultSuffix);
            if (($default['response']['parameters']['month']??null)===$parameters['month']
                && ($cached===null || $default['at']>$cached['at'])) $cached=$default;
        }
        $response=$cached['response']??null;
        if ($response===null) {
            $cache=['path'=>$path,'source'=>$sourceKey,'suffix'=>$suffix,'at'=>microtime(true)];
            $response=integration_ip_reports_get($keys,$suffix,$version!==0);
        }
    }
    $response??=$read($suffix);
    $data=$response['data']??null;
    $applied=$response['parameters']??[];
    $missingSources=$data['missing_sources']??($sourceBasis==='legacy' ? [] : null);
    $month=$applied['month']??null;
    $validMonth=$report==='variable-expenses' && !isset($parameters['month'])
        ? workspace_ip_report_is_month($month) : $month===($parameters['month']??null);
    if (($response['api_version']??null)!==1 || ($response['schema_version']??null)!==1
        || ($response['report_id']??null)!==$report || !is_array($applied)
        || !$validMonth
        || !is_array($data) || ($data['currency']??null)!=='RUB'
        || (workspace_ip_report_date($data['as_of']??null)==='—'
            && !(array_key_exists('as_of',$data) && $data['as_of']===null && ($data['invoices_complete']??null)===false))
        || ($applied['source_basis']??null)!==$sourceBasis || ($data['source_basis']??'legacy')!==$sourceBasis
        || !is_array($missingSources) || !array_is_list($missingSources)
        || count(array_filter($missingSources,'is_string'))!==count($missingSources)
        || !is_array($data['rows']??null) || !array_is_list($data['rows']) || !is_array($data['totals']??null)
        || count(array_filter($data['rows'],'is_array'))!==count($data['rows'])
        || !workspace_ip_report_details_valid($report,$data)) {
        throw new IntegrationServiceError('response','Некорректный ответ отчёта.');
    }
    if ($report==='monthly-rent-invoices' && (($applied['from']??null)!==$parameters['from']
        || ($applied['to']??null)!==$parameters['to'] || !workspace_ip_rent_months_in_period($data,$parameters['from'],$parameters['to']))) {
        throw new IntegrationServiceError('response','Некорректные месяцы в ответе отчёта.');
    }
    if (isset($parameters['amount_basis']) && (($applied['amount_basis']??null)!==$parameters['amount_basis']
        || ($data['amount_basis']??null)!==$parameters['amount_basis'])) {
        throw new IntegrationServiceError('response','Источник не предоставил суммы без НДС.');
    }
    if ($cache!==null && ($report!=='variable-expenses'
        || workspace_ip_report_months_valid($data['available_months']??null,$month))) {
        workspace_ip_report_store_response($cache,$response);
    }
    return [$data,$applied];
}

function workspace_ip_report_cached_entry(string $path,string $source,string $suffix): ?array {
    $raw=@file_get_contents($path,false,null,0,2097152);
    $entry=is_string($raw) ? json_decode($raw,true) : null;
    $at=$entry['at']??null;
    $now=microtime(true);
    if ((!is_int($at) && !is_float($at)) || $at>$now || $now-$at>=WORKSPACE_IP_REPORT_CACHE_SECONDS
        || ($entry['source']??null)!==$source || ($entry['suffix']??null)!==$suffix) return null;
    return is_array($entry['response']??null) ? $entry : null;
}

function workspace_ip_report_store_response(array $cache,array $response): void {
    $path=$cache['path'];
    unset($cache['path']);
    try {
        integrations_write_private($path,json_encode($cache+['response'=>$response],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    } catch (ApiError|JsonException) {
        // A failed cache write does not affect a successful upstream response.
    }
}

function workspace_ip_rent_all_months(callable $read,?DateTimeImmutable $now=null): array {
    $timezone=new DateTimeZone('Europe/Moscow');
    $now=($now??new DateTimeImmutable('now',$timezone))->setTimezone($timezone);
    $first=new DateTimeImmutable(WORKSPACE_IP_RENT_FIRST_MONTH.'-01',$timezone);
    $last=max($first,$now->modify('first day of next month')->setTime(0,0));
    $parts=[];
    for ($from=$first;$from<=$last;$from=$to->modify('+1 month')) {
        $to=min($last,$from->modify('+23 months'));
        $parts[]=workspace_ip_report_data($read,'monthly-rent-invoices',[
            'from'=>$from->format('Y-m'),'to'=>$to->format('Y-m'),'amount_basis'=>'net',
        ]);
    }
    return count($parts)===1 ? $parts[0] : workspace_ip_merge_rent_periods($parts);
}

function workspace_ip_merge_rent_periods(array $parts): array {
    $first=$parts[0];
    $months=$rows=$issues=$invoiceIds=$missing_sources=[];
    $invoices_complete=true;
    $amounts=array_fill_keys([...WORKSPACE_IP_RENT_AMOUNTS,'difference'],0);
    foreach ($parts as $part) {
        if ($part['as_of']!==$first['as_of'] || $part['coverage']!=$first['coverage']) {
            throw new IntegrationServiceError('response','Источники изменились во время загрузки отчёта.');
        }
        array_push($months,...$part['months']);
        $invoices_complete=$invoices_complete && $part['invoices_complete'];
        array_push($missing_sources,...$part['missing_sources']);
        foreach ($part['rows'] as $row) {
            if (!isset($row['invoice_id']) || (string)$row['invoice_id']==='') {
                throw new IntegrationServiceError('response','Отсутствует идентификатор счёта.');
            }
            $invoiceIds[$row['invoice_id']]=true;
            $rows[]=$row;
        }
        foreach ($part['issues'] as $issue) {
            $key=serialize([$issue['service_months'],$issue['invoice_number']??null,$issue['tenant']??null,$issue['reason']]);
            $issue['included']=$issue['included'] || ($issues[$key]['included']??false);
            $issues[$key]=$issue;
        }
        foreach ($amounts as $key=>&$amount) {
            $minor=workspace_trip_amount_minor($part['totals'][$key]);
            $amount=$amount===null || $minor===null ? null : $amount+$minor;
        }
        unset($amount);
    }
    $issues=array_values($issues);
    usort($issues,static fn(array $a,array $b): int =>
        [$a['service_months'][0]??'',$a['invoice_number']??'',$a['reason']]
        <=> [$b['service_months'][0]??'',$b['invoice_number']??'',$b['reason']]);
    $totals=array_map(static fn(?int $amount): ?string=>
        $amount===null ? null : workspace_ip_report_minor_decimal($amount),$amounts)+['distinct_invoice_count'=>$invoices_complete ? count($invoiceIds) : null];
    $missing_sources=array_values(array_unique($missing_sources));
    return compact('months','rows','issues','totals','missing_sources','invoices_complete')+$first;
}

function workspace_ip_report_columns_valid(array $row,array $fields): bool {
    foreach ($fields as $field) {
        if (isset($row[$field]) && !is_string($row[$field]) && !is_int($row[$field])) return false;
    }
    return true;
}

function workspace_ip_rent_report_valid(array $data): bool {
    $coverage=$data['coverage']??null;
    $issues=$data['issues']??null;
    $months=$data['months']??null;
    if (!is_bool($data['invoices_complete']??null) || !is_array($coverage) || !is_array($issues) || !array_is_list($issues)
        || !is_array($months) || !array_is_list($months)) return false;

    foreach (['invoices','bank','payments'] as $source) {
        if (!array_key_exists($source,$coverage)) return false;
        $window=$coverage[$source];
        if ($window!==null && (!is_array($window) || !workspace_ip_report_columns_valid($window,['finished_at'])
            || workspace_ip_report_date($window['first_date']??null)==='—'
            || workspace_ip_report_date($window['last_date']??null)==='—')) return false;
    }

    $amounts=WORKSPACE_IP_RENT_AMOUNTS;
    $counts=['issued_count','issued_before_month_count','settled_count','waiting_count','overdue_count','review_count'];
    foreach ($months as $month) {
        if (!is_array($month) || !workspace_ip_report_is_month($month['service_month']??null)
            || !workspace_ip_rent_summary_amounts_valid($month,$amounts)) return false;
        foreach ($counts as $key) {
            if (array_key_exists($key,$month) && $month[$key]===null && !$data['invoices_complete']) continue;
            if (!is_int($month[$key]??null) || $month[$key]<0) return false;
        }
    }
    $totalCount=$data['totals']['distinct_invoice_count']??null;
    if (!array_key_exists('distinct_invoice_count',$data['totals'])
        || ($totalCount===null ? $data['invoices_complete'] : (!is_int($totalCount) || $totalCount<0))
        || !workspace_ip_rent_summary_amounts_valid($data['totals'],$amounts)) return false;

    foreach ($data['rows'] as $row) {
        $withVat=$row['amounts_with_vat']??null;
        if (!is_array($withVat) || !workspace_ip_rent_amounts_valid($withVat,$amounts,$amounts)) return false;
        if (!workspace_ip_report_is_month($row['service_month']??null)
            || !workspace_ip_report_columns_valid($row,['invoice_id','invoice_number','contract_number','tenant'])
            || !in_array($row['status']??null,['settled','waiting','overdue','review'],true)
            || !in_array($row['payment_status']??null,['paid','unpaid','partial','unknown'],true)
            || !is_bool($row['issued_before_month']??null)
            || workspace_ip_report_date($row['invoice_date']??null)==='—'
            || (isset($row['due_date']) && workspace_ip_report_date($row['due_date'])==='—')
            || !workspace_ip_rent_amounts_valid($row,$amounts,$amounts)) return false;
    }
    foreach ($issues as $issue) {
        if (!is_array($issue) || !is_bool($issue['included']??null) || !is_string($issue['reason']??null)
            || !workspace_ip_report_columns_valid($issue,['invoice_number','tenant'])
            || !is_array($issue['service_months']??null) || !array_is_list($issue['service_months'])) return false;
        foreach ($issue['service_months'] as $month) {
            if (!workspace_ip_report_is_month($month)) return false;
        }
    }
    return true;
}

function workspace_ip_rent_summary_amounts_valid(array $summary,array $amounts): bool {
    $fields=[...$amounts,'difference'];
    return workspace_ip_rent_amounts_valid($summary,$fields,$fields);
}

function workspace_ip_rent_amounts_valid(array $row,array $fields,array $nullable=[]): bool {
    foreach ($fields as $key) {
        if (!array_key_exists($key,$row)) return false;
        $amount=$row[$key];
        if ($amount===null && in_array($key,$nullable,true)) continue;
        if (!is_string($amount) || preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/D',$amount)!==1) return false;
    }
    return true;
}

function workspace_ip_rent_months_in_period(array $data,string $from,string $to): bool {
    $seen=[];
    foreach ($data['months'] as $month) {
        $key=$month['service_month'];
        if ($key<$from || $key>$to || isset($seen[$key])) return false;
        $seen[$key]=true;
    }
    foreach ($data['rows'] as $row) {
        if (!isset($seen[$row['service_month']])) return false;
    }
    return true;
}

function workspace_ip_report_details_valid(string $report,array $data): bool {
    if ($report==='monthly-rent-invoices') return workspace_ip_rent_report_valid($data);
    if ($report==='vacant-areas') {
        $subtotals=$data['subtotals']??[];
        if (!is_array($subtotals) || !array_is_list($subtotals)) return false;
        $totalsFields=['type','type_label','count','with_area','with_rent','area_m2','previous_monthly_rent'];
        foreach ([$data['totals'],...$subtotals] as $subtotal) {
            if (!is_array($subtotal) || !workspace_ip_report_columns_valid($subtotal,$totalsFields)) return false;
        }
        foreach ($data['rows'] as $row) {
            if (!workspace_ip_report_columns_valid($row,['object','type_label','floor','area_m2','previous_monthly_rent',
                'previous_tenant','previous_start','previous_end','vacant_days'])) return false;
        }
        return true;
    }

    foreach (['suppliers','supplier_totals','collections','known','incomplete','bank_coverage'] as $section) {
        if (!is_array($data[$section]??[])) return false;
    }
    if (!is_bool($data['invoices_complete']??null)) return false;
    if (!workspace_ip_closing_documents_valid($data)) return false;
    if ($report==='variable-expenses') {
        $parts=$data['parts']??null;
        if (!is_array($parts) || !workspace_ip_expense_summary_valid($data)) return false;
        foreach (WORKSPACE_IP_EXPENSE_REPORTS as $part) {
            if (!is_array($parts[$part]??null) || !workspace_ip_expense_summary_valid($parts[$part])) return false;
        }
    }
    if (!workspace_ip_report_columns_valid($data,['overdue_business_days','payment_as_of'])
        || !workspace_ip_report_columns_valid($data['bank_coverage']??[],['first_date','last_date','finished_at'])) return false;
    $coverage=$data['coverage']??null;
    if (!is_array($coverage) || !array_key_exists('payments',$coverage)) return false;
    $paymentCoverage=$coverage['payments'];
    if ($paymentCoverage!==null && (!is_array($paymentCoverage)
        || workspace_ip_report_date($paymentCoverage['last_date']??null)==='—')) return false;
    $grossTotals=$data['totals']['amounts_with_vat']??[];
    if (!is_array($grossTotals) || !workspace_ip_report_columns_valid($grossTotals,['posted','paid','balance'])) return false;
    $supplierFields=['expected','received','missing','payable_missing','charged','adjustment','net','payable'];
    foreach (array_merge([$data['supplier_totals']??[]],array_values($data['suppliers']??[])) as $supplier) {
        if (!is_array($supplier) || !workspace_ip_report_columns_valid($supplier,$supplierFields)) return false;
    }
    foreach ($data['collections']??[] as $collection) {
        if (!is_array($collection)
            || !workspace_ip_report_columns_valid($collection,['invoice_count','amount','known_balance','unknown_balance_count'])) return false;
    }
    foreach (array_merge(array_values($data['known']??[]),array_values($data['incomplete']??[])) as $count) {
        if ($count!==null && !is_int($count)) return false;
    }
    foreach ($data['rows'] as $row) {
        $invoice=$row['invoice']??[];
        $rooms=$row['rooms']??[];
        $gross=$row['amounts_with_vat']??[];
        if (!workspace_ip_report_columns_valid($row,['contract_number','tenant','reimbursable','to_bill','paid','balance','collection_status','overdue_from'])
            || !is_array($invoice) || !workspace_ip_report_columns_valid($invoice,['number','date','state','amount','vat','amount_before_vat'])
            || !is_array($rooms) || !array_is_list($rooms)
            || !is_array($gross) || !workspace_ip_report_columns_valid($gross,['paid','balance'])) return false;
        if (($invoice['state']??null)==='posted'
            && !in_array($row['payment_status']??null,['paid','unpaid','partial','unknown'],true)) return false;
        foreach ($rooms as $room) {
            if (!is_array($room) || !workspace_ip_report_columns_valid($room,['name'])) return false;
            $days=$room['rented_days']??[];
            if (!is_array($days) || !array_is_list($days)) return false;
            foreach ($days as $day) {
                if (!is_int($day) || $day<1 || $day>31) return false;
            }
        }
    }
    return true;
}

function workspace_ip_expense_summary_valid(array $data): bool {
    if (!is_array($data['totals']??null) || !is_array($data['collections']??null)
        || !is_array($data['closing_documents']??null) || !array_key_exists('invoice_count',$data)) return false;
    foreach (['paid','waiting','overdue'] as $status) {
        if (!is_array($data['collections'][$status]??null)
            || !workspace_ip_report_columns_valid($data['collections'][$status],['amount','invoice_count'])) return false;
    }
    return workspace_ip_report_columns_valid($data,['invoice_count'])
        && workspace_ip_report_columns_valid($data['totals'],['allocated_charges','reimbursable','noncompensated',
            'posted','paid','balance','without_compensation'])
        && workspace_ip_report_columns_valid($data['closing_documents'],['confirmed_count']);
}

function workspace_ip_closing_documents_valid(array $data): bool {
    $summary=$data['closing_documents']??null;
    if (!is_array($summary)) return false;
    $counts=array_fill_keys(['confirmed_count','realization_only_count','not_found_count','unknown_count','realizations_count','issued_invoices_count'],0);
    foreach ($counts as $key=>$unused) {
        if (!array_key_exists($key,$summary) || ($summary[$key]!==null && (!is_int($summary[$key]) || $summary[$key]<0))) return false;
    }
    $references=['realizations'=>[],'issued_invoices'=>[]];
    foreach ($data['rows'] as $row) {
        if (($row['invoice']['state']??null)!=='posted') continue;
        $documents=$row['closing_documents']??null;
        if (!is_array($documents) || !in_array($documents['status']??null,['confirmed','realization_only','not_found','unknown'],true)) return false;
        $counts[$documents['status'].'_count']++;
        foreach (['realizations','issued_invoices'] as $kind) {
            if (!is_array($documents[$kind]??null) || !array_is_list($documents[$kind])) return false;
            foreach ($documents[$kind] as $document) {
                if (!is_array($document) || !is_string($document['reference']??null) || $document['reference']===''
                    || !workspace_ip_report_columns_valid($document,['number','date','amount','vat'])
                    || workspace_ip_report_date($document['date']??null)==='—') return false;
                $references[$kind][$document['reference']]=true;
            }
        }
        if ($documents['status']==='confirmed' && (!$documents['realizations'] || !$documents['issued_invoices'])) return false;
    }
    foreach ($references as $kind=>$ids) $counts[$kind.'_count']=count($ids);
    foreach ($counts as $key=>$count) {
        if ($summary[$key]!==null && $summary[$key]!==$count) return false;
    }
    return true;
}

function workspace_ip_report_minor_decimal(int $minor): string {
    $absolute=abs($minor);
    return ($minor<0 ? '-' : '').intdiv($absolute,100).'.'.str_pad((string)($absolute%100),2,'0',STR_PAD_LEFT);
}

function workspace_ip_expense_amount_rows(array $column): array {
    $totals=$column['totals'];
    $collections=$column['collections'];
    $money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
    $moneyWithoutZero=static function(mixed $value) use ($money): string {
        $formatted=$money($value);
        return $formatted==='0 ₽' ? '—' : $formatted;
    };
    return [
        [
            'Всего расходов по расчёту'=>$money($totals['allocated_charges']??null),
            'К возмещению арендаторами по расчёту'=>$money($totals['reimbursable']??null),
            'Не компенсируемые'=>$moneyWithoutZero($totals['noncompensated']??null),
            'Сумма выставленных счетов'=>$money($totals['posted']??null),
        ],
        [
            'Поступило по счетам'=>$money($totals['paid']??null),
            'Остаток без просрочки'=>$money($collections['waiting']['amount']??null),
            'Просроченный остаток'=>$moneyWithoutZero($collections['overdue']['amount']??null),
            'Всего осталось оплатить'=>$money($totals['balance']??null),
        ],
    ];
}

function workspace_ip_report_source_notes(array $notes): array {
    return array_values(array_filter($notes,static fn(string $note): bool=>
        !str_starts_with($note,'Покрытие исходных дат счетов 1С начинается ')
        && !str_starts_with($note,'В документах счета 1С нет подтверждённой индивидуальной даты оплаты.')));
}

function workspace_ip_report_decimal(mixed $value,string $unit): string {
    if (!is_string($value) || !preg_match('/^(-?[0-9]+)(?:\.([0-9]+))?$/D',$value,$parts)) return '—';
    $whole=preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/',' ',$parts[1]);
    $fraction=rtrim($parts[2]??'','0');
    if ($unit==='₽' && $fraction!=='') $fraction=str_pad($fraction,2,'0');
    return $whole.($fraction==='' ? '' : ','.$fraction).' '.$unit;
}

function workspace_ip_report_date(mixed $value): string {
    return is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$value)
        ? implode('.',array_reverse(explode('-',$value))) : '—';
}
