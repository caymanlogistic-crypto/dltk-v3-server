<?php
declare(strict_types=1);
$status = $_GET['status'] ?? 'new';
if (!is_string($status) || !isset(WORKSPACE_TICKET_STATUSES[$status])) $status = 'new';
$queueUrl = static fn(array $params=[]): string => app_url_path('/workspace?'.http_build_query(
    ['section'=>'tickets', ...$params]
));
$ticketTime = static function (string $value): string {
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
};
$ticketAuthor = static function (array $ticket): string {
    $account = $ticket['author_login'] ?? 'учётная запись №'.(int)$ticket['author_id'];
    return $ticket['author_name']===$account ? $account : $ticket['author_name'].' ('.$account.')';
};
$ageLabel = static fn(int $seconds): string => $seconds < 60 ? $seconds.' с' : intdiv($seconds, 60).' мин';
if (isset($_GET['ticket'])):
    $ticket = wquery(
        'SELECT t.id,t.author_id,t.author_name,u.login AS author_login,t.status,t.description,t.context,t.created_at
         FROM workspace_tickets t LEFT JOIN users u ON u.id=t.author_id WHERE t.id=?',
        [workspace_ticket_id($_GET['ticket'])]
    )->fetch();
    if (!$ticket) throw new ApiError('ticket_missing', 'Тикет не найден.', 404);
    $files = wquery(
        'SELECT position,filename,mime FROM workspace_ticket_files WHERE ticket_id=? ORDER BY position', [(int)$ticket['id']]
    )->fetchAll();
    $context = json_decode($ticket['context'], true, 16, JSON_THROW_ON_ERROR);
    $page = workspace_ticket_page($context['page'] ?? null);
    $snapshotLabels = [
        'notice'=>'Ошибка в интерфейсе','script'=>'Ошибка JavaScript',
        'promise'=>'Ошибка асинхронной операции','offline'=>'Пропало соединение',
    ];
?>
  <a class="vitrine-tariff-back" href="<?= $escape($queueUrl(['status'=>$status])) ?>">К очереди тикетов</a>
  <article class="table-card ws-tickets-detail">
    <h2>Тикет №<?= (int)$ticket['id'] ?></h2>
    <p><?= $escape($ticketAuthor($ticket)) ?> · <?= $escape($ticketTime($ticket['created_at'])) ?> МСК ·
      <span class="ws-ticket-status" data-ticket-status="<?= $escape($ticket['status']) ?>"><?= $escape(WORKSPACE_TICKET_STATUSES[$ticket['status']]) ?></span></p>
    <?php if ($ticket['description']!==''): ?><p class="ws-tickets-description"><?= $escape($ticket['description']) ?></p><?php endif; ?>
    <form class="vitrine-catalog-actions" data-ticket-update data-ticket="<?= (int)$ticket['id'] ?>"
          data-status="<?= $escape($ticket['status']) ?>" aria-label="Изменить статус тикета">
      <?php foreach (WORKSPACE_TICKET_STATUSES as $key=>$label): if ($key!==$ticket['status']): ?>
        <button type="submit" value="<?= $escape($key) ?>" class="btn <?= $key==='in_progress' ? 'btn-primary' : 'btn-secondary' ?>" disabled><?= $escape($label) ?></button>
      <?php endif; endforeach; ?>
    </form>
    <?php if ($files): ?>
      <h3>Приложенные файлы</h3>
      <ul class="ws-ticket-files">
        <?php foreach ($files as $file):
            $image = str_starts_with($file['mime'], 'image/');
            $fileUrl = app_url_path('/api/workspace/ticket-file?'.http_build_query([
                'ticket'=>(int)$ticket['id'],'position'=>(int)$file['position'],
            ])); ?>
          <li>
            <a href="<?= $escape($fileUrl.($image ? '' : '&download=1')) ?>">
              <?= $escape($file['filename']) ?>
              <?php if ($image): ?><img class="ws-ticket-image" src="<?= $escape($fileUrl) ?>" alt="" loading="lazy"><?php endif; ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <h3>Технический контекст</h3>
    <ul class="ws-tickets-context">
      <?php if (isset($context['capturedAt'])): ?><li>Контекст снят <?= $escape($ticketTime($context['capturedAt'])) ?> МСК</li><?php endif; ?>
      <?php if ($page!==null): ?><li>Страница <a href="<?= $escape(app_url_path($page)) ?>"><?= $escape($page) ?></a></li><?php endif; ?>
      <?php if (isset($context['row'])): ?><li>Строка <?= (int)$context['row'] ?><?= isset($context['column']) ? ' · Столбец '.$escape($context['column']) : '' ?></li>
      <?php elseif (isset($context['column'])): ?><li>Столбец <?= $escape($context['column']) ?></li><?php endif; ?>
      <?php if (!empty($context['browser'])): ?><li>Браузер <?= $escape($context['browser']) ?></li><?php endif; ?>
      <?php if (isset($context['viewport'])): ?><li>Окно <?= (int)$context['viewport'][0] ?> × <?= (int)$context['viewport'][1] ?> px</li><?php endif; ?>
      <?php if (isset($context['theme'])): ?><li>Тема <?= $context['theme']==='night' ? 'ночная' : 'светлая' ?></li><?php endif; ?>
      <li>Версия <code><?= $escape($context['version'] ?? APP_MARKER) ?></code></li>
    </ul>
    <?php if (!empty($context['pages'])): ?>
      <h3>Недавние страницы</h3>
      <ul class="ws-tickets-context">
        <?php foreach (array_reverse($context['pages']) as $entry):
            $recent = workspace_ticket_page($entry['page'] ?? null);
            if ($recent===null) continue; ?>
          <li><a href="<?= $escape(app_url_path($recent)) ?>"><?= $escape($recent) ?></a>
            · <?= $escape($ageLabel($entry['ageSeconds'])) ?> назад</li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if (!empty($context['errors'])): ?>
      <h3>Недавние ошибки</h3>
      <ul class="ws-tickets-context">
        <?php foreach (array_reverse($context['errors']) as $entry): ?>
          <li><?= $escape($snapshotLabels[$entry['kind']]) ?> · <?= $escape($ageLabel($entry['ageSeconds'])) ?> назад</li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if (!empty($context['audit'])): ?>
      <h3>Последние записи журнала за 30 минут</h3>
      <ul class="ws-tickets-context">
        <?php foreach ($context['audit'] as $entry): ?>
          <li><?= $escape($ticketTime($entry['created_at'])) ?> · №<?= (int)$entry['id'] ?> ·
            <?= $escape($entry['action'].' / '.$entry['category']) ?>
            <?php if ($entry['table_slug']): ?> · <?= $escape($entry['table_slug']) ?><?php endif; ?>
            <?php if ($entry['row_num']): ?> · строка <?= (int)$entry['row_num'] ?><?php endif; ?>
            <?php if ($entry['field_key']): ?> · <?= $escape($entry['field_key']) ?><?php endif; ?>
            <?php if ($entry['column_label']): ?> <?= $escape($entry['column_label']) ?><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </article>
<?php else:
    $before = isset($_GET['before']) ? workspace_ticket_id($_GET['before']) : null;
    $where = $before!==null ? ' AND t.id<?' : '';
    $args = $before!==null ? [$status,$before] : [$status];
    $tickets = wquery(
        'SELECT t.id,t.status,t.author_id,t.author_name,u.login AS author_login,t.created_at,LEFT(t.description,160) AS preview,
                (SELECT COUNT(*) FROM workspace_ticket_files f WHERE f.ticket_id=t.id) AS file_count
         FROM workspace_tickets t LEFT JOIN users u ON u.id=t.author_id
         WHERE t.status=?'.$where.' ORDER BY t.id DESC LIMIT 41', $args
    )->fetchAll();
    $more = count($tickets)>40;
    if ($more) array_pop($tickets);
?>
  <nav class="ws-sections ws-tickets-statuses" aria-label="Статус тикетов">
    <?php foreach (WORKSPACE_TICKET_STATUSES as $key=>$label): ?>
      <a href="<?= $escape($queueUrl(['status'=>$key])) ?>"<?= $key===$status ? ' aria-current="page"' : '' ?>><?= $escape($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if (!$tickets): ?>
    <p class="ws-empty">Тикетов с этим статусом нет.</p>
  <?php else: ?>
    <div class="ws-scroll">
      <table class="ws-table">
        <thead><tr><th scope="col">Номер</th><th scope="col">Описание</th><th scope="col">Статус</th><th scope="col">Файлы</th><th scope="col">Автор</th><th scope="col">Создан, МСК</th></tr></thead>
        <tbody>
          <?php foreach ($tickets as $ticket): ?>
            <tr>
              <td><a href="<?= $escape($queueUrl(['status'=>$status,'ticket'=>(int)$ticket['id']])) ?>">№<?= (int)$ticket['id'] ?></a></td>
              <td><?= $escape($ticket['preview']!=='' ? $ticket['preview'] : 'Файлы к тикету') ?></td>
              <td><span class="ws-ticket-status" data-ticket-status="<?= $escape($ticket['status']) ?>"><?= $escape(WORKSPACE_TICKET_STATUSES[$ticket['status']]) ?></span></td>
              <td><?= (int)$ticket['file_count'] ?: '—' ?></td>
              <td><?= $escape($ticketAuthor($ticket)) ?></td>
              <td><?= $escape($ticketTime($ticket['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($more): ?><a class="vitrine-tariff-back" href="<?= $escape($queueUrl(['status'=>$status,'before'=>(int)end($tickets)['id']])) ?>">Более ранние тикеты</a><?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
