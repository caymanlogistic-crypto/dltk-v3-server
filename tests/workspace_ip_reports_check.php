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
if (workspace_ip_report_decimal(null,'₽')!=='—' || workspace_ip_report_decimal('0.00','₽')!=='0 ₽'
    || workspace_ip_report_decimal('1234567.20','₽')!=='1 234 567,20 ₽'
    || workspace_ip_report_decimal('-36.02','₽')!=='-36,02 ₽'
    || workspace_ip_report_decimal('25.1250','м²')!=='25,125 м²') {
    throw new RuntimeException('IP report formatting must preserve decimals and distinguish null from zero');
}
echo "IP report catalogue, parameters and formatting passed.\n";
