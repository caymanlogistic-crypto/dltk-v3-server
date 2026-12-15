<?php
$monthLabel=static fn(string $month): string=>substr($month,5).'.'.substr($month,0,4);
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$amountColumns=WORKSPACE_IP_RENT_AMOUNTS;
$amountLabels=['Выставлено','Оплачено по 1С','Погашено в ERP без выписки 1С','Ждёт оплаты','Просрочено','На сверке'];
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
  <p class="analytics-note">В итоге указано число уникальных счетов за период.
    <?php if ($totals['issued_amount']===null): ?>Прочерк в итогах означает, что по части счетов из «Сверки» не подтверждён НДС.<?php endif; ?></p>
</section>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета по статусам, шт.</h2></header>
  <?php $renderIpTable('Счета по статусам',['Месяц услуг','Выставлено','Из них до начала месяца услуг','Погашено','Ждёт оплаты','Просрочено','На сверке'],
      $statusRows,range(1,6),layoutPart:'statuses'); ?>
  <p class="analytics-note">Архив счетов <?= $escape($coverageLabel($ipData['coverage']['invoices'])) ?> · Выписка 1С <?= $escape($coverageLabel($ipData['coverage']['bank'])) ?></p>
</section>
<?php elseif ($ipRentView==='invoices'):
    $statuses=['settled'=>'Погашен','waiting'=>'Ждёт оплаты','overdue'=>'Просрочен','review'=>'На сверке'];
    $invoices=[];
    $invoiceWarnings=$withVatRows=[];
    foreach ($ipData['rows'] as $index=>$row) {
        $invoices[]=[$monthLabel($row['service_month']),$row['invoice_number']??null,workspace_ip_report_date($row['invoice_date']),
            $row['contract_number']??null,$row['tenant']??null,...$amountCells($row),workspace_ip_report_date($row['due_date']??null),
            $statuses[$row['status']],$row['issued_before_month'] ? 'Да' : '—'];
        $withVatRows[$index]=array_combine(range(5,10),$amountCells($row['amounts_with_vat']));
        if (workspace_trip_amount_minor($row['overdue_amount'])>0) $invoiceWarnings[$index]=9;
    } ?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета за аренду</h2></header>
  <p class="analytics-note">Сверху сумма без НДС, под ней серым — сумма с НДС.</p>
  <?php $renderIpTable('Счета',['Месяц услуг','Счёт 1С','Дата счёта','Договор','Арендатор',...$amountLabels,
      'Срок оплаты','Статус','До месяца услуг'],$invoices,range(5,10),alertAmounts:$invoiceWarnings,layoutPart:'invoices',secondaryAmounts:$withVatRows,
      minimumTableWidth:1216,minimumColumnWidths:[80,70,96,50,83,104,104,94,58,77,88,96,68,50]); ?>
  <p class="analytics-note">Суммы за месяц услуг. Прочерк означает, что значение не подтверждено.</p>
</section>
<?php else: ?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Сверка счетов и оплат</h2></header>
  <?php if ($ipData['issues']): ?>
  <?php
    $issues=array_map(static fn(array $row): array=>[
        $row['service_months'] ? implode(', ',array_map($monthLabel,$row['service_months'])) : null,
        $row['invoice_number']??null,$row['tenant']??null,$row['included'] ? 'В сводке' : 'Вне сводки',$row['reason'],
    ],$ipData['issues']);
    $renderIpTable('Сверка счетов и оплат',['Месяц услуг','Счёт 1С','Арендатор','Учёт в сводке','Что проверить'],
        $issues,layoutPart:'review'); ?>
  <?php else: ?>
  <p class="analytics-note">За выбранный период замечаний нет.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
