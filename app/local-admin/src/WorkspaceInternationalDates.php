<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripDates.php';

function workspace_international_order_day(mixed $raw): string {
    if ($raw===null || (is_string($raw) && trim($raw)==='')) return 'undated';
    if (is_int($raw) || is_float($raw)) return workspace_trip_date_key($raw) ?? 'ambiguous';
    if (!is_string($raw)) return 'ambiguous';

    $value=trim($raw);
    $clock='(?:[ T](?:[01]?[0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9](?:\.[0-9]{1,6})?)?)?';
    if (preg_match('~^(20[0-9]{2})-([0-9]{2})-([0-9]{2})'.$clock.'$~D',$value,$date)) {
        [, $year,$month,$day]=$date;
    } elseif (preg_match('~^([0-9]{1,2})([./])([0-9]{1,2})\2((?:20)?[0-9]{2})'.$clock.'$~D',$value,$date)) {
        [, $day,,$month,$year]=$date;
        if (strlen($year)===2) $year='20'.$year;
    } else {
        return 'ambiguous';
    }

    return checkdate((int)$month,(int)$day,(int)$year) ? sprintf('%04d-%02d-%02d',$year,$month,$day) : 'ambiguous';
}

function workspace_international_date_order(array $table,array $ids): array {
    if (!workspace_can('field',WORKSPACE_INTERNATIONAL_ORDER_DATE,'view',$table['id'])) {
        return ['rowIds'=>array_reverse($ids)];
    }
    $fields=array_values(array_filter(WORKSPACE_INTERNATIONAL_MONTH_FIELDS,
        static fn(string $column): bool=>workspace_can('field',$column,'view',$table['id'])));
    [$days,$activity]=workspace_international_order_groups($table,$ids,$fields);
    $unknown=array_filter(['undated'=>$days['undated']??[],'ambiguous'=>$days['ambiguous']??[]]);
    unset($days['undated'],$days['ambiguous']);
    ksort($days,SORT_STRING);
    $months=['ЯНВАРЬ','ФЕВРАЛЬ','МАРТ','АПРЕЛЬ','МАЙ','ИЮНЬ','ИЮЛЬ','АВГУСТ','СЕНТЯБРЬ','ОКТЯБРЬ','НОЯБРЬ','ДЕКАБРЬ'];
    $orderCounts=[];
    foreach ($days as $day=>$group) {
        $month=substr($day,0,7);
        $orderCounts[$month]=($orderCounts[$month]??0)+count($group);
    }
    $summaries=[];
    $ordered=$markers=[];
    foreach ($unknown+$days as $day=>$group) {
        $marker=['rowId'=>$group[0],'count'=>count($group),'key'=>$day,'label'=>''];
        if (isset($days[$day])) {
            $marker['month']=substr($day,0,7);
            $month=$marker['month'];
            $marker['summary']=$summaries[$month]??=workspace_international_month_summary($orderCounts[$month],$activity[$month]??[],$fields);
            $marker['label']=$months[(int)substr($day,5,2)-1].' '.substr($day,2,2);
        }
        $markers[]=$marker;
        array_push($ordered,...$group);
    }
    return ['rowIds'=>$ordered,'tripDateGroups'=>$markers,'tripDateToday'=>workspace_trip_today()->format('Y-m-d')];
}

/** In a filtered view, apply the same saved ranks to the visible subset. */
function workspace_international_order_groups(array $table,array $ids,array $activityFields): array {
    $groups=$activity=[];
    require_once __DIR__.'/WorkspaceVitrineCatalogLinks.php';
    $bindings=vitrine_international_activity_catalogs($table);
    $select=$parameters=[];
    foreach ([WORKSPACE_INTERNATIONAL_ORDER_DATE,...$activityFields] as $field) {
        $value='JSON_EXTRACT(r.values_json,?)';
        $catalog=$bindings[$field]??null;
        if ($catalog!==null) {
            $value="COALESCE((SELECT JSON_QUOTE(e.name) FROM record_references rr
                JOIN catalog_entries e ON e.id=rr.entry_id AND e.catalog_id=?
                WHERE rr.record_id=r.id AND rr.field_key=?),$value)";
            array_push($parameters,$catalog,$field);
        }
        $select[]=$value." AS `$field`";
        $parameters[]='$.'.$field;
    }
    $columns=implode(',',$select);
    foreach (array_chunk($ids,1000) as $batch) {
        $placeholders=implode(',',array_fill(0,count($batch),'?'));
        foreach (wquery("SELECT row_num,$columns FROM records r
            WHERE table_id=? AND archived=0 AND row_num IN ($placeholders)",
            [...$parameters,$table['id'],...$batch]) as $record) {
            $day=workspace_international_order_day(json_decode($record[WORKSPACE_INTERNATIONAL_ORDER_DATE]??'null',true));
            $groups[$day][]=(int)$record['row_num'];
            if ($day==='undated' || $day==='ambiguous') continue;
            $values=[];
            foreach ($activityFields as $field) $values[$field]=json_decode($record[$field]??'null',true);
            $month=substr($day,0,7);
            $activity[$month]??=[];
            workspace_international_add_month_activity($activity[$month],$values);
        }
    }
    foreach ($groups as &$members) sort($members,SORT_NUMERIC);
    unset($members);
    return [workspace_trip_row_order_apply($groups,$table['id']),$activity];
}

function workspace_international_add_month_activity(array &$activity,array $values): void {
    $quantity=$values['M']??null;
    if ((is_int($quantity) || is_float($quantity) || is_string($quantity)) &&
        preg_match('/^[0-9]{1,9}$/D',trim((string)$quantity))) {
        $quantity=(int)$quantity;
        $activity['containers']=($activity['containers']??0)+$quantity;
        if ($quantity>0 && array_key_exists('L',$values)) {
            $type=workspace_international_activity_text($values['L']);
            $type=match ($type) {'20'=>'20′','40'=>'40′',''=>'Тип не указан',default=>$type};
            $activity['containerTypes'][$type]=($activity['containerTypes'][$type]??0)+$quantity;
        }
    }

    $mark=$values['W']??null;
    $pickup=is_bool($mark) ? (string)(int)$mark : mb_strtolower(workspace_international_activity_text($mark));
    $pickup=explode(' · ',$pickup,2)[0];
    if (in_array($pickup,['да','есть','1','true','+','нет','0','false','-'],true)) {
        $activity['pickup']=($activity['pickup']??0)+(int)in_array($pickup,['да','есть','1','true','+'],true);
    }

    if (array_key_exists('R',$values)) {
        $type=workspace_international_activity_text($values['R']);
        $label=match (mb_strtoupper($type)) {
            'SEA'=>'Море','RAIL'=>'ЖД','S+R'=>'Море + ЖД','AIR'=>'Авиа',
            'FTL'=>'Авто (целиком)','LTL'=>'Сборное авто','LCL'=>'Сборный груз',
            'LCL SEA'=>'Сборный морем','LCL RAIL'=>'Сборный по ЖД',
            'FTL TIR'=>'Авто TIR (целиком)','LTL TIR'=>'Сборное авто TIR',
            ''=>'Тип не указан',default=>$type,
        };
        $activity['transport'][$label]=($activity['transport'][$label]??0)+1;
    }
}

function workspace_international_activity_text(mixed $value): string {
    return is_scalar($value) ? trim(preg_replace('/\s+/u',' ',(string)$value)??'') : '';
}

function workspace_international_month_summary(int $orders,array $activity,array $fields): string {
    $format=function (array $totals): string {
        ksort($totals,SORT_NATURAL|SORT_FLAG_CASE);
        arsort($totals,SORT_NUMERIC);
        $items=[];
        foreach ($totals as $name=>$total) $items[]=$name." ".$total;
        return implode(', ',$items);
    };
    $parts=["Заявок $orders"];
    if (in_array('M',$fields,true)) {
        $containers="Контейнеров ".($activity['containers']??'—');
        if (!empty($activity['containerTypes'])) $containers.=' ('.$format($activity['containerTypes']).')';
        $parts[]=$containers;
    }
    if (in_array('W',$fields,true)) $parts[]="Автовывоз ДЛТК ".($activity['pickup']??'—');
    if (!empty($activity['transport'])) $parts[]='По видам перевозки — '.$format($activity['transport']);
    return implode(' · ',$parts);
}
