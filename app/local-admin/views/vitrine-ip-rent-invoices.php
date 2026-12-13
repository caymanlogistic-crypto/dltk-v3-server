<?php
$monthLabel=static fn(string $month): string=>substr($month,5).'.'.substr($month,0,4);
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$amountColumns=['issued_amount','paid_amount','erp_without_bank_amount','waiting_amount','overdue_amount','review_amount'];
$amountLabels=['Выставлено','Оплачено по 1С','Погашено в ERP без выписки 1С','Ждёт оплаты','Просрочено','На сверке'];
$amountCells=static fn(array $row): array=>array_map(static fn(string $key): string=>$money($row[$key]),$amountColumns);
$statuses=['settled'=>'Погашен','waiting'=>'Ждёт оплаты','overdue'=>'Просрочен','review'=>'На сверке'];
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
$invoices=[];
$invoiceWarnings=[];
foreach ($ipData['rows'] as $index=>$row) {
    $invoices[]=[$monthLabel($row['service_month']),$row['invoice_number']??null,workspace_ip_report_date($row['invoice_date']),
        $row['contract_number']??null,$row['tenant']??null,...$amountCells($row),workspace_ip_report_date($row['due_date']??null),
        $statuses[$row['status']],$row['issued_before_month'] ? 'Да' : '—'];
    if (workspace_trip_amount_minor($row['overdue_amount'])>0) $invoiceWarnings[$index]=9;
}
$totals=$ipData['totals'];
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Счета за аренду</h2></header>
  <form class="ws-toolbar" method="get" action="<?= $escape($viewUrl('/ip-reports')) ?>" data-ip-rent-period>
    <input type="hidden" name="report" value="monthly-rent-invoices">
    <?php if ($ipWidthScope==='system'): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
    <label class="ws-field">Месяц с
      <input class="ws-input" type="month" name="from" value="<?= $escape($ipReport['from']) ?>" required>
    </label>
    <label class="ws-field">Месяц по
      <input class="ws-input" type="month" name="to" value="<?= $escape($ipReport['to']) ?>" required>
    </label>
    <button class="btn" type="submit">Показать</button>
  </form>
  <p class="analytics-note">Архив счетов <?= $escape($coverageLabel($ipData['coverage']['invoices'])) ?> · Выписка 1С <?= $escape($coverageLabel($ipData['coverage']['bank'])) ?></p>
  <h3 class="analytics-appendix-title">Отчёт по месяцам услуг</h3>
  <p class="analytics-note">Суммы с НДС по счетам. В итоге указано число уникальных счетов за период.</p>
  <?php $renderIpTable('Отчёт по месяцам услуг',['Месяц услуг','Выставлено, шт.',...$amountLabels,'Контроль'],
      $months,range(1,8),['Итого',$totals['distinct_invoice_count'],...$amountCells($totals),$money($totals['difference'])],
      alertAmounts:$monthWarnings,layoutPart:'months',alertTotalAmount:workspace_trip_amount_minor($totals['overdue_amount'])>0 ? 6 : null); ?>
  <h3 class="analytics-appendix-title">Счета по статусам, шт.</h3>
  <?php $renderIpTable('Счета по статусам',['Месяц услуг','Выставлено','Из них до начала месяца услуг','Погашено','Ждёт оплаты','Просрочено','На сверке'],
      $statusRows,range(1,6),layoutPart:'statuses'); ?>
  <h3 class="analytics-appendix-title">Счета</h3>
  <p class="analytics-note">В строке указана сумма за месяц услуг. Прочерк в оплате или сроке означает, что значение не подтверждено.</p>
  <?php $renderIpTable('Счета',['Месяц услуг','Счёт 1С','Дата счёта','Договор','Арендатор',...$amountLabels,
      'Срок оплаты','Статус','До месяца услуг'],$invoices,range(5,10),alertAmounts:$invoiceWarnings,layoutPart:'invoices'); ?>
  <?php if ($ipData['issues']): ?>
  <h3 class="analytics-appendix-title">Сверка счетов и оплат</h3>
  <?php
    $issues=array_map(static fn(array $row): array=>[
        $row['service_months'] ? implode(', ',array_map($monthLabel,$row['service_months'])) : null,
        $row['invoice_number']??null,$row['tenant']??null,$row['included'] ? 'В сводке' : 'Вне сводки',$row['reason'],
    ],$ipData['issues']);
    $renderIpTable('Сверка счетов и оплат',['Месяц услуг','Счёт 1С','Арендатор','Учёт в сводке','Что проверить'],
        $issues,layoutPart:'review'); ?>
  <?php endif; ?>
</section>
