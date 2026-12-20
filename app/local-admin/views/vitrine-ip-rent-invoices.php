<?php
$monthLabel=static fn(string $month): string=>substr($month,5).'.'.substr($month,0,4);
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$amountColumns=WORKSPACE_IP_RENT_AMOUNTS;
$amountLabels=['Выставлено','Оплачено по 1С','Остаток к оплате','Ждёт оплаты','Просрочено','Нет данных об оплате'];
$amountCells=static fn(array $row): array=>array_map(static fn(string $key): string=>$money($row[$key]),$amountColumns);
$selected=$_GET['month']??null;
$selectedData=workspace_ip_report_is_month($selected) ? (array_column($ipData['months'],null,'service_month')[$selected]??null) : null;

if ($ipRentView==='summary'):
    $summaryCells=static fn(array $row): array=>array_slice($amountCells($row),0,5);
    $months=[];
    $monthLinks=[];
    $monthWarnings=[];
    foreach ($ipData['months'] as $index=>$month) {
        $serviceMonth=$month['service_month'];
        $months[]=[$monthLabel($serviceMonth),$month['issued_count'],...$summaryCells($month)];
        $monthLinks[]=['id'=>'ip-month-'.$serviceMonth,'href'=>$ipUrl('monthly-rent-invoices',$serviceMonth),
            'active'=>$serviceMonth===($ipPanelMonth??null)];
        if (workspace_trip_amount_minor($month['overdue_amount'])>0) $monthWarnings[$index]=6;
    }
    $totals=$ipData['totals']; ?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета за аренду по месяцам услуг (без НДС)</h2></header>
  <?php $renderIpTable('Отчёт по месяцам услуг',['Месяц услуг','Выставлено, шт.',...array_slice($amountLabels,0,5)],
      $months,range(1,6),['Итого',$totals['distinct_invoice_count'],...$summaryCells($totals)],
      alertAmounts:$monthWarnings,layoutPart:'months',alertTotalAmount:workspace_trip_amount_minor($totals['overdue_amount'])>0 ? 6 : null,
      minimumTableWidth:825,minimumColumnWidths:[90,95,119,119,119,119,119],rowLinks:$monthLinks); ?>
  <p class="analytics-note">Источник — 1С. В итоге указано число уникальных счетов за период.
    Остаток к оплате включает все непогашенные суммы, в том числе суммы с неизвестным сроком оплаты.
    <?php if (in_array(null,$totals,true)): ?>Прочерк означает, что в 1С недостаточно данных для показателя.<?php endif; ?></p>
  <?php foreach ($ipData['missing_sources']??[] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
<?php if (($ipPanelMonth??null)!==null):
    $monthPanelTitle='Счета за аренду за '.$monthLabel($ipPanelMonth);
    $monthPanelView='vitrine-ip-rent-invoice-table.php';
    require __DIR__.'/vitrine-ip-month-panel.php';
endif; ?>
<?php else: ?>
<section class="analytics-list">
  <header class="analytics-report-heading">
    <h2>Счета за аренду<?= $selectedData===null ? '' : ' за '.$escape($monthLabel($selected)) ?></h2>
    <?php if ($selectedData!==null): ?>
    <a class="vitrine-tariff-back" href="<?= $escape($ipUrl('monthly-rent-invoices',$selected)) ?>">К сводке за месяц</a>
    <?php endif; ?>
  </header>
  <?php require __DIR__.'/vitrine-ip-rent-invoice-table.php'; ?>
</section>
<?php endif; ?>
