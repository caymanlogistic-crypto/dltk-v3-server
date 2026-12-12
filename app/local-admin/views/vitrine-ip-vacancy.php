<?php
$vacancyRows=[];
foreach ($ipData['rows'] as $row) {
    $vacancyRows[]=[$row['object']??null,$row['type_label']??null,$row['floor']??null,
        workspace_ip_report_decimal($row['area_m2']??null,'м²'),
        workspace_ip_report_decimal($row['previous_monthly_rent']??null,'₽'),$row['vacant_days']??null];
}
$vacancyTotalRow=static fn(array $item,string $label): array=>[
    $label,$item['count']??null,workspace_ip_report_decimal($item['area_m2']??null,'м²'),
    workspace_ip_report_decimal($item['previous_monthly_rent']??null,'₽'),$item['with_rent']??null,
];
$vacancySubtotalRows=[];
foreach ($ipData['subtotals']??[] as $item) {
    $vacancySubtotalRows[]=$vacancyTotalRow($item,(string)($item['type_label']??'Прочие'));
}
$missingRent=max(0,(int)($ipData['totals']['count']??0)-(int)($ipData['totals']['with_rent']??0));
$missingArea=max(0,(int)($ipData['totals']['count']??0)-(int)($ipData['totals']['with_area']??0));
$missingDays=count(array_filter($ipData['rows'],static fn(array $row): bool=>($row['vacant_days']??null)===null));
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Свободные площади</h2></header>
  <p class="analytics-note">На <?= $escape(workspace_ip_report_date($ipData['as_of'])) ?></p>
  <?php if ($missingRent || $missingArea || $missingDays): ?>
    <p class="analytics-note">Данные по объектам неполные.
      <?= $missingRent ? 'Нет подтверждённой ставки · '.$missingRent.'.' : '' ?>
      <?= $missingArea ? 'Нет площади · '.$missingArea.'.' : '' ?>
      <?= $missingDays ? 'Нет срока простоя · '.$missingDays.'.' : '' ?>
    </p>
  <?php endif; ?>
  <?php $renderIpTable('Итоги по типам объектов',
      ['Тип','Объектов','Площадь','Сумма ставок / мес.','Со ставкой'],$vacancySubtotalRows,[1,2,3,4],
      $vacancyTotalRow($ipData['totals'],'Итого')); ?>
  <?php $renderIpTable('Свободные объекты',
      ['Объект','Тип','Этаж','Площадь','Последняя ставка / мес.','Простой, дн.'],$vacancyRows,[3,4,5]); ?>
</section>
