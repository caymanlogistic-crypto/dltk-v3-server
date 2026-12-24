<?php
declare(strict_types=1);
$views=[];
foreach (WORKSPACE_TRIP_VIEW_LABELS as $view=>$label) {
    $views[$view]=$label;
    if ($view==='terminal-expenses') {
        $views['client-billing']=WORKSPACE_TRIP_VIEW_LABELS['client-billing'];
        $views['carrier-registers']='Счета перевозчиков';
        $views['terminal-invoices']='Счета терминалов';
        if (diadoc_invoice_inbox_available(includeSuperadmin:true)) $views['incoming-invoices']='Входящие счета';
    }
}
?>
<nav class="vitrine-catalog-actions" aria-label="Виды Автовывоза">
  <?php $firstView=true; foreach ($views as $view=>$label):
      $registry=$view==='carrier-registers';
      $terminal=$view==='terminal-invoices';
      $inbox=$view==='incoming-invoices';
      $permission=match(true) {
          $inbox || $view==='etrn'=>null,
          $registry=>'trip.carrier-invoices', $terminal=>'trip.terminal-invoices.view',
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
      if ($view==='client-billing' && !$billingView) {
          require_once __DIR__.'/../src/WorkspaceTripBilling.php';
          if (!$tripTable || !trip_billing_can_view()) continue;
      }
      $terminalInvoiceView=$terminalInvoiceView??false;
      $selected=match(true) {
          !empty($diadocInvoiceInbox)=>$inbox,
          $terminalInvoiceView=>$terminal, $carrierRegisterView=>$registry,
          $billingView=>$view==='client-billing', default=>$tripView===$view,
      };
      $switchInPlace=!$carrierRegisterView && !$billingView && !$terminalInvoiceView && !$registry && !$terminal && !$inbox && $view!=='client-billing';
      $query=$tripViewQuery+['tripView'=>$view==='' ? 'main' : $view];
      if (($view==='client-billing')!==$billingView) unset($query['q']);
      $settingsViewLabel=$label;
      $url=match(true) {
          $registry=>'/carrier-invoices', $terminal=>'/terminal-invoices', $inbox=>'/incoming-invoices',
          default=>'/vitrine?'.http_build_query($query),
      };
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
    <?php if ($selected && !$registry && !$terminal && !$inbox) require __DIR__.'/vitrine-grid-settings-button.php'; ?>
  </span>
  <?php endforeach; ?>
</nav>
