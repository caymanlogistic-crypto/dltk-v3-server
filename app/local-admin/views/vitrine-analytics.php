<?php
require_once __DIR__.'/../src/WorkspaceDiadocRateAccess.php';
$marginCatalogId = vitrine_analytics_margin_catalog($boundCatalogMenu);
$canCreateTicket = workspace_tickets_can_create();
?>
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
  <title>Сводный отчёт — ЛК ДЛТК</title>
  <?php $vitrineStylesheet(); ?>
  <?php if ($canCreateTicket): ?>
  <meta name="workspace-ticket-colors" content="<?= $escape(wjson(['palette'=>workspace_palette(),'groups'=>WORKSPACE_TICKET_STATUS_GROUPS])) ?>"
        data-preset="<?= $escape($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??'base') ?>">
  <?php endif; ?>
  <script src="<?= $escape($viewUrl('/assets/vitrine-theme.js?v=ticket-palette&trip-opening=2')) ?>"></script>
  <script src="<?= $escape($viewUrl('/assets/vitrine-page-navigation.js?v=terminal-views-handoff&viewport-import=1&trip-opening=2')) ?>" data-await-page></script>
  <?php foreach (['workspace-paths.js','vitrine-notifications.js?v=invoice-overlay-8',
      ...(diadoc_invoice_inbox_available() ? ['vitrine-diadoc-invoice-notices.js?v=15'] : []),'vitrine.js?v=topbar-opens-right&audit-v1=1',
      'vitrine-select.js?v=filter-field-anchor&option-display=1&audit-v1=1',
      ...($marginCatalogId!==null ? ['vitrine-quick-catalog.js?v=analytics-margin-popup&history=1'] : []),
      ...(function_exists('diagnostics_enabled') && diagnostics_enabled() ? ['vitrine-diagnostics.js?v=coverage-1'] : []),
      'vitrine-column-resize.js?v=2','workspace-analytics-columns.js?v=8','vitrine-slot.js?v=receivables-decimal-limit',
      'vitrine-calendar.js?v=trip-day-jump','workspace-report-period.js?v=149',
      'workspace-analytics.js?v=period149&analytics-directions&header-reports=4&summary-client-split=5&day-label=2&card-scope=7&attempt-time=2&today-events=2&today-counter-label=1&terminal-managers=1&column-width=2&panel-divider=1&diagnostics=1&unload-points=1&analytics-access=2&exception-carrier=1&all-analytics-column-order=1&receivables=23&diadoc-difference-tone=7&diadoc-invoice-panel=4&diadoc-menu-count=1','workspace.js?v=analytics-route=1&diagnostics=1&analytics-width-save=2&analytics-order=1&receivables-conflict=1','workspace-activity.js?v=legacy-tables'] as $name): ?>
  <script defer src="<?= $escape($viewUrl('/assets/'.$name)) ?>"></script>
  <?php endforeach; ?>
  <?php if ($canCreateTicket): ?>
  <script defer src="<?= $escape($viewUrl('/assets/vitrine-tickets.js?v=attachments-highlight&reopen=1&close-message=2&analytics=1')) ?>"></script>
  <?php endif; ?>
</head>
<body class="vitrine">
<a class="vitrine-skip" href="#workspace">К отчёту</a>
<div class="app app--workspace">
  <?php require __DIR__.'/vitrine-topbar.php'; ?>
  <main class="content ui-detail-card analytics-page" id="workspace" tabindex="-1"
        data-analytics-width-scope="<?= (($_GET['layoutScope']??null)==='system' && workspace_role_matrix_can('display.defaults'))
            ? 'system' : (workspace_role_matrix_can('display.personal') ? 'personal' : 'readonly') ?>"
        data-analytics-personal-layout="<?= workspace_role_matrix_can('display.personal') ? '1' : '0' ?>"
        data-analytics-red="<?= $escape(workspace_palette()[0]['fill']) ?>"
        data-analytics-preset="<?= $escape($preferences['colorPreset']['value']??$preferences['defaultColorPreset']['value']??$preferences['settings']['preset']??'base') ?>">
    <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar analytics-header" aria-label="Управление отчётом">
      <h1><strong>Сводный отчёт</strong></h1>
      <nav class="vitrine-catalog-actions" aria-label="Направления и общие отчёты" data-analytics-directions></nav>
      <nav class="vitrine-catalog-actions" aria-label="Разделы сводного отчёта" data-analytics-tabs></nav>
    </section>
    <?php if (workspace_analytics_can_share()): ?>
      <template data-analytics-eye-icon><?php require __DIR__.'/vitrine-eye-icon.php'; ?></template>
    <?php endif; ?>
    <template data-analytics-column-grip><?php require __DIR__.'/vitrine-drag-grip.php'; ?></template>
    <div class="analytics-period" role="group" aria-label="Период отчёта, МСК" data-analytics-toolbar></div>
    <div class="table-scroll">
      <div class="ws-main" id="ws-content" data-vitrine-analytics aria-live="polite"></div>
    </div>
    <?php if (workspace_role_matrix_can('analytics.view')): ?>
      <template data-receivable-edit-icon>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5 4 4M5 19l4-1L20 7l-3-3L6 15l-1 4Z"/></svg>
      </template>
      <dialog class="vitrine-catalog-dialog" data-receivable-editor
              aria-labelledby="analytics-receivable-title" aria-describedby="analytics-receivable-client">
        <form method="dialog">
          <header class="modal-head">
            <h2 class="modal-title" id="analytics-receivable-title">Лимит клиента</h2>
          </header>
          <div class="modal-body analytics-receivable-form">
            <p id="analytics-receivable-client">
              <strong data-receivable-client-name></strong>
              <strong class="analytics-receivable-warning" data-receivable-reason hidden></strong>
            </p>
            <label class="ws-field">Новый лимит, ₽
              <input class="field-input" type="text" name="amount" inputmode="decimal" maxlength="24" autofocus>
            </label>
            <label class="analytics-receivable-check">
              <input class="ui-checkbox" type="checkbox" name="blocked"> Заблокировать клиента
            </label>
            <p data-receivable-warning role="status" hidden></p>
          </div>
          <footer class="modal-foot">
            <button type="button" class="btn btn-secondary" data-receivable-cancel>Отмена</button>
            <button type="submit" class="btn btn-primary" data-receivable-save>Сохранить</button>
          </footer>
        </form>
      </dialog>
    <?php endif; ?>
    <?php if ($marginCatalogId!==null) require __DIR__.'/vitrine-quick-catalog-dialog.php'; ?>
  </main>
</div>
<?php if ($canCreateTicket) require __DIR__.'/vitrine-ticket-form.php'; ?>
</body>
</html>
