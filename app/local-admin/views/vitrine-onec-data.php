<?php
declare(strict_types=1);
?>
<section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar" aria-label="Управление таблицей">
  <h1>Таблица: <strong>Данные 1С</strong></h1>
  <nav class="vitrine-catalog-actions" aria-label="Данные 1С">
    <?php $first=true; foreach (ONEC_DATA_TABS as $tab=>[$label]): $selected=$data['onecTab']===$tab; ?>
    <?php if (!$first): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $first=false; ?>
    <span class="vitrine-catalog-actions">
      <a class="vitrine-tariff-back" data-onec-view-link href="<?= $escape($viewUrl(onec_data_path($tab))) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
        <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
      </a>
      <?php if ($selected): $settingsViewLabel=$label; require __DIR__.'/vitrine-grid-settings-button.php'; endif; ?>
    </span>
    <?php endforeach; ?>
  </nav>
</section>
