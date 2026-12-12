<?php
declare(strict_types=1);
$views=[];
foreach (WORKSPACE_TRIP_VIEW_LABELS as $view=>$label) {
    $views[$view]=$label;
    if ($view==='terminal-expenses') $views['carrier-registers']='Счета перевозчиков';
}
?>
<nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
  <?php $firstView=true; foreach ($views as $view=>$label):
      $registry=$view==='carrier-registers';
      if (!workspace_role_matrix_can($registry ? 'trip.carrier-invoices' : workspace_role_matrix_trip_view($view))) continue;
      if ($view==='ezz' && ($rowArchive || !$tripTable || !workspace_ezz_can_view($tripTable))) continue;
      if ($view==='etrn') {
          require_once __DIR__.'/../src/WorkspaceTripEtrn.php';
          if (!$tripTable || !workspace_trip_etrn_can_view($tripTable)) continue;
      }
      if ($view==='client-billing' && !$billingView) {
          require_once __DIR__.'/../src/WorkspaceTripBilling.php';
          if (!$tripTable || !trip_billing_can_view()) continue;
      }
      $selected=$carrierRegisterView ? $registry : ($billingView ? $view==='client-billing' : $tripView===$view);
      $switchInPlace=!$carrierRegisterView && !$billingView && !$registry && $view!=='client-billing';
      $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
      $settingsViewLabel=$label;
      $url=$registry ? '/carrier-invoices' : '/vitrine?'.http_build_query($query);
  ?>
  <?php if (!$firstView): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstView=false; ?>
  <span class="vitrine-catalog-actions">
    <a class="vitrine-tariff-back<?= !$switchInPlace ? ' analytics-tab' : '' ?>"
       <?php if ($switchInPlace): ?>data-trip-view-link="<?= $escape($view) ?>"<?php endif; ?>
       href="<?= $escape($viewUrl($url)) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
      <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
    </a>
    <?php if ($selected && !$registry) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  </span>
  <?php endforeach; ?>
</nav>
