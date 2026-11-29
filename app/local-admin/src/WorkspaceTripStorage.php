<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalStorage.php';
require_once __DIR__.'/WorkspaceTripMargin.php';

const WORKSPACE_TRIP_STORAGE_DATES = ['BA'=>'закрытие','BB'=>'выпуск','BD'=>'убытие'];
const WORKSPACE_TRIP_STORAGE_REQUIRED = ['E','I','BA','BB','BD'];
const WORKSPACE_TRIP_STORAGE_INPUTS = [...WORKSPACE_TRIP_STORAGE_REQUIRED,'AZ'];
const WORKSPACE_TRIP_STORAGE_FIELDS = ['BC','BE','BF'];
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

function workspace_trip_storage_mode(mixed $value): string {
    $mode=mb_strtoupper(trim(workspace_string($value)));
    return in_array($mode,TERMINAL_STORAGE_MODES,true) ? $mode : '';
}

function workspace_trip_calc_input(string $value): string {
    if (trim($value)==='') return '';
    $minor=workspace_trip_amount_minor($value);
    if ($minor===null) throw new ApiError('invalid_trip_amount','Введите число с точностью до двух знаков после запятой.');
    return workspace_trip_amount_label($minor);
}

function workspace_trip_storage_catalog(array $table,array $columns,array $links): ?int {
    if (!workspace_trip_storage_enabled($table) || ($links['E']['kind']??null)!=='terminals-main'
        || array_diff([...WORKSPACE_TRIP_STORAGE_INPUTS,'BF'],array_column($columns,'letter'))) return null;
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

function workspace_trip_storage_result(array $values,array $references,int $catalogId): array {
    $legacy=workspace_string($values['BF']??'');
    $result=['value'=>$legacy,'label'=>'Укажите терминал, тип контейнера, закрытие, выпуск и убытие.'];
    foreach (WORKSPACE_TRIP_STORAGE_REQUIRED as $key) {
        if (trim(workspace_string($values[$key]??''))==='') return $result;
    }

    $dates=array_map(static fn(string $key): ?string=>workspace_trip_storage_date($values[$key]),
        array_keys(WORKSPACE_TRIP_STORAGE_DATES));
    if (in_array(null,$dates,true) || $dates[0]>$dates[1] || $dates[1]>$dates[2]) {
        return ['value'=>$legacy,'label'=>'Проверьте даты. Порядок: закрытие, выпуск, убытие.'];
    }
    if (!preg_match('/^(20|40|45)(?:\s*(?:ф(?:ут(?:а|ов)?)?\.?|ft|\x27|DC|HC|DV|PW|OT|FR|RF))?$/iuD',
        trim(workspace_string($values['I'])),$size)) {
        return ['value'=>$legacy,'label'=>'Укажите размер контейнера: 20, 40 или 45 футов.'];
    }

    static $sources=[],$tariffs=[];
    $source=$sources[$catalogId]??=workspace_terminal_tariff_source($catalogId);
    $catalog=$source['catalog'];
    $id=($references['E']['catalogId']??null)===$catalogId ? $references['E']['id']
        : ($catalog['names'][vitrine_catalog_key(workspace_string($values['E']))]??null);
    if ($id===null || !isset($catalog['ids'][$id])) {
        return ['value'=>$legacy,'label'=>'Выберите терминал постановки из справочника.'];
    }
    $terminal=$catalog['ids'][$id];
    $editions=workspace_terminal_tariff_edition_dates($source['offers'],$source['savedRevisions'],$catalog,(string)$terminal);
    try {
        $mode=workspace_trip_storage_mode($values['AZ']??'');
        $calculation=workspace_terminal_storage_calculate($dates[0],$dates[1],$dates[2],(int)$size[1],$editions,
            static function(string $date) use ($catalogId,$source,$terminal,$editions,&$tariffs): array {
                foreach ($editions as $edition) {
                    if ($edition>$date) continue;
                    $data=$tariffs[$catalogId][$edition]??=workspace_terminal_tariff_data($catalogId,$edition,null,$source);
                    return $data['terminals'][$terminal]['rows']??[];
                }
                return [];
            },$mode);
        $paidDays=['before_clearance'=>0,'after_clearance'=>0];
        foreach ($calculation['segments'] as $segment) {
            if ($segment['rate']>0) $paidDays[$segment['stage']]+=$segment['days'];
        }
        return ['value'=>workspace_trip_amount_label($calculation['total']),
            'days'=>['BC'=>(string)$paidDays['before_clearance'],'BE'=>(string)$paidDays['after_clearance']],
            'label'=>'Хранение рассчитывается автоматически по тарифам терминала.'];
    } catch (ApiError $error) {
        return ['value'=>$legacy,'label'=>$legacy==='' ? $error->publicMessage : 'Сумма из исходной таблицы. '.$error->publicMessage];
    }
}

function workspace_trip_calculation_columns(?int $storageCatalog,array $visible): array {
    $columns=[];
    foreach (WORKSPACE_TRIP_STORAGE_FIELDS as $key) {
        $columns[$key]=['source'=>'Тарифы терминалов','empty'=>$storageCatalog===null
            ? 'Расчёт хранения недоступен.' : 'Укажите терминал, тип контейнера, закрытие, выпуск и убытие.',
            'field'=>$storageCatalog===null ? '' : implode(' ',WORKSPACE_TRIP_STORAGE_INPUTS)];
    }
    $dependencies=[];
    foreach (WORKSPACE_TRIP_TOTAL_FIELDS as $key=>$fields) {
        $inputs=$fields;
        foreach ($fields as $field) {
            array_push($inputs,...($dependencies[$field]??($field==='BF' ? WORKSPACE_TRIP_STORAGE_INPUTS : [])));
        }
        $dependencies[$key]=array_unique($inputs);
        $columns[$key]=['source'=>'Расчёт рейса','empty'=>'Заполните данные для расчёта.',
            'field'=>array_diff($fields,$visible) ? '' : implode(' ',$dependencies[$key])];
    }
    return array_intersect_key($columns,array_fill_keys($visible,true));
}

function workspace_trip_apply_totals(array &$values,array $columns): void {
    foreach (WORKSPACE_TRIP_TOTAL_FIELDS as $key=>$fields) {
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
