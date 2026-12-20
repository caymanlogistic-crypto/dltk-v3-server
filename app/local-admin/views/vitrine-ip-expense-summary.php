<?php
$month=$ipReport['month'];
$calculation=false;
$expenseColumns=[$ipData['parts']['variable-expenses-part-one'],$ipData['parts']['variable-expenses-part-two'],$ipData];
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$summaries=[];
foreach ($expenseColumns as $column) {
    $totals=$column['totals'];
    $collections=$column['collections'];
    $summaries[]=[
        $money($totals['allocated_charges']??null),
        $money($totals['reimbursable']??null),
        $money($totals['noncompensated']??null),
        $column['invoice_count'],
        $money($totals['posted']??null),
        $money($totals['paid']??null),
        $money($totals['balance']??null),
        $collections['paid']['invoice_count']??null,
        $collections['waiting']['invoice_count']??null,
        $money($collections['overdue']['amount']??null),
        $money($totals['without_compensation']??null),
        $column['closing_documents']['confirmed_count']??null,
    ];
}
$labels=['Начислено к распределению','Доля арендаторов по расчёту','Расходы за дни без аренды',
    'Выставлено счетов, шт.','Выставлено','Оплачено, включая частичные оплаты',
    'Остаток к оплате','Полностью оплачено, шт.','Ждут оплаты, шт.','Просрочено','Осталось без компенсации','Подтверждённые УПД, шт.'];
$summaryRows=[];
foreach ($labels as $index=>$label) $summaryRows[]=[$label,...array_column($summaries,$index)];
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Переменные расходы</h2></header>
  <?php require __DIR__.'/vitrine-ip-expense-months.php'; ?>
  <p class="analytics-note">Расчётный месяц <?= $escape(substr($month,5).'.'.substr($month,0,4)) ?>. Суммы без НДС.</p>
  <?php $renderIpTable('Итоги по двум частям',['Показатель','Часть 1','Часть 2','Итого'],$summaryRows,[1,2,3],layoutPart:'summary'); ?>
  <?php foreach ($ipData['missing_sources'] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
