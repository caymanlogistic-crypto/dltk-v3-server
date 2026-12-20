<?php
$month=$ipReport['month'];
$expenseColumns=[$ipData['parts']['variable-expenses-part-one'],$ipData['parts']['variable-expenses-part-two'],$ipData];
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$issuanceColumns=[];
$paymentColumns=[];
foreach ($expenseColumns as $column) {
    [$issuance,$payment]=workspace_ip_expense_amount_rows($column);
    $issuanceColumns[]=$issuance;
    $paymentColumns[]=$payment;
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
$standalone=!($ipInMonthPanel??false);
?>
<?php if ($standalone): ?>
<section class="analytics-list">
  <header class="analytics-report-heading">
    <h2>Переменные расходы за <?= $escape(substr($month,5).'.'.substr($month,0,4)) ?> (без НДС)</h2>
    <a class="vitrine-tariff-back" href="<?= $escape($ipUrl('variable-expenses',$month)) ?>">К сводке за месяц</a>
  </header>
<?php endif; ?>
  <h3 class="analytics-appendix-title">Выставление</h3>
  <?php $renderIpTable('Выставление',$headings,$rows($issuanceColumns),[1,2,3],alertAmounts:[2=>$warningCells],layoutPart:'summary'); ?>
<?php if ($standalone): ?>
</section>
<section class="analytics-list">
<?php endif; ?>
  <h3 class="analytics-appendix-title">Оплата</h3>
  <?php $renderIpTable('Оплата',$headings,$rows($paymentColumns),[1,2,3],alertAmounts:[2=>$warningCells],layoutPart:'payments'); ?>
  <?php foreach (workspace_ip_report_source_notes($ipData['missing_sources']) as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
<?php if ($standalone): ?>
</section>
<section class="analytics-list">
<?php endif; ?>
  <h3 class="analytics-appendix-title">Оплата по арендаторам</h3>
  <?php $renderIpTable('Оплата по арендаторам',
      ['Арендатор','Часть','Счёт 1С','Статус','Выставлено','Поступило','Осталось оплатить','Просрочка с'],
      $invoiceRows,[4,5,6],alertAmounts:$overdueAmounts,layoutPart:'invoices',
      minimumTableWidth:$standalone ? 1050 : WORKSPACE_IP_EXPENSE_INVOICES_PANEL_WIDTH,
      minimumColumnWidths:$standalone ? [180,60,120,160,119,119,135,105] : [106,46,88,103,87,84,92,78]); ?>
<?php if ($standalone): ?>
</section>
<?php endif; ?>
