<?php
$escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
  <title>Испытательный сценарий ЭЗЗ</title>
  <link rel="stylesheet" href="<?= $escape(app_url_path('/assets/vitrine.css')) ?>">
  <script defer src="<?= $escape(app_url_path('/assets/vitrine-ezz.js?v=3')) ?>"></script>
</head>
<body>
<main class="content ui-detail-card">
  <section class="table-card">
    <header class="modal-head"><h1 class="modal-title">Испытательный сценарий ЭЗЗ</h1></header>
    <div class="modal-body">
      <p>Подставной транспорт. Рейс <?= (int)$id ?>.</p>
      <p role="status" data-ezz-fixture-status><?= $escape(WORKSPACE_EZZ_STATUS[$message['state']]) ?></p>
      <?php if ($message['reason']!==''): ?><p><?= $escape($message['reason']) ?></p><?php endif; ?>
      <form data-ezz-fixture-form data-record-id="<?= (int)$id ?>">
        <?php if ($message['state']==='draft'): ?>
          <button type="submit" class="btn btn-primary" value="sent">Смоделировать ручную отправку</button>
        <?php elseif ($message['state']==='sent'): ?>
          <button type="submit" class="btn btn-primary" value="accepted">Подтвердить Т2</button>
          <label>Причина отказа <input class="input" name="reason" maxlength="1000"></label>
          <button type="submit" class="btn btn-secondary" value="rejected">Отклонить Т2</button>
        <?php endif; ?>
      </form>
    </div>
  </section>
</main>
</body>
</html>
