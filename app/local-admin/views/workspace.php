<?php
declare(strict_types=1);
$escape=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$layoutUserId=(int)workspace_current_user()['id'];
$canViewEmployees=workspace_employee_view_scope()!==null;
$showUndo=$workspaceSection==='catalogs';
$scriptSource = $showUndo ? 'data-src' : 'defer src';
$asset = static fn(string $name): string => $escape(app_url_path('/assets/'.$name));
$personalPreset=workspace_edits_layout_defaults($layoutUserId) ? null : workspace_read_color_preset($layoutUserId);
$colorPreset=$personalPreset['value']??workspace_read_default_color_preset()['value']??null;
?>
<!doctype html><html lang="ru" data-color-preset="<?= $colorPreset==='night' ? 'night' : 'light' ?>"><head><meta name="app-base-path" content="<?= htmlspecialchars(runtime_config()['APP_BASE_PATH'],ENT_QUOTES,'UTF-8') ?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?= $escape(csrf_token()) ?>"><meta name="workspace-event-cursor" content="<?= (int)wquery('SELECT COALESCE(MAX(id),0) FROM outbox_events')->fetchColumn() ?>"><title>Рабочая система — ЛК ДЛТК</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(app_url_path('/assets/vitrine.css?v=undo-redo'),ENT_QUOTES,'UTF-8') ?>">

<script src="<?= $asset('vitrine-theme.js') ?>"></script>
<?php if ($showUndo): ?>
<meta name="workspace-user" content="<?= $layoutUserId ?>">
<meta name="vitrine-tab-key" content="<?= $escape(vitrine_tab_account_key($layoutUserId)) ?>">
<script defer blocking="render" src="<?= $asset('vitrine-tab-gate.js?v=navigation-handoff') ?>"></script>
<template id="vitrine-startup-scripts">
<?php endif; ?>
<?php foreach (['workspace-paths.js', 'vitrine-notifications.js?v=deduplicate-notices', 'vitrine-select.js',
    'workspace-catalogs.js', 'workspace.js?v=catalog-tab-recovery', 'workspace-live.js?v=read-only-polling',
    'vitrine-clipboard-menu.js'] as $name): ?>
<script <?= $scriptSource ?>="<?= $asset($name) ?>"></script>
<?php endforeach; ?>
<?php if ($showUndo): ?>
<script data-src="<?= $asset('vitrine-undo.js?v=undo-redo') ?>"></script>
</template>
<?php endif; ?>
</head>
<body class="vitrine workspace" data-workspace-section="<?= $escape($workspaceSection) ?>">
<?php if ($showUndo): ?>
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
<div data-vitrine-tab-workspace hidden inert>
<?php endif; ?>
<header class="ws-header"><a class="ws-brand" href="<?= htmlspecialchars(app_url_path('/vitrine'),ENT_QUOTES,'UTF-8') ?>">ЛК ДЛТК</a><nav id="ws-tables" aria-label="Рабочие таблицы"></nav><span class="ws-user" id="ws-user"></span><form method="post" action="<?= htmlspecialchars(app_url_path('/logout'),ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="csrf" value="<?= $escape(csrf_token()) ?>"><button class="btn" type="submit">Выйти</button></form></header>
<nav class="ws-sections" aria-label="Разделы"><a href="<?= htmlspecialchars(app_url_path('/workspace?section=history'),ENT_QUOTES,'UTF-8') ?>">Журнал изменений</a><a href="<?= htmlspecialchars(app_url_path('/workspace?section=catalogs'),ENT_QUOTES,'UTF-8') ?>">Справочники</a><a href="<?= htmlspecialchars(app_url_path('/workspace?section=reports'),ENT_QUOTES,'UTF-8') ?>">Сводные</a><?php if ($canViewEmployees): ?><a href="<?= htmlspecialchars(app_url_path('/vitrine?catalog=employees'),ENT_QUOTES,'UTF-8') ?>">Учётные записи</a><?php endif; ?></nav>
<main class="ws-main"><div class="ws-caption"><h1 id="ws-title">Загрузка…</h1><?php if ($showUndo) require __DIR__.'/vitrine-undo-button.php'; ?><span id="ws-connection" data-live-status>Серверный стенд · БД</span></div><div id="ws-content" aria-live="polite"<?= $canViewEmployees ? ' data-employee-filter' : '' ?>></div></main>
<?php if ($showUndo): ?></div><?php endif; ?>
</body></html>
