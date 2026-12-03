<?php
declare(strict_types=1);
$actor=(int)workspace_current_user()['id'];
$preset=workspace_read_color_preset($actor)['value']??workspace_read_default_color_preset()['value']??null;
$url=static fn(string $path): string=>$escape(app_url_path($path));
$labels=[
    'telegram'=>['Telegram',['token'=>'Токен бота']],
    'dadata'=>['DaData',['apiKey'=>'API-ключ','secretKey'=>'Секрет для стандартизации']],
    'mail'=>['Системная почта',['login'=>'Логин','password'=>'Пароль']],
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
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <meta name="vitrine-navigation-account" content="<?= $actor ?>" data-viewport-cookie="<?= $escape(workspace_trip_viewport_cookie()) ?>">
  <meta name="vitrine-tab-key" content="<?= $escape(vitrine_tab_account_key($actor)) ?>">
  <title>Интеграции — ЛК ДЛТК</title>
  <script src="<?= $url('/assets/vitrine-page-navigation.js?v=1') ?>" data-await-tab></script>
  <script src="<?= $url('/assets/vitrine-theme.js') ?>" data-prepare-grid-layout></script>
  <?php $vitrineStylesheet(); ?>
  <script defer blocking="render" data-vitrine-gate-script src="<?= $url('/assets/vitrine-tab-gate.js?v=document-ready-frame') ?>"></script>
  <template id="vitrine-startup-scripts">
    <script data-src="<?= $url('/assets/workspace-activity.js?v=legacy-tables') ?>"></script>
    <script data-src="<?= $url('/assets/vitrine-notifications.js?v=deduplicate-notices') ?>"></script>
    <script data-src="<?= $url('/assets/vitrine-integrations.js?v=integration-directory-2') ?>"></script>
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
    <section class="vitrine-catalog-toolbar" aria-label="Управление справочником">
      <h1>Справочник: <strong>Интеграции</strong></h1>
    </section>
    <?php foreach ($labels as $provider=>[$title,$fields]): ?>
    <form id="integration-<?= $escape($provider) ?>" method="post" autocomplete="off" hidden></form>
    <?php endforeach; ?>
    <div class="vitrine-grid-region">
      <section class="table-card vitrine-table-card" aria-label="Справочник «Интеграции»">
        <div class="table-scroll vitrine-table-scroll" tabindex="0" role="region" aria-label="Таблица интеграций">
          <table class="table vitrine-table" data-integration-grid data-original-columns="A,B,C,D,E,F"
                 data-initial-widths='{"A":152,"B":178,"C":178,"D":408,"E":102,"F":212}'>
            <caption class="vitrine-sr-only">Справочник «Интеграции». Пустые поля сохраняют действующие учётные данные.</caption>
            <thead>
              <tr>
                <th scope="col" data-column="A">Интеграция</th>
                <th scope="col" data-column="B">Токен / API-ключ / Логин</th>
                <th scope="col" data-column="C">Секрет / Пароль</th>
                <th scope="col" data-column="D">Результат проверки</th>
                <th scope="col" data-column="E">Подключение</th>
                <th scope="col" data-column="F">Изменения</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($labels as $provider=>[$title,$fields]):
                  $status=$integrationSettings[$provider];
                  $check=$status['lastCheck'];
                  $checkText=$check ? $check['message'].' '
                      .(new DateTimeImmutable($check['checkedAt']))->setTimezone($moscow)->format('d.m.Y H:i').' МСК'
                      : 'Проверка ещё не проводилась.';
                  $formId='integration-'.$provider;
              ?>
              <tr data-integration-provider="<?= $escape($provider) ?>" data-integration-title="<?= $escape($title) ?>"
                  data-integration-version="<?= (int)$status['version'] ?>">
                <td data-column="A">
                  <?= $escape($title) ?>
                  <button type="button" class="vitrine-cell-icon" data-integration-toggle
                          data-employee-access-indicator="<?= $status['enabled'] ? 'active' : 'paused' ?>"
                          aria-label="<?= $escape(($status['enabled'] ? 'Отключить ' : 'Включить ').$title) ?>"
                          aria-pressed="<?= $status['enabled'] ? 'true' : 'false' ?>">
                    <?php require __DIR__.'/vitrine-play-pause.php'; ?>
                  </button>
                </td>
                <?php $column='B'; foreach ($fields as $key=>$label):
                    $passwordEyeField=$formId.'-'.$key;
                    $passwordEyeLabel='Показать значение: '.$label;
                    $passwordEyeInline=true;
                ?>
                <td data-column="<?= $column ?>">
                  <div class="auth-password">
                    <input class="field-input" type="password" id="<?= $escape($passwordEyeField) ?>" form="<?= $escape($formId) ?>"
                           autocomplete="new-password" spellcheck="false" maxlength="256" data-integration-key="<?= $escape($key) ?>"
                           aria-label="<?= $escape($title.': '.$label) ?>" data-integration-key-label="<?= $escape($label) ?>"
                           placeholder="<?= $status['saved'][$key] ? 'Сохранён' : 'Не задан' ?>">
                    <?php require __DIR__.'/password-eye.php'; unset($passwordEyeInline,$passwordEyeLabel); ?>
                  </div>
                </td>
                <?php $column='C'; endforeach; ?>
                <?php if (count($fields)<2): ?><td data-column="C">—</td><?php endif; ?>
                <td data-column="D"><span data-integration-status role="status" title="<?= $escape($checkText) ?>"><?= $escape($checkText) ?></span></td>
                <td data-column="E"><button type="button" class="btn btn-secondary" data-integration-check<?= $status['canCheck'] ? '' : ' disabled' ?>>Проверить</button></td>
                <td data-column="F">
                  <button type="submit" form="<?= $escape($formId) ?>" class="btn btn-primary" data-integration-save disabled>Сохранить</button>
                  <button type="reset" form="<?= $escape($formId) ?>" class="btn btn-secondary" data-integration-cancel disabled>Отмена</button>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    </div>
  </main>
</div>
</body>
</html>
