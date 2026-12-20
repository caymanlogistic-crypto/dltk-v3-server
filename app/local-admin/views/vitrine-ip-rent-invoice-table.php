<?php
$statuses=['settled'=>'Погашен','waiting'=>'Ждёт оплаты','overdue'=>'Просрочен'];
$unknownStatuses=['paid'=>'Оплачен','unpaid'=>'Не оплачен, срок не указан','partial'=>'Частично оплачен, срок не указан','unknown'=>'Нет данных об оплате'];
$monthPanel=$ipInMonthPanel??false;
$invoiceRows=$ipData['rows'];
if ($selectedData!==null) {
    $invoiceRows=array_filter($invoiceRows,static fn(array $row): bool=>$row['service_month']===$selected);
}
if ($monthPanel) {
    $invoiceRows=workspace_ip_report_invoices_by_tenant($invoiceRows,'status','settled');
}
$invoices=[];
$invoiceWarnings=$withVatRows=[];
foreach ($invoiceRows as $row) {
    $index=count($invoices);
    if (workspace_trip_amount_minor($row['overdue_amount'])>0) $invoiceWarnings[$index]=$monthPanel ? 5 : 9;
    if ($monthPanel) {
        $invoices[]=[$row['invoice_number']??null,workspace_ip_report_date($row['invoice_date']),$row['tenant']??null,
            $money($row['issued_amount']),$money($row['paid_amount']),$money($row['overdue_amount'])];
        continue;
    }
    $status=$row['status']==='waiting' && empty($row['due_date'])
        ? $unknownStatuses[$row['payment_status']] : ($statuses[$row['status']]??$unknownStatuses[$row['payment_status']]);
    $invoices[]=[$monthLabel($row['service_month']),$row['invoice_number']??null,workspace_ip_report_date($row['invoice_date']),
        $row['contract_number']??null,$row['tenant']??null,...$amountCells($row),workspace_ip_report_date($row['due_date']??null),
        $status,$row['issued_before_month'] ? 'Да' : '—'];
    $withVatRows[$index]=array_combine(range(5,10),$amountCells($row['amounts_with_vat']));
}
if ($monthPanel) {
    $renderIpTable('Счета',['Счёт 1С','Дата счёта','Арендатор','Выставлено','Оплачено по 1С','Просрочено'],
        $invoices,[3,4,5],alertAmounts:$invoiceWarnings,layoutPart:'month-invoices',
        minimumTableWidth:WORKSPACE_IP_RENT_INVOICES_PANEL_WIDTH,minimumColumnWidths:[99,92,122,95,105,95]);
} else {
    $renderIpTable('Счета',['Месяц услуг','Счёт 1С','Дата счёта','Договор','Арендатор',...$amountLabels,
        'Срок оплаты','Статус','До месяца услуг'],$invoices,range(5,10),alertAmounts:$invoiceWarnings,layoutPart:'invoices',secondaryAmounts:$withVatRows,
        minimumTableWidth:1700,minimumColumnWidths:[80,100,96,75,120,147,147,137,138,138,140,96,130,80]);
}
