<?php
declare(strict_types=1);

const WORKSPACE_TRIP_SLOT_ORDER_PREFIX = 'day-slots-v1:';

function workspace_trip_slot_next(array $ranks): ?int {
    $header=$ranks[0]??null;
    return is_string($header) && preg_match('/^day-slots-v1:([1-9][0-9]*)$/D',$header,$match)
        ? (int)$match[1] : null;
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

function workspace_trip_slot_claim(array $order,int $next,array $assignments,bool $extend): ?array {
    ksort($assignments,SORT_NUMERIC);
    // A filtered view can expose a longer tail. Range paste may extend the day up to the draft-key limit.
    $limit=$extend ? 10000 : $next+10;
    foreach ($assignments as $slot=>$row) {
        if ($slot<$next) {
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
    return [WORKSPACE_TRIP_SLOT_ORDER_PREFIX.$next,...$order];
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
            workspace_trip_slot_next($previous)??1,$assignments,$extend);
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
    return $next===null ? $order : [WORKSPACE_TRIP_SLOT_ORDER_PREFIX.$next,...$order];
}

function workspace_trip_slot_move(array $ranks,array $before,array $after): array {
    $next=workspace_trip_slot_next($ranks);
    if ($next===null) return $after;
    $order=workspace_trip_slot_order($ranks,$before);
    $active=array_fill_keys($before,true);
    $index=0;
    foreach ($order as &$entry) {
        if (!isset($active[$entry])) continue;
        $entry=$after[$index++]??(-$next++);
    }
    unset($entry);
    return [WORKSPACE_TRIP_SLOT_ORDER_PREFIX.$next,...$order];
}

function workspace_trip_slot_remove(array $ranks,array $members,int $moved): array {
    $next=workspace_trip_slot_next($ranks);
    if ($next===null) return array_values(array_diff($members,[$moved]));
    $order=workspace_trip_slot_order($ranks,$members);
    $index=array_search($moved,$order,true);
    if ($index!==false) $order[$index]=-$next++;
    return [WORKSPACE_TRIP_SLOT_ORDER_PREFIX.$next,...$order];
}
