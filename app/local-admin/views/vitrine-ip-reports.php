<?php
$ipReport=$ipReport??null;
$ipSelected=$ipReport['report']??(is_string($_GET['report']??null) ? $_GET['report'] : array_key_first(WORKSPACE_IP_REPORTS));
$ipUrl=static function(string $report,?string $month=null,bool $calculation=false) use ($viewUrl): string {
    $query=['report'=>$report];
    if ($month!==null) $query['month']=$month;
    if ($calculation) $query['view']='calculation';
    return $viewUrl('/ip-reports?'.http_build_query($query));
};
$renderIpTable=static function(string $label,array $headings,array $rows,array $amounts=[],?array $total=null,array $subtotals=[],int $labelSpan=1) use ($escape): void {
    $renderTotal=static function(array $row,string $class) use ($escape,$amounts,$labelSpan): void { ?>
      <tr class="<?= $class ?>">
        <th scope="row" colspan="<?= $labelSpan ?>"><?= $escape($row[0]) ?></th>
        <?php foreach (array_slice($row,$labelSpan,null,true) as $index=>$value): ?>
          <td<?= in_array($index,$amounts,true) ? ' class="analytics-amount"' : '' ?>><?= $escape((string)($value??'—')) ?></td>
        <?php endforeach; ?>
      </tr>
    <?php }; ?>
    <div class="ws-scroll" role="region" aria-label="<?= $escape($label) ?>" tabindex="0">
      <table class="ws-table" aria-label="<?= $escape($label) ?>">
        <thead><tr>
          <?php foreach ($headings as $index=>$caption): ?>
            <th scope="col"<?= in_array($index,$amounts,true) ? ' class="analytics-amount"' : '' ?>><?= $escape($caption) ?></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
          <?php foreach ($rows as $rowIndex=>$row): ?>
          <tr>
            <?php foreach ($row as $index=>$value): ?>
            <td class="<?= in_array($index,$amounts,true) ? 'analytics-amount' : 'analytics-wrap-text' ?>"><?= $escape((string)($value??'—')) ?></td>
            <?php endforeach; ?>
          </tr>
          <?php if (isset($subtotals[$rowIndex])) $renderTotal($subtotals[$rowIndex],'analytics-group-subtotal'); ?>
          <?php endforeach; ?>
          <?php if (!$rows): ?>
            <tr><td class="ws-empty" colspan="<?= count($headings) ?>">Нет данных за выбранный период.</td></tr>
          <?php endif; ?>
        </tbody>
        <?php if ($total!==null): ?>
          <tfoot><?php $renderTotal($total,''); ?></tfoot>
        <?php endif; ?>
      </table>
    </div>
<?php }; ?>
<!doctype html>
<html lang="ru" data-color-preset="<?= ($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??null)==='night' ? 'night' : 'light' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="app-base-path" content="<?= $escape(runtime_config()['APP_BASE_PATH']) ?>">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <meta name="vitrine-navigation-account" content="<?= (int)$currentUser['id'] ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <title>ИП — ЛК ДЛТК</title>
  <?php $vitrineStylesheet(); ?>
  <script src="<?= $escape($viewUrl('/assets/vitrine-theme.js?v=ticket-palette&trip-opening=2')) ?>"></script>
  <script src="<?= $escape($viewUrl('/assets/vitrine-page-navigation.js?v=terminal-views-handoff&viewport-import=1&trip-opening=2')) ?>"></script>
  <?php foreach (['workspace-paths.js','vitrine-notifications.js?v=feedback-tickets','vitrine.js?v=topbar-opens-right&audit-v1=1',
      'workspace-activity.js?v=legacy-tables'] as $name): ?>
    <script defer src="<?= $escape($viewUrl('/assets/'.$name)) ?>"></script>
  <?php endforeach; ?>
</head>
<body class="vitrine">
<a class="vitrine-skip" href="#workspace">К отчётам ИП</a>
<div class="app app--workspace">
  <?php require __DIR__.'/vitrine-topbar.php'; ?>
  <main class="content ui-detail-card analytics-page ip-reports-page" id="workspace" tabindex="-1">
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
    </section>
    <div class="table-scroll">
      <div class="ws-main">
        <div class="analytics-layout">
          <?php if ($ipReport===null): ?>
          <section class="analytics-list">
            <header class="analytics-report-heading"><h2><?= $escape(WORKSPACE_IP_REPORTS[$ipSelected]??'Отчёты ИП') ?></h2></header>
            <p class="analytics-note" role="alert"><?= $escape($error??'Отчёт временно недоступен.') ?></p>
          </section>
          <?php else:
            $ipData=$ipReport['data'];
            require __DIR__.($ipSelected==='vacant-areas' ? '/vitrine-ip-vacancy.php' : '/vitrine-ip-expenses.php');
          endif; ?>
        </div>
      </div>
    </div>
  </main>
</div>
</body>
</html>
