<div class="vitrine-cell-with-action vitrine-invoice-cell">
  <span data-trip-invoice-value><?= $escape($displayValue) ?></span>
  <?php if ($invoiceAnchors[$invoiceGroup]===$letter):
    $invoiceTitle=$invoiceGroup==='terminal' ? 'Счета по терминальным услугам' : 'Счета по перевозке'; ?>
  <button class="vitrine-cell-icon" type="button" data-trip-invoice-open="<?= $escape($invoiceGroup) ?>"
          title="<?= $escape($invoiceTitle) ?>" aria-label="<?= $escape($invoiceTitle) ?>"
          aria-haspopup="dialog" aria-controls="<?= $escape('trip-invoices-'.$invoiceGroup) ?>"
          aria-keyshortcuts="Alt+Enter" aria-expanded="false" tabindex="-1">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 7h6m-6 4h6m-6 4h3"/></svg>
  </button>
  <?php endif; ?>
</div>
