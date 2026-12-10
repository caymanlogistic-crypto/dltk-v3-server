<?php
declare(strict_types=1);
$views=array_slice(WORKSPACE_TRIP_VIEW_LABELS,0,2,true)+['carrier-registers'=>'Реестры перевозчиков']
    +array_slice(WORKSPACE_TRIP_VIEW_LABELS,2,null,true);
?>
<nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
  <?php $firstView=true; foreach ($views as $view=>$label):
      $registry=$view==='carrier-registers';
      if (!workspace_role_matrix_can($registry ? 'trip.carrier-registers' : workspace_role_matrix_trip_view($view))) continue;
      $selected=$carrierRegisterView ? $registry : $tripView===$view;
      $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
      $settingsViewLabel=$label;
      $url=$registry ? '/carrier-registers' : '/vitrine?'.http_build_query($query);
  ?>
  <?php if (!$firstView): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstView=false; ?>
  <span class="vitrine-catalog-actions">
    <a class="vitrine-tariff-back" <?php if (!$registry && !$carrierRegisterView): ?>data-trip-view-link="<?= $escape($view) ?>"<?php endif; ?>
       href="<?= $escape($viewUrl($url)) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
      <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
    </a>
    <?php if ($selected && !$registry) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  </span>
  <?php endforeach; ?>
</nav>
