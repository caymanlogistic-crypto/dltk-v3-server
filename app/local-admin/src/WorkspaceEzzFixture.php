<?php
declare(strict_types=1);

function workspace_ezz_fixture_enabled(): bool {
    $config=runtime_config();
    return ($config['EZZ_FIXTURE_ENABLED']??null)==='1'
        && parse_url($config['APP_URL'],PHP_URL_HOST)==='127.0.0.1'
        && str_starts_with($config['DB_NAME'],'ezz_fixture_');
}

function workspace_ezz_uuid(): string {
    $bytes=random_bytes(16);
    $bytes[6]=chr(ord($bytes[6])&15|64);
    $bytes[8]=chr(ord($bytes[8])&63|128);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
}

function workspace_ezz_fixture_message(string $operationId,bool $lock=false): ?array {
    return wquery('SELECT * FROM trip_ezz_fixture_messages WHERE operation_id=?'.($lock ? ' FOR UPDATE' : ''),
        [$operationId])->fetch() ?: null;
}

function workspace_ezz_fixture_draft(string $operationId,int $expected,array $payload): void {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $message=workspace_ezz_fixture_message($operationId,true);
        $receiptLost=false;
        if ($message===null) {
            if ($expected!==0) throw new ApiError('ezz_conflict','Испытательный черновик изменился.',409);
            wquery("INSERT INTO trip_ezz_fixture_messages
                (operation_id,revision,state,payload_json,box_id,message_id,entity_id,title_id,external_uuid)
                VALUES (?,1,'draft',?,?,?,?,?,?)",[$operationId,wjson($payload),$payload['shipperBox'],
                workspace_ezz_uuid(),workspace_ezz_uuid(),workspace_ezz_uuid(),$operationId]);
            $receiptLost=runtime_config()['EZZ_FIXTURE_LOSE_FIRST_RESPONSE']??null;
        } elseif ($message['state']==='draft' && (int)$message['revision']===$expected) {
            wquery('UPDATE trip_ezz_fixture_messages SET revision=revision+1,payload_json=?,message_id=?,entity_id=?,title_id=?
                WHERE operation_id=?',[wjson($payload),workspace_ezz_uuid(),workspace_ezz_uuid(),workspace_ezz_uuid(),$operationId]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    if ($receiptLost==='1') throw new ApiError('ezz_timeout','Ответ испытательного контура потерян. Повторите сохранение.',504);
}

function workspace_ezz_observe(int $recordId): void {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $document=workspace_ezz_document($recordId,true);
        $provider=$document ? workspace_ezz_fixture_message($document['operation_id'],true) : null;
        if ($provider && (int)$provider['revision']>(int)$document['revision']) {
            $reference=workspace_ezz_reference($provider);
            wquery('UPDATE trip_ezz_documents SET revision=?,state=?,payload_json=?,pending_json=NULL,
                box_id=?,message_id=?,entity_id=?,title_id=?,external_uuid=?,reason=? WHERE record_id=?',
                [$provider['revision'],$provider['state'],$provider['payload_json'],...array_values($reference),$provider['reason'],$recordId]);
            wquery('INSERT INTO trip_ezz_transitions (record_id,revision,state,reference_json,reason) VALUES (?,?,?,?,?)',
                [$recordId,$provider['revision'],$provider['state'],wjson($reference),$provider['reason']]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function workspace_ezz_fixture_endpoint(string $method): never {
    if (!workspace_ezz_fixture_enabled()) throw new ApiError('not_found','Испытательный сценарий недоступен.',404);
    require_once __DIR__.'/Vitrine.php';
    $table=workspace_table('vyvoz');
    workspace_ezz_require($table);
    workspace_role_matrix_require('trip.ezz.prepare');
    $input=$method==='POST' ? wbody() : $_GET;
    $id=filter_var($input['recordId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || !isset(workspace_ezz_trips($table,[$id],true)[$id])) {
        throw new ApiError('ezz_trip','Рейс недоступен.',404);
    }
    $document=workspace_ezz_document($id);
    $message=$document ? workspace_ezz_fixture_message($document['operation_id']) : null;
    if (!$message) throw new ApiError('not_found','Испытательный документ не найден.',404);
    if ($method==='POST') {
        $next=$input['action']??'';
        $required=match ($next) {'sent'=>'draft','accepted','rejected'=>'sent',default=>null};
        $reason=$input['reason']??'';
        if (!$required || !is_string($reason) || mb_strlen($reason)>1000 || ($next==='rejected' && trim($reason)==='')) {
            throw new ApiError('ezz_fixture_transition','Выберите действие и укажите причину отказа.');
        }
        $reference=$next==='sent' ? [workspace_ezz_uuid(),workspace_ezz_uuid(),workspace_ezz_uuid()]
            : [$message['message_id'],$message['entity_id'],workspace_ezz_uuid()];
        $updated=wquery('UPDATE trip_ezz_fixture_messages SET state=?,revision=revision+1,
            reason=?,message_id=?,entity_id=?,title_id=? WHERE operation_id=? AND state=? AND revision=?',
            [$next,$next==='rejected' ? trim($reason) : '',...$reference,$message['operation_id'],$required,$message['revision']]);
        if ($updated->rowCount()!==1) throw new ApiError('ezz_fixture_transition','Испытательный статус уже изменился.',409);
        workspace_ezz_observe($id);
        json_response(['state'=>$next,'label'=>WORKSPACE_EZZ_STATUS[$next]]);
    }
    if (str_contains($_SERVER['HTTP_ACCEPT']??'','application/json')) {
        json_response(['state'=>$message['state'],'label'=>WORKSPACE_EZZ_STATUS[$message['state']],
            'reference'=>workspace_ezz_reference($message),'reason'=>$message['reason']]);
    }
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__.'/../views/vitrine-ezz-fixture.php';
    exit;
}
