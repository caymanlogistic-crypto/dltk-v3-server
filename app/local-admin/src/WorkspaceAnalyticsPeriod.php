<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceMarginRules.php';

const WORKSPACE_ANALYTICS_LAST_DATE='2099-12-31';
const WORKSPACE_ANALYTICS_FIRST_DATE='2000-01-01';

function workspace_analytics_week(DateTimeImmutable $day): array {
    $start=$day->modify('monday this week');
    return [$start,$start->modify('+6 days')];
}

function workspace_analytics_adjacent_weeks(DateTimeImmutable $start): array {
    $previous=$start->modify('-1 week');
    $next=$start->modify('+1 week')->format('Y-m-d');
    return [
        'previous'=>$previous->modify('+6 days')->format('Y-m-d')<WORKSPACE_ANALYTICS_FIRST_DATE
            ? null : max(WORKSPACE_ANALYTICS_FIRST_DATE,$previous->format('Y-m-d')),
        'next'=>$next>WORKSPACE_ANALYTICS_LAST_DATE ? null : $next,
    ];
}

function workspace_analytics_valid_date(mixed $date): bool {
    return is_string($date) && workspace_margin_calendar_date($date)===$date
        && $date>=WORKSPACE_ANALYTICS_FIRST_DATE && $date<=WORKSPACE_ANALYTICS_LAST_DATE;
}

function workspace_analytics_calendar_start(DateTimeImmutable $day,string $period): DateTimeImmutable {
    // Shift on the first of a month to avoid overflow on days 29–31.
    $month=$day->modify('first day of this month');
    $offset=match($period) {
        'quarter'=>((int)$month->format('n')-1)%3,
        'twoMonths'=>1,
        default=>0,
    };
    return $month->modify("-$offset months");
}

function workspace_analytics_period(array $query,DateTimeImmutable $today,?string $initial=null,
    ?string $firstDay=WORKSPACE_ANALYTICS_FIRST_DATE): array {
    $today=$today->setTimezone(workspace_activity_moscow())->setTime(0,0);
    $period=$query['analyticsPeriod']??'week';
    $todayKey=$today->format('Y-m-d');
    $date=$query['date']??($period==='week' && workspace_analytics_valid_date($initial) ? max($todayKey,$initial) : $todayKey);
    if (!workspace_analytics_valid_date($date)) {
        throw new ApiError('analytics_date','Выберите действительную дату отчёта.',422);
    }
    $day=new DateTimeImmutable($date,workspace_activity_moscow());
    $presets=['week'=>$todayKey];
    foreach (['month','twoMonths','quarter'] as $preset) {
        $firstMonth=workspace_analytics_calendar_start($today,$preset)->format('Y-m');
        $presets[$preset]=$firstDay!==null && $firstDay<=$todayKey && substr($firstDay,0,7)<=$firstMonth ? $todayKey : null;
    }
    if ($period==='day') {
        $start=$end=$day;
        $weeks=['previous'=>$firstDay===null || $date<=$firstDay || $date>$todayKey ? null : $day->modify('-1 day')->format('Y-m-d'),
            'next'=>$firstDay===null || $date<$firstDay || $date>=min(WORKSPACE_ANALYTICS_LAST_DATE,$todayKey)
                ? null : $day->modify('+1 day')->format('Y-m-d')];
    } elseif ($period==='week') {
        [$start,$end]=workspace_analytics_week($day);
        // Keep full Monday–Sunday labels and any explicit link. Only the adjacent week
        // needs to overlap at least one available day, including a partial first week.
        $weeks=workspace_analytics_adjacent_weeks($start);
        if ($firstDay===null || $firstDay>$todayKey || $start->format('Y-m-d')<=$firstDay ||
            $start->modify('-1 week')->format('Y-m-d')>$todayKey) $weeks['previous']=null;
        if ($firstDay===null || $firstDay>$todayKey || $end->format('Y-m-d')>=$todayKey ||
            $end->modify('+1 week')->format('Y-m-d')<$firstDay) $weeks['next']=null;
    } elseif ($period==='custom') {
        $to=$query['analyticsTo']??null;
        if (!isset($query['date']) || !workspace_analytics_valid_date($to) || $to<$date) {
            throw new ApiError('analytics_range','Выберите даты начала и окончания в правильном порядке.',422);
        }
        $start=$day;
        $end=new DateTimeImmutable($to,workspace_activity_moscow());
        $length=$start->diff($end)->days+1;
        $previous=$start->modify("-$length days")->format('Y-m-d');
        $nextTo=$end->modify("+$length days")->format('Y-m-d');
        // Do not truncate a shifted selection: both arrows must round-trip with the same length.
        $weeks=['previous'=>null,'previousTo'=>null,'next'=>null,'nextTo'=>null];
        if ($firstDay!==null && $previous>=$firstDay && $date<=$todayKey) {
            $weeks['previous']=$previous;
            $weeks['previousTo']=$start->modify('-1 day')->format('Y-m-d');
        }
        if ($firstDay!==null && $to>=$firstDay && $nextTo<=min(WORKSPACE_ANALYTICS_LAST_DATE,$todayKey)) {
            $weeks['next']=$end->modify('+1 day')->format('Y-m-d');
            $weeks['nextTo']=$nextTo;
        }
    } else {
        $months=match($period) {
            'month'=>1, 'twoMonths'=>2, 'quarter'=>3,
            default=>throw new ApiError('analytics_period','Выберите доступный период отчёта.',422),
        };
        $start=workspace_analytics_calendar_start($day,$period);
        $after=$start->modify("+$months months");
        if ($firstDay===null || $start->format('Y-m')<substr($firstDay,0,7) || $firstDay>$todayKey ||
            $start>$today || ($period==='twoMonths' && $day->format('Y-m')>$today->format('Y-m'))) {
            throw new ApiError('analytics_date','За выбранный период ещё недостаточно данных.',422);
        }
        $date=min(max($date,$firstDay),$todayKey);
        $end=min($today,$after->modify('-1 day'));
        // A two-month window is anchored in its second month.
        $anchor=$period==='twoMonths' ? $start->modify('+1 month') : $start;
        $previous=$anchor->modify("-$months months")->format('Y-m-d');
        $next=$anchor->modify("+$months months")->format('Y-m-d');
        $previousStart=$start->modify("-$months months")->format('Y-m');
        $weeks=['previous'=>$previousStart<substr($firstDay,0,7) ? null : max($firstDay,$previous),
            'next'=>$next>min(WORKSPACE_ANALYTICS_LAST_DATE,$todayKey) ? null : $next];
        $start=max($start,new DateTimeImmutable($firstDay,workspace_activity_moscow()));
    }
    $label='с '.$start->format('d.m.Y').' по '.$end->format('d.m.Y');
    return ['date'=>$date,'analyticsPeriod'=>$period,'from'=>$start->format('Y-m-d'),'to'=>$end->format('Y-m-d'),
        'today'=>$todayKey,'minDate'=>$firstDay,'maxDate'=>$todayKey,'presets'=>$presets,
        'weeks'=>$weeks,'label'=>$label];
}
