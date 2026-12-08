<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceMarginRules.php';
require_once __DIR__.'/WorkspaceVitrine.php';
require_once __DIR__.'/WorkspaceTableRowActions.php';
require_once __DIR__.'/WorkspaceAnalyticsExpenseAttempts.php';

const WORKSPACE_ANALYTICS_REPORTS = [
    'summary'=>'Сводка',
    'completed'=>'Сдано', 'income'=>'Расчётный доход', 'cost'=>'Прямые расходы', 'margin'=>'Маржа рейсов',
    'activity'=>'Время работы в ЛК', 'clients'=>'Клиенты',
    'carriers'=>'Перевозчики', 'managers'=>'Менеджеры', 'logists'=>'Логисты',
    'logist-transfers'=>'Кто за кого работает', 'terminals'=>'Терминальная экономика',
    'invoices'=>'Сверка счетов', 'incomplete'=>'Неполный расчёт', 'operations'=>'Операции', 'trip'=>'Рейс',
    'exceptions'=>'Исключения по марже', 'expense-attempts'=>'Подбор ставки',
];
const WORKSPACE_ANALYTICS_FIRST_DATE='2000-01-01';
const WORKSPACE_ANALYTICS_LAST_DATE='2099-12-31';

function workspace_analytics_logist_transfers_enabled(): bool {
    return (runtime_config()['OWNER_ANALYTICS_LOGIST_TRANSFERS_ENABLED']??'')==='1';
}

function workspace_analytics_date(string $value): string {
    return implode('.',array_reverse(explode('-',$value)));
}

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
function workspace_analytics_status(?string $projected,?string $stored,bool $edited): ?string {
    if (!$edited && !workspace_trip_delivered_name($projected??'') && workspace_trip_delivered_name($stored??'')) {
        return 'Сдан · исходный статус';
    }
    return $projected;
}

function workspace_analytics_money(?int $minor): ?string {
    return $minor===null ? null : workspace_trip_amount_label($minor).' ₽';
}

function workspace_analytics_rate(int $margin,int $income): ?string {
    return $income===0 ? null : number_format($margin/$income*100,1,',',' ').' %';
}

function workspace_analytics_real_trip_sql(): string {
    return "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.V')),'') NOT LIKE 'QAVYVOZ261203%'";
}

function workspace_analytics_loading_group(array $record): ?string {
    if ($record['blank_values']!==null && !(bool)$record['has_reference']) {
        $values=json_decode($record['blank_values'],true,flags:JSON_THROW_ON_ERROR);
        unset($values['F']);
        if (!workspace_trip_values_have_content($values)) return null;
    }
    $day=workspace_trip_record_group($record);
    return workspace_trip_move_date_valid($day) ? $day : null;
}

function workspace_analytics_trip_source(array $table,string $from,string $to,?int $recordId=null): array {
    workspace_require('field','F','view',$table['id']);
    $activeVisible=workspace_active_row_visible();
    $archiveVisible=workspace_archive_row_visible();
    $realTrip=workspace_analytics_real_trip_sql();
    $intentionalBlank="r.values_json->>'$.tripIntentionalBlank'='true'";
    $args=[$table['id'],'$.'.$table['carrier_column'],$table['carrier_column']];
    $recordFilter='';
    if ($recordId!==null) {
        $recordFilter=' AND r.id=?';
        $args[]=$recordId;
    }
    $candidates=wquery("SELECT r.id,r.row_num,r.archived,JSON_EXTRACT(r.values_json,'$.F') AS trip_date,
        JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripClipboardDay')) AS placement,
        IF($intentionalBlank,r.values_json,NULL) AS blank_values,
        IF($intentionalBlank,EXISTS(SELECT 1 FROM record_references ref WHERE ref.record_id=r.id),FALSE) AS has_reference,
        JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.A')) AS raw_status, COALESCE(v.active,0) AS status_edited,
        JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripExpenseMarginOverride'))='true' AS margin_override
        FROM records r LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        WHERE r.table_id=? AND r.row_num>1 AND $archiveVisible AND (r.archived OR $activeVisible) AND $realTrip$recordFilter
        ORDER BY r.row_num",$args);
    $byArchive=[[],[]];
    $latestLoadingDay=null;
    foreach ($candidates as $candidate) {
        $day=workspace_analytics_loading_group($candidate);
        if ($day!==null && ($latestLoadingDay===null || $day>$latestLoadingDay)) $latestLoadingDay=$day;
        if ($recordId===null && ($day===null || $day<$from || $day>$to)) continue;
        $candidate['day']=$day??'';
        $byArchive[(int)$candidate['archived']][(int)$candidate['row_num']]=$candidate;
    }
    $letters=['A','B','C','E','F','H','S','AL','AM','X','Y','BF','BG','BH','BI','BJ','BK','CJ','CK','CL','CM','CN','DC','DD'];
    $letters=array_merge($letters,array_keys(WORKSPACE_TRIP_INVOICE_NUMBERS),array_keys(WORKSPACE_TRIP_INVOICE_AMOUNTS));
    $fields=array_fill_keys($letters,true);
    $canViewStatus=workspace_can('field','A','view',$table['id']);
    $canViewExpense=workspace_can('field','Y','view',$table['id']);
    $trips=[];
    foreach ($byArchive as $archive=>$candidatesByRow) {
        foreach (array_chunk(array_keys($candidatesByRow),250) as $numbers) {
            foreach (vitrine_data($numbers,(bool)$archive,$fields,$table,false)['rows'] as $row) {
                $candidate=$candidatesByRow[$row['rowIndex']];
                $values=$row['values'];
                $status=workspace_analytics_status($values['A']??null,$canViewStatus ? $candidate['raw_status'] : null,
                    (bool)$candidate['status_edited']);
                if ($status!==null) $values['A']=$status;
                $amounts=[];
                foreach (['X','Y','DC','DD','BF'] as $field) $amounts[$field]=workspace_trip_amount_minor($values[$field]??null);
                $x=$amounts['X']; $y=$amounts['Y']; $dc=$amounts['DC']; $dd=$amounts['DD'];
                $freight=$x!==null && $y!==null ? $x-$y : null;
                $terminal=$dc!==null && $dd!==null ? $dc-$dd : null;
                $trips[]=[
                    'id'=>(int)$candidate['id'],'row'=>$row['rowIndex'],'archive'=>(bool)$archive,'date'=>$candidate['day'],
                    'clientReference'=>$row['references']['B']??null,
                    'sourceDate'=>workspace_margin_trip_date(json_decode($candidate['trip_date']??'null',true)),
                    'done'=>workspace_trip_delivered_name($status??'') || $status==='Сдан · исходный статус',
                    'override'=>$canViewExpense && (bool)$candidate['margin_override'],
                    'full'=>$freight!==null && $terminal!==null,'freight'=>$freight,'terminal'=>$terminal,
                    'values'=>$values,'amounts'=>$amounts,
                ];
            }
        }
    }
    $groups=[];
    foreach ($trips as $trip) if (!$trip['archive']) $groups[$trip['date']][]=$trip['row'];
    $order=array_map('array_flip',workspace_trip_row_order_apply($groups,$table['id']));
    usort($trips,static fn(array $a,array $b): int=>
        [$a['date'],$a['archive'],$order[$a['date']][$a['row']]??$a['row']]
        <=>[$b['date'],$b['archive'],$order[$b['date']][$b['row']]??$b['row']]);
    return compact('trips','latestLoadingDay');
}

function workspace_analytics_totals(array $trips): array {
    $totals=['done'=>0,'withAmounts'=>0,'income'=>0,'cost'=>0,'freight'=>0,'freightCount'=>0,
        'terminal'=>0,'terminalCount'=>0,'terminalIncome'=>0,'terminalIncomeCount'=>0,
        'terminalCost'=>0,'terminalCostCount'=>0,'storage'=>0,'storageCount'=>0];
    foreach ($trips as $trip) {
        $totals['done']+=(int)$trip['done'];
        if ($trip['freight']!==null || $trip['terminal']!==null) ++$totals['withAmounts'];
        foreach (['freight','terminal'] as $group) {
            if ($trip[$group]===null) continue;
            ++$totals[$group.'Count'];
            $totals[$group]+=$trip[$group];
        }
        foreach (['freight'=>['X','Y'],'terminal'=>['DC','DD']] as $group=>[$income,$cost]) {
            if ($trip[$group]===null) continue;
            $totals['income']+=$trip['amounts'][$income];
            $totals['cost']+=$trip['amounts'][$cost];
        }
        foreach (['terminalIncome'=>'DC','terminalCost'=>'DD'] as $label=>$field) {
            if ($trip['amounts'][$field]===null) continue;
            ++$totals[$label.'Count'];
            $totals[$label]+=$trip['amounts'][$field];
        }
        if ($trip['amounts']['BF']!==null) {
            ++$totals['storageCount'];
            $totals['storage']+=$trip['amounts']['BF'];
        }
    }
    return $totals+['margin'=>$totals['income']-$totals['cost']];
}

function workspace_analytics_groups(array $trips,string $letter): array {
    $groups=[];
    foreach ($trips as $trip) $groups[(string)($trip['values'][$letter]??'')][]=$trip;
    uasort($groups,static fn(array $a,array $b): int=>count($b)<=>count($a));
    return $groups;
}

function workspace_analytics_drill(string $text,array $query): array { return ['text'=>$text,'query'=>$query]; }

function workspace_analytics_table(string $title,array $headers,array $rows,string $note,array $numericColumns,array $footer): array {
    $footer=array_replace(array_fill(0,count($headers),''),$footer);
    return compact('title','headers','rows','note','numericColumns','footer');
}

function workspace_analytics_money_totals(array $rows,int $columns): array {
    $totals=[];
    for ($index=0;$index<$columns;++$index) {
        $amounts=array_filter(array_column($rows,$index),static fn($amount): bool=>$amount!==null);
        $totals[]=workspace_analytics_money($amounts ? array_sum($amounts) : null);
    }
    return $totals;
}

function workspace_analytics_loading_metrics(array $trips,array $totals): array {
    $values=[count($trips),count(array_diff_key(workspace_analytics_groups($trips,'B'),[''=>true]))];
    foreach (['income','cost','margin'] as $metric) {
        $values[]=workspace_analytics_money($totals['withAmounts'] ? $totals[$metric] : null);
    }
    return $values;
}

function workspace_analytics_loading_week(DateTimeImmutable $start,DateTimeImmutable $end,array $trips,array $totals): array {
    $rows=[];
    if ($trips) {
        $groups=[];
        foreach ($trips as $trip) $groups[$trip['date']][]=$trip;
        for ($date=$start; $date<=$end; $date=$date->modify('+1 day')) {
            $day=$date->format('Y-m-d');
            $group=$groups[$day]??[];
            $rows[]=[
                workspace_analytics_drill(workspace_trip_date_group_label($day),['loadingDay'=>$day]),
                ...workspace_analytics_loading_metrics($group,workspace_analytics_totals($group)),
            ];
        }
    }
    return workspace_analytics_table('Рейсы по дням загрузки',
        ['День загрузки','Рейсов','Клиентов','Расчётный доход','Прямые расходы','Маржа рейсов'],$rows,
        'В итог входят услуги с заполненными доходом и расходом. Прочерк означает, что суммы для расчёта нет.',
        [1,2,3,4,5],['Итого за неделю',...workspace_analytics_loading_metrics($trips,$totals)]);
}

function workspace_analytics_trip_link(array $trip,string $view=''): array {
    $params=['report'=>'trip','trip'=>(string)$trip['id']];
    if ($view!=='') $params['view']=$view;
    return workspace_analytics_drill('№'.$trip['row'],$params);
}

function workspace_analytics_trip_table(string $title,array $trips,string $mode='margin'): array {
    $headers=['Рейс','День загрузки','Контейнер','Клиент','Статус'];
    [$extra,$moneyHeaders]=match($mode) {
        'operations'=>[['Слот','Перевозчик','Логист'],[]],
        'incomplete'=>[['Не заполнено'],[]],
        'income'=>[[],['Доход перевозки','Доход ТО','Расчётный доход']],
        'cost'=>[[],['Расход перевозки','Расход ТО','Прямые расходы']],
        'freight'=>[['Перевозчик'],['Доход перевозки','Расход перевозки','Маржа перевозки']],
        'carrier'=>[[],['Доход перевозки','Расход перевозки','Маржа перевозки']],
        'terminal'=>[[],['Начислено клиенту за ТО','Расходы на ТО','Маржа ТО','Хранение']],
        default=>[[],['Маржа перевозки','Маржа ТО','Маржа рейса']],
    };
    $rows=$moneyRows=[];
    foreach ($trips as $trip) {
        $v=$trip['values']; $a=$trip['amounts'];
        $freight=$trip['freight']; $terminal=$trip['terminal'];
        $amounts=match($mode) {
            'operations','incomplete'=>[],
            'income','cost'=>workspace_analytics_trip_economy_cells($trip,$mode),
            'freight','carrier'=>[$a['X'],$a['Y'],$freight],
            'terminal'=>[$a['DC'],$a['DD'],$terminal,$a['BF']],
            default=>[$freight,$terminal,$freight!==null || $terminal!==null ? ($freight??0)+($terminal??0) : null],
        };
        $moneyRows[]=$mode==='carrier' && $freight===null ? [null,null,null] : $amounts;
        $rows[]=[workspace_analytics_trip_link($trip,$mode==='terminal' ? 'terminal' : ''),workspace_analytics_date($trip['date']),$v['H']??null,$v['B']??null,
            ($v['A']??'').($trip['archive'] ? ' · Архив' : ''),...match($mode) {
                'operations'=>[$v['C']??null,$v['S']??null,$v['AM']??null],
                'incomplete'=>[implode(', ',array_keys(array_filter(['Доход перевозки'=>$a['X'],'Расход перевозки'=>$a['Y'],
                    'Доход ТО'=>$a['DC'],'Расход ТО'=>$a['DD']],static fn($value): bool=>$value===null)))],
                'freight'=>[$v['S']??null],
                default=>[],
            },...array_map('workspace_analytics_money',$amounts)];
    }
    $moneyStart=count($headers)+count($extra);
    $note=match($mode) {
        'carrier'=>'В итог входят рейсы с обеими ставками перевозки.',
        'income','cost','margin'=>'Итоги по услугам с заполненными доходом и расходом.',
        default=>'',
    };
    return workspace_analytics_table($title,[...$headers,...$extra,...$moneyHeaders],$rows,$note,
        $moneyHeaders ? range($moneyStart,$moneyStart+count($moneyHeaders)-1) : [],
        ['Итого · рейсов: '.count($trips),...array_fill(1,$moneyStart-1,''),...workspace_analytics_money_totals($moneyRows,count($moneyHeaders))]);
}

function workspace_analytics_trip_economy_cells(array $trip,string $mode): array {
    [$freightKey,$terminalKey]=$mode==='income' ? ['X','DC'] : ['Y','DD'];
    $freight=$trip['freight']!==null ? $trip['amounts'][$freightKey] : null;
    $terminal=$trip['terminal']!==null ? $trip['amounts'][$terminalKey] : null;
    return [$freight,$terminal,$freight!==null || $terminal!==null ? ($freight??0)+($terminal??0) : null];
}

function workspace_analytics_business_metrics(array $trips,string $mode): array {
    if ($mode==='freight') {
        [$rated,$income,$cost]=workspace_analytics_freight_totals($trips);
        $margin=$income-$cost;
        return [count($trips),$rated,workspace_analytics_money($rated ? $margin : null),
            workspace_analytics_money($rated ? (int)round($margin/$rated) : null),
            workspace_analytics_rate($margin,$income)];
    }
    $t=workspace_analytics_totals($trips);
    return [count($trips),$t['done'],$t['withAmounts'],count($trips)-$t['withAmounts'],
        workspace_analytics_money($t['withAmounts'] ? $t['income'] : null),
        workspace_analytics_money($t['freightCount'] ? $t['freight'] : null),
        workspace_analytics_money($t['terminalCount'] ? $t['terminal'] : null),
        workspace_analytics_money($t['withAmounts'] ? $t['margin'] : null),workspace_analytics_rate($t['margin'],$t['income'])];
}

function workspace_analytics_dimension_missing(string $column): string {
    return match($column) {
        'AL'=>'Менеджер не указан',
        'AM'=>'Логист не указан',
        'S'=>'Перевозчик не указан',
        default=>'Клиент не указан',
    };
}

function workspace_analytics_business_table(string $report,array $trips,?string $primary,?string $secondary): array {
    [$dimension,$child,$heading,$childHeading]=match($report) {
        'clients'=>['B',null,'Клиент',null],
        'managers'=>['AL','B','Менеджер','Клиент'],
        'logists'=>['AM','S','Логист','Перевозчик'],
    };
    $trips=$primary===null ? $trips : (workspace_analytics_groups($trips,$dimension)[$primary]??[]);
    $title=$primary===null ? WORKSPACE_ANALYTICS_REPORTS[$report] : ($primary==='' ? workspace_analytics_dimension_missing($dimension) : $primary);
    $mode=$report==='logists' ? 'freight' : 'margin';
    if ($primary!==null && ($child===null || $secondary!==null)) {
        if ($secondary!==null && $child!==null) $trips=workspace_analytics_groups($trips,$child)[$secondary]??[];
        $label=$secondary===null ? $title : $title.' · '.($secondary==='' ? workspace_analytics_dimension_missing($child) : $secondary);
        return workspace_analytics_trip_table($label,$trips,$mode);
    }
    $groupColumn=$primary===null ? $dimension : $child;
    $columns=[$primary===null ? $heading : $childHeading,'Всего рейсов'];
    $columns=array_merge($columns,match($mode) {
        'freight'=>['С обеими ставками','Маржа перевозки','Маржа на рассчитанный рейс','Маржа перевозки, %'],
        default=>['Сдано рейсов','С расчётом','Без расчёта','Расчётный доход','Маржа перевозки','Маржа ТО','Общая маржа','Общая маржа, %'],
    });
    $rows=[];
    foreach (workspace_analytics_groups($trips,$groupColumn) as $name=>$group) {
        $name=(string)$name;
        $query=$primary===null ? ['primary'=>$name] : ['primary'=>$primary,'secondary'=>$name];
        $rows[]=[workspace_analytics_drill($name==='' ? workspace_analytics_dimension_missing($groupColumn) : $name,$query),
            ...workspace_analytics_business_metrics($group,$mode)];
    }
    $note=match($report) {
        'managers'=>'Рейсы по текущим назначениям в AL. Совместное назначение показано одной строкой.',
        'logists'=>'Маржа, среднее и процент считаются по рейсам с обеими ставками перевозки. Процент показывает долю маржи в доходе перевозки.',
        default=>'Рейсы по дням загрузки. Денежные итоги по услугам с обеими суммами.',
    };
    return workspace_analytics_table($title,$columns,$rows,$note,range(1,count($columns)-1),
        ['Итого',...workspace_analytics_business_metrics($trips,$mode)]);
}

function workspace_analytics_freight_totals(array $trips): array {
    $rated=$income=$cost=0;
    foreach ($trips as $trip) {
        if ($trip['freight']===null) continue;
        ++$rated;
        $income+=$trip['amounts']['X'];
        $cost+=$trip['amounts']['Y'];
    }
    return [$rated,$income,$cost];
}

function workspace_analytics_carrier_metrics(array $trips,int $weekCount): array {
    [$rated,$income,$cost]=workspace_analytics_freight_totals($trips);
    $count=count($trips);
    $margin=$income-$cost;
    return [$count,workspace_analytics_rate($count,$weekCount),$rated,$count-$rated,
        ...array_map('workspace_analytics_money',$rated ? [$income,$cost,$margin] : [null,null,null]),
        workspace_analytics_rate($margin,$income)];
}

function workspace_analytics_carriers(array $trips,?string $carrier): array {
    $groups=workspace_analytics_groups($trips,'S');
    $missing=workspace_analytics_dimension_missing('S');
    if ($carrier!==null) {
        return workspace_analytics_trip_table($carrier==='' ? $missing : $carrier,$groups[$carrier]??[],'carrier');
    }
    $weekCount=count($trips);
    $rows=[];
    foreach ($groups as $name=>$group) {
        $name=(string)$name;
        $rows[]=[workspace_analytics_drill($name==='' ? $missing : $name,['primary'=>$name]),
            ...workspace_analytics_carrier_metrics($group,$weekCount)];
    }
    return workspace_analytics_table('Перевозчики',
        ['Перевозчик','Рейсов','Доля рейсов','С расчётом','Без расчёта','Доход перевозки','Расход перевозки','Маржа перевозки','Маржа, %'],
        $rows,'Доля от всех рейсов недели. Доход, расход и маржа учитывают рейсы с обеими ставками перевозки.',
        range(1,8),['Итого за неделю',...workspace_analytics_carrier_metrics($trips,$weekCount)]);
}

function workspace_analytics_logist_transfers(array $table,DateTimeImmutable $start,DateTimeImmutable $end,?int $eventId=null): array {
    $utc=new DateTimeZone('UTC');
    $args=[$table['id'],$start->setTimezone($utc)->format('Y-m-d H:i:s'),
        $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        '$.'.$table['carrier_column'],$table['carrier_column']];
    $eventFilter='';
    if ($eventId!==null) {
        $eventFilter=' AND h.id=?';
        $args[]=$eventId;
    }
    $archiveVisible=workspace_archive_row_visible();
    $activeVisible=workspace_active_row_visible();
    $realTrip=workspace_analytics_real_trip_sql();
    $before='TRIM(JSON_UNQUOTE(h.before_value))';
    $after='TRIM(JSON_UNQUOTE(h.after_value))';
    return wquery("SELECT h.id,r.id AS record_id,COALESCE(r.row_num,h.row_num) AS row_num,h.actor_name,h.created_at,
          $before AS previous_logist,$after AS new_logist
        FROM change_history h LEFT JOIN records r ON r.id=h.record_id AND r.table_id=h.table_id
        WHERE h.table_id=? AND h.created_at>=? AND h.created_at<? AND h.field_key='AM' AND h.category='cell'
          AND h.row_num>1 AND (r.id IS NULL OR (r.row_num>1 AND $archiveVisible AND (r.archived OR $activeVisible) AND $realTrip))
          AND JSON_TYPE(h.before_value)='STRING' AND JSON_TYPE(h.after_value)='STRING'
          AND $before<>'' AND $after<>'' AND LOWER($before)<>LOWER($after)$eventFilter
        ORDER BY h.created_at DESC,h.id DESC",$args)->fetchAll();
}

function workspace_analytics_transfer_time(array $event): string {
    return (new DateTimeImmutable($event['created_at'],new DateTimeZone('UTC')))
        ->setTimezone(workspace_activity_moscow())->format('d.m.Y H:i');
}

function workspace_analytics_logist_transfer_table(array $events): array {
    $rows=[];
    foreach ($events as $event) {
        $query=$event['record_id']===null ? ['primary'=>(string)$event['id']]
            : ['report'=>'trip','trip'=>(string)$event['record_id'],'transfer'=>(string)$event['id']];
        $trip=workspace_analytics_drill('№'.$event['row_num'],$query);
        $rows[]=[workspace_analytics_transfer_time($event),$event['actor_name'],$trip,$event['previous_logist'],$event['new_logist']];
    }
    return workspace_analytics_table(WORKSPACE_ANALYTICS_REPORTS['logist-transfers'],
        ['Когда, МСК','Кто переназначил','Рейс','С логиста','На логиста'],$rows,
        'Переназначения рейсов между логистами за выбранную неделю.',[],['Итого · переназначений: '.count($rows)])
        +['emptyMessage'=>'За выбранную неделю переназначений между логистами нет.'];
}

function workspace_analytics_logist_transfer_detail(array $event): array {
    return workspace_analytics_table('Переназначение рейса №'.$event['row_num'],['Поле','Значение'],[
        ['Когда, МСК',workspace_analytics_transfer_time($event)],
        ['Кто переназначил',$event['actor_name']],
        ['С логиста',$event['previous_logist']],
        ['На логиста',$event['new_logist']],
    ],'Номер рейса и назначения взяты из журнала изменений.',[],['Итого · переназначений',1]);
}

function workspace_analytics_terminal_status(array $trip): string {
    $values=$trip['values'];
    $amounts=$trip['amounts'];
    $terminal=trim($values['E']??'');
    return match(true) {
        $trip['terminal']!==null=>'Рассчитано',
        !array_key_exists('DC',$values) || !array_key_exists('DD',$values)=>'Суммы недоступны',
        $amounts['DC']!==null=>'Нет суммы терминалу',
        $amounts['DD']!==null=>'Нет суммы клиенту',
        $terminal===''=>'Постановка не указана',
        workspace_trip_terminal_fields_blocked($terminal)=>'Постановка без «(Д)»',
        default=>'Нет расчёта ТО',
    };
}

function workspace_analytics_terminal_table(array $trips,?string $terminal): array {
    $trips=array_filter($trips,static function(array $trip) use ($terminal): bool {
        $placement=$trip['values']['E']??'';
        return trim($placement)!=='' && !workspace_trip_terminal_fields_blocked($placement)
            && ($terminal===null || $placement===$terminal);
    });
    $totals=workspace_analytics_totals($trips);
    $rows=[];
    foreach ($trips as $trip) {
        $v=$trip['values'];
        $rows[]=[workspace_analytics_trip_link($trip,'terminal'),workspace_analytics_date($trip['date']),
            $v['H']??null,$v['B']??null,$v['E']??null,workspace_analytics_terminal_status($trip),workspace_analytics_money($trip['amounts']['DC']),
            workspace_analytics_money($trip['amounts']['DD']),workspace_analytics_money($trip['terminal'])];
    }
    return workspace_analytics_table('Терминальная экономика',
        ['Рейс','День загрузки','Контейнер','Клиент','Постановка','Расчёт ТО','Начислено клиенту за ТО','Расходы на ТО','Маржа ТО'],$rows,
        'Начисления и расходы суммируются по известным значениям. Для маржи нужны обе суммы по одному рейсу.',
        [6,7,8],['Итого · рейсов: '.count($trips),'','','','',$totals['terminalCount'].' с обеими суммами',
            workspace_analytics_money($totals['terminalIncomeCount'] ? $totals['terminalIncome'] : null),
            workspace_analytics_money($totals['terminalCostCount'] ? $totals['terminalCost'] : null),
            workspace_analytics_money($totals['terminalCount'] ? $totals['terminal'] : null)]);
}

function workspace_analytics_exceptions(array $table,array $trips): array {
    $flagged=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['override']));
    if (!$flagged) return [];
    $marginCatalogs=array_filter(vitrine_bound_catalog_menu([$table]),
        static fn(array $catalog): bool=>$catalog['kind']==='margin-rules');
    $editions=workspace_margin_rule_editions($table['id'],array_column($marginCatalogs,'id'));
    $clientLink=vitrine_catalog_links($table)['B']??null;
    $clientNames=$editions && $clientLink ? vitrine_trip_people_catalog_names($clientLink['id']) : [];
    $edits=[];
    if (workspace_role_matrix_can('journal.history')) {
        $ids=array_column($flagged,'id');
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $events=wquery("SELECT record_id,actor_name,created_at FROM (
            SELECT record_id,actor_name,created_at,ROW_NUMBER() OVER (PARTITION BY record_id ORDER BY id DESC) AS position
            FROM change_history WHERE table_id=? AND field_key='Y' AND record_id IN ($marks)
            AND NOT (before_value <=> after_value)
        ) AS ranked WHERE position=1",[$table['id'],...$ids])->fetchAll();
        $edits=array_column($events,null,'record_id');
    }
    $result=[];
    foreach ($flagged as $trip) {
        $income=$trip['amounts']['X']; $minimum=$ruleDate=null;
        if ($income!==null && $trip['sourceDate']!==null) {
            $clientId=$clientLink ? vitrine_trip_people_source_id($clientLink,$trip['clientReference'],$clientNames,
                workspace_string($trip['values']['B']??'')) : 0;
            $edition=workspace_margin_rule_for_date($editions,$trip['sourceDate'],$clientId);
            if ($edition!==null) {
                $minimum=workspace_margin_rule_minimum($income,$edition['profile']);
                $ruleDate=$edition['starts'];
            }
        }
        $result[]=$trip+['minimum'=>$minimum,'ruleDate'=>$ruleDate,'limit'=>$minimum===null ? null : $income-$minimum,
            'gap'=>$minimum===null || $trip['freight']===null ? null : max(0,$minimum-$trip['freight']),
            'lastEdit'=>$edits[$trip['id']]??null];
    }
    usort($result,static fn(array $a,array $b): int=>($b['gap']??-1)<=>($a['gap']??-1));
    return $result;
}

function workspace_analytics_exception_table(array $exceptions): array {
    $rows=$moneyRows=[];
    foreach ($exceptions as $trip) {
        $last=$trip['lastEdit'];
        $edited=$last ? (new DateTimeImmutable($last['created_at'],new DateTimeZone('UTC')))
            ->setTimezone(workspace_activity_moscow())->format('d.m.Y H:i') : null;
        $amounts=[$trip['limit'],$trip['amounts']['Y'],$trip['minimum'],$trip['freight'],$trip['gap']];
        $moneyRows[]=$amounts;
        $rows[]=[workspace_analytics_trip_link($trip,'exception'),workspace_analytics_date($trip['date']),$trip['values']['B']??null,
            ...array_map('workspace_analytics_money',$amounts),$trip['ruleDate']===null ? null : workspace_analytics_date($trip['ruleDate']),
            $last['actor_name']??null,$edited];
    }
    return workspace_analytics_table('Рейсы с исключением по минимальной марже',
        ['Рейс','День загрузки','Клиент','Лимит расхода','Расход по рейсу','Порог маржи','Маржа перевозки',
            'До порога','Редакция правила','Последняя правка Y','Время правки, МСК'],$rows,
        'В выборке рейсы с сохранённой отметкой исключения. Редакция правила определяется по дате рейса в F.',
        [3,4,5,6,7],['Итого · рейсов: '.count($exceptions),'','',...workspace_analytics_money_totals($moneyRows,5)]);
}

const WORKSPACE_ANALYTICS_INVOICE_FILTERS=['different'=>'Сумма расходится','missing'=>'Нет номера или суммы',
    'matched'=>'Сумма совпадает','noReference'=>'Нет суммы для сверки'];

function workspace_analytics_invoices(array $table,array $trips): array {
    $groups=[
        ['Клиенту · перевозка','CU','CV','X'],['От перевозчика','CW','CX','Y'],
        ['Клиенту · ТО','CY','CZ','DC'],['От терминала','DA','DB','DD'],
    ];
    $result=array_fill_keys(array_keys(WORKSPACE_ANALYTICS_INVOICE_FILTERS),['rows'=>[],'money'=>[]]);
    foreach ($groups as [$label,$numberKey,$amountKey,$expectedKey]) {
        if (!workspace_trip_invoice_field_allowed($numberKey,'view',$table['id']) ||
            !workspace_trip_invoice_field_allowed($amountKey,'view',$table['id'])) continue;
        foreach ($trips as $trip) {
            if (!$trip['done']) continue;
            $v=$trip['values'];
            $number=trim($v[$numberKey]??'');
            $actual=workspace_trip_amount_minor($v[$amountKey]??null);
            $expected=$trip['amounts'][$expectedKey];
            if ($number==='' && $actual===null && ($expected===null || $expected===0)) continue;
            $delta=$expected===null || $actual===null ? null : $actual-$expected;
            $key=match(true) {
                $number==='' || $actual===null=>'missing',
                $delta===null=>'noReference',
                $delta===0=>'matched',
                default=>'different',
            };
            $amounts=[$expected,$actual,$delta];
            $result[$key]['money'][]=$amounts;
            $result[$key]['rows'][]=[workspace_analytics_trip_link($trip),$v['H']??null,$v['B']??null,$label,
                workspace_analytics_drill($number!=='' ? $number : 'Номер не внесён',
                    ['report'=>'trip','trip'=>(string)$trip['id'],'view'=>'invoice','side'=>$numberKey]),
                ...array_map('workspace_analytics_money',$amounts)];
        }
    }
    return $result;
}

function workspace_analytics_terminal_items(array $table,array $trip): array {
    $fields=array_fill_keys(['DC','BF',...WORKSPACE_TRIP_SERVICE_FIELDS],true);
    $projection=vitrine_data([$trip['row']],$trip['archive'],$fields,$table,false,true);
    $items=$projection['rows'][0]['terminalItems']??[];
    $labels=['Хранение'=>['BF'],'Обработка'=>['BK'],'Таможенный досмотр'=>['BJ'],
        'Дополнительные услуги'=>WORKSPACE_TRIP_SERVICE_EXTRAS_FIELDS];
    $rows=[];
    foreach ($labels as $label=>$keys) {
        $columns=array_fill_keys($keys,true);
        $row=[$label];
        foreach (['client','terminal'] as $side) {
            $amounts=array_filter(array_intersect_key($items[$side]??[],$columns),static fn($amount): bool=>$amount!==null);
            $row[]=workspace_analytics_money($amounts ? array_sum($amounts) : null);
        }
        $rows[]=$row;
    }
    return workspace_analytics_table('Начисления',['Статья','Начислено клиенту за ТО','Расходы на ТО'],$rows,
        '',[1,2],['Итого по услугам',workspace_analytics_money($trip['amounts']['DC']),workspace_analytics_money($trip['amounts']['DD'])]);
}

function workspace_analytics_trip_settlements(array $table,array $trip): array {
    $rows=[];
    $margins=[];
    $labels=['transport'=>['Перевозка · клиенту','Перевозка · от перевозчика'],
        'terminal'=>['ТО · клиенту','ТО · от терминала'],
        'idle'=>['Простой · клиенту','Простой · от контрагента']];
    foreach (WORKSPACE_TRIP_INVOICE_GROUPS as $group=>$sides) {
        $invoiced=[];
        foreach ($sides as $party=>$fields) {
            $viewNumber=workspace_trip_invoice_field_allowed($fields['number'],'view',$table['id']);
            $viewAmount=workspace_trip_invoice_field_allowed($fields['amount'],'view',$table['id']);
            if (!$viewNumber && !$viewAmount) continue;
            $number=$viewNumber ? ($trip['values'][$fields['number']]??null) : null;
            $actual=$viewAmount ? workspace_trip_amount_minor($trip['values'][$fields['amount']]??null) : null;
            $expected=isset($fields['expected']) ? ($trip['amounts'][$fields['expected']]??null) : null;
            $delta=$actual===null || $expected===null ? null : $actual-$expected;
            $invoiced[$party]=$actual;
            $rows[]=[$labels[$group][$party==='client' ? 0 : 1],$number,
                ...array_map('workspace_analytics_money',[$expected,$actual,$delta])];
        }
        if (isset($invoiced['client'],$invoiced['provider'])) {
            $margins[]=$invoiced['client']-$invoiced['provider'];
        }
    }
    return workspace_analytics_table('Счета по рейсу',['Услуга и сторона','Номер счёта','Расчётная сумма','Сумма по счёту','Отклонение'],
        $rows,'В итоговую маржу входят услуги, у которых есть обе суммы по счетам.',[2,3,4],
        ['Итого · маржа по счетам','','',workspace_analytics_money($margins ? array_sum($margins) : null),''])
        +['emptyMessage'=>'Для этого рейса нет доступных счетов.'];
}

function workspace_analytics_trip_detail(array $table,array $trip,string $view,?string $side,?array $exception,?string $cardView=null): array {
    $sections=['main'=>'','terminal'=>'terminal-expenses','settlements'=>'counterparty-settlements'];
    $views=[];
    foreach ($sections as $key=>$tripView) {
        if (workspace_role_matrix_can(workspace_role_matrix_trip_view($tripView))) $views[$key]=WORKSPACE_TRIP_VIEW_LABELS[$tripView];
    }
    if ($cardView!==null && !array_key_exists($cardView,$sections)) {
        throw new ApiError('analytics_trip_view','Раздел карточки рейса не найден.',404);
    }
    if (!$views || ($cardView!==null && !isset($views[$cardView]))) {
        throw new ApiError('forbidden','Раздел карточки рейса недоступен для вашей роли.',403);
    }
    $preferred=$cardView??match($view) {'terminal'=>'terminal','invoice'=>'settlements',default=>'main'};
    $active=isset($views[$preferred]) ? $preferred : array_key_first($views);
    $v=$trip['values']; $a=$trip['amounts'];
    $labels=['A'=>'Статус','B'=>'Клиент','E'=>'Постановка','H'=>'Контейнер','S'=>'Перевозчик'];
    if ($active==='main') $labels+=['AL'=>'Менеджер','AM'=>'Логист'];
    $rows=[['День загрузки',workspace_analytics_date($trip['date'])]];
    if ($trip['sourceDate']!==$trip['date']) {
        $rows[]=['Дата рейса в F',$trip['sourceDate']===null ? ($v['F']??null) : workspace_analytics_date($trip['sourceDate'])];
    }
    foreach ($labels as $key=>$label) $rows[]=[$label,$v[$key]??null];
    $footer=['Итого · маржа рейса',workspace_analytics_money($trip['freight']!==null || $trip['terminal']!==null
        ? ($trip['freight']??0)+($trip['terminal']??0) : null)];
    if ($active==='main' && $view==='exception' && $exception!==null) {
        $rows[]=['Доход перевозки',workspace_analytics_money($a['X'])];
        $rows[]=['Допустимый расход',workspace_analytics_money($exception['limit'])];
        $rows[]=['Фактический расход',workspace_analytics_money($a['Y'])];
        $rows[]=['Минимальная маржа',workspace_analytics_money($exception['minimum'])];
        $rows[]=['Фактическая маржа',workspace_analytics_money($trip['freight'])];
        $footer=['Итого · до порога',workspace_analytics_money($exception['gap'])];
        $rows[]=['Редакция правила',$exception['ruleDate']===null ? null : workspace_analytics_date($exception['ruleDate'])];
    } elseif ($active==='settlements' && $view==='invoice' && $cardView===null) {
        foreach (WORKSPACE_TRIP_INVOICE_GROUPS as $group=>$sides) {
            if ($group==='idle') continue;
            foreach ($sides as $fields) {
                if ($fields['number']!==$side) continue;
                $actual=workspace_trip_amount_minor($v[$fields['amount']]??null);
                $expected=$a[$fields['expected']]??null;
                $rows[]=[WORKSPACE_TRIP_INVOICE_NUMBERS[$fields['number']],$v[$fields['number']]??null];
                $rows[]=['Расчётная сумма',workspace_analytics_money($expected)];
                $rows[]=['Сумма по счёту',workspace_analytics_money($actual)];
                $footer=['Итого · разница',workspace_analytics_money($expected===null || $actual===null ? null : $actual-$expected)];
            }
        }
    } elseif ($active==='main') {
        foreach (['X'=>'Доход перевозки','Y'=>'Расход перевозки','DC'=>'Доход ТО','DD'=>'Расход ТО'] as $key=>$label) {
            $rows[]=[$label,workspace_analytics_money($a[$key])];
        }
        $rows[]=['Маржа перевозки',workspace_analytics_money($trip['freight'])];
        $rows[]=['Маржа ТО',workspace_analytics_money($trip['terminal'])];
    } elseif ($active==='terminal') {
        $rows[]=['Расчёт ТО',workspace_analytics_terminal_status($trip)];
        $footer=['Итого · маржа ТО',workspace_analytics_money($trip['terminal'])];
    }
    $detail=workspace_analytics_table('Рейс №'.$trip['row'],['Поле','Значение'],$rows,'',[],$footer);
    if ($active==='terminal') $detail['appendix']=workspace_analytics_terminal_items($table,$trip);
    if ($active==='settlements') $detail['appendix']=workspace_analytics_trip_settlements($table,$trip);
    if ($views) $detail+=['tripViews'=>$views,'activeTripView'=>$active];
    return $detail;
}

const WORKSPACE_ANALYTICS_DEPARTMENTS=[
    'Отдел менеджеров'=>['manager','directory_senior_manager'],
    'Отдел логистики'=>['logist','directory_senior_logist'],
    'Диспетчеры'=>['dispatcher'],
    'Международные перевозки'=>[WORKSPACE_INTERNATIONAL_SENIOR_MANAGER],
    'Руководство'=>['head','directory_analytics'],
    'Администрирование'=>['admin','superadmin'],
];
const WORKSPACE_ANALYTICS_ACTIVITY_FIELDS=['totalSeconds','readingSeconds','activeSeconds','operations'];

function workspace_analytics_department(array $roles): string {
    if (in_array('dispatcher',$roles,true)) return 'Диспетчеры';
    $groups=[];
    foreach (WORKSPACE_ANALYTICS_DEPARTMENTS as $group=>$codes) {
        if (array_intersect($codes,$roles)) $groups[]=$group;
    }
    return $groups ? implode(' / ',$groups) : 'Отдел не назначен';
}

function workspace_analytics_activity_ids(string $value): array {
    $ids=array_filter(array_map('trim',explode(',',$value)),static fn(string $id): bool=>ctype_digit($id) && (int)$id>0);
    return array_values(array_unique(array_map('intval',$ids)));
}

function workspace_analytics_activity_accounts(array $people,array $excluded,array $merged): array {
    $merged=array_diff($merged,$excluded);
    $combined=$merged ? min($merged) : null;
    $accounts=[];
    foreach ($people as $person) {
        $id=(int)$person['userId'];
        if (in_array($id,$excluded,true)) continue;
        $key=in_array($id,$merged,true) ? $combined : $id;
        if (!isset($accounts[$key])) {
            $accounts[$key]=array_replace($person,['userId'=>$key,'sourceIds'=>[$id]]);
            continue;
        }
        $accounts[$key]['sourceIds'][]=$id;
        foreach (WORKSPACE_ANALYTICS_ACTIVITY_FIELDS as $field) $accounts[$key][$field]+=$person[$field];
    }
    return array_values($accounts);
}

function workspace_analytics_activity_hours(array $ids,DateTimeImmutable $from,DateTimeImmutable $to,int $since): array {
    $result=[];
    foreach ($ids as $id) {
        foreach (workspace_activity_hour_details([$id],$from,$to,$since) as $hour) {
            $key=$hour['hour'];
            if (!isset($result[$key])) {
                $result[$key]=$hour;
                continue;
            }
            $result[$key]['firstSecond']=min($result[$key]['firstSecond'],$hour['firstSecond']);
            $result[$key]['lastSecond']=max($result[$key]['lastSecond'],$hour['lastSecond']);
            $result[$key]['readingSeconds']+=$hour['readingSeconds'];
            $result[$key]['activeSeconds']+=$hour['activeSeconds'];
        }
    }
    ksort($result);
    return array_values($result);
}

function workspace_analytics_activity_rows(array $people,?string $department=null): array {
    $rows=[];
    foreach ($people as $person) {
        $id=(string)$person['userId'];
        $query=$department===null ? ['primary'=>$id] : ['primary'=>$department,'secondary'=>$id];
        $row=[workspace_analytics_drill($person['name'],$query)];
        foreach (WORKSPACE_ANALYTICS_ACTIVITY_FIELDS as $field) $row[]=$person[$field];
        $rows[]=$row;
    }
    return $rows;
}

function workspace_analytics_activity_groups(array $groups,string $note,string $title='Время работы сотрудников'): array {
    $rows=[];
    $rowGroups=[];
    foreach ($groups as $department=>$people) {
        $members=workspace_analytics_activity_rows($people);
        $rows=array_merge($rows,$members);
        $rowGroups[]=['title'=>$department,'count'=>count($members),
            'footer'=>['Итого · сотрудников: '.count($members),
                ...array_map(static fn(int $index): int=>array_sum(array_column($members,$index)),[1,2,3,4])]];
    }
    $detail=workspace_analytics_activity_table($title,['Сотрудник'],$rows,$note,1,
        totalLabel:'Общий итог · сотрудников: '.count($rows));
    return $detail+['rowGroups'=>$rowGroups];
}

function workspace_analytics_activity_page_groups(array $groups,int $offset,int $size): array {
    $result=[];
    $start=0;
    foreach ($groups as $group) {
        $end=$start+$group['count'];
        $visible=min($end,$offset+$size)-max($start,$offset);
        if ($visible>0) {
            $group['count']=$visible;
            if ($end>$offset+$size) unset($group['footer']);
            $result[]=$group;
        }
        $start=$end;
    }
    return $result;
}

function workspace_analytics_activity_table(string $title,array $leading,array $rows,string $note,int $numericStart,
    bool $operations=true,bool $hasCoverage=true,string $totalLabel='Итого'): array {
    $headers=[...$leading,'Всего в ЛК','Время просмотра','Активное время'];
    if ($operations) $headers[]='Операций';
    $numeric=range($numericStart,count($headers)-1);
    $footer=[$totalLabel,...array_fill(1,$numericStart-1,'')];
    foreach ($numeric as $index) {
        $footer[]=$hasCoverage ? array_sum(array_column($rows,$index)) : null;
    }
    $table=workspace_analytics_table($title,$headers,$rows,$note,$numeric,$footer);
    $table['durationColumns']=range(count($leading),count($leading)+2);
    return $table;
}

function workspace_analytics_activity_week(DateTimeImmutable $start,DateTimeImmutable $end,int $since,array $excluded,array $merged): array {
    $today=workspace_trip_today();
    $rows=[];
    $activeAccounts=[];
    $hasCoverage=false;
    for ($day=$start;$day<=$end;$day=$tomorrow) {
        $tomorrow=$day->modify('+1 day');
        $key=$day->format('Y-m-d');
        $link=workspace_analytics_drill(workspace_trip_date_group_label($key),['activityDate'=>$key]);
        if ($day>$today || $since===0 || $tomorrow->getTimestamp()<=$since) {
            $rows[]=[$link,null,null,null,null,null];
            continue;
        }
        $hasCoverage=true;
        $source=workspace_activity_summary($day,$day,$tomorrow,$since,perAccount:true);
        $people=workspace_analytics_activity_accounts($source['employees'],$excluded,$merged);
        $active=0;
        foreach ($people as $person) {
            if ($person['totalSeconds']===0 && $person['operations']===0) continue;
            ++$active;
            $activeAccounts[$person['userId']]=true;
        }
        $rows[]=[$link,$active,...array_map(static fn(string $field): int=>array_sum(array_column($people,$field)),
            WORKSPACE_ANALYTICS_ACTIVITY_FIELDS)];
    }
    $label=$start->format('d.m.Y').' – '.$end->format('d.m.Y');
    $detail=workspace_analytics_activity_table('Работа в ЛК по дням',['День, МСК','Сотрудников с активностью'],$rows,'',1,
        hasCoverage:$hasCoverage,totalLabel:'Итого за неделю');
    $detail['footer'][1]=$hasCoverage ? count($activeAccounts) : null;
    return ['total'=>$detail['footer'][2],'label'=>$label,'detail'=>$detail];
}

function workspace_analytics_activity_employee(array $person,DateTimeImmutable $from,DateTimeImmutable $to,int $since,
    string $period,?string $hourDay,array $selection,string $note): array {
    $ids=$person['sourceIds'];
    if ($hourDay!==null) {
        $from=new DateTimeImmutable($hourDay,workspace_activity_moscow());
        $to=$from->modify('+1 day');
    }
    $hours=workspace_analytics_activity_hours($ids,$from,$to,$since);
    $rows=[];
    if ($period==='day' || $hourDay!==null) {
        $zone=workspace_activity_moscow();
        foreach ($hours as $hour) {
            $first=(new DateTimeImmutable('@'.$hour['firstSecond']))->setTimezone($zone)->format('H:i:s');
            $last=(new DateTimeImmutable('@'.$hour['lastSecond']))->setTimezone($zone)->format('H:i:s');
            $rows[]=[substr($hour['hour'],11,5),$first,$last,$hour['activeSeconds']+$hour['readingSeconds'],
                $hour['readingSeconds'],$hour['activeSeconds']];
        }
        return workspace_analytics_activity_table($person['name'].' · '.workspace_analytics_date($from->format('Y-m-d')),
            ['Час, МСК','Первая отметка','Последняя отметка'],$rows,$note,3,false);
    }
    $daily=[];
    foreach ($hours as $hour) {
        $key=substr($hour['hour'],0,10);
        $daily[$key]??=['reading'=>0,'active'=>0];
        $daily[$key]['reading']+=$hour['readingSeconds'];
        $daily[$key]['active']+=$hour['activeSeconds'];
    }
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $operations=wquery("SELECT work_date,SUM(operations) FROM workspace_activity_operation_days
        WHERE user_id IN ($placeholders) AND work_date>=? AND work_date<? GROUP BY work_date",
        [...$ids,$from->format('Y-m-d'),$to->format('Y-m-d')])->fetchAll(PDO::FETCH_KEY_PAIR);
    $today=workspace_trip_today();
    for ($day=$from;$day<$to;$day=$day->modify('+1 day')) {
        $key=$day->format('Y-m-d');
        $label=workspace_trip_date_group_label($key);
        if ($day>$today || $day->modify('+1 day')->getTimestamp()<=$since) {
            $rows[]=[$label,null,null,null,null];
            continue;
        }
        $reading=$daily[$key]['reading']??0;
        $active=$daily[$key]['active']??0;
        $rows[]=[workspace_analytics_drill($label,$selection+['activityHourDay'=>$key]),$reading+$active,
            $reading,$active,(int)($operations[$key]??0)];
    }
    return workspace_analytics_activity_table($person['name'].' · По дням',['День, МСК'],$rows,$note,1);
}

function workspace_analytics_activity(string $date,string $period,?string $primary,?string $secondary,bool $details,
    string $scope='employees',?string $hourDay=null): array {
    $today=workspace_trip_today()->format('Y-m-d');
    $day=new DateTimeImmutable($date,workspace_activity_moscow());
    [$sinceDay,$untilDay]=$period==='day' ? [$day,$day] : workspace_analytics_week($day);
    $since=workspace_activity_since();
    $config=runtime_config();
    $excluded=workspace_analytics_activity_ids($config['OWNER_ANALYTICS_ACTIVITY_EXCLUDED_IDS']??'');
    $merged=workspace_analytics_activity_ids($config['OWNER_ANALYTICS_ACTIVITY_MERGED_IDS']??'');
    if ($details && $scope==='employees' && $primary===null && $period==='week') {
        return workspace_analytics_activity_week($sinceDay,$untilDay,$since,$excluded,$merged);
    }
    $leading=$scope==='departments' ? ['Отдел','Пользователей'] : ['Сотрудник'];
    $label=$sinceDay->format('d.m.Y').($period==='week' ? ' – '.$untilDay->format('d.m.Y') : '');
    $title=$period==='day' ? 'Сотрудники · '.workspace_trip_date_group_label($date) : 'Время работы сотрудников';
    $result=['total'=>null,'label'=>$label];
    if ($sinceDay->format('Y-m-d')>$today || $date<WORKSPACE_ANALYTICS_FIRST_DATE) {
        if ($details) $result['detail']=workspace_analytics_activity_table($title,$leading,[],
            $label.' · МСК · Сбор за выбранный период ещё не начался.',1,hasCoverage:false);
        return $result;
    }
    $date=min($date,$today);
    [$selected,$from,$to]=workspace_activity_period($date,$period);
    $summary=workspace_activity_summary($selected,$from,$to,$since,perAccount:true);
    $people=workspace_analytics_activity_accounts($summary['employees'],$excluded,$merged);
    $result['total']=$summary['hasCoverage'] ? array_sum(array_column($people,'totalSeconds')) : null;
    if (!$details) return $result;

    if (!$summary['hasCoverage']) {
        $message=$summary['startedAt'] ? 'Выбранный период предшествует началу сбора данных.' : 'Сбор времени ещё не начат.';
        return $result+['detail'=>workspace_analytics_activity_table($title,$leading,[],
            $label.' · МСК · '.$message,1,hasCoverage:false)];
    }
    $note=$label.' · МСК';
    if ($summary['startedAt'] && substr($summary['startedAt'],0,10)>=$summary['from']) {
        $note.=' · Сбор начат '.workspace_analytics_date(substr($summary['startedAt'],0,10));
    }
    $groups=[];
    $roles=[];
    foreach (wquery('SELECT ur.user_id,r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id ORDER BY r.id')->fetchAll() as $row) {
        $roles[(int)$row['user_id']][]=$row['code'];
    }
    foreach ($people as $person) {
        $personRoles=[];
        foreach ($person['sourceIds'] as $id) array_push($personRoles,...($roles[$id]??[]));
        $department=workspace_analytics_department($personRoles);
        $groups[$department][]=$person;
    }
    $order=array_flip(array_keys(WORKSPACE_ANALYTICS_DEPARTMENTS));
    uksort($groups,static fn(string $a,string $b): int=>
        [$order[explode(' / ',$a,2)[0]]??count($order),$a]
        <=>[$order[explode(' / ',$b,2)[0]]??count($order),$b]);
    if ($scope==='departments' && $primary===null) {
        $rows=[];
        foreach ($groups as $name=>$members) {
            $rows[]=[workspace_analytics_drill($name,['primary'=>$name]),count($members),
                ...array_map(static fn(string $field): int=>array_sum(array_column($members,$field)),WORKSPACE_ANALYTICS_ACTIVITY_FIELDS)];
        }
        $detail=workspace_analytics_activity_table('Время работы по отделам',$leading,$rows,$note,1);
    } elseif ($scope==='employees' && $primary===null) {
        $detail=workspace_analytics_activity_groups($groups,$note,$title);
    } elseif ($scope==='departments' && $secondary===null) {
        $rows=workspace_analytics_activity_rows($groups[$primary]??[],$primary);
        $detail=workspace_analytics_activity_table($primary,['Сотрудник'],$rows,$note,1,
            totalLabel:'Итого · сотрудников: '.count($rows));
    } else {
        $members=$scope==='employees' ? $people : ($groups[$primary]??[]);
        $id=$scope==='employees' ? $primary : $secondary;
        $person=array_column($members,null,'userId')[$id]??null;
        if (!$person && is_string($id) && ctype_digit($id)) {
            foreach ($members as $candidate) {
                if (in_array((int)$id,$candidate['sourceIds'],true)) {
                    $person=$candidate;
                    break;
                }
            }
        }
        if (!$person) throw new ApiError('analytics_employee','Сотрудник не найден в выбранном периоде.',404);
        if ($hourDay!==null && ($period!=='week' || $hourDay<$from->format('Y-m-d') || $hourDay>=$to->format('Y-m-d') ||
            $hourDay>$today)) {
            throw new ApiError('analytics_activity_day','Выберите день активности в пределах недели.',422);
        }
        $selection=$scope==='employees' ? ['primary'=>$primary] : ['primary'=>$primary,'secondary'=>$secondary];
        $detail=workspace_analytics_activity_employee($person,$from,$to,$since,$period,$hourDay,$selection,$note);
    }
    return $result+['detail'=>$detail];
}

function workspace_analytics_selection(array $query,string $key): ?string {
    $value=$query[$key]??null;
    return is_string($value) && mb_strlen($value)<=512 ? $value : null;
}

function workspace_analytics_operations(array $trips,string $filter): array {
    $options=['all'=>'Все рейсы недели','upcoming'=>'Рейсы недели','slot'=>'Слот пуст или запрошен',
        'carrier'=>'Без перевозчика','storage'=>'Начислено хранение'];
    if ($filter==='storage') {
        $trips=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['amounts']['BF']>0));
        $detail=workspace_analytics_trip_table($options[$filter],$trips,'terminal');
    } else {
        $trips=array_values(array_filter($trips,static fn(array $trip): bool=>$filter==='all' || !$trip['archive'] && match($filter) {
            'slot'=>!$trip['done'] && in_array(vitrine_status_key($trip['values']['C']??''),['','слот?','слот ?'],true),
            'carrier'=>!$trip['done'] && trim($trip['values']['S']??'')==='',
            default=>true,
        }));
        $detail=workspace_analytics_trip_table($options[$filter]??$options['upcoming'],$trips,'operations');
    }
    return $detail+['options'=>$options,'selectedOption'=>array_key_exists($filter,$options) ? $filter : 'upcoming'];
}

function workspace_analytics_report(array $query): array {
    $selected=workspace_analytics_selection($query,'report')??'summary';
    if (!isset(WORKSPACE_ANALYTICS_REPORTS[$selected])) throw new ApiError('analytics_report','Отчёт не найден.',404);
    $transferKey=$selected==='trip' ? ($query['transfer']??null) : null;
    $requestsTransfers=$selected==='logist-transfers' || $transferKey!==null;
    $transfersEnabled=workspace_analytics_logist_transfers_enabled();
    if ($requestsTransfers && !$transfersEnabled) {
        throw new ApiError('analytics_report','Раздел скрыт.',404);
    }
    $activityPeriod=($query['activityPeriod']??null)==='day' ? 'day' : 'week';
    $today=workspace_trip_today()->format('Y-m-d');
    $latest=WORKSPACE_ANALYTICS_LAST_DATE;
    $initial=runtime_config()['OWNER_ANALYTICS_FIRST_WEEK']??null;
    $default=workspace_margin_calendar_date($initial)===$initial && $initial!==null && $initial<=$latest ? max($today,$initial) : $today;
    $date=$query['date']??$default;
    if (!is_string($date) || workspace_margin_calendar_date($date)!==$date || $date<WORKSPACE_ANALYTICS_FIRST_DATE || $date>$latest) {
        throw new ApiError('analytics_date','Выберите действительную дату недели.',422);
    }
    $day=new DateTimeImmutable($date,workspace_activity_moscow());
    [$start,$end]=workspace_analytics_week($day);
    $from=$start->format('Y-m-d');
    $to=$end->format('Y-m-d');
    $loadingDay=$query['loadingDay']??null;
    if ($loadingDay!==null && (workspace_margin_calendar_date($loadingDay)!==$loadingDay || $loadingDay<$from || $loadingDay>$to)) {
        throw new ApiError('analytics_loading_day','Выберите день загрузки в пределах недели.',422);
    }
    $table=workspace_table('vyvoz');
    $canSeeTransfers=$transfersEnabled && workspace_role_matrix_can('journal.history')
        && workspace_history_field_visible(['table_slug'=>$table['slug'],'table_id'=>$table['id']],'AM');
    if ($requestsTransfers && !$canSeeTransfers) {
        throw new ApiError('forbidden','История переназначений недоступна для вашей роли.',403);
    }
    $canSeeExpenseAttempts=workspace_role_matrix_can('journal.history') && workspace_can('field','Y','view',$table['id']);
    if ($selected==='expense-attempts' && !$canSeeExpenseAttempts) {
        throw new ApiError('forbidden','История подбора ставки недоступна для вашей роли.',403);
    }
    ['trips'=>$trips,'latestLoadingDay'=>$latestLoadingDay]=workspace_analytics_trip_source($table,$from,$to);
    $done=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['done']));
    $comparable=array_values(array_filter($trips,static fn(array $trip): bool=>$trip['freight']!==null || $trip['terminal']!==null));
    $incomplete=array_values(array_filter($trips,static fn(array $trip): bool=>!$trip['full']));
    $totals=workspace_analytics_totals($trips);
    $exceptions=workspace_analytics_exceptions($table,$trips);
    $primary=workspace_analytics_selection($query,'primary');
    $secondary=workspace_analytics_selection($query,'secondary');
    $scope=workspace_analytics_selection($query,'activityScope');
    $activityScope=$scope==='departments' || ($scope===null && $primary!==null && !ctype_digit($primary))
        ? 'departments' : 'employees';
    $activityDay=workspace_analytics_selection($query,'activityDay');
    $activityDate=$date;
    $activitySelection=$query['activityDate']??null;
    $activityHourDay=workspace_analytics_selection($query,'activityHourDay');
    if ($selected==='activity') {
        if ($activitySelection!==null) {
            if (!is_string($activitySelection) || workspace_margin_calendar_date($activitySelection)!==$activitySelection ||
                $activitySelection<$from || $activitySelection>$to) {
                throw new ApiError('analytics_activity_day','Выберите день активности в пределах недели.',422);
            }
            $activityDate=$activitySelection;
            $activityPeriod='day';
        } elseif ($activityDay!==null) {
            if (!preg_match('/^[1-7]$/D',$activityDay)) throw new ApiError('analytics_activity_day','Выберите день недели.',422);
            $activityDate=$start->modify('+'.((int)$activityDay-1).' days')->format('Y-m-d');
            $activityPeriod='day';
        }
        if ($activityHourDay!==null && workspace_margin_calendar_date($activityHourDay)!==$activityHourDay) {
            throw new ApiError('analytics_activity_day','Выберите действительный день активности.',422);
        }
    }
    $choices=[...WORKSPACE_ANALYTICS_REPORTS];
    unset($choices['trip']);
    if (!$canSeeTransfers) unset($choices['logist-transfers']);
    if (!$canSeeExpenseAttempts) unset($choices['expense-attempts']);
    if (!workspace_can('field','S','view',$table['id'])) {
        unset($choices['carriers']);
        if ($selected==='carriers') workspace_require('field','S','view',$table['id']);
    }
    $coverage='Перевозка: '.$totals['freightCount'].' · ТО: '.$totals['terminalCount'].' из '.count($trips);
    $gaps=array_filter(array_column($exceptions,'gap'),static fn($gap): bool=>$gap!==null);
    $cards=[
        'completed'=>[count($done),'По дню загрузки'],
        'income'=>[workspace_analytics_money($totals['withAmounts'] ? $totals['income'] : null),'По услугам с расчётом'],
        'cost'=>[workspace_analytics_money($totals['withAmounts'] ? $totals['cost'] : null),'По услугам с расчётом'],
        'margin'=>[workspace_analytics_money($totals['withAmounts'] ? $totals['margin'] : null),
            implode(' · ',array_filter([workspace_analytics_rate($totals['margin'],$totals['income']),$coverage]))],
        'exceptions'=>[count($exceptions),$gaps ? 'До порога '.workspace_analytics_money(array_sum($gaps)) : null],
    ];
    $activity=null;
    if (workspace_activity_can_report()) {
        $activity=workspace_analytics_activity($activityDate,$activityPeriod,$primary,$secondary,$selected==='activity',
            $activityScope,$activityHourDay);
        $cards['activity']=[null,$activity['label'].' · МСК'];
    } else {
        unset($choices['activity']);
        if ($selected==='activity') workspace_activity_require_report();
    }
    foreach (['clients'=>'B','managers'=>'AL','logists'=>'AM'] as $report=>$letter) {
        $cards[$report]=[count(array_diff_key(workspace_analytics_groups($trips,$letter),[''=>true])),
            $report==='clients' ? count($trips).' рейсов за период' : null];
    }
    $cards['terminals']=[workspace_analytics_money($totals['terminalCount'] ? $totals['terminal'] : null),
        $totals['terminalIncomeCount'] || $totals['terminalCostCount'] ?
            'Клиенту '.(workspace_analytics_money($totals['terminalIncomeCount'] ? $totals['terminalIncome'] : null)??'—').
            ' · Терминалу '.(workspace_analytics_money($totals['terminalCostCount'] ? $totals['terminalCost'] : null)??'—') : null];
    $filter=workspace_analytics_selection($query,'filter');
    if ($selected==='invoices') {
        $invoices=workspace_analytics_invoices($table,$trips);
        if (!isset($invoices[$filter??''])) $filter='different';
        $detail=workspace_analytics_table(WORKSPACE_ANALYTICS_INVOICE_FILTERS[$filter],
            ['Рейс','Контейнер','Клиент','Сторона','Счёт','Расчёт','По счёту','Разница'],$invoices[$filter]['rows'],
            'Разница рассчитана как сумма по счёту минус расчётная сумма.',[5,6,7],
            ['Итого · позиций: '.count($invoices[$filter]['rows']),'','','','',...workspace_analytics_money_totals($invoices[$filter]['money'],3)]);
        $options=[];
        foreach (WORKSPACE_ANALYTICS_INVOICE_FILTERS as $key=>$label) $options[$key]=$label.' ('.count($invoices[$key]['rows']).')';
        $detail+=['options'=>$options,'selectedOption'=>$filter];
    } elseif ($selected==='trip') {
        $id=workspace_analytics_selection($query,'trip');
        $trip=array_column($trips,null,'id')[$id]??null;
        $transfer=null;
        if ($transferKey!==null) {
            $eventId=filter_var($transferKey,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $transfer=$eventId ? (workspace_analytics_logist_transfers($table,$start,$end,$eventId)[0]??null) : null;
            if (!$transfer || $transfer['record_id']===null || (string)$transfer['record_id']!==$id) {
                throw new ApiError('analytics_transfer','Переназначение не найдено в выбранной неделе.',404);
            }
            if (!$trip) {
                $trip=workspace_analytics_trip_source($table,$from,$to,(int)$transfer['record_id'])['trips'][0]??null;
            }
        }
        if (!$trip || ($loadingDay!==null && $trip['date']!==$loadingDay)) {
            throw new ApiError('analytics_trip','Рейс не найден в выбранном периоде.',404);
        }
        $exception=array_column($exceptions,null,'id')[$id]??null;
        $detail=workspace_analytics_trip_detail($table,$trip,workspace_analytics_selection($query,'view')??'',
            workspace_analytics_selection($query,'side'),$exception,workspace_analytics_selection($query,'cardView'));
        if ($transfer!==null) {
            $detail['note']=workspace_analytics_transfer_time($transfer).' МСК · '.$transfer['actor_name'].' · '
                .$transfer['previous_logist'].' → '.$transfer['new_logist'];
        }
    } elseif ($selected==='logist-transfers' && $primary!==null) {
        $eventId=filter_var($primary,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $event=$eventId ? (workspace_analytics_logist_transfers($table,$start,$end,$eventId)[0]??null) : null;
        if (!$event) throw new ApiError('analytics_transfer','Переназначение не найдено в выбранной неделе.',404);
        $detail=workspace_analytics_logist_transfer_detail($event);
    } else {
        $detail=match($selected) {
            'summary'=>$loadingDay===null ? workspace_analytics_loading_week($start,$end,$trips,$totals)
                : workspace_analytics_trip_table('Рейсы · '.workspace_trip_date_group_label($loadingDay),
                    array_values(array_filter($trips,static fn(array $trip): bool=>$trip['date']===$loadingDay))),
            'completed'=>workspace_analytics_trip_table('Сданные рейсы',$done),
            'income','cost','margin'=>workspace_analytics_trip_table(WORKSPACE_ANALYTICS_REPORTS[$selected],$comparable,$selected),
            'incomplete'=>workspace_analytics_trip_table('Рейсы с неполным расчётом',$incomplete,'incomplete'),
            'operations'=>workspace_analytics_operations($trips,$filter??'upcoming'),
            'exceptions'=>workspace_analytics_exception_table($exceptions),
            'expense-attempts'=>workspace_analytics_expense_attempts($table,$trips,$primary),
            'activity'=>$activity['detail'],
            'carriers'=>workspace_analytics_carriers($trips,$primary),
            'logist-transfers'=>workspace_analytics_logist_transfer_table(workspace_analytics_logist_transfers($table,$start,$end)),
            'terminals'=>workspace_analytics_terminal_table($trips,$primary),
            default=>workspace_analytics_business_table($selected,$trips,$primary,$secondary),
        };
    }
    if ($canSeeExpenseAttempts) {
        $count=$detail['expenseAttemptCount']??workspace_analytics_expense_attempt_count(array_column($trips,'id'));
        $cards['expense-attempts']=[$count,null];
    }
    $detail['count']=count($detail['rows']);
    $pageSize=50;
    $page=filter_var($query['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
    $detail['pages']=max(1,(int)ceil($detail['count']/$pageSize));
    $detail['page']=min($page,$detail['pages']);
    $offset=($detail['page']-1)*$pageSize;
    $detail['rows']=array_slice($detail['rows'],$offset,$pageSize);
    if (isset($detail['rowGroups'])) {
        $detail['rowGroups']=workspace_analytics_activity_page_groups($detail['rowGroups'],$offset,$pageSize);
    }
    return ['date'=>$date,'from'=>$from,'to'=>$to,'latestDate'=>$latest,
        'latestLoadingDay'=>$latestLoadingDay,
        'weeks'=>workspace_analytics_adjacent_weeks($start),
        'activityScope'=>$activityScope,'activityDay'=>$activityDay,
        'labels'=>$choices,'selected'=>$selected,'cards'=>$cards,'tripCount'=>count($trips),
        'activitySeconds'=>$activity['total']??null,'detail'=>$detail];
}
