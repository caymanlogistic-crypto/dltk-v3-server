<?php
declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = static fn(string $path): string => $esc(app_url_path($path));
$number = static fn(mixed $value): string => is_numeric($value) ? number_format((float)$value, 1, ',', ' ') : '—';
$clock = static fn(int $stamp): string => (new DateTimeImmutable('@'.$stamp))
    ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m H:i:s');
$day = ($_GET['period'] ?? null) === 'day';
$filter = $_GET['operation'] ?? null;
$filter = is_string($filter) && isset($operations[$filter]) ? $filter : null;
$period = $day ? 'day' : 'hour';
$link = static fn(string $period, ?string $operation=null): string => $url('/system/diagnostics?'.http_build_query(
    ['period'=>$period] + ($operation ? ['operation'=>$operation] : [])));
$theme = workspace_read_default_color_preset()['value'] ?? null;
$reportFresh = isset($report['timestamp']) && time() - (int)$report['timestamp'] <= 25 && !empty($report['healthy']);
$sources = ['server'=>'PHP', 'resource'=>'HTTP в браузере', 'visible'=>'Первый кадр', 'browser'=>'Браузер',
    'ws'=>'WebSocket', 'edge'=>'Apache'];
$stageNames = ['session'=>'Начало PHP и сессия', 'auth'=>'Авторизация', 'handler'=>'Обработчик (включая SQL)',
    'encode'=>'Формирование JSON', 'cpu_php'=>'CPU процесса PHP за запрос', 'db_connect'=>'Подключение MySQL',
    'db_prepare'=>'Подготовка SQL',
    'db_statement'=>'Выполнение SQL', 'db_fetch'=>'Получение результатов PDO', 'db_begin'=>'Начало транзакции',
    'db_commit'=>'Коммит', 'db_rollback'=>'Откат', 'ttfb'=>'Время до заголовков',
    'download'=>'Загрузка тела', 'wait'=>'До отправки запроса', 'paint'=>'До кадра после загрузки',
    'paint_after'=>'От получения ответа до кадра', 'browser_script'=>'Самый долгий вызов JS в кадре',
    'browser_layout'=>'Стили и отрисовка', 'edge_response_kib'=>'Размер тела ответа',
    'input'=>'Ожидание обработки ввода', 'render'=>'Обработка и отрисовка',
    'delivery'=>'Возраст события на сервере', 'dispatch'=>'Отправка пакета'];
$comparison = $report['comparison'] ?? null;
$summary = $report[$day ? 'day' : 'summary'] ?? [];
$cutoff = ($report['timestamp'] ?? time()) - ($day ? 86400 : 3600);
$details = array_filter($report['details'] ?? [], static fn(array $trace): bool => $trace['recorded'] >= $cutoff);
if ($filter !== null) {
    $summary = array_filter($summary, static fn(array $row): bool => $row['op'] === $filter);
    $details = array_filter($details, static fn(array $trace): bool => in_array($filter,
        array_column(array_filter($trace, 'is_array'), 'op'), true));
}
$host = $report['system']['host'] ?? [];
$database = $report['system']['database'] ?? [];
$pool = $host['fpm'] ?? [];
$counters = $report['counts'] ?? [];
$status = !$enabled ? 'Сбор отключён в настройках экземпляра.' : (!$reportFresh
    ? 'Нет свежих данных сборщика.' : 'Сбор работает.');
$systemMetrics = [
    'CPU сервера, %'=>$host['cpu_pct'] ?? null, 'Самое занятое ядро, %'=>$host['core_peak_pct'] ?? null,
    'Доступная память, МиБ'=>$host['memory_available_mib'] ?? null, 'Использование swap, МиБ'=>$host['swap_used_mib'] ?? null,
    'Ожидание диска, мс'=>$host['disk_delay_ms'] ?? null, 'Свободно на диске, МиБ'=>$host['disk_free_mib'] ?? null,
    'Ожидание CPU (PSI), %'=>$host['pressure']['cpu']['some'] ?? null,
    'Ожидание памяти (PSI), %'=>$host['pressure']['memory']['some'] ?? null,
    'Ожидание ввода-вывода (PSI), %'=>$host['pressure']['io']['some'] ?? null,
    'Очередь PHP-FPM ДЛТК'=>$pool['listen queue'] ?? null, 'Активные процессы PHP-FPM ДЛТК'=>$pool['active processes'] ?? null,
    'Срабатывания предела PHP-FPM за интервал'=>$pool['limit_delta'] ?? null,
    'CPU MySQL, % ядра'=>$host['services']['mysql']['cpu_pct'] ?? null,
    'Память MySQL, МиБ'=>$host['services']['mysql']['memory_mib'] ?? null,
    'CPU общего PHP-FPM, % ядра'=>$host['services']['php_shared']['cpu_pct'] ?? null,
    'CPU WebSocket ДЛТК, % ядра'=>$host['services']['realtime']['cpu_pct'] ?? null,
    'Потоки MySQL в работе, весь экземпляр'=>$database['status']['threads_running'] ?? null,
    'Подключения к MySQL, весь экземпляр'=>$database['status']['threads_connected'] ?? null,
    'Ожидания блокировок ДЛТК в момент замера'=>$database['lock_waits'] ?? null,
    'Чтения InnoDB с диска за интервал, весь экземпляр'=>$database['delta']['innodb_buffer_pool_reads'] ?? null,
    'Записи InnoDB за интервал, весь экземпляр'=>$database['delta']['innodb_data_writes'] ?? null,
    'Ожидание блокировок InnoDB за интервал, мс'=>$database['delta']['innodb_row_lock_time'] ?? null,
];
$classify = static function(array $trace): string {
    $server = $trace['server'] ?? null;
    $browser = $trace['browser'] ?? null;
    $http = $trace['resource'] ?? null;
    $ws = $trace['ws'] ?? null;
    if ($ws !== null && $ws['ms'] >= ($browser['ms'] ?? 0)) return 'Задержка до доставки WebSocket';
    if ($browser !== null) {
        if ($browser['op'] === 'request_incomplete') return 'Ответ или его замер недоступен';
        if ($browser['op'] === 'live_disconnect') return 'Потеря соединения';
        if ($browser['op'] === 'live_apply') return 'Обновление в браузере';
        return 'Работа браузера';
    }
    if ($server === null && isset($trace['edge'])) return 'Ошибка или задержка на входе Apache';
    if (($http['stages']['paint_after'] ?? 0) > max(200, 0.6*($http['stages']['paint'] ?? 0))) return 'Вероятно, обработка после ответа в браузере';
    if ($server === null || ($server['outcome'] ?? '') === 'error') return 'Нужно проверить ошибку ответа';
    $total = max(1, $server['ms'], $http['ms'] ?? 0);
    $db = array_sum(array_filter($server['stages'], static fn(string $name): bool => str_starts_with($name,'db_'),
        ARRAY_FILTER_USE_KEY));
    if ($db >= 0.6*$total) return 'Вероятно, ожидание MySQL или получение данных';
    if (($server['stages']['cpu_php'] ?? 0) >= 0.55*$total) return 'Вероятно, вычисления PHP';
    if ($server['ms'] - $db >= 0.6*$total) return 'Задержка внутри PHP, причина требует сверки';
    if (($http['stages']['download'] ?? 0) >= 0.6*$total) return 'Долгая загрузка тела';
    if ($http && $http['ms'] - $server['ms'] >= 0.6*$total) return 'Передача или ожидание до PHP';
    return 'Причина по этим замерам не выделяется';
};
?>
<!doctype html>
<html lang="ru" data-color-preset="<?= $theme === 'night' ? 'night' : 'light' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="app-base-path" content="<?= $esc(runtime_config()['APP_BASE_PATH']) ?>">
  <meta name="csrf-token" content="<?= $esc(csrf_token()) ?>">
  <title>Производительность — ЛК ДЛТК</title>
  <script src="<?= $url('/assets/vitrine-theme.js') ?>"></script>
  <?php $vitrineStylesheet(); ?>
</head>
<body class="vitrine">
<a class="vitrine-skip" href="#workspace">К показателям</a>
<div class="app app--workspace">
  <header class="vitrine-topbar">
    <a class="sidebar-brand vitrine-brand" href="<?= $url('/vitrine') ?>"><span class="logo-mark" aria-hidden="true"></span><span class="brand-name">ЛК ДЛТК</span></a>
    <nav class="vitrine-topnav" aria-label="Основная навигация">
      <div class="vitrine-nav-start">
        <a class="nav-item" href="<?= $url('/vitrine?table=vyvoz') ?>"><span class="nav-label">Автовывоз</span></a>
        <a class="nav-item is-active" aria-current="page" href="<?= $url('/system/diagnostics') ?>"><span class="nav-label">Производительность</span></a>
      </div>
    </nav>
  </header>
  <main class="content ui-detail-card" id="workspace" tabindex="-1">
    <section class="vitrine-catalog-toolbar" aria-label="Управление отчётом">
      <h1>Производительность</h1>
      <nav class="vitrine-catalog-actions" aria-label="Период">
        <a class="vitrine-tariff-back" href="<?= $link('hour',$filter) ?>"<?= !$day ? ' aria-current="page"' : '' ?>>Последний час</a>
        <span class="cell-muted" aria-hidden="true">│</span>
        <a class="vitrine-tariff-back" href="<?= $link('day',$filter) ?>"<?= $day ? ' aria-current="page"' : '' ?>>Последние сутки</a>
        <?php if ($filter): ?><a class="vitrine-tariff-back" href="<?= $link($period) ?>">Все операции</a><?php endif; ?>
      </nav>
      <a class="btn btn-secondary" href="<?= $link($period,$filter) ?>">Обновить</a>
    </section>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Отчёт о производительности">
    <p class="panel-section" role="status"><?= $esc($status) ?>
      <?php if (isset($report['timestamp'])): ?> Данные от <?= $esc($clock($report['timestamp'])) ?> МСК. Выпуск <?= $esc($report['release']) ?>.<?php endif; ?>
      <?php if ($filter): ?> Операция «<?= $esc($operations[$filter][0]) ?>».<?php endif; ?>
    </p>
    <?php if ($report): ?>
    <section class="panel-section" aria-labelledby="operations-heading">
      <h2 id="operations-heading">Операции</h2>
      <div class="table-scroll" tabindex="0" role="region" aria-label="Показатели операций">
      <table class="table">
        <thead><tr><th scope="col">Операция</th><th scope="col">Источник</th><th scope="col">Замеры</th>
          <th scope="col">p50, мс</th><th scope="col">p95, мс</th><th scope="col">Медленные</th>
          <th scope="col">Ошибки</th><th scope="col">Сверх порога, мс</th></tr></thead>
        <tbody>
        <?php foreach ($summary as $row): ?>
          <tr><th scope="row"><a class="vitrine-tariff-back text-prewrap" href="<?= $link($period,$row['op']) ?>"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a></th>
            <td><?= $esc($sources[$row['source']] ?? $row['source']) ?></td><td><?= $esc($row['count']) ?></td>
            <td><?= $esc($row['p50']) ?></td><td><?= $row['count'] < 20 ? '—' : $esc($row['p95']) ?></td>
            <td><?php if ($row['slow']): ?><strong><?= $esc($row['slow']) ?></strong><?php else: ?>0<?php endif; ?></td>
            <td><?php if ($row['errors']): ?><strong><?= $esc($row['errors']) ?></strong><?php else: ?>0<?php endif; ?></td>
            <td><?= $esc($row['excess']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$summary): ?><tr><td colspan="8">За этот период замеров пока нет.</td></tr><?php endif; ?>
        </tbody>
      </table>
      </div>
      <p class="cell-muted">p50 и p95 округлены до границ интервалов. p95 показан от 20 наблюдений. Строки разных источников могут описывать одно действие.</p>
      <?php if ($day && $comparison): ?>
      <details>
        <summary>Предыдущий выпуск <?= $esc($comparison['release']) ?> · сутки до <?= $esc($clock($comparison['end'])) ?> МСК</summary>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Показатели предыдущего выпуска">
        <table class="table">
          <thead><tr><th scope="col">Операция</th><th scope="col">Источник</th><th scope="col">Замеры</th><th scope="col">p50, мс</th><th scope="col">p95, мс</th></tr></thead>
          <tbody>
          <?php foreach ($comparison['day'] as $row): if ($filter && $filter !== $row['op']) continue; ?>
            <tr><th scope="row"><span class="text-prewrap"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></span></th>
              <td><?= $esc($sources[$row['source']] ?? $row['source']) ?></td><td><?= $esc($row['count']) ?></td>
              <td><?= $esc($row['p50']) ?></td><td><?= $row['count'] < 20 ? '—' : $esc($row['p95']) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </details>
      <?php endif; ?>
    </section>
    <section class="panel-section" aria-labelledby="details-heading">
      <h2 id="details-heading">Детали замеров</h2>
      <?php foreach (array_slice($details,0,20) as $trace):
          $sample = $trace['server'] ?? $trace['browser'] ?? $trace['ws'] ?? $trace['resource'] ?? $trace['edge'] ?? null;
          if (!$sample) continue;
          $time = $trace['visible']['ms'] ?? $trace['resource']['ms'] ?? max($sample['ms'], $trace['ws']['ms'] ?? 0);
          $nearby = null;
          foreach (isset($trace['recorded_source']) ? ($report['history'] ?? []) : [] as $point) {
              if (abs($point[0] - $trace['recorded']) <= 15
                  && ($nearby === null || abs($point[0] - $trace['recorded']) < abs($nearby[0] - $trace['recorded']))) $nearby = $point;
          }
          ?>
        <details>
          <summary><?= $esc($clock($trace['recorded'])) ?> · <?= $esc($operations[$sample['op']][0] ?? $sample['op']) ?>
            · <?= $number($time) ?> мс · <strong><?= $esc($classify($trace)) ?></strong></summary>
          <?php foreach ($sources as $source=>$label): $entry=$trace[$source] ?? null; if (!$entry) continue; ?>
            <p><strong><?= $esc($label) ?> · <?= $number($entry['ms']) ?> мс</strong>
            <?php if (isset($entry['status'])): ?> · HTTP <?= $esc($entry['status']) ?><?php endif; ?>
            <?php if (isset($entry['sql_count'])): ?> · <?= $esc($entry['sql_count']) ?> вызовов SQL<?php endif; ?>
            <?php if ($source === 'server' && isset($operations[$entry['op']][2])): ?> · <code><?= $esc($operations[$entry['op']][2]) ?></code><?php endif; ?></p>
            <dl>
              <?php foreach ($entry['stages'] as $name=>$duration): ?>
                <dt><?= $esc($stageNames[$name] ?? $name) ?></dt><dd><?= $number($duration) ?> <?= $name === 'edge_response_kib' ? 'КиБ' : 'мс' ?></dd>
              <?php endforeach; ?>
            </dl>
          <?php endforeach; ?>
          <?php if ($nearby): $signals = $nearby[1]; ?>
            <p>Замер нагрузки <?= $esc($clock($nearby[0])) ?> МСК.
              CPU <?= $number($signals['host']['cpu_pct'] ?? null) ?> % ·
              очередь PHP-FPM <?= $number($signals['host']['fpm']['listen queue'] ?? null) ?> ·
              потоков MySQL <?= $number($signals['database']['status']['threads_running'] ?? null) ?>.
            </p>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
      <?php if (!$details): ?><p>Подробных замеров пока нет.</p><?php endif; ?>
    </section>
    <section class="panel-section" aria-labelledby="system-heading">
      <h2 id="system-heading">Сервер и база данных</h2>
      <div class="table-scroll" tabindex="0" role="region" aria-label="Метрики сервера и базы">
      <table class="table">
        <thead><tr><th scope="col">Показатель</th><th scope="col">Значение</th></tr></thead>
        <tbody><?php foreach ($systemMetrics as $label=>$value): ?>
          <tr><th scope="row"><span class="text-prewrap"><?= $esc($label) ?></span></th><td><?= $value === null ? 'Нет данных' : $number($value) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table>
      </div>
      <p>Apache <?= empty($report['system']['apache']['available']) ? 'не подключён к сбору' : 'подключён к сбору' ?>.</p>
      <h3>Запросы MySQL по схеме ДЛТК</h3>
      <?php if (!empty($database['queries'])): ?>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Запросы MySQL">
        <table class="table">
          <thead><tr><th scope="col">Шаблон</th><th scope="col">Вызовы</th><th scope="col">Всего, мс</th><th scope="col">Среднее, мс</th><th scope="col">Просмотр строк</th><th scope="col"><span class="text-prewrap">Временные таблицы на диске</span></th></tr></thead>
          <tbody><?php foreach ($database['queries'] as $row): ?>
            <tr><th scope="row"><?= $esc($row['id']) ?></th><td><?= $esc($row['count']) ?></td>
              <td><?= $number($row['total_ms']) ?></td><td><?= $number($row['mean_ms']) ?></td><td><?= $esc($row['examined']) ?></td><td><?= $esc($row['tmp_disk']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table>
        </div>
      <?php elseif (!empty($database['queries_warming_up'])): ?><p>Собирается первый интервал.</p>
      <?php elseif (isset($database['queries'])): ?><p>За последний интервал недостаточно повторных замеров.</p>
      <?php else: ?><p>Сводка по схеме недоступна на этом экземпляре.</p><?php endif; ?>
      <p>Получено <?= $esc($counters['received'] ?? 0) ?> · не связано с сервером <?= $esc($counters['unlinked'] ?? 0) ?>
        · ограничено <?= $esc(($counters['limited'] ?? 0)+($counters['details_limited'] ?? 0)) ?>
        · потеряно при записи <?= $esc($counters['storage_dropped'] ?? 0) ?>
        · удалено ради лимита <?= $esc(($counters['details_purged'] ?? 0)+($counters['histogram_buckets_purged'] ?? 0)) ?></p>
    </section>
    <?php endif; ?>
    </div>
  </main>
</div>
</body>
</html>
