<?php
declare(strict_types=1);
?>
  <nav class="vitrine-catalog-actions<?= !empty($isDatabaseDumpDirectory) ? ' ip-reports-page' : '' ?>" aria-label="<?= $escape($dataTabsLabel) ?>">
    <?php $first=true; foreach ($connectionTabs as $tab=>$label): $selected=$activeConnectionTab===$tab; ?>
    <?php if (!$first): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $first=false; ?>
    <span class="vitrine-catalog-actions">
      <a class="vitrine-tariff-back<?= !empty($isDatabaseDumpDirectory) ? ' analytics-tab' : '' ?>" <?= !empty($isDatabaseDumpDirectory) ? '' : ($isOnecData || $isDiadocData ? 'data-onec-view-link' : 'data-kontur-view-link') ?> href="<?= $escape($viewUrl($connectionTabPath($tab))) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
        <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
      </a>
      <?php if ($selected): $settingsViewLabel=$label; require __DIR__.'/vitrine-grid-settings-button.php'; endif; ?>
    </span>
    <?php endforeach; ?>
  </nav>
