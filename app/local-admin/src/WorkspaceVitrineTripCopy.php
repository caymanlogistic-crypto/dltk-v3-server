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

function vitrine_trip_client_copy_text(array $row,array $sections): string {
    $values=[];
    foreach (['E','C','H','I','J','F','G','K','L'] as $column) {
        if (!isset($row['kinds'][$column])) continue;
        $value=trim(workspace_string($row['values'][$column]??''));
        $values[$column]=match ($column) {
            'C'=>vitrine_slot_input($value)??$value,
            'F'=>vitrine_compact_input($value,'date')??$value,
            'G'=>vitrine_time_range_input($value)??$value,
            'I'=>preg_match('/^([0-9]+)\h+футов?$/iuD',$value,$parts) ? $parts[1] : $value,
            'J'=>vitrine_compact_input(preg_replace('/\h*кг\.?$/iuD','',$value)??$value,'decimal-weight')??$value,
            'L'=>preg_replace('/^контакт(?:ы)?(?: на (?:выгрузке|складе)\s*:?\s*|\s*:\s*)/iu','',$value)??$value,
            default=>$value,
        };
    }

    $orDash=static fn(string $value): string=>$value==='' ? '—' : $value;
    $blocks=[];
    if (isset($values['E']) || isset($values['C'])) {
        $placement=implode(' ',array_filter([$values['E']??'',$values['C']??''],'strlen'));
        $blocks[]="Постановка:\n".$orDash($placement);
    }
    $delivery=[];
    if (isset($values['H']) || isset($values['I']) || isset($values['J'])) {
        $container=implode(' ',array_filter([$values['H']??'',$values['I']??'',$values['J']??''],'strlen'));
        $delivery[]=$orDash($container);
    }
    if (isset($values['F']) || isset($values['G'])) {
        $dateAndTime=implode(' ',array_filter([$values['F']??'',$values['G']??''],'strlen'));
        $delivery[]='Дата и время доставки: '.$orDash($dateAndTime);
    }
    foreach (['K'=>'Адрес доставки','L'=>'Контакт'] as $column=>$label) {
        if (isset($values[$column])) $delivery[]="$label: ".$orDash($values[$column]);
    }
    if ($delivery) $blocks[]=implode("\n",$delivery);

    $text=implode("\n\n",$blocks);
    $vehicle=isset($row['kinds']['O']) ? trim(workspace_string($sections['Автотранспорт']['Машина']??'')) : '';
    if ($vehicle!=='') {
        $vehicle=preg_replace('~\h*/\h*~u',' / ',$vehicle)??$vehicle;
        $text.=($text==='' ? '' : "\n\n\n").'Машина: '.$vehicle;
        $tractorBrand=trim(workspace_string($sections['Автотранспорт']['Марка тягача']??''));
        if ($tractorBrand!=='') $text.="\nМарка тягача: ".$tractorBrand;
    }

    $blocks=[$text];
    $driverLabels=[
        'Водитель'=>['ФИО','Телефоны','Дата рождения'],
        'Паспорт'=>['Серия и номер паспорта','Кем выдан паспорт','Дата выдачи паспорта','Код подразделения'],
        'Водительское удостоверение'=>['Серия и номер ВУ'],
    ];
    foreach ($driverLabels as $title=>$labels) {
        $lines=[];
        foreach ($labels as $label) {
            if (!array_key_exists($label,$sections[$title]??[])) continue;
            $value=trim(workspace_string($sections[$title][$label]));
            if ($label==='Дата рождения' && $value==='') continue;
            $lines[]="$label: ".$orDash($value);
        }
        if ($lines) $blocks[]=$title."\n".implode("\n",$lines);
    }
    return implode("\n\n",array_filter($blocks,'strlen'));
}
