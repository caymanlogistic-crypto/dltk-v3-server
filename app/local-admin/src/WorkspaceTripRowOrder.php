<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripDayPlacement.php';

function workspace_trip_row_order_prefix(int $tableId): string {
    return 'trip-row-order-'.$tableId.'-';
}

function workspace_trip_order_visible_groups(array $groups,array $matches): array {
    return array_map(static fn(array $rows): array=>
        array_values(array_filter($rows,static fn(int $row): bool=>isset($matches[$row]))),$groups);
}

function workspace_trip_order_records(array $table): PDOStatement {
    if ($table['carrier_column']==='S' && wquery("SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='records' AND INDEX_NAME='idx_vyvoz_order_scan'
            AND SEQ_IN_INDEX=1 AND IS_VISIBLE='YES'")->fetchColumn()) {
        // Cover the ordered scan. Rare long date cells still go through the full PHP date parser.
        $visible="(r.vyvoz_manifest_visible OR EXISTS (SELECT 1 FROM cell_versions v
            WHERE v.record_id=r.id AND v.field_key='S' AND v.revision>0 AND v.value=''))";
        $from="FROM records r FORCE INDEX (idx_vyvoz_order_scan) WHERE r.table_id=? AND r.archived=FALSE AND $visible";
        try {
            return wquery("SELECT r.id,r.row_num,r.vyvoz_order_trip_date AS trip_date,r.vyvoz_order_placement AS placement
                $from AND r.vyvoz_order_date_overflow=FALSE
                UNION ALL SELECT r.id,r.row_num,JSON_EXTRACT(r.values_json,'$.F'),r.vyvoz_order_placement
                $from AND r.vyvoz_order_date_overflow=TRUE ORDER BY row_num",[$table['id'],$table['id']]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1]??null)!==1176) throw $error;
        }
    }
    return wquery("SELECT r.id,r.row_num,JSON_EXTRACT(r.values_json,'$.F') AS trip_date,
        JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripClipboardDay')) AS placement
        FROM records r WHERE r.table_id=? AND r.archived=FALSE
            AND (r.metadata_zlib IS NULL OR REGEXP_LIKE(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,?)),''),'[^[:space:] ]')
                OR EXISTS (SELECT 1 FROM cell_versions v WHERE v.record_id=r.id AND v.field_key=? AND v.revision>0 AND v.value=''))
        ORDER BY r.row_num",[$table['id'],'$.'.$table['carrier_column'],$table['carrier_column']]);
}

function workspace_trip_record_group(array $record): string {
    return workspace_trip_display_group(json_decode($record['trip_date']??'null',true),$record['placement']);
}

function workspace_trip_set_display_day(int $tableId,int $row,string $day): void {
    wquery("UPDATE records SET values_json=JSON_SET(values_json,'$.tripClipboardDay',?) WHERE table_id=? AND row_num=?",
        [$day,$tableId,$row]);
}

function workspace_trip_insert_order(array $table,int $before,array $inserted): void {
    $grid=workspace_trip_view_grid($table);
    $grouped=workspace_can('field','F','view',$table['id']) && workspace_preferences($grid)['settings']['groupTripsByDate'];
    $records=[];
    foreach (workspace_trip_order_records($table) as $record) $records[(int)$record['row_num']]=$record;
    if (!isset($records[$before])) workspace_directory_conflict();
    $group=$grouped ? workspace_trip_record_group($records[$before]) : 'flat';
    $new=array_fill_keys($inserted,true);
    $members=[];
    foreach ($records as $row=>$record) {
        if (!isset($new[$row]) && (!$grouped || workspace_trip_record_group($record)===$group)) $members[]=$row;
    }
    if ($grouped) foreach ($inserted as $row) workspace_trip_set_display_day($table['id'],$row,$group);
    $ranks=workspace_trip_row_order_ranks([$group],$table['id'])[$group]??[];
    $ordered=workspace_trip_slot_insert($ranks,$members,$inserted,$before,false);
    workspace_trip_write_row_order($table['id'],$group,$ordered);
    workspace_audit(['tableId'=>$table['id'],'row'=>$before,'label'=>'Порядок рейсов','after'=>$inserted,
        'action'=>'reorder','category'=>'row']);
}

function workspace_trip_row_order_ranks(?array $days,int $tableId): array {
    if ($days===[]) return [];
    $prefix=workspace_trip_row_order_prefix($tableId);
    $orders=$days!==null && count($days)<=2
        ? wquery('SELECT `key`,value FROM workspace_meta WHERE `key` IN ('.implode(',',array_fill(0,count($days),'?')).')',
            array_map(static fn(string $day): string=>$prefix.$day,$days))
        : wquery('SELECT `key`,value FROM workspace_meta WHERE `key` LIKE ?',[$prefix.'%']);
    $allowed=$days===null ? null : array_fill_keys($days,true);
    $ranks=[];
    foreach ($orders as $order) {
        $day=substr($order['key'],strlen($prefix));
        if ($allowed!==null && !isset($allowed[$day])) continue;
        $values=json_decode($order['value'],true);
        if (is_array($values)) $ranks[$day]=$values;
    }
    return $ranks;
}

function workspace_trip_write_row_order(int $tableId,string $day,array $order): void {
    wquery('INSERT INTO workspace_meta(`key`,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
        [workspace_trip_row_order_prefix($tableId).$day,wjson($order)]);
}

/** Retain ranked members of each date and append unranked members in row-number order. */
function workspace_trip_row_order_apply(array $groups,int $tableId,?array $ranks=null): array {
    $ranks??=workspace_trip_row_order_ranks(array_keys($groups),$tableId);
    foreach ($ranks as $day=>$order) {
        if (!isset($groups[$day])) continue;
        $remaining=array_fill_keys($groups[$day],true);
        $ranked=[];
        foreach ($order as $row) {
            if (!is_int($row) || !isset($remaining[$row])) continue;
            $ranked[]=$row;
            unset($remaining[$row]);
        }
        $groups[$day]=[...$ranked,...array_keys($remaining)];
    }
    return $groups;
}

function workspace_trip_row_reorder(): never {
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new ApiError('method','Метод не поддерживается.',405);
    $table=workspace_table();
    if ($table['slug']!=='vyvoz' || vitrine_directory_requested()!==null || ($_GET['archive']??null)==='1') {
        throw new ApiError('forbidden','Перенос доступен в активном «Автовывозе».',403);
    }
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    workspace_require('field','F','view',$table['id']);
    $move=wbody();
    $source=$move['source']??null;
    $target=$move['target']??null;
    $after=$move['after']??null;
    $date=$move['date']??null;
    $sourceDate=$move['sourceDate']??$date;
    $draftTarget=$move['draftSlot']??null;
    $requestId=$move['requestId']??null;
    if (!is_int($source) || $source<=1 || ($target!==null && (!is_int($target) || $target<=1 || $source===$target)) ||
        !is_bool($after) || !workspace_trip_move_date_valid($date) || !workspace_trip_move_date_valid($sourceDate) ||
        ($draftTarget!==null && ($target!==null || !is_int($draftTarget) || workspace_trip_day_draft_date($draftTarget)!==$date)) ||
        !is_string($requestId) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$requestId)) {
        throw new ApiError('invalid_order','Выберите строку и день для переноса.');
    }
    $crossesDay=$sourceDate!==$date;
    if ($crossesDay || $draftTarget!==null) workspace_require('field','F','edit',$table['id']);
    $actor=workspace_current_user()['id'];
    $result=workspace_transaction(static function () use ($table,$source,$target,$after,$date,$sourceDate,$crossesDay,$draftTarget,$requestId,$actor): array {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$requestId])->fetchColumn();
        if ($cached) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $records=workspace_trip_order_records($table);
        $groups=[$sourceDate=>[],$date=>[]];
        $parsed=[];
        $recordId=null;
        $sourcePlacement=null;
        foreach ($records as $record) {
            $row=(int)$record['row_num'];
            $raw=($record['placement']??'').'|'.($record['trip_date']??'null');
            $day=$parsed[$raw]??=workspace_trip_record_group($record);
            if (!isset($groups[$day])) continue;
            $groups[$day][]=$row;
            if ($row===$source && $day===$sourceDate) {
                $recordId=(int)$record['id'];
                $sourcePlacement=$record['placement'];
            }
        }
        $records->closeCursor();
        $ranks=workspace_trip_row_order_ranks(array_keys($groups),$table['id']);
        $slot=$draftTarget===null ? null : (int)substr((string)$draftTarget,9);
        if ($recordId===null || ($target!==null && !in_array($target,$groups[$date],true)) ||
            ($target===null && !$groups[$date] && $date>workspace_trip_today()->modify('+7 days')->format('Y-m-d')
                && ($slot===null || !in_array(-$slot,$ranks[$date]??[],true)))) {
            throw new ApiError('invalid_order','Строка или дата рейса изменилась. Обновите таблицу и повторите перенос.',409);
        }
        $ordered=workspace_trip_row_order_apply($groups,$table['id'],$ranks);
        $current=$ordered[$date];
        $destination=null;
        if ($slot===null) {
            $next=array_values(array_filter($current,static fn(int $row): bool=>$row!==$source));
            $position=$target===null ? count($next) : array_search($target,$next,true)+(int)$after;
            array_splice($next,$position,0,[$source]);
        } else {
            $destination=workspace_trip_drop_in_slot($ranks[$date]??[],$current,$source,$slot,!$crossesDay);
            if ($destination===null) workspace_trip_slot_conflict();
            $members=array_fill_keys([...$current,$source],true);
            $next=array_values(array_filter($destination,static fn(mixed $row): bool=>is_int($row) && isset($members[$row])));
            $position=array_search($source,$next,true);
        }
        $result=['saved'=>true,'changed'=>$crossesDay || $slot!==null || $next!==$current];
        if (!$result['changed']) return $result;
        $search=workspace_vyvoz_filter('q');
        $searchGroups=null;
        if ($search!=='' && workspace_vyvoz_filter('tripStatus')==='' && workspace_vyvoz_filter('tripClient')===''
            && array_sum(array_map('count',$ordered))<=256) {
            require_once __DIR__.'/WorkspaceTripSearch.php';
            $searchMatches=workspace_trip_search_group_matches($table,array_merge(...array_values($ordered)),$search,true);
            if ($searchMatches!==null) $searchGroups=workspace_trip_order_visible_groups($ordered,$searchMatches);
        }
        $before=array_search($source,$ordered[$sourceDate],true)+1;
        $nextGroups=[$date=>$next];
        $nextRanks=[];
        if ($crossesDay) {
            $data=vitrine_data([$source]);
            $row=$data['rows'][0];
            $original=$row['originalValues']['F']??'';
            $saved=vitrine_store(['action'=>'save','row'=>$source,'column'=>'F',
                'value'=>workspace_trip_date_display($date),'revision'=>$row['edits']['F']['revision']??0,
                'reset'=>false,'original'=>$original,'currentValue'=>$row['values']['F']??'',
                'compactKind'=>'date','requestId'=>$requestId.'-date','tripMove'=>true]);
            if ($sourcePlacement!==null) {
                wquery("UPDATE records SET values_json=JSON_REMOVE(values_json,'$.tripClipboardDay'),updated_at=UTC_TIMESTAMP(6)
                    WHERE id=? AND JSON_CONTAINS_PATH(values_json,'one','$.tripClipboardDay')",[$recordId]);
            }
            $result['dateCell']=['row'=>$source,'column'=>'F','value'=>vitrine_compact_display($saved['value'],'date'),
                'revision'=>$saved['revision'],'edited'=>$saved['edited'],'original'=>$original,'baseHash'=>$row['baseHash']];
            $oldOrder=array_values(array_diff($ordered[$sourceDate],[$source]));
            $nextGroups[$sourceDate]=$oldOrder;
            [$nextRanks[$sourceDate]]=workspace_trip_release_positions($ranks[$sourceDate]??[],$ordered[$sourceDate],[$source]);
            workspace_trip_write_row_order($table['id'],$sourceDate,$nextRanks[$sourceDate]);
        }
        $nextRanks[$date]=$destination??($crossesDay
            ? workspace_trip_slot_insert($ranks[$date]??[],$current,[$source],$target,$after)
            : workspace_trip_slot_move($ranks[$date]??[],$current,$next));
        workspace_trip_write_row_order($table['id'],$date,$nextRanks[$date]);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>$recordId,'row'=>$source,'label'=>'Порядок рейсов',
            'before'=>$crossesDay ? ['date'=>$sourceDate,'position'=>$before] : $before,
            'after'=>$crossesDay ? ['date'=>$date,'position'=>$position+1] : $position+1,
            'action'=>'reorder','category'=>'row','requestId'=>$requestId]);
        workspace_event('trip.row.reordered',['tableSlug'=>'vyvoz','row'=>$source,'target'=>$target,
            'direction'=>$crossesDay ? ($date<=>$sourceDate) : ($position+1<=>$before),'requestId'=>$requestId]);
        $result['groups']=['before'=>$ordered,'after'=>$nextGroups,'slots'=>workspace_trip_reordered_slot_projections($nextRanks,$nextGroups)];
        if ($searchGroups!==null) {
            // Only the moved record's searchable values can change within this write.
            $movedMatches=$crossesDay ? workspace_trip_search_group_matches($table,[$source],$search) : [];
            if ($movedMatches!==null) {
                if ($crossesDay) unset($searchMatches[$source]);
                $visibleNext=workspace_trip_order_visible_groups($nextGroups,$searchMatches+$movedMatches);
                $result['searchGroups']=['search'=>$search,'limit'=>WORKSPACE_MANIFEST_LIMIT,'before'=>$searchGroups,
                    'after'=>$visibleNext,'slots'=>workspace_trip_reordered_slot_projections($nextRanks,$visibleNext)];
            }
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$requestId,wjson($result)]);
        return $result;
    },true);
    json_response($result);
}

function workspace_trip_reordered_slot_projections(array $ranks,array $groups): array {
    $slots=[];
    foreach ($groups as $day=>$rows) {
        $projection=workspace_trip_slot_projection($ranks[$day]??[],$rows);
        if ($projection!==null) $slots[$day]=$projection;
    }
    return $slots;
}

function workspace_trip_move_date_valid(mixed $date): bool {
    return is_string($date) && preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})$/D',$date,$parts)
        && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
}
