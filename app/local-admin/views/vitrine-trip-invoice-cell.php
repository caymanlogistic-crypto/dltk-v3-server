<div class="vitrine-cell-with-action vitrine-invoice-cell">
  <span data-trip-invoice-value<?= $settlementMoney ? $settlementAmountAttributes($displayValue) : '' ?>><?= $escape($displayValue) ?></span>
  <?php if ($invoiceButton):
    $invoiceTitle=$invoiceGroup==='terminal' ? 'Счета по терминальным услугам' : 'Счета по перевозке';
    $comparison=$row['tripInvoiceComparisons'][$invoiceGroup]??workspace_trip_invoice_comparison(null,null,null,null); ?>
  <button class="vitrine-cell-icon" type="button" data-trip-invoice-open="<?= $escape($invoiceGroup) ?>"
          data-invoice-comparison="<?= $escape($comparison['state']) ?>" data-invoice-name="<?= $escape($invoiceTitle) ?>"
          aria-label="<?= $escape($invoiceTitle.' — '.$comparison['label']) ?>"
          aria-haspopup="dialog" aria-controls="<?= $escape('trip-invoices-'.$invoiceGroup) ?>"
          aria-keyshortcuts="Alt+Enter" aria-expanded="false" tabindex="-1">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 7h6m-6 4h6m-6 4h3"/></svg>
  </button>
  <?php endif; ?>
</div>
