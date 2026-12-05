<?php
declare(strict_types=1);

function workspace_ticket_max_enqueue(int $ticketId): void {
    if ((runtime_config()['TICKETS_MAX_CHAT_ID']??'')==='') return;
    wquery('INSERT INTO workspace_ticket_max_outbox (ticket_id) VALUES (?)', [$ticketId]);
}

function workspace_ticket_max_message(int $id, string $description, string $url): array {
    $body = $description!=='' ? $description : 'Файлы к тикету';
    $text = "Новый тикет ЛК ДЛТК №{$id}\n\n{$body}\n\n{$url}";
    if (mb_strlen($text, 'UTF-8')<=4000) return ['text'=>$text,'attachments'=>[]];

    return ['text'=>$body,'attachments'=>[[
        'type'=>'inline_keyboard',
        'payload'=>['buttons'=>[[['type'=>'link','text'=>"Тикет ЛК №{$id}",'url'=>$url]]]],
    ]]];
}

function workspace_ticket_max_run(?callable $transport=null): array {
    $config = runtime_config();
    $destination = $config['TICKETS_MAX_CHAT_ID']??'';
    $counts = ['sent'=>0,'failed'=>0];
    if ($destination==='') return $counts;
    $chatId = filter_var($destination, FILTER_VALIDATE_INT);
    if ($chatId===false || $chatId===0) throw new RuntimeException('Invalid MAX ticket chat ID.');

    require_once __DIR__.'/Integrations.php';
    try {
        $token = integrations_enabled_keys('max')['token']??'';
    } catch (IntegrationServiceError $error) {
        if ($error->kind==='disabled') return $counts;
        throw $error;
    }
    if ($token==='') throw new RuntimeException('MAX ticket delivery requires a bot token.');

    $lock = fopen(private_dir().'/ticket-max-outbox.lock', 'c+b');
    if ($lock===false) throw new RuntimeException('Cannot open the MAX ticket delivery lock.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            if ($wouldBlock) return $counts;
            throw new RuntimeException('Cannot lock the MAX ticket delivery queue.');
        }
        $pending = wquery('SELECT o.ticket_id,o.attempts,t.description FROM workspace_ticket_max_outbox o
                          JOIN workspace_tickets t ON t.id=o.ticket_id
                          WHERE o.sent_at IS NULL AND o.next_attempt_at<=UTC_TIMESTAMP(6)
                          ORDER BY o.next_attempt_at,o.ticket_id LIMIT 10')->fetchAll();
        foreach ($pending as $index=>$notification) {
            if ($index>0) usleep(600000);
            $id = (int)$notification['ticket_id'];
            $url = configured_origin($config['APP_URL']).app_url_path(workspace_ticket_detail_path($id));
            $message = workspace_ticket_max_message($id, $notification['description'], $url);
            try {
                $messageId = integration_max_send_message($token, $chatId, $message['text'], true, $transport, $message['attachments']);
            } catch (IntegrationServiceError $error) {
                $delay = 30 * (2 ** min(7, (int)$notification['attempts']));
                wquery('UPDATE workspace_ticket_max_outbox SET attempts=attempts+1,
                        next_attempt_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND),last_error=? WHERE ticket_id=?',
                    [$delay,$error->kind,$id]);
                $counts['failed']++;
                break;
            }
            wquery('UPDATE workspace_ticket_max_outbox SET attempts=attempts+1,sent_at=UTC_TIMESTAMP(6),
                    message_id=?,last_error=NULL WHERE ticket_id=?', [$messageId,$id]);
            $counts['sent']++;
        }
    } finally {
        fclose($lock);
    }
    return $counts;
}
