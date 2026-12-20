<?php
$money=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$months=[];
$monthLinks=[];
$monthWarnings=[];
$totals=[0,0,0,0];
$notes=[];
foreach ($ipReport['monthSummaries'] as $month=>$summary) {
    $values=[$summary['totals']['posted']??null,$summary['totals']['paid']??null,
        $summary['totals']['balance']??null,$summary['collections']['overdue']['amount']??null];
    foreach ($values as $index=>$value) {
        $minor=workspace_trip_amount_minor($value);
        $totals[$index]=$minor===null || $totals[$index]===null ? null : $totals[$index]+$minor;
    }
    $overdue=workspace_trip_amount_minor($values[3]);
    if ($overdue>0) $monthWarnings[count($months)]=4;
    if ($overdue===0) $values[3]=null;
    $months[]=[substr($month,5).'.'.substr($month,0,4),...array_map($money,$values)];
    $monthLinks[]=['id'=>'ip-month-'.$month,'href'=>$ipUrl('variable-expenses',$month)];
    $notes=array_merge($notes,$summary['notes']);
}
$totalValues=array_map(static fn(?int $minor): string=>$money(
    $minor===null ? null : workspace_ip_report_minor_decimal($minor)),$totals);
if ($totals[3]===0) $totalValues[3]='—';
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Переменные расходы по месяцам (без НДС)</h2></header>
  <?php $renderIpTable('Переменные расходы по месяцам',['Месяц','Выставлено','Поступило','Осталось оплатить','Просроченный остаток'],
      $months,[1,2,3,4],['Итого',...$totalValues],alertAmounts:$monthWarnings,layoutPart:'months',
      alertTotalAmount:$totals[3]>0 ? 4 : null,minimumTableWidth:620,minimumColumnWidths:[85,115,115,130,135],
      rowLinks:$monthLinks); ?>
  <?php foreach (array_unique($notes) as $note): ?>
    <p class="analytics-note"><?= $escape($note) ?></p>
  <?php endforeach; ?>
</section>
<?php if (isset($_GET['month'])):
    $selected=$ipReport['month'];
    $monthDialogTitle='Переменные расходы за '.substr($selected,5).'.'.substr($selected,0,4).' (без НДС)';
    [$issuance,$payment]=workspace_ip_expense_amount_rows($ipData);
    $monthDialogRows=[];
    foreach ($issuance+$payment as $label=>$value) $monthDialogRows[]=[$label,$value];
    $monthDialogWarnings=[2=>[0,1],6=>[0,1]];
    $monthDialogNotes=workspace_ip_expense_source_notes($ipData['missing_sources']);
    $monthDialogClose=$ipUrl('variable-expenses').'#ip-month-'.$selected;
    $monthDialogDetails=$ipUrl('variable-expenses',$selected,'month');
    $monthDialogDetailsLabel='Все счета за месяц';
    require __DIR__.'/vitrine-ip-month-dialog.php';
endif; ?>
