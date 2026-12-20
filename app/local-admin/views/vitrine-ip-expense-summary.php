<?php
$month=$ipReport['month'];
$expenseColumns=[$ipData['parts']['variable-expenses-part-one'],$ipData['parts']['variable-expenses-part-two'],$ipData];
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$issuanceColumns=[];
$paymentColumns=[];
foreach ($expenseColumns as $column) {
    $totals=$column['totals'];
    $collections=$column['collections'];
    $issuanceColumns[]=[
        'Начислено к распределению'=>$money($totals['allocated_charges']??null),
        'Доля арендаторов по расчёту'=>$money($totals['reimbursable']??null),
        'Расходы за дни без аренды'=>$money($totals['noncompensated']??null),
        'Выставлено счетов, шт.'=>$column['invoice_count'],
        'Выставлено'=>$money($totals['posted']??null),
        'Подтверждённые УПД, шт.'=>$column['closing_documents']['confirmed_count']??null,
    ];
    $paymentColumns[]=[
        'Оплачено, включая частичные оплаты'=>$money($totals['paid']??null),
        'Полностью оплачено, шт.'=>$collections['paid']['invoice_count']??null,
        'Ждут оплаты, шт.'=>$collections['waiting']['invoice_count']??null,
        'Просрочено'=>$money($collections['overdue']['amount']??null),
        'Остаток к оплате'=>$money($totals['balance']??null),
    ];
}
$rows=static function(array $columns): array {
    $rows=[];
    foreach (array_keys($columns[0]) as $label) $rows[]=[$label,...array_column($columns,$label)];
    return $rows;
};
$headings=['Показатель','Часть 1','Часть 2','Итого'];
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Переменные расходы</h2></header>
  <?php require __DIR__.'/vitrine-ip-expense-months.php'; ?>
  <p class="analytics-note">Расчётный месяц <?= $escape(substr($month,5).'.'.substr($month,0,4)) ?>. Суммы без НДС.</p>
  <h3 class="analytics-appendix-title">Выставление</h3>
  <?php $renderIpTable('Выставление',$headings,$rows($issuanceColumns),[1,2,3],layoutPart:'summary'); ?>
</section>
<section class="analytics-list">
  <h3 class="analytics-appendix-title">Оплата</h3>
  <?php $renderIpTable('Оплата',$headings,$rows($paymentColumns),[1,2,3],layoutPart:'payments'); ?>
  <?php foreach ($ipData['missing_sources'] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
