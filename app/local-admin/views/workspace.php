<?php
declare(strict_types=1);
$escape=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$layoutUserId=(int)workspace_current_user()['id'];
$canViewEmployees=workspace_role_matrix_can('users.journal') && workspace_employee_view_scope()!==null;
$canViewActivity=workspace_role_matrix_can('activity.journal');
$canViewTickets=workspace_tickets_can_manage();
$canCreateTicket=workspace_tickets_can_create() && $workspaceSection!=='tickets';
$sectionMarkup='';
if (in_array($workspaceSection,['tickets','connections'],true)) {
    ob_start();
    try {
        require __DIR__.($workspaceSection==='tickets' ? '/workspace-tickets.php' : '/workspace-connections.php');
        $sectionMarkup=ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
$showUndo=$workspaceSection==='catalogs';
$scriptSource = $showUndo ? 'data-src' : 'defer src';
$asset = static fn(string $name): string => $escape(app_url_path('/assets/'.$name));
$personalPreset=workspace_role_matrix_can('colors.personal') ? workspace_read_color_preset($layoutUserId) : null;
$colorPreset=$personalPreset['value']??workspace_read_default_color_preset()['value']??null;
$sectionTitle=match ($workspaceSection) {
    'catalogs'=>'Справочники', 'reports'=>'Сводные', 'activity'=>'Активность сотрудников',
    'tickets'=>'Тикеты', 'connections'=>'Журнал подключений', default=>'Журнал изменений',
};
?>
<!doctype html><html lang="ru" data-color-preset="<?= $colorPreset==='night' ? 'night' : 'light' ?>"><head><meta name="app-base-path" content="<?= htmlspecialchars(runtime_config()['APP_BASE_PATH'],ENT_QUOTES,'UTF-8') ?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?= $escape(csrf_token()) ?>"><meta name="workspace-event-cursor" content="<?= (int)wquery('SELECT COALESCE(MAX(id),0) FROM outbox_events')->fetchColumn() ?>"><title><?= $escape($sectionTitle) ?> — ЛК ДЛТК</title>
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="vitrine-navigation-account" content="<?= $layoutUserId ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <link rel="stylesheet" href="<?= $escape(app_url_path('/assets/vitrine.css?v=ticket-workflow-3&activity-day-chart=1&activity-totals-fill=1&activity-groups=1&ticket-attachments=1&activity-departments=1&connection-focus=1&diadoc-invoice-actions=4&diadoc-invoice-notice=3&announcement-focus=1&announcement-tone=1&notice-actions=1&analytics-period=149')) ?>">
<?php if ($canCreateTicket || $workspaceSection==='tickets'): ?>
  <meta name="workspace-ticket-colors" content="<?= $escape(wjson(['palette'=>workspace_palette(),'groups'=>WORKSPACE_TICKET_STATUS_GROUPS])) ?>"
        data-preset="<?= $escape($colorPreset??'base') ?>">
<?php endif; ?>

<script src="<?= $asset('vitrine-page-navigation.js?v=2') ?>" <?= $showUndo ? 'data-await-tab' : 'data-await-page' ?>></script>
<script src="<?= $asset('vitrine-theme.js?v=ticket-palette') ?>"></script>
<?php if ($showUndo): ?>
<meta name="workspace-user" content="<?= $layoutUserId ?>">
<meta name="vitrine-tab-key" content="<?= $escape(vitrine_tab_account_key($layoutUserId)) ?>">
<script defer blocking="render" data-vitrine-gate-script src="<?= $asset('vitrine-tab-gate.js?v=parallel-workspaces') ?>"></script>
<template id="vitrine-startup-scripts">
<?php endif; ?>
<?php require_once __DIR__.'/../src/WorkspaceDiadocRateAccess.php'; ?>
<?php foreach (['workspace-paths.js', 'vitrine-notifications.js?v=invoice-overlay-8&announcements=2',
    ...(diadoc_invoice_inbox_available() ? ['vitrine-diadoc-invoice-notices.js?v=15'] : []), 'vitrine-select.js',
    'vitrine-slot.js?v=announcement-schedule', 'vitrine-time-picker.js?v=announcements=1',
    'vitrine-calendar.js?v=trip-day-jump', 'vitrine-announcements.js?v=9',
    ...($workspaceSection==='activity' ? ['workspace-report-period.js?v=149'] : []),
    'workspace-catalogs.js', 'workspace.js?v=employee-activity-hours&feedback-tickets=1&activity-day-chart=1&activity-roles=1&activity-totals=1&activity-groups=2&activity-departments=1&analytics-route=1&connections=2&analytics-period=149', 'workspace-live.js?v=read-only-polling&connections=1', 'workspace-activity.js?v=legacy-tables',
    'vitrine-clipboard-menu.js?v=trip-row-actions'] as $name): ?>
<script <?= $scriptSource ?>="<?= $asset($name) ?>"></script>
<?php endforeach; ?>
<?php if ($canCreateTicket || $workspaceSection==='tickets'): ?>
<script <?= $scriptSource ?>="<?= $asset('vitrine-tickets.js?v=attachments-highlight&reopen=1&close-message=2') ?>"></script>
<?php endif; ?>
<?php if ($showUndo): ?>
<script data-src="<?= $asset('vitrine-trip-delivered.js?v=trip-order-structured&view-mount=2&carrier-only=1') ?>"></script>
<script data-src="<?= $asset('vitrine-undo.js?v=undo-redo&delivered-trip-lock=1&undo-scopes=2&parallel-workspaces=2') ?>"></script>
</template>
<?php endif; ?>
</head>
<body class="vitrine workspace" data-workspace-section="<?= $escape($workspaceSection) ?>">
<?php if ($showUndo): ?>
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
<div data-vitrine-tab-workspace hidden inert>
<?php endif; ?>
<header class="ws-header"><a class="ws-brand" href="<?= htmlspecialchars(app_url_path('/vitrine'),ENT_QUOTES,'UTF-8') ?>">ЛК ДЛТК</a><nav id="ws-tables" aria-label="Рабочие таблицы"></nav><span class="ws-user" id="ws-user"></span><form method="post" action="<?= htmlspecialchars(app_url_path('/logout'),ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="csrf" value="<?= $escape(csrf_token()) ?>"><button class="btn" type="submit">Выйти</button></form></header>
<nav class="ws-sections" aria-label="Разделы">
  <?php if (workspace_role_matrix_can('journal.history')): ?><a href="<?= $escape(app_url_path('/workspace?section=history')) ?>">Журнал изменений</a><?php endif; ?>
  <?php if (workspace_role_matrix_can('journal.catalogs')): ?><a href="<?= $escape(app_url_path('/workspace?section=catalogs')) ?>">Справочники</a><?php endif; ?>
  <?php if (workspace_role_matrix_can('journal.reports')): ?><a href="<?= $escape(app_url_path('/workspace?section=reports')) ?>">Сводные</a><?php endif; ?>
  <?php if ($canViewActivity): ?><a href="<?= $escape(app_url_path('/workspace?section=activity')) ?>">Активность сотрудников</a><?php endif; ?>
  <?php if ($canViewTickets): ?><a href="<?= $escape(app_url_path('/workspace?section=tickets')) ?>">Тикеты</a><?php endif; ?>
  <?php if (workspace_role_matrix_can('integrations.view') && in_array('superadmin',workspace_current_role_codes(),true)): ?><a href="<?= $escape(app_url_path('/workspace?section=connections')) ?>">Журнал подключений</a><?php endif; ?>
  <?php if ($canViewEmployees): ?><a href="<?= $escape(app_url_path('/vitrine?catalog=employees')) ?>">Учётные записи</a><?php endif; ?>
  <?php if (workspace_announcements_can_send()): ?><a href="#workspace-announcements" data-announcement-open="compose" aria-haspopup="dialog">Центр уведомлений</a><?php endif; ?>
  <a href="#workspace-announcements" data-announcement-open="mine" aria-haspopup="dialog">Мои уведомления</a>
</nav>
<main class="ws-main"><div class="ws-caption"><h1 id="ws-title"><?= $escape($sectionTitle) ?></h1><?php if ($showUndo) require __DIR__.'/vitrine-undo-button.php'; ?><span id="ws-connection" data-live-status>Серверный стенд · БД</span></div><div id="ws-content" aria-live="polite"<?= $canViewEmployees ? ' data-employee-filter' : '' ?>><?= $sectionMarkup ?></div></main>
<?php if ($canCreateTicket) require __DIR__.'/vitrine-ticket-form.php'; ?>
<?php require __DIR__.'/vitrine-announcements.php'; ?>
<?php if ($showUndo): ?><?php require __DIR__.'/vitrine-trip-delivered-dialog.php'; ?></div><?php endif; ?>
</body></html>
