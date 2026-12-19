<?php
$vacancyRows=[];
$lastRowByType=[];
foreach ($ipData['rows'] as $row) {
    $from=workspace_ip_report_date($row['previous_start']??null);
    $to=workspace_ip_report_date($row['previous_end']??null);
    $period=match (true) {
        $from!=='—' && $to!=='—'=>$from.' – '.$to,
        $from!=='—'=>'с '.$from,
        $to!=='—'=>'до '.$to,
        default=>null,
    };
    $type=$row['type_label']??'Прочие';
    $lastRowByType[$type]=count($vacancyRows);
    $vacancyRows[]=[$row['object']??null,$row['type_label']??null,$row['floor']??null,
        workspace_ip_report_decimal($row['area_m2']??null,'м²'),$row['previous_tenant']??null,$period,
        workspace_ip_report_decimal($row['previous_monthly_rent']??null,'₽'),$row['vacant_days']??null];
}
$vacancyTotalRow=static fn(array $item,string $label): array=>[
    $label.' · '.(isset($item['count']) ? $item['count'].' шт.' : '—'),null,null,
    workspace_ip_report_decimal($item['area_m2']??null,'м²'),'','',
    workspace_ip_report_decimal($item['previous_monthly_rent']??null,'₽'),'',
];
$vacancySubtotals=[];
foreach ($ipData['subtotals']??[] as $item) {
    $type=$item['type_label']??'Прочие';
    if (!isset($lastRowByType[$type])) continue;
    $label=match ($item['type']??null) {
        'office'=>'Итого офисы',
        'parking'=>'Итого машино-места',
        default=>'Итого · '.$type,
    };
    $vacancySubtotals[$lastRowByType[$type]]=$vacancyTotalRow($item,$label);
}
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Свободные площади</h2></header>
  <?php foreach ($ipData['missing_sources']??[] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
  <?php $renderIpTable('Свободные объекты',
      ['Объект','Тип объекта','Этаж','Площадь, м²','Последний арендатор','Период последней аренды','Последняя аренда, ₽/мес.','Простой, дней'],
      $vacancyRows,[3,6,7],$vacancyTotalRow($ipData['totals'],'Всего'),$vacancySubtotals,3,layoutPart:'objects'); ?>
</section>
