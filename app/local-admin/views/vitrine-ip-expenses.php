<?php
$ipMoney=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$calculation=$ipCalculation;
$month=$ipReport['month'];
$partTwo=$ipSelected==='variable-expenses-part-two';
$totals=$ipData['totals'];
$collections=$ipData['collections']??[];
$paymentDate=$ipData['payment_as_of']??null;
$supplierTotals=$ipData['supplier_totals']??[];
$receiptsExpected=(int)($supplierTotals['expected']??0);
$hasReceiptAmounts=$receiptsExpected===0 || (int)($supplierTotals['missing']??0)<$receiptsExpected;
$requiresReview=array_sum($ipData['incomplete']??[]) || ($collections['review']['invoice_count']??0)>0;
$labels=['paid'=>'Оплачено','waiting'=>'Ждёт оплаты','overdue'=>'Просрочено','review'=>'Нет данных'];
$unknownLabels=['paid'=>'Оплачено','unpaid'=>'Не оплачено, срок не указан','partial'=>'Частично оплачено, срок не указан','unknown'=>'Нет данных об оплате'];
$postedRows=array_values(array_filter($ipData['rows'],static fn(array $row): bool=>($row['invoice']['state']??null)==='posted'));
$invoiceCount=($ipData['invoices_complete']??false) ? count($postedRows) : null;
$checks=workspace_ip_expense_controls($ipData,$invoiceCount);
$knownChecks=array_filter($checks,static fn(?int $value): bool=>$value!==null);
$checkLabel=array_filter($knownChecks) ? 'Проверить' : (count($knownChecks)<count($checks) ? 'Недостаточно данных' : 'Сходятся');
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2><?= $escape(WORKSPACE_IP_REPORTS[$ipSelected]) ?></h2></header>
  <?php if (count($ipReport['months'])>1): ?>
  <nav class="vitrine-catalog-actions" aria-label="Расчётный месяц">
    <?php foreach ($ipReport['months'] as $availableMonth): ?>
      <a class="vitrine-tariff-back analytics-tab<?= $availableMonth===$month ? ' is-active' : '' ?>"
         href="<?= $escape($ipUrl($ipSelected,$availableMonth,$calculation)) ?>"<?= $availableMonth===$month ? ' aria-current="page"' : '' ?>>
         <?= $escape(substr($availableMonth,5).'.'.substr($availableMonth,0,4)) ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <p class="analytics-note">Источник — 1С. Основные суммы без НДС.</p>
  <?php if (!$calculation):
    $receiptTotal=workspace_ip_expense_receipt_total($totals);
    $beforeVat=workspace_trip_amount_minor($totals['posted_before_vat']??null);
    $allocated=workspace_ip_report_minor_label($receiptTotal??workspace_trip_amount_minor($totals['allocated_charges']??null));
    $uncompensated=$receiptTotal===null ? $ipMoney($totals['without_compensation']??null)
        : workspace_ip_report_minor_label($beforeVat===null ? null : $receiptTotal-$beforeVat);
    $summary=[
        ['Всего начислено к распределению',null,$hasReceiptAmounts ? $allocated : null],
        ['Перевыставлено арендаторам до НДС ИП',null,$ipMoney($totals['posted_before_vat']??null)],
        ['Осталось без компенсации',null,$hasReceiptAmounts ? $uncompensated : null],
    ];
    $renderIpTable('Начисления и счета',['Показатель','Счетов','Сумма, ₽'],$summary,[1,2],
        ['Всего выставлено без НДС',$invoiceCount,$ipMoney($totals['posted']??null)],layoutPart:'charges');
    $paidCount=isset($collections['paid']['invoice_count']) ? (int)$collections['paid']['invoice_count'] : null;
    $fullyPaid=workspace_ip_report_minor_label(workspace_ip_fully_paid_total($postedRows,$paidCount));
    $payments=[
        ['Поступило оплат, включая частичные',null,$ipMoney($totals['paid']??null)],
        ['Полностью оплачено',$paidCount,$fullyPaid],
        ['Ждёт оплаты',$collections['waiting']['invoice_count']??null,$ipMoney($collections['waiting']['amount']??null)],
    ];
    $overdueRow=count($payments);
    $payments[]=['Просрочено',$collections['overdue']['invoice_count']??null,$ipMoney($collections['overdue']['amount']??null)];
    if ($collections['review']['invoice_count']??0) {
        $unknown=$collections['review']['unknown_balance_count']??0;
        $reviewCount=$collections['review']['invoice_count'];
        $payments[]=['Нет данных об оплате',$reviewCount,
            $unknown===0 ? $ipMoney($collections['review']['amount']??$collections['review']['known_balance']??null) : null];
    }
  ?>
  <h3 class="analytics-appendix-title">Оплата счетов</h3>
  <?php $renderIpTable('Оплата счетов',['Показатель','Счетов','Сумма, ₽'],$payments,[1,2],
      ['Остаток к оплате',null,$ipMoney($totals['balance']??null)],
      alertAmounts:workspace_trip_amount_minor($collections['overdue']['amount']??null)>0 ? [$overdueRow=>2] : [],layoutPart:'payments'); ?>
  <?php if ($partTwo): $closing=$ipData['closing_documents']; ?>
    <h3 class="analytics-appendix-title">Закрывающие документы 1С</h3>
    <?php $renderIpTable('Закрывающие документы 1С',['Показатель','Количество'],[
        ['Счета с подтверждённым УПД',$closing['confirmed_count']],
        ['Счета только с реализацией',$closing['realization_only_count']],
        ['Счета без найденных закрывающих документов',$closing['not_found_count']],
        ['Счета с неизвестным статусом УПД',$closing['unknown_count']],
        ['Проведено реализаций',$closing['realizations_count']],
        ['Выставлено счетов-фактур',$closing['issued_invoices_count']],
    ],[1],layoutPart:'closing-summary'); ?>
  <?php endif; ?>
  <p class="analytics-note"><strong>Контроль начислений, НДС и оплат</strong> · <?= $escape($checkLabel) ?>.</p>
  <p class="analytics-note">К распределению входят текущие начисления и положительные перерасчёты поставщиков.</p>
  <?php else:
    $calcRows=[
        ['Текущие начисления',$hasReceiptAmounts ? $ipMoney($totals['current_charges']??null) : null],
        ['Положительные перерасчёты',$hasReceiptAmounts ? $ipMoney($totals['positive_adjustments']??null) : null],
        ['Отрицательные перерасчёты',$hasReceiptAmounts ? $ipMoney($totals['negative_adjustments']??null) : null],
        ['Доля арендаторов по расчёту',$ipMoney($totals['reimbursable']??null)],
        ['Расходы за дни без аренды',$ipMoney($totals['noncompensated']??null)],
        ['Регистр оплат 1С по дату',workspace_ip_report_date($paymentDate)],
        ['Рабочих дней до просрочки',$ipData['overdue_business_days']??null],
    ];
    $invoiceRows=$grossInvoiceRows=[];
    foreach ($postedRows as $row) {
        $invoice=$row['invoice'];
        $status=$row['collection_status']??'review';
        $net=isset($invoice['amount_before_vat']) ? $ipMoney($invoice['amount_before_vat'])
            : workspace_ip_report_minor_label(workspace_ip_expense_difference($invoice['amount']??null,$invoice['vat']??null));
        $due=in_array($status,['waiting','overdue'],true) ? workspace_ip_report_date($row['overdue_from']??null) : null;
        $label=$status==='review' || ($status==='waiting' && empty($row['overdue_from']))
            ? $unknownLabels[$row['payment_status']] : ($labels[$status]??$labels['review']);
        $invoiceRows[]=[$invoice['number']??null,workspace_ip_report_date($invoice['date']??null),$net,
            $ipMoney($invoice['vat']??null),$ipMoney($invoice['amount']??null),$ipMoney($row['paid']??null),
            $ipMoney($row['balance']??null),$due,$label];
        $grossInvoiceRows[]=[5=>$ipMoney($row['amounts_with_vat']['paid']??null),
            6=>$ipMoney($row['amounts_with_vat']['balance']??null)];
    }
    $invoiceTotal=['Итого по счетам · '.($invoiceCount??'—'),null,$ipMoney($totals['posted_before_vat']??null),
        $ipMoney($totals['posted_vat']??null),$ipMoney($totals['amounts_with_vat']['posted']??null),$ipMoney($totals['paid']??null),
        $ipMoney($totals['balance']??null),'',''];
  ?>
  <?php $renderIpTable('Квитанции и расчёт аренды',['Квитанции и расчёт аренды','Значение'],$calcRows,[1],layoutPart:'rental-cost'); ?>
  <h3 class="analytics-appendix-title">Счета 1С</h3>
  <?php $renderIpTable('Счета 1С',
      ['Счёт 1С','Дата счёта','До НДС','НДС','С НДС','Оплачено','Остаток','Просрочка с, если не оплачен','Статус'],
      $invoiceRows,[2,3,4,5,6],$invoiceTotal,[],2,layoutPart:'invoices',secondaryAmounts:$grossInvoiceRows,
      minimumTableWidth:1200,minimumColumnWidths:[112,96,108,90,110,132,132,140,130]); ?>
  <?php if ($partTwo):
    $closingStatuses=['confirmed'=>'УПД подтверждён','realization_only'=>'Только реализация',
        'not_found'=>'Документы не найдены','unknown'=>'Нет данных'];
    $documentLabel=static fn(array $documents): ?string=>$documents ? implode(' · ',array_map(
        static fn(array $document): string=>($document['number']??'—').' от '.workspace_ip_report_date($document['date']),$documents)) : null;
    $closingRows=[];
    foreach ($postedRows as $row) {
        $closing=$row['closing_documents'];
        $closingRows[]=[$row['invoice']['number']??null,$row['tenant']??null,$documentLabel($closing['realizations']),
            $documentLabel($closing['issued_invoices']),$closingStatuses[$closing['status']]];
    }
  ?>
    <h3 class="analytics-appendix-title">Закрывающие документы 1С</h3>
    <?php $renderIpTable('Закрывающие документы 1С',['Счёт 1С','Арендатор','Реализация 1С','Счёт-фактура 1С','Статус УПД'],
        $closingRows,layoutPart:'closing-documents',minimumTableWidth:920,minimumColumnWidths:[105,150,180,180,140]); ?>
    <p class="analytics-note">Суммы начисления и оплаты учитываются по счетам 1С. Здесь показаны закрывающие документы по ним.</p>
  <?php endif; ?>
  <h3 class="analytics-appendix-title">Контрольные разницы</h3>
  <?php $renderIpTable('Контрольные разницы',['Проверка','Разница'],[
      ['Начисления и распределение',workspace_ip_report_minor_label($checks[0])],
      ['Счета до НДС и с НДС',workspace_ip_report_minor_label($checks[1])],
      ['Счета и суммы по статусам',workspace_ip_report_minor_label($checks[2])],
      ['Счета и количество по статусам',$checks[3]],
  ],[1],layoutPart:'checks'); ?>
  <?php endif; ?>
  <?php if ($requiresReview): ?>
    <p class="analytics-note"><strong>Часть данных в 1С отсутствует.</strong> Прочерк означает, что показатель не определён.</p>
  <?php endif; ?>
  <?php foreach ($ipData['missing_sources']??[] as $sourceGap): ?>
    <p class="analytics-note"><?= $escape($sourceGap) ?></p>
  <?php endforeach; ?>
</section>
