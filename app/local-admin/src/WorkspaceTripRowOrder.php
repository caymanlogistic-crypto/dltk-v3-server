<?php
declare(strict_types=1);

function workspace_trip_row_order_prefix(int $tableId): string {
    return 'trip-row-order-'.$tableId.'-';
}

/** Retain ranked members of each date and append unranked members in row-number order. */
function workspace_trip_row_order_apply(array $groups,int $tableId): array {
    if (!$groups) return $groups;
    $prefix=workspace_trip_row_order_prefix($tableId);
    $orders=count($groups)<=2
        ? wquery('SELECT `key`,value FROM workspace_meta WHERE `key` IN ('.implode(',',array_fill(0,count($groups),'?')).')',
            array_map(static fn(string $day): string=>$prefix.$day,array_keys($groups)))
        : wquery('SELECT `key`,value FROM workspace_meta WHERE `key` LIKE ?',[$prefix.'%']);
    foreach ($orders as $order) {
        $date=substr($order['key'],strlen($prefix));
        if (!isset($groups[$date])) continue;
        $ranks=json_decode($order['value'],true);
        if (!is_array($ranks)) continue;
        $remaining=array_fill_keys($groups[$date],true);
        $ranked=[];
        foreach ($ranks as $row) {
            if (!is_int($row) || !isset($remaining[$row])) continue;
            $ranked[]=$row;
            unset($remaining[$row]);
        }
        $groups[$date]=[...$ranked,...array_keys($remaining)];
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
    $requestId=$move['requestId']??null;
    if (!is_int($source) || $source<=1 || ($target!==null && (!is_int($target) || $target<=1 || $source===$target)) ||
        !is_bool($after) || !workspace_trip_move_date_valid($date) || !workspace_trip_move_date_valid($sourceDate) ||
        !is_string($requestId) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$requestId)) {
        throw new ApiError('invalid_order','Выберите строку и день для переноса.');
    }
    $crossesDay=$sourceDate!==$date;
    if ($crossesDay) workspace_require('field','F','edit',$table['id']);
    $actor=workspace_current_user()['id'];
    $result=workspace_transaction(static function () use ($table,$source,$target,$after,$date,$sourceDate,$crossesDay,$requestId,$actor): array {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$requestId])->fetchColumn();
        if ($cached) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $records=wquery("SELECT r.id,r.row_num,JSON_EXTRACT(r.values_json,'$.F') AS trip_date
            FROM records r WHERE r.table_id=? AND r.archived=FALSE
              AND JSON_EXTRACT(r.values_json,'$.F') IS NOT NULL
              AND (r.metadata_zlib IS NULL OR REGEXP_LIKE(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.values_json,?)),''),'[^[:space:] ]')
                OR EXISTS (SELECT 1 FROM cell_versions v WHERE v.record_id=r.id AND v.field_key=? AND v.revision>0 AND v.value=''))
            ORDER BY r.row_num",[$table['id'],'$.'.$table['carrier_column'],$table['carrier_column']]);
        $groups=[$sourceDate=>[],$date=>[]];
        $parsed=[];
        $recordId=null;
        foreach ($records as $record) {
            $row=(int)$record['row_num'];
            $raw=$record['trip_date'];
            if (!array_key_exists($raw,$parsed)) $parsed[$raw]=workspace_trip_date_key(json_decode($raw,true));
            $day=$parsed[$raw];
            if (!isset($groups[$day])) continue;
            $groups[$day][]=$row;
            if ($row===$source && $day===$sourceDate) $recordId=(int)$record['id'];
        }
        $records->closeCursor();
        if ($recordId===null || ($target!==null && !in_array($target,$groups[$date],true)) ||
            ($target===null && !$groups[$date] && $date>workspace_trip_today()->modify('+7 days')->format('Y-m-d'))) {
            throw new ApiError('invalid_order','Строка или дата рейса изменилась. Обновите таблицу и повторите перенос.',409);
        }
        $ordered=workspace_trip_row_order_apply($groups,$table['id']);
        $current=$ordered[$date];
        $next=array_values(array_filter($current,static fn(int $row): bool=>$row!==$source));
        $position=$target===null ? count($next) : array_search($target,$next,true)+(int)$after;
        array_splice($next,$position,0,[$source]);
        $result=['saved'=>true,'changed'=>$crossesDay || $next!==$current];
        if (!$result['changed']) return $result;
        $before=array_search($source,$ordered[$sourceDate],true)+1;
        $prefix=workspace_trip_row_order_prefix($table['id']);
        $nextGroups=[$date=>$next];
        if ($crossesDay) {
            $data=vitrine_data([$source]);
            $row=$data['rows'][0];
            $original=$row['originalValues']['F']??'';
            $saved=vitrine_store(['action'=>'save','row'=>$source,'column'=>'F',
                'value'=>workspace_trip_date_display($date),'revision'=>$row['edits']['F']['revision']??0,
                'reset'=>false,'original'=>$original,'currentValue'=>$row['values']['F']??'',
                'compactKind'=>'date','requestId'=>$requestId.'-date','tripMove'=>true]);
            $result['dateCell']=['row'=>$source,'column'=>'F','value'=>vitrine_compact_display($saved['value'],'date'),
                'revision'=>$saved['revision'],'edited'=>$saved['edited'],'original'=>$original,'baseHash'=>$row['baseHash']];
            $oldOrder=array_values(array_diff($ordered[$sourceDate],[$source]));
            $nextGroups[$sourceDate]=$oldOrder;
            if ($oldOrder) wquery('UPDATE workspace_meta SET value=? WHERE `key`=?',[wjson($oldOrder),$prefix.$sourceDate]);
            else wquery('DELETE FROM workspace_meta WHERE `key`=?',[$prefix.$sourceDate]);
        }
        wquery('INSERT INTO workspace_meta(`key`,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$prefix.$date,wjson($next)]);
        workspace_audit(['tableId'=>$table['id'],'recordId'=>$recordId,'row'=>$source,'label'=>'Порядок рейсов',
            'before'=>$crossesDay ? ['date'=>$sourceDate,'position'=>$before] : $before,
            'after'=>$crossesDay ? ['date'=>$date,'position'=>$position+1] : $position+1,
            'action'=>'reorder','category'=>'row','requestId'=>$requestId]);
        workspace_event('trip.row.reordered',['tableSlug'=>'vyvoz','row'=>$source,'target'=>$target,
            'direction'=>$crossesDay ? ($date<=>$sourceDate) : ($position+1<=>$before),'requestId'=>$requestId]);
        $result['groups']=['before'=>$ordered,'after'=>$nextGroups];
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$requestId,wjson($result)]);
        return $result;
    });
    json_response($result);
}

function workspace_trip_move_date_valid(mixed $date): bool {
    return is_string($date) && preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})$/D',$date,$parts)
        && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
}
