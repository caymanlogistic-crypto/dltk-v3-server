<?php
declare(strict_types=1);

$esc = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = static fn(string $path): string => $esc(app_url_path($path));
$number = static fn(mixed $value): string => is_numeric($value) ? number_format((float)$value, 1, ',', ' ') : '—';
$reportColumns = static function(array $widths): void {
    echo '<colgroup>';
    foreach ($widths as $width) echo '<col data-report-column-width="'.(int)$width.'">';
    echo '</colgroup>';
};
$clock = static fn(int $stamp): string => (new DateTimeImmutable('@'.$stamp))
    ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m H:i:s');
$day = ($_GET['period'] ?? null) === 'day';
$filter = $_GET['operation'] ?? null;
$filter = is_string($filter) && isset($operations[$filter]) ? $filter : null;
$period = $day ? 'day' : 'hour';
$slowSql = $report['slowSql'][$period] ?? null;
$sections = ['summary'=>'Сводка', 'operations'=>'Отчёты и операции', 'incidents'=>'Сбои', 'server'=>'Сервер и база'];
$section = $_GET['section'] ?? ($filter !== null || ($_GET['details'] ?? null) === '1' ? 'operations' : 'summary');
$section = is_string($section) && isset($sections[$section]) ? $section : 'summary';
$link = static fn(string $period, ?string $operation=null, string $section='summary'): string => $url('/system/diagnostics?'.http_build_query(
    ['period'=>$period, 'section'=>$section] + ($operation ? ['operation'=>$operation] : [])));
$theme = workspace_read_default_color_preset()['value'] ?? null;
$reportAge = time() - (int)($report['timestamp'] ?? 0);
$reportFresh = $reportAge >= -1 && $reportAge <= 25 && !empty($report['healthy']);

require_once __DIR__.'/../src/DiagnosticsOverview.php';
$overview = $reportFresh ? ($report['overview'][$period] ?? []) : [];
$sectionNames = ['trips'=>'Автовывоз · Основное', 'trips_common'=>'Автовывоз · общий вид', 'terminal_expenses'=>'Терминальные расходы',
    'settlements'=>'Взаиморасчёты с контрагентами', 'directory'=>'Справочники', 'tariffs'=>'Тарифы', 'reports'=>'Отчёты'];
$sampleNames = ['visible'=>'До появления на экране', 'resource'=>'До получения ответа', 'server'=>'На сервере',
    'client_render'=>'После получения ответа в браузере', 'client_download'=>'Получение тела ответа'];
$hostOverview = diagnostics_host_overview($report['history'] ?? [], $reportFresh, time());
$names = diagnostics_overview_names($overview['people'] ?? []);
$people = array_filter($overview['people'] ?? [], static fn(array $row): bool => isset($names[$row['actor']])
    && is_array($row['typical'] ?? null) && is_array($row['peers'] ?? null));

$sources = ['server'=>'PHP', 'resource'=>'HTTP в браузере', 'visible'=>'Первый кадр', 'browser'=>'Браузер',
    'client_http'=>'Запрос из окна ЛК', 'ws'=>'WebSocket', 'edge'=>'Apache'];
$stageNames = ['session'=>'Начало PHP и сессия', 'auth'=>'Авторизация', 'handler'=>'Обработчик (включая SQL)',
    'encode'=>'Формирование JSON', 'cpu_php'=>'CPU процесса PHP за запрос', 'db_connect'=>'Подключение MySQL',
    'db_prepare'=>'Подготовка SQL',
    'db_statement'=>'Выполнение SQL', 'db_fetch'=>'Получение результатов PDO', 'db_begin'=>'Начало транзакции',
    'db_commit'=>'Коммит', 'db_rollback'=>'Откат', 'ttfb'=>'Время до заголовков',
    'download'=>'Загрузка тела', 'wait'=>'До отправки запроса', 'paint'=>'До кадра после загрузки',
    'paint_after'=>'От получения ответа до кадра', 'browser_script'=>'Самый долгий вызов JS в кадре',
    'browser_layout'=>'Стили и отрисовка', 'edge_response_kib'=>'Размер тела ответа', 'asset_kib'=>'Переданные ресурсы',
    'writer_wait'=>'Ожидание общей блокировки записи', 'writer_hold'=>'Удержание блокировки записи',
    'apache_to_php'=>'От входа Apache до начала PHP', 'edge_ttfb'=>'До первого байта Apache',
    'edge_send'=>'От первого байта до конца отправки', 'edge_wire_kib'=>'Передано Apache с заголовками',
    'edge_original_kib'=>'До gzip', 'edge_compressed_kib'=>'После gzip', 'wire_kib'=>'Принято с заголовками',
    'encoded_kib'=>'Размер тела по сети', 'decoded_kib'=>'Размер тела после распаковки',
    'body_read'=>'Чтение и разбор ответа в браузере',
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
    'client'=>'Запрос отклонён', 'network'=>'Браузер не получил ответ', 'body'=>'Не удалось прочитать тело ответа',
    'invalid_response'=>'Неожиданный формат ответа', 'cancelled'=>'Запрос отменён',
    'http'=>'Ошибка HTTP', 'connection_aborted'=>'Соединение прервалось при отправке'];
$triggerNames = ['grid'=>'Загрузка окна таблицы', 'calendar'=>'Переход по календарю',
    'prefetch'=>'Подгрузка следующей порции', 'keyboard'=>'Переход с клавиатуры',
    'export'=>'Выгрузка Excel', 'dialog'=>'Загрузка окна услуг терминала'];
$deviceCoreLabels = [2=>'1–2', 4=>'3–4', 8=>'5–8', 16=>'9–16', 32=>'17 и более'];
$deviceMemoryLabels = [2=>'до 2 ГиБ', 4=>'2–4 ГиБ', 8=>'4–8 ГиБ', 16=>'свыше 8 ГиБ'];
$databaseUnavailable = ['disabled'=>'Источник MySQL не подключён к сборщику.',
    'driver'=>'Для сборщика недоступен драйвер MySQL.', 'unavailable'=>'Сборщик не смог прочитать показатели MySQL.'];
$comparison = $report['comparison'] ?? null;
$summary = $report[$day ? 'day' : 'summary'] ?? [];
$allOperations = $summary;
$cutoff = ($report['timestamp'] ?? time()) - ($day ? 86400 : 3600);
$periodDetails = $day ? ($report['dayDetails'] ?? $report['details'] ?? []) : ($report['details'] ?? []);
$details = array_filter($periodDetails, static fn(array $trace): bool => $trace['recorded'] >= $cutoff);
if ($filter !== null) {
    $summary = array_filter($summary, static fn(array $row): bool => $row['op'] === $filter);
    $details = array_filter($details, static fn(array $trace): bool => in_array($filter,
        array_column(array_filter($trace, 'is_array'), 'op'), true));
}
if ($section === 'incidents') {
    $details = array_filter($details, static function(array $trace): bool {
        foreach (array_filter($trace, 'is_array') as $entry) {
            if (($entry['ms'] ?? 0) >= 3000 || in_array($entry['outcome'] ?? '', ['error','timeout'], true)) return true;
        }
        return false;
    });
}
$host = $report['system']['host'] ?? [];
$database = $report['system']['database'] ?? [];
$pool = $host['fpm'] ?? [];
$peaks = $report['systemPeaks'][$period] ?? [];
$seriesByOperation = [];
foreach ($allOperations as $row) $seriesByOperation[$row['op']][$row['source']] = $row;
$qualifiedP95 = static fn(?array $row): ?int => ($row['count'] ?? 0) >= 20 ? $row['p95'] : null;
$reportSeries = [];
foreach ($allOperations as $row) {
    if ($row['op'] !== 'analytics_other' && (str_starts_with($row['op'],'analytics_')
        || in_array($row['op'],['activity_report','journal_report'],true))
        && in_array($row['source'],['visible','resource','server'],true)) $reportSeries[$row['op']][$row['source']] = $row;
}
$reportRows = [];
foreach ($reportSeries as $series) {
    $preferred = null;
    foreach (['visible','resource','server'] as $source) {
        if (!isset($series[$source])) continue;
        $sample = $series[$source];
        $preferred ??= $sample;
        if ($sample['count'] >= 20) {
            $preferred = $sample;
            break;
        }
    }
    if ($preferred !== null) $reportRows[] = $preferred;
}
usort($reportRows, static fn(array $a,array $b): int => [array_search($a['source'],['visible','resource','server'],true),
    -($a['count'] >= 20 ? $a['p95'] : 0), $a['op']] <=> [array_search($b['source'],['visible','resource','server'],true),
    -($b['count'] >= 20 ? $b['p95'] : 0), $b['op']]);
$serviceRows = [
    ['Вход в ЛК', 'Ошибки страницы входа, PHP', null, $seriesByOperation['login_page']['server']['errors'] ?? null, 'login_page'],
    ['Доступность', 'Ошибки проверок, дошедших до ЛК', null, $seriesByOperation['health_probe']['server']['errors'] ?? null, 'health_probe'],
    ['Apache', 'Загрузка строк, p95 в мс', null, $qualifiedP95($seriesByOperation['load_rows']['edge'] ?? null), 'load_rows'],
    ['PHP-FPM ДЛТК', 'Очередь запросов, максимум', $pool['listen queue'] ?? null, $peaks['php_queue'] ?? null, null],
    ['MySQL ДЛТК', 'Ожидания блокировок, максимум', $database['lock_waits'] ?? null, $peaks['mysql_locks'] ?? null, null],
    ['WebSocket', 'Доставка обновлений, p95 в мс', null, $qualifiedP95($seriesByOperation['live_push']['ws'] ?? null), 'live_push'],
    ['Обновления', 'Начало разрывов в браузерах, замеры', null, $seriesByOperation['live_disconnect_start']['browser']['count'] ?? null, 'live_disconnect_start'],
    ['Процессор', 'Загрузка CPU, максимум в %', $host['cpu_pct'] ?? null, $peaks['cpu_pct'] ?? null, null],
    ['Память', 'Доступно, минимум в МиБ', $host['memory_available_mib'] ?? null, $peaks['memory_mib'] ?? null, null],
    ['Диск', 'Задержка ввода-вывода, максимум в мс', $host['disk_delay_ms'] ?? null, $peaks['disk_ms'] ?? null, null],
    ['Диск', 'Свободно, минимум в МиБ', $host['disk_free_mib'] ?? null, $peaks['disk_free_mib'] ?? null, null],
    ['Сеть сервера', 'Повторные отправки TCP, максимум за один интервал', $host['tcp_delta']['retransmitted'] ?? null, $peaks['tcp_retransmits'] ?? null, null],
];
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
    'Максимальная очередь PHP-FPM за интервал'=>$pool['peak_queue'] ?? null,
    'Замеры с очередью PHP-FPM за интервал'=>$pool['queued_samples'] ?? null,
    'Все замеры PHP-FPM за интервал'=>$pool['samples'] ?? null,
    'Тайм-ауты TCP, весь сервер за интервал'=>$host['tcp_delta']['timeouts'] ?? null,
    'Повторные отправки TCP, весь сервер за интервал'=>$host['tcp_delta']['retransmitted'] ?? null,
    'Отброшенные TCP-подключения, весь сервер за интервал'=>$host['tcp_delta']['listen_drops'] ?? null,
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
    'Новые ожидания InnoDB за интервал, весь экземпляр'=>$database['delta']['innodb_row_lock_waits'] ?? null,
    'Запросы вне таблицы дайджестов за интервал, весь экземпляр'=>$database['delta']['performance_schema_digest_lost'] ?? null,
];
$classify = static function(array $trace) use ($contextNames): string {
    $server = $trace['server'] ?? null;
    $browser = $trace['browser'] ?? null;
    $http = $trace['resource'] ?? null;
    $ws = $trace['ws'] ?? null;
    $edge = $trace['edge'] ?? null;
    $client = $trace['client_http'] ?? null;
    if (($edge['failure'] ?? null) === 'connection_aborted') return 'Соединение прервалось при отправке';
    if (($client['failure'] ?? null) === 'network') return 'Браузер не получил ответ';
    if (in_array($client['failure'] ?? null, ['body','invalid_response'], true)) return 'Ошибка чтения ответа в браузере';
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
    if (($http['stages']['paint_after'] ?? 0) > max(200, 0.6*($http['stages']['paint'] ?? 0))) return 'Вероятно, обработка после ответа в браузере';
    $total = max(1, $server['ms'] ?? 0, $edge['ms'] ?? 0, $http['ms'] ?? 0, $client['ms'] ?? 0);
    if (($edge['stages']['apache_to_php'] ?? 0) >= 0.6*$total) return 'Ожидание между Apache и PHP';
    if (($edge['stages']['edge_send'] ?? 0) >= 0.6*$total) return 'Долгая отправка ответа Apache';
    if (($http['stages']['download'] ?? 0) >= 0.6*$total) return 'Долгая загрузка тела';
    if ($server === null && $edge !== null) return 'Есть замер Apache без связанного замера PHP';
    if ($server === null || ($server['outcome'] ?? '') === 'error') return 'Нужно проверить ошибку ответа';
    if (($server['stages']['writer_wait'] ?? 0) >= 0.6*$total) return 'Ожидание общей блокировки записи';
    $db = array_sum(array_filter($server['stages'], static fn(string $name): bool => str_starts_with($name,'db_'),
        ARRAY_FILTER_USE_KEY));
    if ($db >= 0.6*$total) return 'Вероятно, ожидание MySQL или получение данных';
    if (($server['stages']['cpu_php'] ?? 0) >= 0.55*$total) return 'Вероятно, вычисления PHP';
    if ($server['ms'] - $db >= 0.6*$total) return 'Задержка внутри PHP, причина требует сверки';
    if ($http && $http['ms'] - $server['ms'] >= 0.6*$total) return 'Передача или ожидание до PHP';
    return 'Причина по этим замерам не выделяется';
};
?>
<!doctype html>
<html lang="ru" data-color-preset="<?= $theme === 'night' ? 'night' : 'light' ?>">
<head>
  <meta charset="utf-8">
  <?php require __DIR__.'/favicon.php'; ?>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="app-base-path" content="<?= $esc(runtime_config()['APP_BASE_PATH']) ?>">
  <meta name="csrf-token" content="<?= $esc(csrf_token()) ?>">
  <meta name="workspace-activity-clock" content="<?= (int)(microtime(true)*1000) ?>" data-session="<?= workspace_activity_session_key() ?>">
  <title>Производительность — ЛК ДЛТК</title>
  <script src="<?= $url('/assets/vitrine-theme.js?v=skip-ready') ?>"></script>
  <?php $vitrineStylesheet(); ?>
  <meta name="vitrine-navigation-account" content="<?= (int)workspace_current_user()['id'] ?>"
        data-viewport-cookie="<?= $esc(workspace_trip_viewport_cookie()) ?>">
  <script src="<?= $url('/assets/vitrine-page-navigation.js?v=2') ?>"></script>
  <script defer src="<?= $url('/assets/vitrine-diagnostics-live.js?v=report-columns') ?>"></script>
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
  <main class="content ui-detail-card analytics-page" id="workspace" tabindex="-1">
    <section class="vitrine-catalog-toolbar vitrine-avtovyvoz-toolbar analytics-header" aria-label="Управление отчётом">
      <h1><strong>Производительность</strong></h1>
      <div class="vitrine-catalog-actions diagnostics-actions" role="group" aria-label="Действия с отчётом">
        <?php if ($enabled): ?>
          <button type="button" class="analytics-text-button vitrine-tariff-back analytics-tab"
            data-live-open aria-haspopup="dialog">Следить онлайн</button>
          <span class="cell-muted" aria-hidden="true">│</span>
        <?php endif; ?>
        <a class="vitrine-tariff-back analytics-tab" href="<?= $link($period,$filter,$section) ?>">Обновить</a>
      </div>
      <nav class="vitrine-catalog-actions diagnostics-tabs" aria-label="Разделы отчёта">
        <?php foreach ($sections as $key=>$label): ?>
          <span class="vitrine-catalog-actions">
            <?php if ($key !== 'summary'): ?><span class="cell-muted" aria-hidden="true">│</span><?php endif; ?>
            <a class="vitrine-tariff-back analytics-tab" href="<?= $link($period,null,$key) ?>"<?= $key === $section ? ' aria-current="page"' : '' ?>>
              <?php if ($key === $section): ?><strong><?= $esc($label) ?></strong><?php else: ?><?= $esc($label) ?><?php endif; ?>
            </a>
          </span>
        <?php endforeach; ?>
      </nav>
    </section>
    <nav class="analytics-period" aria-label="Период отчёта">
      <?php if ($day): ?>
        <a class="btn btn-icon vitrine-tariff-back analytics-week-arrow" href="<?= $link('hour',$filter,$section) ?>"
          aria-label="Показать последний час" title="Последний час">‹</a>
      <?php else: ?>
        <button type="button" class="btn btn-icon analytics-week-arrow" disabled aria-hidden="true">‹</button>
      <?php endif; ?>
      <strong class="analytics-week"><?= $day ? 'Последние сутки' : 'Последний час' ?></strong>
      <?php if ($day): ?>
        <button type="button" class="btn btn-icon analytics-week-arrow" disabled aria-hidden="true">›</button>
      <?php else: ?>
        <a class="btn btn-icon vitrine-tariff-back analytics-week-arrow" href="<?= $link('day',$filter,$section) ?>"
          aria-label="Показать последние сутки" title="Последние сутки">›</a>
      <?php endif; ?>
    </nav>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Отчёт о производительности">
    <div class="ws-main analytics-layout">
      <p class="analytics-note ws-muted" role="status"><?= $esc($status) ?>
        <?php if (isset($report['timestamp'])): ?> Данные от <?= $esc($clock($report['timestamp'])) ?> МСК.<?php endif; ?>
        <?php if (!empty($report['truncated'])): ?> Часть подробностей сокращена по лимиту размера отчёта.<?php endif; ?>
      </p>
    <?php if ($section === 'summary' || $section === 'server'): ?>
      <section class="analytics-list" aria-labelledby="server-heading">
        <header class="analytics-report-heading"><h2 id="server-heading">Состояние сервера</h2></header>
        <div class="form-alert alert-<?= $esc($hostOverview['tone']) ?>">
          <span class="alert-mark" aria-hidden="true"><?= $esc($hostOverview['mark']) ?></span>
          <div class="alert-body">
            <div class="alert-body-title"><?= $esc($hostOverview['title']) ?></div>
            <div class="alert-body-sub"><?= $esc($hostOverview['fact']) ?></div>
          </div>
        </div>
      </section>
    <?php endif; ?>
    <?php if ($section === 'summary' && $reportFresh): ?>
      <section class="analytics-list" aria-labelledby="action-heading">
        <header class="analytics-report-heading">
          <h2 id="action-heading">Где ждут дольше</h2>
          <a class="vitrine-tariff-back" href="<?= $link($period,null,'operations') ?>">Все операции</a>
        </header>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Действия с задержками">
        <table class="ws-table">
          <thead><tr><th scope="col">Действие</th><th scope="col">Раздел</th><th scope="col">9 из 10 замеров</th><th scope="col">Долгие</th></tr></thead>
          <tbody>
          <?php foreach ($overview['actions'] ?? [] as $row): ?>
            <tr><th scope="row"><a class="vitrine-tariff-back" href="<?= $link($period,$row['op'],'operations') ?>"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a></th>
              <td><?= $esc($sectionNames[$row['section']] ?? $row['section']) ?></td>
              <td title="<?= $esc($sampleNames[$row['source']] ?? $row['source']) ?>"><?= $esc(diagnostics_human_time($row['tail'])) ?></td>
              <td class="analytics-amount"><?= $esc($row['slow']) ?> из <?= $esc($row['count']) ?></td></tr>
          <?php endforeach; ?>
          <?php if (empty($overview['actions'])): ?><tr><td class="ws-empty" colspan="4"><?= empty($overview['comparable']) ? 'Пока мало повторов для сравнения.' : 'Устойчивого долгого ожидания не видно.' ?></td></tr><?php endif; ?>
          </tbody>
        </table>
        </div>
      </section>
      <section class="analytics-list" aria-labelledby="incidents-summary-heading">
        <header class="analytics-report-heading">
          <h2 id="incidents-summary-heading">Сбои по источникам</h2>
          <a class="vitrine-tariff-back" href="<?= $link($period,null,'incidents') ?>">Открыть случаи</a>
        </header>
        <table class="ws-table">
          <thead><tr><th scope="col">Источник</th><th scope="col">Ошибки</th><th scope="col">Всего замеров</th></tr></thead>
          <tbody>
          <?php $faults = []; foreach ($summary as $row):
              $source = $row['source'];
              if (!in_array($source, ['client_http', 'server', 'edge', 'ws'], true)) continue;
              $faults[$source]['errors'] = ($faults[$source]['errors'] ?? 0) + $row['errors'];
              $faults[$source]['count'] = ($faults[$source]['count'] ?? 0) + $row['count'];
          endforeach; ?>
          <?php foreach ($faults as $source=>$counts): ?>
            <tr><th scope="row"><?= $esc($sources[$source]) ?></th><td class="analytics-amount"><?= $esc($counts['errors']) ?></td>
              <td class="analytics-amount"><?= $esc($counts['count']) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$faults): ?><tr><td class="ws-empty" colspan="3">За этот период замеров пока нет.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </section>
      <section class="analytics-list" aria-labelledby="areas-heading">
        <header class="analytics-report-heading"><h2 id="areas-heading">Задержки по разделам</h2></header>
        <table class="ws-table">
          <thead><tr><th scope="col">Раздел</th><th scope="col">Долгие</th><th scope="col">Всего замеров</th></tr></thead>
          <tbody>
          <?php foreach ($overview['sections'] ?? [] as $row): ?>
            <tr><th scope="row"><?= $esc($sectionNames[$row['section']] ?? $row['section']) ?></th>
              <td class="analytics-amount"><?= $esc($row['slow']) ?></td><td class="analytics-amount"><?= $esc($row['count']) ?></td></tr>
          <?php endforeach; ?>
          <?php if (empty($overview['sections'])): ?><tr><td class="ws-empty" colspan="3"><?= empty($overview['comparable']) ? 'Пока мало замеров по разделам.' : 'В достаточно измеренных действиях долгого ожидания не видно.' ?></td></tr><?php endif; ?>
          </tbody>
        </table>
      </section>
      <section class="analytics-list" aria-labelledby="people-heading">
        <header class="analytics-report-heading"><h2 id="people-heading">Задержки у сотрудников</h2></header>
        <div class="table-scroll" tabindex="0" role="region" aria-label="Сопоставимые замеры сотрудников">
        <table class="ws-table">
          <thead><tr><th scope="col">Сотрудник</th><th scope="col">Действие</th><th scope="col">Этап</th><th scope="col">Обычно</th><th scope="col">У коллег</th><th scope="col">Замеры</th></tr></thead>
          <tbody>
          <?php foreach ($people as $row): ?>
            <tr><th scope="row"><?= $esc($names[$row['actor']]) ?></th>
              <td title="<?= $esc($sectionNames[$row['section']] ?? $row['section']) ?>"><a class="vitrine-tariff-back" href="<?= $link($period,$row['op'],'operations') ?>"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a></td>
              <td><?= $esc($sampleNames[$row['source']] ?? $row['source']) ?></td>
              <td><?= $esc(diagnostics_human_range($row['typical'])) ?></td><td><?= $esc(diagnostics_human_range($row['peers'])) ?></td><td class="analytics-amount"><?= $esc($row['count']) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$people): ?><tr><td class="ws-empty" colspan="6"><?= empty($overview['personal_comparable']) ? 'Пока мало сопоставимых действий у разных сотрудников.' : 'Устойчивой разницы между сотрудниками не видно.' ?></td></tr><?php endif; ?>
          </tbody>
        </table>
        </div>
      </section>
    <?php endif; ?>

    <?php if ($section === 'summary' || $section === 'server'): ?>
      <section class="analytics-list" aria-labelledby="control-heading">
        <header class="analytics-report-heading"><h2 id="control-heading">Что под нагрузкой</h2></header>
        <div class="ws-scroll" tabindex="0" role="region" aria-label="Службы и ресурсы ЛК">
        <table class="ws-table"><?php $reportColumns([9,22,10,12]); ?>
          <thead><tr><th scope="col">Служба</th><th scope="col">Показатель</th><th scope="col">Последний срез</th><th scope="col">За выбранный период</th></tr></thead>
          <tbody>
          <?php foreach ($serviceRows as [$name,$metric,$current,$periodValue,$operation]): ?>
            <tr><th scope="row"><?= $esc($name) ?></th>
              <td><?php if ($operation): ?><a class="vitrine-tariff-back" href="<?= $link($period,$operation,'operations') ?>"><?= $esc($metric) ?></a><?php else: ?><?= $esc($metric) ?><?php endif; ?></td>
              <td class="analytics-amount"><?= $number($current) ?></td><td class="analytics-amount"><?= $number($periodValue) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </section>
    <?php endif; ?>
    <?php if (($section === 'summary' || $section === 'operations') && $filter === null): ?>
      <section class="analytics-list" aria-labelledby="reports-heading">
        <header class="analytics-report-heading"><h2 id="reports-heading">Самые медленные отчёты</h2></header>
        <div class="ws-scroll" tabindex="0" role="region" aria-label="Скорость отчётов">
        <table class="ws-table"><?php $reportColumns([19,12,6,6,6,6]); ?>
          <thead><tr><th scope="col">Отчёт</th><th scope="col">Что измерено</th><th scope="col">Замеры</th><th scope="col">p95, мс</th><th scope="col">Медленные</th><th scope="col">Ошибки</th></tr></thead>
          <tbody>
          <?php foreach ($section === 'summary' ? array_slice($reportRows,0,6) : $reportRows as $row): ?>
            <tr><th scope="row"><a class="vitrine-tariff-back" href="<?= $link($period,$row['op'],'operations') ?>"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a></th>
              <td><?= $esc($sampleNames[$row['source']]) ?></td><td class="analytics-amount"><?= $esc($row['count']) ?></td>
              <td class="analytics-amount"><?= $row['count'] >= 20 ? $esc($row['p95']) : 'Мало данных' ?></td>
              <td class="analytics-amount"><?= $esc($row['slow']) ?></td><td class="analytics-amount"><?= $esc($row['errors']) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$reportRows): ?><tr><td class="ws-empty" colspan="6">Пока нет замеров отчётов.</td></tr><?php endif; ?>
          </tbody>
        </table>
        </div>
      </section>
    <?php endif; ?>
    <?php if ($section === 'operations'): ?>
    <section class="analytics-list" aria-labelledby="operations-heading">
      <header class="analytics-report-heading">
        <h2 id="operations-heading"><?= $filter ? $esc($operations[$filter][0]) : 'Операции' ?></h2>
        <?php if ($filter): ?><a class="vitrine-tariff-back" href="<?= $link($period,null,'operations') ?>">Все операции</a><?php endif; ?>
      </header>
      <div class="ws-scroll" tabindex="0" role="region" aria-label="Показатели операций">
      <table class="ws-table"><?php $reportColumns([18,10,6,5,5,5,6,5,10]); ?>
        <thead><tr><th scope="col">Операция</th><th scope="col">Источник</th><th scope="col">Замеры</th>
          <th scope="col">p50, мс</th><th scope="col">p95, мс</th><th scope="col">p99, мс</th><th scope="col">Медленные</th>
          <th scope="col">Ошибки</th><th scope="col">Сверх порога, мс</th></tr></thead>
        <tbody>
        <?php foreach ($summary as $row): ?>
          <tr><th scope="row"><a class="vitrine-tariff-back text-prewrap" href="<?= $link($period,$row['op'],'operations') ?>"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a>
            <?php if ($row['source'] === 'browser' && ($dominant = $openingStages[$row['op']] ?? null)): ?>
              <div class="cell-muted"><?= $esc($stageNames[$dominant['stage']] ?? $dominant['stage']) ?>
                · <?= $esc($dominant['count']) ?> из <?= $esc($dominant['compared']) ?> медленных открытий с полным замером</div>
            <?php endif; ?></th>
            <td><?= $esc($sources[$row['source']] ?? $row['source']) ?></td><td><?= $esc($row['count']) ?></td>
            <td><?= $esc($row['p50']) ?></td><td><?= $row['count'] < 20 ? '—' : $esc($row['p95']) ?></td>
            <td><?= $row['count'] < 100 ? '—' : $esc($row['p99'] ?? '—') ?></td>
            <td><?php if ($row['slow']): ?><strong><?= $esc($row['slow']) ?></strong><?php else: ?>0<?php endif; ?></td>
            <td><?php if ($row['errors']): ?><strong><?= $esc($row['errors']) ?></strong><?php else: ?>0<?php endif; ?></td>
            <td><?= $esc($row['excess']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$summary): ?><tr><td colspan="9">За этот период замеров пока нет.</td></tr><?php endif; ?>
        </tbody>
      </table>
      </div>
      <p class="cell-muted">Процентили округлены до границ интервалов. p95 показывается от 20, p99 — от 100 замеров. Строки разных источников могут описывать одно действие.</p>
      <?php if ($day && $comparison): ?>
      <details>
        <summary>Предыдущий выпуск <?= $esc($comparison['release']) ?> · сутки до <?= $esc($clock($comparison['end'])) ?> МСК</summary>
        <div class="ws-scroll" tabindex="0" role="region" aria-label="Показатели предыдущего выпуска">
        <table class="ws-table"><?php $reportColumns([18,10,6,6,6]); ?>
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
    <?php endif; ?>
    <?php if ($section === 'incidents' || ($section === 'operations' && $filter !== null)): ?>
    <section class="analytics-list" aria-labelledby="details-heading">
      <header class="analytics-report-heading"><h2 id="details-heading"><?= $section === 'incidents' ? 'Ошибки и долгие операции' : 'Детали замеров' ?></h2></header>
      <?php if ($section === 'incidents'): ?><p class="analytics-note ws-muted">Ошибки, тайм-ауты и замеры от 3 секунд.</p><?php endif; ?>
      <?php foreach (array_slice($details,0,20) as $trace):
          $gridOpening = isset($trace['browser']['opening_kind']) ? $trace['browser'] : null;
          $sample = $gridOpening ?? $trace['server'] ?? $trace['browser'] ?? $trace['ws'] ?? $trace['resource'] ?? $trace['edge'] ?? $trace['client_http'] ?? null;
          if (!$sample) continue;
          $time = $gridOpening['ms'] ?? max($sample['ms'], $trace['visible']['ms'] ?? 0, $trace['resource']['ms'] ?? 0, $trace['ws']['ms'] ?? 0,
              $trace['edge']['ms'] ?? 0, $trace['client_http']['ms'] ?? 0);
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
            <?php if (isset($triggerNames[$entry['trigger']??''])): ?> · <?= $esc($triggerNames[$entry['trigger']]) ?><?php endif; ?>
            <?php if (isset($entry['encoding'])): ?> · <?= $esc($entry['encoding']) ?><?php endif; ?>
            <?php if (!empty($entry['duration_capped'])): ?> · длительность достигла лимита замера<?php endif; ?>
            <?php if (isset($contextNames['reasons'][$entry['reason']??''])): ?> · <?= $esc($contextNames['reasons'][$entry['reason']]) ?><?php endif; ?>
            <?php if (isset($entry['field'])): ?> · столбец <?= $esc($entry['field']) ?><?php endif; ?>
            <?php if (isset($contextNames['inputKinds'][$entry['input_kind']??''])): ?> · <?= $esc($contextNames['inputKinds'][$entry['input_kind']]) ?><?php endif; ?>
            <?php if (isset($contextNames['openingKinds'][$entry['opening_kind']??''])): ?> · <?= $esc($contextNames['openingKinds'][$entry['opening_kind']]) ?><?php endif; ?>
            <?php if (isset($sectionNames[$entry['grid_section']??''])): ?> · <?= $esc($sectionNames[$entry['grid_section']]) ?><?php endif; ?>
            <?php if (isset($contextNames['scriptGroups'][$entry['script_group']??''])): ?> · <?= $esc($contextNames['scriptGroups'][$entry['script_group']]) ?><?php endif; ?>
            <?php if (isset($entry['sql_count'])): ?> · <?= $esc($entry['sql_count']) ?> вызовов SQL<?php endif; ?>
            <?php if ($source === 'server' && isset($operations[$entry['op']][2])): ?> · <code><?= $esc($operations[$entry['op']][2]) ?></code><?php endif; ?></p>
            <?php if (!empty($entry['device'])): $device = $entry['device']; ?>
              <p class="analytics-note ws-muted">Профиль браузера
                <?= $esc($device['os'] ?? 'ОС не указана') ?>
                <?php if (isset($deviceCoreLabels[$device['cores'] ?? 0])): ?> · логические процессоры <?= $esc($deviceCoreLabels[$device['cores']]) ?><?php endif; ?>
                <?php if (isset($deviceMemoryLabels[$device['memory'] ?? 0])): ?> · оценка памяти <?= $esc($deviceMemoryLabels[$device['memory']]) ?><?php endif; ?>
              </p>
            <?php endif; ?>
            <dl>
              <?php foreach ($entry['stages'] as $name=>$duration): ?>
                <dt><?= $esc($stageNames[$name] ?? $name) ?></dt><dd><?= $number($duration) ?> <?= $esc($stageUnits[$name] ?? (str_ends_with($name,'_kib') ? 'КиБ' : 'мс')) ?></dd>
              <?php endforeach; ?>
            </dl>
          <?php endforeach; ?>
          <?php if ($nearby): $signals = $nearby[1]; ?>
            <p>Замер нагрузки <?= $esc($clock($nearby[0])) ?> МСК.
              CPU <?= $number($signals['host']['cpu_pct'] ?? null) ?> % ·
              очередь PHP-FPM <?= $number($signals['host']['fpm']['listen queue'] ?? null) ?> ·
              максимум очереди в интервале <?= $number($signals['host']['fpm']['peak_queue'] ?? null) ?> ·
              блокировки ДЛТК <?= $number($signals['database']['lock_waits'] ?? null) ?> ·
              потоков MySQL <?= $number($signals['database']['status']['threads_running'] ?? null) ?>.
            </p>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
      <?php if (!$details): ?><p>Подробных замеров пока нет.</p><?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($section === 'server'): ?>
    <section class="analytics-list" aria-labelledby="system-heading">
      <header class="analytics-report-heading"><h2 id="system-heading">Последний срез сервера и базы</h2></header>
      <div class="table-scroll" tabindex="0" role="region" aria-label="Метрики сервера и базы">
      <table class="ws-table">
        <thead><tr><th scope="col">Показатель</th><th scope="col">Значение</th></tr></thead>
        <tbody><?php foreach ($systemMetrics as $label=>$value): ?>
          <tr><th scope="row"><span class="text-prewrap"><?= $esc($label) ?></span></th><td><?= $value === null ? 'Нет данных' : $number($value) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table>
      </div>
      <p>Apache <?= empty($report['system']['apache']['available']) ? 'не подключён к сбору' : 'подключён к сбору' ?>.</p>
      <?php if (empty($pool['available']) && !isset($pool['listen queue'])): ?>
        <p>Нет свежего замера очереди PHP-FPM ДЛТК.</p>
      <?php endif; ?>
      <h3 class="analytics-appendix-title" id="slow-sql-heading">Медленные SQL-запросы ЛК</h3>
      <?php if ($slowSql === null): ?>
        <p>Сборщик ещё не передал данные по SQL-запросам ЛК.</p>
      <?php elseif (!$slowSql): ?>
        <p>За выбранный период замеров SQL от <?= DIAGNOSTICS_SQL_MIN_MS ?> мс пока нет.</p>
      <?php else: ?>
        <p class="analytics-note ws-muted">До <?= DIAGNOSTICS_SQL_LIMIT ?> самых долгих этапов от <?= DIAGNOSTICS_SQL_MIN_MS ?> мс на один запрос к ЛК. Рейтинг по сумме сохранённых замеров за выбранный период.</p>
        <div class="ws-scroll" tabindex="0" role="region" aria-label="Медленные SQL-запросы ЛК">
        <table class="ws-table"><?php $reportColumns([27,15,6,8,8,8,11]); ?>
          <thead><tr><th scope="col">SQL-шаблон</th><th scope="col">Операция ЛК и этап</th><th scope="col">Замеры</th>
            <th scope="col">Всего, мс</th><th scope="col">Среднее, мс</th><th scope="col">Макс., мс</th><th scope="col">Последний, МСК</th></tr></thead>
          <tbody><?php foreach ($slowSql as $row): ?>
            <tr><th scope="row"><code class="text-prewrap"><?= $esc($row['template']) ?><?= $row['truncated'] ? '…' : '' ?></code><br>
              <span class="ws-muted"><?= $esc($row['file'].':'.$row['line']) ?></span></th>
              <td><a class="vitrine-tariff-back" href="<?= $link($period,$row['op'],'operations') ?>"><?= $esc($operations[$row['op']][0] ?? $row['op']) ?></a><br>
                <span class="ws-muted"><?= $esc($stageNames[$row['stage']] ?? $row['stage']) ?></span></td>
              <td><?= $esc($row['hits']) ?></td><td><?= $number($row['total_ms']) ?></td>
              <td><?= $number($row['mean_ms']) ?></td><td><?= $number($row['max_ms']) ?></td>
              <td><?= $esc($clock($row['latest'])) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table>
        </div>
      <?php endif; ?>
      <h3 class="analytics-appendix-title">Шаблоны из Performance Schema MySQL</h3>
      <?php if (isset($databaseUnavailable[$database['reason'] ?? ''])): ?><p><?= $esc($databaseUnavailable[$database['reason']]) ?></p><?php endif; ?>
      <?php if (!empty($database['digest_overflow'])): ?><p class="analytics-note ws-muted">Часть запросов попала в общий счётчик MySQL из-за заполненной таблицы дайджестов.</p><?php endif; ?>
      <?php if (!empty($database['queries'])): ?>
        <div class="ws-scroll" tabindex="0" role="region" aria-label="Запросы MySQL">
        <table class="ws-table"><?php $reportColumns([10,7,9,10,10,13]); ?>
          <thead><tr><th scope="col">Шаблон</th><th scope="col">Вызовы</th><th scope="col">Всего, мс</th><th scope="col">Среднее, мс</th><th scope="col">Просмотр строк</th><th scope="col"><span class="text-prewrap">Временные таблицы на диске</span></th></tr></thead>
          <tbody><?php foreach ($database['queries'] as $row): ?>
            <tr><th scope="row"><?= $esc($row['id']) ?></th><td><?= $esc($row['count']) ?></td>
              <td><?= $number($row['total_ms']) ?></td><td><?= $number($row['mean_ms']) ?></td><td><?= $esc($row['examined']) ?></td><td><?= $esc($row['tmp_disk']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table>
        </div>
      <?php elseif (!empty($database['queries_warming_up'])): ?><p>Собирается первый интервал.</p>
      <?php elseif (($database['queries_state'] ?? null) === 'no_schema_digests'): ?><p>MySQL пока не отдал шаблоны запросов ДЛТК.</p>
      <?php elseif (isset($database['queries'])): ?><p>За последний интервал недостаточно повторных замеров.</p>
      <?php else: ?><p>Сводка по схеме недоступна на этом экземпляре.</p><?php endif; ?>
      <p>Выпуск <?= $esc($report['release'] ?? '—') ?>. Получено <?= $esc($counters['received'] ?? 0) ?> · не связано с сервером <?= $esc($counters['unlinked'] ?? 0) ?>
        · ограничено <?= $esc(($counters['limited'] ?? 0)+($counters['details_limited'] ?? 0)) ?>
        · отклонено входных пакетов <?= $esc($counters['wire_rejected'] ?? 0) ?>
        · потеряно при записи <?= $esc($counters['storage_dropped'] ?? 0) ?>
        · удалено ради лимита <?= $esc(($counters['details_purged'] ?? 0)+($counters['histogram_buckets_purged'] ?? 0)) ?></p>
    </section>
    <?php if (!empty($report['deviceProfiles'])): ?>
    <section class="analytics-list" aria-labelledby="devices-heading">
      <header class="analytics-report-heading"><h2 id="devices-heading">Профили браузеров за сутки</h2></header>
      <div class="ws-scroll" tabindex="0" role="region" aria-label="Группы устройств по браузерным замерам">
        <table class="ws-table"><?php $reportColumns([8,12,11,13]); ?>
          <thead><tr><th scope="col">ОС</th><th scope="col">Логические процессоры</th><th scope="col">Оценка памяти</th><th scope="col">Последний замер, МСК</th></tr></thead>
          <tbody><?php foreach ($report['deviceProfiles'] as $profile): ?>
            <tr><th scope="row"><?= $esc($profile['os'] ?? 'Нет данных') ?></th>
              <td><?= $esc($deviceCoreLabels[$profile['cores'] ?? 0] ?? '—') ?></td>
              <td><?= $esc($deviceMemoryLabels[$profile['memory'] ?? 0] ?? '—') ?></td>
              <td><?= $esc($clock($profile['lastSeen'])) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table>
      </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>
    </div>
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
