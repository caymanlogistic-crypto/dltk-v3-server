<?php
$month=$ipReport['month'];
$expenseColumns=[$ipData['parts']['variable-expenses-part-one'],$ipData['parts']['variable-expenses-part-two'],$ipData];
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$moneyWithoutZero=static function(mixed $value) use ($money): string {
    $formatted=$money($value);
    return $formatted==='0 ₽' ? '—' : $formatted;
};
$issuanceColumns=[];
$paymentColumns=[];
foreach ($expenseColumns as $column) {
    $totals=$column['totals'];
    $collections=$column['collections'];
    $issuanceColumns[]=[
        'Всего расходов по расчёту'=>$money($totals['allocated_charges']??null),
        'К возмещению арендаторами по расчёту'=>$money($totals['reimbursable']??null),
        'Расходы за дни без аренды'=>$moneyWithoutZero($totals['noncompensated']??null),
        'Сумма выставленных счетов'=>$money($totals['posted']??null),
    ];
    $paymentColumns[]=[
        'Поступило по счетам'=>$money($totals['paid']??null),
        'Остаток без просрочки'=>$money($collections['waiting']['amount']??null),
        'Просроченный остаток'=>$moneyWithoutZero($collections['overdue']['amount']??null),
        'Всего осталось оплатить'=>$money($totals['balance']??null),
    ];
}
$rows=static function(array $columns): array {
    $rows=[];
    foreach (array_keys($columns[0]) as $label) $rows[]=[$label,...array_column($columns,$label)];
    return $rows;
};
$headings=['Показатель','Часть 1','Часть 2','Итого'];
$warningCells=[0,1,2,3];
$invoiceGroups=['overdue'=>[],'waiting'=>[],'review'=>[],'paid'=>[]];
foreach ($ipData['rows'] as $entry) {
    $invoice=$entry['invoice']??[];
    if (($invoice['state']??null)!=='posted') continue;
    $collection=$entry['collection_status']??'review';
    if (!isset($invoiceGroups[$collection])) $collection='review';
    $payment=$entry['payment_status']??'unknown';
    $status=match ($collection) {
        'overdue'=>$payment==='partial' ? 'Оплачено частично · остаток просрочен' : 'Просрочено',
        'waiting'=>$payment==='partial' ? 'Оплачено частично · ждём остаток' : 'Ждём оплату',
        'paid'=>'Оплачено полностью',
        default=>$payment==='unknown' ? 'Нет данных об оплате' : 'Срок оплаты не определён',
    };
    $invoiceGroups[$collection][]=[
        $entry['tenant']??null,
        $entry['expense_part']??null,
        $invoice['number']??null,
        $status,
        $money($invoice['amount_before_vat']??null),
        $money($entry['paid']??null),
        $money($entry['balance']??null),
        $collection==='overdue' ? workspace_ip_report_date($entry['overdue_from']??null) : null,
    ];
}
$invoiceRows=array_merge(...array_values($invoiceGroups));
$overdueAmounts=array_fill(0,count($invoiceGroups['overdue']),6);
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Переменные расходы</h2></header>
  <?php require __DIR__.'/vitrine-ip-expense-months.php'; ?>
  <p class="analytics-note">Расчётный месяц <?= $escape(substr($month,5).'.'.substr($month,0,4)) ?>. Суммы без НДС.</p>
  <h3 class="analytics-appendix-title">Выставление</h3>
  <?php $renderIpTable('Выставление',$headings,$rows($issuanceColumns),[1,2,3],alertAmounts:[2=>$warningCells],layoutPart:'summary'); ?>
</section>
<section class="analytics-list">
  <h3 class="analytics-appendix-title">Оплата</h3>
  <?php $renderIpTable('Оплата',$headings,$rows($paymentColumns),[1,2,3],alertAmounts:[2=>$warningCells],layoutPart:'payments'); ?>
  <?php foreach ($ipData['missing_sources'] as $sourceGap): ?>
    <?php if (str_starts_with($sourceGap,'Покрытие исходных дат счетов 1С начинается ')) continue; ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
<section class="analytics-list">
  <h3 class="analytics-appendix-title">Оплата по арендаторам</h3>
  <?php $renderIpTable('Оплата по арендаторам',
      ['Арендатор','Часть','Счёт 1С','Статус','Выставлено','Поступило','Осталось оплатить','Просрочка с'],
      $invoiceRows,[4,5,6],alertAmounts:$overdueAmounts,layoutPart:'invoices',
      minimumTableWidth:1050,minimumColumnWidths:[180,60,120,160,119,119,135,105]); ?>
</section>
