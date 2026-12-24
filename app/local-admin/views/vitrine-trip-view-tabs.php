<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkspaceDiadocRateAccess.php';
$views=WORKSPACE_TRIP_VIEW_LABELS;
$billingView=$billingView??false;
if (in_array('superadmin',workspace_current_role_codes(),true)) {
    $views=[''=>'Основное','etrn'=>WORKSPACE_TRIP_VIEW_LABELS['etrn'],'terminal-expenses'=>WORKSPACE_TRIP_VIEW_LABELS['terminal-expenses'],
        'client-billing'=>WORKSPACE_TRIP_VIEW_LABELS['client-billing'],'carrier-registers'=>'Счета перевозчиков',
        'terminal-invoices'=>'Счета терминалов']+$views;
}
if (diadoc_invoice_inbox_available(includeSuperadmin:true)) {
    $inboxAfter=array_search('terminal-expenses',array_keys($views),true)+1;
    $views=array_slice($views,0,$inboxAfter,true)+['incoming-invoices'=>'Входящие счета']+array_slice($views,$inboxAfter,null,true);
}
$firstView=true;
?>
<nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
  <?php foreach ($views as $view=>$label):
      $carrier=$view==='carrier-registers';
      $terminal=$view==='terminal-invoices';
      $billingTab=$view==='client-billing';
      $inbox=$view==='incoming-invoices';
      $permission=match(true) {
          $inbox || $view==='etrn'=>null,
          $carrier=>'trip.carrier-invoices', $terminal=>'trip.terminal-invoices.view',
          default=>workspace_role_matrix_trip_view($view),
      };
      if ($permission!==null && !workspace_role_matrix_can($permission)) continue;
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
          !empty($diadocInvoiceInbox)=>$inbox,
          $terminalInvoiceView=>$terminal, $carrierRegisterView=>$carrier, $billingView=>$billingTab, default=>$tripView===$view,
      };
      $switchInPlace=!$carrierRegisterView && !$terminalInvoiceView && !$billingView && !$carrier && !$terminal && !$inbox && !$billingTab;
      $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
      if ($billingTab!==$billingView) unset($query['q']);
      $url=match(true) {
          $carrier=>'/carrier-invoices', $terminal=>'/terminal-invoices', $inbox=>'/incoming-invoices',
          default=>'/vitrine?'.http_build_query($query),
      };
      $settingsViewLabel=$label;
  ?>
  <?php if (!$firstView): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; $firstView=false; ?>
  <span class="vitrine-catalog-actions">
    <a class="vitrine-tariff-back<?= !$switchInPlace ? ' analytics-tab' : '' ?>"
       <?= $terminal ? 'data-terminal-invoice-link' : '' ?>
       <?php if ($inbox): ?>aria-label="Входящие счета" aria-describedby="diadoc-inbox-count"<?php endif; ?>
       <?php if ($switchInPlace): ?>data-trip-view-link="<?= $escape($view) ?>"<?php endif; ?>
       href="<?= $escape($viewUrl($url)) ?>"<?= $selected ? ' aria-current="page"' : '' ?>>
      <?php if ($selected): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
      <?php if ($inbox): ?>
      <span id="diadoc-inbox-count" aria-live="polite" aria-atomic="true" hidden
            data-diadoc-inbox-count data-bucket="<?= $escape($selected && empty($connectionDetail)
                && ($_GET['hidden']??null)!=='1' ? ($diadocInvoiceTab??'') : '') ?>">
        (<span data-diadoc-inbox-known></span><strong class="vitrine-inbox-count-new" data-diadoc-inbox-new hidden></strong>)
      </span>
      <?php endif; ?>
    </a>
    <?php if ($selected && !$carrier && !$terminal && !$inbox) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  </span>
  <?php endforeach; ?>
</nav>
