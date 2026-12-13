<?php
declare(strict_types=1);
$invoiceTabs=DIADOC_INVOICE_CONNECTION_TABS;
$invoiceLayout=$systemLayout ? ['layoutScope'=>'system'] : [];
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar vitrine-diadoc-toolbar" aria-label="Контур.Диадок — Счета">
  <div class="vitrine-catalog-actions">
    <h1>Таблица: <strong>Контур.Диадок — Счета</strong></h1>
    <span class="cell-muted">Счета в Диадоке с 09.12.2026</span>
  </div>
  <nav class="vitrine-catalog-actions" aria-label="Полученные счета">
    <?php foreach ($invoiceTabs as $kind=>$label): ?>
      <?php if ($kind!=='carriers'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <span class="vitrine-catalog-actions">
        <a class="vitrine-tariff-back vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/diadoc-invoices?'.http_build_query(['tab'=>$kind]+$invoiceLayout))) ?>"<?= $diadocInvoiceTab===$kind ? ' aria-current="page"' : '' ?>>
          <?php if ($diadocInvoiceTab===$kind): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
        </a>
        <?php if ($diadocInvoiceTab===$kind && !$connectionDetail): ?>
          <?php $settingsViewLabel=$label; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
        <?php endif; ?>
      </span>
    <?php endforeach; ?>
  </nav>
</section>
<?php if (!$connectionDetail): ?>
<dialog class="vitrine-status-dialog" data-diadoc-invoice-selector data-detail-key="<?= $diadocInvoiceTab==='terminals' ? 'id' : 'document' ?>"
        aria-labelledby="diadoc-invoice-selector-title">
  <header class="modal-head">
    <h2 class="modal-title" id="diadoc-invoice-selector-title">Документы к счёту</h2>
    <form method="dialog"><button class="modal-close" type="submit" aria-label="Закрыть" autofocus>×</button></form>
  </header>
  <div class="modal-body vitrine-status-body">
    <div role="status" data-diadoc-preview-status></div>
    <button class="btn btn-secondary" type="button" data-diadoc-preview-retry hidden>Повторить загрузку</button>
    <ul class="vitrine-status-list" data-diadoc-preview-files hidden></ul>
  </div>
  <footer class="modal-foot" data-diadoc-preview-footer hidden>
    <a class="vitrine-cell-link" data-diadoc-preview-archive>Скачать комплект Диадока</a>
  </footer>
</dialog>
<?php endif; ?>
