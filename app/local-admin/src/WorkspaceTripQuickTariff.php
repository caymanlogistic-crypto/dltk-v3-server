<?php
declare(strict_types=1);

function workspace_trip_quick_tariff_catalog(array $table,bool $archive): ?int {
    $link=vitrine_catalog_links($table)['E']??null;
    if ($archive || ($link['kind']??null)!=='terminals-main' ||
        !workspace_can('catalog',(string)$link['id'],'view',$table['id'])) return null;
    foreach (WORKSPACE_TRIP_SERVICE_INPUTS as $field) {
        if (!workspace_can('field',$field,'view',$table['id'])) return null;
    }
    return $link['id'];
}

function workspace_trip_quick_tariff_row(array $rate,string $label,int $size,string $mode,bool $freeDays=false): array {
    $value=$rate['rawRates'][$size]??$rate['rates'][$size]??null;
    $amount=is_numeric($value) ? round((float)$value,2) : null;
    $source=isset($rate['sourceRow']) ? 'Строка '.$rate['sourceRow'].' в тарифах'
        : trim($rate['sourceSection']??$rate['service']??'');
    return ['id'=>$rate['rateKey'],'label'=>$label,'date'=>$rate['from'],'days'=>$freeDays,'mode'=>$mode,'source'=>$source,
        'amount'=>$amount,'value'=>$amount===null ? '' :
            ($freeDays ? (string)(int)$amount : workspace_trip_amount_label((int)round($amount*100)))];
}

function workspace_trip_quick_tariff_services(array $rates,array $access,int $size,string $mode,?callable $discountForRate=null): array {
    $rows=[];
    foreach (WORKSPACE_TRIP_CHARGE_FIELDS as $field) {
        if (!array_key_exists($field,$access)) continue;
        $candidates=workspace_trip_charge_candidates($rates,$field);
        foreach ($candidates as $modes) {
            if ($mode==='' && (isset($modes['ГТД']) || isset($modes['ВТТ']))) continue 2;
        }
        foreach ($candidates as $label=>$modes) {
            $selectedMode=isset($modes[$mode]) ? $mode : 'Общий';
            $selected=$modes[$selectedMode]??[];
            foreach ($selected as $rate) {
                $condition=count($selected)>1 ? trim($rate['matrixCondition']??$rate['condition']??'') : '';
                $row=workspace_trip_quick_tariff_row($rate,
                    $condition==='' ? $label : $label.' · '.$condition,$size,$selectedMode);
                $quote=$field==='BK' && $discountForRate!==null ? $discountForRate($rate) : null;
                if ($quote!==null) {
                    $row['discount']=$quote['discount'];
                    $row['discountedValue']=workspace_trip_amount_label($quote['minor']);
                }
                $rows[$rate['rateKey']]=$row;
            }
        }
    }
    foreach (WORKSPACE_TRIP_SERVICES as $code=>$definition) {
        [$field,$label]=$definition;
        $prefix=$definition[3]??null;
        if ($prefix===null || !array_key_exists($field,$access)) continue;
        $modes=[];
        foreach ($rates as $rate) {
            $service=vitrine_catalog_key($rate['service']);
            if ($rate['section']==='Терминалы' && ($code==='kfk' ? $service===$prefix : str_starts_with($service,$prefix))) {
                $modes[$rate['mode']][]=$rate;
            }
        }
        $selectedMode=isset($modes[$mode]) ? $mode : 'Общий';
        $selected=$modes[$selectedMode]??[];
        foreach ($selected as $rate) {
            $condition=count($selected)>1 ? trim($rate['matrixCondition']??$rate['condition']??'') : '';
            $rows[$rate['rateKey']]=workspace_trip_quick_tariff_row($rate,
                $condition==='' ? $label : $label.' · '.$condition,$size,$selectedMode);
        }
    }
    return $rows;
}

function workspace_trip_quick_tariff_storage(array $rates,array $stages,int $size,string $mode): array {
    $rows=[];
    foreach ($stages as $stage=>$label) {
        $stageRates=array_filter($rates,static fn(array $rate): bool=>
            $rate['section']==='Терминалы' && ($rate['storage']['stage']??null)===$stage);
        $split=array_intersect(array_column($stageRates,'mode'),TERMINAL_STORAGE_MODES);
        $selected=$split ? $mode : 'Общий';
        foreach ($stageRates as $rate) {
            if ($rate['mode']!==$selected) continue;
            $tariff=$rate['storage'];
            $freeDays=$tariff['kind']==='free_days';
            $firstDay=$tariff['dayFrom']??null;
            $lastDay=$tariff['dayTo']??null;
            $interval=match (true) {
                $freeDays => 'Бесплатные дни',
                $lastDay===null => 'с '.$firstDay.'-го дня',
                $firstDay===$lastDay => $firstDay.'-й день',
                default => 'с '.$firstDay.'-го по '.$lastDay.'-й день',
            };
            $rows[$rate['rateKey']]=workspace_trip_quick_tariff_row($rate,$label.' · '.$interval,$size,$selected,$freeDays);
        }
    }
    return $rows;
}

function workspace_trip_quick_tariff_read(array $body): array {
    $number=$body['row']??null;
    if (!is_int($number) || $number<1) throw new ApiError('not_found','Рейс не найден.',404);
    $archive=in_array($_GET['archive']??null,['1','all'],true);
    [$table,$row,$access]=workspace_trip_services_row($number,$archive);
    $catalogId=workspace_trip_quick_tariff_catalog($table,$archive);
    if ($catalogId===null) throw new ApiError('forbidden','Нет доступа к тарифам терминала.',403);
    $row['values']=array_replace($row['values'],workspace_trip_services_date_changes($body['dates']??[],$row['values'],$access));
    $released=workspace_trip_storage_date($row['values']['BB']??null);
    if ($released===null) throw new ApiError('invalid_date','Укажите дату выпуска.');
    $source=workspace_terminal_tariff_source($catalogId);
    $context=workspace_trip_charge_context($row,$catalogId,$released,$source,true);
    if (isset($context['message'])) throw new ApiError('invalid_tariff_context',$context['message']);
    ['size'=>$size,'mode'=>$mode,'terminal'=>$terminal,'terminalName'=>$name]=$context;
    $discountForRate=null;
    if (array_key_exists('BK',$access) && is_int($terminal)) {
        $discounts=workspace_terminal_tariff_discount_history($catalogId);
        $discountForRate=static fn(array $rate): ?array=>
            workspace_terminal_tariff_discount_quote($rate,$terminal,$size,$discounts,$released);
    }
    $services=workspace_trip_quick_tariff_services($context['rows'],$access,$size,$mode,$discountForRate);
    $stages=[];
    if (workspace_can('field','BC','view',$table['id'])) $stages['before_clearance']='СВХ';
    if (workspace_can('field','BE','view',$table['id']) || workspace_can('field','BF','view',$table['id'])) {
        $stages['after_clearance']='После выпуска';
    }
    $storage=[];
    if ($stages) {
        $closed=isset($access['BA']) ? workspace_trip_storage_date($row['values']['BA']??null) : null;
        $departed=isset($access['BD']) ? workspace_trip_storage_date($row['values']['BD']??null) : null;
        $start=$closed!==null && $closed<$released ? $closed : $released;
        $finish=$departed!==null && $departed>$released ? $departed : $released;
        $dates=[$released,$start,...array_filter($context['editionDates'],
            static fn(string $edition): bool=>$edition>$start && $edition<=$finish)];
        foreach (array_unique($dates) as $date) {
            $rates=$date===$released ? $context['rows']
                : (workspace_terminal_tariff_data($catalogId,$date,null,$source,true)['terminals'][$terminal]['rows']??[]);
            $storage+=workspace_trip_quick_tariff_storage($rates,$stages,$size,$mode);
        }
    }
    $rows=$services+$storage;
    if (!$rows) {
        if ($mode==='') throw new ApiError('invalid_tariff_context','Выберите ГТД или ВТТ в рейсе.');
        throw new ApiError('not_found','В выбранной редакции нет подходящих ставок.',404);
    }
    if (!array_diff(array_column($rows,'mode'),['Общий'])) $mode='Общий';
    return ['name'=>$name,'size'=>$size,'mode'=>$mode,'services'=>array_values($services),'storage'=>array_values($storage)];
}
