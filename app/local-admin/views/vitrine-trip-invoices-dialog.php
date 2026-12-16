<?php foreach ($invoiceGroups as $group):
    $dialogId='trip-invoices-'.$group;
    $title=workspace_trip_invoice_title($group);
    $labels=$group==='idle' ? ['client'=>'Выставленный счёт','provider'=>'Полученный счёт']
        : ['client'=>'Клиент (К)','provider'=>$group==='terminal' ? 'Терминал (П)' : 'Перевозчик (П)'];
?>
<dialog class="vitrine-catalog-dialog vitrine-trip-invoice-dialog" id="<?= $escape($dialogId) ?>"
        data-trip-invoices-dialog="<?= $escape($group) ?>" aria-labelledby="<?= $escape($dialogId.'-title') ?>">
  <form novalidate>
    <header class="modal-head">
      <h2 class="modal-title" id="<?= $escape($dialogId.'-title') ?>"><?= $escape($title) ?></h2>
    </header>
    <div class="modal-body">
      <p data-trip-invoices-status role="status">Загрузка…</p>
      <div class="vitrine-catalog-actions" data-trip-invoices-billing hidden></div>
      <?php foreach ($labels as $key=>$label): ?>
      <section class="vitrine-invoice-party" data-trip-invoice-party="<?= $escape($key) ?>"
               aria-labelledby="<?= $escape($dialogId.'-'.$key) ?>" hidden>
        <h3 id="<?= $escape($dialogId.'-'.$key) ?>"><?= $escape($label) ?></h3>
        <div class="vitrine-invoice-party-fields">
          <label class="vitrine-invoice-field" data-trip-invoice-number-field>
            <span class="field-label">Номер счёта</span>
            <input class="field-input" type="text" data-trip-invoice-number maxlength="20000">
          </label>
          <label class="vitrine-invoice-field" data-trip-invoice-amount-field>
            <span class="field-label">Сумма счёта, ₽</span>
            <input class="field-input vitrine-money-input" type="text" inputmode="decimal" data-trip-invoice-amount maxlength="22">
          </label>
          <?php if ($group==='idle' && $key==='provider'): ?>
          <label class="vitrine-invoice-field" hidden>
            <span class="field-label">Согласованный простой перевозчика, ₽</span>
            <input class="field-input vitrine-money-input" type="text" inputmode="decimal" data-trip-invoice-agreed-idle maxlength="22">
          </label>
          <?php endif; ?>
          <div class="vitrine-invoice-expected" data-trip-invoice-expected hidden>
            <span class="field-label">По расчёту</span>
            <strong data-trip-invoice-expected-amount>—</strong>
            <span class="vitrine-invoice-difference" data-trip-invoice-difference aria-live="polite"></span>
          </div>
        </div>
      </section>
      <?php endforeach; ?>
    </div>
    <footer class="modal-foot">
      <button type="button" class="btn btn-secondary" data-trip-invoices-close autofocus>Закрыть</button>
      <button type="submit" class="btn btn-primary" data-trip-invoices-save hidden disabled>Сохранить</button>
    </footer>
  </form>
</dialog>
<?php endforeach; ?>
