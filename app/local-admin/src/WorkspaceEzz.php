<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceEzzDraft.php';
require_once __DIR__.'/WorkspaceEzzStatusCatalog.php';
require_once __DIR__.'/WorkspaceEzzArchive.php';
require_once __DIR__.'/WorkspaceEzzReplacement.php';
require_once __DIR__.'/WorkspaceEzzFixture.php';
require_once __DIR__.'/WorkspaceEzzCarrierReply.php';
require_once __DIR__.'/WorkspaceEzzDiadoc.php';
require_once __DIR__.'/WorkspaceEzzSend.php';
require_once __DIR__.'/WorkspaceTripWeights.php';
require_once __DIR__.'/WorkspaceTripTransport.php';

const WORKSPACE_EZZ_DEFAULT_COLUMNS=['EZR','EZS','H','I','S','E','K','C','F','G','J','AI','AJ','AK',
    WORKSPACE_TRIP_CALCULATED_NET_COLUMN,'B','A'];
const WORKSPACE_EZZ_COLUMNS=[...WORKSPACE_EZZ_DEFAULT_COLUMNS,'O'];
function workspace_ezz_requested(array $table): bool {
    return $table['slug']==='vyvoz' && ($_GET['tripView']??null)==='ezz';
}

function workspace_ezz_require(array $table,bool $archive=false): void {
    if (!workspace_ezz_can_view($table)) throw new ApiError('forbidden','Для этого действия нет доступа.',403);
    if ($archive) throw new ApiError('ezz_active_only','ЭЗЗ доступна для рабочих рейсов.',404);
}

function workspace_ezz_can_view(array $table): bool {
    if (!workspace_role_matrix_can('trip.ezz')) return false;
    foreach (['F','H','S'] as $field) if (!workspace_can('field',$field,'view',$table['id'])) return false;
    return true;
}

function workspace_ezz_main_columns(array $columns): array {
    $letters=array_column($columns,'letter');
    $existing=array_search('EZS',$letters,true);
    if ($existing!==false) {
        $columns[$existing]['label']=WORKSPACE_EZZ_STATUS_TITLE;
        return $columns;
    }
    $position=array_search('U2',$letters,true);
    if ($position===false) $position=array_search('U',$letters,true);
    array_splice($columns,$position===false ? count($columns) : $position+1,0,[workspace_ezz_status_column()]);
    return $columns;
}

function workspace_ezz_status_column(): array {
    return [
        'letter'=>'EZS','label'=>WORKSPACE_EZZ_STATUS_TITLE,'readOnly'=>'Данные электронной заказ-заявки',
        'width'=>172,'filter'=>false,'export'=>false,
    ];
}

function workspace_ezz_columns(array $columns,bool $includeAdditional=true): array {
    $byLetter=array_column($columns,null,'letter');
    $byLetter[WORKSPACE_TRIP_CALCULATED_NET_COLUMN]=workspace_trip_calculated_net_column();
    $labels=['EZR'=>'Рейс','F'=>'Дата загрузки','H'=>'Контейнер','I'=>'Тип КТК','E'=>'Постановка',
        'K'=>'Выгрузка','EZS'=>WORKSPACE_EZZ_STATUS_TITLE];
    $widths=['EZR'=>66,'F'=>112,'H'=>124,'I'=>66,'E'=>105,'K'=>176,'S'=>142,'EZS'=>172];
    $result=[];
    $order=$includeAdditional ? array_unique([...WORKSPACE_EZZ_COLUMNS,...array_keys($byLetter)]) : WORKSPACE_EZZ_COLUMNS;
    foreach ($order as $letter) {
        $source=$byLetter[$letter]??null;
        $computed=in_array($letter,['EZR','EZS',WORKSPACE_TRIP_CALCULATED_NET_COLUMN],true);
        if (!$source && !$computed) continue;
        $result[]=['letter'=>$letter,'label'=>$labels[$letter]??trim($source['label']),
            'readOnly'=>'Данные электронной заказ-заявки','width'=>$widths[$letter]??$source['width']??null,
            'alignRight'=>$source['alignRight']??false,'filter'=>!$computed && ($source['filter']??true)]
            + ($letter==='EZS' ? ['displayLetter'=>'T'] : [])
            + (isset($source['help']) ? ['help'=>$source['help']] : []);
    }
    return $result;
}

function workspace_ezz_trips(array $table,array $keys,bool $byRecord=false,bool $lock=false,bool $assignedOnly=false): array {
    $trips=[];
    $key=$byRecord ? 'id' : 'row_num';
    $assignedUser=$assignedOnly && !array_intersect(['superadmin','directory_senior_logist'],workspace_current_role_codes())
        ? (int)workspace_current_user()['id'] : null;
    $links=vitrine_catalog_links($table);
    $catalogId=(int)($links['S']['id']??0);
    $clientCatalogId=(int)($links['B']['id']??0);
    $carrierLogists=null;
    $visibleSql=$byRecord ? ' AND '.workspace_active_row_visible() : '';
    $visibleArgs=$byRecord ? ['$.'.$table['carrier_column'],$table['carrier_column']] : [];
    foreach (array_chunk(array_values(array_unique(array_filter($keys,static fn(int $id): bool=>$id>0))),500) as $chunk) {
        $arguments=[$catalogId,$clientCatalogId,$table['id'],...$visibleArgs,...$chunk];
        $records=wquery("SELECT r.id,r.row_num,r.values_json,c.id AS carrier_id,c.name AS carrier_name,
                    e.name AS status_name,client.name AS client_name
                FROM records r
                LEFT JOIN record_references s ON s.record_id=r.id AND s.field_key='S'
                LEFT JOIN catalog_entries c ON c.id=s.entry_id AND c.active AND c.catalog_id=?
                LEFT JOIN record_references b ON b.record_id=r.id AND b.field_key='B'
                LEFT JOIN catalog_entries client ON client.id=b.entry_id AND client.catalog_id=?
                LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A' AND v.active
                LEFT JOIN catalog_entries e ON e.id=v.status_id AND e.active
                WHERE r.table_id=? AND r.archived=0 $visibleSql AND r.{$key} IN (".implode(',',array_fill(0,count($chunk),'?')).')'
                .($lock ? ' FOR UPDATE OF r' : ''),$arguments)->fetchAll();
        foreach ($records as $record) {
            $values=json_decode($record['values_json'],true,flags:JSON_THROW_ON_ERROR);
            if ($assignedUser!==null) {
                $logist=(int)($values['tripLogistAccountId']??0);
                if (!$logist && $record['carrier_id']) {
                    $carrierLogists??=workspace_carrier_logist_accounts($catalogId,$lock);
                    $logist=(int)($carrierLogists[$record['carrier_id']]??0);
                }
                if ($logist!==$assignedUser) continue;
            }
            $record['mayManage']=true;
            $record['values']=$values;
            unset($record['values_json']);
            $trips[(int)$record[$key]]=$record;
        }
    }
    return $trips;
}

function workspace_ezz_require_manageable(?array $trip): array {
    if ($trip===null) throw new ApiError('ezz_trip','Рейс недоступен.',404);
    if (!$trip['mayManage']) throw new ApiError('forbidden','ЭЗЗ этого рейса доступна только для просмотра.',403);
    return $trip;
}

function workspace_ezz_manifest(array $table,bool $archive,?bool $groupTripsByDate=null): array {
    workspace_ezz_require($table,$archive);
    $grid=workspace_trip_view_layout($table,'ezz');
    $filters=workspace_column_filters($grid);
    $ids=workspace_ezz_allowed_rows($table);
    if ($filters) $ids=workspace_filter_table_rows($table,$ids,false,$filters);
    $groupTripsByDate??=workspace_preferences($grid)['settings']['groupTripsByDate'];
    require_once __DIR__.'/WorkspaceTripDates.php';
    return workspace_trip_manifest_order($table,$ids,$groupTripsByDate,(bool)$filters,includeEmptyDays:false,preferLoadingDate:true)
        +['columnFilters'=>(object)$filters];
}

function workspace_ezz_allowed_rows(array $table,bool $ignoreToolbar=false): array {
    return workspace_manifest($table,false,fullPeriod:true,ignoreToolbar:$ignoreToolbar);
}

function workspace_ezz_restriction_code(array $trip): string {
    if (($trip['values']['tripManualGrey']??null)===true || workspace_trip_cancelled_name($trip['status_name']??'')) {
        return 'cancelled';
    }
    if (workspace_trip_client_vehicle($trip['carrier_name']??null,$trip['values'])) return 'client_vehicle';
    if (empty($trip['carrier_id'])) return 'no_carrier';
    if (!workspace_trip_date_key($trip['values']['F']??null)) return 'no_date';
    if (trim((string)($trip['values']['H']??''))==='') return 'no_container';
    return '';
}

function workspace_ezz_restriction(array $trip): string {
    $code=workspace_ezz_restriction_code($trip);
    if ($code==='client_vehicle') return 'Для «Авто Клиента» ЭЗЗ не требуется.';
    return workspace_ezz_status_label($code)??'';
}

function workspace_ezz_preview_allowed(bool $canPrepare,bool $transport): bool {
    return $canPrepare && !$transport;
}

function workspace_ezz_grid_documents(array $trips,?array &$archives=null,?array &$syncedOwn=null,?array &$discrepancies=null): array {
    $archives=[];
    $discrepancies=[];
    $loadSyncedOwn=$syncedOwn!==null;
    $syncedOwn=[];
    if (!$trips) return [];
    $recordIds=array_column($trips,'id');
    $documents=array_column(wquery("SELECT record_id,CASE WHEN send_pending_json IS NOT NULL THEN 'sending' WHEN pending_json IS NOT NULL THEN 'saving' ELSE state END AS state FROM trip_ezz_documents WHERE (state IS NOT NULL OR pending_json IS NOT NULL) AND record_id IN ("
        .implode(',',array_fill(0,count($recordIds),'?')).')',$recordIds)->fetchAll(),'state','record_id');
    $archives=workspace_ezz_archived_trips($recordIds);
    if ($loadSyncedOwn) $syncedOwn=workspace_ezz_synced_own_statuses($recordIds);
    foreach (workspace_ezz_trip_documents($trips) as $id=>$selected) {
        if (isset($selected['repeat'])) {
            unset($archives[$id]);
            continue;
        }
        unset($archives[$id],$syncedOwn[$id]);
        if (isset($selected['discrepancy'])) {
            $discrepancies[$id]=$selected['discrepancy'];
            $documents[$id]='discrepancy';
        }
        if (isset($selected['archive'])) $archives[$id]=$selected['archive'];
        elseif (isset($selected['replacement'])) $documents[$id]='replacement';
        elseif (!empty($selected['review']) && empty($selected['draft'])) $documents[$id]='needs_review';
    }
    return array_fill_keys(array_keys($discrepancies),'discrepancy')+array_fill_keys(array_keys($archives),'archived')+$documents;
}

function workspace_ezz_project_grid(array $data,?array $trips=null,bool $inline=false): array {
    $table=$data['table'];
    $trips??=workspace_ezz_trips($table,array_column($data['rows'],'rowIndex'));
    $syncedOwn=[];
    $documents=workspace_ezz_grid_documents($trips,$archives,$syncedOwn,$discrepancies);
    $allowed=workspace_role_matrix_can('trip.ezz');
    $canRememberContracts=!$inline && $allowed && workspace_role_matrix_can('catalog.contracts');
    $transport=workspace_ezz_transport_enabled();
    $previewAllowed=workspace_ezz_preview_allowed($allowed,$transport);
    $visible=array_fill_keys(array_column($data['columns'],'letter'),true);
    $canCalculateNet=!$inline && workspace_can('field','I','view',$table['id']) && workspace_can('field','J','view',$table['id'])
        && workspace_can('field','AI','view',$table['id']);
    $projected=[];
    $showReadiness=$allowed && isset($visible['EZS']) &&
        !in_array('EZS',$data['preferences']['settings']['hidden']??[],true);
    $sourcesCache=$showReadiness ? workspace_ezz_grid_sources_cache($table,$trips,$documents) : [];
    $savedVersions=[];
    $ids=$showReadiness ? array_column(workspace_ezz_unprepared_trips($trips,$documents),'id') : [];
    if ($ids) {
        $readReview=workspace_ezz_diadoc_enabled();
        $reviewPayload=$readReview ? 'q.review_draft_json' : 'NULL';
        $reviewKind=$readReview ? 'q.review_kind' : 'NULL';
        $reviewJoin=$readReview ? 'LEFT JOIN trip_ezz_carrier_replies q ON q.record_id=d.record_id' : '';
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $savedVersions=array_column(wquery("SELECT d.record_id,
            COALESCE($reviewPayload,CASE WHEN d.revision>0 THEN d.payload_json END) AS payload_json,
            $reviewKind AS review_kind
            FROM trip_ezz_documents d $reviewJoin
            WHERE d.state IS NULL AND d.pending_json IS NULL AND d.record_id IN ($marks)",$ids)->fetchAll(),
            null,'record_id');
    }
    $links=vitrine_catalog_links($table);
    if ($allowed && !$showReadiness && isset($links['E']) && workspace_can('catalog',(string)$links['E']['id'],'view',$table['id'])) {
        $sourcesCache['terminalDirectory']=workspace_terminal_directory_details((int)$links['E']['id']);
    }
    $contracts=$sourcesCache['contracts']??[];
    if (!$showReadiness && $canRememberContracts) {
        $eligible=workspace_ezz_unprepared_trips($trips,$documents);
        $carriers=workspace_ezz_grid_carrier_sources($table,$eligible)['carrier']??[];
        if ($carriers) $contracts=workspace_ezz_grid_contracts(workspace_ezz_sender(),$carriers,workspace_ezz_document_date());
    }
    $queuedDefaults=[];
    foreach ($data['rows'] as $row) {
        $trip=$trips[$row['rowIndex']]??null;
        if ($trip===null) {
            if ($inline) $projected[]=$row;
            continue;
        }
        $id=(int)$trip['id'];
        $state=$documents[$id]??null;
        $restriction=workspace_ezz_restriction_code($trip);
        $displayStatus=$state==='archived' ? workspace_ezz_archive_status($archives[$id]) : ($syncedOwn[$id]??$state);
        $labelCode=$displayStatus??$restriction;
        $canPrepare=$restriction==='' && $allowed && $transport && $trip['mayManage'];
        $canPreview=$restriction==='' && $previewAllowed && !array_key_exists($id,$documents);
        $readiness=null;
        if (($canPreview || ($canPrepare && !array_key_exists($id,$documents))) && $showReadiness) {
            $version=$savedVersions[$id]??[];
            $saved=workspace_ezz_version($version['payload_json']??null);
            $editable=$canPrepare && ($version['review_kind']??null)!=='conflict';
            $sources=workspace_ezz_source_snapshot($data['table'],$trip,$row,$sourcesCache,readinessOnly:$saved===null);
            $fields=workspace_ezz_form_fields($saved,$sources['data'],$editable);
            $readiness=workspace_ezz_readiness($fields);
            if ($editable && $saved!==null && workspace_ezz_saved_source_changes($saved,$sources['stamp'])) {
                $readiness=min(99,$readiness);
            }
        }
        if ($labelCode==='') $labelCode=match (true) {
            $canPrepare=>'prepare',
            $canPreview=>'preview',
            $allowed && $trip['mayManage']=>'offline',
            default=>'no_access',
        };
        $label=$readiness===null ? workspace_ezz_status_caption($labelCode,$discrepancies[$id]??[]) : $readiness.'%';
        $color=$readiness===null
            ? workspace_ezz_status_color($labelCode)
            : null;
        $cell=['recordId'=>$id,'ezzAction'=>$state==='replacement' ? $canPrepare : ($canPrepare || $canPreview || $state!==null),
            'ezzState'=>$state,'ezzStatusColor'=>$color,'ezzReadiness'=>$readiness];
        if ($inline) {
            $row['values']['EZS']=$label;
            $projected[]=$cell+$row;
            continue;
        }
        $values=array_intersect_key($row['values'],$visible);
        if ($canCalculateNet && isset($visible[WORKSPACE_TRIP_CALCULATED_NET_COLUMN])) {
            $net=workspace_trip_calculated_net((string)($row['values']['I']??''),(string)($row['values']['J']??''),(string)($row['values']['AI']??''));
            $values[WORKSPACE_TRIP_CALCULATED_NET_COLUMN]=$net===null ? '' : (vitrine_grouped_decimal_input($net['kg'],2)??'');
        }
        if (array_key_exists('K',$values)) $values['K']=$row['tripUnload']['label']??$values['K'];
        $contract=$contracts[(int)$trip['carrier_id']]??null;
        $contractDefault=null;
        $ownerDefault=null;
        if ($allowed && $trip['mayManage'] && $restriction==='' && !array_key_exists($id,$documents)) {
            $owner=$readiness!==null
                ? $sources['data']['points'][0] : workspace_ezz_loading_owner($table,$row,$sourcesCache);
            if ($owner['owner']==='' && $owner['ownerInn']!==''
                && !isset($sourcesCache['loadingTerminals'][$row['references']['E']['id']]['owner'])) {
                $ownerDefault=$id.':'.$owner['ownerInn'];
            }
        }
        if ($canRememberContracts && $trip['mayManage'] && $restriction==='' && !array_key_exists($id,$documents)
            && $contract!==null && !$contract['preferred'] && !isset($queuedDefaults[$contract['id']])) {
            $queuedDefaults[$contract['id']]=true;
            $contractDefault=$id.':'.$contract['id'];
        }
        $projected[]=$cell+['rowIndex'=>$row['rowIndex'],'ezzContractDefault'=>$contractDefault,'ezzOwnerDefault'=>$ownerDefault,
            'values'=>['EZR'=>(string)$row['rowIndex'],'EZS'=>$label]+$values];
    }
    $data['rows']=$projected;
    if (!$inline) {
        $data['tripRowMenu']=[];
        $data['tripDraft']=null;
    }
    return $data;
}

function workspace_ezz_document(int $recordId,bool $lock=false): ?array {
    return wquery('SELECT * FROM trip_ezz_documents WHERE record_id=?'.($lock ? ' FOR UPDATE' : ''),
        [$recordId])->fetch() ?: null;
}

function workspace_ezz_reference(array $document): array {
    return ['boxId'=>$document['box_id'],'messageId'=>$document['message_id'],'entityId'=>$document['entity_id'],
        'titleId'=>$document['title_id'],'externalUuid'=>$document['external_uuid']];
}

function workspace_ezz_document_version(array $document): array {
    return ($document['state']===null ? workspace_ezz_version($document['pending_json']) : null)
        ?? workspace_ezz_version($document['payload_json']);
}

function workspace_ezz_form_fields(?array $saved,array $sourceFields,bool $editable): array {
    $fields=$saved['data']??$sourceFields;
    if ($editable) foreach (['cargoNet','cargoGross'] as $weight) {
        if (($fields[$weight]??'')==='' && $sourceFields[$weight]!=='') $fields[$weight]=$sourceFields[$weight];
    }
    return $fields;
}

function workspace_ezz_history(int $recordId,int $revision): array {
    if (!$revision) return [];
    $events=wquery("SELECT transition.revision,transition.state,transition.reason,transition.observed_at,
        reply.signed_at
        FROM trip_ezz_transitions transition
        LEFT JOIN trip_ezz_carrier_replies reply ON transition.state='accepted' AND reply.record_id=transition.record_id
            AND reply.title_id=JSON_UNQUOTE(JSON_EXTRACT(transition.reference_json,'$.titleId'))
        WHERE transition.record_id=? AND transition.revision<=? AND transition.revision>COALESCE((
            SELECT MAX(CASE WHEN prior.reference_json->'$.superseded' IS NOT NULL THEN prior.revision
                WHEN prior.reference_json->'$.supersededPrior' IS NOT NULL THEN prior.revision-1 END)
            FROM trip_ezz_transitions prior WHERE prior.record_id=transition.record_id),0)
        ORDER BY transition.revision",[$recordId,$revision])->fetchAll();
    $prior=array_column($events,'state','revision');
    $firstRevision=(int)($events[0]['revision']??0);
    $fixture=workspace_ezz_fixture_enabled();
    return array_map(static function (array $event) use ($prior,$fixture,$firstRevision): array {
        $state=$event['state'];
        $revision=(int)$event['revision'];
        $item=['revision'=>$revision,'state'=>$state,'title'=>in_array($state,['draft','sent','rolled_back'],true) ? 'Т1' : 'Т2',
            'label'=>match ($state) {
                'draft'=>$revision===$firstRevision || in_array($prior[$revision-1]??null,['rolled_back','rejected'],true)
                    ? 'Черновик создан' : 'Сохранена версия черновика',
                'sent'=>'Заказ-заявка отправлена',
                'rolled_back'=>'Черновик удалён, данные ЭЗЗ сохранены в ЛК',
                default=>workspace_ezz_status_label($state)??'',
            },'reason'=>$event['reason'],'observedAt'=>utc_iso($event['observed_at'])];
        if ($state==='accepted' && !$fixture) {
            $item['signedAt']=utc_iso($event['signed_at']);
        }
        return $item;
    },$events);
}

function workspace_ezz_history_discrepancy(array $history,?array $comparison,?string $observedAt,array $archive=[]): array {
    if ($comparison===null) return $history;
    $signed=null;
    foreach ($history as $index=>$event) {
        if (($event['state']??null)==='accepted') $signed=$index;
    }
    if ($signed===null) {
        $signed=count($history);
        $history[]=['revision'=>(int)($history[$signed-1]['revision']??0)+1,'state'=>'accepted',
            'title'=>'Т2','reason'=>'','observedAt'=>$observedAt,'signedAt'=>null];
    }
    $history[$signed]['label']='Подписано с расхождениями';
    $history[$signed]['comparison']=$comparison;
    $history[$signed]['signedAt']??=workspace_ezz_archive_signing_time($archive);
    return $history;
}

function workspace_ezz_endpoint(string $method): never {
    require_once __DIR__.'/Vitrine.php';
    $table=workspace_table('vyvoz');
    workspace_ezz_require($table);
    if ($method==='GET' && isset($_GET['statuses'])) workspace_ezz_statuses($table,$_GET['statuses'],($_GET['live']??null)==='1',($_GET['inline']??null)==='1');
    $input=$method==='POST' ? wbody(500000) : $_GET;
    if ($method==='POST' && ($input['action']??null)==='rememberSoleContracts') {
        workspace_ezz_remember_sole_contracts($table,$input['recordIds']??null);
    }
    if ($method==='POST' && ($input['action']??null)==='rememberLoadingOwners') {
        workspace_ezz_remember_loading_owners($table,$input['recordIds']??null);
    }
    $id=filter_var($input['recordId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id) throw new ApiError('ezz_trip','Укажите рейс.');
    $trip=workspace_ezz_trips($table,[$id],true)[$id]??null;
    if (!$trip) throw new ApiError('ezz_trip','Рейс недоступен.',404);
    $canPrepare=workspace_role_matrix_can('trip.ezz');
    $mayManage=$canPrepare && $trip['mayManage'];
    $preview=$method==='POST' && ($input['action']??null)==='validatePreview';
    if (!$preview || isset($input['repeat'])) {
        $parallel=[];
        $archive=workspace_ezz_archived_trips([$id],$parallel)[$id]??null;
        $selection=workspace_ezz_trip_documents([$trip])[$id]??[];
        $savingReview=$method==='POST' && !isset($input['action']) && !isset($input['repeat']) && is_string($input['replacementToken']??null)
            && isset($selection['scope']) && hash_equals($selection['token'],$input['replacementToken']);
        $repeatToken=$input['repeat']??null;
        if ($repeatToken!==null && isset($selection['scope'])) {
            if ($method==='POST' && !in_array($input['action']??null,['validatePreview','resolveCarrierName','resolveCarrierBox'],true)) {
                throw new ApiError('ezz_changed','Откройте актуальную карточку ЭЗЗ и повторите действие.',409);
            }
            $selection=workspace_ezz_review_replacement($table,$trip,$selection);
        }
        $canRepeat=$mayManage && workspace_ezz_transport_enabled() && workspace_ezz_restriction_code($trip)===''
            && (isset($selection['repeat']) || isset($selection['reviewScope']));
        $repeating=$repeatToken!==null;
        if ($repeating && (!$canRepeat || !is_string($repeatToken) || !hash_equals($selection['token'],$repeatToken))) {
            throw new ApiError('ezz_changed','Откройте актуальную карточку ЭЗЗ и повторите действие.',409);
        }
        $replacement=isset($selection['replacement']);
        if ($selection) $archive=$selection['archive']??null;
        if ($archive!==null && empty($selection['review'])) {
            if ($method==='POST') throw new ApiError('ezz_archived','На этот рейс уже оформлена ЭЗЗ.',409);
            json_response(workspace_ezz_archived_detail($trip,$archive));
        }
        if (!$savingReview && !empty($selection['review']) && empty($selection['draft'])) {
            if ($method==='POST') throw new ApiError('ezz_duplicate','ЭЗЗ уже оформлена. Откройте карточку рейса и проверьте актуальную заявку.',409);
            json_response(workspace_ezz_review_detail($table,$trip,$selection));
        }
    }
    if ($preview) {
        if ((!workspace_ezz_preview_allowed($canPrepare,workspace_ezz_transport_enabled())
            && !($mayManage && workspace_ezz_transport_enabled())) || workspace_ezz_restriction_code($trip)!=='') {
            throw new ApiError('forbidden','Для этого действия нет доступа.',403);
        }
        $points=$input['data']['points']??null;
        if (!is_array($points) || !array_is_list($points)) throw new ApiError('ezz_fields','Проверьте точки маршрута.');
        $data=workspace_ezz_clean_fields($input['data'],count($points));
        $defaults=[];
        if ($data['cargoNet']==='') {
            $default=workspace_ezz_net_from_trip($table,$trip);
            if ($default!=='') $defaults['cargoNet']=$data['cargoNet']=$default;
        }
        if ($data['cargoGross']==='') {
            $default=workspace_ezz_gross_from_trip($table,$trip);
            if ($default!=='') $defaults['cargoGross']=$data['cargoGross']=$default;
        }
        $result=['errors'=>(object)workspace_ezz_validate($data)];
        $result['defaults']=(object)$defaults;
        if (($input['checkDuplicate']??false)===true) {
            $selection??=workspace_ezz_trip_documents([$trip])[$id]??[];
            $result['duplicate']=workspace_ezz_match_numbers($selection['previous']??[],$data['number'],null)
                ?? workspace_ezz_duplicate($trip,$data['number'],$data['shipperBox']==='' ? workspace_ezz_sender()
                    : ['boxId'=>$data['shipperBox']],$selection['refused']??[]);
            if (isset($selection['reviewScope'])) {
                if ($result['duplicate']==='container') $result['duplicate']=null;
                $document=workspace_ezz_document($id);
                if ($document && $document['state']===null && workspace_ezz_duplicate_match(
                    (string)(workspace_ezz_document_version($document)['data']['number']??''),$data['number'],null)==='number') {
                    $result['duplicate']='number';
                }
            }
        }
        json_response($result);
    }
    $lookupCarrierName=$method==='POST' && ($input['action']??null)==='resolveCarrierName';
    $lookupCarrierBox=$method==='POST' && ($input['action']??null)==='resolveCarrierBox';
    if ($lookupCarrierName || $lookupCarrierBox) {
        workspace_role_matrix_require('trip.ezz');
        workspace_ezz_require_manageable($trip);
        if ($lookupCarrierName) {
            workspace_ezz_resolve_carrier_name($table,$trip,$input['carrierId']??null,$input['inn']??null);
        } elseif (workspace_ezz_diadoc_enabled()) {
            workspace_ezz_resolve_carrier_box($table,$trip,$input['carrierId']??null,$input['edoId']??null);
        }
        $trip=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true)[$id]??null);
    } elseif ($method==='POST') {
        workspace_role_matrix_require('trip.ezz');
        workspace_ezz_require_manageable($trip);
        if (!workspace_ezz_transport_enabled()) throw new ApiError('ezz_transport','Подключение для черновиков ЭЗЗ выключено.',503);
        if (($input['action']??null)==='observeStatus') {
            workspace_ezz_observe_live_status($table,$id);
            $syncedOwn=[];
            $state=workspace_ezz_grid_documents([$id=>$trip],$archives,$syncedOwn,$discrepancies)[$id]??null;
            $displayStatus=$state==='archived' ? workspace_ezz_archive_status($archives[$id]) : ($syncedOwn[$id]??$state);
            json_response(['state'=>$state,'label'=>workspace_ezz_status_caption($displayStatus,$discrepancies[$id]??[]),
                'color'=>workspace_ezz_status_color($displayStatus)]);
        } elseif (($input['action']??null)==='refresh') {
            if (workspace_ezz_diadoc_enabled()) {
                if ((workspace_ezz_document($id)['state']??null)==='accepted') workspace_ezz_observe_live_status($table,$id);
                else workspace_ezz_diadoc_observe($table,$id);
            }
        } elseif (($input['action']??null)==='rollback') {
            workspace_ezz_rollback_draft($table,$id,$input);
        } elseif (($input['action']??null)==='prepareSend') {
            workspace_ezz_prepare_send($table,$id,$input);
        } elseif (($input['action']??null)==='send') {
            workspace_ezz_send_draft($table,$id,$input);
        } else {
            workspace_ezz_save($table,$trip,$input);
        }
    }
    if ($method==='GET' && !$repeating && $trip['mayManage'] && workspace_ezz_fixture_enabled()) workspace_ezz_observe($table,$id);
    if ($method==='POST') {
        $trip=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true)[$id]??null);
        $selection=workspace_ezz_trip_documents([$trip])[$id]??[];
        if ($repeating && isset($selection['scope'])) $selection=workspace_ezz_review_replacement($table,$trip,$selection);
        $replacement=isset($selection['replacement']);
        $canRepeat=$mayManage && workspace_ezz_transport_enabled() && workspace_ezz_restriction_code($trip)===''
            && (isset($selection['repeat']) || isset($selection['reviewScope']));
        if ($repeating && (!$canRepeat || !hash_equals($selection['token'],$repeatToken))) {
            throw new ApiError('ezz_changed','Откройте актуальную карточку ЭЗЗ и повторите действие.',409);
        }
        $parallel=[];
        $archive=$selection ? ($selection['archive']??null) : (workspace_ezz_archived_trips([$id],$parallel)[$id]??null);
        if ($archive!==null && empty($selection['review'])) json_response(workspace_ezz_archived_detail($trip,$archive));
        if (!empty($selection['review']) && empty($selection['draft'])) json_response(workspace_ezz_review_detail($table,$trip,$selection));
    }
    $document=workspace_ezz_document($id);
    $replacementForm=$repeating || ($replacement && $mayManage && workspace_ezz_transport_enabled() && workspace_ezz_restriction_code($trip)==='');
    $replacementRevision=(int)($document['revision']??0);
    $removedNumber=isset($selection['reviewScope']) && $document && $document['state']===null
        ? workspace_ezz_document_version($document)['data']['number']??null : null;
    if ($replacementForm && (($document['state']??null)!==null || isset($selection['reviewScope']))) $document=null;
    $queue=workspace_ezz_diadoc_enabled() && (!$replacementForm || $document!==null)
        ? wquery('SELECT post_attempted,review_draft_json,review_kind FROM trip_ezz_carrier_replies WHERE record_id=?',[$id])->fetch() : false;
    $pendingRemote=!empty($document['pending_json']) && !empty($queue['post_attempted']);
    $pendingSend=!empty($document['send_pending_json']);
    $reviewDraft=workspace_ezz_version($queue['review_draft_json']??null);
    $reviewKind=$queue['review_kind']??null;
    $transport=workspace_ezz_transport_enabled();
    $eligible=workspace_ezz_restriction_code($trip)==='';
    $canEdit=$mayManage && $transport && !$pendingRemote && !$pendingSend && $reviewKind!=='conflict'
        && $eligible && ($document===null || $document['state']===null || $document['state']==='draft');
    $canPreview=($document['state']??null)===null && empty($document['pending_json'])
        && $eligible && workspace_ezz_preview_allowed($canPrepare,$transport);
    $showSources=$canEdit || $canPreview;
    $sources=workspace_ezz_source_snapshot($table,$trip);
    if ($lookupCarrierName && ((int)$trip['carrier_id']!==$input['carrierId']
        || $sources['data']['carrierInn']!==$input['inn'] || !$showSources || $document!==null)) {
        throw new ApiError('ezz_changed','Перевозчик изменился. Откройте актуальные данные рейса.',409);
    }
    $notes=$showSources ? $sources['notes'] : [];
    if ($canPreview && isset($notes['carrierBox'])) {
        $notes['carrierBox']='Ящик из архивной ЭЗЗ. Сверьте его с реквизитами перевозчика.';
    }
    $saved=$pendingRemote ? workspace_ezz_version($document['pending_json'])
        : ($reviewDraft ?? ($document ? workspace_ezz_document_version($document) : null));
    $fields=workspace_ezz_form_fields($saved,$sources['data'],$canEdit);
    $duplicate=$replacementNumber=null;
    if ($replacementForm) {
        [$fields['number'],$duplicate,$replacementNumber]=workspace_ezz_replacement_form_number($trip,$fields,$saved,
            $selection['previous'],$selection['refused']??[],$removedNumber);
        if (isset($saved['source']['carrier']) && (int)$saved['source']['carrier']!==(int)$trip['carrier_id']) {
            $fields=array_replace($fields,array_intersect_key($sources['data'],array_fill_keys(WORKSPACE_EZZ_CARRIER_FIELDS,true)));
        }
    }
    $contractChoices=$showSources ? workspace_ezz_onec_contract_choices($table,$trip,$sources['data'],
        $sources['stamp']['contractParties']['shipperKpp']) : [];
    $selectedSources=$saved['source']['selections']??[];
    if ($showSources && !workspace_ezz_contract_cache_available()) unset($selectedSources['contractNumber']);
    if (!$saved && ($choice=workspace_ezz_pick_contract($contractChoices,$fields['date']))!==null) {
        $fields=array_replace($fields,$choice['fields']);
        $selectedSources['contractNumber']=['id'=>$choice['id'],'keys'=>WORKSPACE_EZZ_CARRIER_CONTRACT];
    }
    $errors=workspace_ezz_validate($fields);
    $stamp=$sources['stamp']??null;
    $changes=$canEdit && $saved ? workspace_ezz_saved_source_changes($saved,$stamp) : [];
    $review=$changes ? ['changes'=>$changes,'token'=>workspace_ezz_review_token($document,$saved['source'],$stamp)] : null;
    $state=$document['state']??null;
    if (!$replacementForm && $showSources && $state===null) {
        $duplicate=workspace_ezz_duplicate($trip,$fields['number'],['boxId'=>$fields['shipperBox']],$selection['refused']??[]);
    }
    $revision=$replacementForm ? $replacementRevision : (int)($document['revision']??0);
    $reply=$state==='accepted' ? wquery("SELECT IF(application_status='applied','',application_message)
        FROM trip_ezz_carrier_replies WHERE record_id=?",[$id])->fetchColumn() : false;
    $backfillReply=$state==='accepted' && $mayManage && workspace_ezz_diadoc_enabled()
        && workspace_ezz_reply_pending_details($id,$document['title_id']);
    $providerUrl=$document && $state && !$pendingRemote && $reviewKind!=='rejected'
        && !$changes && ($state!=='draft' || !$errors) && $mayManage
        ? workspace_ezz_provider_url($document) : null;
    $observed=workspace_ezz_synced_own_statuses([$id])[$id]??null;
    $status=$repeating ? null : ($replacementForm ? 'replacement' : ($pendingSend ? 'sending' : ($pendingRemote ? 'saving' : ($observed??$state))));
    $discrepancy=$selection['discrepancy']??[];
    if ($discrepancy) $status='discrepancy';
    $comparison=workspace_ezz_discrepancy_comparison($trip,$selection['comparison']??[],$discrepancy,(int)$table['id']);
    $history=$replacementForm && (!$repeating || isset($selection['reviewScope'])) ? [] : workspace_ezz_history_discrepancy(workspace_ezz_history($id,$revision),
        $comparison,$selection['comparison']['observedAt']??null,$selection['comparison']??[]);
    $label=workspace_ezz_status_caption($status??($canPreview ? 'preview' : 'preparing'),$discrepancy);
    $draftSource=$canEdit && $saved ? $saved['source'] : null;
    unset($draftSource['contractChoice'],$draftSource['dispatch'],$draftSource['replacement'],$stamp['dispatch']);
    $sourceMessage=match ($reviewKind) {
        'conflict'=>'Контур изменил черновик. В карточке показан сохранённый ввод для сверки.',
        'rejected'=>in_array($state,['sent','accepted','rejected'],true)
            ? 'Статус и история относятся к отправленному документу. Ниже показаны правки черновика для сверки.'
                .($state==='accepted' && $reply ? ' '.$reply : '')
            : 'Контур не принял правки черновика. Ввод сохранён для исправления.',
        default=>$reply ?: '',
    };
    if (isset($selection['reviewScope'])) $sourceMessage='Замена ЭЗЗ. Проверьте перевозчика и транспорт в новой заявке.';
    if ($state==='draft' && isset($parallel[$id])) {
        $external=$parallel[$id];
        $sourceMessage=trim($sourceMessage.' Найдена внешняя ЭЗЗ №'.$external['number'].' — '
            .workspace_ezz_status_label(workspace_ezz_archive_status($external)).'.');
    }
    $sendRequiresReview=!empty($selection['draft']) && empty($selection['mayReplace']);
    json_response(['recordId'=>$id,'rowNumber'=>(int)$trip['row_num'],'state'=>$state,'label'=>$label,
        'statusCode'=>$status,'statusColor'=>workspace_ezz_status_color($status),
        'sendingLabel'=>workspace_ezz_status_label('sending_now'),
        'reason'=>$document['reason']??'','revision'=>$revision,'editable'=>$canEdit,'preview'=>$canPreview,
        'planDate'=>workspace_trip_date_key($trip['values']['F']??null),'container'=>(string)($trip['values']['H']??''),
        'context'=>$sources['context']+($replacementForm || isset($selection['draft']) ? [
            'driver'=>workspace_can('field','P','view',$table['id']) ? (string)($trip['values']['P']??'') : '',
            'vehicle'=>workspace_can('field','O','view',$table['id']) ? (string)($trip['values']['O']??'') : '',
        ] : []),
        'replacementToken'=>$replacementForm ? $selection['token'] : null,
        'replacementNumber'=>$replacementNumber,
        'repeatToken'=>$canRepeat && !$repeating ? $selection['token'] : null,
        'repeatPreparation'=>$repeating,
        'fields'=>workspace_ezz_field_definitions($fields),'data'=>$fields,'errors'=>(object)$errors,
        'readiness'=>$canPreview || $canEdit ? min($review ? 99 : 100,workspace_ezz_readiness($fields,$errors)) : null,
        'loadingOwnerLookup'=>$mayManage && $showSources && $document===null,
        'sourceCarrier'=>$showSources ? (int)$trip['carrier_id'] : null,
        'carrierNameLookup'=>$method==='GET' && $mayManage && $showSources && $document===null && $sources['carrierNameLookup'],
        'carrierBoxLookup'=>$method==='GET' && $canEdit && $document===null && workspace_ezz_diadoc_enabled()
            && $sources['carrierBoxLookup'],
        'duplicate'=>isset($selection['reviewScope']) && $duplicate==='container' ? null : $duplicate,
        'sourceRevision'=>$canEdit ? $stamp['revision'] : null,'sourceStamp'=>$canEdit ? $stamp : null,
        'draftSourceStamp'=>$draftSource,'sourceReview'=>$review,
        'sourceData'=>$showSources ? $sources['data'] : null,
        'sourceFields'=>$canEdit ? workspace_ezz_field_definitions($sources['data']) : [],
        'contractChoices'=>$contractChoices,
        'selectedSources'=>$showSources ? (object)$selectedSources : (object)[],
        'containerPlaceChoices'=>$showSources ? $sources['containerPlaces'] : [],
        'sourceNotes'=>(object)$notes,
        'history'=>$history,
        'reference'=>$document ? workspace_ezz_reference($document) : null,
        'sourceMessage'=>$sourceMessage,
        'pendingRemote'=>$mayManage && $pendingRemote,
        'pendingSend'=>$mayManage && $pendingSend,
        'remoteReview'=>$reviewDraft!==null,
        'remoteRefresh'=>$comparison===null && $mayManage && workspace_ezz_diadoc_enabled()
            && ($pendingRemote || $backfillReply || in_array($state,['draft','sent'],true)),
        'canRollback'=>$mayManage && $transport && $state==='draft' && empty($document['pending_json']) && $reviewKind!=='conflict',
        'sendEnabled'=>workspace_ezz_send_enabled() && !$sendRequiresReview,
        'sendRequiresReview'=>$sendRequiresReview,
        'providerUrl'=>$providerUrl]);
}

function workspace_ezz_remember_sole_contracts(array $table,mixed $recordIds): never {
    if (!is_array($recordIds) || !array_is_list($recordIds) || !$recordIds || count($recordIds)>100
        || array_filter($recordIds,static fn(mixed $id): bool=>!is_int($id) || $id<1)) {
        throw new ApiError('ezz_trip','Укажите от 1 до 100 рейсов.');
    }
    workspace_transaction(static function () use ($table,$recordIds): void {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        workspace_role_matrix_require('trip.ezz');
        workspace_role_matrix_require('catalog.contracts');
        $trips=array_filter(workspace_ezz_trips($table,$recordIds,true,true),static fn(array $trip): bool=>$trip['mayManage']);
        $trips=workspace_ezz_unprepared_trips($trips,workspace_ezz_grid_documents($trips));
        $carriers=workspace_ezz_grid_carrier_sources($table,$trips)['carrier']??[];
        if (!$carriers) return;
        $contracts=workspace_ezz_grid_contracts(workspace_ezz_sender(),$carriers,workspace_ezz_document_date());
        $save=[];
        foreach ($contracts as $contract) {
            if ($contract['preferred']) continue;
            $ref=$contract['identity'];
            $save[workspace_contract_key($ref['party'],$ref['org'],$ref['kind'])]=$contract;
        }
        ksort($save);
        foreach ($save as $contract) workspace_contract_remember($contract['identity'],['ref'=>$contract['previousRef']]);
    },stableAccess:true);
    json_response(['ok'=>true]);
}

function workspace_ezz_statuses(array $table,mixed $raw,bool $live=false,bool $inline=false): never {
    if ($inline) workspace_require('field','EZS','view',$table['id']);
    if (!is_string($raw) || strlen($raw)>3500 || !preg_match('/^\d+(?:,\d+){0,159}$/D',$raw)) {
        throw new ApiError('ezz_trip','Укажите рейсы.');
    }
    $trips=workspace_ezz_trips($table,array_map('intval',explode(',',$raw)),true);
    $statuses=[];
    $colors=[];
    $liveRows=[];
    if ($trips) {
        if ($live) {
            $byRow=array_column($trips,null,'row_num');
            $data=vitrine_data(array_map('intval',array_keys($byRow)),false,table:$table,includeViewOptions:false,ezzOnly:true);
            $data['columns']=workspace_ezz_columns($data['columns'],false);
            $data['preferences']=['settings'=>['hidden'=>[]]];
            foreach (workspace_ezz_project_grid($data,$byRow,$inline)['rows'] as $row) {
                if (!isset($row['ezzAction'])) continue;
                $id=$row['recordId'];
                $state=$row['ezzState'];
                $liveRows[$id]=['label'=>$row['values']['EZS'],'state'=>$state,'color'=>$row['ezzStatusColor'],
                    'action'=>$row['ezzAction'],'readiness'=>$row['ezzReadiness']];
                if (!$inline) $liveRows[$id]+=[
                    'calculatedNet'=>$row['values'][WORKSPACE_TRIP_CALCULATED_NET_COLUMN]??'',
                    'sourceValues'=>array_diff_key($row['values'],['EZR'=>true,'EZS'=>true])];
                if ($state!==null) {
                    $statuses[$id]=$row['values']['EZS'];
                    $colors[$id]=$row['ezzStatusColor'];
                }
            }
        } else {
            $syncedOwn=[];
            foreach (workspace_ezz_grid_documents($trips,$archives,$syncedOwn,$discrepancies) as $recordId=>$state) {
                $displayStatus=$state==='archived' ? workspace_ezz_archive_status($archives[$recordId]) : ($syncedOwn[$recordId]??$state);
                $statuses[$recordId]=workspace_ezz_status_caption($displayStatus,$discrepancies[$recordId]??[]);
                $colors[$recordId]=workspace_ezz_status_color($displayStatus);
            }
        }
    }
    json_response(['statuses'=>(object)$statuses,'colors'=>(object)$colors,'rows'=>(object)$liveRows,
        'sourceColumns'=>$inline ? [] : array_values(array_diff(WORKSPACE_EZZ_COLUMNS,['EZR','EZS']))]);
}

function workspace_ezz_save(array $table,array $trip,array $input): void {
    workspace_ezz_require_manageable($trip);
    $recordId=(int)$trip['id'];
    $remote=workspace_ezz_diadoc_enabled();
    if ($remote && !isset($input['replacementToken'])) workspace_ezz_diadoc_observe($table,$recordId);
    $expected=$input['revision']??null;
    if (!is_int($expected) || $expected<0) throw new ApiError('ezz_revision','Обновите черновик.');
    $db=workspace_db();
    $db->beginTransaction();
    try {
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        $current=workspace_ezz_require_manageable(workspace_ezz_trips($table,[$recordId],true,true)[$recordId]??null);
        if (isset($input['replacementToken'])) workspace_ezz_review_lock($recordId);
        $selection=workspace_ezz_trip_documents([$current])[$recordId]??[];
        $replacing=isset($input['replacementToken']);
        if ($replacing && isset($selection['scope'])) $selection=workspace_ezz_review_replacement($table,$current,$selection);
        if ($replacing && (!is_string($input['replacementToken']) || !isset($selection['token'])
            || !hash_equals($selection['token'],$input['replacementToken']))) {
            throw new ApiError('ezz_changed','Назначение или ЭЗЗ рейса изменились. Откройте актуальную карточку.',409);
        }
        $repeating=$replacing && isset($selection['repeat']);
        if ($repeating) $selection['replacement']=true;
        workspace_ezz_require_unissued($recordId,selection:$replacing ? $selection : array_diff_key($selection,['replacement'=>true]));
        $sources=workspace_ezz_source_snapshot($table,$current);
        $stamp=$sources['stamp'];
        workspace_ezz_check_source_revision(workspace_ezz_source_changes($input['sourceRevision']??null,$stamp['revision']));
        $restriction=workspace_ezz_restriction($current);
        if ($restriction!=='') throw new ApiError('ezz_changed',$restriction,409);
        $initial=$sources['data'];
        $document=workspace_ezz_document($recordId,true);
        if (!empty($document['send_pending_json'])) {
            throw new ApiError('ezz_pending','Сначала проверьте результат предыдущей отправки ЭЗЗ.',409);
        }
        $queue=$remote && (!$replacing || ($document['state']??null)===null)
            ? wquery('SELECT review_draft_json,review_kind FROM trip_ezz_carrier_replies WHERE record_id=?',
            [$recordId])->fetch() : false;
        if (($queue['review_kind']??null)==='conflict') {
            throw new ApiError('ezz_external_version','Сверьте актуальный документ в Контуре. Ваш ввод сохранён.',409);
        }
        $state=$replacing ? null : ($document['state']??null);
        $prior=$document ? workspace_ezz_document_version($document) : null;
        $saved=$replacing && (($document['state']??null)!==null || isset($selection['reviewScope'])) ? null : $prior;
        $formVersion=workspace_ezz_version($queue['review_draft_json']??null)??$saved;
        $savedData=$formVersion['data']??$initial;
        $removedNumber=isset($selection['reviewScope']) && $document && $document['state']===null
            ? $prior['data']['number']??null : null;
        $changes=$formVersion ? workspace_ezz_saved_source_changes($formVersion,$stamp) : [];
        $sourceCount=count($initial['points']);
        $submittedPoints=$input['data']['points']??null;
        $pointCount=is_array($submittedPoints) && count($submittedPoints)===$sourceCount
            ? $sourceCount : count($savedData['points']);
        if (isset($changes['unloading'])) $pointCount=$sourceCount;
        $payload=workspace_ezz_clean_fields($input['data']??null,$pointCount);
        foreach (['cargoNet','cargoGross'] as $weight) {
            if ($payload[$weight]==='' && $initial[$weight]!=='') $payload[$weight]=$initial[$weight];
        }
        $wanted=['data'=>$payload,'source'=>$stamp];
        if ($replacing) $wanted['source']['replacement']=['previous'=>$selection['previous']];
        elseif (isset($prior['source']['replacement'])) $wanted['source']['replacement']=$prior['source']['replacement'];
        if (isset($selection['reviewScope'])) $wanted['source']['replacement']['reviewScope']=$selection['reviewScope'];
        if ($repeating) $wanted['source']['replacement']['refused']=$selection['refused'];
        if (isset($wanted['source']['replacement'])) {
            $automaticNumber=$replacing ? ($input['replacementNumber']??null) : ($prior['source']['replacementNumber']??null);
            $wanted['source']['replacementNumber']=$payload['number']===$automaticNumber ? $automaticNumber : null;
        }
        if (isset($wanted['source']['replacement']) && ($payload['carrierInn']!==$initial['carrierInn']
            || ($initial['carrierBox']!=='' && workspace_ezz_archive_guid($payload['carrierBox'])
                !==workspace_ezz_archive_guid($initial['carrierBox']))
            || ($initial['recipientParticipant']!=='' && strcasecmp($payload['recipientParticipant'],$initial['recipientParticipant'])!==0))) {
            throw new ApiError('ezz_changed','Для замены используйте реквизиты назначенного перевозчика.',409);
        }
        $revision=(int)($document['revision']??0);
        if ($expected!==$revision || ($state!==null && $state!=='draft')) {
            if ($expected<$revision && workspace_ezz_same_version($saved,$wanted)) {
                $db->commit();
                return;
            }
            throw new ApiError('ezz_changed','Черновик уже изменился. Откройте его заново.',409);
        }
        if ($changes) {
            $review=workspace_ezz_review_token($document,$formVersion['source'],$stamp);
            if (($input['sourceReview']??null)!==$review) workspace_ezz_check_source_revision($changes);
        }
        $errors=workspace_ezz_validate($payload);
        if (($issue=workspace_ezz_verified_box_error($payload,$sources))!==null) $errors['carrierBox']=$issue;
        if (isset($sources['notes']['carrierBox']) && workspace_ezz_archive_guid($payload['carrierBox'])===$initial['carrierBox']
            && $payload['carrierInn']!==$initial['carrierInn']) {
            $errors['carrierBox']='Ящик из архива принадлежит другому ИНН. Укажите ящик перевозчика.';
        }
        [$selections,$sourceErrors]=workspace_ezz_source_selections($table,$current,$sources,$payload,$input['selectedSources']??null,$remember);
        if ($remember) $wanted['source']['contractChoice']=$remember;
        $errors=$sourceErrors+$errors;
        if ($selections) $wanted['source']['selections']=$selections;
        if ($changes) $errors=workspace_ezz_review_errors($payload,$formVersion,$sources,$changes,$input['verifiedFields']??null)+$errors;
        if ($state!==null && $payload['shipperBox']!==$savedData['shipperBox']) {
            $errors['shipperBox']='Ящик указан при создании черновика.';
        }
        if ($removedNumber && workspace_ezz_duplicate_match($removedNumber,$payload['number'],null)==='number') {
            $errors['number']='Укажите новый номер ЭЗЗ. Этот номер уже использовали для черновика.';
        }
        foreach ($wanted['source']['replacement']['previous']??[] as $previous) {
            if (workspace_ezz_duplicate_match((string)$previous['number'],$payload['number'],null)==='number') {
                $errors['number']='Укажите новый номер ЭЗЗ для замены.';
                break;
            }
        }
        if ($errors) {
            throw new ApiError('ezz_validation','Проверьте поля черновика.',422,['fields'=>$errors]);
        }
        if ($state==='draft' && $document['pending_json']===null && empty($queue['review_draft_json'])
            && empty($queue['review_kind']) && !$remember
            && ($saved['source']['selections']??[])===($wanted['source']['selections']??[])
            && workspace_ezz_same_version($saved,$wanted)) {
            $db->commit();
            return;
        }
        if (workspace_ezz_diadoc_live_draft_enabled() && ($state===null || $payload['number']!==$savedData['number'])
            && workspace_ezz_duplicate($current,$payload['number'],['boxId'=>$payload['shipperBox']])==='number') {
            $reason='Заявка с этим номером уже есть в ЛК или архиве Диадока.';
            throw new ApiError('ezz_duplicate',$reason,409,['fields'=>['number'=>$reason]]);
        }
        if ($remote) workspace_ezz_diadoc_check_boxes($payload['shipperBox'],$payload['carrierBox']);
        $operation=$replacing ? workspace_ezz_uuid() : ($document['operation_id']??workspace_ezz_uuid());
        $superseding=$replacing && $document && $document['state']!==null;
        if ($superseding) {
            if (!$repeating) $wanted['source']['replacement']['supersededPrior']=workspace_ezz_superseded_snapshot($document);
            workspace_ezz_supersede($document,$operation,['data'=>$initial,'source'=>$wanted['source']]);
        } elseif ($replacing && $document) {
            $operation=$document['operation_id'];
        }
        $pending=$document ? workspace_ezz_version($document['pending_json']) : null;
        $replacePending=!workspace_ezz_same_version($pending,$wanted);
        if ($pending!==null && $replacePending) {
            if ($remote && (bool)wquery('SELECT post_attempted FROM trip_ezz_carrier_replies WHERE record_id=?',[$recordId])->fetchColumn()) {
                throw new ApiError('ezz_pending','Контур завершает предыдущее сохранение. Откройте актуальный черновик.',409);
            }
            $provider=$remote ? null : workspace_ezz_fixture_message($operation,true);
            if ($provider && (int)$provider['revision']>$expected) {
                $db->commit();
                workspace_ezz_observe($table,$recordId);
                throw new ApiError('ezz_changed','Предыдущее сохранение завершилось. Откройте актуальный документ.',409);
            }
        }
        if ($document===null) {
            wquery('INSERT INTO trip_ezz_documents (record_id,operation_id,payload_json,pending_json) VALUES (?,?,?,?)',
                [$recordId,$operation,workspace_ezz_version_json(['data'=>$initial,'source'=>$wanted['source']]),workspace_ezz_version_json($wanted)]);
        } elseif ($replacePending) {
            wquery('UPDATE trip_ezz_documents SET pending_json=? WHERE record_id=?',[workspace_ezz_version_json($wanted),$recordId]);
        }
        if ($replacePending) workspace_ezz_capture_reply_snapshot($current,$superseding);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    if ($remote) {
        workspace_ezz_diadoc_save($table,$recordId,$operation,$expected,$wanted);
    } else {
        workspace_ezz_fixture_draft($table,$recordId,$operation,$expected,$wanted);
        workspace_ezz_observe($table,$recordId);
    }
    $resolved=workspace_ezz_document($recordId);
    $resolvedVersion=$resolved ? workspace_ezz_document_version($resolved) : null;
    if (($resolved['state']??null)!=='draft' || !workspace_ezz_same_version($resolvedVersion,$wanted)) {
        throw new ApiError('ezz_changed','Предыдущее сохранение завершилось. Откройте актуальный документ.',409);
    }
}

function workspace_ezz_rollback_draft(array $table,int $id,array $input): void {
    if (($input['confirmed']??false)!==true || !is_int($input['revision']??null)) {
        throw new ApiError('ezz_confirmation','Подтвердите удаление черновика из Диадока.',422);
    }
    $document=workspace_ezz_document($id);
    if (!$document) throw new ApiError('ezz_changed','Черновик уже изменился.',409);
    $lock='ezz-post-'.$document['operation_id'];
    if (!(bool)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()) {
        throw new ApiError('ezz_pending','Контур завершает предыдущее действие с черновиком.',409);
    }
    $db=workspace_db();
    try {
        $db->beginTransaction();
        workspace_current_role_codes(true);
        workspace_role_matrix_state(true);
        workspace_ezz_require($table);
        workspace_role_matrix_require('trip.ezz');
        workspace_ezz_require_manageable(workspace_ezz_trips($table,[$id],true,true)[$id]??null);
        $current=workspace_ezz_document($id,true);
        if (!$current || $current['operation_id']!==$document['operation_id']
            || (int)$current['revision']!==$input['revision'] || $current['state']!=='draft'
            || $current['pending_json']!==null) {
            throw new ApiError('ezz_changed','Откат доступен только для текущего неподписанного черновика.',409);
        }
        if (!empty($current['send_pending_json']) && ($input['recoverSend']??false)!==true) {
            throw new ApiError('ezz_pending','Подтвердите отмену неотправленного черновика после проверки в Диадоке.',409);
        }
        $review=wquery('SELECT review_draft_json,review_kind FROM trip_ezz_carrier_replies WHERE record_id=?',[$id])->fetch();
        if (($review['review_kind']??null)==='conflict') {
            throw new ApiError('ezz_external_version','Сверьте актуальный документ в Диадоке перед откатом.',409);
        }
        if (workspace_ezz_diadoc_enabled()) {
            workspace_ezz_diadoc_recycle_draft($current);
        } else {
            $message=workspace_ezz_fixture_message($current['operation_id'],true);
            if (!$message || $message['state']!=='draft' || $message['message_id']!==$current['message_id']) {
                throw new ApiError('ezz_external_version','Учебный черновик изменён или отправлен.',409);
            }
            wquery('DELETE FROM trip_ezz_fixture_messages WHERE operation_id=?',[$current['operation_id']]);
        }
        $revision=(int)$current['revision']+1;
        wquery('INSERT INTO trip_ezz_transitions (record_id,revision,state,reference_json,reason) VALUES (?, ?, ?, ?, ?)',
            [$id,$revision,'rolled_back',wjson(workspace_ezz_reference($current)),'']);
        wquery('UPDATE trip_ezz_documents SET operation_id=?,revision=?,state=NULL,payload_json=?,send_pending_json=NULL,status_checked_at=NULL,box_id=NULL,message_id=NULL,
            entity_id=NULL,title_id=NULL,external_uuid=NULL,reason=\'\' WHERE record_id=?',
            [workspace_ezz_uuid(),$revision,$review['review_draft_json']??$current['payload_json'],$id]);
        wquery('UPDATE trip_ezz_carrier_replies SET pending_trip_snapshot=NULL,post_attempted=FALSE,post_content=NULL,
            review_draft_json=NULL,review_kind=NULL,original_title_file=NULL,original_draft_id=NULL WHERE record_id=?',[$id]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
