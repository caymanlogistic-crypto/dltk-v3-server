<?php
declare(strict_types=1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceIpReports.php';

$vacancy='vacant-areas';
$expenses='variable-expenses-part-one';
$catalog=['api_version'=>1,'reports'=>[
    ['id'=>$vacancy,'schema_version'=>1,'parameters'=>[]],
    ['id'=>$expenses,'schema_version'=>1,'parameters'=>['month'=>['default'=>'2026-11','values'=>['2026-10','2026-11']]]],
]];
$source=static function(string $suffix='') use ($catalog,$vacancy,$expenses): array {
    if ($suffix==='') return $catalog;
    [$path,$query]=array_pad(explode('?',$suffix,2),2,'');
    parse_str($query,$parameters);
    $report=substr($path,1);
    if (!in_array($report,[$vacancy,$expenses],true)) throw new RuntimeException('Unexpected upstream route');
    return ['api_version'=>1,'schema_version'=>1,'report_id'=>$report,'parameters'=>$parameters,
        'data'=>['currency'=>'RUB','as_of'=>'2026-12-12','rows'=>[['previous_monthly_rent'=>null]],'totals'=>['count'=>1]]];
};
if (workspace_ip_reports_page([],$source)['report']!==$vacancy ||
    workspace_ip_reports_page(['report'=>$expenses],$source)['month']!=='2026-11' ||
    workspace_ip_reports_page(['report'=>$expenses,'month'=>'2026-10'],$source)['data']['rows'][0]['previous_monthly_rent']!==null) {
    throw new RuntimeException('Default report, published month and unknown data were not preserved');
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
$rentAmounts=['issued_amount'=>'200.00','paid_amount'=>'100.00','erp_without_bank_amount'=>'50.00',
    'waiting_amount'=>'0.00','overdue_amount'=>'30.00','review_amount'=>'20.00'];
$rentMonth=['service_month'=>'2026-11','issued_count'=>1,'issued_before_month_count'=>1,
    'settled_count'=>0,'waiting_count'=>0,'overdue_count'=>1,'review_count'=>0,'difference'=>'0.00',...$rentAmounts];
$rentRow=[...$rentAmounts,'service_month'=>'2026-11','invoice_id'=>'demo-1','invoice_number'=>'ТЕСТ-1',
    'invoice_date'=>'2026-10-28','contract_number'=>'Т-12','tenant'=>'Учебный арендатор','paid_amount'=>null,
    'balance'=>null,'due_date'=>null,'status'=>'review','issued_before_month'=>true];
$rentData=['currency'=>'RUB','as_of'=>'2026-12-13','months'=>[$rentMonth],'rows'=>[$rentRow],
    'totals'=>['distinct_invoice_count'=>1,'difference'=>'0.00',...$rentAmounts],
    'coverage'=>['invoices'=>null,'bank'=>['first_date'=>'2026-09-15','last_date'=>'2026-12-13','finished_at'=>null]],
    'issues'=>[['service_months'=>[],'invoice_number'=>'ТЕСТ-2','tenant'=>null,'reason'=>'Не указан договор','included'=>false]]];
$rentCalls=[];
$rentSource=static function(string $suffix='') use (&$rentCalls,$rent,$rentCatalog,$rentData): array {
    $rentCalls[]=$suffix;
    if ($suffix==='') return $rentCatalog;
    [$path,$query]=explode('?',$suffix,2);
    if ($path!=='/'.$rent) throw new RuntimeException('Unexpected monthly rent endpoint');
    parse_str($query,$parameters);
    return ['api_version'=>1,'schema_version'=>1,'report_id'=>$rent,'parameters'=>$parameters,'data'=>$rentData];
};
$rentReport=workspace_ip_reports_page(['report'=>$rent],$rentSource);
$november=workspace_ip_reports_page(['report'=>$rent,'from'=>'2026-11','to'=>'2026-11'],$rentSource);
$twoYears=workspace_ip_reports_page(['report'=>$rent,'from'=>'2025-01','to'=>'2026-12'],$rentSource);
if ($rentCalls!==['','/'.$rent.'?from=2026-09&to=2027-01','','/'.$rent.'?from=2026-11&to=2026-11',
        '','/'.$rent.'?from=2025-01&to=2026-12'] || $rentReport['from']!=='2026-09'
    || $november['data']['rows'][0]['paid_amount']!==null || $twoYears['data']['rows'][0]['balance']!==null) {
    throw new RuntimeException('Monthly rent did not apply the inclusive period or preserve unknown amounts');
}
foreach ([['from'=>'2027-02'],['from'=>'2026-13'],['from'=>['2026-09']],['to'=>'2028-09']] as $invalidPeriod) {
    try {
        workspace_ip_reports_page(['report'=>$rent]+$invalidPeriod,$rentSource);
        throw new RuntimeException('Invalid rental period accepted');
    } catch (ApiError $error) {
        if ($error->httpStatus!==422) throw $error;
    }
}
foreach ([['months'=>[$rentMonth,$rentMonth]],['rows'=>[['service_month'=>'2026-10']+$rentRow]],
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
$ipData=['as_of'=>'2026-12-10','payment_as_of'=>'2026-12-10','overdue_business_days'=>3,'totals'=>[
    'allocated_charges'=>'8500.00','current_charges'=>'8200.00','positive_adjustments'=>'300.00',
    'negative_adjustments'=>'-100.00','reimbursable'=>'6500.00','noncompensated'=>'2000.00',
    'without_compensation'=>'2000.00','posted_before_vat'=>'6500.00','posted_vat'=>'250.00',
    'posted'=>'6750.00','paid'=>'2050.00','balance'=>'4700.00',
], 'rows'=>[
    ['invoice'=>['number'=>'A','state'=>'posted','amount'=>'1050.00','vat'=>'50.00'],
        'paid'=>'1050.00','balance'=>'0.00','collection_status'=>'paid','overdue_from'=>'2026-12-07'],
    ['invoice'=>['number'=>'B','state'=>'posted','amount'=>'3600.00','vat'=>'100.00'],
        'paid'=>'1000.00','balance'=>'2600.00','collection_status'=>'overdue','overdue_from'=>'2026-12-07'],
    ['invoice'=>['number'=>'C','state'=>'posted','amount'=>'2100.00','vat'=>'100.00'],
        'paid'=>'0.00','balance'=>'2100.00','collection_status'=>'waiting','overdue_from'=>'2026-12-14'],
    ['invoice'=>['state'=>'none']],
], 'collections'=>[
    'paid'=>['invoice_count'=>1,'amount'=>'2050.00'],
    'waiting'=>['invoice_count'=>1,'amount'=>'2100.00'],
    'overdue'=>['invoice_count'=>1,'amount'=>'2600.00'],
    'review'=>['invoice_count'=>0,'known_balance'=>'0.00','unknown_balance_count'=>0],
]];
$escape=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
$tables=[];
$renderIpTable=static function(string $label,array $headings,array $rows,array $amounts=[],?array $total=null,
    array $subtotals=[],int $labelSpan=1,array $alertAmounts=[],string $layoutPart='') use (&$tables): void {
    $tables[$label]=compact('headings','rows','total','subtotals','labelSpan','alertAmounts','layoutPart');
};
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
$summary=ob_get_clean();
if ($tables['Начисления и счета']['total']!==['Всего выставлено с НДС',3,'6 750 ₽']
    || $tables['Оплата счетов']['rows'][0]!==['Поступило оплат, включая частичные',null,'2 050 ₽']
    || $tables['Оплата счетов']['rows'][1]!==['Полностью оплачено',1,'1 050 ₽']
    || $tables['Оплата счетов']['rows'][2]!==['Ждёт оплаты',1,'2 100 ₽']
    || $tables['Оплата счетов']['rows'][3]!==['Просрочено',1,'2 600 ₽'] || $tables['Оплата счетов']['alertAmounts']!==[3=>2]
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
    || $tables['Квитанции и расчёт аренды']['rows'][2]!==['Отрицательные перерасчёты','-100 ₽']
    || array_column($tables['Контрольные разницы']['rows'],1)!==['0 ₽','0 ₽','0 ₽',0]) {
    throw new RuntimeException('Workbook calculation must carry invoice details, deadlines and exact reconciliation');
}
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
$ipData['totals']['current_charges']='0.00';
$ipData['totals']['positive_adjustments']='0.00';
$tables=[];
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
$missingSummary=ob_get_clean();
if ($tables['Начисления и счета']['rows'][0][2]!==null || !str_contains($missingSummary,'На сверке')) {
    throw new RuntimeException('Missing supplier amounts must not appear as confirmed zero');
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
echo "IP catalogue, validation, workbook structure and reconciliation passed.\n";
