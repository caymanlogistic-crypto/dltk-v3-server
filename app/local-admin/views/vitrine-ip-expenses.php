<?php
$ipMoney=static fn(mixed $value): string=>workspace_ip_report_decimal($value,'₽');
$expenseTotalRows=[];
$ipIncomplete=$ipData['incomplete']??[];
$ipKnown=$ipData['known']??[];
foreach ([
    'allocated_charges'=>'Начислено к распределению',
    'reimbursable'=>'Начислено арендаторам',
    'noncompensated'=>'Начислено за дни без аренды',
    'to_bill'=>'К выставлению',
    'posted_before_vat'=>'Выставлено без НДС',
    'posted_vat'=>'НДС выставленных счетов',
    'posted'=>'Выставлено с НДС',
    'without_compensation'=>'Без компенсации',
    'paid'=>'Поступило оплат, включая частичные',
    'balance'=>'Остаток к оплате',
] as $key=>$label) {
    $unknown=(int)($ipIncomplete[$key]??0);
    $check=$unknown>0 ? (int)($ipKnown[$key]??0).' известно · '.$unknown.' на сверке' : '—';
    if (($ipData['totals'][$key]??null)===null && $check==='—') $check='На сверке';
    $expenseTotalRows[]=[$label,$ipMoney($ipData['totals'][$key]??null),$check];
}
$ipSupplierRow=static function(string $label,array $item) use ($ipMoney): array {
    $expected=(int)($item['expected']??0);
    $received=(int)($item['received']??0);
    $missing=(int)($item['missing']??0);
    $payableMissing=(int)($item['payable_missing']??0);
    $check=[];
    if ($missing) $check[]='Нет начислений · '.$missing;
    if ($payableMissing) $check[]='Нет суммы к оплате · '.$payableMissing;
    return [$label,$received.' / '.$expected,
        $ipMoney($missing<$expected ? ($item['charged']??null) : null),
        $ipMoney($missing<$expected ? ($item['adjustment']??null) : null),
        $ipMoney($missing<$expected ? ($item['net']??null) : null),
        $ipMoney($payableMissing<$expected ? ($item['payable']??null) : null),
        $check ? implode('. ',$check) : '—'];
};
$ipSuppliers=[];
foreach ($ipData['suppliers']??[] as $provider=>$item) {
    $ipSuppliers[]=$ipSupplierRow(match ($provider) {
        'pik'=>'ПИК Комфорт', 'mosvodokanal'=>'Мосводоканал', default=>(string)$provider,
    },$item);
}
$collectionLabels=['paid'=>'Полностью оплачено','waiting'=>'К оплате','overdue'=>'Просрочено','review'=>'На сверке'];
$collectionRows=[];
foreach ($collectionLabels as $key=>$label) {
    $item=$ipData['collections'][$key]??[];
    $balance=match ($key) {
        'waiting','overdue'=>$item['amount']??null,
        'review'=>$item['known_balance']??null,
        default=>null,
    };
    $collectionRows[]=[$label,$item['invoice_count']??null,$ipMoney($balance),$item['unknown_balance_count']??null];
}
$ipInvoiceRows=[];
foreach ($ipData['rows'] as $row) {
    $invoice=$row['invoice']??[];
    $rooms=[];
    foreach ($row['rooms']??[] as $room) {
        if (is_string($room['name']??null)) {
            $days=$room['rented_days']??[];
            $rooms[]=$room['name'].($days ? ' · '.count($days).' дн.' : '');
        }
    }
    $number=$invoice['number']??null;
    $collectionKey=$row['collection_status']??'';
    $collection=$collectionLabels[$collectionKey]??null;
    $ipInvoiceRows[]=[$row['contract_number']??null,$row['tenant']??null,implode(', ',$rooms) ?: null,
        $ipMoney($row['reimbursable']??null),$ipMoney($row['to_bill']??null),
        $number ? $number.' · '.workspace_ip_report_date($invoice['date']??null) : null,
        $ipMoney($invoice['amount']??null),$ipMoney($invoice['vat']??null),
        $ipMoney($row['paid']??null),$ipMoney($row['balance']??null),
        $collection??(($invoice['state']??null)==='review' ? 'На сверке' : null),
        workspace_ip_report_date($collectionKey==='overdue' ? ($row['overdue_from']??null) : null)];
}
$requiresReview=array_sum($ipIncomplete) || ($ipData['collections']['review']['invoice_count']??0)>0;
$paymentDate=$ipData['payment_as_of']??null;
$coverage=$ipData['bank_coverage']??[];
$coverageStart=workspace_ip_report_date($coverage['first_date']??null);
$coverageEnd=workspace_ip_report_date($coverage['last_date']??null);
?>
<section class="analytics-list">
  <header class="analytics-report-heading"><h2>Переменные расходы · часть 1</h2></header>
  <?php if (count($ipReport['months'])>1): ?>
  <nav class="vitrine-catalog-actions" aria-label="Расчётный месяц">
    <?php foreach ($ipReport['months'] as $availableMonth): ?>
      <a class="vitrine-tariff-back analytics-tab<?= $availableMonth===$ipReport['month'] ? ' is-active' : '' ?>"
         href="<?= $escape($ipUrl($ipSelected,$availableMonth)) ?>"<?= $availableMonth===$ipReport['month'] ? ' aria-current="page"' : '' ?>>
         <?= $escape(substr($availableMonth,5).'.'.substr($availableMonth,0,4)) ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <p class="analytics-note">Период <?= $escape(substr($ipReport['month'],5).'.'.substr($ipReport['month'],0,4)) ?>.
    Расчёт на <?= $escape(workspace_ip_report_date($ipData['as_of'])) ?>.
    <?= $paymentDate===null ? 'Выписка для сверки оплат отсутствует.'
        : 'Оплаты по выписке на '.$escape(workspace_ip_report_date($paymentDate)).'.' ?>
  </p>
  <?php if ($coverageStart!=='—' && $coverageEnd!=='—'): ?>
    <p class="analytics-note">Выписка охватывает период с <?= $escape($coverageStart) ?> по <?= $escape($coverageEnd) ?>.</p>
  <?php endif; ?>
  <?php if ($requiresReview): ?>
     <p class="analytics-note"><strong>Часть данных на сверке.</strong> Суммы приведены по известным значениям.</p>
  <?php endif; ?>
  <h3 class="analytics-appendix-title">Квитанции поставщиков</h3>
  <?php $renderIpTable('Квитанции поставщиков',
      ['Поставщик','Квитанции','Начислено','Перерасчёт','С перерасч.','К оплате','Сверка'],
      $ipSuppliers,[1,2,3,4,5],$ipSupplierRow('Итого',$ipData['supplier_totals']??[])); ?>
  <h3 class="analytics-appendix-title">Начисления и счета</h3>
  <?php $renderIpTable('Начисления и счета',['Показатель','Сумма','Сверка'],$expenseTotalRows,[1]); ?>
  <h3 class="analytics-appendix-title">Статусы оплат</h3>
  <?php $renderIpTable('Статусы оплат',['Статус','Счетов','Известный остаток к оплате','Неизвестных остатков'],$collectionRows,[1,2,3]); ?>
  <h3 class="analytics-appendix-title">Договоры и счета</h3>
  <?php $renderIpTable('Договоры и счета',
      ['Договор','Арендатор','Помещения','Начислено','К счёту','Счёт и дата','Выставлено','НДС','Оплачено','Остаток','Оплата','Просрочка с'],
      $ipInvoiceRows,[3,4,6,7,8,9]); ?>
</section>
