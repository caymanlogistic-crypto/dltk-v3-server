<?php
$statuses=['settled'=>'Погашен','waiting'=>'Ждёт оплаты','overdue'=>'Просрочен'];
$unknownStatuses=['paid'=>'Оплачен','unpaid'=>'Не оплачен, срок не указан','partial'=>'Частично оплачен, срок не указан','unknown'=>'Нет данных об оплате'];
$showVatLines=!($ipInMonthPanel??false);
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
    if ($showVatLines) $withVatRows[$index]=array_combine(range(5,10),$amountCells($row['amounts_with_vat']));
    if (workspace_trip_amount_minor($row['overdue_amount'])>0) $invoiceWarnings[$index]=9;
}
?>
<?php $renderIpTable('Счета',['Месяц услуг','Счёт 1С','Дата счёта','Договор','Арендатор',...$amountLabels,
    'Срок оплаты','Статус','До месяца услуг'],$invoices,range(5,10),alertAmounts:$invoiceWarnings,layoutPart:'invoices',secondaryAmounts:$withVatRows,
    minimumTableWidth:1700,minimumColumnWidths:[80,100,96,75,120,147,147,137,138,138,140,96,130,80]); ?>
