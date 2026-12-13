<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceTicketFiles.php';
require_once __DIR__.'/WorkspaceTicketMax.php';

const WORKSPACE_TICKET_STATUSES = [
    'new'=>'Новый', 'in_progress'=>'В работе', 'closed'=>'Сделано',
    'awaiting_reply'=>'Нужен ваш ответ', 'answered'=>'В работе',
    'review'=>'Сделано. Подтвердите, что Вас устраивает результат',
    'rework'=>'На доработке', 'accepted'=>'Принято',
];
const WORKSPACE_TICKET_STATUS_GROUPS = [
    'new'=>'Красный', 'in_progress'=>'Жёлтый', 'closed'=>'Зелёный',
    'awaiting_reply'=>'Жёлтый', 'answered'=>'Жёлтый', 'review'=>'Зелёный',
    'rework'=>'Жёлтый', 'accepted'=>'Зелёный',
];
const WORKSPACE_TICKET_ACTIONS = [
    'take'=>['manage'=>true, 'from'=>['new','answered','rework'], 'to'=>'in_progress',
        'label'=>'Взять в работу', 'event'=>'Взято в работу'],
    'ask'=>['manage'=>true, 'from'=>['new','in_progress','answered','rework'], 'to'=>'awaiting_reply',
        'label'=>'Написать вопрос', 'event'=>'Уточняющий вопрос', 'prompt'=>'Что нужно уточнить?',
        'submitLabel'=>'Отправить вопрос'],
    'resume'=>['manage'=>true, 'from'=>['awaiting_reply'], 'to'=>'in_progress',
        'label'=>'Вернуть в работу', 'event'=>'Уточнение отозвано. Возвращено в работу'],
    'deliver'=>['manage'=>true, 'from'=>['in_progress','answered','rework'], 'to'=>'review',
        'label'=>'Запросить подтверждение с сообщением', 'event'=>'Запрошено подтверждение',
        'prompt'=>'Что сделано и где проверить?', 'submitLabel'=>'Отправить на подтверждение'],
    'close'=>['manage'=>true, 'from'=>['new','in_progress','awaiting_reply','answered','review','rework'],
        'to'=>'closed', 'label'=>'Закрыть с ответом или без', 'event'=>'Закрыто администратором',
        'prompt'=>'Сообщение автору (необязательно)', 'messageOptional'=>true,
        'submitLabel'=>'Отправить ответ и закрыть', 'emptySubmitLabel'=>'Закрыть без ответа'],
    'reopen'=>['manage'=>true, 'from'=>['closed','accepted'], 'to'=>'in_progress',
        'label'=>'Вернуть в работу', 'event'=>'Возвращено в работу'],
    'reply'=>['manage'=>false, 'from'=>['awaiting_reply'], 'to'=>'answered',
        'label'=>'Написать ответ', 'event'=>'Ответ на уточнение', 'prompt'=>'Ваш ответ',
        'submitLabel'=>'Отправить ответ'],
    'accept'=>['manage'=>false, 'from'=>['review'], 'to'=>'accepted',
        'label'=>'Подтвердить выполнение', 'event'=>'Выполнение подтверждено'],
    'return'=>['manage'=>false, 'from'=>['review'], 'to'=>'rework',
        'label'=>'Написать замечания', 'event'=>'Запрошена доработка', 'prompt'=>'Что нужно доработать?',
        'submitLabel'=>'Отправить на доработку'],
];

function workspace_tickets_can_manage(): bool {
    return in_array('superadmin', workspace_current_role_codes(), true);
}

function workspace_tickets_can_create(): bool {
    return (bool)array_intersect(
        ['manager','directory_senior_manager',...workspace_international_role_codes(),'logist','directory_senior_logist',
            'directory_analytics','superadmin'],
        workspace_current_role_codes()
    );
}

function workspace_tickets_require_manage(): void {
    if (!workspace_tickets_can_manage()) {
        throw new ApiError('forbidden', 'Для этого действия нет доступа.', 403);
    }
}

function workspace_ticket_page(mixed $value): ?string {
    if (!is_string($value) || strlen($value)>256) return null;
    $parts = parse_url($value);
    if (!is_array($parts) || array_diff(array_keys($parts), ['path','query'])) return null;
    $path = $parts['path'] ?? '';
    $rules = match ($path) {
        '/vitrine', '/vitrine/' => [
            'table'=>'/^[a-z][a-z0-9-]{0,30}$/D',
            'tripView'=>'/^(main|terminal-expenses|counterparty-settlements)$/D',
            'catalog'=>'/^[a-z][a-z0-9-]{0,40}$/D',
            'id'=>'/^[1-9][0-9]{0,12}$/D',
            'tariffs'=>'/^1$/D', 'archive'=>'/^(1|all)$/D',
        ],
        '/workspace' => ['section'=>'/^(history|catalogs|reports|activity)$/D'],
        '/analytics' => ['date'=>'/^\d{4}-\d{2}-\d{2}$/D', 'report'=>'/^[a-z][a-z-]{0,30}$/D'],
        '/system/integrations', '/system/diagnostics' => [],
        default => null,
    };
    if ($rules===null) return null;
    parse_str($parts['query'] ?? '', $query);
    $safe = [];
    foreach ($rules as $name=>$pattern) {
        if (is_string($query[$name] ?? null) && preg_match($pattern, $query[$name])) {
            $safe[$name] = $query[$name];
        }
    }
    return rtrim($path, '/').($safe ? '?'.http_build_query($safe) : '');
}

function workspace_ticket_browser(): ?string {
    $agent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);
    foreach (['EdgA'=>'Edge','EdgiOS'=>'Edge','Edg'=>'Edge','OPR'=>'Opera','FxiOS'=>'Firefox',
        'Firefox'=>'Firefox','CriOS'=>'Chrome','Chrome'=>'Chrome','Version'=>'Safari'] as $token=>$name) {
        if (preg_match('~\b'.$token.'/([0-9]{1,4})\b~', $agent, $match)) return $name.' '.$match[1];
    }
    return null;
}

function workspace_ticket_context(mixed $input, int $authorId): array {
    $input = is_array($input) ? $input : [];
    $age = $input['captureAgeSeconds'] ?? 0;
    $captured = time() - (is_int($age) ? min(604800, max(0, $age)) : 0);
    $context = ['page'=>workspace_ticket_page($input['page'] ?? null), 'pages'=>[], 'errors'=>[],
        'capturedAt'=>gmdate('Y-m-d H:i:s', $captured)];
    $pages = is_array($input['pages'] ?? null) ? $input['pages'] : [];
    foreach (array_slice($pages, -8) as $entry) {
        if (!is_array($entry)) continue;
        $page = workspace_ticket_page($entry['page'] ?? null);
        $age = $entry['ageSeconds'] ?? null;
        if ($page!==null && is_int($age) && $age>=0 && $age<=1800) {
            $context['pages'][] = ['page'=>$page,'ageSeconds'=>$age];
        }
    }
    $errors = is_array($input['errors'] ?? null) ? $input['errors'] : [];
    foreach (array_slice($errors, -5) as $entry) {
        if (!is_array($entry)) continue;
        $kind = $entry['kind'] ?? null;
        $age = $entry['ageSeconds'] ?? null;
        if (in_array($kind, ['notice','script','promise','offline'], true)
            && is_int($age) && $age>=0 && $age<=1800) {
            $context['errors'][] = ['kind'=>$kind,'ageSeconds'=>$age];
        }
    }
    $row = $input['row'] ?? null;
    $column = $input['column'] ?? null;
    if (is_int($row) && $row>0 && $row<=2147483647) $context['row'] = $row;
    if (is_string($column) && preg_match('/^[A-Z]{1,3}$/D', $column)) $context['column'] = $column;
    if (in_array($input['theme'] ?? null, ['light','night'], true)) $context['theme'] = $input['theme'];
    $width = $input['width'] ?? null;
    $height = $input['height'] ?? null;
    if (is_int($width) && is_int($height) && $width>0 && $width<=10000 && $height>0 && $height<=10000) {
        $context['viewport'] = [$width,$height];
    }
    $context['browser'] = workspace_ticket_browser();
    $marker = @file_get_contents(dirname(__DIR__).'/public/assets/deployment-version.json', false, null, 0, 1024);
    $commit = $marker===false ? null : (json_decode($marker, true)['commit'] ?? null);
    $context['version'] = is_string($commit) && preg_match('/^[a-f0-9]{40}$/D', $commit) ? $commit : APP_MARKER;
    $context['audit'] = wquery(
        'SELECT h.id,h.created_at,h.action,h.category,h.row_num,h.field_key,h.column_label,t.slug AS table_slug
         FROM change_history h LEFT JOIN table_definitions t ON t.id=h.table_id
         WHERE h.actor_id=? AND h.created_at>=? AND h.created_at<?
         ORDER BY h.id DESC LIMIT 12',
        [$authorId,gmdate('Y-m-d H:i:s', $captured-1800),gmdate('Y-m-d H:i:s', $captured+1)]
    )->fetchAll();
    return $context;
}

function workspace_ticket_id(mixed $value): int {
    $id = is_int($value) || is_string($value)
        ? filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
    if ($id===false) throw new ApiError('invalid_ticket', 'Некорректный номер тикета.');
    return $id;
}

function workspace_ticket_detail_path(int $id): string {
    return '/workspace?section=tickets&ticket='.$id;
}

function workspace_tickets_require_create(): void {
    if (!workspace_tickets_can_create()) {
        throw new ApiError('forbidden', 'Для этого действия нет доступа.', 403);
    }
}

function workspace_ticket_status_label(string $status, bool $manage = false): string {
    if ($manage && $status==='awaiting_reply') return 'Ждём ответ';
    if ($manage && $status==='answered') return 'Ответ получен';
    if ($manage && $status==='review') return 'Ждём подтверждения';
    return WORKSPACE_TICKET_STATUSES[$status];
}

function workspace_ticket_actions(string $status, bool $manage): array {
    $actions = [];
    foreach (WORKSPACE_TICKET_ACTIONS as $code=>$action) {
        if ($action['manage']===$manage && in_array($status, $action['from'], true)) {
            $actions[] = ['code'=>$code, 'label'=>$action['label'], 'prompt'=>$action['prompt'] ?? null,
                'messageOptional'=>$action['messageOptional'] ?? false, 'submitLabel'=>$action['submitLabel'] ?? null,
                'emptySubmitLabel'=>$action['emptySubmitLabel'] ?? null];
        }
    }
    return $actions;
}

function workspace_ticket_select(int $id, ?int $authorId = null): array {
    $ticket = wquery(
        'SELECT t.*,(SELECT COALESCE(MAX(e.id),0) FROM workspace_ticket_events e WHERE e.ticket_id=t.id) AS revision,
                u.login AS author_login
         FROM workspace_tickets t LEFT JOIN users u ON u.id=t.author_id
         WHERE t.id=?'.($authorId===null ? '' : ' AND t.author_id=?'),
        $authorId===null ? [$id] : [$id,$authorId]
    )->fetch();
    if (!$ticket) throw new ApiError('ticket_missing', 'Тикет не найден.', 404);
    return $ticket;
}

function workspace_ticket_events(array $ticket): array {
    $rows = wquery(
        'SELECT actor_name,action,message,created_at FROM workspace_ticket_events
         WHERE ticket_id=? AND id<=? ORDER BY id', [$ticket['id'],$ticket['revision']]
    )->fetchAll();
    return array_map(static fn(array $row): array => [
        'author'=>$row['actor_name'], 'label'=>WORKSPACE_TICKET_ACTIONS[$row['action']]['event'],
        'message'=>$row['message'], 'time'=>workspace_ticket_time($row['created_at']),
    ], $rows);
}

function workspace_ticket_time(string $value): string {
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
}

function workspace_ticket_counts(int $authorId): array {
    $counts = ['review'=>0, 'awaiting_reply'=>0];
    foreach (wquery(
        "SELECT status,COUNT(*) AS total FROM workspace_tickets
         WHERE author_id=? AND status IN ('review','awaiting_reply') GROUP BY status", [$authorId]
    )->fetchAll() as $row) {
        $counts[$row['status']] = (int)$row['total'];
    }
    return $counts;
}

function workspace_ticket_recent(): never {
    workspace_tickets_require_create();
    $authorId = workspace_current_user()['id'];
    if (isset($_GET['summary'])) json_response(['counts'=>workspace_ticket_counts($authorId)]);
    if (isset($_GET['ticket'])) {
        $ticket = workspace_ticket_select(workspace_ticket_id($_GET['ticket']), $authorId);
        $files = wquery('SELECT position,filename,mime FROM workspace_ticket_files WHERE ticket_id=? ORDER BY position',
            [$ticket['id']])->fetchAll();
        json_response(['id'=>(int)$ticket['id'], 'revision'=>(int)$ticket['revision'],
            'status'=>$ticket['status'], 'label'=>workspace_ticket_status_label($ticket['status']),
            'description'=>$ticket['description'],
            'actions'=>workspace_ticket_actions($ticket['status'], false), 'events'=>workspace_ticket_events($ticket),
            'files'=>array_map(static fn(array $file): array => ['name'=>$file['filename'],
                'url'=>app_url_path('/api/workspace/ticket-file?'.http_build_query([
                    'ticket'=>$ticket['id'], 'position'=>$file['position'],
                    ...(!str_starts_with($file['mime'], 'image/') ? ['download'=>1] : []),
                ]))], $files),
        ]);
    }
    $args = [$authorId];
    $where = '';
    if (isset($_GET['before'])) {
        $where = ' WHERE (pending,id)<(?,?)';
        $args[] = ($_GET['pending'] ?? null)==='1' ? 1 : 0;
        $args[] = workspace_ticket_id($_GET['before']);
    }
    $rows = wquery(
        "SELECT * FROM (
            SELECT id,status,LEFT(description,120) AS preview,status IN ('review','awaiting_reply') AS pending
            FROM workspace_tickets WHERE author_id=?
         ) AS my_tickets".$where.' ORDER BY pending DESC,id DESC LIMIT 6', $args
    )->fetchAll();
    $more = count($rows)>5;
    if ($more) array_pop($rows);
    $tickets = array_map(static fn(array $row): array => [
        'id'=>(int)$row['id'], 'status'=>$row['status'], 'label'=>workspace_ticket_status_label($row['status']),
        'preview'=>$row['preview']!=='' ? $row['preview'] : 'Файлы к тикету',
    ], $rows);
    $last = end($rows);
    json_response(['tickets'=>$tickets,'nextCursor'=>$more ? ['id'=>(int)$last['id'],'pending'=>(int)$last['pending']] : null,
        'counts'=>workspace_ticket_counts($authorId)]);
}

function workspace_ticket_create(array $body, bool $multipart): never {
    workspace_tickets_require_create();
    $author = workspace_current_user();
    $description = is_string($body['description'] ?? null) ? trim($body['description']) : '';
    if (mb_strlen($description)>4000) {
        throw new ApiError('invalid_description', 'Описание должно быть не длиннее 4000 символов.');
    }
    $key = $body['key'] ?? null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new ApiError('invalid_request_key', 'Обновите страницу и повторите отправку.');
    }
    $files = $multipart ? workspace_ticket_uploaded_files() : [];
    if ($multipart && ($body['fileCount'] ?? null)!==count($files)) {
        throw new ApiError('invalid_attachments', 'Получены не все файлы. Повторите отправку.');
    }
    if (!preg_match('/\S/u', $description) && !$files) {
        throw new ApiError('invalid_description', 'Введите описание или прикрепите файл.');
    }
    $args = [$author['id'], $key];
    $receipt = 'SELECT id,description FROM workspace_tickets WHERE author_id=? AND request_key=?';
    $ticket = wquery($receipt, $args)->fetch();
    if (!$ticket) {
        $context = workspace_ticket_context($body['context'] ?? null, $author['id']);
        $db = workspace_db();
        $db->beginTransaction();
        try {
            $insert = wquery('INSERT INTO workspace_tickets (author_id,request_key,author_name,description,context)
                              VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',
                [...$args,$author['name'],$description,wjson($context)]);
            $ticket = wquery($receipt.' FOR UPDATE', $args)->fetch();
            if ($insert->rowCount()===1) {
                foreach ($files as $index=>$file) {
                    $query = $db->prepare(
                        'INSERT INTO workspace_ticket_files (ticket_id,position,filename,mime,sha256,contents) VALUES (?,?,?,?,?,?)'
                    );
                    $query->bindValue(1, (int)$ticket['id'], PDO::PARAM_INT);
                    $query->bindValue(2, $index+1, PDO::PARAM_INT);
                    $query->bindValue(3, $file['filename']);
                    $query->bindValue(4, $file['mime']);
                    $query->bindValue(5, $file['sha256']);
                    $query->bindValue(6, $file['contents'], PDO::PARAM_LOB);
                    $query->execute();
                }
                workspace_ticket_max_enqueue((int)$ticket['id']);
            }
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
    $savedFiles = wquery('SELECT sha256 FROM workspace_ticket_files WHERE ticket_id=? ORDER BY position', [(int)$ticket['id']])
        ->fetchAll(PDO::FETCH_COLUMN);
    if ($ticket['description']!==$description || $savedFiles!==array_column($files, 'sha256')) {
        throw new ApiError('request_conflict', 'Текст или файлы изменились. Повторите отправку.', 409);
    }
    json_response(['id'=>(int)$ticket['id']]);
}

function workspace_ticket_transition(array $body): never {
    $id = workspace_ticket_id($body['id'] ?? null);
    $code = $body['operation'] ?? null;
    $action = is_string($code) ? (WORKSPACE_TICKET_ACTIONS[$code] ?? null) : null;
    $revision = $body['revision'] ?? null;
    $key = $body['key'] ?? null;
    if (!$action || !is_int($revision) || $revision<0 || !is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new ApiError('invalid_ticket_action', 'Некорректное действие с тикетом.');
    }
    if ($action['manage']) workspace_tickets_require_manage();
    else workspace_tickets_require_create();
    $actor = workspace_current_user();
    $message = is_string($body['message'] ?? null) ? trim($body['message']) : '';
    if (!isset($action['prompt'])) $message = '';
    elseif (mb_strlen($message)>4000 || (empty($action['messageOptional']) && !preg_match('/\S/u', $message))) {
        throw new ApiError('invalid_ticket_message', 'Введите текст до 4000 символов.');
    }

    $db = workspace_db();
    $db->beginTransaction();
    try {
        // The ticket row serializes all changes, including retries and repeated review cycles.
        $authorId = $action['manage'] ? null : $actor['id'];
        $locked = wquery('SELECT id FROM workspace_tickets WHERE id=?'.($authorId===null ? '' : ' AND author_id=?').' FOR UPDATE',
            $authorId===null ? [$id] : [$id,$authorId])->fetchColumn();
        if ($locked===false) throw new ApiError('ticket_missing', 'Тикет не найден.', 404);
        $ticket = workspace_ticket_select($id, $authorId);
        $receipt = wquery('SELECT actor_id,action,message FROM workspace_ticket_events WHERE ticket_id=? AND request_key=?',
            [$id,$key])->fetch();
        if ($receipt) {
            if ((int)$receipt['actor_id']!==(int)$actor['id'] || $receipt['action']!==$code || $receipt['message']!==$message) {
                throw new ApiError('request_conflict', 'Текст изменился. Повторите отправку.', 409);
            }
        } else {
            if ((int)$ticket['revision']!==$revision || !in_array($ticket['status'], $action['from'], true)) {
                throw new ApiError('ticket_changed', 'Тикет изменился. Откройте его заново. Черновик сохранён.', 409);
            }
            wquery('INSERT INTO workspace_ticket_events (ticket_id,request_key,actor_id,actor_name,action,message)
                    VALUES (?,?,?,?,?,?)', [$id,$key,$actor['id'],$actor['name'],$code,$message]);
            wquery('UPDATE workspace_tickets SET status=?,updated_by=?,updated_at=CURRENT_TIMESTAMP(6) WHERE id=?',
                [$action['to'],$actor['id'],$id]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    json_response(['id'=>$id]);
}

function workspace_ticket_endpoint(string $method): never {
    if ($method==='GET') workspace_ticket_recent();
    if ($method!=='POST') throw new ApiError('method', 'Метод не поддерживается.', 405);
    $multipart = str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data;');
    if ($multipart && (int)($_SERVER['CONTENT_LENGTH'] ?? 0)>2000000) {
        throw new ApiError('attachments_too_large', 'Общий размер файлов должен быть не больше 1,8 МБ.', 413);
    }
    $raw = $multipart ? ($_POST['ticket'] ?? null) : file_get_contents('php://input', false, null, 0, 24577);
    if (!is_string($raw)) throw new ApiError('invalid_body', 'Некорректный запрос.');
    if (strlen($raw)>24576) throw new ApiError('invalid_body', 'Запрос слишком большой.', 413);
    $body = json_decode($raw, true, 16);
    if (!is_array($body)) throw new ApiError('invalid_body', 'Некорректный запрос.');
    match ($body['action'] ?? null) {
        'create'=>workspace_ticket_create($body, $multipart),
        'transition'=>workspace_ticket_transition($body),
        default=>throw new ApiError('invalid_ticket_action', 'Некорректное действие с тикетом.'),
    };
}
