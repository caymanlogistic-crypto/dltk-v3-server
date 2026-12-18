<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceOnecSync.php';
require_once __DIR__.'/WorkspaceContracts.php';
require_once __DIR__.'/WorkspaceContainerTypeRules.php';

const WORKSPACE_EZZ_CARRIER_PHONE_NOT_SPECIFIED='Не указан';
const WORKSPACE_EZZ_CARGO_DEFAULTS=[
    'cargoVolume'=>'67','cargoLength'=>'1','cargoWidth'=>'1','cargoHeight'=>'1',
    'weighing'=>'01','distribution'=>'NotPossible','divisibility'=>'Indivisible',
];

function workspace_ezz_date_valid(string $value): bool {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)
        && checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4));
}

function workspace_ezz_slot_start(string $value): string {
    $slot=vitrine_slot_input($value);
    if ($slot===null) return '';
    if (preg_match('/^с (\d{2}) до \d{2} - (\d{2})\.(\d{2})\.(\d{2})$/uD',$slot,$parts)) {
        [, $hour,$day,$month,$year]=$parts;
        return "20{$year}-{$month}-{$day}T{$hour}:00";
    }
    if (preg_match('~^(\d{2})(?:/(\d{2})(?:/(\d{2}))?)?–\d{2}/(\d{2})/(\d{2})$~uD',
        $slot,$parts,PREG_UNMATCHED_AS_NULL)) {
        [, $day,$firstMonth,$firstYear,$lastMonth,$lastYear]=$parts;
        $month=$firstMonth??$lastMonth;
        $year=$firstYear??$lastYear;
        return "20{$year}-{$month}-{$day}T00:00";
    }
    return '';
}

function workspace_ezz_onec_contract_option(array $contract,string $organization): ?array {
    if (($contract['ВидДоговора']??null)!=='СПоставщиком' || !empty($contract['DeletionMark'])
        || !empty($contract['IsFolder']) || !empty($contract['ДоговорЗакрыт'])
        || onec_data_guid($contract['Организация_Key']??null)!==$organization) return null;
    $number=trim((string)($contract['Номер']??''));
    $date=substr((string)($contract['Дата']??''),0,10);
    $end=substr((string)($contract['СрокДействия']??''),0,10);
    if ($number==='' || mb_strlen($number)>255 || preg_match('/[\x00-\x1F\x7F]/u',$number)
        || $date<'1000-01-01' || !workspace_ezz_date_valid($date)) return null;
    $end=$end==='0001-01-01' ? '' : $end;
    if ($end!=='' && (!workspace_ezz_date_valid($end) || $end<$date)) return null;
    $label=$number.' от '.implode('.',array_reverse(explode('-',$date)));
    $name=trim(preg_replace('/\s+/u',' ',(string)($contract['Description']??''))??'');
    if ($name!=='' && $name!==$number && $name!==$label) $label.=' · '.mb_substr($name,0,120);
    if ($end!=='') $label.=' · до '.implode('.',array_reverse(explode('-',$end)));
    return ['label'=>$label,'expires'=>$end,'fields'=>[
        'contractName'=>mb_strlen($name)<=255 ? $name : '', 'contractNumber'=>$number,'contractDate'=>$date,
    ]];
}

function workspace_ezz_contract_choice(array $row,string $organization,array $defaults): ?array {
    $contract=json_decode($row['payload'],true);
    if (!is_array($contract)) return null;
    $supplier=onec_data_guid($contract['Owner_Key']??null);
    $reference=onec_data_guid($row['ref_key']);
    $option=workspace_ezz_onec_contract_option($contract,$organization);
    if ($supplier===null || $reference===null || $option===null) return null;
    return ['id'=>hash('sha256',$reference),'preferred'=>($defaults[$supplier]??null)===$reference,
        'identity'=>['party'=>$supplier,'org'=>$organization,'kind'=>WORKSPACE_CONTRACT_CARRIER,'ref'=>$reference]]+$option;
}

// A broken live-cache configuration must not block reading or entering an EZZ.
// A configured authoritative source is never substituted with an older cache.
function workspace_ezz_contract_cache_available(): bool {
    static $available=null;
    if ($available!==null) return $available;
    try {
        $prefix=onec_data_schema_prefix();
        if ($prefix!=='') wquery("SELECT resource FROM {$prefix}onec_data_records LIMIT 0");
    } catch (ApiError $error) {
        if ($error->publicCode!=='configuration_invalid') throw $error;
        return $available=false;
    } catch (PDOException $error) {
        if (!in_array((int)($error->errorInfo[1]??0),[1044,1049,1142,1146],true)) throw $error;
        return $available=false;
    }
    return $available=true;
}

function workspace_ezz_contract_options(string $organization,array $suppliers,array $defaults): array {
    if (!$suppliers || !workspace_ezz_contract_cache_available()) return [];
    $prefix=onec_data_schema_prefix();
    $schema=$prefix!=='' ? rtrim($prefix,'.') : runtime_config()['DB_NAME'];
    static $ownerIndexes=[];
    $indexedOwner=$ownerIndexes[$schema]??=(bool)wquery("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=?
        AND TABLE_NAME='onec_data_records' AND INDEX_NAME='onec_ezz_contract_owner' LIMIT 1",[$schema])->fetchColumn();
    $marks=implode(',',array_fill(0,count($suppliers),'?'));
    $owner="JSON_UNQUOTE(JSON_EXTRACT(payload,'$.Owner_Key'))";
    $indexFilter=$indexedOwner ? " AND ezz_contract_owner IN ($marks)" : '';
    $options=[];
    foreach (wquery("SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource='contracts' AND source_present=1
        AND $owner IN ($marks)$indexFilter ORDER BY ref_key",$indexedOwner ? [...$suppliers,...$suppliers] : $suppliers) as $row) {
        $option=workspace_ezz_contract_choice($row,$organization,$defaults);
        if ($option===null) continue;
        $supplier=$option['identity']['party'];
        $index=wjson([$option['fields'],$option['expires']]);
        $previous=$options[$supplier][$index]??null;
        if ($previous===null) {
            $options[$supplier][$index]=$option;
            continue;
        }
        $displayed=$option['preferred'] ? $option : $previous;
        $displayed['ambiguous']=!empty($previous['ambiguous']) || $previous['id']!==$option['id'];
        $options[$supplier][$index]=$displayed;
    }
    foreach ($options as &$choices) {
        usort($choices,static fn(array $a,array $b): int=>
            strcmp($b['fields']['contractDate'],$a['fields']['contractDate'])
            ?: strnatcasecmp($a['fields']['contractNumber'],$b['fields']['contractNumber']));
    }
    return $options;
}

function workspace_ezz_pick_contract(array $choices,string $date): ?array {
    $eligible=array_values(array_filter($choices,static fn(array $choice): bool=>workspace_ezz_contract_covers($choice,$date)));
    foreach ($eligible as $choice) {
        if ($choice['preferred']) return $choice;
    }
    return count($eligible)===1 && empty($eligible[0]['ambiguous']) ? $eligible[0] : null;
}

function workspace_ezz_grid_contracts(array $sender,array $carriers,string $date): array {
    if (!$carriers || !workspace_ezz_contract_cache_available()) return [];
    $inn=(string)($sender['inn']??'');
    if (!preg_match('/^(?:\d{10}|\d{12})$/D',$inn)) return [];
    $prefix=onec_data_schema_prefix();
    $organizationRows=workspace_contract_party_records('organizations',[$inn],live:true);
    $organizations=workspace_contract_parties('organizations',$inn,strlen($inn)===10 ? trim((string)($sender['kpp']??'')) : '',
        $organizationRows[$inn]??[]);
    if (count($organizations)!==1) return [];
    $organization=array_key_first($organizations);
    $inns=array_values(array_unique(array_filter(array_column($carriers,'B'),
        static fn(string $inn): bool=>preg_match('/^(?:\d{10}|\d{12})$/D',$inn)===1)));
    $partyRows=workspace_contract_party_records('counterparties',$inns,live:true);
    $suppliers=[];
    foreach ($carriers as $id=>$carrier) {
        $carrierInn=$carrier['B'];
        $kpp=strlen($carrierInn)===10 ? $carrier['kpp'] : '';
        $parties=workspace_contract_parties('counterparties',$carrierInn,$kpp,$partyRows[$carrierInn]??[]);
        if (count($parties)===1) $suppliers[$id]=array_key_first($parties);
    }
    if (!$suppliers) return [];
    $defaults=[];
    foreach (wquery("SELECT value FROM workspace_meta WHERE `key` LIKE 'contract!_default!_%' ESCAPE '!'
        AND value->>'$.org'=? AND value->>'$.kind'=?",[$organization,WORKSPACE_CONTRACT_CARRIER]) as $row) {
        $default=json_decode($row['value'],true);
        $party=onec_data_guid($default['party']??null);
        $reference=onec_data_guid($default['ref']??null);
        if ($party!==null && $reference!==null) $defaults[$party]=$reference;
    }
    $defaultRefs=array_values(array_unique(array_intersect_key($defaults,array_fill_keys($suppliers,true))));
    $selected=[];
    if ($defaultRefs) {
        $marks=implode(',',array_fill(0,count($defaultRefs),'?'));
        foreach (wquery("SELECT ref_key,payload FROM {$prefix}onec_data_records WHERE resource='contracts'
            AND source_present=1 AND ref_key IN ($marks)",$defaultRefs) as $row) {
            $option=workspace_ezz_contract_choice($row,$organization,$defaults);
            if ($option!==null && $option['preferred'] && workspace_ezz_contract_covers($option,$date)) {
                $selected[$option['identity']['party']]=$option;
            }
        }
    }
    $remaining=array_values(array_diff(array_unique($suppliers),array_keys($selected)));
    $options=workspace_ezz_contract_options($organization,$remaining,$defaults);
    $results=[];
    foreach ($suppliers as $id=>$supplier) {
        $option=$selected[$supplier]??workspace_ezz_pick_contract($options[$supplier]??[],$date);
        if ($option!==null) $results[$id]=$option+['previousRef'=>$defaults[$supplier]??null];
    }
    return $results;
}

function workspace_ezz_onec_contract_choices(array $table,array $trip,array $fields,string $shipperKpp,?array &$identities=null): array {
    if (!workspace_ezz_contract_cache_available()) return [];
    $carrierId=(int)($trip['carrier_id']??0);
    $catalogId=vitrine_catalog_links($table)['S']['id']??null;
    $carrierInn=$fields['carrierInn']??'';
    $shipperInn=$fields['shipperInn']??'';
    if (!$carrierId || !$catalogId || !workspace_can('catalog',(string)$catalogId,'view',$table['id'])
        || !preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$carrierInn)
        || !preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$shipperInn)) return [];
    $kpp=strlen($carrierInn)===10 ? workspace_carrier_entry_details($carrierId)['kpp'] : '';
    $partyRows=workspace_contract_party_records('counterparties',[$carrierInn],live:true);
    $organizationRows=workspace_contract_party_records('organizations',[$shipperInn],live:true);
    $suppliers=workspace_contract_parties('counterparties',$carrierInn,$kpp,$partyRows[$carrierInn]??[]);
    $organizations=workspace_contract_parties('organizations',$shipperInn,$shipperKpp,$organizationRows[$shipperInn]??[]);
    if (count($suppliers)!==1 || count($organizations)!==1) return [];
    $supplier=array_key_first($suppliers);
    $organization=array_key_first($organizations);
    $preferred=workspace_contract_preferred($supplier,$organization,WORKSPACE_CONTRACT_CARRIER);
    $options=workspace_ezz_contract_options($organization,[$supplier],[$supplier=>$preferred])[$supplier]??[];
    foreach ($options as &$option) {
        $identities[$option['id']]=$option['identity'];
        unset($option['identity']);
    }
    return $options;
}

function workspace_ezz_trip_container_dimensions(array $table,array $row): array {
    $catalogId=vitrine_catalog_links($table)['I']['id']??null;
    $type=trim((string)($row['values']['I']??''));
    if (!$catalogId || !in_array($type,['20','40'],true) || !workspace_can('catalog',(string)$catalogId,'view',$table['id'])) return [];
    $entryId=(int)($row['references']['I']['id']??0);
    if ($entryId) {
        $entries=wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND id=? AND name=? AND active=1',[$catalogId,$entryId,$type])->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $entries=wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND name=? AND active=1 LIMIT 2',[$catalogId,$type])->fetchAll(PDO::FETCH_COLUMN);
    }
    return count($entries)===1
        ? workspace_container_type_dimensions($type,workspace_client_catalog_metadata('container_type_rule_'.$entries[0])) : [];
}

function workspace_ezz_container_place_choices(?string $container,string $type,string $places,array $dimensions): array {
    if (!$container || !in_array($type,['20','40'],true) || !in_array($places,['','1'],true)) return [];
    if (empty($dimensions['length']) || empty($dimensions['width'])) return [];
    $typical=['Стандартный · 8′6″'=>'height','Высокий · 9′6″'=>'highHeight'];
    $options=[];
    foreach ($typical as $label=>$key) {
        if (empty($dimensions[$key])) continue;
        $legacyHeight=$key==='height' ? '2.591' : '2.896';
        $options[]=['id'=>$type.'-'.$legacyHeight,'label'=>$type.' футов · '.$label,'fields'=>[
            'cargoPlaces'=>'1','cargoLength'=>$dimensions['length'],
            'cargoWidth'=>$dimensions['width'],'cargoHeight'=>$dimensions[$key],
        ]];
    }
    return $options;
}

function workspace_ezz_vehicle_types(array $table,array $trips,array $fleets): array {
    if (!$fleets || !workspace_can('field','O','view',$table['id'])) return [];
    $catalog=workspace_fleet_catalog('fleet-vehicles');
    if (!$catalog || !workspace_can('catalog',(string)$catalog,'view',$table['id'])) return [];
    $candidates=[];
    $options=[];
    foreach ($trips as $trip) {
        $carrier=(int)$trip['carrier_id'];
        $plate=workspace_fleet_plate_key(explode('/',(string)($trip['values']['O']??''),2)[0]);
        if ($plate==='' || !isset($fleets[$carrier])) continue;
        $fleet=$options[$carrier]??=workspace_trip_transport_options(wjson($fleets[$carrier]));
        if (isset($fleet['tractors'][$plate])) $candidates[(int)$trip['id']]=[$plate,$fleet['tractors'][$plate]['brand']];
    }
    if (!$candidates) return [];
    $profiles=[];
    foreach (array_chunk(array_values(array_unique(array_column($candidates,0))),500) as $plates) {
        $marks=implode(',',array_fill(0,count($plates),'?'));
        foreach (wquery("SELECT e.normalized,p.brand,p.vehicle_type FROM fleet_vehicle_profiles p JOIN catalog_entries e ON e.id=p.entry_id
            WHERE e.catalog_id=? AND e.active=1 AND e.normalized IN ($marks) AND NOT EXISTS
            (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))",[$catalog,...$plates]) as $profile) {
            $profiles[$profile['normalized']][]=$profile;
        }
    }
    $types=[];
    foreach ($candidates as $id=>[$plate,$brand]) {
        $matches=$profiles[$plate]??[];
        if (count($matches)!==1) continue;
        $profile=$matches[0];
        if ($brand!=='' && $profile['brand']!=='' && vitrine_catalog_key($brand)!==vitrine_catalog_key($profile['brand'])) continue;
        $type=trim($profile['vehicle_type']);
        if ($type!=='' && !preg_match('~^(20|40|45)(\h*/\h*(20|40|45))*$~D',$type)) $types[$id]=$type;
    }
    return $types;
}

function workspace_ezz_vehicle_defaults(array $fields,string $volume='',string $vehicleType=''): array {
    $weight=['vehicleWeight'=>'40'];
    $verified=$vehicleType==='' ? [] : ['vehicleType'=>$vehicleType];
    if ($fields['cargoPackaging']==='CN' && $volume!=='') $verified['vehicleVolume']=$volume;
    $name=$fields['cargoName'];
    if ($fields['cargoPackaging']!=='CN' || $name==='' || preg_match(
        '/(?:\b(?:adr|imo|un|адр)(?=\b|\d)|опасн|негабарит|рефриж|рефконт|температур|холодов|(?:за)?морож|охлажд|санитар|медикамент|лекарств|фарма|химикат|аэрозол|аккумулятор)/iu',$name)) return $verified+$weight;
    $defaults=['vehicleType'=>$vehicleType?:'Тягач','other'=>'Отсутствуют'];
    if (!preg_match('/(?:\bпищ|продукт[ыо]|питан|напит|сок\b|молоч|мяс|рыб|морепродукт|фрукт|овощ|круп|мук[аи]|зерн|сахар|вермишел|кондитер|шоколад|кофе|чай\b|корм|\bпив|\bвин[оа]|вод[аы]\b|консерв)/iu',$name)) {
        $defaults+=['sanitary'=>'Отсутствуют','food'=>'Отсутствуют'];
    }
    return $defaults+$verified+$weight;
}

function workspace_ezz_contract_covers(array $option,string $date): bool {
    return workspace_ezz_date_valid($date) && $option['fields']['contractDate']<=$date
        && ($option['expires']==='' || $option['expires']>=$date);
}

function workspace_ezz_source_selections(array $table,array $trip,array $sources,array $payload,mixed $submitted,?array &$remember=null): array {
    $selected=[];
    $errors=[];
    if (!is_array($submitted)) return [$selected,$errors];
    $initial=$sources['data'];
    foreach (['contractNumber','cargoLength'] as $name) {
        $choice=$submitted[$name]??null;
        $id=is_array($choice) ? ($choice['id']??null) : null;
        $keys=is_array($choice) ? ($choice['keys']??null) : null;
        if (!is_string($id) || !is_array($keys) || $keys===[]) continue;
        $contract=$name==='contractNumber';
        // An unavailable cache leaves the submitted contract fields available as manual input.
        if ($contract && !workspace_ezz_contract_cache_available()) continue;
        $options=$contract ? workspace_ezz_onec_contract_choices($table,$trip,$initial,
            $sources['stamp']['contractParties']['shipperKpp'],$identities) : $sources['containerPlaces'];
        $option=array_column($options,null,'id')[$id]??null;
        $valid=$option && ($contract
            ? ($payload['shipperInn']===$initial['shipperInn'] && $payload['carrierInn']===$initial['carrierInn']
                && $payload['shipperBox']===$initial['shipperBox']
                && workspace_ezz_contract_covers($option,$payload['date']))
            : ($payload['cargoPlaces']==='1' && $payload['cargoPackaging']==='CN'));
        $matched=[];
        if ($valid) {
            foreach ($keys as $key) {
                if (is_string($key) && isset($option['fields'][$key]) && ($payload[$key]??null)===$option['fields'][$key]) {
                    $matched[]=$key;
                }
            }
        }
        if (!$valid || count($matched)!==count($keys)) {
            $errors[$name]=$contract ? 'Сверьте договор с датой заявки и сторонами перевозки.'
                : 'Сверьте габариты с типом контейнера и количеством мест.';
            continue;
        }
        $selected[$name]=['id'=>$id,'keys'=>array_values(array_unique($matched))];
        if ($contract && ($choice['chosen']??false)===true && workspace_role_matrix_can('catalog.contracts')
            && !array_diff(WORKSPACE_EZZ_CARRIER_CONTRACT,$matched)) {
            $remember=$identities[$id]??null;
        }
    }
    return [$selected,$errors];
}
