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

function workspace_ezz_fixture_draft(array $table,int $recordId,string $operationId,int $expected,array $wanted): void {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        workspace_ezz_require_manageable(workspace_ezz_trips($table,[$recordId],true,true)[$recordId]??null);
        $document=workspace_ezz_document($recordId,true);
        if (!$document || $document['operation_id']!==$operationId) {
            throw new ApiError('ezz_conflict','Испытательный черновик изменился.',409);
        }
        if ((int)$document['revision']>$expected) {
            $db->commit();
            return;
        }
        $pending=workspace_ezz_version($document['pending_json']);
        if (!workspace_ezz_same_version($pending,$wanted)) {
            throw new ApiError('ezz_conflict','Данные сохранения изменились. Сверьте черновик.',409);
        }
        $message=workspace_ezz_fixture_message($operationId,true);
        $receiptLost=false;
        if ($message===null) {
            if ($document['state']!==null) throw new ApiError('ezz_conflict','Испытательный черновик изменился.',409);
            wquery("INSERT INTO trip_ezz_fixture_messages
                (operation_id,revision,state,payload_json,box_id,message_id,entity_id,title_id,external_uuid)
                VALUES (?,?,'draft',?,?,?,?,?,?)",[$operationId,$expected+1,workspace_ezz_version_json($wanted),$wanted['data']['shipperBox'],
                workspace_ezz_uuid(),workspace_ezz_uuid(),workspace_ezz_uuid(),$operationId]);
            $receiptLost=(runtime_config()['EZZ_FIXTURE_LOSE_FIRST_RESPONSE']??null)==='1';
        } elseif ($message['state']==='draft' && (int)$message['revision']===$expected) {
            wquery('UPDATE trip_ezz_fixture_messages SET revision=revision+1,payload_json=?,message_id=?,entity_id=?,title_id=?
                WHERE operation_id=?',[workspace_ezz_version_json($wanted),workspace_ezz_uuid(),workspace_ezz_uuid(),workspace_ezz_uuid(),$operationId]);
            $receiptLost=(runtime_config()['EZZ_FIXTURE_LOSE_REVISION']??null)===$recordId.':'.($expected+1);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    if ($receiptLost) throw new ApiError('ezz_timeout','Ответ испытательного контура потерян. Откройте заявку для проверки сохранения.',504);
}

function workspace_ezz_observe(array $table,int $recordId): void {
    workspace_transaction(static function() use ($table,$recordId): void {
        $trip=workspace_ezz_trips($table,[$recordId],true,true)[$recordId]??null;
        if (empty($trip['mayManage'])) return;
        $document=workspace_ezz_document($recordId,true);
        $provider=$document ? workspace_ezz_fixture_message($document['operation_id'],true) : null;
        if ($provider) workspace_ezz_record_observation($document,$provider);
    });
}

function workspace_ezz_record_observation(array $document,array $provider): void {
    if ((int)$provider['revision']<=(int)$document['revision']) return;
    $recordId=(int)$document['record_id'];
    $reference=workspace_ezz_reference($provider);
    $payload=$provider['payload_json'];
    $version=workspace_ezz_version($payload);
    $eventReference=$reference;
    if ($document['state']===null && $provider['state']==='draft') {
        $superseded=workspace_ezz_version($document['payload_json'])['source']['replacement']['supersededPrior']
            ?? $version['source']['replacement']['supersededPrior']??null;
        if ($superseded!==null) $eventReference['supersededPrior']=$superseded;
    }
    if (isset($version['source']['replacement']['supersededPrior'])) {
        unset($version['source']['replacement']['supersededPrior']);
        $payload=workspace_ezz_version_json($version);
    }
    wquery('UPDATE trip_ezz_documents SET revision=?,state=?,payload_json=?,pending_json=NULL,send_pending_json=NULL,status_checked_at=NULL,
        box_id=?,message_id=?,entity_id=?,title_id=?,external_uuid=?,reason=? WHERE record_id=?',
        [$provider['revision'],$provider['state'],$payload,...array_values($reference),$provider['reason'],$recordId]);
    wquery('INSERT INTO trip_ezz_transitions (record_id,revision,state,reference_json,reason) VALUES (?,?,?,?,?)',
        [$recordId,$provider['revision'],$provider['state'],wjson($eventReference),$provider['reason']]);
    if ($provider['state']==='draft') {
        $choice=$version['source']['contractChoice']??null;
        if ($choice && isset($document['pending_json'])
            && (workspace_ezz_version($document['pending_json'])['source']['contractChoice']??null)==$choice) {
            workspace_contract_remember($choice);
        }
        wquery('UPDATE trip_ezz_carrier_replies SET trip_snapshot=pending_trip_snapshot,pending_trip_snapshot=NULL
            WHERE record_id=? AND pending_trip_snapshot IS NOT NULL',[$recordId]);
    }
}

function workspace_ezz_fixture_stale_version(): never {
    throw new ApiError('ezz_fixture_version_changed','Версия документа изменилась. Откройте актуальный документ.',409);
}

function workspace_ezz_fixture_transition(array $table,int $id,string $required,string $next,string $reason,
    int $expectedRevision,string $expectedMessageId): array {
    return workspace_transaction(static function() use ($table,$id,$required,$next,$reason,$expectedRevision,$expectedMessageId): array {
        $trip=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true,true)[$id]??null);
        if ($next==='sent') workspace_ezz_require_unissued($id,forSending:true,selection:workspace_ezz_trip_documents([$trip])[$id]??[]);
        $fixtureReply=$next==='accepted' ? workspace_client_catalog_metadata('ezz_fixture_replies')[$id]??null : null;
        $document=workspace_ezz_document($id,true);
        $message=$document ? workspace_ezz_fixture_message($document['operation_id'],true) : null;
        if (!$message || $message['state']!==$required || (int)$message['revision']!==$expectedRevision
            || $message['message_id']!==$expectedMessageId) {
            workspace_ezz_fixture_stale_version();
        }
        if ($next==='sent') {
            $restriction=workspace_ezz_restriction($trip);
            if ($restriction!=='') throw new ApiError('ezz_changed',$restriction,409);
            $sources=workspace_ezz_source_snapshot($table,$trip);
            $version=workspace_ezz_version($message['payload_json']);
            workspace_ezz_check_source_revision(workspace_ezz_source_changes($version['source']['revision']??null,
                $sources['stamp']['revision']));
            $errors=workspace_ezz_validate($version['data']);
            if ($errors) throw new ApiError('ezz_validation','Исправьте поля черновика в ЛК перед отправкой.',422,['fields'=>$errors]);
        }
        workspace_ezz_record_observation($document,$message);
        $reference=$next==='sent' ? [workspace_ezz_uuid(),workspace_ezz_uuid(),workspace_ezz_uuid()]
            : [$message['message_id'],$message['entity_id'],workspace_ezz_uuid()];
        wquery('UPDATE trip_ezz_fixture_messages SET state=?,revision=revision+1,
            reason=?,message_id=?,entity_id=?,title_id=? WHERE operation_id=?',
            [$next,$reason,...$reference,$message['operation_id']]);
        $document['revision']=$message['revision'];
        $updated=workspace_ezz_fixture_message($message['operation_id'],true);
        if (is_string($fixtureReply)) {
            $reply=workspace_ezz_reply_parse($fixtureReply,'ON_ZAKZVGO_TRAINING_'.$id);
            if ($reply['state']!=='accepted') throw new ApiError('ezz_fixture_reply','Учебный ответ не подтверждает заявку.',422);
            workspace_ezz_reply_apply($table,$trip,$document,$updated['title_id'],$reply);
        }
        workspace_ezz_record_observation($document,$updated);
        return $updated;
    },true);
}

function workspace_ezz_fixture_snapshot(int $id,array $message): array {
    $observed=wquery('SELECT observed_at FROM trip_ezz_transitions WHERE record_id=? AND revision=?',
        [$id,$message['revision']])->fetchColumn();
    return ['recordId'=>$id,'revision'=>(int)$message['revision'],'state'=>$message['state'],
        'label'=>workspace_ezz_status_label($message['state']),'reason'=>$message['reason'],
        'observedAt'=>utc_iso($observed ?: null),'reference'=>workspace_ezz_reference($message)];
}

function workspace_ezz_fixture_endpoint(string $method): never {
    if (!workspace_ezz_fixture_enabled()) throw new ApiError('not_found','Испытательный сценарий недоступен.',404);
    require_once __DIR__.'/Vitrine.php';
    $table=workspace_table('vyvoz');
    workspace_ezz_require($table);
    workspace_role_matrix_require('trip.ezz');
    $input=$method==='POST' ? wbody() : $_GET;
    $id=filter_var($input['recordId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $trip=workspace_ezz_require_manageable($id ? (workspace_ezz_trips($table,[$id],true)[$id]??null) : null);
    if (!workspace_ezz_document($id)) workspace_ezz_require_unissued($id);
    if ($method==='POST' && ($input['action']??null)==='sent') {
        workspace_ezz_require_unissued($id,forSending:true,selection:workspace_ezz_trip_documents([$trip])[$id]??[]);
    }
    if ($method==='POST') {
        $next=$input['action']??'';
        $required=match ($next) {'sent'=>'draft','accepted','rejected'=>'sent',default=>null};
        $reason=$input['reason']??'';
        if (!$required || !is_string($reason) || mb_strlen($reason)>1000 || ($next==='rejected' && trim($reason)==='')) {
            throw new ApiError('ezz_fixture_transition','Выберите действие и укажите причину отказа.');
        }
        $expectedRevision=$input['expectedRevision']??null;
        $expectedMessageId=$input['expectedMessageId']??null;
        if (!is_int($expectedRevision) || $expectedRevision<1 || !is_string($expectedMessageId)
            || strlen($expectedMessageId)!==36) workspace_ezz_fixture_stale_version();
        $message=workspace_ezz_fixture_transition($table,$id,$required,$next,$next==='rejected' ? trim($reason) : '',
            $expectedRevision,$expectedMessageId);
        json_response(workspace_ezz_fixture_snapshot($id,$message));
    }
    workspace_ezz_observe($table,$id);
    $document=workspace_ezz_document($id);
    $message=$document ? workspace_ezz_fixture_message($document['operation_id']) : null;
    if (!$message) throw new ApiError('not_found','Испытательный документ не найден.',404);
    $snapshot=workspace_ezz_fixture_snapshot($id,$message);
    if (str_contains($_SERVER['HTTP_ACCEPT']??'','application/json')) {
        json_response($snapshot);
    }
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__.'/../views/vitrine-ezz-fixture.php';
    exit;
}
