<?php

declare(strict_types=1);

const WORKSPACE_TRIP_EXPENSE_MAX_TITLE = '<b>Исключение по минимальной марже (без НДС)</b>';

function workspace_trip_expense_max_field(mixed $value): string {
    $clean=is_scalar($value) ? trim(preg_replace('/\s+/u',' ',(string)$value)??'') : '';
    $label=$clean==='' ? '—' : mb_strimwidth($clean,0,180,'…','UTF-8');
    return htmlspecialchars($label,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}

function workspace_trip_expense_max_amount(?int $minor): string {
    return $minor===null ? '—' : workspace_trip_amount_label($minor).' ₽';
}

function workspace_trip_expense_max_text(string $actor,array $values,?int $minimum): string {
    $day=workspace_trip_display_group($values['F']??null,$values['tripClipboardDay']??null);
    $netIncome=workspace_trip_income_net_minor($values['X']??null);
    $netExpense=workspace_trip_expense_net_minor($values['Y']??null,$values['tripExpenseVatRate']??null);
    $margin=$netIncome===null || $netExpense===null ? null : $netIncome-$netExpense;
    $percent=$margin!==null && $netIncome>0 ? ' ('.number_format($margin/$netIncome*100,1,',',' ').' %)' : '';
    return implode("\n",[
        WORKSPACE_TRIP_EXPENSE_MAX_TITLE,
        'День загрузки · '.(workspace_trip_move_date_valid($day) ? workspace_margin_rule_date_label($day) : '—'),
        'Клиент · <b>'.workspace_trip_expense_max_field($values['B']??null).'</b>',
        'Перевозчик · <b>'.workspace_trip_expense_max_field($values['S']??null).'</b>',
        'Расчетная ММ С · '.workspace_trip_expense_max_amount($minimum),
        'Факт · <b>'.workspace_trip_expense_max_amount($margin).$percent.'</b>',
        'Доход/Расход · '.workspace_trip_expense_max_amount($netIncome).' / '.workspace_trip_expense_max_amount($netExpense),
        'Сотрудник · '.workspace_trip_expense_max_field($actor),
    ]);
}

function workspace_trip_expense_max_enqueue(int $row,string $actor,array $values,?int $minimum): void {
    $text=workspace_trip_expense_max_text($actor,$values,$minimum);
    wquery('INSERT INTO workspace_trip_expense_max_outbox (row_num,actor_name,message_text) VALUES (?,?,?)',
        [$row,$actor,$text]);
}

function workspace_trip_expense_max_has_message_text(): bool {
    static $available=null;
    return $available??=(bool)wquery("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
        AND table_name='workspace_trip_expense_max_outbox' AND column_name='message_text'")->fetchColumn();
}

function workspace_diadoc_rate_max_enqueue(int $row,string $actor,string $message): void {
    if (workspace_trip_expense_max_has_message_text()) {
        wquery('INSERT INTO workspace_trip_expense_max_outbox (row_num,actor_name,message_text) VALUES (?,?,?)',
            [$row,$actor,$message]);
    } else {
        wquery('INSERT INTO workspace_trip_expense_max_outbox (row_num,actor_name) VALUES (?,?)',[$row,$actor]);
    }
    wquery('INSERT INTO diadoc_invoice_rate_max_texts (notification_id,message_text) VALUES (?,?)',
        [(int)workspace_db()->lastInsertId(),$message]);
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
        $custom=(bool)wquery("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name='diadoc_invoice_rate_max_texts'")->fetchColumn();
        $existingText=workspace_trip_expense_max_has_message_text();
        $textColumn=match (true) {
            $custom && $existingText=>',COALESCE(t.message_text,o.message_text) AS message_text',
            $custom=>',t.message_text',
            $existingText=>',o.message_text',
            default=>'',
        };
        $pending=wquery('SELECT o.id,o.row_num,o.actor_name,o.attempts'.$textColumn.
            ' FROM workspace_trip_expense_max_outbox o'.
            ($custom ? ' LEFT JOIN diadoc_invoice_rate_max_texts t ON t.notification_id=o.id' : '').
            ' WHERE o.sent_at IS NULL AND o.next_attempt_at<=UTC_TIMESTAMP(6)
            ORDER BY o.next_attempt_at,o.id LIMIT 10')->fetchAll();
        foreach ($pending as $index=>$notification) {
            if ($index>0) usleep(600000);
            $id=(int)$notification['id'];
            $number=(int)$notification['row_num'];
            $actor=$notification['actor_name'];
            $text=$notification['message_text']??"Сохранён расход с маржой ниже минимума.\nАвтовывоз, строка $number. Автор: $actor.";
            try {
                $format=str_starts_with($text,WORKSPACE_TRIP_EXPENSE_MAX_TITLE."\n") ? 'html' : null;
                $messageId=integration_max_send_message($token,$chatId,$text,true,$transport,format:$format);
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
