<?php
require_once __DIR__.'/../src/WorkspaceAnalytics.php';
$ipReport=$ipReport??null;
$ipSelected=$ipReport['report']??(is_string($_GET['report']??null) ? $_GET['report'] : array_key_first(WORKSPACE_IP_REPORTS));
$ipWidthScope=($_GET['layoutScope']??null)==='system' && workspace_role_matrix_can('display.defaults')
    ? 'system' : (workspace_role_matrix_can('display.personal') ? 'personal' : 'readonly');
$ipRentViews=['summary'=>'Сводка','invoices'=>'Счета'];
$ipRentView='summary';
if ($ipSelected==='monthly-rent-invoices') {
    if ($ipReport===null) $preferences=workspace_preferences($currentTable);
    $requestedView=$_GET['view']??null;
    if (is_string($requestedView) && isset($ipRentViews[$requestedView])) $ipRentView=$requestedView;
}
$ipPanelMonth=null;
$requestedMonth=$_GET['month']??null;
if ($ipReport!==null && workspace_ip_report_is_month($requestedMonth)) {
    if ($ipSelected==='monthly-rent-invoices' && $ipRentView==='summary'
        && in_array($requestedMonth,array_column($ipReport['data']['months'],'service_month'),true)) {
        $ipPanelMonth=$requestedMonth;
    } elseif ($ipSelected==='variable-expenses' && ($_GET['view']??null)!=='month') {
        $ipPanelMonth=$ipReport['month'];
    }
}
$ipPanelMinimum=$ipPanelMonth===null ? null : match ($ipSelected) {
    'monthly-rent-invoices'=>WORKSPACE_IP_RENT_INVOICES_PANEL_WIDTH,
    'variable-expenses'=>WORKSPACE_IP_EXPENSE_INVOICES_PANEL_WIDTH,
};
$ipUrl=static function(string $report,?string $month=null,?string $view=null) use ($viewUrl,$ipWidthScope): string {
    $query=['report'=>$report];
    if ($month!==null) $query['month']=$month;
    if ($view!==null) $query['view']=$view;
    if ($ipWidthScope==='system') $query['layoutScope']='system';
    return $viewUrl('/ip-reports?'.http_build_query($query));
};
$renderIpTable=static function(string $label,array $headings,array $rows,array $amounts=[],?array $total=null,
    array $subtotals=[],int $labelSpan=1,array $alertAmounts=[],string $layoutPart='',?int $alertTotalAmount=null,
    array $secondaryAmounts=[],?int $minimumTableWidth=null,array $minimumColumnWidths=[],array $rowLinks=[]) use ($escape,$ipSelected,$ipWidthScope): void {
    $weights=WORKSPACE_IP_REPORT_COLUMN_WEIGHTS[$ipSelected][$layoutPart]??[];
    $layout=['direction'=>'ip','report'=>$ipSelected,'part'=>$layoutPart];
    if ($ipWidthScope==='system') $layout['layoutScope']='system';
    $renderTotal=static function(array $row,string $class,?int $alertAmount=null) use ($escape,$amounts,$labelSpan): void { ?>
      <tr class="<?= $class ?>">
        <th scope="row" colspan="<?= $labelSpan ?>"><?= $escape($row[0]) ?></th>
        <?php foreach (array_slice($row,$labelSpan,null,true) as $index=>$value): ?>
          <td<?= in_array($index,$amounts,true) ? ' class="analytics-amount"' : '' ?>><?php if ($alertAmount===$index): ?><strong class="analytics-amount-warning"><?= $escape((string)$value) ?></strong><?php else: ?><?= $escape((string)($value??'—')) ?><?php endif; ?></td>
        <?php endforeach; ?>
      </tr>
    <?php }; ?>
    <div class="ws-scroll" role="region" aria-label="<?= $escape($label) ?>" tabindex="0"
         data-ip-column-layout="<?= $escape(http_build_query($layout)) ?>"
         data-ip-widths="<?= $escape(json_encode(workspace_analytics_width_preferences($layout,null),JSON_THROW_ON_ERROR)) ?>"<?= $minimumTableWidth===null ? '' : ' data-ip-table-width="'.$minimumTableWidth.'"' ?>>
      <table class="ws-table" aria-label="<?= $escape($label) ?>">
        <colgroup>
          <?php foreach ($weights as $index=>$weight): ?>
            <col data-ip-column-weight="<?= $weight ?>"<?= isset($minimumColumnWidths[$index]) ? ' data-ip-column-minimum="'.$minimumColumnWidths[$index].'"' : '' ?>>
          <?php endforeach; ?>
        </colgroup>
        <thead><tr>
          <?php foreach ($headings as $index=>$caption): ?>
            <th scope="col"<?= in_array($index,$amounts,true) ? ' class="analytics-amount"' : '' ?>><span class="vitrine-column-label"><?= $escape($caption) ?></span></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
          <?php foreach ($rows as $rowIndex=>$row): ?>
          <tr<?= !empty($rowLinks[$rowIndex]['active']) ? ' class="is-selected"' : '' ?>>
            <?php foreach ($row as $index=>$value): ?>
            <td class="<?= in_array($index,$amounts,true) ? 'analytics-amount' : 'analytics-wrap-text' ?>">
              <?php if ($index===0 && isset($rowLinks[$rowIndex])): $link=$rowLinks[$rowIndex]; ?>
                <a class="vitrine-tariff-back analytics-text-button" id="<?= $escape($link['id']) ?>"
                   href="<?= $escape($link['href']) ?>"<?= !empty($link['active']) ? ' aria-current="true"' : '' ?>><?= $escape((string)$value) ?></a>
              <?php elseif (in_array($index,(array)($alertAmounts[$rowIndex]??[]),true) && $value!==null && $value!=='—'): ?>
                <strong class="analytics-amount-warning"><?= $escape((string)$value) ?></strong>
              <?php else: ?><?= $escape((string)($value??'—')) ?><?php endif; ?>
              <?php if (isset($secondaryAmounts[$rowIndex][$index])): ?>
                <br><small class="cell-muted analytics-secondary-amount">с НДС <?= $escape($secondaryAmounts[$rowIndex][$index]) ?></small>
              <?php endif; ?>
            </td>
            <?php endforeach; ?>
          </tr>
          <?php if (isset($subtotals[$rowIndex])) $renderTotal($subtotals[$rowIndex],'analytics-group-subtotal'); ?>
          <?php endforeach; ?>
          <?php if (!$rows): ?>
            <tr><td class="ws-empty" colspan="<?= count($headings) ?>">Нет данных за выбранный период.</td></tr>
          <?php endif; ?>
        </tbody>
        <?php if ($total!==null): ?>
          <tfoot><?php $renderTotal($total,'',$alertTotalAmount); ?></tfoot>
        <?php endif; ?>
      </table>
    </div>
<?php }; ?>
<!doctype html>
<html lang="ru" data-color-preset="<?= ($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??null)==='night' ? 'night' : 'light' ?>">
<head>
  <meta charset="utf-8">
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="app-base-path" content="<?= $escape(runtime_config()['APP_BASE_PATH']) ?>">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <meta name="vitrine-navigation-account" content="<?= (int)$currentUser['id'] ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <title>ИП — ЛК ДЛТК</title>
  <?php $vitrineStylesheet(); ?>
  <script src="<?= $escape($viewUrl('/assets/vitrine-theme.js?v=ticket-palette&trip-opening=2')) ?>"></script>
  <script src="<?= $escape($viewUrl('/assets/vitrine-page-navigation.js?v=terminal-views-handoff&viewport-import=1&trip-opening=2')) ?>"></script>
  <?php require_once __DIR__.'/../src/WorkspaceDiadocRateAccess.php'; ?>
  <?php foreach (['workspace-paths.js','vitrine-notifications.js?v=invoice-overlay-8',
      ...(diadoc_invoice_inbox_available() ? ['vitrine-diadoc-invoice-notices.js?v=15'] : []),'vitrine.js?v=topbar-opens-right&audit-v1=1',
      'vitrine-column-resize.js?v=2','workspace-analytics-columns.js?v=12',
      'workspace.js?v=analytics-route=1&analytics-width-save=2&analytics-order=1&receivables-conflict=1&ip-rent=12',
      'workspace-activity.js?v=legacy-tables'] as $name): ?>
    <script defer src="<?= $escape($viewUrl('/assets/'.$name)) ?>"></script>
  <?php endforeach; ?>
</head>
<body class="vitrine">
<a class="vitrine-skip" href="#workspace">К отчётам ИП</a>
<div class="app app--workspace">
  <?php require __DIR__.'/vitrine-topbar.php'; ?>
  <main class="content ui-detail-card analytics-page ip-reports-page" id="workspace" tabindex="-1" data-analytics-width-scope="<?= $ipWidthScope ?>">
    <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar analytics-header" aria-label="Отчёты ИП">
      <h1><strong>ИП</strong></h1>
      <nav class="vitrine-catalog-actions" aria-label="Отчёты ИП">
        <?php foreach (WORKSPACE_IP_REPORTS as $id=>$title): ?>
          <span class="vitrine-catalog-actions">
            <?php if ($id!==array_key_first(WORKSPACE_IP_REPORTS)): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
            <a class="vitrine-tariff-back analytics-tab"
               href="<?= $escape($ipUrl($id)) ?>"<?= $id===$ipSelected ? ' aria-current="page"' : '' ?>>
               <?php if ($id===$ipSelected): ?><strong><?= $escape($title) ?></strong><?php else: ?><?= $escape($title) ?><?php endif; ?>
            </a>
          </span>
        <?php endforeach; ?>
      </nav>
      <?php if ($ipSelected==='monthly-rent-invoices'): ?>
      <nav class="vitrine-catalog-actions" aria-label="Разделы отчёта по аренде" data-analytics-tabs>
        <?php foreach ($ipRentViews as $view=>$label):
            $active=$view===$ipRentView;
            $query=['report'=>$ipSelected];
            if ($view!=='summary') $query['view']=$view;
            if ($ipWidthScope==='system') $query['layoutScope']='system'; ?>
          <span class="vitrine-catalog-actions">
            <?php if ($view!=='summary'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
            <a class="vitrine-tariff-back analytics-tab" href="<?= $escape($viewUrl('/ip-reports?'.http_build_query($query))) ?>"<?= $active ? ' aria-current="page"' : '' ?>>
               <?php if ($active): ?><strong><?= $escape($label) ?></strong><?php else: ?><?= $escape($label) ?><?php endif; ?>
            </a>
          </span>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>
    </section>
    <div class="table-scroll">
      <div class="ws-main" id="ws-content" data-vitrine-ip-reports>
        <div class="analytics-layout<?= $ipPanelMonth===null ? '' : ' has-panel' ?>"<?=
            $ipPanelMinimum===null ? '' : ' data-ip-panel-minimum="'.($ipPanelMinimum+28).'"' ?>>
          <?php if ($ipReport===null): ?>
          <section class="analytics-list">
            <header class="analytics-report-heading"><h2><?= $escape($ipSelected==='monthly-rent-invoices'
                ? $ipRentViews[$ipRentView] : (WORKSPACE_IP_REPORTS[$ipSelected]??'Отчёты ИП')) ?></h2></header>
            <p class="analytics-note" role="alert"><?= $escape($error??'Отчёт временно недоступен.') ?></p>
          </section>
          <?php else:
            $ipData=$ipReport['data'];
            require __DIR__.match ($ipSelected) {
              'vacant-areas'=>'/vitrine-ip-vacancy.php',
              'monthly-rent-invoices'=>'/vitrine-ip-rent-invoices.php',
              'variable-expenses'=>($_GET['view']??null)==='month'
                  ? '/vitrine-ip-expense-summary.php' : '/vitrine-ip-expense-month-overview.php',
            };
          endif; ?>
        </div>
      </div>
    </div>
  </main>
</div>
</body>
</html>
