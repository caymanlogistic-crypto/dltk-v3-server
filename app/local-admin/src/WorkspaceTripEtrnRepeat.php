<?php
declare(strict_types=1);

function workspace_trip_etrn_repeat_available(): bool {
    static $available=null;
    return $available??=(bool)wquery("SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_etrn_previous_documents'")->fetchColumn();
}

function workspace_trip_etrn_repeat_token(?array $doc,array $stage,bool $canPrepare,?string $initialTitleId): ?string {
    if (!$canPrepare || !in_array($doc['phase']??null,['linked','external'],true)
        || !workspace_trip_etrn_uuid($doc['transportation_id']??null) || !workspace_trip_etrn_uuid($doc['title_id']??null)
        || !in_array($stage['code']??null,['reception-rejected','delivery-rejected','revoked'],true)
        || !empty($stage['unconfirmed']) || !workspace_trip_etrn_repeat_available()) return null;
    return hash('sha256',wjson([$doc['box_id'],$doc['transportation_id'],$initialTitleId??$doc['title_id'],$doc['revision'],
        $stage['code'],$stage['updatedAt']]));
}

function workspace_trip_etrn_repeat_archived(string $box,string $transportation): bool {
    return workspace_trip_etrn_repeat_available() && (bool)wquery(
        'SELECT 1 FROM trip_etrn_previous_documents WHERE box_id=? AND transportation_id=?',
        [$box,$transportation])->fetchColumn();
}

function workspace_trip_etrn_previous_documents(int $recordId): array {
    if (!workspace_trip_etrn_repeat_available()) return [];
    $previous=wquery('SELECT stage FROM trip_etrn_previous_documents WHERE record_id=? AND box_id=?
        ORDER BY replaced_at,transportation_id',[$recordId,workspace_trip_etrn_identity()['box']])->fetchAll(PDO::FETCH_COLUMN);
    return array_map(static function(string $json): array {
        $stage=json_decode($json,true,64,JSON_THROW_ON_ERROR);
        $history=array_map(static fn(array $event): array=>array_intersect_key($event,
            array_flip(['title','label','actor','at','reason'])), $stage['history']);
        return ['label'=>$stage['label'],'at'=>$stage['updatedAt'],'history'=>$history];
    },$previous);
}

function workspace_trip_etrn_repeat_mirror_stage(array $doc,array $mirror,string $displayedTitleId): ?array {
    if ($mirror['detail']===null) return null;
    $projection=json_decode($mirror['etrn_status_snapshot']??'null',true,64,JSON_THROW_ON_ERROR);
    if (!empty($projection['unconfirmed'])) return null;
    $detail=json_decode($mirror['detail'],true,64,JSON_THROW_ON_ERROR);
    $providerStatus=(string)($detail['transportationInfo']['status']??'');
    if ($providerStatus==='' || strcasecmp($providerStatus,(string)$mirror['provider_status'])!==0) return null;
    $snapshot=workspace_trip_etrn_from_kontur($detail,$doc+['konturDraftBound'=>workspace_trip_etrn_kontur_saved($doc)],$mirror);
    return $snapshot!==null && $snapshot['initialTitleId']===$displayedTitleId ? workspace_trip_etrn_status($snapshot) : null;
}

function workspace_trip_etrn_repeat(array $table,array $record,array $body): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $id=(int)$record['id'];
    $token=$body['repeatToken']??null;
    if (($body['record']??null)!==$id || !is_string($token)) {
        throw new ApiError('etrn_revision','Рейс изменился. Откройте актуальную строку.',409);
    }
    return workspace_trip_etrn_with_document_lock($id,static function() use($table,$id,$token): array {
        $fresh=workspace_transaction(static function() use($table,$id,$token): array {
            $fresh=wquery('SELECT * FROM records WHERE id=? AND table_id=? AND archived=0 FOR UPDATE',[$id,$table['id']])->fetch();
            if (!$fresh) throw new ApiError('not_found','Рейс больше не доступен.',404);
            $source=null;
            $form=workspace_trip_etrn_view($table,$fresh,loadContracts:false,resolvedDocument:$source);
            $stage=$form['stage'];
            $currentToken=$form['repeatToken'];
            $titleId=$source['displayedTitleId']??$source['title_id']??null;
            if ($currentToken!==null && hash_equals($currentToken,$token) && !workspace_trip_etrn_identity()['demo']) {
                // Synchronization can change the provider status independently of the trip lock.
                $mirror=wquery("SELECT source_modified,detail,etrn_status_snapshot,summary->>'$.status' AS provider_status
                    FROM kontur_logistics_transportations WHERE box_id=? AND transportation_id=? FOR UPDATE",
                    [$source['box_id'],$source['transportation_id']])->fetch();
                // The normal status view may keep an older snapshot for its history.
                $verified=$mirror ? workspace_trip_etrn_repeat_mirror_stage($source,$mirror,$titleId) : null;
                $currentToken=$verified===null ? null : workspace_trip_etrn_repeat_token($source,$verified,true,$titleId);
            }
            if ($currentToken===null || !hash_equals($currentToken,$token)) {
                throw new ApiError('etrn_revision','Статус ЭТрН изменился. Откройте актуальную карточку.',409);
            }
            $current=workspace_trip_etrn_document($id);
            $operation=workspace_trip_etrn_operation_id();
            $actor=workspace_current_user()['id'];
            $stage['label']=$form['statusLabel'];
            wquery('INSERT INTO trip_etrn_previous_documents(record_id,box_id,transportation_id,title_id,stage,saved_document)
                VALUES(?,?,?,?,?,?)',[$id,$source['box_id'],$source['transportation_id'],$titleId,
                    wjson($stage),$current===null ? null : wjson($current)]);
            if ($current) {
                wquery("UPDATE trip_etrn_drafts SET phase='discarded',operation_id=?,revision=revision+1,fields=JSON_OBJECT(),
                    document_id=NULL,title_id=NULL,transportation_id=NULL,etrn_uid=NULL,document_input=NULL,provider_snapshot=NULL,
                    diadoc_box_id=NULL,diadoc_message_id=NULL,diadoc_entity_id=NULL,actor_id=? WHERE record_id=?",
                    [$operation,$actor,$id]);
            } else {
                wquery("INSERT INTO trip_etrn_drafts(record_id,operation_id,box_id,phase,fields,actor_id)
                    VALUES(?,?,?,'discarded',JSON_OBJECT(),?)",[$id,$operation,$source['box_id'],$actor]);
            }
            if (!workspace_trip_etrn_view($table,$fresh,loadContracts:false)['editable']) {
                throw new ApiError('etrn_revision','У рейса уже есть другая ЭТрН. Откройте актуальную карточку.',409);
            }
            workspace_audit(['tableId'=>$table['id'],'recordId'=>$id,'row'=>$fresh['row_num'],'column'=>'DY',
                'label'=>'Повторная ЭТрН','category'=>'trip_etrn','action'=>'update','before'=>$form['statusLabel'],
                'after'=>'Подготовка нового Т1','operationId'=>$operation]);
            require_once __DIR__.'/WorkspaceKonturSync.php';
            kontur_sync_touch_etrn_status();
            return $fresh;
        });
        return workspace_trip_etrn_view($table,$fresh);
    });
}
