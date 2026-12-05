<?php
declare(strict_types=1);
$views = [
    'triage'=>['К разбору', ['new','answered','rework']],
    'in_progress'=>['В работе', ['in_progress']],
    'awaiting_reply'=>['Ждём ответа', ['awaiting_reply']],
    'review'=>['Ждём подтверждения', ['review']],
    'closed'=>['Закрытые', ['closed','accepted']],
];
$authorId = null;
if (isset($_GET['author'])) {
    $authorId = filter_var($_GET['author'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($authorId===false) throw new ApiError('invalid_author', 'Некорректный номер учётной записи.');
    $views = ['all'=>['Все статусы', []]] + $views;
}
$defaultStatus = array_key_first($views);
$status = $_GET['status'] ?? $defaultStatus;
if (!is_string($status) || !isset($views[$status])) $status = $defaultStatus;
$authorParams = $authorId===null ? [] : ['author'=>$authorId];
$filterParams = [...$authorParams, 'status'=>$status];
$pageParams = $filterParams;
$beforeAt = $_GET['beforeAt'] ?? null;
if (is_string($beforeAt) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', $beforeAt)) {
    $pageParams['before'] = workspace_ticket_id($_GET['before'] ?? null);
    $pageParams['beforeAt'] = $beforeAt;
}
$queueUrl = static fn(array $params=[]): string => app_url_path('/workspace?'.http_build_query(
    ['section'=>'tickets', ...$params]
));
$ticketAuthor = static function (array $ticket): string {
    $account = $ticket['author_login'] ?? 'учётная запись №'.(int)$ticket['author_id'];
    return $ticket['author_name']===$account ? $account : $ticket['author_name'].' ('.$account.')';
};
$ageLabel = static fn(int $seconds): string => $seconds < 60 ? $seconds.' с' : intdiv($seconds, 60).' мин';
if (isset($_GET['ticket'])):
    $ticket = workspace_ticket_select(workspace_ticket_id($_GET['ticket']), $authorId);
    $actions = workspace_ticket_actions($ticket['status'], true);
    $events = workspace_ticket_events($ticket);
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
  <a class="vitrine-tariff-back" href="<?= $escape($queueUrl($pageParams)) ?>"><?= $authorId===null ? 'К очереди тикетов' : 'К тикетам автора' ?></a>
  <article class="table-card ws-tickets-detail">
    <h2>Тикет №<?= (int)$ticket['id'] ?></h2>
    <p><a href="<?= $escape($queueUrl(['author'=>(int)$ticket['author_id']])) ?>"><?= $escape($ticketAuthor($ticket)) ?></a>
      · <?= $escape(workspace_ticket_time($ticket['created_at'])) ?> МСК ·
      <span class="ws-ticket-status" data-ticket-status="<?= $escape($ticket['status']) ?>"><?= $escape(workspace_ticket_status_label($ticket['status'], true)) ?></span></p>
    <?php if ($ticket['description']!==''): ?><p class="ws-tickets-description"><?= $escape($ticket['description']) ?></p><?php endif; ?>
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
    <?php if ($events): ?>
      <h3>История тикета</h3>
      <ol class="ws-ticket-events">
        <?php foreach ($events as $event): ?>
          <li>
            <strong><?= $escape($event['label']) ?></strong>
            <div class="ws-ticket-event-meta"><?= $escape($event['author'].' · '.$event['time']) ?> МСК</div>
            <?php if ($event['message']!==''): ?><p class="ws-tickets-description"><?= $escape($event['message']) ?></p><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
    <?php if ($actions): ?>
      <div data-ticket-admin-actions data-ticket="<?= (int)$ticket['id'] ?>" data-revision="<?= (int)$ticket['revision'] ?>"
           data-account="<?= (int)workspace_current_user()['id'] ?>" data-actions="<?= $escape(wjson($actions)) ?>"></div>
    <?php endif; ?>
    <details class="ws-ticket-context-details"><summary>Технический контекст</summary>
    <ul class="ws-tickets-context">
      <?php if (isset($context['capturedAt'])): ?><li>Контекст снят <?= $escape(workspace_ticket_time($context['capturedAt'])) ?> МСК</li><?php endif; ?>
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
          <li><?= $escape(workspace_ticket_time($entry['created_at'])) ?> · №<?= (int)$entry['id'] ?> ·
            <?= $escape($entry['action'].' / '.$entry['category']) ?>
            <?php if ($entry['table_slug']): ?> · <?= $escape($entry['table_slug']) ?><?php endif; ?>
            <?php if ($entry['row_num']): ?> · строка <?= (int)$entry['row_num'] ?><?php endif; ?>
            <?php if ($entry['field_key']): ?> · <?= $escape($entry['field_key']) ?><?php endif; ?>
            <?php if ($entry['column_label']): ?> <?= $escape($entry['column_label']) ?><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    </details>
  </article>
<?php else:
    $author = null;
    if ($authorId!==null) {
        $author = wquery(
            'SELECT t.author_id,t.author_name,u.login AS author_login
             FROM workspace_tickets t LEFT JOIN users u ON u.id=t.author_id
             WHERE t.author_id=? ORDER BY t.id DESC LIMIT 1', [$authorId]
        )->fetch();
        if (!$author) throw new ApiError('ticket_author_missing', 'Тикеты этого автора не найдены.', 404);
    }
    $authorArgs = $authorId===null ? [] : [$authorId];
    $authorWhere = $authorId===null ? '' : ' WHERE author_id=?';
    $counts = wquery('SELECT status,COUNT(*) AS total FROM workspace_tickets'.$authorWhere.' GROUP BY status', $authorArgs)
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $where = $authorId===null ? [] : ['t.author_id=?'];
    $args = $authorArgs;
    $states = $views[$status][1];
    if ($states) {
        $where[] = 't.status IN ('.implode(',', array_fill(0, count($states), '?')).')';
        array_push($args, ...$states);
    }
    if (isset($pageParams['before'])) {
        $where[] = '(t.updated_at,t.id)<(?,?)';
        array_push($args, $pageParams['beforeAt'], $pageParams['before']);
    }
    $whereSql = $where ? ' WHERE '.implode(' AND ', $where) : '';
    $tickets = wquery(
        'SELECT t.id,t.status,t.author_id,t.author_name,u.login AS author_login,t.updated_at,LEFT(t.description,160) AS preview,
                (SELECT COUNT(*) FROM workspace_ticket_files f WHERE f.ticket_id=t.id) AS file_count,
                (SELECT LEFT(e.message,160) FROM workspace_ticket_events e WHERE e.ticket_id=t.id ORDER BY e.id DESC LIMIT 1) AS latest_message
         FROM workspace_tickets t LEFT JOIN users u ON u.id=t.author_id'.$whereSql.'
         ORDER BY t.updated_at DESC,t.id DESC LIMIT 41', $args
    )->fetchAll();
    $more = count($tickets)>40;
    if ($more) array_pop($tickets);
?>
  <?php if ($author!==null): ?>
    <a class="vitrine-tariff-back" href="<?= $escape($queueUrl()) ?>">К общей очереди тикетов</a>
    <h2>Тикеты автора · <?= $escape($ticketAuthor($author)) ?></h2>
  <?php endif; ?>
  <nav class="ws-sections ws-tickets-statuses" aria-label="Статус тикетов">
    <?php foreach ($views as $key=>[$label,$states]):
        $count = array_sum($states ? array_intersect_key($counts, array_flip($states)) : $counts); ?>
      <a href="<?= $escape($queueUrl([...$authorParams, 'status'=>$key])) ?>"<?= $key===$status ? ' aria-current="page"' : '' ?>><?= $escape($label.($count ? ' · '.$count : '')) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if (!$tickets): ?>
    <p class="ws-empty">Тикетов с этим статусом нет.</p>
  <?php else: ?>
    <div class="ws-scroll">
      <table class="ws-table">
        <thead><tr><th scope="col">Номер</th><th scope="col">Описание</th><th scope="col">Статус</th><th scope="col">Автор</th><th scope="col">Файлы</th><th scope="col">Обновлён, МСК</th></tr></thead>
        <tbody>
          <?php foreach ($tickets as $ticket): ?>
            <tr>
              <td><a href="<?= $escape($queueUrl([...$pageParams, 'ticket'=>(int)$ticket['id']])) ?>">№<?= (int)$ticket['id'] ?></a></td>
              <td><?= $escape($ticket['preview']!=='' ? $ticket['preview'] : 'Файлы к тикету') ?>
                <?php if ($ticket['latest_message'] && in_array($ticket['status'], ['answered','rework'], true)): ?>
                  <div class="ws-ticket-event-meta"><?= $escape($ticket['latest_message']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="ws-ticket-status" data-ticket-status="<?= $escape($ticket['status']) ?>"><?= $escape(workspace_ticket_status_label($ticket['status'], true)) ?></span></td>
              <td><a href="<?= $escape($queueUrl(['author'=>(int)$ticket['author_id']])) ?>"><?= $escape($ticketAuthor($ticket)) ?></a></td>
              <td><?= (int)$ticket['file_count'] ?: '—' ?></td>
              <td><?= $escape(workspace_ticket_time($ticket['updated_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($more): $last = end($tickets); ?>
      <a class="vitrine-tariff-back" href="<?= $escape($queueUrl([...$filterParams, 'before'=>(int)$last['id'], 'beforeAt'=>$last['updated_at']])) ?>">Более ранние тикеты</a>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
