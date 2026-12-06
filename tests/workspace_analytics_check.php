<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceAnalytics.php';

if (workspace_analytics_status('УНВ','Сдан',false)!=='Сдан · исходный статус' ||
    workspace_analytics_status('УНВ','Сдан',true)!=='УНВ' ||
    workspace_analytics_status('УНВ','УНВ',false)!=='УНВ') {
    throw new RuntimeException('Analytics must preserve active status edits and recognize the original delivered status');
}
$trips=[
    ['done'=>true,'freight'=>250000,'terminal'=>null,'amounts'=>['X'=>1000000,'Y'=>750000,'DC'=>null,'DD'=>120000,'BF'=>20000]],
    ['done'=>true,'freight'=>null,'terminal'=>-25000,'amounts'=>['X'=>500000,'Y'=>null,'DC'=>200000,'DD'=>225000,'BF'=>0]],
    ['done'=>false,'freight'=>900000,'terminal'=>null,'amounts'=>['X'=>900000,'Y'=>0,'DC'=>null,'DD'=>null,'BF'=>null]],
];
$totals=workspace_analytics_totals($trips);
if ($totals['income']!==1200000 || $totals['cost']!==975000 || $totals['margin']!==225000 ||
    $totals['freightCount']!==1 || $totals['terminalCount']!==1 || $totals['terminalCost']!==345000) {
    throw new RuntimeException('Analytics margins must use comparable pairs, and retain known terminal expenses separately');
}
if (workspace_margin_rule_minimum(7800050,['rubles'=>5000,'basis'=>1000])!==780005 ||
    workspace_margin_rule_minimum(7800051,['rubles'=>5000,'basis'=>1000])!==780006) {
    throw new RuntimeException('Analytics and active enforcement must use the same rounding for the minimum margin');
}
$charges=['train'=>['base'=>'38000','factor'=>'1','discount'=>['baseMinor'=>4000000]]];
$items=workspace_trip_services_client_items(['BK'=>'38000','BJ'=>'0','BG'=>'1500'],['segments'=>[]],
    ['client:BE'=>[['days'=>2,'rate'=>250000]]],$charges,230000,[]);
if ($items!==['BF'=>500000,'BG'=>150000,'BJ'=>0,'BK'=>4230000] ||
    workspace_trip_services_client_items(['BK'=>'38000'],null,[],$charges,230000,[])!==null) {
    throw new RuntimeException('Client itemization must use storage overrides, explicit zero, discount and commission');
}
foreach (['2026-12-07','2026-12-10','2026-12-13'] as $date) {
    [$from,$to]=workspace_analytics_week(new DateTimeImmutable($date,new DateTimeZone('Europe/Moscow')));
    if ($from->format('Y-m-d')!=='2026-12-07' || $to->format('Y-m-d')!=='2026-12-13') {
        throw new RuntimeException('Any selected day must cover the whole Monday–Sunday week');
    }
}
[$from,$to]=workspace_analytics_week(new DateTimeImmutable('2027-01-01',new DateTimeZone('Europe/Moscow')));
if ($from->format('Y-m-d')!=='2026-12-28' || $to->format('Y-m-d')!=='2027-01-03') {
    throw new RuntimeException('The week must continue through Sunday across a year boundary');
}
echo "Owner analytics coverage, original status and margin rule passed\n";
