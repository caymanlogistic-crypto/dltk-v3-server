<?php
declare(strict_types=1);

function workspace_trip_logist_options(array $people): array {
    $options=[];
    foreach ($people as $id=>$person) {
        if ($person['eligible']) $options[]=['value'=>(string)$id,'label'=>$person['label']];
    }
    return $options;
}

function workspace_trip_logist_save(array $body): array {
    $table=workspace_trip_view_grid(workspace_table());
    if ($table['slug']!=='vyvoz' || !in_array('AM',array_column($table['columns'],'letter'),true) ||
        in_array($_GET['archive']??null,['1','all'],true)) {
        throw new ApiError('not_found','Назначение доступно в активном «Автовывозе».',404);
    }
    workspace_require('field','AM','view',$table['id']);
    $row=$body['row']??null;
    $accountId=$body['accountId']??null;
    $revision=$body['revision']??null;
    $request=$body['requestId']??null;
    if (!is_int($row) || $row<=1 || !is_int($accountId) || $accountId<0 || !is_int($revision) || $revision<0 ||
        !is_string($request) || !preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D',$request)) {
        throw new ApiError('invalid_edit','Проверьте данные назначения логиста.');
    }
    $actor=workspace_current_user();
    return workspace_transaction(static function() use ($table,$row,$accountId,$revision,$request,$actor): array {
        $record=wquery('SELECT r.id,r.values_json,r.baseline_json,r.metadata_zlib FROM records r
            WHERE r.table_id=? AND r.row_num=? AND r.archived=FALSE AND '.workspace_archive_row_visible().' AND '.
            workspace_active_row_visible().' FOR UPDATE',
            [$table['id'],$row,'$.'.$table['carrier_column'],$table['carrier_column']])->fetch();
        if (!$record) throw new ApiError('not_found','Рейс не найден.',404);
        $cached=wquery('SELECT result FROM request_deduplication WHERE user_id=? AND request_id=?',
            [$actor['id'],$request])->fetchColumn();
        if ($cached!==false) return json_decode($cached,true,512,JSON_THROW_ON_ERROR);
        $currentRevision=(int)wquery("SELECT revision FROM cell_versions WHERE record_id=? AND field_key='AM'",
            [$record['id']])->fetchColumn();
        if ($revision!==$currentRevision) {
            throw new ApiError('revision_conflict','Коллега уже изменил логиста. Ваш выбор сохранён. Откройте актуальное значение перед повторным сохранением.',409);
        }
        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $previousId=(int)($values['tripLogistAccountId']??0);
        $people=workspace_carrier_logist_people();
        if ($accountId && $accountId!==$previousId && empty($people[$accountId]['eligible'])) {
            throw new ApiError('invalid_logist','Выберите действующего логиста из учётных записей.');
        }
        $automatic='';
        if (!$previousId || !$accountId) {
            $link=vitrine_catalog_links($table)['S']??null;
            if ($link!==null) {
                $reference=wquery("SELECT e.id,e.catalog_id AS catalogId FROM record_references rr
                    JOIN catalog_entries e ON e.id=rr.entry_id WHERE rr.record_id=? AND rr.field_key='S'",
                    [$record['id']])->fetch()?:null;
                $names=$reference && (int)$reference['catalogId']===$link['id'] ? [] : vitrine_trip_people_catalog_names($link['id']);
                $carrierId=vitrine_trip_people_source_id($link,$reference,$names,workspace_string($values['S']??''));
                $automaticId=workspace_carrier_logist_accounts($link['id'])[$carrierId]??0;
                $automatic=$people[$automaticId]['label']??'';
            }
        }
        $value=$accountId ? ($people[$accountId]['label']??'') : $automatic;
        $changed=$previousId!==$accountId;
        $result=['row'=>$row,'column'=>'AM','tableSlug'=>'vyvoz','value'=>$value,'edited'=>(bool)$accountId,
            'revision'=>$currentRevision+(int)$changed,'selectedChoice'=>(string)$accountId,
            'original'=>vitrine_catalog_original_value($record,'AM'),'baseHash'=>hash('sha256',$record['baseline_json']),
            'actorId'=>$actor['id'],'actorName'=>$actor['name'],'requestId'=>$request,'action'=>$accountId ? 'edit' : 'reset'];
        if ($changed) {
            if ($accountId) $values['tripLogistAccountId']=$accountId;
            else unset($values['tripLogistAccountId']);
            wquery('UPDATE records SET values_json=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',[wjson($values),$record['id']]);
            wquery("INSERT INTO cell_versions(record_id,field_key,value,revision,active) VALUES(?,'AM',?,?,?)
                ON DUPLICATE KEY UPDATE value=VALUES(value),revision=VALUES(revision),active=VALUES(active)",
                [$record['id'],$value,$result['revision'],(int)$result['edited']]);
            $saved=wquery('SELECT id,updated_at,archived,values_json FROM records WHERE id=?',[$record['id']])->fetch();
            $result+=['rowToken'=>workspace_table_row_token($saved),'rowVersion'=>$saved['updated_at']];
            workspace_audit(['tableId'=>$table['id'],'recordId'=>(int)$record['id'],'row'=>$row,'column'=>'AM',
                'label'=>next_label($table['columns'],'AM'),'before'=>$previousId ? ($people[$previousId]['label']??'') : $automatic,
                'after'=>$value,'action'=>$result['action'],'requestId'=>$request,'operationId'=>$request]);
            workspace_event('cell.changed',$result);
        }
        wquery('INSERT INTO request_deduplication VALUES(?,?,?)',[$actor['id'],$request,wjson($result)]);
        return $result;
    });
}
