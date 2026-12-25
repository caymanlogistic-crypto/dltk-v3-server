<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceFleetPhones.php';

const WORKSPACE_EDO_PARTY_PHONE_COLUMN='K';

const WORKSPACE_TRIP_OBSERVER_EDO_COLUMN = 'DP';
const WORKSPACE_TRIP_ORDERED_EDO_PARTIES = [
    'AE'=>['ids'=>'tripConsigneeIds','labels'=>'tripConsignees','input'=>'consigneeLabels'],
    'AG'=>['ids'=>'tripObserverIds','labels'=>'tripObservers','input'=>'observerLabels'],
];

function workspace_trip_consignee_fill(array $ids): ?string {
    return count($ids)>1 ? workspace_directory_color('Фиолетовый') : null;
}

function workspace_trip_edo_party_names(string $field): array {
    return $field==='AE'
        ? ['field'=>'Грузополучатель','plural'=>'грузополучателей','single'=>'грузополучатель']
        : ['field'=>'Наблюдатель','plural'=>'наблюдателей','single'=>'наблюдатель'];
}

function workspace_edo_party_roles(): array {
    return ['G'=>'Грузоотправитель','H'=>'Заказчик','I'=>'Грузополучатель','J'=>'Наблюдатель'];
}

function workspace_edo_party_role_fill(string $value): ?string {
    return $value==='Да' ? workspace_directory_color('Зелёный') : null;
}

function workspace_edo_party_role_choices(): array {
    return [['value'=>'Да','label'=>'Да','color'=>workspace_edo_party_role_fill('Да')],'Нет'];
}

function workspace_edo_party_links(): array {
    return ['AA'=>['G','AB'],'AC'=>['H','AD'],'AE'=>['I','AF'],'AG'=>['J',WORKSPACE_TRIP_OBSERVER_EDO_COLUMN]];
}

function workspace_edo_party_profile(array $input): array {
    $profile=[];
    foreach (['B'=>['ИНН','[0-9]{10}|[0-9]{12}'],'C'=>['КПП','[0-9]{9}'],'D'=>['ОГРН','[0-9]{13}|[0-9]{15}']] as $column=>[$label,$sizes]) {
        $value=is_string($input[$column]??'') ? trim($input[$column]??'') : '?';
        if ($value!=='' && !preg_match('/^(?:'.$sizes.')$/D',$value)) {
            throw new ApiError('invalid_edo_party','Проверьте поле «'.$label.'».');
        }
        $profile[$column]=$value;
    }
    $profile['F']=workspace_carrier_edo_id($input['F']??'');
    $profile[WORKSPACE_EDO_PARTY_PHONE_COLUMN]=workspace_phone_storage($input[WORKSPACE_EDO_PARTY_PHONE_COLUMN]??'');
    if (($input['operatorCode']??'')!=='') {
        $profile['operatorCode']=strtolower(workspace_edo_operator_code($input['operatorCode']));
    }
    foreach (workspace_edo_party_roles() as $column=>$label) {
        $value=is_string($input[$column]??'') ? mb_strtolower(trim($input[$column]??'')) : '?';
        if (!in_array($value,['','да','нет'],true)) throw new ApiError('invalid_edo_party','Для роли «'.$label.'» выберите «Да» или «Нет».');
        $profile[$column]=$value==='да'?'Да':'Нет';
    }
    return $profile;
}

function workspace_edo_party_key(string $name,array $profile): string {
    return $profile['B']!=='' ? 'tax:'.$profile['B'].':'.$profile['C'] : 'name:'.vitrine_catalog_key($name);
}

function workspace_edo_party_values(string $name,array $profile): array {
    $profile=workspace_edo_party_profile($profile);
    $profile[WORKSPACE_EDO_PARTY_PHONE_COLUMN]=workspace_phone_display($profile[WORKSPACE_EDO_PARTY_PHONE_COLUMN]);
    return ['A'=>$name,'B'=>$profile['B'],'C'=>$profile['C'],'D'=>$profile['D'],
        'E'=>workspace_edo_party_operator($profile)]+array_diff_key($profile,['operatorCode'=>true]);
}

function workspace_edo_party_operator(array $profile): string {
    $name=isset($profile['operatorCode']) ? (workspace_edo_operator_names()[$profile['operatorCode']]??null) : null;
    return $name??workspace_carrier_edo_operator($profile['F']??'');
}

function workspace_edo_party_select_operator(array $profile,string $name): array {
    if ($name==='') {
        unset($profile['operatorCode']);
        return $profile;
    }
    $names=workspace_edo_operator_names();
    $current=$profile['operatorCode']??'';
    $code=($names[$current]??null)===$name ? $current : array_search($name,$names,true);
    if ($code===false) throw new ApiError('invalid_edo_operator','Выберите оператора из справочника «Операторы ЭДО».');
    $profile['operatorCode']=$code;
    return $profile;
}

function workspace_edo_party_label(string $name,array $profile): string {
    if (empty($profile['B'])) return $name;
    return $name.' · ИНН '.$profile['B'].(empty($profile['C'])?'':' / КПП '.$profile['C']);
}

function workspace_edo_party_profiles(int $catalogId,bool $fresh=false,?array $prefetched=null): array {
    static $cache=[];
    if (!$fresh && isset($cache[$catalogId])) return $cache[$catalogId];
    if (!$fresh && $prefetched!==null) return $cache[$catalogId]=$prefetched;
    $profiles=[];
    foreach (wquery("SELECT e.id,m.value FROM catalog_entries e
        JOIN workspace_meta m ON m.`key`=CONCAT('edo_party_',e.id) WHERE e.catalog_id=?",[$catalogId])->fetchAll() as $row) {
        $profiles[(int)$row['id']]=json_decode($row['value'],true,flags:JSON_THROW_ON_ERROR);
    }
    return $cache[$catalogId]=$profiles;
}

function workspace_edo_party_assert_roles(array $before,array $after,int $id): void {
    foreach (workspace_edo_party_links() as $field=>[$role]) {
        if (($before[$role]??'Нет')!=='Да' || ($after[$role]??'Нет')==='Да') continue;
        $count=isset(WORKSPACE_TRIP_ORDERED_EDO_PARTIES[$field]) ? workspace_trip_ordered_party_usage($id,$field)
            : (int)wquery('SELECT COUNT(*) FROM record_references WHERE entry_id=? AND field_key=?',[$id,$field])->fetchColumn();
        if ($count) throw new ApiError('entry_in_use','Роль «'.workspace_edo_party_roles()[$role].'» используется в рейсах: '.$count.'.',409);
    }
}

function workspace_trip_ordered_party_usage(int $entryId,?string $field=null): int {
    $fields=$field===null ? WORKSPACE_TRIP_ORDERED_EDO_PARTIES : [$field=>WORKSPACE_TRIP_ORDERED_EDO_PARTIES[$field]];
    $condition=[];
    $parameters=[];
    foreach ($fields as $column=>$definition) {
        $condition[]="(EXISTS(SELECT 1 FROM record_references ref WHERE ref.record_id=r.id AND ref.field_key=? AND ref.entry_id=?)
            OR JSON_CONTAINS(r.values_json,CAST(? AS JSON),?))";
        array_push($parameters,$column,$entryId,$entryId,'$.'.$definition['ids']);
    }
    return (int)wquery("SELECT COUNT(*) FROM records r JOIN table_definitions t ON t.id=r.table_id
        WHERE t.slug='vyvoz' AND (".implode(' OR ',$condition).')',$parameters)->fetchColumn();
}

function workspace_trip_ordered_party_ids(string $field,array $values,int $primary=0): array {
    $ids=$values[WORKSPACE_TRIP_ORDERED_EDO_PARTIES[$field]['ids']]??[];
    return $ids ?: ($primary ? [$primary] : []);
}

function workspace_trip_ordered_party_directory(int $catalogId,bool $fresh=false,bool $prefetchProfiles=false): array {
    static $cache=[];
    if (!$fresh && isset($cache[$catalogId])) return $cache[$catalogId];
    // Ordered choices omit deleted entries. A direct reference can still use their
    // stored profiles. Only search needs both views in the same read.
    $deleted="EXISTS (SELECT 1 FROM workspace_meta m WHERE m.`key`=CONCAT('catalog_deleted_client_',e.id))";
    $marker=$prefetchProfiles ? ",$deleted AS deleted" : '';
    $filter=$prefetchProfiles ? '' : " AND NOT $deleted";
    $parties=$profiles=[];
    foreach (wquery("SELECT e.id,e.name,e.active,p.value AS profile$marker FROM catalog_entries e
        LEFT JOIN workspace_meta p ON p.`key`=CONCAT('edo_party_',e.id)
        WHERE e.catalog_id=?$filter
        ORDER BY e.name,e.id",[$catalogId])->fetchAll() as $row) {
        $profile=json_decode($row['profile']??'{}',true,flags:JSON_THROW_ON_ERROR);
        if ($prefetchProfiles && $row['profile']!==null) $profiles[(int)$row['id']]=$profile;
        if (!empty($row['deleted'])) continue;
        $parties[(int)$row['id']]=[
            'label'=>workspace_edo_party_label($row['name'],$profile),
            'operator'=>workspace_edo_party_operator($profile),
            'active'=>(bool)$row['active'],
            'roles'=>array_intersect_key($profile,workspace_edo_party_roles()),
        ];
    }
    if ($prefetchProfiles) workspace_edo_party_profiles($catalogId,prefetched:$profiles);
    return $cache[$catalogId]=$parties;
}

function workspace_trip_ordered_party_available(string $field,array $party): bool {
    $role=workspace_edo_party_links()[$field][0];
    return !empty($party['active']) && ($party['roles'][$role]??null)==='Да';
}

function workspace_trip_ordered_party_labels(array $ids,array $directory): array {
    return array_map(static fn(int $id): string=>$directory[$id]['label']??'—',$ids);
}

function workspace_trip_ordered_party_operators(array $ids,array $directory): string {
    $keepPosition=count($ids)>1;
    return implode(' · ',array_map(static function (int $id) use ($directory,$keepPosition): string {
        $operator=$directory[$id]['operator']??'';
        return $operator==='' && $keepPosition ? '—' : $operator;
    },$ids));
}

function workspace_trip_ordered_party_input(string $field,mixed $labels): array {
    $names=workspace_trip_edo_party_names($field);
    $error=$field==='AG' ? 'invalid_observers' : 'invalid_consignees';
    if (!is_array($labels) || !array_is_list($labels) || count($labels)>50) {
        throw new ApiError($error,'Выберите до 50 '.$names['plural'].' из справочника.');
    }
    foreach ($labels as $label) {
        if (!is_string($label) || trim($label)==='' || mb_strlen($label)>512) {
            throw new ApiError($error,'Выберите '.$names['plural'].' из справочника.');
        }
    }
    return $labels;
}

function workspace_trip_ordered_party_selection(string $field,array $ids,array $retained,array $directory,array $link): array {
    if (count($ids)!==count(array_unique($ids))) {
        $names=workspace_trip_edo_party_names($field);
        throw new ApiError($field==='AG' ? 'invalid_observers' : 'invalid_consignees',
            'Один '.$names['single'].' может быть выбран только один раз.');
    }
    foreach ($ids as $id) {
        if (!workspace_trip_ordered_party_available($field,$directory[$id]??[]) && !in_array($id,$retained,true)) {
            throw new ApiError('invalid_reference',$link['invalid']);
        }
    }
    return $ids;
}
