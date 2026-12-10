<?php
declare(strict_types=1);

require_once __DIR__.'/DiagnosticsSql.php';

function diagnostics_enabled(): bool {
    static $enabled;
    if ($enabled !== null) return $enabled;
    $config = runtime_config();
    return $enabled = ($config['DIAGNOSTICS_ENABLED'] ?? '') === '1'
        && preg_match('/^[a-f0-9]{48}$/D', $config['DIAGNOSTICS_KEY'] ?? '') === 1
        && (int)($config['DIAGNOSTICS_PORT'] ?? 0) >= 1024
        && (int)($config['DIAGNOSTICS_PORT'] ?? 0) <= 65535;
}

function diagnostics_superadmin(): bool {
    return workspace_role_matrix_can('diagnostics.view');
}

function diagnostics_emit(array $event): void {
    try {
        $config = runtime_config();
        $data = json_encode($event, JSON_THROW_ON_ERROR);
        if (strlen($data) > 7936) return;
        $socket = @stream_socket_client('udp://127.0.0.1:'.(int)$config['DIAGNOSTICS_PORT'], $errno, $error, 0);
        if (!$socket) return;
        @stream_set_blocking($socket, false);
        @fwrite($socket, $config['DIAGNOSTICS_KEY']."\n".$data);
        fclose($socket);
    } catch (Throwable) {
        // Business requests proceed if the independent collector is unavailable.
    }
}

final class DiagnosticsRequest {
    public static ?self $active = null;

    private string $id;
    private array $stages = [];
    private array $slowSql = [];
    private int $databaseCalls = 0;
    private ?int $actor = null;
    private ?int $cpuStarted;
    private ?string $failure = null;
    private ?string $failureReason = null;
    private ?string $field = null;
    private ?string $inputKind = null;
    private ?int $writerStarted = null;
    private int $startedUs;

    private function __construct(private string $operation, private readonly int $start,
        private readonly ?string $section) {
        $this->id = bin2hex(random_bytes(12));
        $this->cpuStarted = self::cpuMicroseconds();
        $this->startedUs = (int) round(microtime(true) * 1_000_000 - (hrtime(true) - $start) / 1000);
        $this->writeHeader();
    }

    public static function begin(string $path, int $start): void {
        $operation = match ($path) {
            '/vitrine', '/vitrine/' => match (true) {
                ($_GET['tariffs'] ?? null) === '1' => 'open_tariffs',
                isset($_GET['catalog']) => 'open_directory',
                default => 'open_grid',
            },
            '/api/vitrine/rows' => ($_GET['tripServices'] ?? null) === '1' ? 'trip_services_open' : 'load_rows',
            '/analytics' => 'analytics_open',
            '/api/health' => 'health_probe',
            '/login' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 'login_attempt' : 'login_page',
            '/api/workspace/analytics' => match (true) {
                ($_GET['report'] ?? null) === 'trip' => 'analytics_trip',
                (bool)array_intersect_key($_GET, array_flip(['primary','secondary','loadingDay','activityDate','activityHourDay'])) => 'analytics_detail',
                default => match ($_GET['report'] ?? 'summary') {
                    'summary' => 'analytics_summary', 'activity' => 'analytics_activity',
                    'exceptions' => 'analytics_exceptions', 'clients' => 'analytics_clients',
                    'carriers' => 'analytics_carriers', 'managers' => 'analytics_managers',
                    'logists' => 'analytics_logists', 'terminals' => 'analytics_terminals',
                    default => 'analytics_other',
                },
            },
            '/api/workspace/employee-activity' => 'activity_report',
            '/api/workspace/manifest' => !empty($_GET['q']) || !empty($_GET['search']) ? 'search_rows' : 'load_manifest',
            '/api/workspace/column-filters' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' ? 'filter_options' : 'filter_change',
            '/api/vitrine/cell' => isset($_GET['tripOrder']) || isset($_GET['quickOrder']) ? 'move_row' : 'save_cell',
            '/api/workspace/row' => 'row_action',
            '/api/vitrine/paste-check' => 'paste_check',
            '/api/workspace/undo' => 'undo',
            '/api/workspace/reports' => 'journal_report',
            '/api/vitrine/directory-excel', '/api/vitrine/terminal-tariff-excel' => 'excel',
            '/api/workspace/events' => 'live_poll',
            '/api/workspace/ws-ticket' => 'live_ticket',
            default => null,
        };
        if ($operation === null) return;

        try {
            $request = new self($operation, $start, self::section($path));
            self::$active = $request;
            $request->add('session', $start);
            register_shutdown_function($request->finish(...));
        } catch (Throwable) {
            self::$active = null;
        }
    }

    private static function section(string $path): ?string {
        if (in_array($path, ['/analytics', '/api/workspace/analytics', '/api/workspace/employee-activity', '/api/workspace/reports'], true)) return 'reports';
        if (in_array($path, ['/login','/api/health'], true)) return null;
        if (in_array($path, ['/api/workspace/events','/api/workspace/ws-ticket'], true)
            || ($path === '/api/workspace/undo' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')) return null;
        $page = in_array($path, ['/vitrine', '/vitrine/'], true);
        $context = $page ? [] : self::refererContext();
        if (($_GET['tariffs'] ?? $context['tariffs'] ?? null) === '1'
            || $path === '/api/vitrine/terminal-tariff-excel') return 'tariffs';
        if (isset($_GET['catalog']) || isset($context['catalog']) || $path === '/api/vitrine/directory-excel') return 'directory';
        if (($_GET['table'] ?? $context['table'] ?? 'vyvoz') !== 'vyvoz') return null;
        return match ($_GET['tripView'] ?? $context['tripView'] ?? ($page ? 'main' : null)) {
            'main' => 'trips',
            'terminal-expenses' => 'terminal_expenses',
            'counterparty-settlements' => 'settlements',
            default => 'trips_common',
        };
    }

    private static function refererContext(): array {
        // Scope is a fixed dashboard category. Identity always comes from workspace auth.
        $url = $_SERVER['HTTP_REFERER'] ?? '';
        if ($url === '' || strlen($url) > 4096) return [];
        $ref = parse_url($url);
        if (!isset($ref['scheme'], $ref['host']) || isset($ref['user']) || isset($ref['pass'])
            || !in_array($ref['path'] ?? '', [app_url_path('/vitrine'), app_url_path('/vitrine/')], true)
            || configured_origin($url) !== configured_origin(runtime_config()['APP_URL'])) return [];
        parse_str($ref['query'] ?? '', $parameters);
        $context = array_intersect_key($parameters, array_fill_keys(['table','catalog','tariffs','tripView'],true));
        $context['tripView'] ??= 'main';
        return $context;
    }

    private function writeHeader(): void {
        header('Server-Timing: dltk;desc="'.$this->id.'.'.$this->operation.'"');
    }

    public function id(): string {
        return $this->id;
    }

    public function classifyFailure(int $status, mixed $code): void {
        if (in_array($this->operation, ['save_cell', 'save_date', 'save_range', 'analytics_trip'], true)) {
            $this->setFailureReason($code);
        }
        $this->failure = match (true) {
            $status === 409 && $code === 'revision_conflict' => 'revision_conflict',
            $status === 409 => 'conflict',
            $status === 401 || $status === 403 => 'access',
            $status === 400 || $status === 422 => 'validation',
            $status === 504 => 'timeout',
            $status >= 500 => 'server',
            default => 'client',
        };
    }

    public function setFailureReason(mixed $code): void {
        if ($this->failureReason === null && is_string($code)
            && isset(diagnostics_context()['reasons'][$code])) {
            $this->failureReason = $code;
        }
    }

    public function setField(mixed $field): void {
        if (is_string($field) && preg_match('/^[A-Z]{1,3}$/D', $field)) $this->field = $field;
    }

    public function writerAcquired(): void {
        $this->writerStarted = hrtime(true);
    }

    public function writerReleased(): void {
        if ($this->writerStarted === null) return;
        $this->add('writer_hold', $this->writerStarted);
        $this->writerStarted = null;
    }

    public function classify(array $body): void {
        if (!in_array($this->operation, ['save_cell', 'row_action'], true)) return;
        $classified = match ($body['action'] ?? null) {
            'pasteRange', 'clearRange', 'undoRange', 'pasteRows' => 'save_range',
            'deleteRows', 'delete' => 'delete_rows',
            'moveRows', 'moveRow', 'reorderRows', 'reorder', 'moveTripRow' => 'move_row',
            'previewTripStorage', 'saveTripServices' => 'trip_services',
            default => ($body['column'] ?? null) === 'F' && !isset($_GET['catalog']) ? 'save_date' : $this->operation,
        };
        if (in_array($classified, ['save_cell', 'save_date'], true)) {
            $this->setField($body['column'] ?? null);
            $this->inputKind = match (true) {
                ($body['reset'] ?? null) === true => 'reset',
                isset($body['paste']) || ($body['editAction'] ?? null) === 'paste' => 'paste',
                default => 'manual',
            };
        } elseif ($classified === 'save_range' && in_array($body['action'] ?? null, ['pasteRange','pasteRows'], true)) {
            $this->inputKind = 'paste';
        }
        if ($classified !== $this->operation && !headers_sent()) {
            $this->operation = $classified;
            $this->writeHeader();
        }
    }

    public function add(string $stage, int $start, ?string $query = null): void {
        $elapsed = hrtime(true) - $start;
        $this->stages[$stage] = ($this->stages[$stage] ?? 0) + $elapsed;
        if ($stage === 'db_statement') $this->databaseCalls++;
        if ($query === null || $elapsed < DIAGNOSTICS_SQL_MIN_MS * 1_000_000) return;

        $ms = min(DIAGNOSTICS_MAX_MS, round($elapsed / 1e6, 2));
        if (count($this->slowSql) === DIAGNOSTICS_SQL_LIMIT && $ms <= end($this->slowSql)['ms']) return;
        try {
            $sample = diagnostics_sql_sample($stage, $ms, $query);
            if ($sample === null) return;
            $this->slowSql[] = $sample;
            usort($this->slowSql, static fn(array $a, array $b): int => $b['ms'] <=> $a['ms']);
            if (count($this->slowSql) > DIAGNOSTICS_SQL_LIMIT) array_pop($this->slowSql);
        } catch (Throwable) {
            // Timing must never change the result of a database call.
        }
    }

    public function authComplete(int $start): void {
        $this->add('auth', $start);
        if ($this->section !== null) $this->actor = workspace_current_user()['id'];
    }

    public function startHandler(): void {
        $this->stages['handler_start'] = hrtime(true);
    }

    private static function cpuMicroseconds(): ?int {
        if (!function_exists('getrusage')) return null;
        $usage = getrusage();
        if (!is_array($usage) || !isset($usage['ru_utime.tv_sec'], $usage['ru_stime.tv_sec'])) return null;
        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
            + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
    }

    private function finish(): void {
        $end = hrtime(true);
        $cpuFinished = self::cpuMicroseconds();
        if ($this->cpuStarted !== null && $cpuFinished !== null && $cpuFinished >= $this->cpuStarted) {
            $this->stages['cpu_php'] = ($cpuFinished - $this->cpuStarted) * 1000;
        }
        $handlerStart = $this->stages['handler_start'] ?? null;
        unset($this->stages['handler_start']);
        if ($handlerStart !== null) $this->stages['handler'] = $end - $handlerStart;
        $status = http_response_code() ?: 200;
        if (in_array(error_get_last()['type'] ?? null, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) $status = 500;
        diagnostics_emit([
            'source' => 'server',
            'id' => $this->id,
            'op' => $this->operation,
            'ms' => min(DIAGNOSTICS_MAX_MS, round(($end - $this->start) / 1e6, 2)),
            'outcome' => $status === 504 ? 'timeout' : ($status >= 400 ? 'error' : 'ok'),
            'status' => $status,
            'php_start_us' => $this->startedUs,
            'sql_count' => $this->databaseCalls,
            'actor' => $this->actor,
            'section' => $this->section,
            'stages' => array_map(static fn(int $ns): float => round($ns / 1e6, 2), $this->stages),
        ] + ($this->failure===null ? [] : array_filter([
            'failure'=>$this->failure, 'reason'=>$this->failureReason, 'field'=>$this->field, 'input_kind'=>$this->inputKind,
        ], static fn(?string $value): bool => $value !== null))
          + ($this->slowSql ? ['slow_sql'=>$this->slowSql] : []));
    }
}

function diagnostics_context(): array {
    static $context;
    return $context ??= json_decode(file_get_contents(project_root().'/config/diagnostics-context.json'), true, flags:JSON_THROW_ON_ERROR);
}

const DIAGNOSTICS_GRID_ACTIONS = ['grid_interactive', 'grid_reload', 'grid_view_switch', 'grid_open_incomplete'];
const DIAGNOSTICS_GRID_STAGES = ['open_response', 'open_tab', 'open_session', 'open_assets', 'open_prepare',
    'open_rows', 'open_paint', 'open_after_response', 'open_row_count', 'open_cell_count'];
const DIAGNOSTICS_CLIENT_ACTIONS = ['interaction', 'live_apply', 'live_disconnect', 'open_editor',
    ...DIAGNOSTICS_GRID_ACTIONS, 'startup_assets', 'editor_incomplete', 'request_incomplete', 'live_disconnect_start',
    'long_frame', 'long_frame_rows', 'long_frame_editor', 'long_frame_filters', 'long_frame_live'];
const DIAGNOSTICS_MAX_MS = 3600000;
const DIAGNOSTICS_HTTP_ACTIONS = ['load_rows', 'trip_services_open'];
const DIAGNOSTICS_HTTP_TRIGGERS = ['grid', 'calendar', 'prefetch', 'keyboard', 'export', 'dialog'];

function diagnostics_device_profile(mixed $profile): array {
    if (!is_array($profile)) return [];
    $allowed = [
        'os'=>['Windows', 'macOS', 'Linux', 'ChromeOS', 'Android', 'iOS'],
        'cores'=>[2, 4, 8, 16, 32],
        'memory'=>[2, 4, 8, 16],
    ];
    return array_filter(array_intersect_key($profile, $allowed),
        static fn(mixed $value, string $key): bool => in_array($value, $allowed[$key], true), ARRAY_FILTER_USE_BOTH);
}

function diagnostics_ingest(): never {
    if (!diagnostics_enabled()) throw new ApiError('not_found', 'Страница не найдена.', 404);
    $actor = workspace_current_user()['id'];
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
        throw new ApiError('diagnostics_limit', 'Пакет превышает допустимый размер.', 413);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    $input = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true, 6) : null;
    if (!is_array($input) || !array_is_list($input) || count($input) > 24) {
        throw new ApiError('diagnostics_packet', 'Неверный формат пакета.', 400);
    }
    $device = diagnostics_device_profile($input[0]['device'] ?? null);
    $events = [];
    foreach ($input as $event) {
        if (!is_array($event)) continue;
        $type = $event['source'] ?? null;
        $id = $event['id'] ?? null;
        $operation = $event['op'] ?? null;
        $duration = diagnostics_duration($event['ms'] ?? null);
        if ($duration === null || !is_string($id) || !preg_match('/^[a-f0-9]{24}$/D', $id)) continue;

        if ($type === 'resource' || $type === 'client_paint') {
            $phases = [];
            $fields = $type === 'client_paint' ? ['paint_after'] : ['ttfb', 'download', 'wait', 'paint', 'paint_after', 'wire_kib', 'encoded_kib', 'decoded_kib'];
            foreach ($fields as $name) {
                $value = diagnostics_duration($event[$name] ?? null);
                if ($value !== null) $phases[$name] = $value;
            }
            $events[] = ['source'=>$type, 'id'=>$id, 'ms'=>$duration, 'stages'=>(object)$phases];
        } elseif ($type === 'client_http' && in_array($operation, DIAGNOSTICS_HTTP_ACTIONS, true)) {
            $failure = $event['failure'] ?? null;
            if (!in_array($failure, [null, 'network', 'body', 'invalid_response', 'cancelled', 'http'], true)) continue;
            $sample = ['source'=>$type, 'id'=>$id, 'op'=>$operation, 'ms'=>$duration,
                'outcome'=>match ($failure) {null=>'ok', 'cancelled'=>'cancelled', default=>'error'}];
            if ($failure !== null) $sample['failure'] = $failure;
            $trigger = $event['trigger'] ?? null;
            if (in_array($trigger, DIAGNOSTICS_HTTP_TRIGGERS, true)) $sample['trigger'] = $trigger;
            $status = $event['status'] ?? null;
            if (is_int($status) && $status >= 100 && $status <= 599) $sample['status'] = $status;
            $read = diagnostics_duration($event['body_read'] ?? null);
            if ($read !== null) $sample['stages'] = ['body_read'=>$read];
            $events[] = $sample;
        } elseif ($type === 'browser' && in_array($operation, DIAGNOSTICS_CLIENT_ACTIONS, true)) {
            $phases = [];
            $grid = in_array($operation, DIAGNOSTICS_GRID_ACTIONS, true);
            $stageNames = ['input', 'render', 'browser_script', 'browser_layout', 'asset_kib'];
            if ($grid) $stageNames = array_merge($stageNames, DIAGNOSTICS_GRID_STAGES);
            foreach ($stageNames as $name) {
                $value = diagnostics_duration($event[$name] ?? null);
                if ($value !== null) $phases[$name] = $value;
            }
            $sample = ['source'=>'browser', 'id'=>$id, 'op'=>$operation, 'ms'=>$duration, 'stages'=>(object)$phases,
                'outcome'=>$operation === 'request_incomplete' && ($event['outcome'] ?? null) === 'error' ? 'error' : 'ok'];
            if ($grid) {
                $context = diagnostics_context();
                $section = $event['grid_section'] ?? null;
                if (in_array($section, ['trips','terminal_expenses','settlements'], true)) $sample['grid_section'] = $section;
                foreach (['opening_kind'=>'openingKinds', 'script_group'=>'scriptGroups'] as $field=>$allowed) {
                    $value = $event[$field] ?? null;
                    if (is_string($value) && isset($context[$allowed][$value])) $sample[$field] = $value;
                }
                if ($operation === 'grid_open_incomplete') {
                    $result = $event['opening_result'] ?? null;
                    if (!is_string($result) || !isset($context['openingResults'][$result])) continue;
                    $sample['opening_result'] = $result;
                    $sample['outcome'] = match ($result) {
                        'timeout'=>'timeout', 'failed'=>'error', default=>'cancelled',
                    };
                }
            }
            $events[] = $sample;
        }
    }
    if ($events) diagnostics_emit(['source'=>'client_batch', 'actor'=>$actor,
        'session'=>substr(hash_hmac('sha256', session_id(), runtime_config()['DIAGNOSTICS_KEY']), 0, 24),
        'events'=>$events] + ($device ? ['device'=>$device] : []));
    http_response_code(204);
    exit;
}

function diagnostics_duration(mixed $value): ?float {
    return (is_float($value) || is_int($value)) && is_finite((float)$value) && $value >= 0 && $value <= DIAGNOSTICS_MAX_MS
        ? round((float)$value, 1) : null;
}

function diagnostics_read_report(): array {
    $file = private_dir().'/diagnostics/report.json';
    $raw = @file_get_contents($file, false, null, 0, 1024 * 1024);
    $report = is_string($raw) ? json_decode($raw, true, 16) : null;
    return is_array($report) && ($report['version'] ?? null) === 1 ? $report : [];
}

function diagnostics_route(string $path): never {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($path === '/api/diagnostics/client') {
        if ($method !== 'POST') throw new ApiError('method', 'Метод не поддерживается.', 405);
        diagnostics_ingest();
    }
    if ($path === '/api/diagnostics/live') {
        if ($method !== 'GET') throw new ApiError('method', 'Метод не поддерживается.', 405);
        diagnostics_live();
    }
    if (!diagnostics_superadmin()) throw new ApiError('forbidden', 'Для этого действия нет доступа.', 403);
    if ($path === '/api/diagnostics/live/authorize') {
        if ($method !== 'POST') throw new ApiError('method', 'Метод не поддерживается.', 405);
        if (!diagnostics_enabled()) json_response(['state'=>'disabled']);
        $expires = time() + DIAGNOSTICS_LIVE_GRANT_SECONDS;
        json_response(['state'=>'waiting', 'grant'=>$expires.'.'.diagnostics_live_signature($expires),
            'renewAfter'=>DIAGNOSTICS_LIVE_GRANT_SECONDS - 5]);
    }
    if ($method !== 'GET') throw new ApiError('method', 'Метод не поддерживается.', 405);

    $enabled = diagnostics_enabled();
    $report = $enabled ? diagnostics_read_report() : [];
    if ($path === '/api/diagnostics/report') json_response(['enabled'=>$enabled, 'report'=>$report]);

    $operations = json_decode((string)file_get_contents(project_root().'/config/diagnostics-operations.json'), true);
    $diagnosticsReportView = true;
    require __DIR__.'/../views/vitrine.php';
    exit;
}

const DIAGNOSTICS_LIVE_GRANT_SECONDS = 30;

function diagnostics_live_signature(int $expires): string {
    $claim = implode(':', ['diagnostics-live', $expires, session_id(),
        $_SESSION['user_id'] ?? '', $_SESSION['auth_version'] ?? '']);
    return hash_hmac('sha256', $claim, runtime_config()['DIAGNOSTICS_KEY']);
}

function diagnostics_live(): never {
    $grant = $_SERVER['HTTP_X_DLTK_DIAGNOSTICS_GRANT'] ?? '';
    $now = time();
    if (!isset($_SESSION['user_id']) || !diagnostics_enabled()
        || !preg_match('/^([0-9]{10})\.([0-9a-f]{64})$/D', $grant, $parts)
        || (int)$parts[1] <= $now || (int)$parts[1] > $now + DIAGNOSTICS_LIVE_GRANT_SECONDS
        || !hash_equals(diagnostics_live_signature((int)$parts[1]), $parts[2])) {
        throw new ApiError('diagnostics_live_access', 'Доступ к текущим показателям нужно подтвердить.', 403);
    }
    diagnostics_emit(['source'=>'live_watch']);
    $raw = @file_get_contents(private_dir().'/diagnostics/live.json', false, null, 0, 2048);
    if ($raw === false) json_response(['state'=>'waiting']);
    $sample = json_decode($raw, true, 6);
    $timestamp = $sample['timestamp'] ?? null;
    if (!is_int($timestamp) || $timestamp > $now + 1) json_response(['state'=>'unavailable']);
    if ($now - $timestamp > 3) json_response(['state'=>'stale']);
    if (($sample['available'] ?? null) !== true) json_response(['state'=>'unavailable']);

    $cpu = $sample['cpu_pct'] ?? null;
    if ((!is_float($cpu) && !is_int($cpu)) || !is_finite((float)$cpu) || $cpu < 0 || $cpu > 100) $cpu = null;
    $total = $sample['memory_total_mib'] ?? null;
    $free = $sample['memory_available_mib'] ?? null;
    $memory = is_int($total) && is_int($free) && $total > 0 && $free >= 0 && $free <= $total ?
        ['total'=>$total, 'used'=>$total-$free, 'available'=>$free, 'percent'=>round(100*($total-$free)/$total)] : null;
    if ($cpu === null && $memory === null) json_response(['state'=>'unavailable']);
    json_response(['state'=>'fresh', 'sampledAt'=>$timestamp, 'cpu'=>$cpu, 'memory'=>$memory]);
}
