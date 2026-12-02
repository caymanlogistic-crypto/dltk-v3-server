<?php
declare(strict_types=1);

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
    return in_array('superadmin', workspace_current_role_codes(), true);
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
    private int $databaseCalls = 0;
    private ?int $cpuStarted;

    private function __construct(private string $operation, private readonly int $start) {
        $this->id = bin2hex(random_bytes(12));
        $this->cpuStarted = self::cpuMicroseconds();
        $this->writeHeader();
    }

    public static function begin(string $path, int $start): void {
        $operation = match ($path) {
            '/vitrine', '/vitrine/' => match (true) {
                ($_GET['tariffs'] ?? null) === '1' => 'open_tariffs',
                isset($_GET['catalog']) => 'open_directory',
                default => 'open_grid',
            },
            '/api/vitrine/rows' => 'load_rows',
            '/api/workspace/manifest' => !empty($_GET['q']) || !empty($_GET['search']) ? 'search_rows' : 'load_manifest',
            '/api/workspace/column-filters' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' ? 'filter_options' : 'filter_change',
            '/api/vitrine/cell' => isset($_GET['tripOrder']) || isset($_GET['quickOrder']) ? 'move_row' : 'save_cell',
            '/api/workspace/row' => 'row_action',
            '/api/vitrine/paste-check' => 'paste_check',
            '/api/workspace/undo' => 'undo',
            '/api/vitrine/directory-excel', '/api/vitrine/terminal-tariff-excel', '/api/workspace/reports' => 'excel',
            '/api/workspace/events' => 'live_poll',
            '/api/workspace/ws-ticket' => 'live_ticket',
            default => null,
        };
        if ($operation === null) return;

        try {
            $request = new self($operation, $start);
            self::$active = $request;
            $request->add('session', $start);
            register_shutdown_function($request->finish(...));
        } catch (Throwable) {
            self::$active = null;
        }
    }

    private function writeHeader(): void {
        header('Server-Timing: dltk;desc="'.$this->id.'.'.$this->operation.'"');
    }

    public function classify(array $body): void {
        if (!in_array($this->operation, ['save_cell', 'row_action'], true)) return;
        $classified = match ($body['action'] ?? null) {
            'pasteRange', 'undoRange', 'pasteRows' => 'save_range',
            'deleteRows', 'delete' => 'delete_rows',
            'moveRows', 'moveRow', 'reorderRows', 'reorder', 'moveTripRow' => 'move_row',
            'previewTripStorage', 'saveTripServices' => 'trip_services',
            default => ($body['column'] ?? null) === 'F' && !isset($_GET['catalog']) ? 'save_date' : $this->operation,
        };
        if ($classified !== $this->operation && !headers_sent()) {
            $this->operation = $classified;
            $this->writeHeader();
        }
    }

    public function add(string $stage, int $start): void {
        $this->stages[$stage] = ($this->stages[$stage] ?? 0) + hrtime(true) - $start;
        if ($stage === 'db_statement') $this->databaseCalls++;
    }

    public function authComplete(int $start): void {
        $this->add('auth', $start);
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
            'ms' => min(180000, round(($end - $this->start) / 1e6, 2)),
            'outcome' => $status === 504 ? 'timeout' : ($status >= 400 ? 'error' : 'ok'),
            'status' => $status,
            'sql_count' => $this->databaseCalls,
            'stages' => array_map(static fn(int $ns): float => round($ns / 1e6, 2), $this->stages),
        ]);
    }
}

const DIAGNOSTICS_CLIENT_ACTIONS = ['interaction', 'live_apply', 'live_disconnect', 'open_editor',
    'request_incomplete', 'long_frame', 'long_frame_rows', 'long_frame_editor', 'long_frame_filters', 'long_frame_live'];

function diagnostics_ingest(): never {
    if (!diagnostics_enabled()) throw new ApiError('not_found', 'Страница не найдена.', 404);
    workspace_current_user();
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
        throw new ApiError('diagnostics_limit', 'Пакет превышает допустимый размер.', 413);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    $input = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true, 6) : null;
    if (!is_array($input) || !array_is_list($input) || count($input) > 24) {
        throw new ApiError('diagnostics_packet', 'Неверный формат пакета.', 400);
    }
    $events = [];
    foreach ($input as $event) {
        if (!is_array($event)) continue;
        $type = $event['source'] ?? null;
        $id = $event['id'] ?? null;
        $operation = $event['op'] ?? null;
        $duration = diagnostics_duration($event['ms'] ?? null);
        if ($duration === null || !is_string($id) || !preg_match('/^[a-f0-9]{24}$/D', $id)) continue;

        if ($type === 'resource') {
            $phases = [];
            foreach (['ttfb', 'download', 'wait', 'paint', 'paint_after'] as $name) {
                $value = diagnostics_duration($event[$name] ?? null);
                if ($value !== null) $phases[$name] = $value;
            }
            $events[] = ['source'=>'resource', 'id'=>$id, 'ms'=>$duration, 'stages'=>$phases];
        } elseif ($type === 'browser' && in_array($operation, DIAGNOSTICS_CLIENT_ACTIONS, true)) {
            $phases = [];
            foreach (['input', 'render', 'browser_script', 'browser_layout'] as $name) {
                $value = diagnostics_duration($event[$name] ?? null);
                if ($value !== null) $phases[$name] = $value;
            }
            $events[] = ['source'=>'browser', 'id'=>$id, 'op'=>$operation, 'ms'=>$duration, 'stages'=>$phases,
                'outcome'=>$operation === 'request_incomplete' && ($event['outcome'] ?? null) === 'error' ? 'error' : 'ok'];
        }
    }
    if ($events) diagnostics_emit(['source'=>'client_batch',
        'session'=>substr(hash_hmac('sha256', session_id(), runtime_config()['DIAGNOSTICS_KEY']), 0, 24), 'events'=>$events]);
    http_response_code(204);
    exit;
}

function diagnostics_duration(mixed $value): ?float {
    return (is_float($value) || is_int($value)) && is_finite((float)$value) && $value >= 0 && $value <= 180000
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
    if (!diagnostics_superadmin()) throw new ApiError('forbidden', 'Для этого действия нет доступа.', 403);
    if ($method !== 'GET') throw new ApiError('method', 'Метод не поддерживается.', 405);

    $enabled = diagnostics_enabled();
    $report = $enabled ? diagnostics_read_report() : [];
    if ($path === '/api/diagnostics/report') json_response(['enabled'=>$enabled, 'report'=>$report]);

    $operations = json_decode((string)file_get_contents(project_root().'/config/diagnostics-operations.json'), true);
    $diagnosticsReportView = true;
    require __DIR__.'/../views/vitrine.php';
    exit;
}
