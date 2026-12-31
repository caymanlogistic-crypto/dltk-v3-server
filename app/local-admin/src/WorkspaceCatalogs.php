<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceClientManagers.php';
require_once __DIR__.'/WorkspaceManagerDirectory.php';
require_once __DIR__.'/WorkspaceUnloadPoints.php';
require_once __DIR__.'/WorkspaceClientUnloadPoints.php';
require_once __DIR__.'/WorkspaceClientTransfer.php';
require_once __DIR__.'/WorkspacePickupTransfer.php';
require_once __DIR__.'/WorkspaceDropoffPoints.php';
require_once __DIR__.'/WorkspaceCarrierDirectory.php';
require_once __DIR__.'/WorkspaceCarrierFleet.php';
require_once __DIR__.'/WorkspaceEdoOperators.php';
require_once __DIR__.'/WorkspaceEdoCounterparties.php';
require_once __DIR__.'/WorkspaceMarginRules.php';
require_once __DIR__.'/WorkspaceContainerTypeRules.php';
require_once __DIR__.'/WorkspaceTerminalStorage.php';
require_once __DIR__.'/WorkspaceEzzStatusCatalog.php';
require_once __DIR__.'/WorkspaceTripEtrnStatusCatalog.php';

const WORKSPACE_TECHNICAL_CATALOG_KINDS = ['edo-operators','container-types','trip-customs-modes'];
const WORKSPACE_TERMINAL_DIRECTORY_TITLE = 'Терминалы';

function workspace_catalog_display_title(string $kind,string $title): string {
    return match ($kind) {
        'terminals-main'=>WORKSPACE_TERMINAL_DIRECTORY_TITLE,
        'trip-customs-modes'=>'Режим',
        WORKSPACE_EZZ_STATUS_CATALOG=>WORKSPACE_EZZ_STATUS_TITLE,
        WORKSPACE_ETRN_STATUS_CATALOG=>WORKSPACE_ETRN_STATUS_TITLE,
        default=>$title,
    };
}

function workspace_catalog_directory_available(string $kind): bool {
    $permission=workspace_role_matrix_catalog($kind);
    if ($kind==='terminals-main') {
        return workspace_role_matrix_can('terminal.main') || workspace_role_matrix_can('terminal.tariffs') ||
            workspace_role_matrix_can('terminal.discounts');
    }
    return $permission===null || workspace_role_matrix_can($permission);
}

function workspace_catalog_matrix_can_edit(string $kind): bool {
    if (($status=workspace_role_matrix_status($kind))!==null || $kind==='status') {
        return workspace_catalog_directory_available($kind) && workspace_role_matrix_can('status.edit');
    }
    if (in_array($kind,WORKSPACE_TECHNICAL_CATALOG_KINDS,true)) {
        return workspace_catalog_directory_available($kind) && workspace_role_matrix_can('technical.edit');
    }
    return workspace_catalog_directory_available($kind) && workspace_role_matrix_can('catalog.edit');
}

function workspace_require_catalog_directory(string $kind): void {
    if (!workspace_catalog_directory_available($kind)) {
        throw new ApiError('forbidden','Справочник недоступен для вашей роли.',403);
    }
}

function vitrine_catalog_key(string $name): string {
    return mb_strtolower(trim(preg_replace('/\s+/u',' ',$name)));
}

function workspace_catalog_kind_retired(string $kind): bool {
    return workspace_fleet_retired_kind($kind) || ($kind==='managers' && workspace_manager_directory_retired());
}

function workspace_catalog_kind_hidden_in_vitrine(string $kind): bool {
    return in_array($kind,['terminals-detailed','application-contacts','application-checks','etrn-carriers'],true);
}

function workspace_catalogs(): array {
    $out=[];
    foreach (wquery('SELECT * FROM catalogs ORDER BY id')->fetchAll() as $catalog) {
        if (workspace_catalog_kind_retired($catalog['kind']) || !workspace_catalog_directory_available($catalog['kind'])
            || !workspace_can('catalog',(string)$catalog['id'],'view')) continue;
        $catalog['id']=(int)$catalog['id'];
        $catalog['title']=workspace_catalog_display_title($catalog['kind'],$catalog['title']);
        $catalog['tableIds']=array_map('intval',wquery('SELECT DISTINCT table_id FROM catalog_bindings WHERE catalog_id=?',
            [$catalog['id']])->fetchAll(PDO::FETCH_COLUMN));
        $out[]=$catalog;
    }
    return $out;
}
function workspace_palette(): array {return [['name'=>'Красный','fill'=>'#F4D9DA'],['name'=>'Оранжевый','fill'=>'#F7E1CB'],['name'=>'Жёлтый','fill'=>'#F7F2D2'],['name'=>'Зелёный','fill'=>'#DCEAD4'],['name'=>'Бирюзовый','fill'=>'#CFE9E4'],['name'=>'Синий','fill'=>'#D8E6F4'],['name'=>'Фиолетовый','fill'=>'#DFDBF1'],['name'=>'Розовый','fill'=>'#EFD9E8'],['name'=>'Серый','fill'=>'#E7E7E7']];}
function workspace_is_document_status_catalog(string $kind): bool {
    return in_array($kind,['assignment-statuses','etrn-statuses','etrn-signing-statuses',WORKSPACE_EZZ_STATUS_CATALOG,WORKSPACE_ETRN_STATUS_CATALOG],true);
}
function workspace_catalog_has_palette(string $kind): bool {
    return in_array($kind,['status','terminals-main','international-order-statuses'],true) || workspace_is_document_status_catalog($kind);
}
function workspace_status_catalog(array $table,bool $includeHistorical=false): array {
    $id=wquery("SELECT c.id FROM catalogs c JOIN catalog_bindings b ON b.catalog_id=c.id WHERE b.table_id=? AND b.field_key='A' AND c.kind='status' LIMIT 1",[$table['id']])->fetchColumn();
    $readable=$id && workspace_can('catalog',(string)$id,'view',$table['id']);
    $statuses=$readable ? wquery('SELECT id,name,color,revision FROM catalog_entries WHERE catalog_id=? AND active=TRUE ORDER BY id',[$id])->fetchAll() : [];
    $result=['id'=>(int)$id,'statuses'=>array_values(workspace_directory_order_entries($statuses,(int)$id)),'palette'=>workspace_palette()];
    if ($includeHistorical && $readable) {
        $result['historicalStatuses']=wquery('SELECT id,name,color,revision FROM catalog_entries WHERE catalog_id=? AND active=FALSE ORDER BY id',[$id])->fetchAll();
    }
    return $result;
}
function workspace_catalog_validate_name(string $value): string {
    $name=trim(preg_replace('/\s+/u',' ',$value));
    if($name===''||mb_strlen($name)>160||preg_match('/[\x00-\x1F]/u',$name))throw new ApiError('invalid_catalog','Укажите название до 160 символов.');
    return $name;
}

function workspace_catalog_save(array $b, ?string $deleteReason=null): array {
    return workspace_transaction(static fn()=>workspace_catalog_write($b,$deleteReason));
}

function workspace_catalog_write(array $b, ?string $deleteReason=null, ?string $confirmedCarrierKpp=null,
    ?array $carrierNameEdit=null, ?array $terminalEdit=null): array {
    $cid=(int)($b['catalogId']??0);$catalog=wquery('SELECT * FROM catalogs WHERE id=?',[$cid])->fetch();if(!$catalog||workspace_catalog_kind_retired($catalog['kind']))throw new ApiError('not_found','Справочник не найден.',404);
    workspace_require_catalog_directory($catalog['kind']);
    if (!workspace_catalog_matrix_can_edit($catalog['kind'])) {
        throw new ApiError('forbidden','Справочник доступен только для просмотра.',403);
    }
    workspace_require('catalog',(string)$cid,'edit');$name=workspace_catalog_validate_name((string)($b['name']??''));$color=$b['color']??null;
    if ($catalog['kind']==='trip-customs-modes') {
        $name=workspace_trip_storage_mode($name);
        if ($name==='') throw new ApiError('invalid_tariff_mode','Укажите ГТД или ВТТ.');
    }
    if(!workspace_catalog_has_palette($catalog['kind']))$color=null;
    if(($catalog['kind']==='status'||$color!==null)&&!in_array($color,array_column(workspace_palette(),'fill'),true)){
        throw new ApiError('invalid_color','Выберите цвет из палитры.');
    }
    $hasManager=$catalog['kind']==='clients'&&array_key_exists('manager',$b);
    $manager=$hasManager?workspace_client_validate_manager($b['manager'],workspace_client_account_managers_enabled()):'';
    $clientRequisites=[];
    if ($catalog['kind']==='clients' && array_key_exists('clientRequisites',$b)) {
        if (!is_array($b['clientRequisites'])) throw new ApiError('invalid_client_requisites','Проверьте реквизиты клиента.');
        $clientRequisites=workspace_client_validate_requisites($b['clientRequisites']);
    }
    $hasLogist=$catalog['kind']==='carriers'&&(array_key_exists('logist',$b)||array_key_exists('logistIds',$b));
    $carrierDetails=$catalog['kind']==='carriers' && isset($b['carrierDetails'])
        ? workspace_carrier_details($b['carrierDetails']) : null;
    $partyCatalog=$catalog['kind']==='edo-counterparties';
    if ($partyCatalog && isset($b['edoParty']) && !is_array($b['edoParty'])) {
        throw new ApiError('invalid_edo_party','Проверьте реквизиты контрагента.');
    }
    $partyProfile=$partyCatalog && isset($b['edoParty']) ? workspace_edo_party_profile($b['edoParty']) : null;
    $marginRule=null;
    if ($catalog['kind']==='margin-rules') {
        $name=workspace_margin_rule_date($name);
        if (!isset($b['marginRule']) && (!isset($b['id']) || !array_key_exists('active',$b))) {
            throw new ApiError('invalid_margin_rule','Заполните параметры минимальной маржи.');
        }
    }
    $dropoffProfile=null;
    if ($catalog['kind']==='dropoff-points' && array_key_exists('dropoffProfile',$b)) {
        if (!is_array($b['dropoffProfile'])) throw new ApiError('invalid_dropoff','Проверьте данные точки сдачи.');
        $dropoffProfile=workspace_dropoff_profile($b['dropoffProfile']);
    }
    $containerRule=$catalog['kind']==='container-types' && array_key_exists('containerRule',$b)
        ? workspace_container_type_validate_rule($b['containerRule']) : null;
    $terminalAddress=null;
    if ($catalog['kind']==='terminals-main' && array_key_exists('terminalAddress',$b)) {
        workspace_role_matrix_require('terminal.main');
        workspace_require('catalog',(string)$cid,'view');
        $terminalAddress=workspace_terminal_address_input($b['terminalAddress']);
    }
    try{
        $old=isset($b['id'])?wquery('SELECT * FROM catalog_entries WHERE id=? AND catalog_id=? FOR UPDATE',[(int)$b['id'],$cid])->fetch():null;
        if(isset($b['id'])&&!$old)throw new ApiError('not_found','Запись не найдена.',404);
        if ($old && workspace_row_deleted('catalog_deleted_client_',(int)$old['id'])) {
            throw new ApiError('not_found','Запись удалена.',404);
        }
        if($old&&(int)$old['revision']!==(int)($b['revision']??0))throw new ApiError('revision_conflict','Запись уже изменена. Откройте её заново; ваш ввод сохранён.',409);
        $profileCatalog=in_array($catalog['kind'],['unload-points','managers',...WORKSPACE_FLEET_KINDS],true);
        if($profileCatalog&&(!$old||!isset($b['active'])||$name!==$old['name'])){
            throw new ApiError('invalid_action','Откройте справочник для редактирования записи.');
        }
        $active=array_key_exists('active',$b)?(bool)$b['active']:true;
        if ($terminalEdit!==null) {
            workspace_role_matrix_require('terminal.main');
            workspace_require('catalog',(string)$cid,'view');
            if ($catalog['kind']!=='terminals-main' || !$old || !$old['active'] || !$active || $deleteReason!==null) {
                throw new ApiError('forbidden','Выберите действующий терминал.',403);
            }
            $entryId=(int)$old['id'];
            $terminalDetails=workspace_terminal_directory_details($cid,$entryId);
            $terminalValues=workspace_terminal_requisite_values($terminalDetails,$entryId);
            $terminalBefore=array_intersect_key($terminalValues,$terminalEdit);
            if ($terminalBefore===$terminalEdit) return ['id'=>$entryId,'revision'=>(int)$old['revision']];
            if (isset($terminalEdit['F'])) {
                require_once __DIR__.'/WorkspaceTerminalReceived.php';
                workspace_undo_exclude(static fn()=>terminal_received_preserve_directory($cid,$terminalBefore['F'],$terminalEdit['F']));
            }
        }
        $fixedStatus=in_array($catalog['kind'],[WORKSPACE_EZZ_STATUS_CATALOG,WORKSPACE_ETRN_STATUS_CATALOG],true);
        if ($fixedStatus && (!$old || !$active || $deleteReason!==null)) {
            throw new ApiError('invalid_action','В этом справочнике редактируются подпись и цвет статуса.',403);
        }
        if ($old && $catalog['kind']==='status') {
            workspace_trip_require_delivered_status_entry($old,['name'=>$name,'active'=>$active]);
        }
        $edoOperator=$catalog['kind']==='edo-operators';
        $norm=$edoOperator ? strtolower(workspace_edo_operator_code($b['operatorCode']??$old['normalized']??''))
            : (($profileCatalog || $fixedStatus) ? $old['normalized'] : mb_strtolower($name));
        $beforeRule=[];
        if ($catalog['kind']==='margin-rules') {
            if (array_key_exists('marginRule',$b)) {
                if (!is_array($b['marginRule'])) {
                    throw new ApiError('invalid_margin_rule','Заполните параметры минимальной маржи.');
                }
                $beforeRule=$old ? workspace_client_catalog_metadata('margin_rule_'.$old['id']) : [];
                $ruleClient=array_key_exists('D',$b['marginRule'])
                    ? workspace_margin_rule_client_input($b['marginRule']['D'],$beforeRule['clientId']??0)
                    : ($beforeRule['clientId']??0);
                $marginRule=workspace_margin_rule_profile($b['marginRule'],$ruleClient);
            }
            $norm=$marginRule===null ? $old['normalized'] : workspace_margin_rule_key($name,$ruleClient);
        }
        $beforeParty=$partyCatalog && $old ? workspace_client_catalog_metadata('edo_party_'.$old['id']) : [];
        if ($partyCatalog) {
            if (!$old && $partyProfile===null) throw new ApiError('invalid_edo_party','Укажите реквизиты контрагента.');
            $norm=$partyProfile===null ? $old['normalized'] : workspace_edo_party_key($name,$partyProfile);
        }
        $partyChanged=$partyProfile!==null && $partyProfile!==$beforeParty;
        if ($partyChanged && isset($partyProfile['operatorCode']) &&
            $partyProfile['operatorCode']!==($beforeParty['operatorCode']??null) &&
            !isset(workspace_edo_operator_names()[$partyProfile['operatorCode']])) {
            throw new ApiError('invalid_edo_operator','Выберите оператора из справочника «Операторы ЭДО».');
        }
        if ($partyChanged && $old) workspace_edo_party_assert_roles($beforeParty,$partyProfile,(int)$old['id']);
        $revision=$old?(int)$old['revision']+1:1;
        if($catalog['kind']==='terminals-main'&&!array_key_exists('color',$b))$color=$old['color']??null;
        if($catalog['kind']==='unload-points')$color=$old['color']??null;
        if(in_array($catalog['kind'],['clients','terminals-main'],true)){
            $formerOwner=(int)(workspace_client_catalog_aliases($cid)[$norm]??0);
            if($formerOwner&&$formerOwner!==(int)($old['id']??0)){
                $ownerLabel=$catalog['kind']==='clients'?'другого клиента':'другого терминала';
                throw new ApiError('duplicate_catalog','Это название уже использовалось для '.$ownerLabel.'.',409);
            }
        }
        $archive=($b['archive']??null)===true && in_array($catalog['kind'],['clients','managers'],true);
        if ($deleteReason!==null || ($edoOperator && $old && $old['normalized']!==$norm) || ($old && $old['active'] && !$active &&
            (!$archive || !in_array($catalog['kind'],['clients','managers'],true)))) {
            workspace_assert_catalog_entry_unused($catalog['kind'],$cid,$old);
        }
        $logistChanged=false;
        if ($hasLogist) {
            $primaryLogists=workspace_carrier_logist_accounts($cid,true);
            $additionalLogists=workspace_client_catalog_metadata('catalog_additional_logists_'.$cid,true);
            $carrierId=(int)($old['id']??0);
            $primary=(int)($primaryLogists[$carrierId]??0);
            $beforeLogists=$primary ? [$primary,...($additionalLogists[$carrierId]??[])] : [];
            $logistPeople=workspace_carrier_logist_people();
            $logists=array_key_exists('logistIds',$b) ? $b['logistIds'] : workspace_carrier_logist_match(
                workspace_client_validate_manager($b['logist'],true),$beforeLogists,$logistPeople);
            $logists=workspace_carrier_validate_logist_ids($logists,$beforeLogists,$logistPeople);
            $logistChanged=$logists!==$beforeLogists;
        }
        $beforeManager=$old&&$hasManager?(workspace_client_manager_values($cid)[$old['id']]??''):'';
        $managerChanged=$hasManager&&$beforeManager!==$manager;
        $beforeRequisites=array_fill_keys(array_keys(WORKSPACE_CLIENT_REQUISITE_LABELS),'');
        if ($clientRequisites && $old) {
            $beforeRequisites=workspace_client_catalog_metadata('client_requisites_'.$old['id']) + $beforeRequisites;
        }
        $afterRequisites=array_replace($beforeRequisites,$clientRequisites);
        $requisitesChanged=$afterRequisites!==$beforeRequisites;
        $beforeCarrier=$carrierDetails!==null && $old ? workspace_carrier_entry_details((int)$old['id']) : workspace_carrier_details([]);
        if ($carrierDetails!==null) {
            $carrierDetails['C']=$beforeCarrier['C']; // Preserve the archived source text.
            $carrierDetails['kpp']=$confirmedCarrierKpp??($carrierDetails['B']===$beforeCarrier['B'] ? $beforeCarrier['kpp'] : '');
            if (!array_key_exists('phone',$b['carrierDetails'])) $carrierDetails['phone']=$beforeCarrier['phone'];
        }
        $carrierChanged=$carrierDetails!==null && $beforeCarrier!==$carrierDetails;
        $nameChanges=[];
        if ($carrierNameEdit && $catalog['kind']==='carriers') {
            $fleet=$old ? workspace_client_catalog_metadata('carrier_fleet_'.$old['id'],true) : [];
            $oldNames=['legalName'=>workspace_carrier_official_name($carrierDetails??workspace_carrier_entry_details((int)$old['id']),$fleet),
                'workingName'=>trim($fleet['workingName']??'')];
            $nameChanges=array_diff_assoc($carrierNameEdit,$oldNames);
        }
        $ruleChanged=$marginRule!==null && $marginRule!==$beforeRule;
        $beforeDropoff=$dropoffProfile!==null && $old ? workspace_dropoff_profiles($cid)[(int)$old['id']]??[] : [];
        $dropoffChanged=$dropoffProfile!==null && $beforeDropoff!==$dropoffProfile;
        $beforeContainer=$containerRule!==null && $old ? workspace_container_type_profile($old['name'],
            workspace_client_catalog_metadata('container_type_rule_'.$old['id'])) : null;
        $containerChanged=$containerRule!==null && $containerRule!=$beforeContainer;
        $beforeTerminalAddress='';
        if ($terminalAddress!==null && $old) {
            $entryId=(int)$old['id'];
            $details=workspace_terminal_directory_details($cid,$entryId);
            if (!workspace_terminal_address_editable($details,$entryId)) {
                throw new ApiError('forbidden',WORKSPACE_TERMINAL_REQUISITE_READ_ONLY,403);
            }
            $beforeTerminalAddress=workspace_terminal_requisite_text((string)($details['entries'][$entryId][0]['values'][1]??''));
        }
        $terminalAddressChanged=$terminalAddress!==null && $terminalAddress!==$beforeTerminalAddress;
        if($terminalEdit===null&&$deleteReason===null&&$old&&$old['name']===$name&&$old['normalized']===$norm&&$old['color']===$color&&(bool)$old['active']===$active&&!$managerChanged&&!$requisitesChanged&&!$logistChanged&&!$dropoffChanged&&!$carrierChanged&&!$nameChanges&&!$ruleChanged&&!$partyChanged&&!$containerChanged&&!$terminalAddressChanged){return ['id'=>(int)$old['id'],'revision'=>(int)$old['revision']];}
        if($old){wquery('UPDATE catalog_entries SET name=?,normalized=?,color=?,active=?,revision=? WHERE id=?',[$name,$norm,$color,(int)$active,$revision,$old['id']]);$id=(int)$old['id'];}
        else{wquery('INSERT INTO catalog_entries(catalog_id,name,normalized,color,active) VALUES(?,?,?,?,?)',[$cid,$name,$norm,$color,(int)$active]);$id=(int)workspace_db()->lastInsertId();}
        if($managerChanged)workspace_client_set_manager($cid,$id,$manager);
        if ($logistChanged) workspace_carrier_logist_store($cid,$id,$logists,$primaryLogists,$additionalLogists);
        if($old&&!$edoOperator&&!$partyCatalog&&!in_array($catalog['kind'],['status','margin-rules'],true)&&$old['normalized']!==$norm)workspace_client_remember_alias($cid,$id,$old['normalized']);
        $before=$old?['id'=>$id,'name'=>$old['name'],'color'=>$old['color'],'active'=>(bool)$old['active']]:null;
        $after=['id'=>$id,'name'=>$name,'color'=>$color,'active'=>$active];
        if ($terminalEdit!==null) {
            // Freeze the displayed pair when INN changes. A blank is an explicit edit.
            $manual=$terminalEdit+($terminalDetails['manualRequisites'][$id]??[]);
            if (isset($terminalEdit['F'])) $manual+=['G'=>$terminalValues['G'],'H'=>$terminalValues['H']];
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['terminal_requisites_'.$id,wjson($manual)]);
            $before['terminalRequisites']=$terminalBefore;
            $after['terminalRequisites']=$terminalEdit;
        }
        if ($terminalAddressChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['terminal_address_'.$id,wjson(['address'=>$terminalAddress])]);
            if ($before!==null) $before['terminalAddress']=$beforeTerminalAddress;
            $after['terminalAddress']=$terminalAddress;
        }
        if ($edoOperator) {
            if ($before!==null) $before['code']=strtoupper($old['normalized']);
            $after['code']=strtoupper($norm);
        }
        if ($partyChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['edo_party_'.$id,wjson($partyProfile)]);
            if ($before!==null) $before['edoParty']=$beforeParty;
            $after['edoParty']=$partyProfile;
        }
        if ($ruleChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['margin_rule_'.$id,wjson($marginRule)]);
            if ($before!==null) $before['marginRule']=$beforeRule;
            $after['marginRule']=$marginRule;
        }
        if ($nameChanges) {
            $fleet=array_replace($fleet,$nameChanges);
            if (isset($nameChanges['legalName'])) unset($fleet['legalNameDadata']);
            $fleet['revision']=(int)($fleet['revision']??0)+1;
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',['carrier_fleet_'.$id,wjson($fleet)]);
            if ($before!==null) $before+=array_intersect_key($oldNames,$nameChanges);
            $after+=$nameChanges;
        }
        if ($carrierChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['carrier_details_'.$id,wjson($carrierDetails)]);
            if ($before!==null) $before['carrierDetails']=$beforeCarrier;
            $after['carrierDetails']=$carrierDetails;
        }
        if ($dropoffChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['dropoff_point_'.$id,wjson($dropoffProfile)]);
            if ($before!==null) $before['profile']=$beforeDropoff;
            $after['profile']=$dropoffProfile;
        }
        if ($containerChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['container_type_rule_'.$id,wjson($containerRule)]);
            if ($before!==null) $before['containerRule']=$beforeContainer;
            $after['containerRule']=$containerRule;
        }
        if ($requisitesChanged) {
            wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['client_requisites_'.$id,wjson($afterRequisites)]);
            if ($before!==null) $before['clientRequisites']=$beforeRequisites;
            $after['clientRequisites']=$afterRequisites;
        }
        if($hasManager){
            if($before!==null)$before['manager']=$beforeManager;
            $after['manager']=$manager;
        }
        if ($hasLogist) {
            if ($before!==null) $before+=['logist'=>workspace_carrier_logist_summary($beforeLogists,$logistPeople),
                'logistAccountId'=>$beforeLogists[0]??null,'logistAccountIds'=>$beforeLogists];
            $after+=['logist'=>workspace_carrier_logist_summary($logists,$logistPeople),
                'logistAccountId'=>$logists[0]??null,'logistAccountIds'=>$logists];
        }
        $action=!$old?'create':(!$active?'archive':(!$old['active']?'restore':'edit'));
        $audit=['category'=>'catalog','label'=>$catalog['title']];
        if ($deleteReason!==null) {
            workspace_mark_row_deleted('catalog_deleted_client_',$id);
            $action='delete';
            $after+=['deleted'=>true,'reason'=>$deleteReason];
            $tableId=wquery('SELECT table_id FROM catalog_bindings WHERE catalog_id=? ORDER BY table_id LIMIT 1',[$cid])->fetchColumn();
            if ($tableId) $audit['tableId']=(int)$tableId;
        }
        if ($internationalOwner=workspace_international_catalog_owner($cid)) $audit['tableId']=$internationalOwner;
        workspace_audit($audit+['before'=>$before,'after'=>$after,'action'=>$action]);
        $event=['catalogId'=>$cid,'id'=>$id,'name'=>$name,'beforeName'=>$old['name']??null,'kind'=>$catalog['kind'],'color'=>$color,'active'=>$active,'revision'=>$revision,'bindings'=>wquery('SELECT b.table_id AS tableId,t.slug AS tableSlug,b.field_key AS fieldKey FROM catalog_bindings b JOIN table_definitions t ON t.id=b.table_id WHERE b.catalog_id=?',[$cid])->fetchAll()];
        if ($catalog['kind']==='container-types') {
            $event['containerRule']=$containerRule??workspace_container_type_profile($name,workspace_client_catalog_metadata('container_type_rule_'.$id));
            $event['color']=$event['containerRule']['typeColor'];
        }
        workspace_event('catalog.changed',$event);
        return ['id'=>$id,'revision'=>$revision];
    }catch(Throwable $e){if($e instanceof PDOException&&$e->getCode()==='23000')throw new ApiError('duplicate_catalog',$partyCatalog ? 'Контрагент с такими реквизитами уже есть.' : ($catalog['kind']==='edo-operators' ? 'Этот код уже есть в справочнике операторов ЭДО.' : ($catalog['kind']==='margin-rules' ? 'На эту дату уже есть правило маржи для выбранного юрлица или для всех.' : 'Такое название уже есть в справочнике.')),409);throw $e;}
}

function workspace_catalogs_endpoint(string $method): never {
    if(!in_array($method,['GET','POST'],true))throw new ApiError('method','Метод не поддерживается.',405);
    if($method==='POST'){
        $b=wbody();
        if (($b['action']??'')==='save_carrier_fleet') json_response(workspace_carrier_fleet_save($b));
        if (($b['action']??'')==='save_carrier_logists') {
            if (!is_int($b['catalogId']??null) || !is_int($b['carrierId']??null)) {
                throw new ApiError('invalid_edit','Выберите перевозчика.');
            }
            json_response(workspace_carrier_logist_card($b['catalogId'],$b['carrierId'],$b));
        }
        if (($b['action']??'')==='save_client_managers') {
            if (!is_int($b['clientId']??null)) throw new ApiError('invalid_edit','Выберите клиента.');
            json_response(workspace_client_manager_card($b['clientId'],$b));
        }
        if (in_array($b['action']??null,['save_client_unload_point','delete_client_unload_point'],true)) {
            if (!is_int($b['clientId']??null)) throw new ApiError('invalid_edit','Выберите клиента.');
            json_response(workspace_client_unload_points($b['clientId'],$b));
        }
        if (($b['action']??'')==='save_unload_contacts') {
            if (!is_int($b['catalogId']??null) || !is_int($b['entryId']??null)) throw new ApiError('invalid_contacts','Выберите точку выгрузки.');
            json_response(workspace_unload_contacts($b['catalogId'],$b['entryId'],$b));
        }
        if (($b['action'] ?? '') === 'import_pickup_directory') json_response(workspace_import_pickup_directory($b));
        if (($b['action'] ?? '') === 'import_client_directory') json_response(workspace_import_client_directory($b));
        if(($b['action']??'')==='create_catalog'){
        $title=trim((string)($b['title']??''));$ids=array_values(array_unique(array_map('intval',$b['tableIds']??[])));$scope=$b['scope']??'local';$tables=array_column(workspace_tables(),'id');
        $international=workspace_international_resources()['tables'];
        if (array_intersect($international,$ids) && ($scope!=='local' || array_diff($ids,$international))) {
            throw new ApiError('forbidden','Для Международки доступны только её собственные справочники.',403);
        }
        if($title===''||mb_strlen($title)>160||!$ids||array_diff($ids,$tables)||!in_array($scope,['local','shared'],true)||($scope==='local'&&count($ids)!==1))throw new ApiError('invalid_catalog','Укажите название и таблицы справочника.');
        workspace_begin();try{wquery('INSERT INTO catalogs(title,scope) VALUES(?,?)',[$title,$scope]);$id=(int)workspace_db()->lastInsertId();foreach($ids as $tid)wquery("INSERT INTO catalog_bindings VALUES(?,?,'')",[$id,$tid]);workspace_audit(['category'=>'catalog','label'=>'Справочник','after'=>['id'=>$id,'title'=>$title,'tableIds'=>$ids],'action'=>'create']);workspace_event('catalog.changed',['catalogId'=>$id]);workspace_commit();json_response(['id'=>$id]);}catch(Throwable $e){if(workspace_db()->inTransaction())workspace_db()->rollBack();throw $e;}
    }
    if(($b['action']??'')==='refresh_catalog_source'){
        $catalogId=(int)($b['catalogId']??0);
        if(!$catalogId||!function_exists('workspace_refresh_catalog_source')){
            throw new ApiError('catalog_source_unavailable','Источник справочника недоступен.',409);
        }
        workspace_require('catalog',(string)$catalogId,'edit');
        json_response(workspace_refresh_catalog_source($catalogId,(int)workspace_current_user()['id']));
    }
    json_response(workspace_catalog_save($b));}
    if (isset($_GET['clientManagers'])) {
        $clientId=filter_var($_GET['clientManagers'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$clientId) throw new ApiError('invalid_edit','Выберите клиента.');
        json_response(workspace_client_manager_card($clientId));
    }
    if (isset($_GET['clientUnloadPoints'])) {
        $clientId=filter_var($_GET['clientUnloadPoints'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$clientId) throw new ApiError('invalid_edit','Выберите клиента.');
        json_response(workspace_client_unload_points($clientId));
    }
    $id=(int)($_GET['id']??0);$catalog=null;foreach(workspace_catalogs() as $c)if($c['id']===$id)$catalog=$c;if(!$catalog)throw new ApiError('not_found','Справочник не найден.',404);
    if (isset($_GET['carrierLogists'])) json_response(workspace_carrier_logist_card($id,(int)$_GET['carrierLogists']));
    if (isset($_GET['carrierFleet'])) json_response(workspace_carrier_fleet_card($id,(int)$_GET['carrierFleet']));
    if (isset($_GET['unloadContacts'])) {
        json_response(workspace_unload_contacts($id,(int)$_GET['unloadContacts']));
    }
    $detailsKey='catalog_details_'.$id;
    $unkeyed=($_GET['unkeyed']??null)==='1';
    if(isset($_GET['entryId'])||$unkeyed){
        $entryId=(int)($_GET['entryId']??0);
        if(!$unkeyed&&!wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND id=?',[$id,$entryId])->fetchColumn()){
            throw new ApiError('not_found','Запись справочника не найдена.',404);
        }
        $path=$unkeyed?'$.unkeyed':'$.entries."'.$entryId.'"';
        $details=wquery("SELECT JSON_EXTRACT(value,'$.columns') AS columns,JSON_EXTRACT(value,?) AS occurrences FROM workspace_meta WHERE `key`=?",[$path,$detailsKey])->fetch();
        json_response([
            'columns'=>json_decode($details['columns']??'[]',true)??[],
            'occurrences'=>json_decode($details['occurrences']??'[]',true)??[],
        ]);
    }
    $detailsSummary=wquery("SELECT COALESCE(JSON_LENGTH(JSON_EXTRACT(value,'$.unkeyed')),0) AS unkeyedCount FROM workspace_meta WHERE `key`=?",[$detailsKey])->fetch();
    $hasDetails=(bool)$detailsSummary;
    $sourceSyncLabel=$hasDetails&&function_exists('workspace_catalog_source_label')&&workspace_can('catalog',(string)$id,'edit')
        ?workspace_catalog_source_label($id):null;
    $entries=wquery("SELECT id,name,color,revision,active FROM catalog_entries e WHERE catalog_id=?
        AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',e.id))
        ORDER BY active DESC,id",[$id])->fetchAll();foreach($entries as &$e){$e['id']=(int)$e['id'];$e['revision']=(int)$e['revision'];$e['active']=(bool)$e['active'];}unset($e);
    json_response(['catalog'=>$catalog,'entries'=>$entries,'hasDetails'=>$hasDetails,'unkeyedCount'=>(int)($detailsSummary['unkeyedCount']??0),'sourceSyncLabel'=>$sourceSyncLabel,'palette'=>array_map(fn($p)=>$p+['key'=>$p['fill'],'hex'=>$p['fill']],workspace_palette())]);
}
