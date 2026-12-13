<?php
declare(strict_types=1);
$tripSettings=$isAvtovyvoz??false;
$invoiceSettings=$invoiceTemplatesView??false;
$viewSettings=$tripSettings || (($isInternational??false) && !empty($currentTable['internationalRegisters']))
    || ($showTerminalViews??false) || ($isOnecData??false) || ($isKonturData??false)
    || !empty($diadocInvoiceTab) || !empty($isDatabaseDumpDirectory) || $invoiceSettings;
$settingsLabel='Настройки «'.($settingsViewLabel??$currentTable['title']).'»';
?>
<button type="button" class="btn btn-icon <?= $viewSettings ? 'vitrine-tariff-back' : 'btn-secondary vitrine-excel-button' ?><?= !empty($isDatabaseDumpDirectory) ? ' analytics-tab' : '' ?>"
        data-display-open="columns" data-display-title="<?= $escape($settingsLabel) ?>"
        <?php if ($tripSettings || $invoiceSettings): ?>data-display-column-widths <?php endif; ?>
        <?php if ($tripSettings): ?>data-display-trip-settings="<?= $escape($view) ?>"<?php endif; ?>
        <?php if (!$viewSettings): ?>title="<?= $escape($settingsLabel) ?>" <?php endif; ?>aria-label="<?= $escape($settingsLabel) ?>" aria-haspopup="dialog">
  <?php require __DIR__.'/vitrine-settings-icon.php'; ?>
</button>
