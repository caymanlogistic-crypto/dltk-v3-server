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

function workspace_trip_order_index_visible(string $index='idx_vyvoz_order_scan'): bool {
    static $visible=[];
    return $visible[$index] ??= (bool)wquery("SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='records' AND INDEX_NAME=?
            AND SEQ_IN_INDEX=1 AND IS_VISIBLE='YES'",[$index])->fetchColumn();
}

function workspace_trip_projected_order_records(string $from,array $args): PDOStatement {
    return wquery("SELECT r.id,r.row_num,r.vyvoz_order_trip_date AS trip_date,r.vyvoz_order_placement AS placement
        $from AND r.vyvoz_order_date_overflow=FALSE
        UNION ALL SELECT r.id,r.row_num,JSON_EXTRACT(r.values_json,'$.F'),r.vyvoz_order_placement
        $from AND r.vyvoz_order_date_overflow=TRUE ORDER BY row_num",[...$args,...$args]);
}

function workspace_trip_order_records(array $table,array $days=[],?int $row=null): PDOStatement {
    $args=$row===null ? [$table['id']] : [$table['id'],$row];
    $rowScope=$row===null ? '' : ' AND r.row_num=?';
    if ($table['carrier_column']==='S') {
        $byDay=$days && !array_filter($days,static fn($day): bool=>!workspace_trip_move_date_valid($day))
            && workspace_trip_order_index_visible('idx_vyvoz_order_day');
        $index=$byDay ? 'idx_vyvoz_order_day' : 'idx_vyvoz_order_scan';
        // Cover the ordered scan. Rare long date cells still go through the full PHP date parser.
        $visible="(r.vyvoz_manifest_visible OR EXISTS (SELECT 1 FROM cell_versions v
            WHERE v.record_id=r.id AND v.field_key='S' AND v.revision>0 AND v.value=''))";
        if (workspace_trip_order_index_visible($index)) {
            $from="FROM records r FORCE INDEX ($index) WHERE r.table_id=? AND r.archived=FALSE$rowScope AND $visible";
            $indexedArgs=$args;
            if ($byDay) {
                // The NULL bucket retains overrides and formats the index cannot classify exactly.
                $slots=implode(',',array_fill(0,count($days),'?'));
                $from.=" AND (r.vyvoz_order_known_day IN ($slots) OR r.vyvoz_order_known_day IS NULL)";
                array_push($indexedArgs,...$days);
            }
            try {
                return workspace_trip_projected_order_records($from,$indexedArgs);
            } catch (PDOException $error) {
                if (($error->errorInfo[1]??null)!==1176) throw $error;
            }
        }
    }

    return wquery("SELECT r.id,r.row_num,JSON_EXTRACT(r.values_json,'$.F') AS trip_date,
        JSON_UNQUOTE(JSON_EXTRACT(r.values_json,'$.tripClipboardDay')) AS placement
        FROM records r WHERE r.table_id=? AND r.archived=FALSE$rowScope
            AND (r.metadata_zlib IS NULL OR REGEXP_LIKE(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,?)),''),'[^[:space:] ]')
                OR EXISTS (SELECT 1 FROM cell_versions v WHERE v.record_id=r.id AND v.field_key=? AND v.revision>0 AND v.value=''))
        ORDER BY r.row_num",[...$args,'$.'.$table['carrier_column'],$table['carrier_column']]);
}

function workspace_trip_record_group(array $record): string {
    return workspace_trip_display_group(json_decode($record['trip_date']??'null',true),$record['placement']);
}

function workspace_trip_set_display_day(int $tableId,int $row,string $day): void {
    wquery("UPDATE records SET values_json=JSON_SET(values_json,'$.tripClipboardDay',?) WHERE table_id=? AND row_num=?",
        [$day,$tableId,$row]);
}

function workspace_trip_whole_row_day(array $table,int $anchor,mixed $draftAnchor): string {
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    $grid=workspace_trip_view_grid($table);
    $grouped=workspace_can('field','F','view',$table['id']) && workspace_preferences($grid)['settings']['groupTripsByDate'];
    if ($anchor<0) {
        if (workspace_trip_day_draft_date($anchor)!==null) {
            if (!$grouped) workspace_trip_slot_conflict();
            workspace_trip_day_draft_value($table,$anchor,$draftAnchor);
            return workspace_trip_day_draft_date($anchor);
        }
        if (!in_array($anchor,workspace_trip_general_draft_keys($table['id']),true)) workspace_trip_slot_conflict();
        return $grouped ? 'undated' : 'flat';
    }
    $record=wquery("SELECT JSON_EXTRACT(values_json,'$.F') AS trip_date,
        JSON_UNQUOTE(JSON_EXTRACT(values_json,'$.tripClipboardDay')) AS placement
        FROM records WHERE table_id=? AND row_num=? AND archived=FALSE FOR UPDATE",[$table['id'],$anchor])->fetch();
    if (!$record) workspace_trip_slot_conflict();
    return $grouped ? workspace_trip_record_group($record) : 'flat';
}

function workspace_trip_order_members(array $table,array $days,array $excluded=[]): array {
    $groups=array_fill_keys($days,[]);
    $excluding=array_fill_keys($excluded,true);
    $parsed=[];
    $records=workspace_trip_order_records($table,$days);
    foreach ($records as $record) {
        $row=(int)$record['row_num'];
        if (isset($excluding[$row])) continue;
        if (isset($groups['flat'])) {
            $groups['flat'][]=$row;
            continue;
        }
        $raw=($record['placement']??'').'|'.($record['trip_date']??'null');
        $day=$parsed[$raw]??=workspace_trip_record_group($record);
        if (isset($groups[$day])) $groups[$day][]=$row;
    }
    $records->closeCursor();
    return $groups;
}

function workspace_trip_insert_whole_rows(array $table,string $day,int $anchor,array $rows,string $request): void {
    $members=workspace_trip_order_members($table,[$day],$rows)[$day];
    $ranks=workspace_trip_row_order_ranks([$day],$table['id'])[$day]??[];
    $target=$anchor>0 ? $anchor : null;
    if (workspace_trip_day_draft_date($anchor)!==null) {
        $slot=(int)substr((string)$anchor,9);
        $ranks=workspace_trip_pin_empty_slot($ranks,$members,$slot);
        if ($ranks===null) workspace_trip_slot_conflict();
        $target=-$slot;
    }
    if ($anchor>0 && !in_array($anchor,$members,true)) workspace_trip_slot_conflict();
    workspace_trip_write_row_order($table['id'],$day,workspace_trip_slot_insert($ranks,$members,$rows,$target,false));
    workspace_audit(['tableId'=>$table['id'],'row'=>$rows[0],'label'=>'Порядок рейсов',
        'after'=>['day'=>$day,'rows'=>$rows],'action'=>'reorder','category'=>'row','requestId'=>$request]);
}

function workspace_trip_delete_virtual_rows(array $table,array $rows,string $request): void {
    $days=$general=[];
    foreach ($rows as $row) {
        $day=workspace_trip_day_draft_date($row);
        if ($day===null) $general[]=$row;
        else $days[$day][]=$row;
    }
    if ($general) workspace_trip_retire_general_drafts($table['id'],$general);
    if ($days) {
        workspace_require('field','F','view',$table['id']);
        workspace_require('field','F','edit',$table['id']);
        $groups=workspace_trip_order_members($table,array_keys($days));
        $ranks=workspace_trip_row_order_ranks(array_keys($days),$table['id']);
        $horizon=workspace_trip_today()->modify('+'.WORKSPACE_TRIP_DAYS_AHEAD.' days')->format('Y-m-d');
        foreach ($days as $day=>$drafts) {
            $current=$ranks[$day]??[];
            $members=$groups[$day];
            $slots=array_map(static fn(int $row): int=>(int)substr((string)$row,9),$drafts);
            sort($slots,SORT_NUMERIC);
            foreach ($slots as $slot) {
                if ($day>$horizon && !$members && !in_array(-$slot,$current,true)) workspace_trip_slot_conflict();
                $current=workspace_trip_pin_empty_slot($current,$members,$slot);
                if ($current===null) workspace_trip_slot_conflict();
                $current=workspace_trip_remove_positions($current,$members,[-$slot]);
            }
            workspace_trip_write_row_order($table['id'],$day,$current);
        }
    }
    foreach ($rows as $row) workspace_audit(['tableId'=>$table['id'],'label'=>'Пустая строка',
        'before'=>['draft'=>$row],'action'=>'delete','category'=>'row','requestId'=>$request]);
}

function workspace_trip_reorder_virtual_or_flat(array $table,int $source,string $sourceDate,?int $target,string $date,
    ?int $draftTarget,bool $after,string $request): array {
    if ($date==='general') {
        if ($sourceDate!=='general' || $draftTarget===null) workspace_trip_slot_conflict();
        $state=workspace_trip_general_draft_state($table['id']);
        if ($source===$draftTarget) return ['saved'=>true,'changed'=>false];
        if (!in_array($source,$state['keys'],true) || !in_array($draftTarget,$state['keys'],true)) workspace_trip_slot_conflict();
        $keys=array_values(array_diff($state['keys'],[$source]));
        array_splice($keys,array_search($draftTarget,$keys,true)+(int)$after,0,[$source]);
        if ($keys===$state['keys']) return ['saved'=>true,'changed'=>false];
        $state['keys']=$keys;
        workspace_trip_write_general_drafts($table['id'],$state);
        workspace_audit(['tableId'=>$table['id'],'label'=>'Порядок строк','after'=>['draft'=>$source],
            'action'=>'reorder','category'=>'row','requestId'=>$request]);
        workspace_event('trip.row.reordered',['tableSlug'=>'vyvoz','row'=>$source,'target'=>$draftTarget,'direction'=>0,'requestId'=>$request]);
        return ['saved'=>true,'changed'=>true,'row'=>$source];
    }
    $grid=workspace_trip_view_grid($table);
    $grouped=workspace_preferences($grid)['settings']['groupTripsByDate'];
    if (($date==='flat')===$grouped || ($source>0 && $date!==$sourceDate)) workspace_trip_slot_conflict();
    if ($source<0 && (workspace_trip_day_draft_date($source)??'general')!==$sourceDate) workspace_trip_slot_conflict();
    if ($source===$draftTarget) return ['saved'=>true,'changed'=>false];
    $members=workspace_trip_order_members($table,[$date])[$date];
    $ranks=workspace_trip_row_order_ranks([$date],$table['id'])[$date]??[];
    if ($target!==null && !in_array($target,$members,true)) workspace_trip_slot_conflict();
    if ($date>workspace_trip_today()->modify('+'.WORKSPACE_TRIP_DAYS_AHEAD.' days')->format('Y-m-d') && workspace_trip_move_date_valid($date) &&
        !$members && ($draftTarget===null || !in_array(-(int)substr((string)$draftTarget,9),$ranks,true))) {
        workspace_trip_slot_conflict();
    }
    if ($source<0 && $sourceDate===$date) {
        workspace_require('field','F','edit',$table['id']);
        $slot=(int)substr((string)$source,9);
        $ranks=workspace_trip_pin_empty_slot($ranks,$members,$slot);
        if ($ranks===null) workspace_trip_slot_conflict();
        if ($draftTarget!==null) {
            $targetSlot=(int)substr((string)$draftTarget,9);
            $ranks=workspace_trip_pin_empty_slot($ranks,$members,$targetSlot);
            if ($ranks===null) workspace_trip_slot_conflict();
            $target=-$targetSlot;
        }
        $row=$source;
        $updated=workspace_trip_slot_move($ranks,$members,-$slot,$target,$after);
        if ($updated===$ranks) return ['saved'=>true,'changed'=>false];
    } elseif ($source<0) {
        workspace_trip_delete_virtual_rows($table,[$source],$request);
        $ranks=workspace_trip_row_order_ranks([$date],$table['id'])[$date]??[];
        $row=workspace_create_record($table,null,$date==='flat' ? null : $date,true);
        if ($draftTarget!==null) {
            $slot=(int)substr((string)$draftTarget,9);
            $ranks=workspace_trip_pin_empty_slot($ranks,$members,$slot);
            if ($ranks===null) workspace_trip_slot_conflict();
            $target=-$slot;
        }
        $updated=workspace_trip_slot_insert($ranks,$members,[$row],$target,$after);
        workspace_publish_inserted_rows($table,[$row],workspace_current_user()['id'],$request);
    } else {
        if (!in_array($source,$members,true)) workspace_trip_slot_conflict();
        $row=$source;
        $updated=workspace_trip_slot_move($ranks,$members,$source,$target,$after);
        if ($updated===workspace_trip_remove_positions($ranks,$members,[])) return ['saved'=>true,'changed'=>false];
    }
    workspace_trip_write_row_order($table['id'],$date,$updated);
    $recordId=$row>0 ? (int)wquery('SELECT id FROM records WHERE table_id=? AND row_num=?',[$table['id'],$row])->fetchColumn() : null;
    workspace_audit(['tableId'=>$table['id'],'recordId'=>$recordId,'row'=>$row>0 ? $row : null,'label'=>'Порядок строк',
        'after'=>['day'=>$date,'target'=>$target,'after'=>$after,'draft'=>$row<0 ? $row : null],
        'action'=>'reorder','category'=>'row','requestId'=>$request]);
    workspace_event('trip.row.reordered',['tableSlug'=>'vyvoz','row'=>$row,'target'=>$target,'direction'=>0,'requestId'=>$request]);
    return ['saved'=>true,'changed'=>true,'row'=>$row];
}

function workspace_trip_insert_order(array $table,int $anchor,array $inserted,bool $after=false): void {
    $grid=workspace_trip_view_grid($table);
    $grouped=workspace_can('field','F','view',$table['id']) && workspace_preferences($grid)['settings']['groupTripsByDate'];
    $group='flat';
    if ($grouped) {
        $anchorRows=workspace_trip_order_records($table,row:$anchor);
        $record=$anchorRows->fetch();
        $anchorRows->closeCursor();
        if (!$record) workspace_directory_conflict();
        $group=workspace_trip_record_group($record);
        $members=workspace_trip_order_members($table,[$group],$inserted)[$group];
        foreach ($inserted as $row) workspace_trip_set_display_day($table['id'],$row,$group);
    } else {
        $members=workspace_trip_order_members($table,[$group])[$group];
        if (!in_array($anchor,$members,true)) workspace_directory_conflict();
        $members=array_values(array_diff($members,$inserted));
    }
    $ranks=workspace_trip_row_order_ranks([$group],$table['id'])[$group]??[];
    $ordered=workspace_trip_slot_insert($ranks,$members,$inserted,$anchor,$after);
    workspace_trip_write_row_order($table['id'],$group,$ordered);
    workspace_audit(['tableId'=>$table['id'],'row'=>$anchor,'label'=>'Порядок рейсов','after'=>$inserted,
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
    if (!workspace_vitrine_supports_row_selection($table['slug']) || vitrine_directory_requested()!==null ||
        in_array($_GET['archive']??null,['1','all'],true)) {
        throw new ApiError('forbidden','Перенос доступен в активной таблице.',403);
    }
    $international=$table['slug']===WORKSPACE_INTERNATIONAL_TABLE;
    if ($table['slug']===WORKSPACE_INTERNATIONAL_REQUESTS) throw new ApiError('forbidden','Запросы идут по порядку создания.',403);
    if ($international) require_once __DIR__.'/WorkspaceInternationalDates.php';
    $dateField=workspace_vitrine_order_date_field($table['slug']);
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    workspace_require('field',$dateField,'view',$table['id']);
    $move=wbody();
    $source=$move['source']??null;
    $target=$move['target']??null;
    $after=$move['after']??null;
    $date=$move['date']??null;
    $sourceDate=$move['sourceDate']??$date;
    $draftTarget=$move['draftSlot']??null;
    $requestId=$move['requestId']??null;
    $specialDays=['flat','undated','ambiguous','general'];
    if (!is_int($source) || ($source<=1 && !workspace_trip_draft_key($source)) ||
        ($target!==null && (!is_int($target) || $target<=1 || $source===$target)) ||
        !is_bool($after) ||
        (!workspace_trip_move_date_valid($date) && !in_array($date,$specialDays,true)) ||
        (!workspace_trip_move_date_valid($sourceDate) && !in_array($sourceDate,$specialDays,true)) ||
        ($draftTarget!==null && ($target!==null || !is_int($draftTarget) ||
            ($date==='general' ? !workspace_trip_is_general_draft($draftTarget) : workspace_trip_day_draft_date($draftTarget)!==$date))) ||
        !is_string($requestId) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$requestId)) {
        throw new ApiError('invalid_order','Выберите строку и день для переноса.');
    }
    $crossesDay=$sourceDate!==$date;
    if (array_key_exists('selection',$move)) {
        if ($international || !$crossesDay || !workspace_trip_move_date_valid($sourceDate) || !workspace_trip_move_date_valid($date) ||
            !workspace_preferences(workspace_trip_view_grid($table))['settings']['groupTripsByDate']) {
            throw new ApiError('invalid_order','Выберите рейсы одного дня и перенесите их на другую дату.');
        }
        workspace_require('field',$dateField,'edit',$table['id']);
        json_response(workspace_trip_reorder_selection($table,$move['selection'],$source,$sourceDate,$date,
            $target,$draftTarget,$after,$requestId));
    }
    if ($international && ($source<=1 || $draftTarget!==null ||
        in_array('flat',[$sourceDate,$date],true) || in_array('general',[$sourceDate,$date],true) ||
        ($crossesDay && (!workspace_trip_move_date_valid($sourceDate) || !workspace_trip_move_date_valid($date))))) {
        throw new ApiError('invalid_order','Выберите сохранённую заявку и группу даты заказа.');
    }
    if ($crossesDay || ($draftTarget!==null && $date!=='general')) workspace_require('field',$dateField,'edit',$table['id']);
    $actor=workspace_current_user()['id'];
    $result=workspace_transaction(static function () use ($table,$source,$target,$after,$date,$sourceDate,$crossesDay,$draftTarget,$requestId,$actor,$international,$dateField): array {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$requestId])->fetchColumn();
        if ($cached) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        if (!$international && ($source<0 || !workspace_trip_move_date_valid($date) || !workspace_trip_move_date_valid($sourceDate))) {
            $result=workspace_trip_reorder_virtual_or_flat($table,$source,$sourceDate,$target,$date,$draftTarget,$after,$requestId);
            wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$requestId,wjson($result)]);
            return $result;
        }
        $groups=[$sourceDate=>[],$date=>[]];
        $records=$international
            ? wquery("SELECT id,row_num,JSON_EXTRACT(values_json,?) AS trip_date,NULL AS placement FROM records
                WHERE table_id=? AND archived=FALSE ORDER BY row_num",['$.'.$dateField,$table['id']])
            : workspace_trip_order_records($table,array_keys($groups));
        $parsed=[];
        $recordId=null;
        $sourcePlacement=null;
        foreach ($records as $record) {
            $row=(int)$record['row_num'];
            $raw=($record['placement']??'').'|'.($record['trip_date']??'null');
            $day=$parsed[$raw]??=($international
                ? workspace_international_order_day(json_decode($record['trip_date']??'null',true))
                : workspace_trip_record_group($record));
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
            ($target===null && !$groups[$date] && ($international ||
                ($date>workspace_trip_today()->modify('+'.WORKSPACE_TRIP_DAYS_AHEAD.' days')->format('Y-m-d') &&
                ($slot===null || !in_array(-$slot,$ranks[$date]??[],true)))))) {
            throw new ApiError('invalid_order',$international
                ? 'Строка или дата заявки изменилась. Обновите таблицу и повторите перенос.'
                : 'Строка или дата рейса изменилась. Обновите таблицу и повторите перенос.',409);
        }
        $ordered=workspace_trip_row_order_apply($groups,$table['id'],$ranks);
        $current=$ordered[$date];
        $targetRanks=$ranks[$date]??[];
        $destination=$slot!==null
            ? workspace_trip_drop_in_slot($targetRanks,$current,$source,$slot)
            : ($crossesDay ? workspace_trip_slot_insert($targetRanks,$current,[$source],$target,$after)
                : workspace_trip_slot_move($targetRanks,$current,$source,$target,$after));
        if ($destination===null) workspace_trip_slot_conflict();
        $members=array_fill_keys([...$current,$source],true);
        $next=array_values(array_filter($destination,static fn(mixed $row): bool=>is_int($row) && isset($members[$row])));
        $position=array_search($source,$next,true);
        $result=['saved'=>true,'changed'=>$crossesDay || $destination!==workspace_trip_remove_positions($targetRanks,$current,[])];
        if (!$result['changed']) return $result;
        $search=$international ? '' : workspace_vyvoz_filter('q');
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
            $data=vitrine_data([$source],table:$table);
            $row=$data['rows'][0];
            $values=$international ? [] : json_decode(
                wquery('SELECT values_json FROM records WHERE id=?',[$recordId])->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            $dateCell=workspace_trip_reorder_date_cell($table,$row,$recordId,$values,$sourcePlacement,$date,$dateField,
                $requestId.'-date',$international);
            if ($dateCell!==null) $result['dateCell']=$dateCell;
            $oldOrder=array_values(array_diff($ordered[$sourceDate],[$source]));
            $nextGroups[$sourceDate]=$oldOrder;
            $nextRanks[$sourceDate]=workspace_trip_remove_positions($ranks[$sourceDate]??[],$ordered[$sourceDate],[$source]);
            workspace_trip_write_row_order($table['id'],$sourceDate,$nextRanks[$sourceDate]);
        }
        $nextRanks[$date]=$destination;
        workspace_trip_write_row_order($table['id'],$date,$nextRanks[$date]);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>$recordId,'row'=>$source,
            'label'=>$international ? 'Порядок заявок' : 'Порядок рейсов',
            'before'=>$crossesDay ? ['date'=>$sourceDate,'position'=>$before] : $before,
            'after'=>$crossesDay ? ['date'=>$date,'position'=>$position+1] : $position+1,
            'action'=>'reorder','category'=>'row','requestId'=>$requestId]);
        if (!$international) {
            $result['groups']=['before'=>$ordered,'after'=>$nextGroups,'slots'=>workspace_trip_reordered_slot_projections($nextRanks,$nextGroups)];
        }
        $event=['tableSlug'=>$table['slug'],'row'=>$source,'target'=>$target,
            'direction'=>$crossesDay ? ($date<=>$sourceDate) : ($position+1<=>$before),'requestId'=>$requestId];
        if (!$international && $target!==null && !wquery('SELECT 1 FROM access_rules LIMIT 1')->fetchColumn()) {
            $projection=workspace_trip_reorder_event_projection($sourceDate,$date,$after,$result['groups'],$ranks,
                workspace_trip_today()->format('Y-m-d'));
            if ($projection!==null) $event['order']=$projection;
        }
        workspace_event('trip.row.reordered',$event);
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

function workspace_trip_reorder_date_cell(array $table,array $row,int $recordId,array $values,?string $placement,
    string $date,string $dateField,string $request,bool $international=false): ?array {
    $number=$row['rowIndex'];
    if (!$international && !workspace_trip_values_have_content($values)) {
        workspace_trip_set_display_day($table['id'],$number,$date);
        return null;
    }
    $original=$row['originalValues'][$dateField]??'';
    $value=$international ? (new DateTimeImmutable($date))->format('d.m.Y') : workspace_trip_date_display($date);
    $kind=$international ? 'documentDate' : 'date';
    $saved=vitrine_store(['action'=>'save','row'=>$number,'column'=>$dateField,
        'value'=>$value,'revision'=>$row['edits'][$dateField]['revision']??0,'reset'=>false,
        'original'=>$original,'currentValue'=>$row['values'][$dateField]??'','compactKind'=>$kind,
        'requestId'=>$request,'tripMove'=>true],table:$table);
    if ($placement!==null) {
        wquery("UPDATE records SET values_json=JSON_REMOVE(values_json,'$.tripClipboardDay'),updated_at=UTC_TIMESTAMP(6)
            WHERE id=? AND JSON_CONTAINS_PATH(values_json,'one','$.tripClipboardDay')",[$recordId]);
    }
    return ['row'=>$number,'column'=>$dateField,'value'=>vitrine_compact_display($saved['value'],$kind),
        'revision'=>$saved['revision'],'edited'=>$saved['edited'],'original'=>$original,'baseHash'=>$row['baseHash']]
        +array_intersect_key($saved,['rowToken'=>true,'rowVersion'=>true]);
}

function workspace_trip_reorder_selection(array $table,mixed $selection,int $source,string $sourceDate,string $date,
    ?int $target,?int $draft,bool $after,string $request): array {
    if (!is_array($selection) || !array_is_list($selection) || count($selection)<2 || count($selection)>100) {
        throw new ApiError('invalid_order','Выберите от 2 до 100 сохранённых рейсов одного дня.');
    }
    $tokens=[];
    foreach ($selection as $item) {
        $number=$item['row']??null;
        $token=$item['rowToken']??null;
        if (!is_int($number) || $number<2 || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token) ||
            isset($tokens[$number])) {
            throw new ApiError('invalid_order','Проверьте выбранные рейсы и выделите их снова.');
        }
        $tokens[$number]=$token;
    }
    if (!isset($tokens[$source]) || ($target!==null && isset($tokens[$target]))) {
        throw new ApiError('invalid_order','Перетащите выбранные рейсы за ручку одной из выделенных строк.');
    }
    $actor=workspace_current_user()['id'];
    return workspace_transaction(static function() use ($table,$tokens,$sourceDate,$date,$target,$draft,$after,$request,$actor): array {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $numbers=array_keys($tokens);
        $days=[$sourceDate,$date];
        $members=workspace_trip_order_members($table,$days);
        $ranks=workspace_trip_row_order_ranks($days,$table['id']);
        $groups=workspace_trip_row_order_apply($members,$table['id'],$ranks);
        if (array_values(array_intersect($groups[$sourceDate],$numbers))!==$numbers ||
            ($target!==null && !in_array($target,$groups[$date],true))) {
            throw new ApiError('revision_conflict','День или порядок выбранных рейсов изменился. Выберите рейсы снова.',409);
        }
        $slots=implode(',',array_fill(0,count($numbers),'?'));
        $records=array_column(wquery("SELECT id,row_num,updated_at,archived,values_json FROM records
            WHERE table_id=? AND archived=FALSE AND row_num IN ($slots) FOR UPDATE",[$table['id'],...$numbers])->fetchAll(),null,'row_num');
        foreach ($tokens as $number=>$token) {
            if (!isset($records[$number]) || !hash_equals(workspace_table_row_token($records[$number]),$token)) {
                throw new ApiError('revision_conflict','Один из выбранных рейсов изменился. Выберите рейсы снова.',409);
            }
        }
        $targetRanks=$ranks[$date]??[];
        $slot=$draft===null ? null : (int)substr((string)$draft,9);
        if ($target===null && !$members[$date] && $date>workspace_trip_today()->modify('+'.WORKSPACE_TRIP_DAYS_AHEAD.' days')->format('Y-m-d')
            && ($slot===null || !in_array(-$slot,$targetRanks,true))) workspace_trip_slot_conflict();
        $destination=$slot===null
            ? workspace_trip_slot_insert($targetRanks,$groups[$date],$numbers,$target,$after)
            : workspace_trip_drop_in_slot($targetRanks,$groups[$date],$numbers[0],$slot);
        if ($destination===null) workspace_trip_slot_conflict();
        if ($slot!==null) {
            $destination=workspace_trip_slot_insert($destination,[...$groups[$date],$numbers[0]],array_slice($numbers,1),$numbers[0],true);
        }
        $data=vitrine_data($numbers,table:$table);
        $rows=array_column($data['rows'],null,'rowIndex');
        if (count($rows)!==count($numbers)) {
            throw new ApiError('revision_conflict','Один из выбранных рейсов недоступен. Выберите рейсы снова.',409);
        }
        $dateCells=[];
        foreach ($numbers as $number) {
            $record=$records[$number];
            $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
            $cell=workspace_trip_reorder_date_cell($table,$rows[$number],(int)$record['id'],$values,$values['tripClipboardDay']??null,
                $date,'F',$request.'-date-'.$number);
            if ($cell!==null) $dateCells[]=$cell;
        }
        $origin=workspace_trip_remove_positions($ranks[$sourceDate]??[],$groups[$sourceDate],$numbers);
        workspace_trip_write_row_order($table['id'],$sourceDate,$origin);
        workspace_trip_write_row_order($table['id'],$date,$destination);
        $before=array_flip($groups[$sourceDate]);
        $afterPositions=array_flip(array_values(array_filter($destination,static fn(mixed $row): bool=>is_int($row) && $row>1)));
        foreach ($numbers as $number) {
            workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$records[$number]['id'],'row'=>$number,'label'=>'Порядок рейсов',
                'before'=>['date'=>$sourceDate,'position'=>$before[$number]+1],
                'after'=>['date'=>$date,'position'=>$afterPositions[$number]+1],
                'action'=>'reorder','category'=>'row','requestId'=>$request]);
        }
        workspace_event('row.changed',['tableSlug'=>'vyvoz','action'=>'moveTripRange','actorId'=>$actor,'requestId'=>$request]
            +workspace_undo_broadcast_rows($numbers));
        $result=['saved'=>true,'changed'=>true,'rowIds'=>$numbers,'dateCells'=>$dateCells];
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$request,wjson($result)]);
        return $result;
    },true);
}

/** Prove an order transition without putting group members or dated keys on the event stream. */
function workspace_trip_reorder_event_projection(string $source,string $destination,bool $after,array $groups,
    array $ranks,string $today): ?array {
    if (array_sum(array_map('count',$groups['before']))>512) return null;
    $crosses=$source!==$destination;
    $beforeSlots=workspace_trip_reordered_slot_projections($ranks,$groups['before']);
    $slotPair=static fn(array $slots): array=>[$slots[$source]??null,$crosses ? ($slots[$destination]??null) : null];
    $before=$groups['before'];
    $changed=$groups['after'];
    $slots=$slotPair($groups['slots']);
    $snapshot=[$source,$destination,$before[$source],$crosses ? $before[$destination] : null,
        $changed[$source],$crosses ? $changed[$destination] : null,$slotPair($beforeSlots),$slots];
    $projection=['today'=>$today,'after'=>$after,'slots'=>$slots,'signature'=>hash('sha256',wjson($snapshot))];
    return strlen(wjson($projection))<=4096 ? $projection : null;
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
