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

$ipReport=['month'=>'2026-11','months'=>['2026-11']];
$ipData=['as_of'=>'2026-12-10','totals'=>['paid'=>'2050.00'],'rows'=>[
    ['paid'=>'1050.00','collection_status'=>'paid','overdue_from'=>'2026-12-07'],
    ['paid'=>'1000.00','balance'=>'2600.00','collection_status'=>'overdue','overdue_from'=>'2026-12-07'],
], 'collections'=>[
    'paid'=>['invoice_count'=>1,'amount'=>'2050.00'],
    'overdue'=>['invoice_count'=>1,'amount'=>'2600.00'],
    'review'=>['invoice_count'=>2,'known_balance'=>'400.00','unknown_balance_count'=>1],
]];
$escape=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
$tables=[];
$renderIpTable=static function(string $label,array $headings,array $rows) use (&$tables): void {
    $tables[$label]=['headings'=>$headings,'rows'=>$rows];
};
ob_start();
require __DIR__.'/../app/local-admin/views/vitrine-ip-expenses.php';
ob_end_clean();
$summary=$tables['Начисления и счета']['rows'];
$statuses=$tables['Статусы оплат'];
$invoices=$tables['Договоры и счета']['rows'];
if (!in_array(['Поступило оплат, включая частичные','2 050 ₽','—'],$summary,true)
    || $statuses['headings'][2]!=='Известный остаток к оплате'
    || $statuses['rows'][0]!==['Полностью оплачено',1,'—',null]
    || $statuses['rows'][2]!==['Просрочено',1,'2 600 ₽',null]
    || $statuses['rows'][3]!==['На сверке',2,'400 ₽',1]
    || $invoices[0][11]!=='—' || $invoices[1][11]!=='07.12.2026') {
    throw new RuntimeException('Payment totals, balances by status and overdue dates must remain distinct');
}
echo "IP report catalogue, parameters, formatting and payment summary passed.\n";
