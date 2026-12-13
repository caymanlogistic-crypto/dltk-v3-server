<?php
declare(strict_types=1);
$tripSettings=$isAvtovyvoz??false;
$viewSettings=$tripSettings || ($showTerminalViews??false) || ($isOnecData??false) || ($isKonturData??false)
    || !empty($diadocInvoiceTab);
$settingsLabel='Настройки «'.($settingsViewLabel??$currentTable['title']).'»';
?>
<button type="button" class="btn btn-icon <?= $viewSettings ? 'vitrine-tariff-back' : 'btn-secondary vitrine-excel-button' ?>"
        data-display-open="columns" data-display-title="<?= $escape($settingsLabel) ?>"
        <?php if ($tripSettings): ?>data-display-column-widths data-display-trip-settings="<?= $escape($view) ?>"<?php endif; ?>
        <?php if (!$viewSettings): ?>title="<?= $escape($settingsLabel) ?>" <?php endif; ?>aria-label="<?= $escape($settingsLabel) ?>" aria-haspopup="dialog">
  <?php require __DIR__.'/vitrine-settings-icon.php'; ?>
</button>
