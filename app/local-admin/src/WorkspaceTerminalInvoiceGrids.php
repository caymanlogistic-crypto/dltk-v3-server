<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceTerminalInvoices.php';

function terminal_invoice_grid(bool $details,bool $received=false,bool $invoiceConnection=false): array {
    if ($received) {
        require_once __DIR__.'/WorkspaceTerminalReceived.php';
        if (!$invoiceConnection) crone_require_admin();
    }
    if ($invoiceConnection) {
        require_once __DIR__.'/WorkspaceDiadocRateAccess.php';
        diadoc_rate_require_tab('terminals');
        $table=workspace_table('vyvoz');
    } else $table=terminal_invoices_access();
    $labels=$received ? ['A'=>'Дата документа','B'=>'Документ','C'=>'Терминал','D'=>'Контейнеры','E'=>'Рейсы','F'=>'Статус','G'=>'Оригинал'] : ($details
        ? ['A'=>'Услуга','B'=>'Контейнер','C'=>'Дата услуги','D'=>'Рейс','E'=>'Предъявлено','F'=>'Терминал · план',
            'G'=>'Разница, ₽','H'=>'Клиенту · план','I'=>'Клиенту · факт','J'=>'Счёт клиенту']
        : ['A'=>'Счёт','B'=>'Дата счёта','C'=>'Терминал','D'=>'Рейсов','E'=>'Сумма, ₽','F'=>'Статус']);
    if ($invoiceConnection) {
        $labels['A']='Дата в Диадоке';
        $labels['D']='ИНН поставщика';
        $labels['E']='Вид документа';
        $original=$labels['G'];
        unset($labels['G']);
        $labels+=['H'=>'Найдены соответствия','I'=>'Услуги по рейсам новой базы','J'=>'Разнесение ставок','G'=>$original];
    }
    $columns=[];
    foreach ($labels as $letter=>$label) $columns[]=['letter'=>$letter,'label'=>$label];
    $key=$invoiceConnection ? 'diadoc-invoice-terminals'
        : ($received ? 'terminal-received-invoices' : ($details ? 'terminal-invoice-lines' : 'terminal-invoices'));
    return ['id'=>$table['id'],'slug'=>$key,'sourceTable'=>'vyvoz','directoryKey'=>$key,
        'title'=>$received ? 'Полученные счета терминалов' : ($details ? 'Позиции счёта терминала' : 'Счета терминалов'),'columns'=>$columns]
        +($invoiceConnection ? ['columnOrderVersion'=>3,'columnOrderAfter'=>['F'=>['H'],'H'=>['I'],'I'=>['J']]] : []);
}

function terminal_invoice_preferences(array $grid,?array $body=null): array {
    $settings=workspace_preferences($grid,$body);
    $widths=in_array($grid['slug'],['terminal-received-invoices','diadoc-invoice-terminals'],true)
        ? ['A'=>125,'B'=>240,'C'=>180,'D'=>160,'E'=>$grid['slug']==='diadoc-invoice-terminals' ? 145 : 276,'F'=>145,'G'=>125] : ($grid['slug']==='terminal-invoice-lines'
        ? ['A'=>180,'B'=>120,'C'=>118,'D'=>210,'E'=>107,'F'=>125,'G'=>98,'H'=>122,'I'=>130,'J'=>150]
        : ['A'=>146,'B'=>114,'C'=>245,'D'=>88,'E'=>128,'F'=>150]);
    $stored=$settings['layoutDefaults']['settings']['widths']??[];
    if ($grid['slug']==='diadoc-invoice-terminals') $widths+=['H'=>174,'I'=>228,'J'=>166];
    $settings['layoutDefaults']['settings']['widths']=$stored+$widths;
    return $settings;
}
