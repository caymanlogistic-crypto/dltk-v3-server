<?php
declare(strict_types=1);

const WORKSPACE_TICKET_STATUSES = [
    'new'=>'Новый', 'in_progress'=>'В работе', 'closed'=>'Закрыт',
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

function workspace_ticket_create(array $body): never {
    $author = workspace_current_user();
    if (!workspace_tickets_can_create()) {
        throw new ApiError('forbidden', 'Для этого действия нет доступа.', 403);
    }
    $description = is_string($body['description'] ?? null) ? trim($body['description']) : '';
    if (!preg_match('/\S/u', $description) || mb_strlen($description)>4000) {
        throw new ApiError('invalid_description', 'Введите описание длиной до 4000 символов.');
    }
    $key = $body['key'] ?? null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new ApiError('invalid_request_key', 'Обновите страницу и повторите отправку.');
    }
    $args = [$author['id'], $key];
    $receipt = 'SELECT id,description FROM workspace_tickets WHERE author_id=? AND request_key=?';
    $ticket = wquery($receipt, $args)->fetch();
    if (!$ticket) {
        $context = workspace_ticket_context($body['context'] ?? null, $author['id']);
        // The per-author key also deduplicates concurrent requests after a lost response.
        wquery('INSERT INTO workspace_tickets (author_id,request_key,author_name,description,context)
                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',
            [...$args,$author['name'],$description,wjson($context)]);
        $ticket = wquery($receipt, $args)->fetch();
    }
    if ($ticket['description']!==$description) {
        throw new ApiError('request_conflict', 'Текст изменился. Повторите отправку.', 409);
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
    if ($method!=='POST') throw new ApiError('method', 'Метод не поддерживается.', 405);
    $raw = file_get_contents('php://input', false, null, 0, 24577);
    if ($raw===false || strlen($raw)>24576) throw new ApiError('invalid_body', 'Запрос слишком большой.', 413);
    $body = json_decode($raw, true, 16);
    if (!is_array($body)) throw new ApiError('invalid_body', 'Некорректный запрос.');
    match ($body['action'] ?? null) {
        'create'=>workspace_ticket_create($body),
        'update'=>workspace_ticket_update($body),
        default=>throw new ApiError('invalid_ticket_action', 'Некорректное действие с тикетом.'),
    };
}
