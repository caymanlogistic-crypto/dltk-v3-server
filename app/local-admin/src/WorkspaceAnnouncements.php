<?php
declare(strict_types=1);

const WORKSPACE_ANNOUNCEMENT_GROUPS = [
    'managers'=>['manager','directory_senior_manager'],
    'logists'=>['logist','directory_senior_logist'],
    'dispatchers'=>['dispatcher'],
];
const WORKSPACE_ANNOUNCEMENT_TONES = ['info','warning','danger','success'];
const WORKSPACE_ANNOUNCEMENT_PAGE_SIZE = 30;

function workspace_announcement_audience(mixed $value): array {
    $choices=['all', ...array_keys(WORKSPACE_ANNOUNCEMENT_GROUPS)];
    if (!is_array($value) || !$value || !array_is_list($value) || array_filter($value,
        static fn($key)=>!is_string($key) || !in_array($key,$choices,true))) {
        throw new ApiError('announcement_audience','Выберите получателей.');
    }
    return in_array('all',$value,true) ? ['all'] : array_values(array_intersect($choices,$value));
}

function workspace_announcement_recipients(array $audience): array {
    $sql='SELECT u.id,u.name FROM users u WHERE u.active=1 AND NOT '.WORKSPACE_EMPLOYEE_ACCESS_PAUSED_SQL;
    $args=[];
    if ($audience!==['all']) {
        $args=array_merge(...array_map(static fn($group)=>WORKSPACE_ANNOUNCEMENT_GROUPS[$group],$audience));
        $parameters=implode(',',array_fill(0,count($args),'?'));
        $sql.=" AND EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id
            WHERE ur.user_id=u.id AND r.code IN ($parameters))";
    }
    return array_map(static fn($row)=>['id'=>(int)$row['id'],'name'=>$row['name']],
        wquery($sql.' ORDER BY u.id',$args)->fetchAll());
}

function workspace_announcement_time(mixed $value): ?string {
    if ($value===null) return null;
    $zone=new DateTimeZone('Europe/Moscow');
    $date=is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$value)
        ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,$zone) : false;
    if (!$date || $date->format('Y-m-d\TH:i')!==$value || (int)$date->format('Y')<1001) {
        throw new ApiError('announcement_schedule','Укажите дату и время отправки по Москве.');
    }
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function workspace_announcement_link(string $href): bool {
    if ($href==='' || preg_match('/[\x00-\x20\\\\]/',$href)) return false;
    if ($href[0]==='/') return !str_starts_with($href,'//');
    $parts=parse_url($href);
    return is_array($parts) && in_array(strtolower($parts['scheme']??''),['http','https'],true)
        && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
}

function workspace_announcement_html_node(Dom\Node $node,int $depth=0): string {
    if ($depth>32) throw new ApiError('announcement_body','Упростите форматирование сообщения.');
    if ($node instanceof Dom\Text) return htmlspecialchars($node->data,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    if (!$node instanceof Dom\Element || $node->namespaceURI!=='http://www.w3.org/1999/xhtml') return '';
    $tag=$node->localName;
    if (in_array($tag,['script','style','template'],true)) return '';
    if ($tag==='br') return '<br>';
    $nested='';
    foreach ($node->childNodes as $child) $nested.=workspace_announcement_html_node($child,$depth+1);
    if ($tag==='b') $tag='strong';
    if ($tag==='a') {
        $href=$node->getAttribute('href')??'';
        return workspace_announcement_link($href)
            ? '<a href="'.htmlspecialchars($href,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">'.$nested.'</a>' : $nested;
    }
    return in_array($tag,['p','div','strong','ul','li'],true) ? "<$tag>$nested</$tag>" : $nested;
}

function workspace_announcement_rich_body(mixed $value): array {
    if (!is_string($value) || strlen($value)>24000) {
        throw new ApiError('announcement_body','Сократите текст или форматирование сообщения.');
    }
    if ($value==='') throw new ApiError('announcement_body','Введите текст сообщения.');
    $document=Dom\HTMLDocument::createFromString($value,LIBXML_NOERROR|LIBXML_COMPACT,'UTF-8');
    $html='';
    foreach ($document->body?->childNodes??[] as $node) $html.=workspace_announcement_html_node($node);
    if ($html==='') throw new ApiError('announcement_body','Введите текст сообщения.');
    $separated=preg_replace('~</(?:p|div|li)>|<br>~',"\n",$html);
    $plain=html_entity_decode(strip_tags($separated),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $text=preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u','',$plain);
    return [$text,$html];
}

function workspace_announcement_payload(array $body): array {
    $title=is_string($body['title']??null) ? trim($body['title']) : '';
    $message=is_string($body['body']??null) ? trim($body['body']) : '';
    $tone=$body['tone']??null;
    $bodyHtml=null;
    if (isset($body['bodyHtml'])) [$message,$bodyHtml]=workspace_announcement_rich_body($body['bodyHtml']);
    if ($title==='' || mb_strlen($title)>120 || preg_match('/[\r\n]/',$title)) {
        throw new ApiError('announcement_title','Введите заголовок длиной до 120 символов.');
    }
    if ($message==='' || mb_strlen($message)>2000) {
        throw new ApiError('announcement_body','Введите текст длиной до 2000 символов.');
    }
    if (!in_array($tone,WORKSPACE_ANNOUNCEMENT_TONES,true)) {
        throw new ApiError('announcement_tone','Выберите цвет уведомления.');
    }
    if (!is_bool($body['requiresAck']??null)) {
        throw new ApiError('announcement_ack','Проверьте настройку подтверждения.');
    }
    return [
        $title,$message,$bodyHtml,$tone,
        workspace_announcement_audience($body['audience']??null),
        (int)$body['requiresAck'],workspace_announcement_time($body['schedule']??null),
    ];
}

function workspace_announcement_revision(array $body): int {
    $revision=$body['revision']??null;
    if (!is_int($revision) || $revision<1) {
        throw new ApiError('announcement_revision','Обновите список рассылок и повторите действие.',409);
    }
    return $revision;
}

function workspace_announcement_id(mixed $value): int {
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id===false) throw new ApiError('announcement_id','Уведомление не найдено.',404);
    return $id;
}

function workspace_announcement_record_lock(int $id,int $actorId,bool $manageAll): array {
    $row=wquery('SELECT revision,cancelled_at,cancelled_by FROM workspace_announcements
        WHERE id=? AND (author_id=? OR ?) FOR UPDATE',[$id,$actorId,(int)$manageAll])->fetch();
    if (!$row) throw new ApiError('announcement_id','Рассылка не найдена.',404);
    return $row;
}

function workspace_announcement_pending_lock(int $id,int $revision,int $actorId,bool $manageAll): void {
    $row=workspace_announcement_record_lock($id,$actorId,$manageAll);
    $future=(int)wquery('SELECT publish_at>UTC_TIMESTAMP(6) FROM workspace_announcements WHERE id=?',[$id])->fetchColumn();
    if (!$future || $row['cancelled_at']!==null || (int)$row['revision']!==$revision) {
        throw new ApiError('announcement_changed','Рассылка изменилась, отменена или уже отправлена. Обновите список.',409);
    }
}

function workspace_announcement_replay(int $actorId,string $requestKey,string $fingerprint): ?array {
    $saved=wquery('SELECT id,request_fingerprint FROM workspace_announcements WHERE author_id=? AND request_key=?',
        [$actorId,$requestKey])->fetch();
    return $saved ? ['id'=>(int)$saved['id'],'replayed'=>true,
        'matches'=>hash_equals($saved['request_fingerprint'],$fingerprint)] : null;
}

function workspace_announcement_save(array $user,array $body,bool $manageAll): array {
    $id=array_key_exists('id',$body) ? workspace_announcement_id($body['id']) : null;
    $requestKey=$body['requestKey']??null;
    if ($id===null && (!is_string($requestKey) || !preg_match('/^[0-9a-f]{32}$/D',$requestKey))) {
        throw new ApiError('announcement_request','Обновите форму и повторите отправку.');
    }
    [$title,$message,$bodyHtml,$tone,$audience,$ack,$schedule]=workspace_announcement_payload($body);
    $recipientIds=$body['recipientIds']??null;
    $fingerprintFields=$bodyHtml===null
        ? [$title,$message,$tone,$audience,$ack,$schedule,$recipientIds]
        : [$title,$message,$bodyHtml,$tone,$audience,$ack,$schedule,$recipientIds];
    $fingerprint=hash('sha256',wjson($fingerprintFields));
    $db=workspace_db();
    $db->beginTransaction();
    try {
        if ($id===null) {
            $saved=workspace_announcement_replay($user['id'],$requestKey,$fingerprint);
            if ($saved!==null) {
                $db->commit();
                return $saved;
            }
        } else {
            workspace_announcement_pending_lock($id,workspace_announcement_revision($body),$user['id'],$manageAll);
        }
        if ($schedule!==null && !(int)wquery('SELECT ? > UTC_TIMESTAMP(6)',[$schedule])->fetchColumn()) {
            throw new ApiError('announcement_schedule','Выберите будущее время отправки по Москве.');
        }
        $recipients=workspace_announcement_recipients($audience);
        if (!$recipients) throw new ApiError('announcement_empty','В выбранных отделах нет получателей.');
        if (array_column($recipients,'id')!==$recipientIds) {
            throw new ApiError('announcement_recipients_changed','Список получателей изменился. Нажмите «Назад» и повторите проверку рассылки.',409);
        }
        $fields=[$title,$message,$bodyHtml,$tone,wjson($audience),$ack,$schedule];
        if ($id===null) {
            try {
                wquery('INSERT INTO workspace_announcements
                    (author_id,author_name,request_key,request_fingerprint,title,body,body_html,tone,audience,requires_ack,publish_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,COALESCE(?,UTC_TIMESTAMP(6)))',
                    [$user['id'],$user['name'],$requestKey,$fingerprint,...$fields]);
            } catch (PDOException $error) {
                if ((int)($error->errorInfo[1]??0)!==1062) throw $error;
                $db->rollBack();
                $saved=workspace_announcement_replay($user['id'],$requestKey,$fingerprint);
                if ($saved===null) throw $error;
                return $saved;
            }
            $id=(int)$db->lastInsertId();
        } else {
            $updated=wquery('UPDATE workspace_announcements
                SET title=?,body=?,body_html=?,tone=?,audience=?,requires_ack=?,publish_at=COALESCE(?,UTC_TIMESTAMP(6)),revision=revision+1
                WHERE id=? AND publish_at>UTC_TIMESTAMP(6)',[...$fields,$id])->rowCount();
            if (!$updated) throw new ApiError('announcement_changed','Время отправки уже наступило.',409);
            wquery('DELETE FROM workspace_announcement_recipients WHERE announcement_id=?',[$id]);
        }
        $insert=$db->prepare('INSERT INTO workspace_announcement_recipients
            (announcement_id,user_id,recipient_name) VALUES (?,?,?)');
        foreach ($recipients as $recipient) $insert->execute([$id,$recipient['id'],$recipient['name']]);
        $db->commit();
        return ['id'=>$id];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function workspace_announcement_cancel(int $actorId,array $body,bool $manageAll): array {
    $id=workspace_announcement_id($body['id']??null);
    $revision=workspace_announcement_revision($body);
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $row=workspace_announcement_record_lock($id,$actorId,$manageAll);
        if ((int)$row['revision']===$revision+1 && (int)$row['cancelled_by']===$actorId) {
            $db->commit();
            return ['id'=>$id];
        }
        $cancelled=wquery('UPDATE workspace_announcements
            SET cancelled_at=UTC_TIMESTAMP(6),cancelled_by=?,revision=revision+1
            WHERE id=? AND revision=? AND cancelled_at IS NULL AND publish_at>UTC_TIMESTAMP(6)',
            [$actorId,$id,$revision])->rowCount();
        if (!$cancelled) throw new ApiError('announcement_changed','Рассылка изменилась или уже отправлена. Обновите список.',409);
        $db->commit();
        return ['id'=>$id];
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function workspace_announcement_mine(int $uid,bool $pending): array {
    $filter=$pending ? 'AND r.dismissed_at IS NULL' : 'AND a.id<?';
    $args=$pending ? [$uid] : [$uid,workspace_announcement_id($_GET['before']??PHP_INT_MAX)];
    $order=$pending ? 'a.publish_at,a.id LIMIT 1' : 'a.id DESC LIMIT '.(WORKSPACE_ANNOUNCEMENT_PAGE_SIZE+1);
    $items=wquery("SELECT a.id,a.title,a.body,a.body_html AS bodyHtml,a.tone,a.author_name AS author,
        a.requires_ack AS requiresAck,a.publish_at AS publishAt,
        r.shown_at AS shownAt,r.dismissed_at AS dismissedAt,r.acknowledged_at AS acknowledgedAt
        FROM workspace_announcement_recipients r JOIN workspace_announcements a ON a.id=r.announcement_id
        WHERE r.user_id=? AND a.cancelled_at IS NULL AND a.publish_at<=UTC_TIMESTAMP(6) $filter
        ORDER BY $order",$args)->fetchAll();
    return $pending ? ['item'=>$items[0]??null] : workspace_announcement_page($items);
}

function workspace_announcement_page(array $items): array {
    $more=count($items)>WORKSPACE_ANNOUNCEMENT_PAGE_SIZE;
    if ($more) array_pop($items);
    return ['items'=>$items,'next'=>$more ? (int)$items[array_key_last($items)]['id'] : null];
}

function workspace_announcement_register(int $actorId,bool $manageAll): array {
    $items=wquery("SELECT a.id,a.title,a.body,a.body_html AS bodyHtml,a.tone,a.author_name AS author,a.audience,a.requires_ack AS requiresAck,
        a.publish_at AS publishAt,a.revision,a.cancelled_at AS cancelledAt,
        a.cancelled_at IS NULL AND a.publish_at>UTC_TIMESTAMP(6) AS scheduled,
        (SELECT COUNT(*) FROM workspace_announcement_recipients r WHERE r.announcement_id=a.id) AS recipients,
        (SELECT COUNT(*) FROM workspace_announcement_recipients r WHERE r.announcement_id=a.id AND r.shown_at IS NOT NULL) AS shown,
        (SELECT COUNT(*) FROM workspace_announcement_recipients r WHERE r.announcement_id=a.id AND r.acknowledged_at IS NOT NULL) AS acknowledged
        FROM workspace_announcements a WHERE (a.author_id=? OR ?) AND a.id<? ORDER BY a.id DESC LIMIT ".(WORKSPACE_ANNOUNCEMENT_PAGE_SIZE+1),
        [$actorId,(int)$manageAll,workspace_announcement_id($_GET['before']??PHP_INT_MAX)])->fetchAll();
    foreach ($items as &$item) $item['audience']=json_decode($item['audience'],true,flags:JSON_THROW_ON_ERROR);
    unset($item);
    return workspace_announcement_page($items);
}

function workspace_announcement_receipts(int $id,int $actorId,bool $manageAll): array {
    if (!wquery('SELECT 1 FROM workspace_announcements WHERE id=? AND (author_id=? OR ?)',
        [$id,$actorId,(int)$manageAll])->fetchColumn()) {
        throw new ApiError('announcement_id','Уведомление не найдено.',404);
    }
    return ['recipients'=>wquery('SELECT recipient_name AS name,shown_at AS shownAt,
        dismissed_at AS dismissedAt,acknowledged_at AS acknowledgedAt
        FROM workspace_announcement_recipients WHERE announcement_id=? ORDER BY recipient_name,user_id',[$id])->fetchAll()];
}

function workspace_announcement_mark(int $uid,array $body,string $action): array {
    $id=workspace_announcement_id($body['id']??null);
    $column=match($action) {
        'shown'=>'shown_at','dismiss'=>'dismissed_at','ack'=>'acknowledged_at',
    };
    $ackGuard=$action==='ack' ? ' AND a.requires_ack=1' : '';
    $allowed="r.user_id=? AND r.announcement_id=? AND a.cancelled_at IS NULL
        AND a.publish_at<=UTC_TIMESTAMP(6)$ackGuard";
    $join='workspace_announcement_recipients r JOIN workspace_announcements a ON a.id=r.announcement_id';
    // The first acknowledgement, dismissal and actual display are separate events.
    $changed=wquery("UPDATE $join SET r.$column=COALESCE(r.$column,UTC_TIMESTAMP(6)) WHERE $allowed",[$uid,$id])->rowCount();
    if (!$changed && !wquery("SELECT 1 FROM $join WHERE $allowed",[$uid,$id])->fetchColumn()) {
        throw new ApiError('announcement_id','Уведомление не найдено.',404);
    }
    return ['id'=>$id];
}

function workspace_announcement_api(string $method): never {
    $user=workspace_current_user();
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    if (!hash_equals(csrf_token(),$_SERVER['HTTP_X_CSRF_TOKEN']??'')) {
        throw new ApiError('csrf','Сеанс ЛК изменился. Обновите страницу.',403);
    }
    $body=$method==='POST' ? wbody() : [];
    $action=$method==='GET' ? ($_GET['view']??'pending') : ($body['action']??null);
    if ($method==='GET' && in_array($action,['pending','mine'],true)) {
        json_response(workspace_announcement_mine($user['id'],$action==='pending'));
    }
    if ($method==='POST' && in_array($action,['shown','dismiss','ack'],true)) {
        json_response(workspace_announcement_mark($user['id'],$body,$action));
    }
    if (!workspace_announcements_can_send()) {
        throw new ApiError('announcement_forbidden','У вас нет права отправлять рассылки.',403);
    }
    $manageAll=in_array('superadmin',workspace_current_role_codes(),true);
    $reply=match ([$method,$action]) {
        ['GET','register']=>workspace_announcement_register($user['id'],$manageAll),
        ['GET','receipts']=>workspace_announcement_receipts(workspace_announcement_id($_GET['id']??null),$user['id'],$manageAll),
        ['POST','recipients']=>['recipients'=>workspace_announcement_recipients(workspace_announcement_audience($body['audience']??null))],
        ['POST','save']=>workspace_announcement_save($user,$body,$manageAll),
        ['POST','cancel']=>workspace_announcement_cancel($user['id'],$body,$manageAll),
        default=>throw new ApiError('announcement_action','Действие не найдено.',404),
    };
    json_response($reply);
}
