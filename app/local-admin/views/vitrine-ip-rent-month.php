<?php
$headings=['Показатель','Сумма'];
$overdue=$selectedData['overdue_amount'];
$overdueMinor=workspace_trip_amount_minor($overdue);
$paymentRows=[
    ['Оплачено по 1С',$money($selectedData['paid_amount'])],
    ['Ждёт оплаты',$money($selectedData['waiting_amount'])],
    ['Просроченный остаток',$overdueMinor===0 ? '—' : $money($overdue)],
    ['Всего осталось оплатить',$money($selectedData['balance'])],
];
?>
<h3 class="analytics-appendix-title">Выставление</h3>
<?php $renderIpTable('Выставление',$headings,[['Сумма выставленных счетов',$money($selectedData['issued_amount'])]],
    [1],layoutPart:'month-issuance',minimumTableWidth:330,minimumColumnWidths:[190,140]); ?>
<h3 class="analytics-appendix-title">Оплата</h3>
<?php $renderIpTable('Оплата',$headings,$paymentRows,[1],alertAmounts:$overdueMinor>0 ? [2=>[0,1]] : [],
    layoutPart:'month-payments',minimumTableWidth:330,minimumColumnWidths:[190,140]); ?>
<h3 class="analytics-appendix-title">Оплата по арендаторам</h3>
<?php require __DIR__.'/vitrine-ip-rent-invoice-table.php'; ?>
