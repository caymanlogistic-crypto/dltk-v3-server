<?php
declare(strict_types=1);

const WORKSPACE_ETRN_COMMON_DEFAULTS_KEY='trip_etrn_common_defaults';
const WORKSPACE_ETRN_COMMON_DEFAULT_FIELDS=[
    'cargoCondition','package','seal','weightMethod','mark','containerCode','loadingPlaces',
    'vehicleOwnership','vehicleMaxWeight','trailerOwnership','trailerMaxWeight','trailerCapacity',
];

function workspace_trip_etrn_common_defaults(bool $lock=false): array {
    $raw=wquery('SELECT value FROM workspace_meta WHERE `key`=?'.($lock ? ' FOR UPDATE' : ''),
        [WORKSPACE_ETRN_COMMON_DEFAULTS_KEY])->fetchColumn();
    $stored=json_decode((string)$raw,true);
    if (!is_array($stored)) return [];
    return array_filter(array_intersect_key($stored,array_fill_keys(WORKSPACE_ETRN_COMMON_DEFAULT_FIELDS,true)),
        static fn(mixed $value): bool=>is_string($value) && $value!=='');
}

function workspace_trip_etrn_common_default_value(string $field,string $value): string {
    if (!in_array($field,['vehicleMaxWeight','trailerMaxWeight','trailerCapacity'],true) || $value==='') return $value;
    [$whole,$fraction]=array_pad(explode('.',str_replace(',','.',$value),2),2,'');
    $whole=ltrim($whole,'0') ?: '0';
    $fraction=rtrim($fraction,'0');
    return $fraction==='' ? $whole : $whole.'.'.$fraction;
}

function workspace_trip_etrn_common_default_label(string $field,string $value): string {
    if ($field==='weightMethod') {
        return match ($value) {
            '01'=>'Взвешивание по общей массе',
            '02'=>'Взвешивание поосно',
            '03'=>'Расчётная масса груза',
            default=>$value,
        };
    }
    if (!in_array($field,['vehicleOwnership','trailerOwnership'],true)) return $value;
    return match ($value) {
        '1'=>'Собственность',
        '2'=>'Совместная собственность супругов',
        '3'=>'Аренда',
        '4'=>'Лизинг',
        '5'=>'Безвозмездное пользование',
        default=>$value,
    };
}

function workspace_trip_etrn_validate_common_default(string $name,string $value): void {
    workspace_trip_etrn_validate_draft_field($name,$value);
    if ($name==='weightMethod' && !in_array($value,['01','02','03'],true)) {
        throw new ApiError('etrn_field','Укажите способ определения массы: 01, 02 или 03.',422,['field'=>$name]);
    }
}

function workspace_trip_etrn_common_default_plan(array $fields,array $draft,array $values,array $edits): array {
    $plan=[];
    $stored=$draft['commonDefaults']??[];
    $applicableTransport=workspace_trip_etrn_default_transport(array_diff_key($values,WORKSPACE_ETRN_TRANSPORT_DEFAULTS),[]);
    foreach (WORKSPACE_ETRN_COMMON_DEFAULT_FIELDS as $name) {
        $before=$draft['editableDefaults'][$name]??null;
        $after=$edits[$name]??'';
        if (!isset($fields[$name]) || $fields[$name]['readOnly'] || $before===null || $before===''
            || $after==='' || $after!==($values[$name]??null)
            || (isset(WORKSPACE_ETRN_TRANSPORT_DEFAULTS[$name]) && !isset($applicableTransport[$name]))) continue;
        $before=$stored[$name]??$before;
        workspace_trip_etrn_validate_common_default($name,$after);
        $after=workspace_trip_etrn_common_default_value($name,$after);
        if (workspace_trip_etrn_common_default_value($name,$before)===$after) continue;
        $plan[$name]=[
            'kind'=>'default','label'=>$fields[$name]['label'],'directory'=>'Общие значения ЭТрН',
            'record'=>'Для будущих ЭТрН','before'=>workspace_trip_etrn_common_default_label($name,$before),
            'after'=>workspace_trip_etrn_common_default_label($name,$after),
            'storedBefore'=>$stored[$name]??null,'storedAfter'=>$after,
        ];
    }
    return $plan;
}

function workspace_trip_etrn_store_common_defaults(array $table,array $record,array $changes): void {
    if (!$changes) return;
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=value',
        [WORKSPACE_ETRN_COMMON_DEFAULTS_KEY,'{}']);
    $stored=workspace_trip_etrn_common_defaults(lock:true);
    foreach ($changes as $name=>$change) {
        if (($stored[$name]??null)!==$change['storedBefore']) {
            throw new ApiError('etrn_directory_changed','Общие значения ЭТрН изменились. Откройте список изменений заново.',409);
        }
        workspace_trip_etrn_validate_common_default($name,$change['storedAfter']);
        $stored[$name]=$change['storedAfter'];
    }
    wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($stored),WORKSPACE_ETRN_COMMON_DEFAULTS_KEY]);
    foreach ($changes as $change) {
        workspace_audit(['tableId'=>(int)$table['id'],'recordId'=>(int)$record['id'],'row'=>(int)$record['row_num'],'column'=>'DY',
            'label'=>'Общее значение ЭТрН · '.$change['label'],'before'=>$change['before'],'after'=>$change['after']]);
    }
}
