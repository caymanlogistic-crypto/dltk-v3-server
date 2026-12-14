<?php
declare(strict_types=1);
$invoiceTabs=array_filter(DIADOC_INVOICE_CONNECTION_TABS,'diadoc_rate_tab_allowed',ARRAY_FILTER_USE_KEY);
$firstInvoiceTab=array_key_first($invoiceTabs);
$invoiceLayout=$systemLayout ? ['layoutScope'=>'system'] : [];
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar vitrine-diadoc-toolbar" aria-label="Контур.Диадок — Счета">
  <div class="vitrine-catalog-actions">
    <h1>Таблица: <strong>Контур.Диадок — Счета</strong></h1>
  </div>
  <nav class="vitrine-catalog-actions" aria-label="Полученные счета">
    <?php foreach ($invoiceTabs as $kind=>$label): ?>
      <?php if ($kind!==$firstInvoiceTab): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
      <span class="vitrine-catalog-actions">
        <a class="vitrine-tariff-back vitrine-cell-link analytics-tab" href="<?= $escape($viewUrl('/diadoc-invoices?'.http_build_query(['tab'=>$kind]+$invoiceLayout))) ?>"<?= $diadocInvoiceTab===$kind ? ' aria-current="page"' : '' ?>>
          <?php if ($diadocInvoiceTab===$kind): ?><strong><?php endif; ?><?= $escape($label) ?><?php if ($kind==='unclassified'): ?><span data-diadoc-invoice-pending-count></span><?php endif; ?><?php if ($diadocInvoiceTab===$kind): ?></strong><?php endif; ?>
        </a>
        <?php if ($diadocInvoiceTab===$kind && !$connectionDetail): ?>
          <?php $settingsViewLabel=$label; require __DIR__.'/vitrine-grid-settings-button.php'; ?>
        <?php endif; ?>
      </span>
    <?php endforeach; ?>
  </nav>
</section>
<?php if (!$connectionDetail): ?>
<dialog class="vitrine-status-dialog<?= $diadocInvoiceTab==='unclassified' ? '' : ' vitrine-diadoc-services-dialog' ?>" data-diadoc-invoice-selector data-detail-key="<?= $diadocInvoiceTab==='terminals' ? 'id' : 'document' ?>"
        aria-labelledby="diadoc-invoice-selector-title">
  <header class="modal-head">
    <h2 class="modal-title" id="diadoc-invoice-selector-title">Документы к счёту</h2>
    <form method="dialog"><button class="modal-close" type="submit" aria-label="Закрыть" autofocus>×</button></form>
  </header>
  <div class="modal-body vitrine-status-body">
    <div role="status" data-diadoc-preview-status></div>
    <button class="btn btn-secondary" type="button" data-diadoc-preview-retry hidden>Повторить загрузку</button>
    <ul class="vitrine-status-list" data-diadoc-preview-files hidden></ul>
    <?php if ($diadocInvoiceTab!=='unclassified') require __DIR__.'/vitrine-diadoc-invoice-services.php'; ?>
    <?php if ($diadocInvoiceTab!=='unclassified'): ?>
    <section class="vitrine-diadoc-services" data-diadoc-rate-preview hidden>
      <div class="table-scroll" tabindex="0" role="region" aria-label="Сверка ставок">
        <table class="registry-ui-data registry-ui-table vitrine-diadoc-services-table">
          <thead><tr><th scope="col">Контрагент</th><th scope="col">Услуга</th>
            <th scope="col" class="registry-ui-number">Входящая стоимость</th>
            <th scope="col" class="registry-ui-number">Стоимость в базе</th>
            <th scope="col" class="registry-ui-number">Разница</th></tr></thead>
          <tbody data-diadoc-rate-rows></tbody>
        </table>
      </div>
      <p data-diadoc-rate-message hidden></p>
      <p data-diadoc-rate-error role="alert" hidden></p>
    </section>
    <?php endif; ?>
    <?php if ($diadocInvoiceTab==='carriers'): ?>
    <section data-diadoc-preview-trips hidden>
      <h3 data-diadoc-preview-trips-heading></h3>
      <?php require __DIR__.'/vitrine-diadoc-trip-dates.php'; ?>
    </section>
    <?php endif; ?>
  </div>
  <footer class="modal-foot" data-diadoc-preview-footer hidden>
    <a class="vitrine-cell-link" data-diadoc-preview-archive>Скачать комплект Диадока</a>
    <a class="vitrine-cell-link" data-diadoc-preview-bundle hidden>Скачать счёт и реестр</a>
  </footer>
  <footer class="modal-foot" data-diadoc-rate-footer hidden>
    <div class="modal-foot-actions"><button class="btn btn-primary" type="button" data-diadoc-rate-post>Разнести</button></div>
  </footer>
</dialog>
<?php endif; ?>
<?php if ($diadocInvoiceTab==='unclassified' && !$connectionDetail): ?>
<dialog class="vitrine-status-dialog" data-diadoc-invoice-decision aria-labelledby="diadoc-invoice-decision-title">
  <form>
    <header class="modal-head">
      <h2 class="modal-title" id="diadoc-invoice-decision-title">Решение по счёту</h2>
    </header>
    <div class="modal-body vitrine-status-body">
      <p data-decision-document></p>
      <span id="diadoc-invoice-decision-scope">Применить к</span>
      <div data-decision-options></div>
      <p data-decision-description></p>
      <p data-decision-error role="alert" hidden></p>
    </div>
    <footer class="modal-foot"><div class="modal-foot-actions">
      <button class="btn btn-secondary" type="button" data-decision-cancel>Отмена</button>
      <button class="btn btn-primary" type="submit" data-decision-save>Применить</button>
    </div></footer>
  </form>
</dialog>
<?php endif; ?>
