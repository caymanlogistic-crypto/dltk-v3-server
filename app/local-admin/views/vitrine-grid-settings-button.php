<?php
declare(strict_types=1);
$tripSettings=$isAvtovyvoz??false;
$settingsLabel='Настройки «'.($settingsViewLabel??$currentTable['title']).'»';
$settingsTag=isset($settingsHref) ? 'a' : 'button';
?>
<<?= $settingsTag ?> class="btn btn-icon <?= $tripSettings ? 'vitrine-tariff-back' : 'btn-secondary vitrine-excel-button' ?>"
        <?php if (isset($settingsHref)): ?>href="<?= $escape($settingsHref) ?>" data-trip-settings-link
        <?php else: ?>type="button" data-display-open="columns"
        <?= $tripSettings ? 'data-display-column-widths data-display-trip-settings ' : '' ?>data-display-title="<?= $escape($settingsLabel) ?>"
        <?php endif; ?>
        title="<?= $escape($settingsLabel) ?>" aria-label="<?= $escape($settingsLabel) ?>" aria-haspopup="dialog">
  <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none"
       stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
    <path d="M4 7h7m4 0h5M4 17h3m4 0h9"/><circle cx="13" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>
  </svg>
</<?= $settingsTag ?>>
