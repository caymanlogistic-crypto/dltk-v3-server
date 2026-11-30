<?php
declare(strict_types=1);

function workspace_table_row_token(array $record): string {
    return hash('sha256',$record['id'].'|'.$record['updated_at'].'|'.$record['archived'].'|'.$record['values_json']);
}

function workspace_write_table_row_state(array $table,array $record,string $action,?string $reason,
    ?string $request=null,?array $deleteMarker=null): void {
    $archived=$action!=='restore';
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
    workspace_event('row.changed',['tableSlug'=>$table['slug'],'row'=>$row,'action'=>$action,'requestId'=>$request]);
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
    // This map only records revisions of dates edited in the services dialog.
    unset($values['tripServiceDateEdits']);
    return workspace_trip_has_content($values);
}

function workspace_remove_empty_trip(array $table,array $record,array $values,string $request,?int $undoUser=null): bool {
    if ($table['slug']!=='vyvoz' || $record['archived'] || workspace_trip_values_have_content($values)) return false;
    $id=(int)$record['id'];
    if (wquery('SELECT 1 FROM record_references WHERE record_id=? LIMIT 1',[$id])->fetchColumn()) return false;
    if (wquery("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fleet_trip_documents'")->fetchColumn()
        && workspace_trip_has_content(wquery('SELECT document_text FROM fleet_trip_documents WHERE record_id=?',[$id])->fetchColumn() ?: '')) return false;
    $marker=$undoUser===null ? null : ['pasteRequestId'=>$request,'userId'=>$undoUser];
    workspace_write_table_row_state($table,$record,'delete','После редактирования строка стала пустой.',$request,$marker);
    return true;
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
            workspace_db()->commit();
            return ['name'=>$name];
        }
        $archived=$action!=='restore';
        if ($reason===null && $wasArchived===$archived) workspace_directory_conflict();
        workspace_write_table_row_state($table,$record,$action,$reason);
        workspace_db()->commit();
        return ['name'=>$name];
    } catch (Throwable $error) {
        if (workspace_db()->inTransaction()) workspace_db()->rollBack();
        throw $error;
    }
}
