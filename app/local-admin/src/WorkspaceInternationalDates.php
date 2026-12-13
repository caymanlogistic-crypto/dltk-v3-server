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
    $days=workspace_international_order_groups($table,$ids);
    $unknown=array_filter(['undated'=>$days['undated']??[],'ambiguous'=>$days['ambiguous']??[]]);
    unset($days['undated'],$days['ambiguous']);
    ksort($days,SORT_STRING);
    $months=['ЯНВАРЬ','ФЕВРАЛЬ','МАРТ','АПРЕЛЬ','МАЙ','ИЮНЬ','ИЮЛЬ','АВГУСТ','СЕНТЯБРЬ','ОКТЯБРЬ','НОЯБРЬ','ДЕКАБРЬ'];
    $ordered=$markers=[];
    foreach ($unknown+$days as $day=>$group) {
        $marker=['rowId'=>$group[0],'count'=>count($group),'key'=>$day,'label'=>''];
        if (isset($days[$day])) {
            $marker['month']=substr($day,0,7);
            $marker['label']=$months[(int)substr($day,5,2)-1].' '.substr($day,2,2);
        }
        $markers[]=$marker;
        array_push($ordered,...$group);
    }
    return ['rowIds'=>$ordered,'tripDateGroups'=>$markers,'tripDateToday'=>workspace_trip_today()->format('Y-m-d')];
}

/** In a filtered view, apply the same saved ranks to the visible subset. */
function workspace_international_order_groups(array $table,array $ids): array {
    $groups=[];
    foreach (array_chunk($ids,1000) as $batch) {
        $placeholders=implode(',',array_fill(0,count($batch),'?'));
        foreach (wquery("SELECT row_num,JSON_EXTRACT(values_json,?) AS order_date FROM records
            WHERE table_id=? AND archived=0 AND row_num IN ($placeholders)",
            ['$.'.WORKSPACE_INTERNATIONAL_ORDER_DATE,$table['id'],...$batch]) as $record) {
            $day=workspace_international_order_day(json_decode($record['order_date']??'null',true));
            $groups[$day][]=(int)$record['row_num'];
        }
    }
    foreach ($groups as &$members) sort($members,SORT_NUMERIC);
    unset($members);
    return workspace_trip_row_order_apply($groups,$table['id']);
}
