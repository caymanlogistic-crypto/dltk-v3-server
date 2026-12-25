<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceAnalyticsPeriod.php';

const WORKSPACE_ACTIVITY_BATCH_MINUTES = 6;
const WORKSPACE_ACTIVITY_EXCLUDED_ACCOUNT_NAMES = ['Разработка','Администратор'];

function workspace_activity_since(): int {
    static $since;
    return $since ??= (int)wquery("SELECT value FROM workspace_meta WHERE `key`='employee_activity_v1'")->fetchColumn();
}

function workspace_activity_can_report(): bool {
    return workspace_role_matrix_can('activity.top') || workspace_role_matrix_can('activity.journal');
}

function workspace_activity_require_report(): void {
    if (!workspace_activity_can_report()) throw new ApiError('forbidden','Отчёт недоступен для вашей роли.',403);
}

function workspace_activity_moscow(): DateTimeZone {
    return new DateTimeZone('Europe/Moscow');
}

function workspace_activity_session_key(): string {
    return hash('sha256','workspace-activity:'.csrf_token());
}

// Collect the result of an existing audited write and commit the aggregate with it.
final class WorkspaceActivityOperation {
    public static ?self $current = null;
    public bool $directTable = false;
    public ?string $range = null;
    public int $auditCount = 0;
    private bool $rowChanged = false;
    private ?string $kind = null;
    private ?string $directKind = null;
    private int $cells = 0;

    public static function begin(): void {
        self::$current = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_SESSION['user_id'])
            ? new self() : null;
    }

    public function audit(array $event): void {
        $category = $event['category'] ?? 'cell';
        $action = $event['action'] ?? 'edit';
        if (($event['before'] ?? null) === ($event['after'] ?? null) && $category !== 'undo') return;

        ++$this->auditCount;
        if ($category === 'row') $this->rowChanged = true;
        if ($this->directTable && $category !== 'row') return;

        $kind = match (true) {
            $category === 'undo' => $action === 'redo' ? 'redo' : 'undo',
            $action === 'import' => 'import',
            $category === 'row' && $action === 'create' => 'create_row',
            $category === 'row' => 'rows',
            $category === 'catalog' => 'catalog',
            $category === 'management' => 'management',
            default => 'form',
        };
        // A form can also change dependent rows or catalog entries in the same commit.
        if ($this->kind === null || in_array($kind,['undo','redo','import','create_row'],true)) $this->kind = $kind;
    }

    public function cell(string $action, bool $valueChanged): void {
        $this->directKind = match ($action) {
            'clear' => 'clear',
            'paste' => 'paste',
            'undo','reset' => 'undo',
            default => 'edit',
        };
        $this->cells += (int)$valueChanged;
    }

    public static function finish(): void {
        $operation = self::$current;
        self::$current = null;
        if ($operation === null) return;

        $kind = $operation->range === null
            ? ($operation->kind === 'create_row' ? 'create_row' : ($operation->directKind ?? $operation->kind))
            : ($operation->directKind !== null || $operation->rowChanged ? $operation->range : null);
        if ($kind === null || workspace_activity_since() === 0) return;

        $day = (new DateTimeImmutable('now',workspace_activity_moscow()))->format('Y-m-d');
        wquery('INSERT INTO workspace_activity_operation_days (work_date,user_id,kind,operations,changed_cells)
            VALUES (?,?,?,1,?) AS incoming ON DUPLICATE KEY UPDATE
            operations=workspace_activity_operation_days.operations+1,
            changed_cells=workspace_activity_operation_days.changed_cells+incoming.changed_cells',
            [$day,workspace_current_user()['id'],$kind,$operation->cells]);
    }
}

function workspace_activity_time_rows(mixed $body, int $now, int $since): array {
    $minutes = is_array($body) && array_keys($body) === ['minutes'] ? $body['minutes'] : null;
    if (!is_array($minutes) || !array_is_list($minutes) || count($minutes) > WORKSPACE_ACTIVITY_BATCH_MINUTES) {
        throw new ApiError('invalid_activity','Некорректный пакет активности.');
    }
    $rows = [];
    foreach ($minutes as $sample) {
        if (!is_array($sample) || !array_is_list($sample) || count($sample) !== 3 ||
            !is_int($sample[0]) || $sample[0] < 0 || $sample[0] % 60 !== 0 ||
            !is_string($sample[1]) || !preg_match('/^[0-9a-f]{1,15}$/D',$sample[1]) ||
            !is_string($sample[2]) || !preg_match('/^[0-9a-f]{1,15}$/D',$sample[2])) {
            throw new ApiError('invalid_activity','Некорректный интервал активности.');
        }
        [$start,$reading,$active] = $sample;
        $first = max(0,$since-$start,$now-WORKSPACE_ACTIVITY_BATCH_MINUTES*60-$start);
        $end = min(60,$now-$start);
        if ($end <= $first) continue;

        $allowed = ((1 << $end)-1) ^ ((1 << $first)-1);
        $active = hexdec($active) & $allowed;
        $reading = hexdec($reading) & $allowed & ~$active;
        if ($reading || $active) $rows[] = [$start,$reading,$active];
    }
    // Keep write locks in minute order even on retry or overlapping requests.
    usort($rows,static fn(array $a,array $b): int => $a[0] <=> $b[0]);
    return $rows;
}

function workspace_activity_ingest(): never {
    $userId = workspace_current_user()['id'];
    $since = workspace_activity_since();
    $raw = file_get_contents('php://input',false,null,0,2049);
    if ($raw === false || strlen($raw) > 2048) throw new ApiError('invalid_activity','Пакет активности слишком большой.',413);
    $rows = workspace_activity_time_rows(json_decode($raw,true),time(),$since);
    if ($rows && $since > 0) {
        $slots = implode(',',array_fill(0,count($rows),'(?,?,?,?)'));
        $parameters = [];
        foreach ($rows as [$start,$reading,$active]) array_push($parameters,$start,$userId,$reading,$active);
        // Bitwise union gives idempotence across retries, tabs and devices.
        wquery("INSERT INTO workspace_activity_minutes (minute_start,user_id,reading_mask,active_mask)
            VALUES $slots AS incoming ON DUPLICATE KEY UPDATE
            reading_mask=workspace_activity_minutes.reading_mask | incoming.reading_mask,
            active_mask=workspace_activity_minutes.active_mask | incoming.active_mask",$parameters);
    }
    http_response_code(204);
    exit;
}

function workspace_activity_period(mixed $date,mixed $period,?DateTimeImmutable $now=null,
    ?string $firstDay=WORKSPACE_ANALYTICS_FIRST_DATE,mixed $until=null): array {
    $zone = workspace_activity_moscow();
    $today = ($now ?? new DateTimeImmutable('now',$zone))->setTimezone($zone)->setTime(0,0);
    $todayKey=$today->format('Y-m-d');
    if (($date!==null && (!workspace_analytics_valid_date($date) || $date>$todayKey)) ||
        ($period==='custom' && is_string($until) && $until>$todayKey)) {
        throw new ApiError('invalid_date','Выберите прошедшую или сегодняшнюю дату.');
    }
    $range=workspace_analytics_period(['date'=>$date,'analyticsPeriod'=>$period,'analyticsTo'=>$until],
        $today,null,$firstDay);
    $range['presets']['day']=$todayKey;
    // Both endpoints are visible in the report. Activity queries use a half-open interval.
    return [new DateTimeImmutable($range['date'],$zone),new DateTimeImmutable($range['from'],$zone),
        (new DateTimeImmutable($range['to'],$zone))->modify('+1 day'),$range];
}

function workspace_activity_accounts(bool $perAccount=false): array {
    $roleNames = workspace_employee_role_names();
    $accounts = [];
    $rows = wquery('SELECT u.id,u.name,u.login,u.active,r.code AS role_code,r.name AS role_name
        FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id
        ORDER BY u.name,u.id,r.id');
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $accounts[$id] ??= ['name'=>$row['name'],'login'=>$row['login'],'active'=>$row['active'],'roles'=>[]];
        if ($row['role_code'] !== null) {
            $accounts[$id]['roles'][$row['role_code']] = $roleNames[$row['role_code']] ?? $row['role_name'];
        }
    }
    return $perAccount ? $accounts : array_filter($accounts,'workspace_activity_account_visible');
}

function workspace_activity_account_visible(array $account): bool {
    return !in_array($account['name'],WORKSPACE_ACTIVITY_EXCLUDED_ACCOUNT_NAMES,true)
        && !isset($account['roles']['directory_analytics'])
        && workspace_activity_group($account['roles']) !== null;
}

function workspace_activity_group(array $roles): ?string {
    return match (true) {
        isset($roles['manager']) || isset($roles['directory_senior_manager']) => 'managers',
        isset($roles['logist']) || isset($roles['directory_senior_logist']) => 'logists',
        isset($roles['dispatcher']) => 'dispatchers',
        default => null,
    };
}

const WORKSPACE_ACTIVITY_DUPLICATE_LOGIN_FINGERPRINT = 'd4ea483644560d822aa0a46570409a3bfcfb32db59a9eca88324fbfedb644d4e';

function workspace_activity_merged_accounts(array $accounts, string $fingerprint = WORKSPACE_ACTIVITY_DUPLICATE_LOGIN_FINGERPRINT): array {
    // Pin the verified pair by the two login identities without publishing the logins.
    $names = [];
    foreach ($accounts as $id=>$account) {
        if (!in_array($account['name'],WORKSPACE_ACTIVITY_EXCLUDED_ACCOUNT_NAMES,true)) {
            $names[$account['name']][$id] = strtolower($account['login']);
        }
    }
    foreach ($names as $logins) {
        asort($logins,SORT_STRING);
        $ids = array_keys($logins);
        $sorted = array_values($logins);
        for ($first = 0; $first < count($sorted); $first++) {
            for ($second = $first + 1; $second < count($sorted); $second++) {
                if (hash('sha256',$sorted[$first]."\n".$sorted[$second]) !== $fingerprint) continue;
                $pair = [$ids[$first],$ids[$second]];
                sort($pair,SORT_NUMERIC);
                return $pair;
            }
        }
    }
    return [];
}

function workspace_activity_user_minutes(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to): PDOStatement {
    $slots = implode(',',array_fill(0,count($userIds),'?'));
    return wquery("SELECT minute_start,reading_mask | active_mask AS recorded_mask,
        BIT_COUNT(active_mask) AS active_seconds,BIT_COUNT(reading_mask & ~active_mask) AS reading_seconds
        FROM (
            SELECT minute_start,BIT_OR(reading_mask) AS reading_mask,BIT_OR(active_mask) AS active_mask
            FROM workspace_activity_minutes WHERE minute_start>=? AND minute_start<? AND user_id IN ($slots)
            GROUP BY minute_start
        ) minutes ORDER BY minute_start",[$from->getTimestamp(),$to->getTimestamp(),...$userIds]);
}

function workspace_activity_hour_details(array $userIds, DateTimeImmutable $from, DateTimeImmutable $to, int $since): array {
    if (!$userIds || $since === 0 || $since >= $to->getTimestamp()) return [];
    // On a quarter, keep one result per hour instead of buffering up to 132,480 minute rows.
    // The low bit denotes second 00. BIN omits leading zeros, including on 60-bit masks.
    $slots = implode(',',array_fill(0,count($userIds),'?'));
    $rows = wquery("SELECT
        MIN(minute_start + LOCATE('1', REVERSE(BIN(recorded_mask))) - 1) AS first_second,
        MAX(minute_start + LENGTH(BIN(recorded_mask)) - 1) AS last_second,
        SUM(BIT_COUNT(active_mask)) AS active_seconds,
        SUM(BIT_COUNT(reading_mask & ~active_mask)) AS reading_seconds
        FROM (
            SELECT minute_start,BIT_OR(reading_mask) AS reading_mask,BIT_OR(active_mask) AS active_mask,
                BIT_OR(reading_mask) | BIT_OR(active_mask) AS recorded_mask
            FROM workspace_activity_minutes WHERE minute_start>=? AND minute_start<? AND user_id IN ($slots) GROUP BY minute_start
        ) minutes WHERE recorded_mask<>0 GROUP BY minute_start DIV 3600 ORDER BY first_second",
        [$from->getTimestamp(),$to->getTimestamp(),...$userIds]);
    $hours = [];
    $zone = workspace_activity_moscow();
    foreach ($rows as $row) {
        $first=(int)$row['first_second'];
        $hour=(new DateTimeImmutable('@'.$first))->setTimezone($zone)->format('Y-m-d H:00');
        $hours[]=['hour'=>$hour,'firstSecond'=>$first,'lastSecond'=>(int)$row['last_second'],
            'readingSeconds'=>(int)$row['reading_seconds'],'activeSeconds'=>(int)$row['active_seconds']];
    }
    return $hours;
}

function workspace_activity_report(): never {
    workspace_activity_require_report();
    $since = workspace_activity_since();
    $firstDay=$since>0 ? (new DateTimeImmutable('@'.$since))->setTimezone(workspace_activity_moscow())->format('Y-m-d') : null;
    [$selected,$from,$to,$range] = workspace_activity_period($_GET['date']??null,
        $_GET['analyticsPeriod']??$_GET['period']??'day',null,$firstDay,$_GET['analyticsTo']??null);
    if (isset($_GET['user'])) {
        $accounts = workspace_activity_accounts();
        $merged = workspace_activity_merged_accounts($accounts);
        $userId = filter_var($_GET['user'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($userId === false) throw new ApiError('invalid_user','Выберите сотрудника.');
        if (!isset($accounts[$userId])) {
            throw new ApiError('not_found','Сотрудник не найден.',404);
        }
        json_response(['hours'=>workspace_activity_hour_details(in_array($userId,$merged,true) ? $merged : [$userId],$from,$to,$since)]);
    }
    json_response($range+workspace_activity_summary($selected,$from,$to,$since));
}

function workspace_activity_summary(DateTimeImmutable $selected, DateTimeImmutable $from, DateTimeImmutable $to, int $since,
    bool $perAccount=false): array {
    $hasCoverage = $since > 0 && $since < $to->getTimestamp();
    $employees = [];
    if ($hasCoverage) {
        $accounts = workspace_activity_accounts($perAccount);
        $merged = $perAccount ? [] : workspace_activity_merged_accounts($accounts);
        $dayStart = $selected->getTimestamp();
        $dayEnd = $selected->modify('+1 day')->getTimestamp();
        $emptyTime = ['active'=>0,'reading'=>0,'dayHours'=>array_fill(0,24,0)];
        $timeRows = [];
        $hourRows = wquery('SELECT user_id,
            CASE WHEN minute_start>=? AND minute_start<? THEN (CAST(minute_start AS SIGNED)-?) DIV 3600 ELSE -1 END AS hour_index,
            SUM(BIT_COUNT(active_mask)) active_seconds,
            SUM(BIT_COUNT(reading_mask & ~active_mask)) reading_seconds
            FROM workspace_activity_minutes WHERE minute_start>=? AND minute_start<? GROUP BY user_id,hour_index',
            [$dayStart,$dayEnd,$dayStart,$from->getTimestamp(),$to->getTimestamp()]);
        foreach ($hourRows as $row) {
            $id = (int)$row['user_id'];
            $hour = (int)$row['hour_index'];
            $active = (int)$row['active_seconds'];
            $reading = (int)$row['reading_seconds'];
            $timeRows[$id] ??= $emptyTime;
            $timeRows[$id]['active'] += $active;
            $timeRows[$id]['reading'] += $reading;
            if ($hour >= 0) $timeRows[$id]['dayHours'][$hour] = $active + $reading;
        }
        $operationRows = wquery('SELECT user_id,kind,SUM(operations) operations,SUM(changed_cells) changed_cells
            FROM workspace_activity_operation_days WHERE work_date>=? AND work_date<? GROUP BY user_id,kind',
            [$from->format('Y-m-d'),$to->format('Y-m-d')])->fetchAll();
        $operations = [];
        foreach ($operationRows as $row) {
            $operations[$row['user_id']][$row['kind']] = [
                'count'=>(int)$row['operations'],'changedCells'=>(int)$row['changed_cells'],
            ];
        }
        if ($merged) {
            [$primary,$secondary] = $merged;
            $accounts[$primary]['active'] = $accounts[$primary]['active'] || $accounts[$secondary]['active'];
            $accounts[$primary]['roles'] += $accounts[$secondary]['roles'];
            if (isset($timeRows[$primary]) || isset($timeRows[$secondary])) {
                $timeRows[$primary] = $emptyTime;
                foreach (workspace_activity_user_minutes($merged,$from,$to) as $minute) {
                    $active = (int)$minute['active_seconds'];
                    $reading = (int)$minute['reading_seconds'];
                    $timeRows[$primary]['active'] += $active;
                    $timeRows[$primary]['reading'] += $reading;
                    $start = (int)$minute['minute_start'];
                    if ($start >= $dayStart && $start < $dayEnd) {
                        $hour = intdiv($start - $dayStart,3600);
                        $timeRows[$primary]['dayHours'][$hour] += $active + $reading;
                    }
                }
            }
            foreach ($operations[$secondary] ?? [] as $kind=>$detail) {
                $operations[$primary][$kind] ??= ['count'=>0,'changedCells'=>0];
                $operations[$primary][$kind]['count'] += $detail['count'];
                $operations[$primary][$kind]['changedCells'] += $detail['changedCells'];
            }
            unset($accounts[$secondary],$timeRows[$secondary],$operations[$secondary]);
        }
        foreach ($accounts as $id=>$row) {
            if (empty($row['active']) && !isset($timeRows[$id]) && !isset($operations[$id])) continue;
            ['active'=>$active,'reading'=>$reading,'dayHours'=>$dayHours] = $timeRows[$id] ?? $emptyTime;
            $details = (object)($operations[$id] ?? []);
            $employees[] = [
                'userId'=>$id,'name'=>$row['name'],'roles'=>array_values($row['roles']),
                'group'=>workspace_activity_group($row['roles']),
                'totalSeconds'=>$active+$reading,'readingSeconds'=>$reading,'activeSeconds'=>$active,
                'dayHours'=>$dayHours,
                'operations'=>array_sum(array_column((array)$details,'count')),'details'=>$details,
            ];
        }
    }
    $started = $since > 0 ? (new DateTimeImmutable('@'.$since))->setTimezone(workspace_activity_moscow()) : null;
    return [
        'date'=>$selected->format('Y-m-d'),'from'=>$from->format('Y-m-d'),
        'to'=>$to->modify('-1 day')->format('Y-m-d'),'today'=>(new DateTimeImmutable('now',workspace_activity_moscow()))->format('Y-m-d'),
        'startedAt'=>$started?->format(DATE_ATOM),'hasCoverage'=>$hasCoverage,
        'employees'=>$employees,
    ];
}
