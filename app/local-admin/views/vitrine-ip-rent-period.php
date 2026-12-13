<?php
$periodValue=static function(string $key) use ($ipReport): string {
    $value=$ipReport[$key]??$_GET[$key]??null;
    return workspace_ip_report_is_month($value) ? $value : '';
};
?>
<form class="ws-toolbar" method="get" action="<?= $escape($viewUrl('/ip-reports')) ?>" data-ip-rent-period>
  <input type="hidden" name="report" value="monthly-rent-invoices">
  <?php if ($ipWidthScope==='system'): ?><input type="hidden" name="layoutScope" value="system"><?php endif; ?>
  <label class="ws-field">Месяц с
    <input class="field-input" type="month" name="from" value="<?= $escape($periodValue('from')) ?>" required>
  </label>
  <label class="ws-field">Месяц по
    <input class="field-input" type="month" name="to" value="<?= $escape($periodValue('to')) ?>" required>
  </label>
  <button class="btn btn-secondary analytics-tab" type="submit">Показать</button>
</form>
