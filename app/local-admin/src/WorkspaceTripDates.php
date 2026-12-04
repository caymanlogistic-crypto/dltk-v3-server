<?php
declare(strict_types=1);

require_once __DIR__.'/Format.php';
require_once __DIR__.'/VitrineClipboard.php';
require_once __DIR__.'/WorkspaceTripRowOrder.php';

const WORKSPACE_TRIP_DAYS_AHEAD = 10;

function workspace_trip_date_key(mixed $raw): ?string {
    if (is_int($raw) || is_float($raw)) {
        $raw=display_cell(['effectiveValue'=>['numberValue'=>floor($raw)],
            'effectiveFormat'=>['numberFormat'=>['type'=>'DATE']]]);
    }
    if (!is_string($raw)) return null;
    $value=trim($raw);
    $date=vitrine_compact_input($value,'date');
    if ($date!==null && $date!=='') {
        [$day,$month,$year]=explode('.',$date);
        return "20$year-$month-$day";
    }
    // Some imported rows store a date range. Use its start only when a year is known.
    if (!preg_match('~^([0-9]{1,2})(?:[./]([0-9]{1,2})(?:[./]((?:20)?[0-9]{2}))?)?\.?\s*[-–—]\s*([0-9]{1,2})[./]([0-9]{1,2})(?:[./]((?:20)?[0-9]{2}))?\.?$~uD',$value,$match)) return null;
    [, $startDay,$startMonth,$startYear,$endDay,$endMonth]=$match;
    $endYear=$match[6]??'';
    if ($startYear==='' && $endYear==='') return null;
    $day=(int)$startDay;
    $month=(int)($startMonth!=='' ? $startMonth : $endMonth);
    $year=(int)($startYear!=='' ? $startYear : $endYear);
    if ($year<100) $year+=2000;
    $crossesYear=$month*100+$day > (int)$endMonth*100+(int)$endDay;
    if ($startYear==='' && $crossesYear) {
        if ($startMonth==='') return null;
        $year--;
    }
    $lastYear=$endYear==='' ? $year+(int)$crossesYear : (int)$endYear;
    if ($lastYear<100) $lastYear+=2000;
    if (!checkdate($month,$day,$year) || !checkdate((int)$endMonth,(int)$endDay,$lastYear)
        || $lastYear < $year+(int)$crossesYear) return null;
    return sprintf('%04d-%02d-%02d',$year,$month,$day);
}

function workspace_trip_date_group_key(mixed $raw): string {
    return workspace_trip_date_key($raw) ?? ($raw===null || (is_string($raw) && trim($raw)==='') ? 'undated' : 'ambiguous');
}

function workspace_trip_display_group(mixed $raw,mixed $placement): string {
    return is_string($placement) && ($placement==='undated' || $placement==='ambiguous'
        || workspace_trip_move_date_valid($placement)
        || (preg_match('/^1999-([0-9]{2})-([0-9]{2})$/D',$placement,$parts) && checkdate((int)$parts[1],(int)$parts[2],1999)))
        ? $placement : workspace_trip_date_group_key($raw);
}

function workspace_trip_update_loading_date(array &$values,string $date,bool $moveBetweenDays): void {
    if ($moveBetweenDays) {
        unset($values['tripClipboardDay']);
    } else {
        $placement=$values['tripClipboardDay']??null;
        $currentDay=workspace_trip_display_group($values['F']??null,$placement);
        if ($currentDay!==workspace_trip_display_group($date,$placement)) {
            $values['tripClipboardDay']=$currentDay;
        }
    }
    $values['F']=$date;
}

function workspace_trip_day_draft_date(int $row): ?string {
    if (!preg_match('/^-(20[0-9]{2})([0-9]{2})([0-9]{2})(?:[12]|0[1-9]|10|00[1-9][0-9]|0[1-9][0-9]{2}|[1-9][0-9]{3,6})$/D',(string)$row,$parts)) return null;
    [, $year, $month, $day]=$parts;
    return checkdate((int)$month,(int)$day,(int)$year) ? "$year-$month-$day" : null;
}

function workspace_trip_is_general_draft(int $row): bool {
    return $row<0 && $row>=-999999999;
}

function workspace_trip_draft_key(mixed $row): bool {
    return is_int($row) && (workspace_trip_is_general_draft($row) || workspace_trip_day_draft_date($row)!==null);
}

function workspace_trip_day_draft_value(array $table,int $row,mixed $anchor): ?string {
    if (workspace_trip_is_general_draft($row)) {
        if (!in_array($row,workspace_trip_general_draft_keys($table['id']),true)) workspace_trip_slot_conflict();
        return null;
    }
    $date=workspace_trip_day_draft_date($row);
    if ($table['slug']!=='vyvoz' || $date===null) {
        throw new ApiError('invalid_trip_day','Проверьте дату новой строки рейса.');
    }
    workspace_require('field','F','view',$table['id']);
    workspace_require('field','F','edit',$table['id']);
    if (is_int($anchor) && $anchor>1) {
        $record=wquery("SELECT JSON_EXTRACT(values_json,'$.F') AS trip_date,
            JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.tripClipboardDay')) AS placement
            FROM records WHERE table_id=? AND row_num=? AND archived=0",[$table['id'],$anchor])->fetch();
        $valid=$record && workspace_trip_record_group($record)===$date;
    } else {
        $valid=$anchor===null && $date<=workspace_trip_today()->modify('+'.WORKSPACE_TRIP_DAYS_AHEAD.' days')->format('Y-m-d');
        if (!$valid && $anchor===null) {
            $ranks=workspace_trip_row_order_ranks([$date],$table['id'])[$date]??[];
            $valid=workspace_trip_slot_next($ranks)!==null && in_array(-(int)substr((string)$row,9),$ranks,true);
        }
    }
    if (!$valid) {
        throw new ApiError('trip_day_changed','Группа даты изменилась. Обновите таблицу и выберите строку снова.',409);
    }
    return substr($date,8,2).'.'.substr($date,5,2).'.'.substr($date,2,2);
}

function workspace_trip_today(): DateTimeImmutable {
    return new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
}

function workspace_trip_date_display(string $date): string {
    return substr($date,8,2).'.'.substr($date,5,2).'.'.substr($date,2,2);
}

function workspace_trip_date_group_label(string $key): string {
    if ($key==='ambiguous') return 'Дата загрузки не определена';
    if ($key==='undated') return 'Без даты загрузки';
    $date=new DateTimeImmutable($key,new DateTimeZone('Europe/Moscow'));
    $months=['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
    $weekdays=['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'];
    return $date->format('j').' '.$months[(int)$date->format('n')-1].' '.$date->format('Y').' года ('.$weekdays[(int)$date->format('N')-1].')';
}

function workspace_trip_manifest_date_rows(array $table,array $ids): PDOStatement {
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $args=[$table['id'],...$ids];
    if ($table['carrier_column']==='S' && workspace_trip_order_index_visible()) {
        // The manifest has already applied archive, visibility and search rules to these row numbers.
        $from="FROM records r FORCE INDEX (idx_vyvoz_order_scan)
            WHERE r.table_id=? AND r.archived=FALSE AND r.row_num IN ($placeholders)";
        try {
            return workspace_trip_projected_order_records($from,$args);
        } catch (PDOException $error) {
            if (($error->errorInfo[1]??null)!==1176) throw $error;
        }
    }
    return wquery("SELECT row_num,JSON_EXTRACT(values_json,'$.F') AS trip_date,
        JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.tripClipboardDay')) AS placement FROM records
        WHERE table_id=? AND archived=0 AND row_num IN ($placeholders) ORDER BY row_num",$args);
}

function workspace_trip_manifest_order(array $table,array $ids,bool $groupTripsByDate,bool $hasColumnFilters,bool $generalDrafts): array {
    if (!$groupTripsByDate || !workspace_can('field','F','view',$table['id'])) {
        return ['rowIds'=>workspace_trip_row_order_apply(['flat'=>$ids],$table['id'])['flat'],'tripDateGroups'=>[]];
    }
    $today=workspace_trip_today();
    $dates=[];
    $keys=[];
    foreach (array_chunk($ids,10000) as $batch) {
        $rows=workspace_trip_manifest_date_rows($table,$batch);
        foreach ($rows as $row) {
            $raw=($row['placement']??'').'|'.($row['trip_date']??'null');
            $key=$keys[$raw]??=workspace_trip_record_group($row);
            $dates[$key][]=(int)$row['row_num'];
        }
    }
    $continuous=!$hasColumnFilters && !array_filter(
        array_map('workspace_vyvoz_filter',['q','tripStatus','tripClient']),static fn(string $value): bool=>$value!=='');
    return workspace_trip_day_groups($table['id'],$dates,$today,$continuous,$generalDrafts);
}

function workspace_trip_day_groups(int $tableId,array $dates,DateTimeImmutable $today,bool $continuous,bool $generalDrafts): array {
    $ambiguous=$dates['ambiguous']??[];
    $undated=$dates['undated']??[];
    unset($dates['ambiguous'],$dates['undated']);
    $groupKeys=[...array_keys($dates),...($ambiguous ? ['ambiguous'] : []),...($undated ? ['undated'] : [])];
    $ranks=workspace_trip_row_order_ranks($continuous ? null : $groupKeys,$tableId);
    if ($continuous) {
        foreach ($ranks as $key=>$rank) {
            if (workspace_trip_move_date_valid($key) && workspace_trip_slot_next($rank)!==null
                && array_filter($rank,static fn(mixed $entry): bool=>is_int($entry) && $entry<0)) $dates[$key]??=[];
        }
    }
    ksort($dates,SORT_STRING);
    if ($continuous) {
        $first=array_key_first($dates);
        $day=$first!==null && $first<$today->format('Y-m-d') ? new DateTimeImmutable($first,$today->getTimezone()) : $today;
        $end=$today->modify('+'.WORKSPACE_TRIP_DAYS_AHEAD.' days');
        for (; $day<=$end; $day=$day->modify('+1 day')) $dates[$day->format('Y-m-d')]??=[];
        ksort($dates,SORT_STRING);
    }
    $groups=['ambiguous'=>$ambiguous]+$dates+['undated'=>$undated];
    $groups=workspace_trip_row_order_apply($groups,$tableId,$ranks);
    $ordered=[];
    $markers=[];
    foreach ($groups as $key=>$group) {
        $draftTail=$key==='undated' && $generalDrafts;
        if (!$group && ($key==='ambiguous' || ($key==='undated' && (!$draftTail || !$markers)))) continue;
        $marker=['rowId'=>$group[0]??null,'count'=>count($group),'key'=>$key,'label'=>workspace_trip_date_group_label($key)];
        if ($draftTail) $marker['generalDrafts']=true;
        $slots=workspace_trip_slot_projection($ranks[$key]??[],$group);
        if ($slots!==null) $marker['slots']=$slots;
        $markers[]=$marker;
        array_push($ordered,...$group);
    }
    return ['rowIds'=>$ordered,'tripDateGroups'=>$markers,'tripDateToday'=>$today->format('Y-m-d')];
}
