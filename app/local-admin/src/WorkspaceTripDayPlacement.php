<?php
declare(strict_types=1);

const WORKSPACE_TRIP_SLOT_ORDER_PREFIX = 'day-slots-v1:';
const WORKSPACE_TRIP_VACATED_SLOT_PREFIX = 'vacated-slots-v1:';
const WORKSPACE_TRIP_FIRST_VACATED_SLOT = 10000;
const WORKSPACE_AVTOVYVOZ_GENERAL_DRAFT_ROWS = 40;

function workspace_trip_general_draft_state(int $tableId): array {
    $value=wquery('SELECT value FROM workspace_meta WHERE `key`=?',['trip-general-drafts-'.$tableId])->fetchColumn();
    return $value===false ? ['keys'=>range(-1,-WORKSPACE_AVTOVYVOZ_GENERAL_DRAFT_ROWS),
        'next'=>WORKSPACE_AVTOVYVOZ_GENERAL_DRAFT_ROWS+1] : json_decode($value,true,512,JSON_THROW_ON_ERROR);
}

function workspace_trip_general_draft_keys(int $tableId): array {
    return workspace_trip_general_draft_state($tableId)['keys'];
}

function workspace_trip_write_general_drafts(int $tableId,array $state): void {
    wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
        ['trip-general-drafts-'.$tableId,wjson($state)]);
}

function workspace_trip_retire_general_drafts(int $tableId,array $rows): void {
    $state=workspace_trip_general_draft_state($tableId);
    if (array_diff($rows,$state['keys'])) workspace_trip_slot_conflict();
    $state['keys']=array_values(array_diff($state['keys'],$rows));
    foreach ($rows as $row) {
        $state['keys'][]=-$state['next'];
        $state['next']++;
    }
    workspace_trip_write_general_drafts($tableId,$state);
}

function workspace_trip_slot_next(array $ranks): ?int {
    $header=$ranks[0]??null;
    return is_string($header) && preg_match('/^day-slots-v1:([1-9][0-9]*)$/D',$header,$match)
        ? (int)$match[1] : null;
}

function workspace_trip_slot_next_vacated(array $ranks): ?int {
    $trailer=$ranks ? $ranks[array_key_last($ranks)] : null;
    return is_string($trailer) && preg_match('/^vacated-slots-v1:([1-9][0-9]*)$/D',$trailer,$match)
        ? (int)$match[1] : null;
}

function workspace_trip_encode_slots(array $order,int $next,?int $nextVacated): array {
    $encoded=[WORKSPACE_TRIP_SLOT_ORDER_PREFIX.$next,...$order];
    if ($nextVacated!==null) $encoded[]=WORKSPACE_TRIP_VACATED_SLOT_PREFIX.$nextVacated;
    return $encoded;
}

/** Legacy ranks are compact. A saved slot order also retains gaps and reserved record positions. */
function workspace_trip_slot_order(array $ranks,array $members): array {
    $remaining=array_fill_keys($members,true);
    $sparse=workspace_trip_slot_next($ranks)!==null;
    $order=[];
    $seen=[];
    foreach ($ranks as $entry) {
        if (!is_int($entry) || $entry===0 || isset($seen[$entry])) continue;
        if ($sparse || isset($remaining[$entry])) {
            $order[]=$entry;
            $seen[$entry]=true;
        }
        unset($remaining[$entry]);
    }
    return [...$order,...array_keys($remaining)];
}

function workspace_trip_slot_projection(array $ranks,array $visible): ?array {
    $next=workspace_trip_slot_next($ranks);
    if ($next===null) return null;
    $matches=array_fill_keys($visible,true);
    $before=0;
    $gaps=[];
    foreach (workspace_trip_slot_order($ranks,$visible) as $entry) {
        if ($entry<0) $gaps[]=[$before,-$entry];
        elseif (isset($matches[$entry])) $before++;
    }
    return ['before'=>$gaps,'next'=>$next];
}

function workspace_trip_slot_claim(array $order,int $next,array $assignments,bool $extend,?int $nextVacated=null): ?array {
    ksort($assignments,SORT_NUMERIC);
    // New interior gaps never reuse the keys for the available tail.
    $limit=$extend ? WORKSPACE_TRIP_FIRST_VACATED_SLOT : $next+10;
    foreach ($assignments as $slot=>$row) {
        if ($slot<$next || $slot>=WORKSPACE_TRIP_FIRST_VACATED_SLOT) {
            $index=array_search(-$slot,$order,true);
            if ($index===false) return null;
            $order[$index]=$row;
        } else {
            if ($slot>=$limit) return null;
            for (; $next<$slot; $next++) $order[]=-$next;
            $order[]=$row;
            $next=$slot+1;
        }
    }
    return workspace_trip_encode_slots($order,$next,$nextVacated);
}

function workspace_trip_claim_draft_slots(array $table,array $drafts,?string $request,bool $extend=false): void {
    $byDay=[];
    foreach ($drafts as $draft=>$details) {
        $day=workspace_trip_day_draft_date($draft);
        if ($day===null) continue;
        $slot=(int)substr((string)$draft,9);
        if (isset($byDay[$day][$slot])) workspace_trip_slot_conflict();
        $byDay[$day][$slot]=$details;
    }
    if (!$byDay) return;

    $ranks=workspace_trip_row_order_ranks(array_keys($byDay),$table['id']);
    $claims=[];
    foreach ($byDay as $day=>$assignments) {
        foreach ($assignments as $slot=>$details) {
            if (!$details['slot']) {
                // Older clients saw a compact day. A saved sparse layout requires a refresh.
                if (isset($claims[$day]) || workspace_trip_slot_next($ranks[$day]??[])!==null) {
                    workspace_trip_slot_conflict();
                }
                continue;
            }
            $claims[$day][$slot]=$details['row'];
        }
        if (isset($claims[$day]) && count($claims[$day])!==count($assignments)) workspace_trip_slot_conflict();
    }
    if (!$claims) return;

    $created=array_fill_keys(array_merge(...array_values($claims)),true);
    $members=[];
    $groups=[];
    $records=workspace_trip_order_records($table);
    foreach ($records as $record) {
        $row=(int)$record['row_num'];
        if (isset($created[$row])) continue;
        $key=($record['placement']??'').'|'.($record['trip_date']??'null');
        $day=$groups[$key]??=workspace_trip_record_group($record);
        if (isset($claims[$day])) $members[$day][]=$row;
    }
    $records->closeCursor();

    foreach ($claims as $day=>$assignments) {
        $previous=$ranks[$day]??[];
        $order=workspace_trip_slot_claim(workspace_trip_slot_order($previous,$members[$day]??[]),
            workspace_trip_slot_next($previous)??1,$assignments,$extend,workspace_trip_slot_next_vacated($previous));
        if ($order===null) workspace_trip_slot_conflict();
        workspace_trip_write_row_order($table['id'],$day,$order);
        workspace_audit(['tableId'=>$table['id'],'row'=>reset($assignments),'label'=>'Места рейсов в дне',
            'after'=>['day'=>$day,'slots'=>$assignments],'action'=>'reorder','category'=>'row','requestId'=>$request]);
    }
}

function workspace_trip_slot_conflict(): never {
    throw new ApiError('trip_day_slot_changed','Место в группе изменилось. Обновите таблицу и выберите свободную строку.',409);
}

function workspace_trip_slot_insert(array $ranks,array $members,array $inserted,?int $target,bool $after): array {
    $order=workspace_trip_slot_order($ranks,$members);
    $position=$target===null ? count($order) : array_search($target,$order,true)+(int)$after;
    array_splice($order,$position,0,$inserted);
    $next=workspace_trip_slot_next($ranks);
    return $next===null ? $order : workspace_trip_encode_slots($order,$next,workspace_trip_slot_next_vacated($ranks));
}

/** Project a virtual slot into the saved sequence only after a user acts on it. */
function workspace_trip_pin_empty_slot(array $ranks,array $members,int $slot): ?array {
    $next=workspace_trip_slot_next($ranks)??1;
    $order=workspace_trip_slot_order($ranks,$members);
    if ($slot<$next || $slot>=WORKSPACE_TRIP_FIRST_VACATED_SLOT) {
        return in_array(-$slot,$order,true)
            ? workspace_trip_encode_slots($order,$next,workspace_trip_slot_next_vacated($ranks)) : null;
    }
    if ($slot>=$next+10) return null;
    for (;$next<=$slot;$next++) $order[]=-$next;
    return workspace_trip_encode_slots($order,$next,workspace_trip_slot_next_vacated($ranks));
}

function workspace_trip_remove_positions(array $ranks,array $members,array $rows): array {
    $removing=array_fill_keys($rows,true);
    $order=array_values(array_filter(workspace_trip_slot_order($ranks,$members),
        static fn(int $entry): bool=>!isset($removing[$entry])));
    $next=workspace_trip_slot_next($ranks);
    return $next===null ? $order : workspace_trip_encode_slots($order,$next,workspace_trip_slot_next_vacated($ranks));
}

function workspace_trip_slot_move(array $ranks,array $members,int $source,?int $target,bool $after): array {
    $remaining=array_values(array_diff($members,[$source]));
    return workspace_trip_slot_insert(workspace_trip_remove_positions($ranks,$members,[$source]),
        $remaining,[$source],$target,$after);
}

function workspace_trip_drop_in_slot(array $ranks,array $members,int $source,int $slot): ?array {
    $ranks=workspace_trip_remove_positions($ranks,$members,[$source]);
    $remaining=array_values(array_diff($members,[$source]));
    return workspace_trip_slot_claim(workspace_trip_slot_order($ranks,$remaining),
        workspace_trip_slot_next($ranks)??1,[$slot=>$source],false,workspace_trip_slot_next_vacated($ranks));
}

function workspace_trip_release_positions(array $ranks,array $members,array $rows): array {
    $next=workspace_trip_slot_next($ranks)??1;
    $nextVacated=workspace_trip_slot_next_vacated($ranks)??WORKSPACE_TRIP_FIRST_VACATED_SLOT;
    $order=workspace_trip_slot_order($ranks,$members);
    $releasing=array_fill_keys($rows,true);
    $released=[];
    foreach ($order as &$entry) {
        if (!isset($releasing[$entry])) continue;
        $released[$entry]=$nextVacated;
        $entry=-$nextVacated++;
    }
    unset($entry);
    return [workspace_trip_encode_slots($order,$next,$nextVacated),$released];
}

function workspace_trip_restore_position(array $ranks,int $slot,int $row): ?array {
    if (workspace_trip_slot_next($ranks)===null) return null;
    $index=array_search(-$slot,$ranks,true);
    if ($index===false) return null;
    $ranks[$index]=$row;
    return $ranks;
}

function workspace_trip_vacated_slot_key(array $table,array $record): string {
    return 'trip-vacated-slot-'.$table['id'].'-'.$record['id'];
}

/** Update the days before removing their records, under the workspace writer lock. */
function workspace_trip_release_record_slots(array $table,array $records,bool $keepVacancy=true): void {
    $byDay=[];
    foreach ($records as $record) {
        if ($record['archived']) continue;
        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $day=workspace_trip_display_group($values['F']??null,$values['tripClipboardDay']??null);
        if (workspace_trip_move_date_valid($day)) $byDay[$day][(int)$record['row_num']]=$record;
    }
    if (!$byDay) return;

    $ranks=workspace_trip_row_order_ranks(array_keys($byDay),$table['id']);
    $members=[];
    $groups=[];
    $cursor=workspace_trip_order_records($table);
    foreach ($cursor as $record) {
        $key=($record['placement']??'').'|'.($record['trip_date']??'null');
        $day=$groups[$key]??=workspace_trip_record_group($record);
        if (isset($byDay[$day])) $members[$day][]=(int)$record['row_num'];
    }
    $cursor->closeCursor();

    foreach ($byDay as $day=>$recordsForDay) {
        $current=$ranks[$day]??[];
        $dayMembers=$members[$day]??[];
        $rows=array_keys($recordsForDay);
        if (!$keepVacancy) {
            workspace_trip_write_row_order($table['id'],$day,workspace_trip_remove_positions($current,$dayMembers,$rows));
            continue;
        }
        [$order,$released]=workspace_trip_release_positions($current,$dayMembers,$rows);
        if (!$released) continue;
        workspace_trip_write_row_order($table['id'],$day,$order);
        foreach ($released as $row=>$slot) {
            $key=workspace_trip_vacated_slot_key($table,$recordsForDay[$row]);
            wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?)',[$key,wjson(['day'=>$day,'slot'=>$slot])]);
        }
    }
}

function workspace_trip_restore_record_slot(array $table,array $record): void {
    $key=workspace_trip_vacated_slot_key($table,$record);
    $value=wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn();
    if ($value===false) return;
    $vacated=json_decode($value,true,512,JSON_THROW_ON_ERROR);
    $day=$vacated['day'];
    $ranks=workspace_trip_row_order_ranks([$day],$table['id'])[$day]??[];
    $order=workspace_trip_restore_position($ranks,$vacated['slot'],(int)$record['row_num']);
    if ($order===null) {
        throw new ApiError('trip_day_slot_changed','Прежнее место рейса уже занято. Восстановление не выполнено.',409);
    }
    workspace_trip_write_row_order($table['id'],$day,$order);
    wquery('DELETE FROM workspace_meta WHERE `key`=?',[$key]);
}
