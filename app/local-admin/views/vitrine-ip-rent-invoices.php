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
        $monthLinks[]=['id'=>'ip-month-'.$serviceMonth,'href'=>$ipUrl('monthly-rent-invoices',$serviceMonth)];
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
<?php if ($selectedData!==null):
    [$issued,$paid,$balance,$waiting,$overdue]=$summaryCells($selectedData);
    $monthDialogTitle='Счета за аренду за '.$monthLabel($selected).' (без НДС)';
    $monthDialogRows=[
        ['Выставлено',$issued],['Оплачено по 1С',$paid],['Остаток к оплате',$balance],
        ['Ждёт оплаты',$waiting],['Просрочено',$overdue],
        ['Выставлено счетов',$selectedData['issued_count']],
        ['До начала месяца услуг',$selectedData['issued_before_month_count']],
        ['Погашено счетов',$selectedData['settled_count']],
        ['Ждут оплаты',$selectedData['waiting_count']],
        ['Просрочено счетов',$selectedData['overdue_count']],
    ];
    $monthDialogWarnings=workspace_trip_amount_minor($selectedData['overdue_amount'])>0 ? [4=>[1]] : [];
    $monthDialogNotes=$ipData['missing_sources']??[];
    $monthDialogClose=$ipUrl('monthly-rent-invoices').'#ip-month-'.$selected;
    $monthDialogDetails=$ipUrl('monthly-rent-invoices',$selected,'invoices');
    $monthDialogDetailsLabel='Все счета за месяц';
    require __DIR__.'/vitrine-ip-month-dialog.php';
endif; ?>
<?php else:
    $statuses=['settled'=>'Погашен','waiting'=>'Ждёт оплаты','overdue'=>'Просрочен'];
    $unknownStatuses=['paid'=>'Оплачен','unpaid'=>'Не оплачен, срок не указан','partial'=>'Частично оплачен, срок не указан','unknown'=>'Нет данных об оплате'];
    $invoices=[];
    $invoiceWarnings=$withVatRows=[];
    foreach ($ipData['rows'] as $row) {
        if ($selectedData!==null && $row['service_month']!==$selected) continue;
        $index=count($invoices);
        $status=$row['status']==='waiting' && empty($row['due_date'])
            ? $unknownStatuses[$row['payment_status']] : ($statuses[$row['status']]??$unknownStatuses[$row['payment_status']]);
        $invoices[]=[$monthLabel($row['service_month']),$row['invoice_number']??null,workspace_ip_report_date($row['invoice_date']),
            $row['contract_number']??null,$row['tenant']??null,...$amountCells($row),workspace_ip_report_date($row['due_date']??null),
            $status,$row['issued_before_month'] ? 'Да' : '—'];
        $withVatRows[$index]=array_combine(range(5,10),$amountCells($row['amounts_with_vat']));
        if (workspace_trip_amount_minor($row['overdue_amount'])>0) $invoiceWarnings[$index]=9;
    } ?>
<section class="analytics-list">
  <header class="analytics-report-heading">
    <h2>Счета за аренду<?= $selectedData===null ? '' : ' за '.$escape($monthLabel($selected)) ?></h2>
    <?php if ($selectedData!==null): ?>
    <a class="vitrine-tariff-back" href="<?= $escape($ipUrl('monthly-rent-invoices',$selected)) ?>">К сводке за месяц</a>
    <?php endif; ?>
  </header>
  <p class="analytics-note">Источник — 1С. Основные суммы указаны без НДС.</p>
  <?php $renderIpTable('Счета',['Месяц услуг','Счёт 1С','Дата счёта','Договор','Арендатор',...$amountLabels,
      'Срок оплаты','Статус','До месяца услуг'],$invoices,range(5,10),alertAmounts:$invoiceWarnings,layoutPart:'invoices',secondaryAmounts:$withVatRows,
      minimumTableWidth:1700,minimumColumnWidths:[80,100,96,75,120,147,147,137,138,138,140,96,130,80]); ?>
  <p class="analytics-note">Суммы за месяц услуг. Прочерк означает, что значение не подтверждено.</p>
  <?php foreach ($ipData['missing_sources']??[] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
<?php endif; ?>
