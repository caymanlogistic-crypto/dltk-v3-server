<?php
declare(strict_types=1);
$views=WORKSPACE_TRIP_VIEW_LABELS;
if (in_array('superadmin',workspace_current_role_codes(),true)) {
    $views=[''=>'Основное','etrn'=>WORKSPACE_TRIP_VIEW_LABELS['etrn'],'terminal-expenses'=>WORKSPACE_TRIP_VIEW_LABELS['terminal-expenses'],
        'carrier-registers'=>'Счета перевозчиков','terminal-invoices'=>'Счета терминалов']+$views;
}
$firstView=true;
?>
<nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
  <?php foreach ($views as $view=>$label):
      $carrier=$view==='carrier-registers';
      $terminal=$view==='terminal-invoices';
      $permission=match(true) {
          $carrier=>'trip.carrier-invoices', $terminal=>'trip.terminal-invoices.view',
          default=>workspace_role_matrix_trip_view($view),
      };
      if (!workspace_role_matrix_can($permission)) continue;
      if ($terminal) {
          require_once __DIR__.'/../src/WorkspaceTerminalInvoices.php';
          if (!$tripTable || !terminal_invoices_can_view(workspace_table('vyvoz'))) continue;
      }
      $selected=match(true) {
          $terminalInvoiceView=>$terminal, $carrierRegisterView=>$carrier, default=>$tripView===$view,
      };
      $switchInPlace=!$carrierRegisterView && !$terminalInvoiceView && !$carrier && !$terminal;
      $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
      $url=match(true) {
          $carrier=>'/carrier-invoices', $terminal=>'/terminal-invoices',
          default=>'/vitrine?'.http_build_query($query),
      };
      $settingsViewLabel=$label;
  ?>
  <?php if (!$firstView): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstView=false; ?>
  <span class="vitrine-catalog-actions">
    <a class="vitrine-tariff-back<?= !$switchInPlace ? ' analytics-tab' : '' ?>"
       <?= $terminal ? 'data-terminal-invoice-link' : '' ?>
       <?php if ($switchInPlace): ?>data-trip-view-link="<?= $escape($view) ?>"<?php endif; ?>
       href="<?= $escape($viewUrl($url)) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
      <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
    </a>
    <?php if ($selected && !$carrier && !$terminal) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  </span>
  <?php endforeach; ?>
</nav>
