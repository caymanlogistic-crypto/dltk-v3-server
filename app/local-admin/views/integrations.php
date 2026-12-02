<?php
declare(strict_types=1);
$actor=(int)workspace_current_user()['id'];
$preset=workspace_read_color_preset($actor)['value']??workspace_read_default_color_preset()['value']??null;
$url=static fn(string $path): string=>$escape(app_url_path($path));
$labels=[
    'telegram'=>['Telegram',['token'=>'Токен бота']],
    'dadata'=>['DaData',['apiKey'=>'API-ключ','secretKey'=>'Секрет для стандартизации']],
];
$moscow=new DateTimeZone('Europe/Moscow');
?>
<!doctype html>
<html lang="ru" data-color-preset="<?= $preset==='night' ? 'night' : 'light' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="app-base-path" content="<?= $escape(runtime_config()['APP_BASE_PATH']) ?>">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <meta name="vitrine-navigation-account" content="<?= $actor ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <meta name="vitrine-tab-key" content="<?= $escape(vitrine_tab_account_key($actor)) ?>">
  <title>Интеграции — ЛК ДЛТК</title>
  <script src="<?= $url('/assets/vitrine-page-navigation.js?v=1') ?>" data-await-tab></script>
  <script src="<?= $url('/assets/vitrine-theme.js') ?>"></script>
  <?php $vitrineStylesheet(); ?>
  <script defer blocking="render" data-vitrine-gate-script src="<?= $url('/assets/vitrine-tab-gate.js?v=document-ready-frame') ?>"></script>
  <template id="vitrine-startup-scripts">
    <script data-src="<?= $url('/assets/vitrine-notifications.js?v=deduplicate-notices') ?>"></script>
    <script data-src="<?= $url('/assets/vitrine-integrations.js?v=key-entry-focus') ?>"></script>
  </template>
</head>
<body class="vitrine">
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
<a class="vitrine-skip" href="#workspace" data-vitrine-tab-skip hidden>К настройкам</a>
<div class="app app--workspace" data-vitrine-tab-workspace hidden inert>
  <header class="vitrine-topbar">
    <a class="sidebar-brand vitrine-brand" href="<?= $url('/vitrine') ?>"><span class="logo-mark" aria-hidden="true"></span><span class="brand-name">ЛК ДЛТК</span></a>
    <nav class="vitrine-topnav" aria-label="Основная навигация">
      <div class="vitrine-nav-start">
        <a class="nav-item" href="<?= $url('/vitrine?table=vyvoz') ?>"><span class="nav-label">Автовывоз</span></a>
        <a class="nav-item is-active" aria-current="page" href="<?= $url('/system/integrations') ?>"><span class="nav-label">Интеграции</span></a>
      </div>
    </nav>
  </header>
  <main class="content ui-detail-card" id="workspace" tabindex="-1">
    <section class="vitrine-catalog-toolbar" aria-label="Управление интеграциями">
      <h1>Интеграции</h1>
    </section>
    <div class="ws-cards">
      <?php foreach ($labels as $provider=>[$title,$fields]):
          $status=integrations_status($provider,$integrationSettings[$provider]);
          $check=$status['lastCheck'];
          $checkDate=$check ? (new DateTimeImmutable($check['checkedAt']))->setTimezone($moscow)->format('d.m.Y H:i') : '';
      ?>
      <form class="vitrine-message" method="post" autocomplete="off" data-integration-provider="<?= $escape($provider) ?>"
            data-integration-version="<?= (int)$status['version'] ?>" aria-labelledby="integration-<?= $escape($provider) ?>">
        <h2 id="integration-<?= $escape($provider) ?>"><?= $escape($title) ?></h2>
        <label class="checkbox-item vitrine-editor-status-group">
          <input type="checkbox" name="enabled"<?= $status['enabled'] ? ' checked' : '' ?>>
          <span class="checkbox-mark" aria-hidden="true"></span>
          <span>Включить <?= $escape($title) ?></span>
        </label>
        <?php foreach ($fields as $key=>$label): ?>
        <label class="vitrine-editor-field-group">
          <span class="field-label"><?= $escape($label) ?></span>
          <input class="field-input vitrine-editor-field" name="<?= $escape($key) ?>" type="password"
                 autocomplete="new-password" spellcheck="false" maxlength="256" data-integration-key
                 placeholder="<?= $status['saved'][$key] ? 'Сохранён' : 'Не задан' ?>">
        </label>
        <?php endforeach; ?>
        <p>Пустые поля сохраняют действующие ключи.</p>
        <?php if ($provider==='dadata'): ?><p>Проверка по публичному ИНН использует API-ключ.</p><?php endif; ?>
        <p data-integration-status role="status"><?= $check ? $escape($check['message'].' '.$checkDate.' МСК') : 'Проверка ещё не проводилась.' ?></p>
        <div class="vitrine-editor-actions">
          <button type="submit" class="btn btn-primary" data-integration-save disabled>Сохранить</button>
          <button type="button" class="btn btn-secondary" data-integration-check<?= $status['saved'][array_key_first($fields)] ? '' : ' disabled' ?>>Проверить</button>
          <button type="reset" class="btn btn-secondary" data-integration-cancel disabled>Отмена</button>
        </div>
      </form>
      <?php endforeach; ?>
    </div>
  </main>
</div>
</body>
</html>
