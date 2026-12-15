<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalStorage.php';
require_once __DIR__.'/WorkspaceTripMargin.php';

const WORKSPACE_TRIP_TERMINAL_FIELDS = [
    'BA'=>true,'BB'=>true,'BC'=>true,'BD'=>true,'BE'=>true,'BF'=>true,
    'BG'=>true,'BH'=>true,'BI'=>true,'BJ'=>true,'BK'=>true,'BL'=>true,
];
const WORKSPACE_TRIP_TERMINAL_FIELDS_NOTE = 'Терминальные поля доступны для постановки с «(Д)».';
const WORKSPACE_TRIP_TERMINAL_FIELDS_PLACEHOLDER = '—';
const WORKSPACE_TRIP_STORAGE_DATES = ['BA'=>'закрытие','BB'=>'выпуск','BD'=>'убытие'];
const WORKSPACE_TRIP_SVH_INPUTS = ['E','I','BA','BB','AZ'];
const WORKSPACE_TRIP_STORAGE_INPUTS = [...WORKSPACE_TRIP_SVH_INPUTS,'BD'];
const WORKSPACE_TRIP_STORAGE_FIELDS = ['BC','BE','BF'];
const WORKSPACE_TRIP_STORAGE_PERIODS = ['BC'=>'before_clearance','BE'=>'after_clearance'];
const WORKSPACE_TRIP_STORAGE_OVERRIDE_LIMIT = 99_999_999_999_999;
const WORKSPACE_TRIP_STORAGE_MAX_DAYS = 36_600;
const WORKSPACE_TRIP_CHARGE_FIELDS = ['BG','BH','BI','BJ','BK'];
const WORKSPACE_TRIP_SERVICE_CATALOG_COLUMNS = ['CJ','CK','CL','CM','CN'];
const WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS = ['DN','DO'];
const WORKSPACE_TRIP_SERVICE_NEW_COLUMNS = [...WORKSPACE_TRIP_SERVICE_CATALOG_COLUMNS,...WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS];
const WORKSPACE_TRIP_SERVICE_FIELDS = [...WORKSPACE_TRIP_CHARGE_FIELDS,...WORKSPACE_TRIP_SERVICE_NEW_COLUMNS];
const WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS = [
    'CO'=>'train', 'CP'=>'wagon', 'CQ'=>'inspection-10-50', 'CR'=>'inspection-50-80', 'CS'=>'inspection-100',
];
const WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN = 'CT';
const WORKSPACE_TRIP_SERVICE_EXTRAS_FIELDS = ['BG','CJ','CK','BH','CL','CM','BI','CN',...WORKSPACE_TRIP_MANUAL_SERVICE_COLUMNS];
const WORKSPACE_TRIP_SERVICE_RESULT_NOTE = 'Откройте услуги терминала в столбце «Итог ТО».';

const WORKSPACE_TRIP_TOTAL_FIELDS = [
    'BL'=>['BF','BG','BH','BI','BJ','BK'], 'BO'=>['BM','BN'], 'BR'=>['BP','BQ'],
    'BU'=>['BO','BR','BS','BT'], 'BV'=>['BL','BU'],
];
const WORKSPACE_TRIP_CALC_INPUTS = [
    'BG'=>'money','BH'=>'money','BI'=>'money','BJ'=>'money','BK'=>'money',
    'BM'=>'number','BN'=>'money','BP'=>'number','BQ'=>'money','BS'=>'money','BT'=>'money',
];

function workspace_trip_storage_enabled(array $table): bool {
    if ($table['slug']!=='vyvoz') return false;
    $labels=array_column($table['columns'],'label','letter');
    foreach (['E'=>'постановка','I'=>'тип','AZ'=>'гтд/втт']+WORKSPACE_TRIP_STORAGE_DATES as $key=>$label) {
        if (mb_strtolower(trim($labels[$key]??''))!==$label) return false;
    }
    return in_array(mb_strtolower(trim($labels['BF']??'')),['хранен','хранение'],true);
}

function workspace_trip_terminal_fields_blocked(mixed $label): bool {
    $name=trim(workspace_string($label));
    return $name!=='' && workspace_terminal_tariff_base($name)===$name;
}

function workspace_trip_terminal_fields_require(bool $blocked): void {
    if ($blocked) throw new ApiError('terminal_fields_unavailable',WORKSPACE_TRIP_TERMINAL_FIELDS_NOTE,403);
}

function workspace_trip_calc_input(string $value): string {
    if (trim($value)==='') return '';
    $minor=workspace_trip_amount_minor($value);
    if ($minor===null) throw new ApiError('invalid_trip_amount','Введите число с точностью до двух знаков после запятой.');
    return workspace_trip_amount_label($minor);
}

function workspace_trip_storage_catalog(array $table,array $columns,array $links): ?int {
    $visible=array_column($columns,'letter');
    if (!workspace_trip_storage_enabled($table) || ($links['E']['kind']??null)!=='terminals-main'
        || array_diff(WORKSPACE_TRIP_SVH_INPUTS,$visible)
        || (!in_array('BC',$visible,true) && array_diff(['BD','BF'],$visible))) return null;
    $catalogId=$links['E']['id'];
    return workspace_can('catalog',(string)$catalogId,'view',$table['id']) ? $catalogId : null;
}

function workspace_trip_storage_date(mixed $value): ?string {
    if (is_int($value) || is_float($value)) {
        $value=display_cell(['effectiveValue'=>['numberValue'=>floor($value)],
            'effectiveFormat'=>['numberFormat'=>['type'=>'DATE']]]);
    }
    $date=is_string($value) ? vitrine_compact_input($value,'date') : null;
    if ($date===null || $date==='') return null;
    [$day,$month,$year]=explode('.',$date);
    return "20$year-$month-$day";
}

function workspace_trip_storage_window_dates(array $values): array {
    $closed=$values['BA']??null;
    $released=workspace_trip_storage_date($values['BB']??null);
    $directArrival=trim(workspace_string($closed))===''
        && workspace_trip_storage_mode(workspace_string($values['AZ']??''))==='ГТД';
    return [$directArrival ? $released : workspace_trip_storage_date($closed),$released,$directArrival];
}

function workspace_trip_storage_tariff_source(int $catalogId): array {
    static $sources=[];
    return $sources[$catalogId]??=workspace_terminal_tariff_source($catalogId);
}

function workspace_trip_storage_tariff_terminal(array $values,array $references,int $catalogId,array $catalog): ?int {
    $id=($references['E']['catalogId']??null)===$catalogId ? $references['E']['id']
        : ($catalog['names'][vitrine_catalog_key(workspace_string($values['E']??''))]??null);
    return $catalog['ids'][$id]??null;
}

function workspace_trip_storage_includes_release_day(array $catalog,int $terminal): bool {
    foreach (['орехово-зуево (д)','орехово-зуево'] as $name) {
        $id=$catalog['names'][$name]??null;
        if ($id!==null && ($catalog['ids'][$id]??null)===$terminal) return true;
    }
    return false;
}

function workspace_trip_storage_result(
    array $values,array $references,int $catalogId,bool $fullAccess,bool $includeBreakdown=false,?int $clientFreeDays=null,
    array $overrides=[],?int $clientSvhFreeDays=null,?string $storedStorageAmount=null
): array {
    $legacy=workspace_string($values['BF']??'');
    [$closed,$released,$directArrival]=workspace_trip_storage_window_dates($values);
    if ($directArrival && $fullAccess) {
        $legacy=$storedStorageAmount??$legacy;
        $storedTerminalAmount=workspace_trip_amount_minor($legacy);
        if ($storedTerminalAmount!==null) return ['value'=>$legacy,'storedTerminalAmount'=>$storedTerminalAmount,
            'label'=>'Сумма хранения из исходной таблицы. Разбивка по дням недоступна.'];
    }
    $required=$directArrival ? ['E','I','BB'] : ['E','I','BA','BB'];
    foreach ($required as $key) {
        if (trim(workspace_string($values[$key]??''))!=='') continue;
        return ['value'=>$legacy,'label'=>$directArrival
            ? 'Укажите терминал, тип контейнера и дату прибытия в поле «Выпуск».'
            : 'Укажите терминал, тип контейнера, закрытие и выпуск.'];
    }

    if ($closed===null || $released===null || $closed>$released) {
        return ['value'=>$legacy,'label'=>$directArrival ? 'Проверьте дату прибытия в поле «Выпуск».'
            : 'Проверьте даты закрытия и выпуска.'];
    }
    $departure=$fullAccess ? ($values['BD']??null) : null;
    $departed=workspace_trip_storage_date($departure);
    $departureLabel=$fullAccess ? 'Укажите дату убытия для полного расчёта хранения.' : 'Расчёт хранения недоступен.';
    if (($departed!==null && $departed<$released)
        || ($departed===null && trim(workspace_string($departure))!=='')) {
        $departed=null;
        $departureLabel='Проверьте дату убытия. Она должна быть не раньше выпуска.';
    }
    if (!preg_match('/^(20|40|45)(?:\s*(?:ф(?:ут(?:а|ов)?)?\.?|ft|\x27|DC|HC|DV|PW|OT|FR|RF))?$/iuD',
        trim(workspace_string($values['I'])),$size)) {
        return ['value'=>$legacy,'label'=>'Укажите размер контейнера: 20, 40 или 45 футов.'];
    }

    static $tariffs=[];
    $source=workspace_trip_storage_tariff_source($catalogId);
    $catalog=$source['catalog'];
    $terminal=workspace_trip_storage_tariff_terminal($values,$references,$catalogId,$catalog);
    if ($terminal===null) {
        return ['value'=>$legacy,'label'=>'Выберите терминал постановки из справочника.'];
    }
    $includeReleaseOnSameDay=$directArrival
        || ($closed===$released && workspace_trip_storage_includes_release_day($catalog,$terminal));
    $editions=workspace_terminal_tariff_edition_dates($source['offers'],$source['savedRevisions'],$catalog,(string)$terminal);
    $mode=workspace_trip_tariff_mode(workspace_string($values['AZ']??''));
    $rowsAt=static function(string $date) use ($catalogId,$source,$terminal,$editions,&$tariffs): array {
        foreach ($editions as $edition) {
            if ($edition>$date) continue;
            $data=$tariffs[$catalogId][$edition]??=workspace_terminal_tariff_data($catalogId,$edition,null,$source);
            return $data['terminals'][$terminal]['rows']??[];
        }
        return [];
    };
    try {
        try {
            $calculation=workspace_terminal_storage_calculate($closed,$released,$departed,(int)$size[1],
                $editions,$rowsAt,$mode,includeReleaseOnSameDay:$includeReleaseOnSameDay);
        } catch (ApiError $error) {
            if ($departed===null) throw $error;
            $calculation=workspace_terminal_storage_calculate($closed,$released,null,(int)$size[1],$editions,$rowsAt,$mode);
            $departed=null;
            $departureLabel=$legacy==='' ? $error->publicMessage : 'Сумма из исходной таблицы. '.$error->publicMessage;
        }
        [$total,$days]=workspace_trip_storage_adjusted_total($calculation,$overrides);
        if ($departed===null) unset($days['BE']);
        if ($departed===null) return ['value'=>$legacy,'days'=>$days,'label'=>$departureLabel];
        $result=['value'=>workspace_trip_amount_label($total),'days'=>$days,
            'label'=>isset($overrides['terminal:BC']) || isset($overrides['terminal:BE'])
                ? 'Хранение учитывает ручные правки в окне «Услуги терминала».'
                : 'Хранение рассчитывается автоматически по тарифам терминала.'];
        if ($includeBreakdown) {
            $result['breakdown']=$calculation;
        }
        if ($clientFreeDays!==null) {
            try {
                $result['clientBreakdown']=workspace_terminal_storage_calculate($closed,$released,$departed,(int)$size[1],
                    $editions,$rowsAt,$mode,$clientFreeDays,$clientSvhFreeDays,$includeReleaseOnSameDay);
            } catch (ApiError $error) {
                $result['clientMessage']=$error->publicMessage;
            }
        }
        return $result;
    } catch (ApiError $error) {
        return ['value'=>$legacy,'label'=>$legacy==='' ? $error->publicMessage : 'Сумма из исходной таблицы. '.$error->publicMessage];
    }
}

function workspace_trip_storage_adjusted_total(array $calculation,array $overrides,string $scope='terminal'): array {
    [$amounts,$days]=workspace_trip_storage_adjusted_parts($calculation,$overrides,$scope);
    return [array_sum($amounts),$days];
}

function workspace_trip_storage_adjusted_parts(array $calculation,array $overrides,string $scope): array {
    $days=$amounts=array_fill_keys(array_keys(WORKSPACE_TRIP_STORAGE_PERIODS),0);
    $columns=array_flip(WORKSPACE_TRIP_STORAGE_PERIODS);
    foreach ($calculation['segments'] as $segment) {
        if ($segment['rate']<=0) continue;
        $column=$columns[$segment['stage']];
        $days[$column]+=$segment['days'];
        $amounts[$column]+=$segment['amount'];
    }
    foreach (WORKSPACE_TRIP_STORAGE_PERIODS as $column=>$_) {
        $lines=$overrides[$scope.':'.$column]??null;
        if ($lines===null) continue;
        $days[$column]=array_sum(array_column($lines,'days'));
        $amounts[$column]=array_sum(array_map(static fn(array $line): int=>$line['days']*($line['rate']??0),$lines));
    }
    return [$amounts,array_map(static fn(int $amount): string=>(string)$amount,$days)];
}

function workspace_trip_total_fields(bool $services,bool $serviceExtras=false): array {
    $fields=WORKSPACE_TRIP_TOTAL_FIELDS;
    if ($services) array_push($fields['BL'],...WORKSPACE_TRIP_SERVICE_NEW_COLUMNS);
    if ($serviceExtras) $fields[WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN]=WORKSPACE_TRIP_SERVICE_EXTRAS_FIELDS;
    return $fields;
}

function workspace_trip_calculation_columns(?int $storageCatalog,array $visible,bool $services=false,bool $serviceExtras=false): array {
    $columns=[];
    foreach (WORKSPACE_TRIP_STORAGE_FIELDS as $key) {
        $inputs=$key==='BC' ? WORKSPACE_TRIP_SVH_INPUTS : WORKSPACE_TRIP_STORAGE_INPUTS;
        $required=$key==='BC' ? $inputs : [...$inputs,'BF'];
        $enabled=$storageCatalog!==null && !array_diff($required,$visible);
        $columns[$key]=['source'=>'Тарифы терминалов','empty'=>!$enabled
            ? 'Расчёт хранения недоступен.' : ($key==='BC' ? 'Укажите терминал, тип контейнера, закрытие и выпуск.'
                : 'Укажите терминал, тип контейнера, закрытие, выпуск и убытие.'),
            'field'=>$enabled ? implode(' ',$inputs) : ''];
    }
    $dependencies=[];
    foreach (workspace_trip_total_fields($services,$serviceExtras) as $key=>$fields) {
        $inputs=$fields;
        foreach ($fields as $field) {
            array_push($inputs,...($dependencies[$field]??($field==='BF' ? WORKSPACE_TRIP_STORAGE_INPUTS : [])));
        }
        $dependencies[$key]=array_unique($inputs);
        $totalAccess=$services && $key==='BV' ? array_unique([...$fields,...WORKSPACE_TRIP_SERVICE_NEW_COLUMNS]) : $fields;
        $columns[$key]=['source'=>'Расчёт рейса','empty'=>'Заполните данные для расчёта.',
            'field'=>array_diff($totalAccess,$visible) ? '' : implode(' ',$dependencies[$key])];
    }
    return array_intersect_key($columns,array_fill_keys($visible,true));
}

function workspace_trip_apply_totals(array &$values,array $columns,bool $services=false,bool $savedServices=false): void {
    $serviceExtras=isset($columns[WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN]);
    if ($serviceExtras) $values[WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN]='';
    if ($services && $savedServices) {
        foreach (['BL','BV'] as $field) {
            if (!empty($columns[$field]['field'])) $values[$field]='';
        }
    }
    foreach (workspace_trip_total_fields($services,$serviceExtras) as $key=>$fields) {
        if (empty($columns[$key]['field'])) continue;
        $amounts=[];
        $filled=false;
        foreach ($fields as $field) {
            $raw=$values[$field]??'';
            $empty=$raw===null || trim(workspace_string($raw))==='';
            $amounts[]=$empty ? 0 : workspace_trip_amount_minor($raw);
            $filled=$filled || !$empty;
        }
        if (!$filled || in_array(null,$amounts,true)) continue;
        if (in_array($key,['BO','BR'],true)) {
            $scaled=$amounts[0]*$amounts[1];
            if (!is_int($scaled)) continue;
            $total=intdiv($scaled,100)+(abs($scaled%100)>=50 ? ($scaled<=>0) : 0);
        } else {
            $total=array_sum($amounts);
        }
        if (is_int($total)) $values[$key]=workspace_trip_amount_label($total);
    }
}
