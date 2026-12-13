<form class="ws-toolbar" method="get" action="<?= $escape($viewUrl('/ip-reports')) ?>" aria-label="Период отчёта" data-ip-rent-period>
  <input type="hidden" name="report" value="monthly-rent-invoices">
  <?php if ($ipRentView!=='summary'): ?><input type="hidden" name="view" value="<?= $escape($ipRentView) ?>"><?php endif; ?>
  <?php if ($ipWidthScope==='system'): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
  <label class="ws-field">Месяц с
    <input class="field-input" type="month" name="from" value="<?= $escape($ipRentPeriod['from']??'') ?>" required>
  </label>
  <label class="ws-field">Месяц по
    <input class="field-input" type="month" name="to" value="<?= $escape($ipRentPeriod['to']??'') ?>" required>
  </label>
  <button class="btn btn-secondary analytics-tab" type="submit">Показать</button>
</form>
