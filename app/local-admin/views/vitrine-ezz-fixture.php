<?php
$escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$observedAt=$snapshot['observedAt'];
$moscowTime=$observedAt ? (new DateTimeImmutable($observedAt))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s') : '';
$reloadUrl=app_url_path('/api/workspace/ezz-fixture?recordId='.$id);
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <title>Испытательный сценарий ЭЗЗ</title>
  <link rel="stylesheet" href="<?= $escape(app_url_path('/assets/vitrine.css?ezz-dialog=20&ezz-cell-ellipsis=1&notice-actions=1')) ?>">
  <script defer src="<?= $escape(app_url_path('/assets/vitrine-ezz.js?v=93')) ?>"></script>
</head>
<body>
<main class="content ui-detail-card">
  <section class="panel">
    <header class="modal-head"><h1 class="modal-title">Испытательный сценарий ЭЗЗ</h1></header>
    <div class="panel-section">
      <p>Подставной транспорт. Рейс <?= (int)$trip['row_num'] ?>.</p>
      <p>Версия <?= $snapshot['revision'] ?><?php if ($observedAt): ?>
        · <time datetime="<?= $escape($observedAt) ?>"><?= $escape($moscowTime) ?></time> МСК<?php endif; ?></p>
      <p role="status" data-ezz-fixture-status><?= $escape(workspace_ezz_status_label($message['state'])) ?></p>
      <?php if ($message['reason']!==''): ?><p><?= $escape($message['reason']) ?></p><?php endif; ?>
      <a href="<?= $escape($reloadUrl) ?>" data-ezz-fixture-reload hidden>Открыть актуальный документ</a>
      <form data-ezz-fixture-form data-record-id="<?= (int)$id ?>" data-revision="<?= $snapshot['revision'] ?>"
            data-message-id="<?= $escape($snapshot['reference']['messageId']) ?>">
        <?php if ($message['state']==='draft'): ?>
          <button type="submit" class="btn btn-primary" value="sent" disabled>Смоделировать ручную отправку</button>
        <?php elseif ($message['state']==='sent'): ?>
          <button type="submit" class="btn btn-primary" value="accepted" disabled>Подтвердить Т2</button>
          <label>Причина отказа <input class="input" name="reason" maxlength="1000"></label>
          <button type="submit" class="btn btn-secondary" value="rejected" disabled>Отклонить Т2</button>
        <?php endif; ?>
      </form>
    </div>
  </section>
</main>
</body>
</html>
