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
    ['id'=>$expenses,'schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-10','2026-11']]]],
    ['id'=>$expensesTwo,'schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-10','2026-11']]]],
    ['id'=>$expenseSummary,'schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-10','2026-11']]]],
]];
$source=static function(string $suffix='') use ($catalog,$vacancy,$expenses,$expensesTwo,$expenseSummary): array {
    if ($suffix==='') return $catalog;
    [$path,$query]=array_pad(explode('?',$suffix,2),2,'');
    parse_str($query,$parameters);
    $report=substr($path,1);
    if (!in_array($report,[$vacancy,$expenses,$expensesTwo,$expenseSummary],true)) throw new RuntimeException('Unexpected upstream route');
    if ($report===$vacancy) {
        if ($parameters!==['source_basis'=>'legacy']) throw new RuntimeException('Vacancy must request data from ERP');
        return ['api_version'=>1,'schema_version'=>1,'report_id'=>$report,'parameters'=>$parameters,
            'data'=>['currency'=>'RUB','as_of'=>'2026-12-12','rows'=>[['object'=>'Учебный офис']],'totals'=>['count'=>1]]];
    }
    if (($parameters['source_basis']??null)!=='erp') throw new RuntimeException('Expenses must request calculations from ERP');
    $summary=['invoice_count'=>0,'totals'=>[],'collections'=>['paid'=>[],'waiting'=>[],'overdue'=>[]],
        'closing_documents'=>array_fill_keys(['confirmed_count','realization_only_count','not_found_count','unknown_count','realizations_count','issued_invoices_count'],0)];
    return ['api_version'=>1,'schema_version'=>1,'report_id'=>$report,'parameters'=>$parameters,
        'data'=>['currency'=>'RUB','source_basis'=>'erp','missing_sources'=>[],'amount_basis'=>$parameters['amount_basis']??null,'as_of'=>'2026-12-12',
            'rows'=>[['previous_monthly_rent'=>null]],'coverage'=>['payments'=>null],'invoices_complete'=>true,
            'parts'=>[$expenses=>$summary,$expensesTwo=>$summary]]+$summary];
};
$vacancyPage=workspace_ip_reports_page([],$source);
if ($vacancyPage['report']!==$vacancy || $vacancyPage['data']['rows'][0]['object']!=='Учебный офис' ||
    workspace_ip_reports_page(['report'=>$expenses],$source)['month']!=='2026-11' ||
    workspace_ip_reports_page(['report'=>$expenses,'month'=>'2026-10'],$source)['data']['rows'][0]['previous_monthly_rent']!==null ||
    workspace_ip_reports_page(['report'=>$expensesTwo],$source)['report']!==$expensesTwo ||
    workspace_ip_reports_page(['report'=>$expenseSummary],$source)['data']['invoice_count']!==0) {
    throw new RuntimeException('Default report, published month and unknown data were not preserved');
}
foreach (['parameters','data'] as $location) {
    try {
        workspace_ip_reports_page(['report'=>$expenses],static function(string $suffix='') use ($source,$location): array {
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
    [['report'=>$vacancy,'month'=>'2026-11'],422],
    [['report'=>$expenses,'month'=>'2026-12'],422],
    [['report'=>$expenses,'month'=>['2026-11']],422],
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
    [$expenses,['suppliers'=>'bad']],
    [$expenses,['suppliers'=>['pik'=>'bad']]],
    [$expenses,['supplier_totals'=>'bad']],
    [$expenses,['collections'=>['review'=>'bad']]],
    [$expenses,['incomplete'=>['paid'=>[]]]],
    [$expenses,['rows'=>[['invoice'=>'bad']]]],
    [$expenses,['rows'=>[['rooms'=>['bad']]]]],
    [$expenses,['rows'=>[['rooms'=>[['name'=>'Комната','rented_days'=>'bad']]]]]],
    [$expenses,['rows'=>[['rooms'=>[['name'=>'Комната','rented_days'=>[1,[]]]]]]]],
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
$partial=workspace_ip_reports_page(['report'=>$expenses],static function(string $suffix='') use ($source): array {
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

$ipReport=['month'=>'2026-11','months'=>['2026-11']];
$ipSelected=$expenses;
$ipCalculation=false;
$ipUrl=static fn(string $id,?string $month=null,bool $calculation=false): string=>'/ip-reports?'.http_build_query([
    'report'=>$id,'month'=>$month,'view'=>$calculation ? 'calculation' : null,
]);
$ipData=['as_of'=>'2026-12-10','invoices_complete'=>true,'payment_as_of'=>'2026-12-10','overdue_business_days'=>3,'totals'=>[
    'allocated_charges'=>'8500.00','current_charges'=>'8200.00','positive_adjustments'=>'300.00',
    'negative_adjustments'=>'-100.00','reimbursable'=>'6500.00','noncompensated'=>'2000.00',
    'without_compensation'=>'2000.00','posted_before_vat'=>'6500.00','posted_vat'=>'250.00',
    'posted'=>'6500.00','paid'=>'1950.00','balance'=>'4550.00',
    'amounts_with_vat'=>['posted'=>'6750.00','paid'=>'2050.00','balance'=>'4700.00'],
], 'rows'=>[
    ['invoice'=>['number'=>'A','state'=>'posted','amount'=>'1050.00','vat'=>'50.00'],
        'paid'=>'1000.00','balance'=>'0.00','collection_status'=>'paid','overdue_from'=>'2026-12-07',
        'amounts_with_vat'=>['paid'=>'1050.00','balance'=>'0.00']],
    ['invoice'=>['number'=>'B','state'=>'posted','amount'=>'3600.00','vat'=>'100.00'],
        'paid'=>'950.00','balance'=>'2550.00','collection_status'=>'overdue','overdue_from'=>'2026-12-07',
        'amounts_with_vat'=>['paid'=>'1000.00','balance'=>'2600.00']],
    ['invoice'=>['number'=>'C','state'=>'posted','amount'=>'2100.00','vat'=>'100.00'],
        'paid'=>'0.00','balance'=>'2000.00','collection_status'=>'waiting','overdue_from'=>'2026-12-14',
        'amounts_with_vat'=>['paid'=>'0.00','balance'=>'2100.00']],
    ['invoice'=>['state'=>'none']],
], 'collections'=>[
    'paid'=>['invoice_count'=>1,'amount'=>'1950.00'],
    'waiting'=>['invoice_count'=>1,'amount'=>'2000.00'],
    'overdue'=>['invoice_count'=>1,'amount'=>'2550.00'],
    'review'=>['invoice_count'=>0,'known_balance'=>'0.00','unknown_balance_count'=>0],
]];
$escape=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
$ipSelected=$expenses;
$tables=[];
$renderIpTable=static function(string $label,array $headings,array $rows,array $amounts=[],?array $total=null,
    array $subtotals=[],int $labelSpan=1,array $alertAmounts=[],string $layoutPart='',?int $alertTotalAmount=null,
    array $secondaryAmounts=[],?int $minimumTableWidth=null,array $minimumColumnWidths=[]) use (&$tables): void {
    $tables[$label]=compact('headings','rows','total','subtotals','labelSpan','alertAmounts','layoutPart','secondaryAmounts');
};
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
$summary=ob_get_clean();
if ($tables['Начисления и счета']['total']!==['Всего выставлено без НДС',3,'6 500 ₽']
    || $tables['Оплата счетов']['rows'][0]!==['Поступило оплат, включая частичные',null,'1 950 ₽']
    || $tables['Оплата счетов']['rows'][1]!==['Полностью оплачено',1,'1 000 ₽']
    || $tables['Оплата счетов']['rows'][2]!==['Ждёт оплаты',1,'2 000 ₽']
    || $tables['Оплата счетов']['rows'][3]!==['Просрочено',1,'2 550 ₽'] || $tables['Оплата счетов']['alertAmounts']!==[3=>2]
    || str_contains($summary,'ИП Яковлев') || str_contains($summary,'Оплаты по выписке')
    || !str_contains($summary,'Сходятся') || isset($tables['Счета 1С'])) {
    throw new RuntimeException('Workbook summary must distinguish payment totals from fully paid counts');
}
if (workspace_ip_fully_paid_total($ipData['rows'],2)!==null
    || workspace_ip_fully_paid_total([],0)!==0
    || workspace_ip_fully_paid_total([['collection_status'=>'paid','paid'=>null]],1)!==null) {
    throw new RuntimeException('Fully paid amount must reflect complete evidence for the paid count');
}

$ipCalculation=true;
$tables=[];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
ob_end_clean();
$ipCalculation=false;
$invoices=$tables['Счета 1С']['rows'];
if (count($invoices)!==3 || $invoices[0][7]!==null || $invoices[1][7]!=='07.12.2026'
    || $invoices[2][7]!=='14.12.2026' || $invoices[1][2]!=='3 500 ₽'
    || $invoices[1][5]!=='950 ₽' || $tables['Счета 1С']['secondaryAmounts'][1][5]!=='1 000 ₽'
    || $tables['Квитанции и расчёт аренды']['rows'][2]!==['Отрицательные перерасчёты','-100 ₽']
    || array_column($tables['Контрольные разницы']['rows'],1)!==['0 ₽','0 ₽','0 ₽',0]) {
    throw new RuntimeException('Workbook calculation must carry invoice details, deadlines and exact reconciliation');
}
$partOneData=$ipData;
$ipSelected=$expensesTwo;
$ipData['closing_documents']=['confirmed_count'=>1,'realization_only_count'=>1,'not_found_count'=>1,'unknown_count'=>0,
    'realizations_count'=>2,'issued_invoices_count'=>1];
$realization=['reference'=>'R1','number'=>'Р-1','date'=>'2026-12-10','amount'=>'1050.00'];
$vatInvoice=['reference'=>'F1','number'=>'Ф-1','date'=>'2026-12-10','amount'=>'1050.00','vat'=>'50.00'];
$ipData['rows'][0]['closing_documents']=['status'=>'confirmed','realizations'=>[$realization],'issued_invoices'=>[$vatInvoice]];
$ipData['rows'][1]['closing_documents']=['status'=>'realization_only','realizations'=>[array_replace($realization,['reference'=>'R2'])],'issued_invoices'=>[]];
$ipData['rows'][2]['closing_documents']=['status'=>'not_found','realizations'=>[],'issued_invoices'=>[]];
if (!workspace_ip_closing_documents_valid($ipData)) throw new RuntimeException('Closing documents for part two must be valid');
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
$partTwoSummary=ob_get_clean();
if (!str_contains($partTwoSummary,'Переменные расходы · часть 2')
    || $tables['Начисления и счета']['total']!==['Всего выставлено без НДС',3,'6 500 ₽']
    || $tables['Закрывающие документы 1С']['rows'][0]!==['Счета с подтверждённым УПД',1]) {
    throw new RuntimeException('Closing documents must be visible without increasing the amount of invoices');
}
$ipCalculation=true;
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
ob_end_clean();
if ($tables['Закрывающие документы 1С']['rows'][0]!==['A',null,'Р-1 от 10.12.2026','Ф-1 от 10.12.2026','УПД подтверждён']
    || $tables['Закрывающие документы 1С']['rows'][1][4]!=='Только реализация') {
    throw new RuntimeException('Part two must show confirmed closing documents alongside the associated invoice');
}
$ipSelected=$expenses;
$ipCalculation=false;
$ipData=$partOneData;
$ipData['incomplete']=['paid'=>1];
if (workspace_ip_expense_controls($ipData,3)!==[0,0,null,0]) {
    throw new RuntimeException('Unknown payment coverage is not a successful reconciliation');
}
$ipData['totals']['positive_adjustments']='299.56';
if (workspace_ip_expense_controls($ipData,3)!==[-44,0,null,0]) {
    throw new RuntimeException('Reconciliation must compare supplier receipts and allocation independently');
}
$ipData['supplier_totals']=['expected'=>2,'received'=>0,'missing'=>2];
$ipData['incomplete']['suppliers']=2;
$ipData['totals']['allocated_charges']=null;
$ipData['totals']['current_charges']='0.00';
$ipData['totals']['positive_adjustments']='0.00';
$tables=[];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
$missingSummary=ob_get_clean();
if ($tables['Начисления и счета']['rows'][0][2]!=='—' || !str_contains($missingSummary,'Недостаточно данных')) {
    throw new RuntimeException('Missing supplier amounts must not appear as confirmed zero');
}
$ipData=workspace_ip_reports_page(['report'=>$expenseSummary],$source)['data'];
$ipSelected=$expenseSummary;
$ipData['parts'][$expenses]['totals']['posted']='80.45';
$ipData['parts'][$expensesTwo]['totals']['posted']='50.50';
$ipData['totals']['posted']='100.95';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expense-summary.php';
$combinedExpenseSummary=ob_get_clean();
if (!str_contains($combinedExpenseSummary,'Суммы без НДС')
    || !in_array(['Выставлено','80,45 ₽','50,50 ₽','100,95 ₽'],$tables['Итоги по двум частям']['rows'],true)) {
    throw new RuntimeException('The combined report must display both parts and the authoritative total from ERP');
}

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
    array $secondaryAmounts=[],?int $minimumTableWidth=null,array $minimumColumnWidths=[]) use (&$tables): void {
    $tables[$label]=compact('headings','rows','total','secondaryAmounts');
};
$ipData=$unknownRent['data'];
$ipRentView='summary';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
$rentSummary=ob_get_clean();
if ($tables['Отчёт по месяцам услуг']['headings'][4]!=='Остаток к оплате' ||
    $tables['Отчёт по месяцам услуг']['total'][4]!=='—' ||
    $tables['Счета по статусам']['headings'][6]!=='Нет данных об оплате' ||
    !str_contains($rentSummary,'Источник — 1С') || str_contains($rentSummary,'ERP')) {
    throw new RuntimeException('Monthly rent summary must display actual 1C balances and source gaps');
}
$ipRentView='invoices';
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-rent-invoices.php';
ob_end_clean();
if ($tables['Счета']['headings'][7]!=='Остаток к оплате' ||
    $tables['Счета']['rows'][0][7]!=='—' || $tables['Счета']['rows'][0][12]!=='Нет данных об оплате' ||
    $tables['Счета']['secondaryAmounts'][0][5]!=='210 ₽') {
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
echo "IP catalogue, validation, workbook structure and reconciliation passed.\n";
