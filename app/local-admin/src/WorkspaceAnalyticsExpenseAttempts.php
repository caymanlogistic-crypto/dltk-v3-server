<?php
declare(strict_types=1);

function workspace_analytics_expense_attempt_time(string $utc): string {
    return (new DateTimeImmutable($utc,new DateTimeZone('UTC')))
        ->setTimezone(workspace_activity_moscow())->format('d.m.Y H:i:s');
}

function workspace_analytics_expense_attempt_count(array $tripIds): int {
    if (!$tripIds) return 0;
    $marks=implode(',',array_fill(0,count($tripIds),'?'));
    return (int)wquery("SELECT COUNT(*) FROM workspace_trip_expense_attempts WHERE record_id IN ($marks)",$tripIds)
        ->fetchColumn();
}

function workspace_analytics_expense_attempt_detail(array $table,array $trip,int $actor): array {
    $attempts=wquery('SELECT actor_name,expense_minor,created_at FROM workspace_trip_expense_attempts
        WHERE record_id=? AND actor_id=? ORDER BY id DESC',[$trip['id'],$actor])->fetchAll();
    if (!$attempts) throw new ApiError('analytics_expense_attempt','Попытки для этого рейса не найдены.',404);
    $rows=[];
    foreach ($attempts as $attempt) {
        $rows[]=[workspace_analytics_expense_attempt_time($attempt['created_at']),$attempt['actor_name'],
            workspace_analytics_money((int)$attempt['expense_minor'])];
    }
    $savedExpense=$trip['amounts']['Y'];
    $last=$savedExpense===null ? false : wquery("SELECT actor_name,created_at,after_value FROM change_history
        WHERE table_id=? AND record_id=? AND field_key='Y' AND category='cell'
        AND NOT (before_value <=> after_value) ORDER BY id DESC LIMIT 1",[$table['id'],$trip['id']])->fetch();
    $savedEdit=$last && workspace_trip_amount_minor(json_decode($last['after_value']??'null',true))===$savedExpense ? $last : null;
    $detail=workspace_analytics_table('Подбор ставки · рейс №'.$trip['row'],
        ['Время попытки, МСК','Сотрудник','Введённый расход'],$rows,
        'Суммы, которые отклонило правило минимальной маржи.',[2],['Итого · попыток: '.count($rows)]);
    $detail['appendix']=workspace_analytics_table('Расход по рейсу',
        ['Рейс','Расход сейчас','Кем сохранён','Время сохранения, МСК'],[[
            workspace_analytics_trip_link($trip),workspace_analytics_money($savedExpense),$savedEdit['actor_name']??null,
            $savedEdit ? workspace_analytics_expense_attempt_time($savedEdit['created_at']) : null,
        ]],'',[1],['Итого · рейсов: 1',workspace_analytics_money($savedExpense)]);
    return $detail;
}

function workspace_analytics_expense_attempts(array $table,array $trips,?string $selection): array {
    $byId=array_column($trips,null,'id');
    if ($selection!==null) {
        if (!preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',$selection,$parts) || !isset($byId[$parts[1]])) {
            throw new ApiError('analytics_expense_attempt','Рейс не найден в выбранной неделе.',404);
        }
        return workspace_analytics_expense_attempt_detail($table,$byId[$parts[1]],(int)$parts[2]);
    }
    $attempts=$groups=$affected=[];
    if ($byId) {
        $marks=implode(',',array_fill(0,count($byId),'?'));
        $attempts=wquery("SELECT record_id,actor_id,actor_name,expense_minor
            FROM workspace_trip_expense_attempts WHERE record_id IN ($marks) ORDER BY id DESC",array_keys($byId));
    }
    $count=0;
    foreach ($attempts as $attempt) {
        $id=$attempt['record_id'];
        $key=$id.':'.$attempt['actor_id'];
        $groups[$key]??=['trip'=>$byId[$id],'actor'=>$attempt['actor_name'],'lastExpense'=>(int)$attempt['expense_minor'],'count'=>0];
        ++$groups[$key]['count'];
        ++$count;
        $affected[$id]=true;
    }
    $rows=[];
    foreach ($groups as $key=>$group) {
        $trip=$group['trip'];
        $rows[]=[workspace_analytics_drill('№'.$trip['row'],['primary'=>$key]),workspace_analytics_date($trip['date']),
            $trip['values']['B']??null,$group['actor'],$group['count'],workspace_analytics_money($group['lastExpense']),
            workspace_analytics_money($trip['amounts']['Y'])];
    }
    return workspace_analytics_table('Подбор ставки',
        ['Рейс','День загрузки','Клиент','Сотрудник','Попыток','Последний ввод','Расход сейчас'],$rows,
        'Попытки сохранить расход Y по рейсам выбранной недели. В таблицу входят отклонения по минимальной марже.',
        [4,5,6],['Итого · рейсов: '.count($affected),'','','',$count])+['expenseAttemptCount'=>$count];
}
