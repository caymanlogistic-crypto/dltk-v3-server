<?php
declare(strict_types=1);
$invoiceTabs=['carriers'=>'Счета перевозчиков','terminals'=>'Счета терминалов'];
$invoiceLayout=$systemLayout ? ['layoutScope'=>'system'] : [];
?>
<section class="vitrine-catalog-toolbar vitrine-diadoc-toolbar" aria-label="Контур.Диадок — Счета">
  <h1>Таблица: <strong>Контур.Диадок — Счета</strong></h1>
  <span class="cell-muted">Счета в Диадоке с 09.12.2026</span>
  <nav class="vitrine-catalog-actions" aria-label="Полученные счета">
    <?php foreach ($invoiceTabs as $kind=>$label): ?>
      <?php if ($kind==='terminals'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <a class="vitrine-tariff-back vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/diadoc-invoices?'.http_build_query(['tab'=>$kind]+$invoiceLayout))) ?>"<?= $diadocInvoiceTab===$kind ? ' aria-current="page"' : '' ?>>
        <?php if ($diadocInvoiceTab===$kind): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>
</section>
