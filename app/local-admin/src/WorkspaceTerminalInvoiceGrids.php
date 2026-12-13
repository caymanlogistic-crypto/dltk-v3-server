<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceTerminalInvoices.php';

function terminal_invoice_grid(bool $details): array {
    $table=terminal_invoices_access();
    $labels=$details
        ? ['A'=>'Услуга','B'=>'Контейнер','C'=>'Дата услуги','D'=>'Рейс','E'=>'Предъявлено','F'=>'Терминал · план',
            'G'=>'Разница, ₽','H'=>'Клиенту · план','I'=>'Клиенту · факт','J'=>'Счёт клиенту']
        : ['A'=>'Счёт','B'=>'Дата счёта','C'=>'Терминал','D'=>'Рейсов','E'=>'Сумма, ₽','F'=>'Статус'];
    $columns=[];
    foreach ($labels as $letter=>$label) $columns[]=['letter'=>$letter,'label'=>$label];
    $key=$details ? 'terminal-invoice-lines' : 'terminal-invoices';
    return ['id'=>$table['id'],'slug'=>$key,'sourceTable'=>'vyvoz','directoryKey'=>$key,
        'title'=>$details ? 'Позиции счёта терминала' : 'Счета терминалов','columns'=>$columns];
}

function terminal_invoice_preferences(array $grid,?array $body=null): array {
    $settings=workspace_preferences($grid,$body);
    $widths=$grid['slug']==='terminal-invoice-lines'
        ? ['A'=>180,'B'=>120,'C'=>118,'D'=>210,'E'=>107,'F'=>125,'G'=>98,'H'=>122,'I'=>130,'J'=>150]
        : ['A'=>146,'B'=>114,'C'=>245,'D'=>88,'E'=>128,'F'=>150];
    $stored=$settings['layoutDefaults']['settings']['widths']??[];
    $settings['layoutDefaults']['settings']['widths']=$stored+$widths;
    return $settings;
}
