<?php $tabMessageTitle = $tabIssue === 'session-changed' ? 'Сеанс Витрины изменился' : 'Не удалось загрузить Витрину'; ?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $escape($tabMessageTitle) ?> — ЛК ДЛТК</title>
  <?php $vitrineStylesheet(); ?>
</head>
<body class="vitrine"<?= $tabMessageEmbedded ? ' data-vitrine-catalog' : '' ?>>
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
</body>
</html>
