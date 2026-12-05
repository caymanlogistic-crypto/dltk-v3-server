<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceTicketFiles.php';
require_once __DIR__.'/WorkspaceTicketMax.php';

const WORKSPACE_TICKET_STATUSES = [
    'new'=>'Новый', 'in_progress'=>'В работе', 'closed'=>'Выполнено',
];
const WORKSPACE_TICKET_STATUS_GROUPS = [
    'new'=>'Красный', 'in_progress'=>'Жёлтый', 'closed'=>'Зелёный',
];

function workspace_tickets_can_manage(): bool {
    return in_array('superadmin', workspace_current_role_codes(), true);
}

function workspace_tickets_can_create(): bool {
    return (bool)array_intersect(['manager','directory_senior_manager','superadmin'], workspace_current_role_codes());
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

function workspace_ticket_recent(): never {
    workspace_tickets_require_create();
    $args = [workspace_current_user()['id']];
    $where = '';
    if (isset($_GET['before'])) {
        $where = ' AND id<?';
        $args[] = workspace_ticket_id($_GET['before']);
    }
    $rows = wquery(
        'SELECT id,status,LEFT(description,120) AS preview FROM workspace_tickets
         WHERE author_id=?'.$where.' ORDER BY id DESC LIMIT 6', $args
    )->fetchAll();
    $more = count($rows)>5;
    if ($more) array_pop($rows);
    $tickets = array_map(static fn(array $row): array => [
        'id'=>(int)$row['id'], 'status'=>$row['status'], 'label'=>WORKSPACE_TICKET_STATUSES[$row['status']],
        'preview'=>$row['preview']!=='' ? $row['preview'] : 'Файлы к тикету',
    ], $rows);
    json_response(['tickets'=>$tickets,'nextCursor'=>$more ? (int)end($rows)['id'] : null]);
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

function workspace_ticket_update(array $body): never {
    workspace_tickets_require_manage();
    $id = workspace_ticket_id($body['id'] ?? null);
    $status = $body['status'] ?? null;
    $expected = $body['expected'] ?? null;
    if (!is_string($status) || !isset(WORKSPACE_TICKET_STATUSES[$status])
        || !is_string($expected) || !isset(WORKSPACE_TICKET_STATUSES[$expected]) || $expected===$status) {
        throw new ApiError('invalid_ticket_status', 'Выберите другой статус тикета.');
    }
    wquery('UPDATE workspace_tickets SET status=?,updated_by=? WHERE id=? AND status=?',
        [$status,workspace_current_user()['id'],$id,$expected]);
    $current = wquery('SELECT status FROM workspace_tickets WHERE id=?', [$id])->fetchColumn();
    if ($current===false) throw new ApiError('ticket_missing', 'Тикет не найден.', 404);
    if ($current!==$status) {
        throw new ApiError('ticket_changed', 'Статус изменился. Обновите страницу и повторите действие.', 409);
    }
    json_response(['id'=>$id,'status'=>$status]);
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
        'update'=>workspace_ticket_update($body),
        default=>throw new ApiError('invalid_ticket_action', 'Некорректное действие с тикетом.'),
    };
}
