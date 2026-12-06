<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripDates.php';

const WORKSPACE_INTERNATIONAL_ORDER_DATE = 'C';
const WORKSPACE_INTERNATIONAL_DAY_DIVIDER_HEIGHT = 10;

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
    $days=[];
    foreach (array_chunk($ids,1000) as $batch) {
        $placeholders=implode(',',array_fill(0,count($batch),'?'));
        $rows=wquery("SELECT row_num,JSON_EXTRACT(values_json,?) AS order_date FROM records
            WHERE table_id=? AND archived=0 AND row_num IN ($placeholders)",
            ['$.'.WORKSPACE_INTERNATIONAL_ORDER_DATE,$table['id'],...$batch]);
        foreach ($rows as $row) {
            $day=workspace_international_order_day(json_decode($row['order_date'] ?? 'null',true));
            $days[$day][]=(int)$row['row_num'];
        }
    }
    $unknown=array_filter(['undated'=>$days['undated']??[],'ambiguous'=>$days['ambiguous']??[]]);
    unset($days['undated'],$days['ambiguous']);
    ksort($days,SORT_STRING);
    $ordered=$markers=[];
    foreach ($unknown+$days as $day=>$group) {
        sort($group,SORT_NUMERIC);
        $markers[]=['rowId'=>$group[0],'count'=>count($group),'key'=>$day,'label'=>''];
        array_push($ordered,...$group);
    }
    return ['rowIds'=>$ordered,'tripDateGroups'=>$markers,'tripDateToday'=>workspace_trip_today()->format('Y-m-d')];
}
