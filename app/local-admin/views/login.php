<?php
declare(strict_types=1);

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$path = static fn(string $value): string => $escape(app_url_path($value));
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="app-base-path" content="<?= $escape(runtime_config()['APP_BASE_PATH']) ?>">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <title>Вход — ЛК ДЛТК</title>
  <link rel="stylesheet" href="<?= $path('/assets/vitrine.css?v=unload-client-menu-position&notice-actions=1') ?>">
  <script src="<?= $path('/assets/vitrine-page-navigation.js?v=international-position') ?>"></script>
  <script defer src="<?= $path('/assets/workspace-paths.js') ?>"></script>
  <script defer src="<?= $path('/assets/vitrine-notifications.js?v=invoice-overlay-8') ?>"></script>
  <script defer src="<?= $path('/assets/vitrine-clipboard-menu.js?v=trip-row-actions') ?>"></script>
  <script defer src="<?= $path('/assets/workspace-auth.js?v=document-navigation&international-position=1') ?>"></script>
  <script src="<?= $path('/assets/vitrine-theme.js') ?>"></script>
</head>
<body class="vitrine auth-page">
  <header class="vitrine-topbar">
    <div class="sidebar-brand vitrine-brand">
      <span class="logo-mark" aria-hidden="true"></span>
      <span class="brand-name">ЛК ДЛТК</span>
    </div>
  </header>
  <main class="auth-layout">
    <form id="workspace-login" class="modal modal-sm auth-card" method="post" action="<?= $path($loginAction) ?>" aria-labelledby="login-title">
      <header class="modal-head">
        <h1 id="login-title" class="modal-title">Вход в систему</h1>
      </header>
      <div class="modal-body auth-fields">
        <label class="field">
          <span class="field-label">Логин</span>
          <input class="field-input" name="login" autocomplete="username" autofocus required maxlength="80">
        </label>
        <div class="field">
          <label class="field-label" for="workspace-password">Пароль</label>
          <div class="auth-password">
            <input class="field-input" id="workspace-password" name="password" type="password" autocomplete="current-password" required maxlength="256">
            <?php $passwordEyeField='workspace-password'; require __DIR__.'/password-eye.php'; ?>
          </div>
        </div>
      </div>
      <footer class="modal-foot">
        <button class="btn btn-primary auth-submit" type="submit">
          Войти
          <span class="auth-submit-spinner" aria-hidden="true" hidden></span>
        </button>
      </footer>
    </form>
  </main>
</body>
</html>
