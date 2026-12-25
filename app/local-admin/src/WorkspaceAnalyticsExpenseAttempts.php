<?php
declare(strict_types=1);

const WORKSPACE_ANALYTICS_EXPENSE_ATTEMPT_HEADERS=['Рейс','Загрузка','Клиент','Перевозчик','Сотрудник',
    'Попыток','Попытка, МСК','Посл. ввод','Расход'];
const WORKSPACE_ANALYTICS_EXPENSE_ATTEMPT_COLUMNS=['c0','c1','c2','c8','c3','c4','c5','c6','c7'];

function workspace_analytics_expense_attempt_counts(array $tripIds,string $today): array {
    if (!$tripIds) return [0,0];
    $start=(new DateTimeImmutable($today,workspace_activity_moscow()))->setTimezone(new DateTimeZone('UTC'));
    $marks=implode(',',array_fill(0,count($tripIds),'?'));
    $counts=wquery("SELECT COUNT(*) AS total,
        COUNT(CASE WHEN created_at >= ? AND created_at < ? THEN 1 END) AS today
        FROM workspace_trip_expense_attempts WHERE record_id IN ($marks)",
        [$start->format('Y-m-d H:i:s'),$start->modify('+1 day')->format('Y-m-d H:i:s'),...$tripIds])->fetch();
    return [(int)$counts['total'],(int)$counts['today']];
}

function workspace_analytics_expense_attempt_detail(array $table,array $trip,int $actor,string $today): array {
    $attempts=wquery('SELECT actor_name,expense_minor,created_at FROM workspace_trip_expense_attempts
        WHERE record_id=? AND actor_id=? ORDER BY created_at DESC,id DESC',[$trip['id'],$actor])->fetchAll();
    if (!$attempts) throw new ApiError('analytics_expense_attempt','Попытки для этого рейса не найдены.',404);
    $rows=[];
    foreach ($attempts as $attempt) {
        $at=workspace_analytics_event_time($attempt['created_at']);
        $label=$at->format('d.m.Y H:i:s');
        $rows[]=[$at->format('Y-m-d')===$today ? ['text'=>$label,'today'=>true] : $label,
            $attempt['actor_name'],workspace_analytics_money((int)$attempt['expense_minor'])];
    }
    $savedExpense=workspace_trip_amount_minor($trip['values']['Y']??null);
    $last=$savedExpense===null ? false : wquery("SELECT actor_name,created_at,after_value FROM change_history
        WHERE table_id=? AND record_id=? AND field_key='Y' AND category='cell'
        AND NOT (before_value <=> after_value) ORDER BY id DESC LIMIT 1",[$table['id'],$trip['id']])->fetch();
    $savedEdit=$last && workspace_trip_amount_minor(json_decode($last['after_value']??'null',true))===$savedExpense ? $last : null;
    $detail=workspace_analytics_table('Подбор ставки · рейс №'.$trip['row'],
        ['Время попытки, МСК','Сотрудник','Введённый расход с НДС'],$rows,
        'Суммы, которые отклонило правило минимальной маржи.',[2],['Итого · попыток: '.count($rows)]);
    $detail['appendix']=workspace_analytics_table('Расход по рейсу',
        ['Рейс','Расход сейчас с НДС','Кем сохранён','Время сохранения, МСК'],[[
            workspace_analytics_trip_link($trip),workspace_analytics_money($savedExpense),$savedEdit['actor_name']??null,
            $savedEdit ? workspace_analytics_event_time($savedEdit['created_at'])->format('d.m.Y H:i:s') : null,
        ]],'',[1],['Итого · рейсов: 1',workspace_analytics_money($savedExpense)]);
    return $detail;
}

function workspace_analytics_expense_attempts(array $table,array $trips,?string $selection,string $today,
    bool $weekly=true): array {
    $byId=array_column($trips,null,'id');
    if ($selection!==null) {
        if (!preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',$selection,$parts) || !isset($byId[$parts[1]])) {
            throw new ApiError('analytics_expense_attempt','Рейс не найден в выбранном периоде.',404);
        }
        return workspace_analytics_expense_attempt_detail($table,$byId[$parts[1]],(int)$parts[2],$today);
    }
    $attempts=$groups=$affected=[];
    if ($byId) {
        $marks=implode(',',array_fill(0,count($byId),'?'));
        $attempts=wquery("SELECT record_id,actor_id,actor_name,expense_minor,created_at
            FROM workspace_trip_expense_attempts WHERE record_id IN ($marks) ORDER BY created_at DESC,id DESC",array_keys($byId));
    }
    $count=$todayCount=0;
    foreach ($attempts as $attempt) {
        $id=$attempt['record_id'];
        $key=$id.':'.$attempt['actor_id'];
        $at=workspace_analytics_event_time($attempt['created_at']);
        $groups[$key]??=['trip'=>$byId[$id],'actor'=>$attempt['actor_name'],'lastExpense'=>(int)$attempt['expense_minor'],
            'lastAttempt'=>$at,'count'=>0];
        ++$groups[$key]['count'];
        ++$count;
        if ($at->format('Y-m-d')===$today) ++$todayCount;
        $affected[$id]=true;
    }
    $rows=[];
    foreach ($groups as $key=>$group) {
        $trip=$group['trip'];
        $link=workspace_analytics_drill('№'.$trip['row'],['primary'=>$key]);
        if ($group['lastAttempt']->format('Y-m-d')===$today) $link['today']=true;
        $rows[]=[$link,workspace_analytics_date($trip['date']),$trip['values']['B']??null,$trip['values']['S']??null,
            $group['actor'],$group['count'],
            $group['lastAttempt']->format('d.m.Y H:i:s'),
            workspace_analytics_money($group['lastExpense']),workspace_analytics_money(workspace_trip_amount_minor($trip['values']['Y']??null))];
    }
    return workspace_analytics_table('Подбор ставки',
        WORKSPACE_ANALYTICS_EXPENSE_ATTEMPT_HEADERS,$rows,
        ($weekly ? 'Отклонённые ставки по рейсам выбранной недели.' : 'Отклонённые ставки по рейсам выбранного периода.')
            .' Суммы ввода и сохранённый расход показаны с НДС. Сверху последние попытки сохранить расход.',
        [5,7,8],['Итого · рейсов: '.count($affected),'','','','',$count],sortByClient:false)
        +['columnKeys'=>WORKSPACE_ANALYTICS_EXPENSE_ATTEMPT_COLUMNS,'expenseAttemptCounts'=>[$count,$todayCount]];
}
