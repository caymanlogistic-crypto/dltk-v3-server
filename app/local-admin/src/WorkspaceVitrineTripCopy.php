<?php
declare(strict_types=1);

function vitrine_trip_client_copy_allowed(): bool {
    return (bool)array_intersect(['manager','directory_senior_manager'],workspace_current_role_codes());
}

function vitrine_trip_client_copy(int $number,bool $archive): array {
    $table=workspace_trip_view_grid(workspace_table());
    if ($table['slug']!=='vyvoz' || !vitrine_trip_client_copy_allowed()) {
        throw new ApiError('forbidden','Копирование данных для клиента доступно менеджерам.',403);
    }
    $row=vitrine_data([$number],$archive,table:$table,includeViewOptions:false)['rows'][0]??null;
    if (!$row || $row['rowIndex']!==$number) throw new ApiError('not_found','Рейс не найден.',404);
    $sections=vitrine_trip_driver_sections($table,$row);
    return ['text'=>vitrine_trip_client_copy_text($row,$sections)];
}

function vitrine_trip_client_copy_slot(string $value): string {
    $slot=vitrine_slot_input($value);
    if ($slot===null || !preg_match('/^с (\d{2}) до (\d{2}) - (\d{2}\.\d{2}\.)(\d{2})$/uD',$slot,$parts)) {
        return $slot??$value;
    }
    [, $from,$to,$dayMonth,$year]=$parts;
    return "{$dayMonth}20$year с $from:00 до $to:00";
}

function vitrine_trip_client_copy_text(array $row,array $sections): string {
    $fields=['F'=>'Дата доставки','G'=>'Время доставки','C'=>'Слот','H'=>'Номер КТК','I'=>'Футовость',
        'J'=>'Вес (брутто)','K'=>'Адрес выгрузки','L'=>'Контакт на выгрузке','M'=>'Сдача порожнего КТК'];
    $lines=[];
    foreach ($fields as $column=>$label) {
        if (!isset($row['kinds'][$column])) continue;
        $value=trim(workspace_string($row['values'][$column]??''));
        $value=match ($column) {
            'F'=>($date=vitrine_compact_input($value,'date')) ? substr($date,0,6).'20'.substr($date,6) : $value,
            'G'=>vitrine_time_range_input($value)??$value,
            'C'=>vitrine_trip_client_copy_slot($value),
            'I'=>ctype_digit($value) ? $value.' футов' : $value,
            'J'=>($weight=vitrine_compact_input($value,'decimal-weight')) ? $weight.' кг' : $value,
            'L'=>preg_replace('/^контакт(?:ы)? на (?:выгрузке|складе)\s*:?\s*/iu','',$value)??$value,
            default=>$value,
        };
        $lines[]="$label: ".($value==='' ? '—' : $value);
    }

    $trip=[];
    if (isset($row['kinds']['O'])) {
        $transport=$sections['Автотранспорт']??[];
        [$tractor,$trailer]=array_pad(preg_split('~\s*/\s*~u',$transport['Машина']??'',2),2,'');
        foreach (['Тягач'=>[$transport['Марка тягача']??'',$tractor],
            'Полуприцеп'=>[$transport['Марка полуприцепа']??'',$trailer]] as $label=>$parts) {
            $vehicle=implode(', ',array_filter(array_map('trim',$parts),'strlen'));
            if ($vehicle!=='') $trip[]="$label: $vehicle";
        }
    }
    $driverLabels=['Водитель'=>['ФИО'=>'Водитель','Телефоны'=>'Телефон водителя','Дата рождения'=>'Дата рождения'],
        'Паспорт'=>['Серия и номер паспорта','Кем выдан паспорт','Дата выдачи паспорта','Код подразделения'],
        'Водительское удостоверение'=>['Серия и номер ВУ','Дата выдачи ВУ','ВУ действует до']];
    foreach ($driverLabels as $title=>$labels) {
        foreach ($labels as $key=>$label) {
            $field=is_int($key) ? $label : $key;
            if (!array_key_exists($field,$sections[$title]??[])) continue;
            $value=trim(workspace_string($sections[$title][$field]));
            $trip[]="$label: ".($value==='' ? '—' : $value);
        }
    }
    return implode("\n\n",array_filter([implode("\n",$lines),implode("\n",$trip)],'strlen'));
}
