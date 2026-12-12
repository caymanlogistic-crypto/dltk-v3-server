<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripEtrnFields.php';
require_once __DIR__.'/WorkspaceTripEtrnStatus.php';

const WORKSPACE_TRIP_ETRN_COLUMNS=['DW'=>'Рейс','F'=>'Дата загрузки','H'=>'Контейнер','B'=>'Клиент',
    'S'=>'Перевозчик','DX'=>'Кто оформляет','DY'=>'Статус ЭТрН'];

function workspace_trip_etrn_identity(): array {
    static $identity=null;
    if ($identity!==null) return $identity;
    $runtime=runtime_config();
    $demo=$runtime['TRIP_ETRN_DEMO_BOX']??'';
    if (workspace_trip_etrn_uuid($demo) && in_array(parse_url($runtime['APP_URL'],PHP_URL_HOST),['127.0.0.1','localhost'],true)) {
        return $identity=['box'=>$demo,'inn'=>$runtime['TRIP_ETRN_ORGANIZATION_INN']??'','demo'=>true];
    }
    $organization=wquery('SELECT box_id,payload FROM kontur_logistics_organizations ORDER BY synced_through DESC LIMIT 1')->fetch();
    $payload=$organization ? json_decode($organization['payload'],true,32,JSON_THROW_ON_ERROR) : [];
    return $identity=['box'=>$organization['box_id']??'','inn'=>$payload['inn']??'','demo'=>false];
}

function workspace_trip_etrn_can_view(array $table): bool {
    return workspace_role_matrix_can('trip.etrn') && workspace_can('field','F','view',$table['id'])
        && workspace_can('field','H','view',$table['id']);
}

function workspace_trip_etrn_manifest(array $table,array $ids): array {
    if (!workspace_trip_etrn_can_view($table)) {
        throw new ApiError('forbidden','Для этого действия нет доступа.',403);
    }
    $allowed=[];
    foreach (array_chunk($ids,500) as $page) {
        $marks=implode(',',array_fill(0,count($page),'?'));
        foreach (wquery("SELECT r.row_num FROM records r LEFT JOIN trip_etrn_drafts d ON d.record_id=r.id
            WHERE r.table_id=? AND r.archived=0 AND r.row_num IN ($marks)
            AND (d.record_id IS NOT NULL OR (JSON_TYPE(r.values_json->'$.F') NOT IN ('NULL')
                AND NULLIF(TRIM(r.values_json->>'$.F'),'') IS NOT NULL
                AND NULLIF(TRIM(r.values_json->>'$.H'),'') IS NOT NULL))",[$table['id'],...$page])->fetchAll(PDO::FETCH_COLUMN) as $row) {
            $allowed[(int)$row]=true;
        }
    }
    return array_values(array_filter($ids,static fn(int $id): bool=>isset($allowed[$id])));
}

function workspace_trip_etrn_owner(array $table,array $record): string {
    if (!workspace_can('field','AA','view',$table['id'])) return 'unknown';
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    if (($values['tripEtrnIssuer']??null)==='client') return 'client';
    $text=workspace_string($values['AA']??'');
    $catalogId=vitrine_catalog_links($table)['AA']['id']??null;
    $profile=[];
    if ($catalogId && workspace_can('catalog',(string)$catalogId,'view',$table['id'])) {
        $id=wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='AA'",[$record['id']])->fetchColumn();
        $profile=workspace_edo_party_profiles($catalogId)[$id]??[];
    }
    $inn=workspace_trip_etrn_party($text,$profile)['inn'];
    $own=workspace_trip_etrn_identity()['inn'];
    if ($inn==='' || $own==='') return 'unknown';
    return $inn===$own ? 'dltk' : 'unknown';
}

function workspace_trip_etrn_document(int $id): ?array {
    $doc=wquery('SELECT * FROM trip_etrn_drafts WHERE record_id=?',[$id])->fetch();
    return $doc ?: null;
}

function workspace_trip_etrn_mirror_candidates(array $records): array {
    $identity=workspace_trip_etrn_identity();
    if ($identity['demo'] || $identity['box']==='' || !$records) return [];
    $numbers=[];
    foreach ($records as $record) {
        $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
        $number=trim(workspace_string($values['H']??''));
        if ($number!=='') $numbers[$number]=true;
    }
    if (!$numbers) return [];
    $marks=implode(',',array_fill(0,count($numbers),'?'));
    $candidates=[];
    foreach(wquery("SELECT id,transportation_id,source_modified,detail,summary->>'$.waybillDocument.number' AS number
        FROM kontur_logistics_transportations WHERE box_id=? AND detail IS NOT NULL AND summary->>'$.waybillDocument.number' IN ($marks)",
        [$identity['box'],...array_keys($numbers)])->fetchAll() as $row) {
        $candidates[$row['number']][]=$row;
    }
    return $candidates;
}

function workspace_trip_etrn_existing(array $table,array $record,array $candidates): ?array {
    if (!$candidates) return null;
    $sources=workspace_trip_etrn_source_values($table,$record);
    $number=$sources['number']??'';
    $date=$sources['deliveryDate']??'';
    if ($number==='' || $date==='' || !isset($candidates[$number])) return null;
    $parties=['consignor'=>$sources['consignorInn'],'carrier'=>$sources['carrierInn'],'consignee'=>$sources['consigneeInn']];
    if (in_array('',$parties,true)) return null;
    $matches=[];
    foreach ($candidates[$number] as $candidate) {
        $detail=json_decode($candidate['detail'],true,64,JSON_THROW_ON_ERROR);
        $info=$detail['transportationInfo']??[];
        $mirrored=[];
        foreach ($info['participants']['organizations']??[] as $participant) {
            $party=$participant['organizationRequisites']??[];
            if (isset($party['role'],$party['inn'])) $mirrored[lcfirst($party['role'])][]=(string)$party['inn'];
        }
        foreach ($parties as $role=>$inn) {
            if (array_values(array_unique($mirrored[$role]??[]))!==[$inn]) continue 2;
        }
        $deliveryDates=[];
        foreach ($info['routePoints']??[] as $point) {
            if (($point['type']??'')==='unloading' && !empty($point['plannedDate'])) {
                $deliveryDates[]=substr($point['plannedDate'],0,10);
            }
        }
        if (array_values(array_unique($deliveryDates))!==[$date]) continue;
        foreach ($detail['docflow']['titles']??[] as $title) {
            if (lcfirst($title['type']??'')!=='consignorReceptionTitle' || !workspace_trip_etrn_uuid($title['id']??null)) continue;
            $doc=['box_id'=>workspace_trip_etrn_identity()['box'],'phase'=>'external','operation_id'=>null,
                'document_id'=>$candidate['transportation_id'],'title_id'=>$title['id'],'transportation_id'=>$candidate['transportation_id'],
                'etrn_uid'=>$info['mintransStatus']['id']??null,'provider_snapshot'=>null,'fields'=>'{}','revision'=>0,
                'updated_at'=>$candidate['source_modified']];
            if ($snapshot=workspace_trip_etrn_from_kontur($detail,$doc,$candidate)) $matches[]=$doc+['mirror'=>$snapshot];
            break;
        }
    }
    if (count($matches)!==1) return null;
    // The same container can come back on another рейс. Do not select one of several records for that day.
    $sameDay=0;
    foreach (wquery("SELECT values_json->'$.F' AS delivery FROM records WHERE table_id=? AND archived=0 AND values_json->>'$.H'=?",
        [$table['id'],$number])->fetchAll(PDO::FETCH_COLUMN) as $delivery) {
        $sameDay+=(int)(workspace_trip_date_key(json_decode($delivery??'null',true))===$date);
    }
    return $sameDay===1 ? $matches[0] : null;
}

function workspace_trip_etrn_stage(?array $doc,string $owner): array {
    if (!$doc) return ['label'=>'','history'=>[],'draft'=>false,'updatedAt'=>null];
    $snapshot=workspace_trip_etrn_snapshot($doc);
    if ($snapshot) {
        $stage=workspace_trip_etrn_status($snapshot);
        if ($owner==='client' && $stage['draft']) {
            $stage['label']='Черновик клиента · Т1';
            $stage['actor']='Клиент';
        }
        return $stage;
    }
    $label=match($doc['phase']) {
        'pending'=>'Ожидает подтверждения · Т1',
        'local'=>'Локальный черновик · Т1',
        'external'=>'Внешняя ЭТрН',
        default=>'Статус уточняется',
    };
    return ['label'=>$label,'draft'=>false,'history'=>[],'updatedAt'=>utc_iso($doc['updated_at'])];
}

function workspace_trip_etrn_snapshot(array $doc): ?array {
    if (isset($doc['mirror'])) return $doc['mirror'];
    $saved=$doc['provider_snapshot']===null ? null : json_decode($doc['provider_snapshot'],true,64,JSON_THROW_ON_ERROR);
    if ($doc['document_id']===null || $doc['title_id']===null || $doc['transportation_id']===null) return $saved;
    $identity=workspace_trip_etrn_identity();
    if ($doc['box_id']!==$identity['box']) return null;
    if ($identity['demo']) {
        require_once __DIR__.'/WorkspaceTripEtrnTrial.php';
        $result=workspace_trip_etrn_trial_find($doc['operation_id'],$doc['box_id']);
        if ($result && $result['document']===$doc['document_id'] && $result['title']===$doc['title_id']
            && $result['transportation']===$doc['transportation_id'] && (!isset($doc['etrn_uid']) || $doc['etrn_uid']===($result['uid']??null))) {
            return workspace_trip_etrn_confirmed_snapshot($result['snapshot'],$saved);
        }
        return $saved;
    }
    $record=wquery('SELECT id,source_modified,detail FROM kontur_logistics_transportations WHERE box_id=? AND transportation_id=?',
        [$doc['box_id'],$doc['transportation_id']])->fetch();
    if (!$record || $record['detail']===null) return $saved;
    $snapshot=workspace_trip_etrn_from_kontur(json_decode($record['detail'],true,64,JSON_THROW_ON_ERROR),$doc,$record);
    return $snapshot===null ? $saved : workspace_trip_etrn_confirmed_snapshot($snapshot,$saved);
}

function workspace_trip_etrn_confirmed_snapshot(array $snapshot,?array $previous): array {
    if ($previous && workspace_trip_etrn_status($snapshot)['label']==='Статус уточняется') {
        return $previous+['unconfirmed'=>true];
    }
    return $snapshot;
}

function workspace_trip_etrn_rows(array $data): array {
    $table=$data['table'];
    $wanted=array_values(array_filter(array_column($data['rows'],'rowIndex'),static fn(int $id): bool=>$id>0));
    $records=array_column(vitrine_requested_records($table,workspace_trip_etrn_manifest($table,$wanted),false),null,'row_num');
    $candidates=workspace_trip_etrn_mirror_candidates($records);
    $canDraft=workspace_role_matrix_can('trip.etrn.prepare');
    foreach ($data['rows'] as $key=>&$row) {
        $id=$row['rowIndex'];
        $record=$records[$id]??null;
        if ($record===null) { unset($data['rows'][$key]); continue; }
        $doc=workspace_trip_etrn_document((int)$record['id']);
        if (!$doc || $doc['phase']==='local') $doc=workspace_trip_etrn_existing($table,$record,$candidates)??$doc;
        $foreign=$doc && $doc['box_id']!==workspace_trip_etrn_identity()['box'];
        if ($foreign) $doc=null;
        $owner=workspace_trip_etrn_owner($table,$record);
        if ($owner==='unknown' && ($doc['phase']??null)==='external') $owner='client';
        $stage=workspace_trip_etrn_stage($doc,$owner);
        $cancelled=!empty($row['tripCancelled']);
        $action=!$foreign && ($doc || $owner==='dltk' && $canDraft && !$cancelled);
        $row['values']['DW']=(string)$id;
        $row['values']['DX']=match($owner) {'dltk'=>'ДЛТК','client'=>'Оформляет клиент',default=>'Уточнить оформителя'};
        $row['values']['DY']=$stage['label']!=='' ? $stage['label'] : match(true) {
            $owner==='client'=>'Оформляет клиент',
            $cancelled=>'Рейс отменён',
            $action=>'Подготовить черновик',
            $owner==='dltk'=>'Т1 не создан',
            default=>'Уточнить оформителя',
        };
        $row['tripEtrnAction']=$action;
        $row['rowActions']=false;
    }
    unset($row);
    $data['rows']=array_values($data['rows']);
    $data['tripGeneralDrafts']=$data['tripDayDrafts']=[];
    return $data;
}

function workspace_trip_etrn_record(array $table,int $number): array {
    if (!workspace_trip_etrn_manifest($table,[$number])) throw new ApiError('not_found','Рейс не найден.',404);
    $record=vitrine_requested_records($table,[$number],false)[0]??null;
    if (!$record) throw new ApiError('not_found','Рейс не найден.',404);
    return $record;
}

function workspace_trip_etrn_view(array $table,array $record,?array &$draftSources=null): array {
    $doc=workspace_trip_etrn_document((int)$record['id']);
    if (!$doc || $doc['phase']==='local') {
        $doc=workspace_trip_etrn_existing($table,$record,workspace_trip_etrn_mirror_candidates([$record]))??$doc;
    }
    if ($doc && $doc['box_id']!==workspace_trip_etrn_identity()['box']) {
        throw new ApiError('not_found','Связанный документ недоступен.',404);
    }
    $owner=workspace_trip_etrn_owner($table,$record);
    if ($owner==='unknown' && ($doc['phase']??null)==='external') $owner='client';
    $trip=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $canDraft=$owner==='dltk' && workspace_role_matrix_can('trip.etrn.prepare') &&
        !workspace_trip_cancelled_name(workspace_string($trip['A']??''));
    $sources=$canDraft ? workspace_trip_etrn_source_values($table,$record) : [];
    $saved=$canDraft && $doc ? json_decode($doc['fields'],true,32,JSON_THROW_ON_ERROR) : [];
    $manualSources=$canDraft ? workspace_trip_etrn_manual_sources($sources,$record) : [];
    $documentInput=$canDraft ? json_decode($doc['document_input']??'null',true,32,JSON_THROW_ON_ERROR) : null;
    $draftSources=[$sources,$manualSources];
    [$values,$previous,,$requiredConfirmation]=workspace_trip_etrn_effective_fields($sources,$manualSources,$saved,$documentInput??[]);
    $fields=[];
    foreach ($canDraft ? WORKSPACE_TRIP_ETRN_FIELDS : [] as $name=>[$label,$column,$required]) {
        if ($column!==null && !workspace_can('field',$column,'view',$table['id'])) continue;
        $stale=array_key_exists($name,$previous);
        $fields[$name]=['label'=>$label,'source'=>$column,'required'=>$required,'value'=>$values[$name]??'',
            'manual'=>array_key_exists($name,$saved) && !$stale,'readOnly'=>in_array($name,WORKSPACE_TRIP_ETRN_FIXED_FIELDS,true)];
        if ($stale) $fields[$name]['previousManual']=$previous[$name];
        if (isset($requiredConfirmation[$name])) {
            $fields[$name]['confirmPartyIdentity']=str_ends_with($name,'Inn')
                ? 'Проверьте и укажите ИНН для нового наименования.' : 'Проверьте и укажите наименование для нового ИНН.';
        }
    }
    return ['row'=>(int)$record['row_num'],'record'=>(int)$record['id'],'sourceRevision'=>hash('sha256',wjson([$sources,$manualSources])),
        'owner'=>$owner,'phase'=>$doc['phase']??null,'revision'=>(int)($doc['revision']??0),
        'stage'=>workspace_trip_etrn_stage($doc,$owner),'fields'=>(object)$fields,
        'editable'=>$canDraft && (!$doc || $doc['phase']==='local'),'canRetry'=>$canDraft && ($doc['phase']??null)==='pending',
        'trial'=>workspace_trip_etrn_identity()['demo']];
}

function workspace_trip_etrn_save(array $table,array $record,array $body): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $identity=workspace_trip_etrn_identity();
    if (!workspace_trip_etrn_uuid($identity['box'])) {
        throw new ApiError('etrn_box','Для подготовки Т1 нужен ящик ДЛТК.',422);
    }
    $revision=$body['revision']??null;
    $edits=$body['fields']??null;
    $intent=$body['intent']??'save';
    if (!is_int($revision) || !is_array($edits) || count($edits)>count(WORKSPACE_TRIP_ETRN_FIELDS)
        || !in_array($intent,['save','recover'],true) || $intent==='recover' && $edits) {
        throw new ApiError('etrn_data','Проверьте данные черновика.',422);
    }
    $id=(int)$record['id'];
    [$doc,$record]=workspace_transaction(static function() use($id,$table,$identity,$revision,$edits,$body,$intent): array {
        $fresh=wquery('SELECT * FROM records WHERE id=? AND table_id=? AND archived=0 FOR UPDATE',[$id,$table['id']])->fetch();
        if (!$fresh) {
            throw new ApiError('not_found','Рейс больше не доступен.',404);
        }
        $form=workspace_trip_etrn_view($table,$fresh,$draftSources);
        [$sources,$manualSources]=$draftSources;
        if ($form['owner']!=='dltk' || !$form['editable'] && !$form['canRetry'] && $form['phase']!=='linked') {
            throw new ApiError('forbidden','Для этого рейса черновик ДЛТК недоступен.',403);
        }
        if (($body['record']??null)!==$id) throw new ApiError('etrn_revision','Рейс изменился. Откройте актуальную строку.',409);
        $current=workspace_trip_etrn_document($id);
        $currentRevision=(int)($current['revision']??0);
        $phase=$current['phase']??null;
        if ($intent==='recover' && $phase==='linked' && $currentRevision===$revision+1) {
            return [$current,$fresh];
        }
        if ($intent==='recover' && $phase==='pending' && $currentRevision===$revision && $identity['demo']) {
            $resolved=workspace_trip_etrn_trial_resolve($current,$form['sourceRevision']);
            return [$current+['needsReview'=>!$resolved],$fresh];
        }
        if ($intent==='recover' || in_array($phase,['pending','linked'],true) || $currentRevision!==$revision) {
            throw new ApiError('etrn_revision','Черновик уже изменён. Откройте актуальную версию.',409);
        }
        if (($body['sourceRevision']??null)!==$form['sourceRevision']) {
            throw new ApiError('etrn_revision','Данные рейса изменились. Сверьте их и откройте черновик снова.',409);
        }
        $visible=(array)$form['fields'];
        $manual=[];
        foreach ($edits as $name=>$value) {
            if (!isset($visible[$name]) || $visible[$name]['readOnly'] || !is_string($value) || mb_strlen($value)>1000
                || preg_match('/[\x00-\x1f]/',$value)) {
                throw new ApiError('etrn_data','Проверьте поля черновика.',422);
            }
            $manual[$name]=workspace_trip_etrn_validate_field($name,trim($value));
        }
        // An optional customer can be removed even when the preceding save blanked only one field for review.
        foreach (['customer'=>'customerInn','customerInn'=>'customer'] as $name=>$other) {
            if (($manual[$name]??null)==='' && !array_key_exists($other,$manual)
                && !empty($visible[$other]['confirmPartyIdentity']) && $visible[$other]['value']==='') {
                $manual[$other]='';
            }
        }
        $stored=$current ? json_decode($current['fields'],true,32,JSON_THROW_ON_ERROR) : [];
        $previousInput=json_decode($current['document_input']??'null',true,32,JSON_THROW_ON_ERROR)??[];
        [$effective,,$identities,$pairConfirmation]=workspace_trip_etrn_effective_fields($sources,$manualSources,$stored,$previousInput,$manual);
        $effective=array_intersect_key($effective,$visible);
        $stored=array_replace($stored,$manual);
        if (($effective['consignorInn']??'')!=='' && $effective['consignorInn']!==$identity['inn']) {
            throw new ApiError('etrn_field','ИНН грузоотправителя должен соответствовать ящику ДЛТК.',422,['field'=>'consignorInn']);
        }
        $missing=[];
        foreach (WORKSPACE_TRIP_ETRN_FIELDS as $name=>[$label,,$required]) {
            if (($required || isset($pairConfirmation[$name]) || ($effective['forwarder']??'')==='Да' && in_array($name,['customer','customerInn','customerContract'],true))
                && ($effective[$name]??'')==='') $missing[]=$label;
        }
        $next=$identity['demo'] && !$missing ? 'pending' : 'local';
        $actor=(int)workspace_current_user()['id'];
        $savedSources=array_replace($previousInput['manualSources']??[],array_intersect_key($manualSources,$manual));
        $savedIdentities=array_replace($previousInput['partyIdentities']??[],array_intersect_key($identities,$manual));
        $documentInput=wjson(['sourceRevision'=>$form['sourceRevision'],'manualSources'=>array_intersect_key($savedSources,$stored),
            'partyIdentities'=>array_intersect_key($savedIdentities,$stored),'pairConfirmation'=>$pairConfirmation,
            'fields'=>$missing ? null : $effective]);
        if (!$current) {
            wquery('INSERT INTO trip_etrn_drafts (record_id,operation_id,box_id,phase,fields,document_input,actor_id) VALUES (?,?,?,?,?,?,?)',
                [$id,workspace_trip_etrn_operation_id(),$identity['box'],$next,wjson($stored),$documentInput,$actor]);
        } else {
            wquery('UPDATE trip_etrn_drafts SET phase=?,fields=?,document_input=?,revision=revision+1,actor_id=? WHERE record_id=?',
                [$next,wjson($stored),$documentInput,$actor,$id]);
        }
        $doc=workspace_trip_etrn_document($id);
        if ($next==='pending') workspace_trip_etrn_trial_resolve($doc,$form['sourceRevision']);
        return [$doc+['missing'=>$missing],$fresh];
    });
    if (!empty($doc['needsReview'])) {
        throw new ApiError('etrn_revision','Рейс изменился. Сверьте реквизиты перед созданием Т1.',409,['reopened'=>true]);
    }
    return workspace_trip_etrn_view($table,$record)+['missing'=>$doc['missing']??[]];
}

function workspace_trip_etrn_trial_resolve(array $doc,string $sourceRevision): bool {
    require_once __DIR__.'/WorkspaceTripEtrnTrial.php';
    $result=workspace_trip_etrn_trial_find($doc['operation_id'],$doc['box_id']);
    if (!$result) {
        $input=json_decode($doc['document_input']??'null',true,32,JSON_THROW_ON_ERROR);
        if (($input['sourceRevision']??null)!==$sourceRevision) {
            // The test provider and the draft are locked by the same trip transaction.
            wquery("UPDATE trip_etrn_drafts SET phase='local',operation_id=?,document_input=?,revision=revision+1 WHERE record_id=?",
                [workspace_trip_etrn_operation_id(),wjson(['manualSources'=>$input['manualSources']??[],
                    'partyIdentities'=>$input['partyIdentities']??[],'pairConfirmation'=>$input['pairConfirmation']??[]]),$doc['record_id']]);
            return false;
        }
        $result=workspace_trip_etrn_trial_create($doc,$input['fields']);
    }
    if ($result===null) return true;
    if ($result['operation']!==$doc['operation_id'] || $result['box']!==$doc['box_id']
        || !workspace_trip_etrn_uuid($result['document']) || !workspace_trip_etrn_uuid($result['title'])
        || !workspace_trip_etrn_uuid($result['transportation'])) {
        throw new ApiError('etrn_identity','Не удалось подтвердить связь черновика с рейсом.',409);
    }
    wquery("UPDATE trip_etrn_drafts SET phase='linked',document_id=?,title_id=?,transportation_id=?,
        provider_snapshot=?,revision=revision+1 WHERE record_id=? AND phase='pending' AND operation_id=? AND box_id=?",
        [$result['document'],$result['title'],$result['transportation'],wjson($result['snapshot']),$doc['record_id'],
            $doc['operation_id'],$doc['box_id']]);
    return true;
}

function workspace_trip_etrn_endpoint(): never {
    require_once __DIR__.'/Vitrine.php';
    $table=workspace_table('vyvoz');
    workspace_role_matrix_require('trip.etrn');
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $number=filter_var($_GET['row']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$number) throw new ApiError('not_found','Рейс не найден.',404);
    $record=workspace_trip_etrn_record($table,$number);
    header('Cache-Control: no-store');
    if ($method==='GET') {
        $view=workspace_trip_etrn_view($table,$record);
        if (isset($_GET['title'])) {
            $title=$_GET['title'];
            $events=array_values(array_filter($view['stage']['history'],static fn(array $event): bool=>$event['title']===$title));
            if (!$events) throw new ApiError('not_found','Титул не найден.',404);
            foreach ($events as &$event) unset($event['href']);
            json_response(['row'=>$number,'title'=>$title,'events'=>$events]);
        }
        json_response($view);
    }
    json_response(workspace_with_access_snapshot(static fn()=>workspace_trip_etrn_save($table,$record,wbody())));
}
