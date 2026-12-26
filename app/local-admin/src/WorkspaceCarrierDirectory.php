<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceFleetPhones.php';

const WORKSPACE_CARRIER_PHONE_COLUMN='K';
const WORKSPACE_CARRIER_REQUISITE_LABELS=[
    'G'=>'Официальное наименование','J'=>'КПП',
];

function workspace_carrier_requisite_name(string $value): string {
    $value=trim($value);
    if (mb_strlen($value)>1000 || preg_match('/[\x00-\x1F]/u',$value)) {
        throw new ApiError('invalid_carrier','Введите название перевозчика в одну строку, до 1000 символов.');
    }
    return $value;
}

function workspace_carrier_details(mixed $values): array {
    if (!is_array($values)) throw new ApiError('invalid_carrier','Проверьте реквизиты перевозчика.');
    $details=[];
    foreach (['B','C'] as $column) {
        $value=$values[$column]??'';
        if (!is_string($value) || mb_strlen($value)>160 || preg_match('/[\x00-\x1F]/u',$value)) {
            throw new ApiError('invalid_carrier','Проверьте реквизиты перевозчика. Допустимо до 160 символов в поле.');
        }
        $details[$column]=trim($value);
    }
    $details['edoId']=workspace_carrier_edo_id($values['edoId']??'');
    $kpp=$values['kpp']??'';
    if (!is_string($kpp) || ($kpp!=='' && !preg_match('/^[0-9]{9}$/D',$kpp))) {
        throw new ApiError('invalid_carrier','КПП перевозчика должен содержать 9 цифр.');
    }
    $details['kpp']=$kpp;
    $details['phone']=workspace_phone_storage($values['phone']??'');
    return $details;
}

function workspace_carrier_edo_id(mixed $value): string {
    if (!is_string($value)) throw new ApiError('invalid_edo_id','Укажите полный идентификатор участника ЭДО.');
    $id=trim($value);
    if ($id!=='' && !preg_match('/^2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155}$/iD',$id)) {
        throw new ApiError('invalid_edo_id','Укажите полный идентификатор участника ЭДО.');
    }
    return $id;
}

function workspace_carrier_edo_operator(string $id): string {
    if ($id==='') return '';
    $code=strtoupper(substr($id,0,3));
    return workspace_edo_operator_names()[strtolower($code)]??$code;
}

function workspace_carrier_official_name(array $details,array $fleet): string {
    $name=trim((string)($fleet['legalName']??''));
    $automatic=$fleet['legalNameDadata']??null;
    if (($automatic['value']??null)===$name && ($automatic['inn']??null)!==($details['B']??'')) return '';
    return $name;
}

function workspace_carrier_values(array $details,string $logist='',array $fleet=[]): array {
    return ['B'=>$details['B']??'', 'C'=>$details['edoId']??'',
        'D'=>workspace_carrier_edo_operator($details['edoId']??''), 'E'=>$logist,
        'G'=>workspace_carrier_official_name($details,$fleet),
        WORKSPACE_CARRIER_PHONE_COLUMN=>workspace_phone_display($details['phone']??'')];
}

function workspace_carrier_entry_details(int $entryId): array {
    return workspace_carrier_details(workspace_client_catalog_metadata('carrier_details_'.$entryId));
}

function workspace_carrier_logist_accounts(int $catalogId,bool $lockForShare=false): array {
    return workspace_client_catalog_metadata('catalog_logist_accounts_'.$catalogId,$lockForShare);
}

function workspace_carrier_logist_people(): array {
    $accounts=array_filter(workspace_employee_records(),
        static fn(array $account): bool=>!workspace_employee_is_private($account));
    $counts=array_count_values(array_map(static fn(array $account): string=>vitrine_catalog_key($account['name']),$accounts));
    $people=[];
    foreach ($accounts as $account) {
        $id=$account['id'];
        $name=$account['name'];
        $suffix=' · №'.$id;
        $label=$counts[vitrine_catalog_key($name)]===1 ? $name : mb_substr($name,0,160-mb_strlen($suffix)).$suffix;
        $eligible=$account['active'] && (bool)array_intersect(
            ['logist','directory_senior_logist'],array_column($account['roles'],'code'));
        $people[$id]=['label'=>$label,'eligible'=>$eligible,'login'=>$account['login']];
    }
    return $people;
}

function workspace_carrier_logist_choices(): array {
    // Keep the standard select available even if no accounts can be assigned.
    return ['',...array_column(array_filter(workspace_carrier_logist_people(),
        static fn(array $person): bool=>$person['eligible']),'label')];
}

function workspace_carrier_logist_values(int $catalogId): array {
    $links=workspace_carrier_logist_accounts($catalogId);
    if (!$links) return [];
    $people=workspace_carrier_logist_people();
    return array_map(static fn($id): string=>$people[$id]['label']??'',$links);
}

function workspace_carrier_logist_groups(int $catalogId): array {
    $keys=['catalog_logist_accounts_'.$catalogId,'catalog_additional_logists_'.$catalogId];
    $metadata=array_column(wquery('SELECT `key`,value FROM workspace_meta WHERE `key` IN (?,?)',$keys)->fetchAll(),'value','key');
    $primary=json_decode($metadata[$keys[0]]??'{}',true,flags:JSON_THROW_ON_ERROR);
    $additional=json_decode($metadata[$keys[1]]??'{}',true,flags:JSON_THROW_ON_ERROR);
    $groups=[];
    foreach ($primary as $carrierId=>$id) {
        if ((int)$id>0) $groups[$carrierId]=[(int)$id,...($additional[$carrierId]??[])];
    }
    return $groups;
}

function workspace_carrier_logist_summary(array $ids,array $people): string {
    return implode(', ',array_filter(array_map(static fn(int $id): string=>$people[$id]['label']??'',$ids),'strlen'));
}

function workspace_carrier_logist_match(string $labels,array $existing,array $people): array {
    if ($labels==='') return [];
    if ($labels===workspace_carrier_logist_summary($existing,$people)) return $existing;
    $eligible=[];
    foreach ($people as $id=>$person) {
        if ($person['eligible'] || in_array($id,$existing,true)) $eligible[vitrine_catalog_key($person['label'])][]=$id;
    }
    $ids=[];
    $parts=isset($eligible[vitrine_catalog_key($labels)]) ? [$labels] : explode(',',$labels);
    foreach ($parts as $label) {
        $matches=$eligible[vitrine_catalog_key(trim($label))]??[];
        if (count($matches)!==1) throw new ApiError('invalid_logist','Выберите действующих логистов из учётных записей.');
        $ids[]=$matches[0];
    }
    return array_values(array_unique($ids));
}

function workspace_carrier_validate_logist_ids(mixed $ids,array $existing,array $people): array {
    if (!is_array($ids) || !array_is_list($ids) || count($ids)>WORKSPACE_CLIENT_ACCOUNT_MANAGER_LIMIT) {
        throw new ApiError('invalid_logist','Проверьте список логистов.');
    }
    $seen=[];
    foreach ($ids as $id) {
        if (!is_int($id) || isset($seen[$id]) ||
            (empty($people[$id]['eligible']) && !in_array($id,$existing,true))) {
            throw new ApiError('invalid_logist','Выберите действующих логистов из учётных записей.');
        }
        $seen[$id]=true;
    }
    return $ids;
}

function workspace_carrier_logist_store(int $catalogId,int $carrierId,array $ids,array $primary,array $additional): void {
    if ($ids) $primary[$carrierId]=$ids[0];
    else unset($primary[$carrierId]);
    if (count($ids)>1) $additional[$carrierId]=array_slice($ids,1);
    else unset($additional[$carrierId]);
    foreach (['catalog_logist_accounts_'.$catalogId=>$primary,'catalog_additional_logists_'.$catalogId=>$additional] as $key=>$values) {
        wquery('INSERT INTO workspace_meta VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$key,wjson((object)$values)]);
    }
}

function workspace_carrier_logist_card(int $catalogId,int $carrierId,?array $body=null): array {
    if (wquery('SELECT kind FROM catalogs WHERE id=?',[$catalogId])->fetchColumn()!=='carriers') {
        throw new ApiError('not_found','Справочник перевозчиков не найден.',404);
    }
    workspace_require_catalog_directory('carriers');
    workspace_require('catalog',(string)$catalogId,'view');
    $entry=wquery("SELECT id,name,color,revision,active FROM catalog_entries WHERE catalog_id=? AND id=?
        AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=CONCAT('catalog_deleted_client_',catalog_entries.id))",
        [$catalogId,$carrierId])->fetch();
    if (!$entry) throw new ApiError('not_found','Перевозчик не найден.',404);
    $canEdit=$entry['active'] && workspace_catalog_matrix_can_edit('carriers') && workspace_can('catalog',(string)$catalogId,'edit');
    if ($body!==null) {
        if (!$canEdit) throw new ApiError('forbidden','Логисты перевозчика доступны только для просмотра.',403);
        if (($body['revision']??null)!==(int)$entry['revision']) workspace_directory_conflict();
        $saved=workspace_catalog_save(['catalogId'=>$catalogId,'id'=>$carrierId,'name'=>$entry['name'],
            'color'=>$entry['color'],'revision'=>(int)$entry['revision'],'logistIds'=>$body['managerIds']??null]);
        $entry['revision']=$saved['revision'];
    }
    $ids=workspace_carrier_logist_groups($catalogId)[$carrierId]??[];
    $people=workspace_carrier_logist_people();
    $options=[];
    $mayViewContacts=workspace_can('system','users','view');
    foreach ($people as $id=>$person) {
        $assigned=in_array($id,$ids,true);
        if ($assigned || ($canEdit && $person['eligible'])) {
            $options[$id]=['id'=>$id,'label'=>$person['label'],'active'=>$person['eligible']];
            if ($assigned && $mayViewContacts && filter_var($person['login'],FILTER_VALIDATE_EMAIL)) {
                $options[$id]['email']=$person['login'];
            }
        }
    }
    foreach (array_diff($ids,array_keys($options)) as $id) {
        $options[$id]=['id'=>$id,'label'=>'Учётная запись недоступна','active'=>false];
    }
    return ['client'=>$entry['name'],'canEdit'=>(bool)$canEdit,'canCreate'=>false,'canEditProfiles'=>false,
        'managerSource'=>'accounts','revision'=>(int)$entry['revision'],'options'=>array_values($options),
        'managerIds'=>$ids,'summary'=>workspace_carrier_logist_summary($ids,$people)];
}

function workspace_carrier_directory_values(int $catalogId,bool $showFleet=false): array {
    $logists=workspace_carrier_logist_groups($catalogId);
    $people=$logists ? workspace_carrier_logist_people() : [];
    $values=[];
    $showKpp=$showFleet || workspace_role_matrix_can('trip.etrn');
    foreach (wquery("SELECT e.id,m.value,f.value AS fleet FROM catalog_entries e
        LEFT JOIN workspace_meta m ON m.`key`=CONCAT('carrier_details_',e.id)
        LEFT JOIN workspace_meta f ON f.`key`=CONCAT('carrier_fleet_',e.id)
        WHERE e.catalog_id=?",[$catalogId])->fetchAll() as $row) {
        $id=(int)$row['id'];
        $details=$row['value']===null ? [] : (json_decode($row['value'],true)??[]);
        $fleet=json_decode($row['fleet']??'{}',true)??[];
        $values[$id]=workspace_carrier_values(workspace_carrier_details($details),workspace_carrier_logist_summary($logists[$id]??[],$people),$fleet);
        if ($showKpp) $values[$id]['J']=$details['kpp']??'';
        if ($showFleet) $values[$id]['F']=workspace_carrier_fleet_summary($fleet);
    }
    return $values;
}

function workspace_carrier_card_data(int $catalogId,?array $entry,bool $canEdit): array {
    $id=(int)($entry['id']??0);
    $details=$id ? workspace_carrier_entry_details($id) : workspace_carrier_details([]);
    $fleet=$id ? workspace_client_catalog_metadata('carrier_fleet_'.$id) : [];
    $ids=$id ? workspace_carrier_logist_groups($catalogId)[$id]??[] : [];
    $values=workspace_carrier_values($details,fleet:$fleet);
    // The shared party form uses C for КПП, E for operator and F for ID ЭДО.
    return ['autoName'=>($fleet['legalNameDadata']['value']??null)===$values['G'] ? $values['G'] : '',
        'canEdit'=>$canEdit,'revision'=>(int)($entry['revision']??0),'fleetRevision'=>(int)($fleet['revision']??0),
        'logistCount'=>count($ids),'transport'=>workspace_carrier_fleet_summary(workspace_carrier_fleet_lists($fleet)),
        'values'=>['A'=>$entry['name']??'','B'=>$values['B'],'C'=>$details['kpp'],'E'=>strtolower(substr($values['C'],0,3)),
            'F'=>$values['C'],'G'=>$values['G'],'K'=>$values['K']]];
}

function workspace_carrier_card_save(int $catalogId,?array $entry,string $name,array $values,array $body): array {
    foreach (['B','C','F','G','K'] as $field) {
        if (!is_string($values[$field]??null)) throw new ApiError('invalid_edit','Проверьте реквизиты перевозчика.');
    }
    $id=(int)($entry['id']??0);
    $previous=$entry ? workspace_carrier_entry_details($id) : [];
    $phone=workspace_phone_storage($values['K'],$previous['phone']??null);
    $details=workspace_carrier_details(['B'=>$values['B'],'kpp'=>trim($values['C']),'edoId'=>$values['F'],'phone'=>$phone]);
    if ($entry && $details['B']!==$previous['B'] && $details['kpp']===$previous['kpp']) {
        $details['kpp']='';
    }
    $operator=$values['E']??'';
    $prefix=strtolower(substr($details['edoId'],0,3));
    if (!is_string($operator) || ($operator!=='' && $operator!==$prefix)) {
        throw new ApiError('invalid_edo_id','Укажите ID ЭДО выбранного оператора.');
    }
    if ($entry && $details['edoId']!=='' && strcasecmp($details['edoId'],$previous['edoId']??'')===0
        && ($details['B']!==($previous['B']??'') || $details['kpp']!==($previous['kpp']??''))) {
        workspace_edo_party_confirm_id(['B'=>$details['B'],'C'=>$details['kpp'],'F'=>$details['edoId']],$previous,
            $prefix,$prefix,workspace_edo_operator_names(),($body['verifyId']??false)===true,'workspace_trip_etrn_diadoc_participant');
    }
    $names=['legalName'=>workspace_carrier_requisite_name($values['G'])];
    $payload=['catalogId'=>$catalogId,'name'=>$name,'carrierDetails'=>$details];
    if ($entry) $payload+=['id'=>$id,'revision'=>$body['revision'],'color'=>$entry['color']];
    return workspace_transaction(static function () use ($catalogId,$entry,$body,$payload,$details,$names): array {
        if ($entry) {
            $id=(int)$entry['id'];
            $locked=workspace_carrier_fleet_entry($catalogId,$id,true);
            $fleet=workspace_client_catalog_metadata('carrier_fleet_'.$id,true);
            if (!$locked['active'] || ($body['fleetRevision']??null)!==(int)($fleet['revision']??0)) {
                workspace_directory_conflict();
            }
        }
        return workspace_catalog_write($payload,confirmedCarrierKpp:$details['kpp'],carrierNameEdit:$names);
    });
}
