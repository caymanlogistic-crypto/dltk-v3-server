<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIpReports.php';

$vacancy='vacant-areas';
$expenses='variable-expenses-part-one';
$expensesTwo='variable-expenses-part-two';
$expenseSummary='variable-expenses';
$catalog=['api_version'=>1,'reports'=>[
    ['id'=>$vacancy,'schema_version'=>1,'parameters'=>[]],
    ['id'=>$expenseSummary,'schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-10','2026-11']]]],
]];
$source=static function(string $suffix='') use ($catalog,$vacancy,$expenses,$expensesTwo,$expenseSummary): array {
    if ($suffix==='') return $catalog;
    [$path,$query]=array_pad(explode('?',$suffix,2),2,'');
    parse_str($query,$parameters);
    $report=substr($path,1);
    if (!in_array($report,[$vacancy,$expenseSummary],true)) throw new RuntimeException('Unexpected upstream route');
    if ($report===$vacancy) {
        if ($parameters!==['source_basis'=>'legacy']) throw new RuntimeException('Vacancy must request data from ERP');
        return ['api_version'=>1,'schema_version'=>1,'report_id'=>$report,'parameters'=>$parameters,
            'data'=>['currency'=>'RUB','as_of'=>'2026-12-12','rows'=>[['object'=>'Учебный офис']],'totals'=>['count'=>1]]];
    }
    if (($parameters['source_basis']??null)!=='erp') throw new RuntimeException('Expenses must request calculations from ERP');
    $parameters['month']??='2026-11';
    if (!in_array($parameters['month'],['2026-10','2026-11'],true)) throw new IntegrationServiceError('upstream','Unknown month',422);
    $summary=['invoice_count'=>0,'totals'=>[],'collections'=>['paid'=>[],'waiting'=>[],'overdue'=>[]],
        'closing_documents'=>array_fill_keys(['confirmed_count','realization_only_count','not_found_count','unknown_count','realizations_count','issued_invoices_count'],0)];
    return ['api_version'=>1,'schema_version'=>1,'report_id'=>$report,'parameters'=>$parameters,
        'data'=>['currency'=>'RUB','source_basis'=>'erp','missing_sources'=>[],'amount_basis'=>$parameters['amount_basis']??null,'as_of'=>'2026-12-12',
            'rows'=>[['previous_monthly_rent'=>null]],'coverage'=>['payments'=>null],'invoices_complete'=>true,
            'parts'=>[$expenses=>$summary,$expensesTwo=>$summary]]+$summary];
};
if (workspace_ip_retired_expense_url(['report'=>$expenses,'month'=>'2026-11','view'=>'calculation'])!==
        '/ip-reports?report=variable-expenses&month=2026-11'
    || workspace_ip_retired_expense_url(['report'=>$expensesTwo,'month'=>['invalid']])!=='/ip-reports?report=variable-expenses'
    || workspace_ip_retired_expense_url(['report'=>$expenseSummary])!==null) {
    throw new RuntimeException('Old part links must lead to the combined report');
}
$vacancyCalls=[];
$trackVacancy=static function(string $suffix='') use ($source,&$vacancyCalls): array {
    $vacancyCalls[]=$suffix;
    return $source($suffix);
};
$vacancyPage=workspace_ip_reports_page([],$trackVacancy);
if ($vacancyCalls!==['/vacant-areas?source_basis=legacy']) {
    throw new RuntimeException('Opening vacancies must request only the report');
}
$vacancyCalls=[];
workspace_ip_reports_page([],$trackVacancy,verifyCatalog:true);
if ($vacancyCalls!==['','/vacant-areas?source_basis=legacy']) {
    throw new RuntimeException('Connection diagnostics must still check the report catalogue');
}
if ($vacancyPage['report']!==$vacancy || $vacancyPage['data']['rows'][0]['object']!=='Учебный офис' ||
    workspace_ip_reports_page(['report'=>$expenseSummary],$source)['month']!=='2026-11' ||
    workspace_ip_reports_page(['report'=>$expenseSummary,'month'=>'2026-10'],$source)['data']['rows'][0]['previous_monthly_rent']!==null ||
    workspace_ip_reports_page(['report'=>$expenseSummary],$source)['data']['invoice_count']!==0) {
    throw new RuntimeException('Default report, published month and unknown data were not preserved');
}
foreach (['parameters','data'] as $location) {
    try {
        workspace_ip_reports_page(['report'=>$expenseSummary],static function(string $suffix='') use ($source,$location): array {
            $response=$source($suffix);
            if ($suffix!=='') unset($response[$location]['source_basis']);
            return $response;
        });
        throw new RuntimeException('An unconfirmed ERP source must not be shown');
    } catch (ApiError $error) {
        if ($error->httpStatus!==503) throw $error;
    }
}
foreach (['parameters','data'] as $location) {
    try {
        workspace_ip_reports_page([],static function(string $suffix='') use ($source,$location): array {
            $response=$source($suffix);
            if ($suffix!=='') $response[$location]['source_basis']='onec';
            return $response;
        });
        throw new RuntimeException('Vacancy must reject data from the unconfigured source');
    } catch (ApiError $error) {
        if ($error->httpStatus!==503) throw $error;
    }
}
foreach ([
    [['report'=>'unknown'],404],
    [['report'=>$expenses],404],
    [['report'=>$expensesTwo],404],
    [['report'=>$vacancy,'month'=>'2026-11'],422],
    [['report'=>$expenseSummary,'month'=>'2026-12'],422],
    [['report'=>$expenseSummary,'month'=>['2026-11']],422],
] as [$query,$status]) {
    try {
        workspace_ip_reports_page($query,$source);
        throw new RuntimeException('Unexpectedly accepted a report query');
    } catch (ApiError $error) {
        if ($error->httpStatus!==$status) throw $error;
    }
}
try {
    workspace_ip_reports_page([],static function(string $suffix='') use ($source): array {
        $data=$source($suffix);
        if ($suffix!=='') $data['schema_version']=2;
        return $data;
    });
    throw new RuntimeException('Unknown response contract accepted');
} catch (ApiError $error) {
    if ($error->httpStatus!==503) throw $error;
}
foreach ([
    [$vacancy,['subtotals'=>['bad']]],
    [$expenseSummary,['suppliers'=>'bad']],
    [$expenseSummary,['suppliers'=>['pik'=>'bad']]],
    [$expenseSummary,['supplier_totals'=>'bad']],
    [$expenseSummary,['collections'=>['review'=>'bad']]],
    [$expenseSummary,['incomplete'=>['paid'=>[]]]],
    [$expenseSummary,['rows'=>[['invoice'=>'bad']]]],
    [$expenseSummary,['rows'=>[['rooms'=>['bad']]]]],
    [$expenseSummary,['rows'=>[['rooms'=>[['name'=>'Комната','rented_days'=>'bad']]]]]],
    [$expenseSummary,['rows'=>[['rooms'=>[['name'=>'Комната','rented_days'=>[1,[]]]]]]]],
    [$expenseSummary,['parts'=>[$expenses=>[]]]],
] as [$report,$invalid]) {
    try {
        workspace_ip_reports_page(['report'=>$report],static function(string $suffix='') use ($source,$invalid): array {
            $response=$source($suffix);
            if ($suffix!=='') $response['data']=array_replace($response['data'],$invalid);
            return $response;
        });
        throw new RuntimeException('Unexpectedly accepted a malformed nested report value');
    } catch (ApiError $error) {
        if ($error->httpStatus!==503 || $error->publicCode!=='ip_report_unavailable') throw $error;
    }
}
$partial=workspace_ip_reports_page(['report'=>$expenseSummary],static function(string $suffix='') use ($source): array {
    $response=$source($suffix);
    if ($suffix!=='') $response['data']['rows']=[[
        'invoice'=>['number'=>null,'amount'=>null],
        'rooms'=>[['name'=>'Комната','rented_days'=>null]],
        'paid'=>null,
    ]];
    return $response;
});
if ($partial['data']['rows'][0]['invoice']!==['number'=>null,'amount'=>null]) {
    throw new RuntimeException('Unknown nested report values must be preserved');
}
$calls=[];
$oneRequest=static function(string $suffix='') use ($source,&$calls): array {
    $calls[]=$suffix;
    if ($suffix==='') throw new RuntimeException('The combined API already returns the available months');
    $reply=$source($suffix);
    $reply['data']['available_months']=['2026-11'];
    return $reply;
};
$fast=workspace_ip_reports_page(['report'=>$expenseSummary],$oneRequest);
if ($fast['month']!=='2026-11' || $fast['months']!==['2026-11']
    || array_keys($fast['monthSummaries'])!==['2026-11']
    || $calls!==['/variable-expenses?amount_basis=net&source_basis=erp']) {
    throw new RuntimeException('The ERP default and available months must come from the single report request');
}
$calls=[];
$twoMonths=static function(string $suffix) use ($oneRequest): array {
    $reply=$oneRequest($suffix);
    $reply['data']['available_months']=['2026-11','2026-10'];
    $reply['data']['totals']['posted']=$reply['parameters']['month']==='2026-10'?'100.00':'300.00';
    $reply['data']['collections']['overdue']['amount']='0.00';
    $reply['data']['missing_sources']=['В 1С не известен остаток оплаты.','Покрытие исходных дат счетов 1С начинается 2026-09-15.'];
    return $reply;
};
$monthlyExpenses=workspace_ip_reports_page(['report'=>$expenseSummary],$twoMonths);
if (array_keys($monthlyExpenses['monthSummaries'])!==['2026-10','2026-11']
    || $monthlyExpenses['monthSummaries']['2026-10']['totals']['posted']!=='100.00'
    || $monthlyExpenses['monthSummaries']['2026-11']['totals']['posted']!=='300.00'
    || $calls!==['/variable-expenses?amount_basis=net&source_basis=erp','/variable-expenses?month=2026-10&amount_basis=net&source_basis=erp']) {
    throw new RuntimeException('Each month must retain its totals and the default month must be fetched only once');
}
$calls=[];
$expenseDetail=workspace_ip_reports_page(['report'=>$expenseSummary,'month'=>'2026-10','view'=>'month'],$twoMonths);
if ($expenseDetail['month']!=='2026-10'|| $expenseDetail['monthSummaries']!==[]
    || $calls!==['/variable-expenses?month=2026-10&amount_basis=net&source_basis=erp']) {
    throw new RuntimeException('The full month detail must request only that month');
}
try {
    workspace_ip_reports_page(['report'=>$expenseSummary,'month'=>'2026-10'],static function(string $suffix) use ($oneRequest): array {
        $reply=$oneRequest($suffix);
        $reply['data']['available_months']=['2026-11'];
        return $reply;
    });
    throw new RuntimeException('Expected an invalid available month response');
} catch (ApiError $error) {
    if ($error->httpStatus!==503) throw $error;
}
if (workspace_ip_report_decimal(null,'₽')!=='—' || workspace_ip_report_decimal('0.00','₽')!=='0 ₽'
    || workspace_ip_report_decimal('1234567.20','₽')!=='1 234 567,20 ₽'
    || workspace_ip_report_decimal('-36.02','₽')!=='-36,02 ₽'
    || workspace_ip_report_decimal('25.1250','м²')!=='25,125 м²') {
    throw new RuntimeException('IP report formatting must preserve decimals and distinguish null from zero');
}

$rent='monthly-rent-invoices';
$rentCatalog=['api_version'=>1,'reports'=>[ ['id'=>$rent,'schema_version'=>1,'parameters'=>[
    'from'=>['default'=>'2026-09','format'=>'YYYY-MM'],'to'=>['default'=>'2027-01','format'=>'YYYY-MM'],
]] ]];
$rentAmounts=['issued_amount'=>'200.00','paid_amount'=>'100.00','balance'=>'100.00',
    'waiting_amount'=>'0.00','overdue_amount'=>'30.00','review_amount'=>'20.00'];
$rentMonth=['service_month'=>'2026-11','issued_count'=>1,'issued_before_month_count'=>1,
    'settled_count'=>0,'waiting_count'=>0,'overdue_count'=>1,'review_count'=>0,'difference'=>'0.00',...$rentAmounts];
$rentRow=[...$rentAmounts,'service_month'=>'2026-11','invoice_id'=>'demo-1','invoice_number'=>'ТЕСТ-1',
    'invoice_date'=>'2026-10-28','contract_number'=>'Т-12','tenant'=>'Учебный арендатор','paid_amount'=>null,
    'balance'=>null,'due_date'=>null,'status'=>'review','payment_status'=>'unknown','issued_before_month'=>true,
    'amounts_with_vat'=>array_replace($rentAmounts,['issued_amount'=>'210.00','paid_amount'=>null,'balance'=>null])];
$rentData=['currency'=>'RUB','amount_basis'=>'net','source_basis'=>'onec','invoices_complete'=>true,'missing_sources'=>[],'as_of'=>'2026-12-13','months'=>[$rentMonth],'rows'=>[$rentRow],
    'totals'=>['distinct_invoice_count'=>1,'difference'=>'0.00',...$rentAmounts],
    'coverage'=>['invoices'=>null,'bank'=>null,'payments'=>['first_date'=>'1900-01-01','last_date'=>'2026-12-13','finished_at'=>null]],
    'issues'=>[['service_months'=>[],'invoice_number'=>'ТЕСТ-2','tenant'=>null,'reason'=>'Не указан договор','included'=>false]]];
$rentCalls=[];
$rentSource=static function(string $suffix='') use (&$rentCalls,$rent,$rentCatalog,$rentData): array {
    $rentCalls[]=$suffix;
    if ($suffix==='') return $rentCatalog;
    [$path,$query]=explode('?',$suffix,2);
    if ($path!=='/'.$rent) throw new RuntimeException('Unexpected monthly rent endpoint');
    parse_str($query,$parameters);
    $rentData['months'][0]['service_month']=$parameters['from'];
    $rentData['rows'][0]['service_month']=$parameters['from'];
    $rentData['issues'][0]['included']=$parameters['from']!=='2026-10';
    return ['api_version'=>1,'schema_version'=>1,'report_id'=>$rent,'parameters'=>$parameters,'data'=>$rentData];
};
$rentReport=workspace_ip_reports_page(['report'=>$rent],$rentSource);
$legacy=workspace_ip_reports_page(['report'=>$rent,'month'=>'2026-12','from'=>'2026-09','to'=>'2027-01'],$rentSource);
$end=max('2026-10',(new DateTimeImmutable('first day of next month',new DateTimeZone('Europe/Moscow')))->format('Y-m'));
if ($end<='2028-09' && $rentCalls!==array_fill(0,2,'/'.$rent.'?from=2026-10&to='.$end.'&amount_basis=net&source_basis=onec')) {
    throw new RuntimeException('Monthly rent must load all months directly even from an old filtered URL');
}
if ($rentReport!==$legacy || $rentReport['data']['rows'][0]['paid_amount']!==null) {
    throw new RuntimeException('Monthly rent must preserve unknown amounts and ignore obsolete filters');
}
$rentCalls=[];
$combined=workspace_ip_rent_all_months($rentSource,new DateTimeImmutable('2028-09-10 12:00:00+03:00'));
if ($rentCalls!==['/'.$rent.'?from=2026-10&to=2028-09&amount_basis=net&source_basis=onec','/'.$rent.'?from=2028-10&to=2028-10&amount_basis=net&source_basis=onec']
    || $combined['totals']['issued_amount']!=='400.00' || $combined['totals']['distinct_invoice_count']!==1
    || array_column($combined['months'],'service_month')!==['2026-10','2028-10'] || array_column($combined['issues'],'included')!==[true]) {
    throw new RuntimeException('Monthly rent must merge consecutive API windows without counting an invoice or issue twice');
}
$missingVatRent=static function(string $suffix='') use ($rentSource): array {
    $response=$rentSource($suffix);
    if (str_contains($suffix,'from=2028-10')) {
        $missing=array_fill_keys(WORKSPACE_IP_RENT_AMOUNTS,null);
        $response['data']['rows'][0]=array_replace($response['data']['rows'][0],$missing,['balance'=>null]);
        $response['data']['months'][0]=array_replace($response['data']['months'][0],$missing,['difference'=>null]);
        $response['data']['totals']=array_replace($response['data']['totals'],$missing,['difference'=>null]);
    }
    return $response;
};
$missingVat=workspace_ip_rent_all_months($missingVatRent,new DateTimeImmutable('2028-09-10 12:00:00+03:00'));
if ($missingVat['totals']['issued_amount']!==null || $missingVat['totals']['difference']!==null
    || $missingVat['months'][0]['issued_amount']!=='200.00' || $missingVat['months'][1]['issued_amount']!==null) {
    throw new RuntimeException('An unconfirmed VAT amount must not appear as zero or a partial period total');
}
$unknownRentSource=static function(string $suffix='') use ($rentSource): array {
    $response=$rentSource($suffix);
    if ($suffix!=='') {
        $response['data']['months'][0]['balance']=null;
        $response['data']['months'][0]['difference']=null;
        $response['data']['totals']['balance']=null;
        $response['data']['totals']['difference']=null;
        $response['data']['missing_sources']=['В 1С не известен остаток оплаты.'];
    }
    return $response;
};
$unknownRent=workspace_ip_reports_page(['report'=>$rent],$unknownRentSource);
if ($unknownRent['data']['totals']['balance']!==null || $unknownRent['data']['months'][0]['issued_amount']!=='200.00'
    || $unknownRent['data']['missing_sources']!==['В 1С не известен остаток оплаты.']) {
    throw new RuntimeException('An unknown 1C balance must not conceal independently confirmed invoice amounts');
}
$independentAmounts=workspace_ip_reports_page(['report'=>$rent],static function(string $suffix='') use ($rentSource): array {
    $response=$rentSource($suffix);
    if ($suffix!=='') {
        $response['data']['months'][0]['issued_amount']=null;
        $response['data']['totals']['issued_amount']=null;
        $response['data']['totals']['difference']=null;
    }
    return $response;
});
if ($independentAmounts['data']['totals']['issued_amount']!==null
    || $independentAmounts['data']['totals']['paid_amount']!=='100.00') {
    throw new RuntimeException('Confirmed payments must remain visible with incomplete net invoice amounts');
}
$incompleteRent=workspace_ip_rent_all_months(static function(string $suffix='') use ($rentSource): array {
    $response=$rentSource($suffix);
    if (str_contains($suffix,'from=2028-10')) {
        $response['data']['invoices_complete']=false;
        $response['data']['missing_sources']=['Не завершена загрузка счетов 1С.'];
        $month=$response['data']['months'][0];
        $response['data']['months'][0]=array_replace(array_fill_keys(array_keys($month),null),['service_month'=>$month['service_month']]);
        $response['data']['totals']=array_fill_keys(array_keys($response['data']['totals']),null);
    }
    return $response;
},new DateTimeImmutable('2028-09-10 12:00:00+03:00'));
if ($incompleteRent['invoices_complete'] || $incompleteRent['totals']['distinct_invoice_count']!==null
    || $incompleteRent['totals']['issued_amount']!==null || $incompleteRent['months'][1]['issued_count']!==null) {
    throw new RuntimeException('A partially loaded 1C archive must not provide a complete total or false zero count');
}
$missingArchive=workspace_ip_reports_page(['report'=>$rent],static function(string $suffix='') use ($rentSource): array {
    $response=$rentSource($suffix);
    if ($suffix!=='') {
        $response['data']['as_of']=null;
        $response['data']['invoices_complete']=false;
        $response['data']['missing_sources']=['В 1С не загружены счета.'];
        $response['data']['rows']=[];
        $month=$response['data']['months'][0];
        $response['data']['months'][0]=array_replace(array_fill_keys(array_keys($month),null),['service_month'=>$month['service_month']]);
        $response['data']['totals']=array_fill_keys(array_keys($response['data']['totals']),null);
    }
    return $response;
});
if ($missingArchive['data']['as_of']!==null || $missingArchive['data']['totals']['distinct_invoice_count']!==null
    || !$missingArchive['data']['missing_sources']) {
    throw new RuntimeException('A missing archive must preserve its 1C source explanation and unknown totals');
}
foreach ([['amount_basis'=>'gross'],['source_basis'=>'erp'],['missing_sources'=>[[]]],['months'=>[$rentMonth,$rentMonth]],['rows'=>[['service_month'=>'2026-09']+$rentRow]],
    ['coverage'=>['bank'=>'invalid','invoices'=>null]],['issues'=>[['included'=>true,'reason'=>[]]]]] as $invalidRentData) {
    try {
        workspace_ip_reports_page(['report'=>$rent],static function(string $suffix='') use ($rentSource,$invalidRentData): array {
            $response=$rentSource($suffix);
            if ($suffix!=='') $response['data']=array_replace($response['data'],$invalidRentData);
            return $response;
        });
        throw new RuntimeException('Malformed rent report accepted');
    } catch (ApiError $error) {
        if ($error->httpStatus!==503 || $error->publicCode!=='ip_report_unavailable') throw $error;
    }
}

function workspace_analytics_width_preferences(array $query,?array $body): array {
    if ($query['direction']!=='ip' || $query['part']!=='divider' || $body!==null) {
        throw new RuntimeException('Unexpected month divider preference scope');
    }
    return ['widths'=>(object)['c0'=>535],'defaults'=>(object)[]];
}
$ipReport=['month'=>'2026-11','months'=>['2026-11']];
$escape=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
$ipUrl=static fn(string $id,?string $month=null,?string $view=null): string=>'/ip-reports?'.http_build_query(
    array_filter(['report'=>$id,'month'=>$month,'view'=>$view],static fn(?string $value): bool=>$value!==null));
$tables=[];
$renderIpTable=static function(string $label,array $headings,array $rows,array $amounts=[],?array $total=null,
    array $subtotals=[],int $labelSpan=1,array $alertAmounts=[],string $layoutPart='',?int $alertTotalAmount=null,
    array $secondaryAmounts=[],?int $minimumTableWidth=null,array $minimumColumnWidths=[],array $rowLinks=[]) use (&$tables): void {
    $tables[$label]=compact('headings','rows','total','subtotals','labelSpan','alertAmounts','layoutPart','secondaryAmounts',
        'rowLinks','minimumTableWidth','minimumColumnWidths');
};
$ipData=workspace_ip_reports_page(['report'=>$expenseSummary],$source)['data'];
$ipSelected=$expenseSummary;
$ipData['parts'][$expenses]['totals']['posted']='80.45';
$ipData['parts'][$expensesTwo]['totals']['posted']='50.50';
$ipData['parts'][$expenses]['totals']['noncompensated']='21.50';
$ipData['parts'][$expensesTwo]['totals']['noncompensated']='0.00';
$ipData['totals']['noncompensated']='21.50';
$ipData['totals']['posted']='100.95';
$ipData['totals']['without_compensation']='912.34';
$ipData['totals']['balance']='25.95';
$ipData['collections']['waiting']['amount']='15.00';
$ipData['collections']['overdue']['amount']='10.95';
$ipData['parts'][$expenses]['collections']['overdue']['amount']='10.95';
$ipData['parts'][$expensesTwo]['collections']['overdue']['amount']='0.00';
$ipData['missing_sources']=[
    'Покрытие исходных дат счетов 1С начинается 2026-09-15.',
    'Регистр оплаты счетов 1С ещё не загружен.',
];
$expenseInvoiceRow=static function(string $tenant,string $number,string $collection,string $payment,?string $paid,?string $balance): array {
    return ['tenant'=>$tenant,'expense_part'=>2,'invoice'=>[
        'state'=>'posted','number'=>$number,'amount_before_vat'=>'40.00'],
        'collection_status'=>$collection,'payment_status'=>$payment,'paid'=>$paid,'balance'=>$balance,
        'overdue_from'=>'2026-12-14'];
};
$unpostedExpense=$expenseInvoiceRow('ААА','НЕ ПРОВЕДЁН','waiting','unpaid','0.00','40.00');
$unpostedExpense['invoice']['state']='draft';
$ipData['rows']=[
    $expenseInvoiceRow('Альфа','ОПЛАЧЕН','paid','paid','40.00','0.00'),
    $expenseInvoiceRow('Жасмин','СРОК НЕИЗВЕСТЕН','review','unpaid','0.00','40.00'),
    $expenseInvoiceRow('ёлка','ЧАСТИЧНЫЙ','waiting','partial','25.00','15.00'),
    $expenseInvoiceRow('Лотос','ПРОСРОЧЕН','overdue','partial','29.05','10.95'),
    $expenseInvoiceRow('Янтарь','НЕТ ДАННЫХ','review','unknown',null,null),
    $unpostedExpense,
];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expense-summary.php';
$combinedExpenseSummary=ob_get_clean();
$moneyRows=[...$tables['Выставление']['rows'],...$tables['Оплата']['rows']];
if (!str_contains($combinedExpenseSummary,'Переменные расходы за 11.2026 (без НДС)')
    || str_contains($combinedExpenseSummary,'Покрытие исходных дат счетов')
    || !str_contains($combinedExpenseSummary,'Регистр оплаты счетов 1С ещё не загружен.')
    || array_keys($tables)!==['Выставление','Оплата','Оплата по арендаторам']
    || !in_array(['Сумма выставленных счетов','80,45 ₽','50,50 ₽','100,95 ₽'],$moneyRows,true)
    || !in_array(['Всего осталось оплатить','—','—','25,95 ₽'],$moneyRows,true)
    || !in_array(['Остаток без просрочки','—','—','15 ₽'],$moneyRows,true)
    || $tables['Выставление']['rows'][2]!==['Не компенсируемые','21,50 ₽','—','21,50 ₽']
    || $tables['Оплата']['rows'][2]!==['Просроченный остаток','10,95 ₽','—','10,95 ₽']
    || $tables['Выставление']['alertAmounts']!==[2=>[0,1,2,3]]
    || $tables['Оплата']['alertAmounts']!==[2=>[0,1,2,3]]
    || count($moneyRows)!==8
    || array_column($tables,'layoutPart')!==['summary','payments','invoices']) {
    throw new RuntimeException('The expense summary must show money, retain source warnings and omit the archive note');
}
$invoiceDetails=$tables['Оплата по арендаторам'];
if (array_column($invoiceDetails['rows'],2)!==['ЧАСТИЧНЫЙ','СРОК НЕИЗВЕСТЕН','ПРОСРОЧЕН','НЕТ ДАННЫХ','ОПЛАЧЕН']
    || $invoiceDetails['rows'][2]!==['Лотос',2,'ПРОСРОЧЕН','Оплачено частично · остаток просрочен',
        '40 ₽','29,05 ₽','10,95 ₽','14.12.2026']
    || $invoiceDetails['rows'][0][3]!=='Оплачено частично · ждём остаток'
    || $invoiceDetails['rows'][0][7]!==null
    || $invoiceDetails['rows'][1][3]!=='Срок оплаты не определён'
    || array_slice($invoiceDetails['rows'][3],3)!==['Нет данных об оплате','40 ₽','—','—',null]
    || $invoiceDetails['rows'][4][3]!=='Оплачено полностью'
    || $invoiceDetails['alertAmounts']!==[2=>6]) {
    throw new RuntimeException('Expense invoices must show unresolved payments first, then sort by tenant within each group');
}
$ipReport=$monthlyExpenses;
$ipWidthScope='personal';
$ipPanelMonth=null;
$_GET=[];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expense-month-overview.php';
$expenseOverview=ob_get_clean();
$expenseOverviewTable=$tables['Переменные расходы по месяцам'];
if ($expenseOverviewTable['rows'][0][0]!=='10.2026'
    || $expenseOverviewTable['total'][1]!=='400 ₽'
    || $expenseOverviewTable['rows'][0][4]!=='—' || $expenseOverviewTable['total'][4]!=='—'
    || $expenseOverviewTable['rowLinks'][1]['href']!=='/ip-reports?report=variable-expenses&month=2026-11'
    || !str_contains($expenseOverview,'В 1С не известен остаток оплаты.')
    || str_contains($expenseOverview,'Покрытие исходных дат счетов')
    || str_contains($expenseOverview,'id="analytics-panel"')) {
    throw new RuntimeException('Variable expenses must start with the per-month table and closed details');
}
$_GET=['month'=>'2026-11'];
$ipPanelMonth='2026-11';
$tables=[];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expense-month-overview.php';
$expensePanel=ob_get_clean();
if (array_keys($tables)!==['Переменные расходы по месяцам','Выставление','Оплата','Оплата по арендаторам']
    || $tables['Оплата']['rows'][2]!==['Просроченный остаток','10,95 ₽','—','10,95 ₽']
    || count($tables['Оплата по арендаторам']['rows'])!==5
    || $tables['Оплата по арендаторам']['minimumTableWidth']!==684
    || array_sum($tables['Оплата по арендаторам']['minimumColumnWidths'])!==684
    || !$tables['Переменные расходы по месяцам']['rowLinks'][1]['active']
    || !str_contains($expensePanel,'class="analytics-panel"') || !str_contains($expensePanel,'data-ip-month-divider')
    || !str_contains($expensePanel,'#ip-month-2026-11') || str_contains($expensePanel,'<dialog')
    || !str_contains($expensePanel,'Регистр оплаты счетов 1С ещё не загружен.')) {
    throw new RuntimeException('The selected month must show the three full expense tables beside the overview');
}
$_GET=[];
$ipPanelMonth=null;

$ipData=['as_of'=>'2026-12-12','rows'=>[
    ['object'=>'А','type_label'=>'Офис','previous_tenant'=>'Учебный арендатор','previous_start'=>'2025-01-01','previous_end'=>'2025-12-31'],
    ['object'=>'В','type_label'=>'Офис','previous_end'=>'2025-12-31'],
    ['object'=>'Б','type_label'=>'Машино-место'],
], 'totals'=>['count'=>3],'subtotals'=>[
    ['type'=>'office','type_label'=>'Офис','count'=>2],['type'=>'parking','type_label'=>'Машино-место','count'=>1],
]];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-vacancy.php';
ob_end_clean();
$vacancyTable=$tables['Свободные объекты'];
if (count($vacancyTable['headings'])!==8 || $vacancyTable['rows'][0][4]!=='Учебный арендатор'
    || $vacancyTable['rows'][0][5]!=='01.01.2025 – 31.12.2025' || $vacancyTable['rows'][1][5]!=='до 31.12.2025' || $vacancyTable['rows'][2][5]!==null
    || $vacancyTable['subtotals'][1][0]!=='Итого офисы · 2 шт.' || $vacancyTable['subtotals'][2][0]!=='Итого машино-места · 1 шт.'
    || $vacancyTable['total'][0]!=='Всего · 3 шт.' || $vacancyTable['labelSpan']!==3) {
    throw new RuntimeException('Free space rows and inline group totals must follow the workbook');
}
$ipData=['rows'=>[],'totals'=>['count'=>null],'subtotals'=>[],'missing_sources'=>['В 1С нет сведений о площадях.']];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-vacancy.php';
$unavailableVacancy=ob_get_clean();
if ($tables['Свободные объекты']['total'][0]!=='Всего · —'
    || !str_contains($unavailableVacancy,'В 1С нет сведений о площадях.')) {
    throw new RuntimeException('An unavailable property register must not report zero vacancies');
}
$renderIpTable=static function(string $label,array $headings,array $rows,array $amounts=[],?array $total=null,
    array $subtotals=[],int $labelSpan=1,array $alertAmounts=[],string $layoutPart='',?int $alertTotalAmount=null,
    array $secondaryAmounts=[],?int $minimumTableWidth=null,array $minimumColumnWidths=[],array $rowLinks=[]) use (&$tables): void {
    $tables[$label]=compact('headings','rows','total','secondaryAmounts','rowLinks','layoutPart','alertAmounts');
};
$ipData=$unknownRent['data'];
$ipData['missing_sources']=[
    'Покрытие исходных дат счетов 1С начинается 2026-09-15.',
    'В документах счета 1С нет подтверждённой индивидуальной даты оплаты. Просрочка и срок без этих данных не определяются.',
    'Регистр оплаты счетов 1С ещё не загружен.',
];
$ipSelected='monthly-rent-invoices';
$ipRentView='summary';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
$rentSummary=ob_get_clean();
if ($tables['Отчёт по месяцам услуг']['headings'][4]!=='Остаток к оплате' ||
    $tables['Отчёт по месяцам услуг']['total'][4]!=='—' ||
    count($tables['Отчёт по месяцам услуг']['headings'])!==7 || isset($tables['Счета по статусам']) ||
    str_contains($rentSummary,'>Выставление<') || str_contains($rentSummary,'>Оплата<') ||
    $tables['Отчёт по месяцам услуг']['rowLinks'][0]['href']!=='/ip-reports?report=monthly-rent-invoices&month=2026-10' ||
    !str_contains($rentSummary,'Счета за аренду по месяцам услуг (без НДС)') || str_contains($rentSummary,'Источник — 1С') ||
    str_contains($rentSummary,'Покрытие исходных дат') || str_contains($rentSummary,'Просрочка и срок без этих данных') ||
    !str_contains($rentSummary,'Регистр оплаты счетов 1С ещё не загружен.')) {
    throw new RuntimeException('Monthly rent must display one linked summary without control and unknown payment columns');
}
$_GET=['month'=>'2026-10'];
$ipPanelMonth='2026-10';
$ipData['rows'][]=array_replace($ipData['rows'][0],['service_month'=>'2026-11']);
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
$rentPanel=ob_get_clean();
if ($tables['Выставление']['rows']!==[['Сумма выставленных счетов','200 ₽']]
    || $tables['Оплата']['rows']!==[['Оплачено по 1С','100 ₽'],['Ждёт оплаты','0 ₽'],['Просроченный остаток','30 ₽'],['Всего осталось оплатить','—']]
    || $tables['Выставление']['layoutPart']!=='month-issuance' || $tables['Оплата']['layoutPart']!=='month-payments'
    || $tables['Оплата']['alertAmounts']!==[2=>[0,1]] || !str_contains($rentPanel,'>Оплата по арендаторам<')) {
    throw new RuntimeException('Rent month issuance and payment blocks must display the selected month amounts');
}
if ($tables['Счета']['headings']!==['Счёт 1С','Дата счёта','Арендатор','Выставлено','Оплачено по 1С','Просрочено']
    || $tables['Счета']['rows']!==[['ТЕСТ-1','28.10.2026','Учебный арендатор','200 ₽','—','30 ₽']]
    || $tables['Счета']['layoutPart']!=='month-invoices' || $tables['Счета']['alertAmounts']!==[5]
    || $tables['Счета']['secondaryAmounts']!==[] || !str_contains($rentPanel,'Счета за аренду за 10.2026 (без НДС)')
    || str_contains($rentPanel,'Суммы за месяц услуг.') || substr_count($rentPanel,'Регистр оплаты счетов 1С ещё не загружен.')!==1
    || !$tables['Отчёт по месяцам услуг']['rowLinks'][0]['active']
    || !str_contains($rentPanel,'class="analytics-panel"') || !str_contains($rentPanel,'data-ip-month-divider')
    || !str_contains($rentPanel,'data-ip-widths="{&quot;widths&quot;:{&quot;c0&quot;:535},&quot;defaults&quot;:{}}"')
    || !str_contains($rentPanel,'#ip-month-2026-10') || str_contains($rentPanel,'<dialog')) {
    throw new RuntimeException('The selected rent month must show the six summary columns with net amounts');
}
$ipData['months'][0]['overdue_amount']='0.00';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
ob_end_clean();
if ($tables['Оплата']['rows'][2]!==['Просроченный остаток','—'] || $tables['Оплата']['alertAmounts']!==[]) {
    throw new RuntimeException('A zero overdue total has a dash without warning in the rent month payment block');
}
array_pop($ipData['rows']);
$rentRows=$ipData['rows'];
$ipData['rows']=[
    array_replace($rentRows[0],['invoice_number'=>'ТЕСТ-3','tenant'=>'Бета','status'=>'settled','overdue_amount'=>'0.00']),
    $rentRows[0],
    array_replace($rentRows[0],['invoice_number'=>'ТЕСТ-4','tenant'=>'Альфа','status'=>'settled','overdue_amount'=>'0.00']),
    array_replace($rentRows[0],['invoice_number'=>'ТЕСТ-2','tenant'=>'Заря','status'=>'waiting','overdue_amount'=>'0.00']),
    array_replace($rentRows[0],['invoice_number'=>'ТЕСТ-5','tenant'=>123,'status'=>'settled','overdue_amount'=>'0.00']),
    array_replace($rentRows[0],['invoice_number'=>'ТЕСТ-6','tenant'=>null,'status'=>'settled','overdue_amount'=>'0.00']),
];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
ob_end_clean();
if (array_column($tables['Счета']['rows'],0)!==['ТЕСТ-2','ТЕСТ-1','ТЕСТ-5','ТЕСТ-4','ТЕСТ-3','ТЕСТ-6']
    || $tables['Счета']['alertAmounts']!==[1=>5]) {
    throw new RuntimeException('Rent month invoices must sort unresolved and settled groups by tenant and retain overdue highlighting');
}
$ipData['rows']=$rentRows;
$_GET=[];
$ipPanelMonth=null;
$ipRentView='invoices';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
$fullRent=ob_get_clean();
if (count($tables['Счета']['headings'])!==14 || $tables['Счета']['layoutPart']!=='invoices'
    || $tables['Счета']['headings'][7]!=='Остаток к оплате' ||
    $tables['Счета']['rows'][0][7]!=='—' || $tables['Счета']['rows'][0][12]!=='Нет данных об оплате' ||
    $tables['Счета']['secondaryAmounts'][0][5]!=='210 ₽' || str_contains($fullRent,'Суммы за месяц услуг.') ||
    str_contains($fullRent,'Покрытие исходных дат') || str_contains($fullRent,'Просрочка и срок без этих данных') ||
    str_contains($fullRent,'>Выставление<') || str_contains($fullRent,'>Оплата<')) {
    throw new RuntimeException('The invoice detail must retain net and gross amounts in the correct columns');
}
$ipData['rows'][0]['payment_status']='unpaid';
$ipData['rows'][0]['status']='waiting';
$ipData['rows'][0]['paid_amount']='0.00';
$ipData['rows'][0]['balance']='200.00';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
ob_end_clean();
if ($tables['Счета']['rows'][0][7]!=='200 ₽'
    || $tables['Счета']['rows'][0][12]!=='Не оплачен, срок не указан') {
    throw new RuntimeException('A confirmed unpaid invoice without a date must keep its balance and payment status');
}
if (workspace_ip_report_months_valid(['2026-10'],'2026-11')
    || workspace_ip_report_months_valid(['2026-11','invalid'],'2026-11')
    || !workspace_ip_report_months_valid(['2026-10','2026-11'],'2026-11')) {
    throw new RuntimeException('Cache entries must include a valid list of available calculation months');
}
$cachePath=tempnam(sys_get_temp_dir(),'dltk-ip-report-test-');
try {
    $entry=['at'=>microtime(true),'source'=>'configured-source','suffix'=>'/report','response'=>['data'=>['paid'=>'123.45']]];
    file_put_contents($cachePath,json_encode($entry,JSON_THROW_ON_ERROR));
    if (workspace_ip_report_cached_entry($cachePath,'configured-source','/report')!==$entry
        || workspace_ip_report_cached_entry($cachePath,'other-source','/report')!==null
        || workspace_ip_report_cached_entry($cachePath,'configured-source','/other-month')!==null) {
        throw new RuntimeException('Fast report reads must match the configured connection and exact request');
    }
    $entry['at']-=WORKSPACE_IP_REPORT_CACHE_SECONDS;
    file_put_contents($cachePath,json_encode($entry,JSON_THROW_ON_ERROR));
    if (workspace_ip_report_cached_entry($cachePath,'configured-source','/report')!==null) {
        throw new RuntimeException('Expired payment data must be refreshed');
    }
} finally {
    unlink($cachePath);
}
echo "IP catalogue, validation, workbook structure and reconciliation passed.\n";
