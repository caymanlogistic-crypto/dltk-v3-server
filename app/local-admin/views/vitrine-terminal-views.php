<?php
declare(strict_types=1);
$terminalCatalogId=(int)$catalogGrid['id'];
?>
<nav class="vitrine-catalog-actions vitrine-terminal-views" aria-label="Виды справочника «Терминалы»">
  <?php $firstTerminalTab=true; foreach ($terminalViewLabels as $tab=>$label):
      if (!workspace_role_matrix_can('terminal.'.$tab)) continue;
      $selectedTerminalView=$terminalView===$tab;
      $terminalTabQuery=['catalog'=>$tab==='discounts' ? 'terminal-discounts' : 'entries','id'=>$terminalCatalogId];
      if ($tab==='tariffs') $terminalTabQuery['tariffs']='1';
      if ($systemLayout) $terminalTabQuery['layoutScope']='system';
      if ($selectedTerminalView) {
          $terminalTabFilters=$tab==='tariffs' ? ['tariffDate','tariffQuery','tariffScope','tariffSheet','tariffTerminal'] : ['q','archive'];
          foreach ($terminalTabFilters as $filter) {
              if (is_string($_GET[$filter]??null) && $_GET[$filter]!=='') $terminalTabQuery[$filter]=$_GET[$filter];
          }
      }
  ?>
  <?php if (!$firstTerminalTab): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstTerminalTab=false; ?>
  <span class="vitrine-catalog-actions">
    <a class="vitrine-tariff-back" data-terminal-view-link="<?= $escape($tab) ?>"
       href="<?= $escape($viewUrl('/vitrine?'.http_build_query($terminalTabQuery))) ?>"<?= $selectedTerminalView ? ' aria-current="page"' : '' ?>>
      <?php if ($selectedTerminalView): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
    </a>
    <?php if ($selectedTerminalView && $tab!=='tariffs'):
        $settingsViewLabel=$label;
        require __DIR__.'/vitrine-grid-settings-button.php';
        unset($settingsViewLabel);
    endif; ?>
  </span>
  <?php endforeach; ?>
</nav>
