<?php
$vitrinePageMessage ??= [
    'title'=>$tabIssue==='session-changed' ? 'Сеанс Витрины изменился' : 'Не удалось загрузить Витрину',
    'description'=>$tabIssue==='session-changed' ? 'Нажмите «Повторить», чтобы открыть Витрину с текущим входом.'
        : 'Нажмите «Повторить», чтобы загрузить страницу снова.',
    'url'=>$tabRetryUrl,
    'link'=>'Повторить',
];
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $escape($vitrinePageMessage['title']) ?> — ЛК ДЛТК</title>
  <?php $vitrineStylesheet(); ?>
</head>
<body class="vitrine"<?= !empty($tabMessageEmbedded) ? ' data-vitrine-catalog' : '' ?>>
<?php require __DIR__.'/vitrine-tab-message.php'; ?>
</body>
</html>
