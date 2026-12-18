<?php
$monthLabel=static fn(string $month): string=>substr($month,5).'.'.substr($month,0,4);
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$amountColumns=WORKSPACE_IP_RENT_AMOUNTS;
$amountLabels=['Выставлено','Оплачено по 1С','Остаток к оплате','Ждёт оплаты','Просрочено','Нет данных об оплате'];
$amountCells=static fn(array $row): array=>array_map(static fn(string $key): string=>$money($row[$key]),$amountColumns);

if ($ipRentView==='summary'):
    $coverageLabel=static function(?array $coverage): string {
        if ($coverage===null) return 'нет данных';
        return workspace_ip_report_date($coverage['first_date']).' — '.workspace_ip_report_date($coverage['last_date']);
    };
    $months=[];
    $monthWarnings=[];
    $statusRows=[];
    foreach ($ipData['months'] as $index=>$month) {
        $months[]=[$monthLabel($month['service_month']),$month['issued_count'],...$amountCells($month),$money($month['difference'])];
        $statusRows[]=[$monthLabel($month['service_month']),$month['issued_count'],$month['issued_before_month_count'],
            $month['settled_count'],$month['waiting_count'],$month['overdue_count'],$month['review_count']];
        if (workspace_trip_amount_minor($month['overdue_amount'])>0) $monthWarnings[$index]=6;
    }
    $totals=$ipData['totals']; ?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета за аренду по месяцам услуг (без НДС)</h2></header>
  <?php $renderIpTable('Отчёт по месяцам услуг',['Месяц услуг','Выставлено, шт.',...$amountLabels,'Контроль'],
      $months,range(1,8),['Итого',$totals['distinct_invoice_count'],...$amountCells($totals),$money($totals['difference'])],
      alertAmounts:$monthWarnings,layoutPart:'months',alertTotalAmount:workspace_trip_amount_minor($totals['overdue_amount'])>0 ? 6 : null); ?>
  <p class="analytics-note">Источник — 1С. В итоге указано число уникальных счетов за период.
    Остаток к оплате включает все непогашенные суммы, в том числе суммы с неизвестным сроком оплаты.
    <?php if (in_array(null,$totals,true)): ?>Прочерк означает, что в 1С недостаточно данных для показателя.<?php endif; ?></p>
  <?php foreach ($ipData['missing_sources']??[] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета по статусам, шт.</h2></header>
  <?php $renderIpTable('Счета по статусам',['Месяц услуг','Выставлено','Из них до начала месяца услуг','Погашено','Ждёт оплаты','Просрочено','Нет данных об оплате'],
      $statusRows,range(1,6),layoutPart:'statuses'); ?>
  <p class="analytics-note">Архив счетов 1С <?= $escape($coverageLabel($ipData['coverage']['invoices'])) ?> · Регистр оплат 1С по <?= $escape(workspace_ip_report_date($ipData['coverage']['payments']['last_date']??null)) ?></p>
</section>
<?php else:
    $statuses=['settled'=>'Погашен','waiting'=>'Ждёт оплаты','overdue'=>'Просрочен'];
    $unknownStatuses=['paid'=>'Оплачен','unpaid'=>'Не оплачен, срок не указан','partial'=>'Частично оплачен, срок не указан','unknown'=>'Нет данных об оплате'];
    $invoices=[];
    $invoiceWarnings=$withVatRows=[];
    foreach ($ipData['rows'] as $index=>$row) {
        $status=$row['status']==='waiting' && empty($row['due_date'])
            ? $unknownStatuses[$row['payment_status']] : ($statuses[$row['status']]??$unknownStatuses[$row['payment_status']]);
        $invoices[]=[$monthLabel($row['service_month']),$row['invoice_number']??null,workspace_ip_report_date($row['invoice_date']),
            $row['contract_number']??null,$row['tenant']??null,...$amountCells($row),workspace_ip_report_date($row['due_date']??null),
            $status,$row['issued_before_month'] ? 'Да' : '—'];
        $withVatRows[$index]=array_combine(range(5,10),$amountCells($row['amounts_with_vat']));
        if (workspace_trip_amount_minor($row['overdue_amount'])>0) $invoiceWarnings[$index]=9;
    } ?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета за аренду</h2></header>
  <p class="analytics-note">Источник — 1С. Основные суммы указаны без НДС.</p>
  <?php $renderIpTable('Счета',['Месяц услуг','Счёт 1С','Дата счёта','Договор','Арендатор',...$amountLabels,
      'Срок оплаты','Статус','До месяца услуг'],$invoices,range(5,10),alertAmounts:$invoiceWarnings,layoutPart:'invoices',secondaryAmounts:$withVatRows,
      minimumTableWidth:1640,minimumColumnWidths:[80,100,96,75,120,147,147,137,101,120,140,96,130,80]); ?>
  <p class="analytics-note">Суммы за месяц услуг. Прочерк означает, что значение не подтверждено.</p>
  <?php foreach ($ipData['missing_sources']??[] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
<?php endif; ?>
