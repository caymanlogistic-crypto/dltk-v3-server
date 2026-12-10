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
$link = static fn(string $period, ?string $operation=null, bool $technical=false): string => $url('/system/diagnostics?'.http_build_query(
    ['period'=>$period] + ($operation ? ['operation'=>$operation] : []) + ($technical ? ['details'=>1] : [])));
$showTechnical = $filter !== null || ($_GET['details'] ?? null) === '1';
$theme = workspace_read_default_color_preset()['value'] ?? null;
$reportAge = time() - (int)($report['timestamp'] ?? 0);
$reportFresh = $reportAge >= -1 && $reportAge <= 25 && !empty($report['healthy']);

require_once __DIR__.'/../src/DiagnosticsOverview.php';
$overview = $reportFresh ? ($report['overview'][$period] ?? []) : [];
$sectionNames = ['trips'=>'Автовывоз · Основное', 'trips_common'=>'Автовывоз · общий вид', 'terminal_expenses'=>'Терминальные расходы',
    'settlements'=>'Взаиморасчёты с контрагентами', 'directory'=>'Справочники', 'tariffs'=>'Тарифы'];
$sampleNames = ['visible'=>'До появления на экране', 'resource'=>'До получения ответа', 'server'=>'На сервере'];
$hostOverview = diagnostics_host_overview($report['history'] ?? [], $reportFresh, time());
$names = diagnostics_overview_names($overview['people'] ?? []);
$people = array_filter($overview['people'] ?? [], static fn(array $row): bool => isset($names[$row['actor']])
    && is_array($row['typical'] ?? null) && is_array($row['peers'] ?? null));

$sources = ['server'=>'PHP', 'resource'=>'HTTP в браузере', 'visible'=>'Первый кадр', 'browser'=>'Браузер',
    'ws'=>'WebSocket', 'edge'=>'Apache'];
$stageNames = ['session'=>'Начало PHP и сессия', 'auth'=>'Авторизация', 'handler'=>'Обработчик (включая SQL)',
    'encode'=>'Формирование JSON', 'cpu_php'=>'CPU процесса PHP за запрос', 'db_connect'=>'Подключение MySQL',
    'db_prepare'=>'Подготовка SQL',
    'db_statement'=>'Выполнение SQL', 'db_fetch'=>'Получение результатов PDO', 'db_begin'=>'Начало транзакции',
    'db_commit'=>'Коммит', 'db_rollback'=>'Откат', 'ttfb'=>'Время до заголовков',
    'download'=>'Загрузка тела', 'wait'=>'До отправки запроса', 'paint'=>'До кадра после загрузки',
    'paint_after'=>'От получения ответа до кадра', 'browser_script'=>'Самый долгий вызов JS в кадре',
    'browser_layout'=>'Стили и отрисовка', 'edge_response_kib'=>'Размер тела ответа', 'asset_kib'=>'Переданные ресурсы',
    'writer_wait'=>'Ожидание общей блокировки записи', 'writer_hold'=>'Удержание блокировки записи',
    'input'=>'Ожидание обработки ввода', 'render'=>'Обработка и отрисовка',
    'delivery'=>'Возраст события на сервере', 'dispatch'=>'Отправка пакета',
    'wire_kib'=>'Ответ по сети', 'decoded_kib'=>'Ответ после распаковки',
    'open_response'=>'Получение ответа', 'open_tab'=>'Ожидание рабочей вкладки',
    'open_session'=>'Проверка сеанса', 'open_assets'=>'Загрузка и запуск скриптов',
    'open_prepare'=>'Подготовка смены вида', 'open_rows'=>'Подготовка строк после запуска',
    'open_paint'=>'Ожидание видимого кадра', 'open_after_response'=>'От ответа до готовности ввода',
    'open_row_count'=>'Строк в сетке при открытии', 'open_cell_count'=>'Ячеек в сетке при открытии'];
$contextNames = diagnostics_context();
$openingStages = $report['openingStages'][$period] ?? [];
$stageUnits = array_fill_keys(['wire_kib','decoded_kib','edge_response_kib','asset_kib'], 'КиБ')
    + array_fill_keys(['open_row_count','open_cell_count'], 'шт.');
$failureNames = ['revision_conflict'=>'Конфликт версий', 'conflict'=>'Конфликт операции', 'access'=>'Отказ в доступе',
    'validation'=>'Ошибка валидации', 'timeout'=>'Истёк срок ожидания', 'server'=>'Сбой сервера',
    'client'=>'Запрос отклонён'];
$comparison = $report['comparison'] ?? null;
$summary = $report[$day ? 'day' : 'summary'] ?? [];
$cutoff = ($report['timestamp'] ?? time()) - ($day ? 86400 : 3600);
$periodDetails = $day ? ($report['dayDetails'] ?? $report['details'] ?? []) : ($report['details'] ?? []);
$details = array_filter($periodDetails, static fn(array $trace): bool => $trace['recorded'] >= $cutoff);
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
$classify = static function(array $trace) use ($contextNames): string {
    $server = $trace['server'] ?? null;
    $browser = $trace['browser'] ?? null;
    $http = $trace['resource'] ?? null;
    $ws = $trace['ws'] ?? null;
    if ($ws !== null && $ws['ms'] >= ($browser['ms'] ?? 0)) return 'Задержка до доставки WebSocket';
    if ($browser !== null) {
        if ($browser['op'] === 'grid_open_incomplete') {
            return $contextNames['openingResults'][$browser['opening_result']??''] ?? 'Открытие не завершилось';
        }
        if (isset($contextNames['openingKinds'][$browser['opening_kind']??''])) return 'Готовность к вводу';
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
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <title>Производительность — ЛК ДЛТК</title>
  <script src="<?= $url('/assets/vitrine-theme.js') ?>"></script>
  <?php $vitrineStylesheet(); ?>
  <meta name="vitrine-navigation-account" content="<?= (int)workspace_current_user()['id'] ?>"
        data-viewport-cookie="<?= $esc(workspace_trip_viewport_cookie()) ?>">
  <script src="<?= $url('/assets/vitrine-page-navigation.js?v=2') ?>"></script>
  <script defer src="<?= $url('/assets/vitrine-diagnostics-live.js') ?>"></script>
  <script defer src="<?= $url('/assets/workspace-activity.js?v=legacy-tables') ?>"></script>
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
        <a class="vitrine-tariff-back" href="<?= $link('hour',$filter,$showTechnical) ?>"<?= !$day ? ' aria-current="page"' : '' ?>>Последний час</a>
        <span class="cell-muted" aria-hidden="true">│</span>
        <a class="vitrine-tariff-back" href="<?= $link('day',$filter,$showTechnical) ?>"<?= $day ? ' aria-current="page"' : '' ?>>Последние сутки</a>
        <?php if ($filter): ?><a class="vitrine-tariff-back" href="<?= $link($period) ?>">Все операции</a><?php endif; ?>
      </nav>
      <a class="btn btn-secondary" href="<?= $link($period,$filter,$showTechnical) ?>">Обновить</a>
    </section>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Отчёт о производительности">

    <section class="panel-section" aria-labelledby="server-heading">
      <h2 class="section-title" id="server-heading">Сервер</h2>
      <div class="form-alert alert-<?= $esc($hostOverview['tone']) ?>">
        <span class="alert-mark" aria-hidden="true"><?= $esc($hostOverview['mark']) ?></span>
        <div class="alert-body">
          <div class="alert-body-title"><?= $esc($hostOverview['title']) ?></div>
          <div class="alert-body-sub"><?= $esc($hostOverview['fact']) ?></div>
        </div>
        <button type="button" class="btn btn-secondary btn-toolbar" data-live-open aria-haspopup="dialog">Следить онлайн</button>
      </div>
    </section>
    <?php if (!$reportFresh): ?>
      <p class="panel-section" role="status"><?= $esc($status) ?> Данные о пользователях, разделах и действиях появятся, когда будут свежие замеры.</p>
    <?php else: ?>
      <section class="panel-section" aria-labelledby="people-heading">
        <h2 class="section-title" id="people-heading">У кого заметны задержки</h2>
        <?php if ($people): ?>
          <ul>
          <?php foreach ($people as $row): ?>
            <li><strong><?= $esc($names[$row['actor']]) ?></strong> · <?= $esc($sectionNames[$row['section']]) ?>, <?= $esc(mb_strtolower($operations[$row['op']][0])) ?>.
              <?= $esc($sampleNames[$row['source']]) ?> обычно <?= $esc(diagnostics_human_range($row['typical'])) ?>,
              у других в том же действии — <?= $esc(diagnostics_human_range($row['peers'])) ?>.</li>
          <?php endforeach; ?>
          </ul>
        <?php elseif (!empty($overview['personal_comparable'])): ?>
          <p>В сопоставимых действиях устойчивой разницы между пользователями не видно.</p>
        <?php else: ?>
          <p>Пока мало повторов одних и тех же действий у разных пользователей.</p>
        <?php endif; ?>
      </section>
      <section class="panel-section" aria-labelledby="areas-heading">
        <h2 class="section-title" id="areas-heading">Где ждут чаще</h2>
        <?php if (!empty($overview['sections'])): ?>
          <ul>
          <?php foreach ($overview['sections'] as $row): ?>
            <li><strong><?= $esc($sectionNames[$row['section']]) ?></strong> · <?= $esc($row['slow']) ?> долгих из <?= $esc($row['count']) ?> замеров.</li>
          <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p><?= empty($overview['comparable']) ? 'Пока мало замеров по разделам.' : 'В достаточно измеренных действиях долгого ожидания не видно.' ?></p>
        <?php endif; ?>
      </section>
      <section class="panel-section" aria-labelledby="action-heading">
        <h2 class="section-title" id="action-heading">Какие действия дольше</h2>
        <?php if (!empty($overview['actions'])): ?>
          <ul>
          <?php foreach ($overview['actions'] as $row): ?>
            <li><a class="vitrine-tariff-back" href="<?= $link($period,$row['op']) ?>#technical-details"><?= $esc($operations[$row['op']][0]) ?></a>
              · <?= $esc($sectionNames[$row['section']]) ?>. <?= $esc($sampleNames[$row['source']]) ?> до
              <?= $esc(diagnostics_human_time($row['tail'])) ?> в 9 из 10 замеров. Долгих <?= $esc($row['slow']) ?> из <?= $esc($row['count']) ?>.</li>
          <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p><?= empty($overview['comparable']) ? 'Пока мало повторов для сравнения действий.' : 'Долгого ожидания в повторяющихся действиях не видно.' ?></p>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($report && !$showTechnical): ?>
      <p class="panel-section"><a class="btn btn-secondary" href="<?= $link($period,null,true) ?>#technical-details">Технические детали</a></p>
    <?php elseif ($report && $showTechnical): ?>
    <details class="panel-section" id="technical-details" open>
      <summary>Технические детали</summary>
    <p role="status"><?= $esc($status) ?>
      <?php if (isset($report['timestamp'])): ?> Данные от <?= $esc($clock($report['timestamp'])) ?> МСК. Выпуск <?= $esc($report['release']) ?>.<?php endif; ?>
      <?php if ($filter): ?> Операция «<?= $esc($operations[$filter][0]) ?>».<?php endif; ?>
    </p>
    <section class="panel-section" aria-labelledby="operations-heading">
      <h2 id="operations-heading">Операции</h2>
      <div class="table-scroll" tabindex="0" role="region" aria-label="Показатели операций">
      <table class="table">
        <thead><tr><th scope="col">Операция</th><th scope="col">Источник</th><th scope="col">Замеры</th>
          <th scope="col">p50, мс</th><th scope="col">p95, мс</th><th scope="col">Медленные</th>
          <th scope="col">Ошибки</th><th scope="col">Сверх порога, мс</th></tr></thead>
        <tbody>
        <?php foreach ($summary as $row): ?>
          <tr><th scope="row"><a class="vitrine-tariff-back text-prewrap" href="<?= $link($period,$row['op']) ?>#technical-details"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a>
            <?php if ($row['source'] === 'browser' && ($dominant = $openingStages[$row['op']] ?? null)): ?>
              <div class="cell-muted"><?= $esc($stageNames[$dominant['stage']] ?? $dominant['stage']) ?>
                · <?= $esc($dominant['count']) ?> из <?= $esc($dominant['compared']) ?> медленных открытий с полным замером</div>
            <?php endif; ?></th>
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
          $gridOpening = isset($trace['browser']['opening_kind']) ? $trace['browser'] : null;
          $sample = $gridOpening ?? $trace['server'] ?? $trace['browser'] ?? $trace['ws'] ?? $trace['resource'] ?? $trace['edge'] ?? null;
          if (!$sample) continue;
          $time = $gridOpening['ms'] ?? $trace['visible']['ms'] ?? $trace['resource']['ms'] ?? max($sample['ms'], $trace['ws']['ms'] ?? 0);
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
            <?php if (isset($failureNames[$entry['failure']??''])): ?> · <?= $esc($failureNames[$entry['failure']]) ?><?php endif; ?>
            <?php if (isset($contextNames['reasons'][$entry['reason']??''])): ?> · <?= $esc($contextNames['reasons'][$entry['reason']]) ?><?php endif; ?>
            <?php if (isset($entry['field'])): ?> · столбец <?= $esc($entry['field']) ?><?php endif; ?>
            <?php if (isset($contextNames['inputKinds'][$entry['input_kind']??''])): ?> · <?= $esc($contextNames['inputKinds'][$entry['input_kind']]) ?><?php endif; ?>
            <?php if (isset($contextNames['openingKinds'][$entry['opening_kind']??''])): ?> · <?= $esc($contextNames['openingKinds'][$entry['opening_kind']]) ?><?php endif; ?>
            <?php if (isset($sectionNames[$entry['grid_section']??''])): ?> · <?= $esc($sectionNames[$entry['grid_section']]) ?><?php endif; ?>
            <?php if (isset($contextNames['scriptGroups'][$entry['script_group']??''])): ?> · <?= $esc($contextNames['scriptGroups'][$entry['script_group']]) ?><?php endif; ?>
            <?php if (isset($entry['sql_count'])): ?> · <?= $esc($entry['sql_count']) ?> вызовов SQL<?php endif; ?>
            <?php if ($source === 'server' && isset($operations[$entry['op']][2])): ?> · <code><?= $esc($operations[$entry['op']][2]) ?></code><?php endif; ?></p>
            <dl>
              <?php foreach ($entry['stages'] as $name=>$duration): ?>
                <dt><?= $esc($stageNames[$name] ?? $name) ?></dt><dd><?= $number($duration) ?> <?= $esc($stageUnits[$name] ?? 'мс') ?></dd>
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
    </details>
    <?php endif; ?>
    </div>

    <dialog class="vitrine-catalog-dialog" id="diagnostics-live" aria-labelledby="diagnostics-live-heading">
      <header class="modal-head"><h2 class="modal-title" id="diagnostics-live-heading">Нагрузка сервера онлайн</h2></header>
      <div class="modal-body">
        <div class="form-alert alert-info">
          <div class="alert-body">
            <div class="alert-body-title">Процессор всего сервера</div>
            <div class="alert-body-sub" data-live-cpu>Нет замера</div>
          </div>
        </div>
        <div class="form-alert alert-info">
          <div class="alert-body">
            <div class="alert-body-title">Оперативная память всего сервера</div>
            <div class="alert-body-sub" data-live-memory>Нет замера</div>
          </div>
        </div>
        <p data-live-status role="status">Ждём первый замер.</p>
        <p data-live-time>Время замера неизвестно</p>
      </div>
      <form class="modal-foot" method="dialog"><button class="btn btn-secondary" autofocus>Закрыть</button></form>
    </dialog>

  </main>
</div>
</body>
</html>
