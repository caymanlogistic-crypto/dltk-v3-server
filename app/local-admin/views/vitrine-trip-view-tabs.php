<?php
declare(strict_types=1);
$views=WORKSPACE_TRIP_VIEW_LABELS;
$billingView=$billingView??false;
if (in_array('superadmin',workspace_current_role_codes(),true)) {
    $views=[''=>'Основное','etrn'=>WORKSPACE_TRIP_VIEW_LABELS['etrn'],'terminal-expenses'=>WORKSPACE_TRIP_VIEW_LABELS['terminal-expenses'],
        'client-billing'=>WORKSPACE_TRIP_VIEW_LABELS['client-billing'],'carrier-registers'=>'Счета перевозчиков',
        'terminal-invoices'=>'Счета терминалов']+$views;
}
$firstView=true;
?>
<nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
  <?php foreach ($views as $view=>$label):
      $carrier=$view==='carrier-registers';
      $terminal=$view==='terminal-invoices';
      $billingTab=$view==='client-billing';
      $permission=match(true) {
          $carrier=>'trip.carrier-invoices', $terminal=>'trip.terminal-invoices.view',
          default=>workspace_role_matrix_trip_view($view),
      };
      if (!workspace_role_matrix_can($permission)) continue;
      if ($view==='etrn') {
          require_once __DIR__.'/../src/WorkspaceTripEtrn.php';
          if (!$tripTable || !workspace_trip_etrn_can_view($tripTable)) continue;
      }
      if ($view==='ezz' && ($rowArchive || !$tripTable || !workspace_ezz_can_view($tripTable))) continue;
      if ($terminal) {
          require_once __DIR__.'/../src/WorkspaceTerminalInvoices.php';
          if (!$tripTable || !terminal_invoices_can_view(workspace_table('vyvoz'))) continue;
      }
      if ($billingTab && !$billingView) {
          require_once __DIR__.'/../src/WorkspaceTripBilling.php';
          if (!$tripTable || !trip_billing_can_view()) continue;
      }
      $selected=match(true) {
          $terminalInvoiceView=>$terminal, $carrierRegisterView=>$carrier, $billingView=>$billingTab, default=>$tripView===$view,
      };
      $switchInPlace=!$carrierRegisterView && !$terminalInvoiceView && !$billingView && !$carrier && !$terminal && !$billingTab;
      $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
      if ($billingTab!==$billingView) unset($query['q']);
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
