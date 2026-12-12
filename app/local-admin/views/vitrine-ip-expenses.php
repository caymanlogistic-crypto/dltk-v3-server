<?php
$ipMoney=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$calculation=($_GET['view']??null)==='calculation';
$month=$ipReport['month'];
$totals=$ipData['totals'];
$collections=$ipData['collections']??[];
$paymentDate=$ipData['payment_as_of']??null;
$coverage=$ipData['bank_coverage']??[];
$coverageStart=workspace_ip_report_date($coverage['first_date']??null);
$coverageEnd=workspace_ip_report_date($coverage['last_date']??null);
$finishedAt=$coverage['finished_at']??null;
$loadedAt=is_string($finishedAt) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/',$finishedAt)
    ? workspace_ip_report_date(substr($finishedAt,0,10)).', '.substr($finishedAt,11,5).' МСК' : null;
$supplierTotals=$ipData['supplier_totals']??[];
$receipts=isset($supplierTotals['received'],$supplierTotals['expected'])
    ? $supplierTotals['received'].' из '.$supplierTotals['expected'] : '—';
$receiptsExpected=(int)($supplierTotals['expected']??0);
$hasReceiptAmounts=$receiptsExpected===0 || (int)($supplierTotals['missing']??0)<$receiptsExpected;
$requiresReview=array_sum($ipData['incomplete']??[]) || ($collections['review']['invoice_count']??0)>0;
$labels=['paid'=>'Оплачено','waiting'=>'Ждёт оплаты','overdue'=>'Просрочено','review'=>'На сверке'];
$postedRows=array_values(array_filter($ipData['rows'],static fn(array $row): bool=>($row['invoice']['state']??null)==='posted'));
$invoiceCount=count($postedRows);
$checks=workspace_ip_expense_controls($ipData,$invoiceCount);
$knownChecks=array_filter($checks,static fn(?int $value): bool=>$value!==null);
$checkLabel=array_filter($knownChecks) ? 'Проверить' : (count($knownChecks)<count($checks) ? 'На сверке' : 'Сходятся');
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Переменные расходы · часть 1</h2></header>
  <nav class="vitrine-catalog-actions" aria-label="Листы переменных расходов">
    <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($ipUrl($ipSelected,$month)) ?>"<?= !$calculation ? ' aria-current="page"' : '' ?>>
      <?php if (!$calculation): ?><strong>Отчёт</strong><?php else: ?>Отчёт<?php endif; ?>
    </a>
    <span class="cell-muted" aria-hidden="true">│</span>
    <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($ipUrl($ipSelected,$month,true)) ?>"<?= $calculation ? ' aria-current="page"' : '' ?>>
      <?php if ($calculation): ?><strong>Расчёт</strong><?php else: ?>Расчёт<?php endif; ?>
    </a>
  </nav>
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
  <p class="analytics-note">ИП Яковлев А. А. · Период <?= $escape(substr($month,5).'.'.substr($month,0,4)) ?>.
    Расчёт на <?= $escape(workspace_ip_report_date($ipData['as_of'])) ?>.
  </p>
  <p class="analytics-note">Квитанции <?= $escape($receipts) ?>.
    <?= $paymentDate===null ? 'Выписка для сверки оплат отсутствует.'
        : 'Оплаты по выписке на '.$escape(workspace_ip_report_date($paymentDate)).'.' ?>
    <?php if ($loadedAt!==null): ?>Выписка 1С загружена <?= $escape($loadedAt) ?>.<?php endif; ?>
  </p>
  <?php if ($requiresReview): ?>
    <p class="analytics-note"><strong>Часть данных на сверке.</strong> Суммы приведены по известным значениям.</p>
  <?php endif; ?>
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
        ['Всего выставлено с НДС',$invoiceCount,$ipMoney($totals['posted']??null)]);
    $payments=[
        ['Поступило оплат, включая частичные',null,$ipMoney($totals['paid']??null)],
        ['Полностью оплачено',$collections['paid']['invoice_count']??null,null],
        ['Ждёт оплаты · остаток',$collections['waiting']['invoice_count']??null,$ipMoney($collections['waiting']['amount']??null)],
        ['Просрочено · остаток',$collections['overdue']['invoice_count']??null,$ipMoney($collections['overdue']['amount']??null)],
    ];
    if ($collections['review']['invoice_count']??0) {
        $unknown=$collections['review']['unknown_balance_count']??0;
        $reviewCount=$collections['review']['invoice_count'];
        $payments[]=['На сверке'.($unknown ? ' · остаток неизвестен у '.$unknown : ''),$reviewCount,
            $unknown<$reviewCount ? $ipMoney($collections['review']['known_balance']??null) : null];
    }
  ?>
  <h3 class="analytics-appendix-title">Оплата счетов</h3>
  <?php $renderIpTable('Оплата счетов',['Показатель','Счетов','Сумма, ₽'],$payments,[1,2]); ?>
  <p class="analytics-note"><strong>Контроль начислений, НДС и оплат</strong> · <?= $escape($checkLabel) ?>.</p>
  <p class="analytics-note">К распределению входят текущие начисления и положительные перерасчёты поставщиков.</p>
  <?php else:
    $calcRows=[
        ['Текущие начисления',$hasReceiptAmounts ? $ipMoney($totals['current_charges']??null) : null],
        ['Положительные перерасчёты',$hasReceiptAmounts ? $ipMoney($totals['positive_adjustments']??null) : null],
        ['Отрицательные перерасчёты',$hasReceiptAmounts ? $ipMoney($totals['negative_adjustments']??null) : null],
        ['Доля арендаторов по расчёту',$ipMoney($totals['reimbursable']??null)],
        ['Расходы за дни без аренды',$ipMoney($totals['noncompensated']??null)],
        ['Выписка по дату',workspace_ip_report_date($paymentDate)],
        ['Рабочих дней до просрочки',$ipData['overdue_business_days']??null],
    ];
    $invoiceRows=[];
    foreach ($postedRows as $row) {
        $invoice=$row['invoice'];
        $status=$row['collection_status']??'review';
        $net=isset($invoice['amount_before_vat']) ? $ipMoney($invoice['amount_before_vat'])
            : workspace_ip_report_minor_label(workspace_ip_expense_difference($invoice['amount']??null,$invoice['vat']??null));
        $due=in_array($status,['waiting','overdue'],true) ? workspace_ip_report_date($row['overdue_from']??null) : null;
        $invoiceRows[]=[$invoice['number']??null,workspace_ip_report_date($invoice['date']??null),$net,
            $ipMoney($invoice['vat']??null),$ipMoney($invoice['amount']??null),$ipMoney($row['paid']??null),
            $ipMoney($row['balance']??null),$due,$labels[$status]??$labels['review']];
    }
    $invoiceTotal=['Итого по счетам · '.$invoiceCount,null,$ipMoney($totals['posted_before_vat']??null),
        $ipMoney($totals['posted_vat']??null),$ipMoney($totals['posted']??null),$ipMoney($totals['paid']??null),
        $ipMoney($totals['balance']??null),'',''];
  ?>
  <?php if ($coverageStart!=='—' && $coverageEnd!=='—'): ?>
    <p class="analytics-note">Выписка охватывает период с <?= $escape($coverageStart) ?> по <?= $escape($coverageEnd) ?>.</p>
  <?php endif; ?>
  <?php $renderIpTable('Квитанции и расчёт аренды',['Квитанции и расчёт аренды','Значение'],$calcRows,[1]); ?>
  <h3 class="analytics-appendix-title">Счета 1С</h3>
  <?php $renderIpTable('Счета 1С',
      ['Счёт 1С','Дата счёта','До НДС','НДС','С НДС','Оплачено','Остаток','Просрочка с, если не оплачен','Статус'],
      $invoiceRows,[2,3,4,5,6],$invoiceTotal,[],2); ?>
  <h3 class="analytics-appendix-title">Контрольные разницы</h3>
  <?php $renderIpTable('Контрольные разницы',['Проверка','Разница'],[
      ['Начисления и распределение',workspace_ip_report_minor_label($checks[0])],
      ['Счета до НДС и с НДС',workspace_ip_report_minor_label($checks[1])],
      ['Счета и суммы по статусам',workspace_ip_report_minor_label($checks[2])],
      ['Счета и количество по статусам',$checks[3]],
  ],[1]); ?>
  <?php endif; ?>
</section>
