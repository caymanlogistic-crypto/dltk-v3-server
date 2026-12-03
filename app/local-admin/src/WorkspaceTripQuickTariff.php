<?php
declare(strict_types=1);

function workspace_trip_quick_tariff_catalog(array $table,bool $archive): ?int {
    $link=vitrine_catalog_links($table)['E']??null;
    if ($archive || ($link['kind']??null)!=='terminals-main' ||
        !workspace_can('table',(string)$table['id'],'edit',$table['id']) ||
        !workspace_can('catalog',(string)$link['id'],'view',$table['id']) ||
        !workspace_can('catalog',(string)$link['id'],'edit',$table['id'])) return null;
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

function workspace_trip_quick_tariff_services(array $rates,array $access,int $size,string $mode): array {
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
                $rows[$rate['rateKey']]=workspace_trip_quick_tariff_row($rate,
                    $condition==='' ? $label : $label.' · '.$condition,$size,$selectedMode);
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
            $interval=$freeDays ? 'Бесплатные дни' : (($tariff['dayTo']??null)===null
                ? 'с '.$tariff['dayFrom'].'-го дня' : $tariff['dayFrom'].'–'.$tariff['dayTo'].' дн.');
            $rows[$rate['rateKey']]=workspace_trip_quick_tariff_row($rate,$label.' · '.$interval,$size,$selected,$freeDays);
        }
    }
    return $rows;
}

function workspace_trip_quick_tariff_context(int $number,mixed $dates): array {
    $archive=in_array($_GET['archive']??null,['1','all'],true);
    [$table,$row,$access]=workspace_trip_services_row($number,$archive);
    $catalogId=workspace_trip_quick_tariff_catalog($table,$archive);
    if ($catalogId===null) throw new ApiError('forbidden','Для изменения ставок нужен доступ к справочнику терминалов.',403);
    $row['values']=array_replace($row['values'],workspace_trip_services_date_changes($dates,$row['values'],$access));
    $released=workspace_trip_storage_date($row['values']['BB']??null);
    if ($released===null) throw new ApiError('invalid_date','Укажите дату выпуска.');
    $source=workspace_terminal_tariff_source($catalogId);
    $context=workspace_trip_charge_context($row,$catalogId,$released,$source,true);
    if (isset($context['message'])) throw new ApiError('invalid_tariff_context',$context['message']);
    ['size'=>$size,'mode'=>$mode,'terminal'=>$terminal,'terminalName'=>$name]=$context;
    $services=workspace_trip_quick_tariff_services($context['rows'],$access,$size,$mode);
    $stages=[];
    if (workspace_can('field','BC','view',$table['id'])) $stages['before_clearance']='СВХ';
    if (workspace_can('field','BE','view',$table['id']) || workspace_can('field','BF','view',$table['id'])) {
        $stages['after_clearance']='После выпуска';
    }
    $storage=[];
    if ($stages) {
        $closed=workspace_trip_storage_date($row['values']['BA']??null);
        $departed=workspace_trip_storage_date($row['values']['BD']??null);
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
    $revision=hash_hmac('sha256',wjson([$number,$catalogId,$terminal,$size,$mode,$rows]),csrf_token());
    if (!array_diff(array_column($rows,'mode'),['Общий'])) $mode='Общий';
    return compact('catalogId','terminal','name','size','mode','services','storage','rows','revision');
}

function workspace_trip_quick_tariff_read(array $body): array {
    $number=$body['row']??null;
    if (!is_int($number) || $number<1) throw new ApiError('not_found','Рейс не найден.',404);
    $data=workspace_trip_quick_tariff_context($number,$body['dates']??[]);
    return ['name'=>$data['name'],'size'=>$data['size'],'mode'=>$data['mode'],'revision'=>$data['revision'],
        'maxFreeDays'=>TERMINAL_TARIFF_MAX_FREE_DAYS,
        'services'=>array_values($data['services']),'storage'=>array_values($data['storage'])];
}

function workspace_trip_quick_tariff_value(mixed $value,array $row): ?float {
    if (is_string($value)) {
        $value=trim($value);
        if ($row['days'] && preg_match('/^[0-9]{1,5}$/D',$value) && (int)$value<=TERMINAL_TARIFF_MAX_FREE_DAYS) {
            return (float)(int)$value;
        }
        if (!$row['days']) {
            if ($value==='') return null;
            $amount=workspace_trip_amount_minor($value);
            if ($amount!==null && $amount>0 && $amount<=99_999_999_999) return $amount/100;
        }
    }
    throw new ApiError('invalid_tariff_rate',$row['label'].' · '.($row['days'] ? 'Укажите целое число дней от 0 до '.TERMINAL_TARIFF_MAX_FREE_DAYS.'.' :
        'Укажите положительную ставку с точностью до копеек.'));
}

function workspace_trip_quick_tariff_save(array $body): array {
    $number=$body['row']??null;
    $revision=$body['revision']??null;
    $values=$body['values']??null;
    $request=$body['requestId']??null;
    if (!is_int($number) || $number<1 || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision) ||
        !is_string($request) || !preg_match('/^[a-f0-9-]{8,48}$/Di',$request) ||
        !is_array($values) || !$values || count($values)>100) throw new ApiError('invalid_tariff_rate','Проверьте ставки.');
    $actor=workspace_current_user()['id'];
    $request='trip-tariff:'.$request;
    return workspace_transaction(static function() use ($actor,$request,$number,$body,$revision,$values): array {
        $data=workspace_trip_quick_tariff_context($number,$body['dates']??[]);
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        if (!hash_equals($data['revision'],$revision) || array_diff_key($values,$data['rows'])) {
            throw new ApiError('revision_conflict','Редакция или параметры рейса изменились. Откройте настройки заново.',409);
        }
        ['terminal'=>$terminal,'catalogId'=>$catalogId,'size'=>$size]=$data;
        $patches=$before=$after=[];
        foreach ($values as $key=>$value) {
            $rate=$data['rows'][$key];
            $amount=workspace_trip_quick_tariff_value($value,$rate);
            if ($amount===$rate['amount']) continue;
            $patches[$rate['date']][$key]=[$size=>$amount];
            $before[]=['label'=>$rate['label'],'from'=>$rate['date'],'amount'=>$rate['amount']];
            $after[]=['label'=>$rate['label'],'from'=>$rate['date'],'amount'=>$amount];
        }
        if ($patches) {
            $sequence=workspace_audit(['category'=>'management','action'=>'edit','label'=>'Тарифы терминала',
                'before'=>['terminalId'=>$terminal,'size'=>$size,'rates'=>$before],
                'after'=>['terminalId'=>$terminal,'size'=>$size,'rates'=>$after],'requestId'=>$request]);
            foreach ($patches as $date=>$rates) {
                workspace_terminal_tariff_write_revision($catalogId,$terminal,['patches'=>$rates],$date,$sequence);
            }
            workspace_event('terminal-tariffs.changed',['catalogId'=>$catalogId,'terminals'=>[$terminal],
                'from'=>min(array_keys($patches)),'requestId'=>$request]);
        }
        $result=['changed'=>(bool)$patches];
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$request,wjson($result)]);
        return $result;
    },true);
}
