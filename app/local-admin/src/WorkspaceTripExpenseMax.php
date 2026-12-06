<?php

declare(strict_types=1);

function workspace_trip_expense_max_enqueue(int $row,string $actor): void {
    wquery('INSERT INTO workspace_trip_expense_max_outbox (row_num,actor_name) VALUES (?,?)',[$row,$actor]);
}

function workspace_trip_expense_max_run(?callable $transport=null): array {
    $config=runtime_config();
    $destination=$config['TICKETS_MAX_CHAT_ID']??'';
    $counts=['sent'=>0,'failed'=>0];
    if ($destination==='') return $counts;
    $chatId=filter_var($destination,FILTER_VALIDATE_INT);
    if ($chatId===false || $chatId===0) throw new RuntimeException('Invalid MAX ticket chat ID.');

    require_once __DIR__.'/Integrations.php';
    try {
        $token=integrations_enabled_keys('max')['token']??'';
    } catch (IntegrationServiceError $error) {
        if ($error->kind==='disabled') return $counts;
        throw $error;
    }
    if ($token==='') throw new RuntimeException('MAX expense delivery requires a bot token.');

    $lock=fopen(private_dir().'/trip-expense-max-outbox.lock','c+b');
    if ($lock===false) throw new RuntimeException('Cannot open the MAX expense delivery lock.');
    try {
        if (!flock($lock,LOCK_EX|LOCK_NB,$wouldBlock)) {
            if ($wouldBlock) return $counts;
            throw new RuntimeException('Cannot lock the MAX expense delivery queue.');
        }
        $pending=wquery('SELECT id,row_num,actor_name,attempts FROM workspace_trip_expense_max_outbox
            WHERE sent_at IS NULL AND next_attempt_at<=UTC_TIMESTAMP(6)
            ORDER BY next_attempt_at,id LIMIT 10')->fetchAll();
        foreach ($pending as $index=>$notification) {
            if ($index>0) usleep(600000);
            $id=(int)$notification['id'];
            $number=(int)$notification['row_num'];
            $actor=$notification['actor_name'];
            $text="Сохранён расход с маржой ниже минимума.\nАвтовывоз, строка $number. Автор: $actor.";
            try {
                $messageId=integration_max_send_message($token,$chatId,$text,true,$transport);
            } catch (IntegrationServiceError $error) {
                $delay=30*(2 ** min(7,(int)$notification['attempts']));
                wquery('UPDATE workspace_trip_expense_max_outbox SET attempts=attempts+1,
                    next_attempt_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND),last_error=? WHERE id=?',
                    [$delay,$error->kind,$id]);
                $counts['failed']++;
                break;
            }
            wquery('UPDATE workspace_trip_expense_max_outbox SET attempts=attempts+1,sent_at=UTC_TIMESTAMP(6),
                    message_id=?,last_error=NULL WHERE id=?',[$messageId,$id]);
            $counts['sent']++;
        }
    } finally {
        fclose($lock);
    }
    return $counts;
}
