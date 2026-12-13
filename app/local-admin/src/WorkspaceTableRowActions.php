<?php
declare(strict_types=1);

function workspace_table_row_token(array $record): string {
    return hash('sha256',$record['id'].'|'.$record['updated_at'].'|'.$record['archived'].'|'.$record['values_json']);
}

function workspace_write_table_row_state(array $table,array $record,string $action,?string $reason,
    ?string $request=null,?array $deleteMarker=null,bool $publish=true,bool $slotsReleased=false,bool $keepVacancy=true): void {
    $archived=$action!=='restore';
    if ($table['slug']==='vyvoz' && $archived!==(bool)$record['archived']) {
        require_once __DIR__.'/WorkspaceTripDates.php';
        if (!$archived) workspace_trip_restore_record_slot($table,$record);
        elseif (!$slotsReleased) workspace_trip_release_record_slots($table,[$record],$keepVacancy);
    }
    wquery('UPDATE records SET archived=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[(int)$archived,$record['id']]);
    $after=['archived'=>$archived];
    if ($action==='delete') {
        wquery('INSERT INTO workspace_meta (`key`,value) VALUES(?,?)',
            ['directory_deleted_record_'.$record['id'],wjson($deleteMarker??true)]);
        $after+=['deleted'=>true,'reason'=>$reason];
    }
    $row=(int)$record['row_num'];
    workspace_audit(['category'=>'row','label'=>'Строка','tableId'=>$table['id'],'recordId'=>(int)$record['id'],
        'row'=>$row,'before'=>['archived'=>(bool)$record['archived']],'after'=>$after,'action'=>$action,'requestId'=>$request]);
    if ($publish) workspace_event('row.changed',['tableSlug'=>$table['slug'],'row'=>$row,'action'=>$action,'requestId'=>$request]);
}

function workspace_delete_selected_table_rows(array $body): array {
    workspace_role_matrix_require('trip.delete');
    $table=workspace_table();
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    $selection=$body['rows']??null;
    $request=$body['requestId']??null;
    if (!workspace_vitrine_supports_row_selection($table['slug']) || in_array($_GET['archive']??null,['1','all'],true) || !is_array($selection)
        || !array_is_list($selection) || !$selection || count($selection)>100
        || !is_string($request) || !preg_match('/^[a-f0-9-]{36}$/D',$request)) {
        throw new ApiError('invalid_row','Выберите до 100 строк в активной таблице.');
    }
    $tripGrid=$table['slug']==='vyvoz';
    $expected=[];
    foreach ($selection as $item) {
        $number=$item['row']??null;
        $token=$item['rowToken']??null;
        if (!is_int($number) || ($number<2 && !($tripGrid && workspace_trip_draft_key($number))) || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)
            || isset($expected[$number])) throw new ApiError('invalid_row','Проверьте выбранные строки.');
        $expected[$number]=$token;
    }
    $reason=workspace_row_delete_reason($body['reason']??null);
    $actor=workspace_current_user()['id'];
    return workspace_transaction(static function () use ($table,$expected,$reason,$request,$actor,$tripGrid): array {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$request])->fetchColumn();
        if ($cached) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $ids=array_keys($expected);
        $saved=array_values(array_filter($ids,static fn(int $row): bool=>$row>0));
        $virtual=array_values(array_diff($ids,$saved));
        $mask=implode(',',array_fill(0,count($saved),'?'));
        $records=$saved ? wquery("SELECT * FROM records WHERE table_id=? AND archived=0 AND row_num IN ($mask) FOR UPDATE",
            [$table['id'],...$saved])->fetchAll() : [];
        if (count($records)!==count($saved)) workspace_directory_conflict();
        foreach ($records as $record) {
            if (!hash_equals(workspace_table_row_token($record),$expected[$record['row_num']])) workspace_directory_conflict();
        }
        require_once __DIR__.'/WorkspaceTripDates.php';
        if ($virtual) {
            $template=vitrine_data([min($virtual)])['tripDraft'];
            foreach ($virtual as $row) {
                if (!$template || !hash_equals($template['baseHash'],$expected[$row])) workspace_directory_conflict();
            }
            workspace_trip_delete_virtual_rows($table,$virtual,$request);
        }
        if ($tripGrid) workspace_trip_release_record_slots($table,$records,keepVacancy:false);
        foreach ($records as $record) {
            workspace_write_table_row_state($table,$record,'delete',$reason,$request,publish:false,slotsReleased:true);
        }
        workspace_event('row.changed',['tableSlug'=>$table['slug'],'action'=>'delete','row'=>$ids[0],'deletedRows'=>$ids,'requestId'=>$request]);
        $result=['deletedRows'=>$ids];
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$request,wjson($result)]);
        return $result;
    });
}

function workspace_trip_has_content(mixed $value): bool {
    if (is_array($value)) {
        foreach ($value as $item) if (workspace_trip_has_content($item)) return true;
        return false;
    }
    if (is_string($value)) return preg_match('/[^\s\p{Z}]/u',$value)!==0;
    return $value!==null;
}

function workspace_trip_values_have_content(array $values): bool {
    unset($values['tripServiceDateEdits'],$values['tripClipboardDay'],$values['tripIntentionalBlank'],$values['tripManualGrey']);
    return workspace_trip_has_content($values);
}

function workspace_set_trip_row_grey(array $body): array {
    $table=workspace_table();
    if (!workspace_vitrine_supports_row_selection($table['slug']) || in_array($_GET['archive']??null,['1','all'],true)) {
        throw new ApiError('forbidden','Отметка доступна в активной таблице.',403);
    }
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    $row=$body['row']??null;
    $grey=$body['grey']??null;
    $token=$body['rowToken']??null;
    $request=$body['requestId']??null;
    $draftAnchor=$body['draftAnchor']??null;
    $draftTransit=($body['draftTransit']??false)===true;
    if (!is_int($row) || ($row<2 && !($table['slug']==='vyvoz' && workspace_trip_draft_key($row))) ||
        !is_bool($grey) || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token) ||
        !is_string($request) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di',$request)) {
        throw new ApiError('invalid_row','Проверьте выбранную строку.');
    }
    $actor=workspace_current_user()['id'];
    return workspace_transaction(static function () use ($table,$row,$grey,$token,$draftAnchor,$draftTransit,$request,$actor): array {
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',[$actor,$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $draft=$row<0 ? $row : null;
        if ($draft!==null) {
            $template=vitrine_data([$draft],table:$table)['tripDraft'];
            if (!$template || !hash_equals($template['baseHash'],$token)) workspace_directory_conflict();
            $day=workspace_trip_whole_row_day($table,$draft,$draftAnchor);
            if (!$grey) return ['row'=>$row,'rowToken'=>$token,'grey'=>false,'changed'=>false];
            $tripStatus=$draftTransit ? workspace_trip_transit_draft_status($table,$draft) : null;
            $row=workspace_create_record($table,null,$day==='flat' ? null : $day,true,tripStatus:$tripStatus);
            if (workspace_trip_is_general_draft($draft)) {
                workspace_trip_retire_general_drafts($table['id'],[$draft]);
            } else {
                workspace_trip_claim_draft_slots($table,[$draft=>['row'=>$row,'slot'=>true]],$request);
            }
        }
        $rowQuery='SELECT id,updated_at,archived,values_json FROM records WHERE table_id=? AND row_num=? AND archived=0 FOR UPDATE';
        $record=wquery($rowQuery,[$table['id'],$row])->fetch();
        if (!$record || ($draft===null && !hash_equals(workspace_table_row_token($record),$token))) {
            workspace_directory_conflict();
        }
        $previous=(json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR)['tripManualGrey']??null)===true;
        $changed=$previous!==$grey;
        if ($changed) {
            $values=$grey ? "JSON_SET(values_json,'$.tripManualGrey',CAST('true' AS JSON))"
                : "JSON_REMOVE(values_json,'$.tripManualGrey')";
            wquery("UPDATE records SET values_json=$values,updated_at=UTC_TIMESTAMP(6) WHERE id=?",[$record['id']]);
            $record=wquery($rowQuery,[$table['id'],$row])->fetch();
            workspace_audit(['tableId'=>$table['id'],'row'=>$row,'recordId'=>(int)$record['id'],'label'=>'Серая отметка',
                'before'=>$previous,'after'=>$grey,'action'=>'edit','category'=>'row','requestId'=>$request]);
        }
        $result=['row'=>$row,'rowToken'=>workspace_table_row_token($record),'grey'=>$grey,
            'rowVersion'=>$record['updated_at'],'changed'=>$changed]+
            ($draft===null ? [] : ['draftRow'=>$draft]);
        if ($changed) {
            workspace_event('row.changed',['tableSlug'=>$table['slug'],'action'=>'setRowGrey','actorId'=>$actor,
                'requestId'=>$request,'row'=>$row,'grey'=>$grey,'rowToken'=>$result['rowToken'],
                'rowVersion'=>$result['rowVersion']]
                +($draft===null ? [] : ['insertedRows'=>[$row]]));
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor,$request,wjson($result)]);
        return $result;
    },true);
}

function workspace_can_remove_empty_trip(array $table,array $record,array $values): bool {
    if ($table['slug']!=='vyvoz' || $record['archived'] || !empty($values['tripIntentionalBlank']) ||
        workspace_trip_values_have_content($values)) return false;
    $id=(int)$record['id'];
    if (wquery('SELECT 1 FROM record_references WHERE record_id=? LIMIT 1',[$id])->fetchColumn()) return false;
    if (wquery("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fleet_trip_documents'")->fetchColumn()
        && workspace_trip_has_content(wquery('SELECT document_text FROM fleet_trip_documents WHERE record_id=?',[$id])->fetchColumn() ?: '')) return false;
    return true;
}

function workspace_remove_empty_trip(array $table,array $record,array $values,string $request): bool {
    if (!workspace_can_remove_empty_trip($table,$record,$values)) return false;
    workspace_write_table_row_state($table,$record,'delete','После редактирования строка стала пустой.',$request);
    return true;
}

function workspace_remove_empty_trips_after_paste(array $table,array $records,string $request,int $undoUser): array {
    $removable=array_filter($records,static fn(array $record): bool=>workspace_can_remove_empty_trip(
        $table,$record,json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR)));
    if (!$removable) return [];
    require_once __DIR__.'/WorkspaceTripDates.php';
    workspace_trip_release_record_slots($table,$removable);
    $marker=['pasteRequestId'=>$request,'userId'=>$undoUser];
    foreach ($removable as $record) {
        workspace_write_table_row_state($table,$record,'delete','После редактирования строка стала пустой.',
            $request,$marker,slotsReleased:true);
    }
    return array_map('intval',array_column($removable,'row_num'));
}

function workspace_restore_empty_trip_after_paste(array $table,int $row,string $pasteRequest,int $user,string $request): void {
    $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? AND archived=TRUE FOR UPDATE',[$table['id'],$row])->fetch();
    $key='directory_deleted_record_'.($record['id']??0);
    $marker=$record ? json_decode((string)wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn(),true) : null;
    if (($marker['pasteRequestId']??null)!==$pasteRequest || ($marker['userId']??null)!==$user) {
        throw new ApiError('revision_conflict','После вставки строка изменилась. Отмена не выполнена.',409);
    }
    wquery('DELETE FROM workspace_meta WHERE `key`=?',[$key]);
    workspace_write_table_row_state($table,$record,'restore',null,$request);
}

function workspace_table_row_action(array $body): array {
    $table=workspace_table();
    workspace_require('table',(string)$table['id'],'edit',$table['id']);
    $action=$body['action'];
    if (in_array($action,['archive','restore'],true)) workspace_require_table_archive($table['slug']);
    if (workspace_vitrine_supports_row_selection($table['slug'])) {
        $permission=['archive'=>'trip.archive','restore'=>'trip.restore','delete'=>'trip.delete','check_delete'=>'trip.delete'][$action]??null;
        if ($permission!==null) workspace_role_matrix_require($permission);
    }
    $row=$body['row']??null;
    if (!in_array($action,['check_delete','delete','archive','restore'],true) || !is_int($row) ||
        $row<1 || !is_string($body['rowToken']??null)) {
        throw new ApiError('invalid_row','Выберите сохранённую строку.');
    }
    $reason=$action==='delete' ? workspace_row_delete_reason($body['reason']??null) : null;
    workspace_begin();
    try {
        $record=wquery('SELECT * FROM records WHERE table_id=? AND row_num=? FOR UPDATE',[$table['id'],$row])->fetch();
        if (!$record || workspace_row_deleted('directory_deleted_record_',(int)$record['id'])) {
            throw new ApiError('not_found','Строка не найдена.',404);
        }
        if (!hash_equals(workspace_table_row_token($record),$body['rowToken'])) workspace_directory_conflict();
        $name='Строка '.$row;
        $wasArchived=(bool)$record['archived'];
        if ($action==='check_delete') {
            workspace_commit();
            return ['name'=>$name];
        }
        $archived=$action!=='restore';
        if ($reason===null && $wasArchived===$archived) workspace_directory_conflict();
        workspace_write_table_row_state($table,$record,$action,$reason,keepVacancy:$action!=='delete');
        workspace_commit();
        return ['name'=>$name];
    } catch (Throwable $error) {
        if (workspace_db()->inTransaction()) workspace_db()->rollBack();
        throw $error;
    }
}
