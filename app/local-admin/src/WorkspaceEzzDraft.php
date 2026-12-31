<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceEzzSources.php';
require_once __DIR__.'/WorkspaceEzzParties.php';
require_once __DIR__.'/WorkspaceEzzLoadingOwner.php';

const WORKSPACE_EZZ_SOURCE_GROUPS=[
    'carrier'=>'«Основное» → S «Перевозчик» и карточка перевозчика',
    'loading'=>'«Основное» → E «Постановка» и карточка терминала',
    'loadingOwner'=>'Справочник «Терминалы» и DaData',
    'unloading'=>'«Основное» → K «Выгрузка»',
    'planDate'=>'«Основное» → C «Слот», F «Дата» и G «Время»',
    'container'=>'«Основное» → H «Номер ктк» и I «Тип»',
    'containerCatalog'=>'Справочник «Типы контейнеров»',
    'cargo'=>'«Основное» → J «Вес (брутто)», AI «Вес груза (нетто)», AJ «Места», AK «Характеристики» и I «Тип»',
    'shipper'=>'Настройки организации-отправителя',
    'vehicle'=>'Требования к автомобилю и перевозке по умолчанию',
    'dispatch'=>'«Основное» → O «Машина» и P «Водитель»',
];
const WORKSPACE_EZZ_CARRIER_FIELDS=['carrierName','carrierInn','carrierBox','recipientParticipant','carrierPhone'];
const WORKSPACE_EZZ_SHIPPER_FIELDS=['creator','shipperName','shipperInn','shipperBox','senderParticipant','shipperPhone'];
const WORKSPACE_EZZ_CARRIER_CONTRACT=['contractName','contractNumber','contractDate'];
const WORKSPACE_EZZ_NUMBER_LENGTH=1000;
const WORKSPACE_EZZ_PLACE_DIMENSIONS=['cargoLength','cargoWidth','cargoHeight'];
const WORKSPACE_EZZ_POINT_FIELDS=['address','owner','ownerInn','time'];
const WORKSPACE_EZZ_CARGO_FIELDS=['cargoName','cargoPlaces','cargoGross','cargoNet','cargoPackaging'];

function workspace_ezz_unprepared_trips(array $trips,array $documents): array {
    return array_filter($trips,static fn(array $trip): bool=>
        !array_key_exists((int)$trip['id'],$documents) && workspace_ezz_restriction_code($trip)==='');
}

function workspace_ezz_grid_carrier_sources(array $table,array $trips): array {
    $links=vitrine_catalog_links($table);
    if (!$trips || !isset($links['S']) || !workspace_can('catalog',(string)$links['S']['id'],'view',$table['id'])) return [];
    $carrierIds=array_values(array_unique(array_map('intval',array_column($trips,'carrier_id'))));
    $keys=['ezz_carrier_boxes',WORKSPACE_EZZ_VERIFIED_CARRIER_BOXES];
    foreach ($carrierIds as $id) array_push($keys,'carrier_details_'.$id,'carrier_fleet_'.$id);
    $marks=implode(',',array_fill(0,count($keys),'?'));
    $metadata=[];
    foreach (wquery('SELECT `key`,value FROM workspace_meta WHERE `key` IN ('.$marks.')',$keys) as $row) {
        $values=json_decode((string)$row['value'],true);
        if (is_array($values)) $metadata[$row['key']]=$values;
    }
    $cache=['boxes'=>$metadata['ezz_carrier_boxes']??[],
        'verifiedBoxes'=>$metadata[WORKSPACE_EZZ_VERIFIED_CARRIER_BOXES]??[]];
    foreach ($carrierIds as $id) {
        $cache['carrier'][$id]=workspace_carrier_details($metadata['carrier_details_'.$id]??[]);
        $cache['fleet'][$id]=$metadata['carrier_fleet_'.$id]??[];
    }
    return $cache;
}

function workspace_ezz_document_date(): string {
    return (new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
}

function workspace_ezz_grid_sources_cache(array $table,array $trips,array $documents): array {
    $eligible=workspace_ezz_unprepared_trips($trips,$documents);
    if (!$eligible) return [];
    $sender=workspace_ezz_sender();
    $cache=['sender'=>$sender]+workspace_ezz_grid_carrier_sources($table,$eligible);
    $links=vitrine_catalog_links($table);
    if (isset($links['E']) && workspace_can('catalog',(string)$links['E']['id'],'view',$table['id'])) {
        $cache['terminalDirectory']=workspace_terminal_directory_details((int)$links['E']['id']);
    }

    $participants=[];
    $senderParticipant=(string)($sender['participantId']??'');
    foreach ($cache['carrier']??[] as $id=>$carrier) {
        $box=workspace_ezz_configured_carrier_box($cache['boxes'][$id]??null,$cache['verifiedBoxes'][$id]??null,$carrier);
        if ($carrier['edoId']!=='' && ($senderParticipant==='' || $box==='')) {
            $participants[strtolower($carrier['edoId'])]=true;
        }
    }
    $senderBox=workspace_ezz_archive_guid($sender['boxId']??null);
    if ($senderBox!==null && (string)($sender['inn']??'')!=='' && ($participants || $senderParticipant==='')) {
        $cache['gridTitles']=workspace_ezz_mirror_titles_for_grid($senderBox,array_keys($participants),$senderParticipant==='');
    }
    $cache['archiveCarriers']=array_intersect_key(workspace_ezz_archive_sources()['carriers']??[], $cache['carrier']??[]);
    $cache['archiveDocuments']=workspace_ezz_archive_carrier_documents($cache['archiveCarriers']);
    $cache['contracts']=workspace_ezz_grid_contracts($sender,$cache['carrier']??[],workspace_ezz_document_date());
    return $cache;
}

function workspace_ezz_source_snapshot(array $table,array $trip,?array $row=null,?array &$sourcesCache=null,
    bool $readinessOnly=false): array {
    $row??=vitrine_data([(int)$trip['row_num']],false,table:$table,includeViewOptions:false,ezzOnly:true)['rows'][0]??[];
    // The grid reuses directory reads within its batch. Card and save calls take a fresh snapshot.
    $sourcesCache??=[];
    $visible=array_fill_keys(array_filter(WORKSPACE_EZZ_COLUMNS,
        static fn(string $field): bool=>workspace_can('field',$field,'view',$table['id'])),true);
    $unloadCatalog=vitrine_catalog_links($table)['K']['id']??null;
    $canReadUnload=isset($visible['K']) && $unloadCatalog && workspace_can('catalog',(string)$unloadCatalog,'view',$table['id']);
    if (!$canReadUnload) unset($visible['K']);
    $values=$row['values']=array_intersect_key($row['values']??[],$visible);
    $references=$row['references']=array_intersect_key($row['references']??[],$visible);
    $selection=$canReadUnload ? ($trip['values']['tripUnloadPoints']??[]) : [];
    $details=$canReadUnload ? ($row['tripUnload']['details']??[]) : [];
    if (!$details && !$selection) {
        $match=workspace_ezz_single_unload($table,$row,$sourcesCache);
        if ($match) {
            $details=[['address'=>$match['address'],'redirected'=>false]];
            $selection=[['pointId'=>$match['id']]];
        }
    }
    $sender=$sourcesCache['sender']??=workspace_ezz_sender();
    $shipperKpp=strlen((string)($sender['inn']??''))===10 ? trim((string)($sender['kpp']??'')) : '';
    $data=workspace_ezz_initial_fields($table,$trip,$row,$details,$sender,$sourcesCache);
    $grossDefault='';
    if ($data['cargoGross']==='' && isset($visible['J'],$visible['AI'])) {
        $grossDefault=workspace_trip_gross_when_missing((string)($values['AI']??''),(string)($values['J']??''));
        if ($grossDefault!=='') $data['cargoGross']=$grossDefault;
    }
    $calculatedNet=null;
    if ($data['cargoNet']==='' && isset($visible['I'],$visible['J'],$visible['AI'])) {
        $calculatedNet=workspace_trip_calculated_net((string)($values['I']??''),(string)($values['J']??''),(string)($values['AI']??''));
        if ($calculatedNet!==null) $data['cargoNet']=$calculatedNet['kg'];
    }
    $containerType=trim((string)($values['I']??''));
    $containerKey=$containerType.':'.(int)($references['I']['id']??0);
    $containerDimensions=$sourcesCache['dimensions'][$containerKey]??=workspace_ezz_trip_container_dimensions($table,$row);
    $placeDefaults=workspace_ezz_default_place_dimensions($containerType,$containerDimensions);
    $data=array_replace($data,$placeDefaults);
    $carrierIdentity=[$trip['carrier_id'],$values['S']??null];
    $carrierId=(int)$trip['carrier_id'];
    $carrierDetails=$sourcesCache['carrier'][$carrierId]??[];
    $carrierKpp=$data['carrierInn']==='' ? '' : $carrierDetails['kpp'];
    $configuredBox=$sourcesCache['boxes'][$carrierId]??null;
    $carrierBoxVerified=$data['carrierBox']!=='' && (!is_string($configuredBox) || $configuredBox==='');
    $contractParties=['carrier'=>(int)$trip['carrier_id'],'carrierInn'=>$data['carrierInn'],
        'carrierKpp'=>$carrierKpp,'shipperInn'=>$data['shipperInn'],'shipperKpp'=>$shipperKpp];
    $nativeCarrier=[...$carrierIdentity,array_intersect_key($data,array_fill_keys(WORKSPACE_EZZ_CARRIER_FIELDS,true))];
    [$partyFields,$notes]=$sourcesCache['partyFields'][$carrierId]??=workspace_ezz_party_defaults($carrierId,$data,$sourcesCache);
    $data=array_replace($data,$partyFields);
    $archiveCarrierFields=array_keys($notes);
    if ($calculatedNet!==null) $notes['cargoNet']='Из веса J вычтена масса тары '.$calculatedNet['tare'].' кг.';
    if ($grossDefault!=='') $notes['cargoGross']='Вес из столбца J «Вес (брутто)», при пустом брутто груза в AI.';
    $vehicleDefaults=workspace_ezz_vehicle_defaults();
    $data+=$vehicleDefaults;
    if ($readinessOnly) {
        $contract=$sourcesCache['contracts'][$carrierId]??null;
        if ($contract!==null && workspace_ezz_contract_covers($contract,$data['date'])) $data+=$contract['fields'];
        return ['data'=>$data];
    }
    $containerPlaces=isset($visible['AJ']) ? workspace_ezz_container_place_choices(vitrine_container_input((string)($values['H']??'')),
        $containerType,trim((string)($values['AJ']??'')),$containerDimensions) : [];
    if ($containerType==='40') $notes['cargoLength']='Габариты высокого 40-футового контейнера (High Cube) по умолчанию.';
    if ($data['points'][0]['owner']!=='') {
        $notes['points.0.owner']=isset($sourcesCache['loadingTerminals'][$references['E']['id']]['owner'])
            ? 'Владелец из справочника «Терминалы».'
            : 'Полное наименование DaData по ИНН из справочника «Терминалы».';
    }
    $fromFields=static fn(array $keys): array=>array_intersect_key($data,array_fill_keys($keys,true));
    $groups=[
        'carrier'=>[...$carrierIdentity,$fromFields(WORKSPACE_EZZ_CARRIER_FIELDS)],
        'loading'=>[$references['E']['id']??null,$values['E']??null,$data['supplyAddress']],
        'loadingOwner'=>[$data['points'][0]['ownerInn'],$data['points'][0]['owner']],
        'unloading'=>[$references['K']['id']??null,$values['K']??null,
            $selection,$details],
        'planDate'=>[$values['F']??null,$trip['values']['F']??null,$values['C']??null,$values['G']??null],
        'container'=>[$values['H']??null,$trip['values']['H']??null,$values['I']??null],
        'containerCatalog'=>$containerDimensions,
        'cargo'=>$fromFields(WORKSPACE_EZZ_CARGO_FIELDS),
        'shipper'=>$fromFields(WORKSPACE_EZZ_SHIPPER_FIELDS),
        'vehicle'=>$vehicleDefaults,
        'dispatch'=>workspace_ezz_trip_dispatch($trip),
    ];
    if ($shipperKpp!=='') $groups['shipper']['shipperKpp']=$shipperKpp;
    if ($carrierKpp!=='') {
        $groups['carrier'][]=$carrierKpp;
        $nativeCarrier[]=$carrierKpp;
    }
    $digest=static fn(array $group): string=>hash('sha256',wjson([(int)$trip['id'],$group]));
    $revision=array_map($digest,$groups);
    $points=[$revision['loading']];
    foreach ($details as $index=>$point) {
        $identity=count($selection)===count($details) ? ($selection[$index]['pointId']??null) : null;
        $points[]=hash('sha256',wjson([$identity??$revision['unloading'],$point]));
    }
    if (!$details) $points[]=null;
    $cargo=array_map(static fn(string $value): string=>hash('sha256',$value),$groups['cargo']);
    $carrierFields=array_map(static fn(string $value): string=>hash('sha256',$value),$groups['carrier'][2]);
    return ['data'=>$data,'stamp'=>['revision'=>$revision,'carrier'=>(int)$trip['carrier_id'],'points'=>$points,'cargo'=>$cargo,
        'dispatch'=>$groups['dispatch'],
        'carrierFields'=>$carrierFields,'shipperFields'=>$groups['shipper'],'nativeCarrierRevision'=>$digest($nativeCarrier),
        'archiveCarrierFields'=>$archiveCarrierFields,
        'planDefaults'=>$fromFields(['number','supplyTime']),
        'vehicleDefaults'=>$vehicleDefaults,'placeDefaults'=>$placeDefaults,
        'contractParties'=>$contractParties,'containerProfiles'=>array_column($containerPlaces,'fields','id')],
        'containerPlaces'=>$containerPlaces,'notes'=>$notes,
        'carrierNameLookup'=>isset($visible['S']) && $data['carrierInn']!=='' && workspace_carrier_official_name(
            $sourcesCache['carrier'][$carrierId]??[],$sourcesCache['fleet'][$carrierId]??[])==='',
        'carrierBoxLookup'=>isset($visible['S']) && workspace_ezz_carrier_box_lookup_available(
            $data,$carrierDetails),
        'carrierBoxVerified'=>$carrierBoxVerified,
        'context'=>['slot'=>(string)($values['C']??''),'time'=>(string)($values['G']??''),
            'containerType'=>(string)($values['I']??'')]];
}

function workspace_ezz_verified_box_error(array $data,array $sources): ?string {
    if (!$sources['carrierBoxVerified']) return null;
    $initial=$sources['data'];
    $differentParticipant=$data['recipientParticipant']!==''
        && strcasecmp($data['recipientParticipant'],$initial['recipientParticipant'])!==0;
    return workspace_ezz_archive_guid($data['carrierBox'])===$initial['carrierBox']
        && ($data['carrierInn']!==$initial['carrierInn'] || $differentParticipant)
        ? 'Этот ящик найден по другим реквизитам. Проверьте ящик перевозчика.' : null;
}

function workspace_ezz_party_defaults(int $carrierId,array $data,array &$sourcesCache): array {
    $fields=$notes=[];
    $mirrorFields=workspace_ezz_mirror_parties($data,$sourcesCache['gridTitles']??null);
    foreach (['carrierBox','senderParticipant'] as $key) {
        $value=$mirrorFields[$key]??null;
        if ($value===null || $data[$key]!=='') continue;
        $fields[$key]=$value;
        if ($key==='carrierBox') $notes[$key]='Ящик из архивной ЭЗЗ. Сверьте его перед сохранением.';
    }
    $party=array_replace($data,$fields);
    if ($party['carrierInn']!=='' && ($party['carrierBox']==='' || $party['carrierName']==='' || $party['recipientParticipant']==='')) {
        $archiveCarriers=$sourcesCache['archiveCarriers']??=workspace_ezz_archive_sources()['carriers']??[];
        $carrierKpp=(string)($sourcesCache['carrier'][$carrierId]['kpp']??'');
        foreach (workspace_ezz_archive_carrier($carrierId,$party,$archiveCarriers,$sourcesCache['archiveDocuments']??null,$carrierKpp) as $key=>$value) {
            if ($party[$key]!=='' || array_key_exists($key,$mirrorFields)) continue;
            if ($key==='carrierBox' && ($mirrorFields['unconfirmedCarrierBox']??$value)!==$value) continue;
            $fields[$key]=$value;
            if ($key==='carrierBox') $notes[$key]='Ящик из архивной ЭЗЗ. Сверьте его перед сохранением.';
            if ($key==='recipientParticipant') $notes[$key]='Идентификатор ЭДО подтверждён подписанными Т1 из локального архива.';
            if ($key==='carrierName') $notes[$key]='Юридическое наименование из Т1 с таким же ИНН.';
        }
    }
    return [$fields,$notes];
}

function workspace_ezz_single_unload(array $table,array $row,array &$sourcesCache): ?array {
    $links=vitrine_catalog_links($table);
    $catalog=$links['K']['id']??null;
    $address=workspace_ezz_source_text((string)($row['values']['K']??''));
    if (!$catalog || $address===''
        || !workspace_can('catalog',(string)$catalog,'view',$table['id'])) return null;
    $reference=$row['references']['K']??null;
    if (($reference['catalogId']??null)===$catalog) return ['address'=>$address,'id'=>$reference['id']];
    $client=$row['references']['B']??null;
    $clientCatalog=$links['B']['id']??null;
    if ($reference || !$clientCatalog || ($client['catalogId']??null)!==$clientCatalog
        || !workspace_can('catalog',(string)$clientCatalog,'view',$table['id'])) return null;
    $name=vitrine_catalog_key($address);
    $clientId=(int)$client['id'];
    $points=$sourcesCache['unloads'][$clientId]??=workspace_unload_points($catalog,$clientId);
    $matches=array_filter($points,static fn(array $point): bool=>
        $point['active'] && !$point['review_required'] && vitrine_catalog_key($point['address'])===$name);
    return count($matches)===1 ? reset($matches) : null;
}

function workspace_ezz_source_text(string $value): string {
    return trim(preg_replace('/\h*(?:\R|\t)+\h*/u',' ',$value)??$value);
}

function workspace_ezz_source_changes(mixed $submitted,array $current): array {
    $changes=[];
    foreach ($current as $key=>$revision) {
        if (in_array($key,['vehicle','containerCatalog','loadingOwner','dispatch'],true) && is_array($submitted) && !array_key_exists($key,$submitted)) continue;
        if (!is_array($submitted) || ($submitted[$key]??null)!==$revision) {
            $changes[$key]=WORKSPACE_EZZ_SOURCE_GROUPS[$key];
        }
    }
    return $changes;
}

function workspace_ezz_saved_source_changes(array $saved,array $stamp): array {
    $previous=$saved['source']??null;
    $changes=workspace_ezz_source_changes($previous['revision']??null,$stamp['revision']);
    $selection=$previous['selections']['cargoLength']??null;
    if ($selection && !isset($previous['revision']['containerCatalog'])) {
        $profile=$stamp['containerProfiles'][$selection['id']]??[];
        foreach (array_intersect(WORKSPACE_EZZ_PLACE_DIMENSIONS,$selection['keys']) as $key) {
            if (($saved['data'][$key]??null)===($profile[$key]??null)) continue;
            $changes['containerCatalog']=WORKSPACE_EZZ_SOURCE_GROUPS['containerCatalog'];
            break;
        }
    }
    return $changes;
}

function workspace_ezz_check_source_revision(array $changes): void {
    if ($changes) {
        throw new ApiError('ezz_sources_changed','Данные рейса изменились. Сверьте изменения перед сохранением.',
            409,['sourceChanges'=>$changes]);
    }
}

function workspace_ezz_version(?string $json): ?array {
    if ($json===null) return null;
    $value=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
    if (isset($value['data'],$value['source'])) return $value;
    $stamp=$value['_ezzSource']??null;
    unset($value['_ezzSource']);
    return ['data'=>$value,'source'=>$stamp];
}

function workspace_ezz_version_json(array $version): string {
    return wjson($version['data']+['_ezzSource'=>$version['source']]);
}

function workspace_ezz_same_version(?array $current,array $wanted): bool {
    $revision=$current['source']['revision']??null;
    return $current!==null && is_array($revision) && $revision==($wanted['source']['revision']??null)
        && workspace_ezz_clean_fields($current['data'],count($current['data']['points']))===$wanted['data'];
}

function workspace_ezz_review_token(array $document,?array $previous,array $stamp): string {
    // The form must explicitly accept this particular comparison before posting a new draft version.
    return hash('sha256',wjson([(int)$document['record_id'],(int)$document['revision'],$previous,$stamp]));
}

function workspace_ezz_review_errors(array $payload,array $saved,array $sources,array $changes,mixed $confirmed): array {
    $accepted=is_array($confirmed) ? array_fill_keys(array_filter($confirmed,'is_string'),true) : [];
    $old=$saved['data'];
    $current=$sources['stamp'];
    $previous=$saved['source'];
    $errors=[];
    $rejectOld=static function (string $key,array $values,string $value,string $expected='') use (&$errors,$accepted): void {
        if ($value!=='' && $value!==$expected && in_array($value,$values,true) && !isset($accepted[$key])) {
            $errors[$key]='Здесь остались прежние данные. Сверьте и введите значение заново.';
        }
    };
    if (isset($changes['carrier'])) {
        $keys=WORKSPACE_EZZ_CARRIER_FIELDS;
        if (($previous['carrier']??null)!==($current['carrier']??null)) {
            $keys=WORKSPACE_EZZ_CARRIER_FIELDS;
        } elseif (isset($previous['carrierFields'])) {
            $keys=array_filter($keys,static fn(string $key): bool=>($previous['carrierFields'][$key]??null)!==($current['carrierFields'][$key]??null));
        } elseif (($previous['revision']['carrier']??null)===$current['nativeCarrierRevision']) {
            $keys=$current['archiveCarrierFields'];
        }
        foreach ($keys as $key) $rejectOld($key,[$old[$key]??''],$payload[$key]??'',$sources['data'][$key]??'');
    }
    $contractChanged=isset($previous['contractParties'])
        ? $previous['contractParties']!=($current['contractParties']??null)
        : (($previous['carrier']??null)!==($current['carrier']??null)
            || (($previous['carrierFields']['carrierInn']??null)!==($current['carrierFields']['carrierInn']??null) && isset($changes['carrier']))
            || (isset($changes['shipper']) && ($old['shipperInn']??'')!==($sources['data']['shipperInn']??'')));
    if ($contractChanged) {
        foreach (WORKSPACE_EZZ_CARRIER_CONTRACT as $key) $rejectOld($key,[$old[$key]??''],$payload[$key]??'');
    }
    if (isset($changes['cargo'])) {
        foreach (WORKSPACE_EZZ_CARGO_FIELDS as $key) {
            if (($previous['cargo'][$key]??null)===($current['cargo'][$key]??null)) continue;
            $rejectOld($key,[$old[$key]??''],$payload[$key]??'',$sources['data'][$key]??'');
        }
    }
    $placesChanged=isset($changes['cargo'])
        && ($previous['cargo']['cargoPlaces']??null)!==($current['cargo']['cargoPlaces']??null);
    if (isset($changes['container']) || isset($changes['containerCatalog']) || $placesChanged) {
        $keys=$previous['selections']['cargoLength']['keys']??[];
        $previousDefaults=$previous['placeDefaults']??[];
        foreach ($previousDefaults as $key=>$value) {
            if (in_array($key,WORKSPACE_EZZ_PLACE_DIMENSIONS,true) && ($old[$key]??null)===$value) {
                $rejectOld($key,[$value],$payload[$key]??'',$sources['data'][$key]??'');
            }
        }
        if ($keys===[] && !$previousDefaults) {
            foreach ($previous['containerProfiles']??[] as $profile) {
                if (array_diff_assoc($profile,array_intersect_key($old,$profile))) continue;
                $keys=WORKSPACE_EZZ_PLACE_DIMENSIONS;
                break;
            }
        }
        foreach (array_intersect(WORKSPACE_EZZ_PLACE_DIMENSIONS,$keys) as $key) {
            $expected=($sources['context']['containerType']??null)==='40' ? ($sources['data'][$key]??'') : '';
            $rejectOld($key,[$old[$key]],$payload[$key]??'',$expected);
        }
    }
    if (isset($changes['shipper'])) {
        $shipperIdentityChanged=isset($previous['shipperFields'])
            ? ($previous['shipperFields']['shipperInn']??null)!==($current['shipperFields']['shipperInn']??null)
            : ($old['shipperInn']??'')!=='' && $old['shipperInn']!==($sources['data']['shipperInn']??'');
        foreach (array_diff(WORKSPACE_EZZ_SHIPPER_FIELDS,['shipperBox']) as $key) {
            $formerValue=$previous['shipperFields'][$key]??null;
            if (!$shipperIdentityChanged && ($formerValue===null || ($old[$key]??'')!==$formerValue
                || $formerValue===($current['shipperFields'][$key]??null))) continue;
            $rejectOld($key,[$old[$key]??''],$payload[$key]??'',$sources['data'][$key]??'');
        }
    }
    if (isset($changes['vehicle'])) {
        foreach ($previous['vehicleDefaults']??[] as $key=>$default) {
            if (($old[$key]??'')!==$default) continue;
            $rejectOld($key,[$default],$payload[$key]??'',$sources['data'][$key]??'');
        }
    }
    if (isset($changes['loading'])) {
        $rejectOld('supplyAddress',[$old['supplyAddress']??''],$payload['supplyAddress'],$sources['data']['supplyAddress']);
        $rejectOld('supplyTime',[$old['supplyTime']??''],$payload['supplyTime'],$sources['data']['supplyTime']);
        foreach (WORKSPACE_EZZ_POINT_FIELDS as $key) {
            $rejectOld('points.0.'.$key,[$old['points'][0][$key]??''],$payload['points'][0][$key]??'',
                $sources['data']['points'][0][$key]??'');
        }
    }
    if (isset($changes['loadingOwner'])) {
        foreach (['owner','ownerInn'] as $key) {
            $rejectOld('points.0.'.$key,[$old['points'][0][$key]??''],$payload['points'][0][$key]??'',
                $sources['data']['points'][0][$key]??'');
        }
    }
    foreach (['container'=>'number','planDate'=>'supplyTime'] as $group=>$key) {
        $formerlyDefault=$previous['planDefaults'][$key]??null;
        if (isset($changes[$group]) && $formerlyDefault!==null && ($old[$key]??'')===$formerlyDefault) {
            $rejectOld($key,[$formerlyDefault],$payload[$key]??'',$sources['data'][$key]);
            if ($key==='supplyTime' && ($old['points'][0]['time']??'')===$formerlyDefault) {
                $rejectOld('points.0.time',[$formerlyDefault],$payload['points'][0]['time']??'',$sources['data']['points'][0]['time']);
            }
        }
    }
    if (isset($changes['unloading'])) {
        $removed=[];
        foreach (array_slice($old['points'],1,null,true) as $index=>$point) {
            $signature=$previous['points'][$index]??null;
            if ($signature===null || !in_array($signature,$current['points'],true)) $removed[]=$point;
        }
        foreach (array_slice($payload['points'],1,null,true) as $index=>$point) {
            $signature=$current['points'][$index]??null;
            if ($signature!==null && in_array($signature,$previous['points']??[],true)) continue;
            foreach (WORKSPACE_EZZ_POINT_FIELDS as $key) {
                $rejectOld('points.'.$index.'.'.$key,array_column($removed,$key),$point[$key]??'',
                    $sources['data']['points'][$index][$key]??'');
            }
        }
    }
    return $errors;
}

function workspace_ezz_initial_fields(array $table,array $trip,array $row,array $details,array $settings,array &$sourcesCache): array {
    $links=vitrine_catalog_links($table);
    $carrierId=(int)($trip['carrier_id']??0);
    $carrierVisible=$carrierId && isset($links['S']) && workspace_can('catalog',(string)$links['S']['id'],'view',$table['id']);
    $carrier=$carrierVisible ? ($sourcesCache['carrier'][$carrierId]??=workspace_carrier_entry_details($carrierId)) : [];
    $fleet=$carrierVisible ? ($sourcesCache['fleet'][$carrierId]??=workspace_client_catalog_metadata('carrier_fleet_'.$carrierId)) : [];
    $boxes=$carrierVisible ? ($sourcesCache['boxes']??=workspace_client_catalog_metadata('ezz_carrier_boxes')) : [];
    $verifiedBoxes=$carrierVisible ? ($sourcesCache['verifiedBoxes']??=workspace_client_catalog_metadata(WORKSPACE_EZZ_VERIFIED_CARRIER_BOXES)) : [];
    $carrierInn=(string)($carrier['B']??'');
    $carrierName=workspace_carrier_official_name($carrier,$fleet);
    if ($carrierVisible && $carrierName==='') {
        $carrierName=$sourcesCache['dadataNames'][$carrierInn]??=workspace_ezz_dadata_carrier_name(
            $carrierInn,false,verifiedIdentity:true);
    }
    $terminal=workspace_ezz_loading_owner($table,$row,$sourcesCache);
    $terminalAddress=$terminal['address'];
    $values=$row['values']??[];
    $weights=(string)($values['AI']??'');
    $places=trim((string)($values['AJ']??''));
    if (preg_match('/^([1-9])[ \x{00A0}\x{202F}]([0-9]{3})$/uD',$places,$grouped)) {
        $places=$grouped[1].$grouped[2];
    }
    $type=trim((string)($values['I']??''));
    $container=vitrine_container_input((string)($values['H']??''));
    $slotStart=workspace_ezz_slot_start((string)($values['C']??''));
    $fields=['number'=>$container ? $container.'_00001' : '',
        'date'=>workspace_ezz_document_date(),
        'creator'=>(string)($settings['legalName']??''),
        'shipperName'=>(string)($settings['legalName']??''),'shipperInn'=>(string)($settings['inn']??''),
        'shipperBox'=>(string)($settings['boxId']??''),'carrierName'=>$carrierName,
        'carrierInn'=>$carrierInn,
        'carrierBox'=>workspace_ezz_configured_carrier_box($boxes[$carrierId]??null,$verifiedBoxes[$carrierId]??null,$carrier),
        'shipperPhone'=>trim((string)($settings['phone']??'')),
        'carrierPhone'=>WORKSPACE_EZZ_CARRIER_PHONE_NOT_SPECIFIED,
        'senderParticipant'=>(string)($settings['participantId']??''),
        'recipientParticipant'=>(string)($carrier['edoId']??''),
        'supplyAddress'=>$terminalAddress,'supplyTime'=>$slotStart,
        'cargoName'=>workspace_ezz_source_text((string)($values['AK']??'')),
        'cargoPlaces'=>preg_match('/^[0-9]{1,4}$/D',$places) && (int)$places>0 ? $places : '',
        'cargoGross'=>workspace_trip_actual_gross($weights),'cargoNet'=>workspace_trip_actual_net($weights),
        'cargoPackaging'=>$container && in_array($type,['20','40'],true) ? 'CN' : '',
        'cargoCondition'=>'Новое','points'=>[$terminal+['time'=>$slotStart]]]+WORKSPACE_EZZ_CARGO_DEFAULTS;
    foreach ($details as $point) $fields['points'][]=['address'=>workspace_ezz_source_text($point['address']),'time'=>''];
    if (count($fields['points'])===1) $fields['points'][]=['address'=>'','time'=>''];
    return $fields;
}

function workspace_ezz_net_from_trip(array $table,array $trip): string {
    if (!workspace_can('field','AI','view',$table['id'])) return '';
    $values=$trip['values'];
    $weights=(string)($values['AI']??'');
    $actual=workspace_trip_actual_net($weights);
    if ($actual!=='' || !workspace_can('field','J','view',$table['id']) || !workspace_can('field','I','view',$table['id'])) return $actual;
    return workspace_trip_calculated_net((string)($values['I']??''),(string)($values['J']??''),$weights)['kg']??'';
}

function workspace_ezz_gross_from_trip(array $table,array $trip): string {
    if (!workspace_can('field','AI','view',$table['id'])) return '';
    $values=$trip['values'];
    $weights=(string)($values['AI']??'');
    $actual=workspace_trip_actual_gross($weights);
    if ($actual!=='' || !workspace_can('field','J','view',$table['id'])) return $actual;
    return workspace_trip_gross_when_missing($weights,(string)($values['J']??''));
}

function workspace_ezz_field_definitions(array $data): array {
    static $definitions=[];
    $pointCount=count($data['points']??[]);
    if (isset($definitions[$pointCount])) return $definitions[$pointCount];
    $select=static fn(array $options): array=>['select',120,true,$options];
    $decimal=static fn(int $digits,int $fraction,bool $required=true): array=>
        ['decimal',$digits+1,$required,null,[$digits,$fraction]];
    $blocks=[
        'Контрагенты'=>[
            'creator'=>['Организация, составившая заказ-заявку','text',1000],
            'shipperName'=>['Грузоотправитель','text',1000],
            'shipperInn'=>['ИНН грузоотправителя','inn',12],
            'shipperBox'=>['Ящик грузоотправителя','uuid',36],
            'shipperPhone'=>['Телефон грузоотправителя','phone',40],
            'senderParticipant'=>['Идентификатор ЭДО отправителя','participant',46,false],
            'carrierName'=>['Юридическое наименование перевозчика','text',1000],
            'carrierInn'=>['ИНН перевозчика','inn',12],
            'carrierBox'=>['Ящик перевозчика','uuid',36],
            'carrierPhone'=>['Телефон перевозчика','phone',40],
            'recipientParticipant'=>['Идентификатор ЭДО получателя','participant',46,false],
        ],
        'Заказ-заявка'=>[
            'number'=>['Номер ЭЗЗ','text',WORKSPACE_EZZ_NUMBER_LENGTH],
            'date'=>['Дата составления','date',10],
            'contractName'=>['Название договора перевозки','text',255],
            'contractNumber'=>['Номер договора перевозки','text',255],
            'contractDate'=>['Дата договора перевозки','date',10],
        ],
        'Маршрут и сроки'=>[
            'supplyAddress'=>['Адрес подачи автомобиля','text',1000],
            'supplyTime'=>['Дата и время подачи, МСК','datetime-local',16],
            'deadlines'=>['Сроки перевозки','text',1000,false],
        ],
        'Груз'=>[
            'cargoName'=>['Наименование груза','text',2000],
            'cargoCondition'=>['Состояние груза','text',1000],
            'cargoPackaging'=>['Код вида тары (CN — контейнер)','packaging',2],
            'cargoPlaces'=>['Количество мест','integer',4],
            'cargoGross'=>['Масса брутто груза, кг',...$decimal(17,3)],
            'cargoNet'=>['Масса нетто груза, кг',...$decimal(17,3,false)],
            'cargoVolume'=>['Объём груза, м³',...$decimal(5,2)],
            'cargoLength'=>['Длина грузового места, м',...$decimal(5,3)],
            'cargoWidth'=>['Ширина грузового места, м',...$decimal(5,3)],
            'cargoHeight'=>['Высота грузового места, м',...$decimal(5,3)],
            'weighing'=>['Способ определения массы',...$select([
                '01'=>'Взвешивание по общей массе','02'=>'Взвешивание поосно','03'=>'Расчётная масса груза',
            ])],
            'distribution'=>['Распределение по платформе',...$select(['Possible'=>'Возможно','NotPossible'=>'Невозможно'])],
            'divisibility'=>['Делимость груза',...$select(['Indivisible'=>'Неделимый','Divisible'=>'Делимый'])],
        ],
        'Требования к автомобилю и перевозке'=>[
            'vehicleType'=>['Тип автомобиля','text',1000],
            'vehicleWeight'=>['Грузоподъёмность, т',...$decimal(5,2)],
            'vehicleVolume'=>['Вместимость, м³',...$decimal(5,2)],
            'sanitary'=>['Санитарные требования','text',2000],
            'food'=>['Требования к перевозке пищевых продуктов','text',1000],
            'other'=>['Прочие требования','text',1000,false],
        ],
    ];
    foreach ($data['points']??[] as $index=>$point) {
        $name=$index===0 ? 'Погрузка' : ('Выгрузка '.($index));
        $prefix='points.'.$index.'.';
        $blocks['Маршрут и сроки'][$prefix.'address']=[$name.' · адрес','text',1000];
        if ($index===0) {
            $blocks['Маршрут и сроки'][$prefix.'owner']=[$name.' · владелец инфраструктуры','text',1000];
            $blocks['Маршрут и сроки'][$prefix.'ownerInn']=[$name.' · ИНН владельца','inn',12];
        }
        $blocks['Маршрут и сроки'][$prefix.'time']=[$name.' · дата и время, МСК','datetime-local',16,false];
    }
    $fields=[];
    foreach ($blocks as $section=>$definitions) foreach ($definitions as $key=>$definition) {
        $fields[]=['key'=>$key,'group'=>$section,'label'=>$definition[0],'type'=>$definition[1],
            'max'=>$definition[2],'required'=>$definition[3]??true,'options'=>$definition[4]??null]
            + (isset($definition[5]) ? ['decimalLimits'=>$definition[5]] : []);
    }
    return $definitions[$pointCount]=$fields;
}

function workspace_ezz_clean_fields(mixed $input,int $pointCount): array {
    if (!is_array($input)) throw new ApiError('ezz_fields','Проверьте поля черновика.');
    $data=['points'=>array_fill(0,$pointCount,[])];
    foreach (workspace_ezz_field_definitions($data) as $field) {
        $key=$field['key'];
        $parts=explode('.',$key);
        $value=count($parts)===1 ? ($input[$key]??'') : ($input['points'][(int)$parts[1]][$parts[2]]??'');
        if (!is_string($value)) throw new ApiError('ezz_fields','Проверьте тип значений в черновике.');
        $value=trim($value);
        if (in_array($key,['cargoName','supplyAddress'],true) || (count($parts)===3 && $parts[0]==='points' && $parts[2]==='address')) {
            $value=workspace_ezz_source_text($value);
        }
        if (in_array($field['type'],['integer','decimal'],true)) {
            $value=str_replace(',','.',$value);
            $partsNumber=explode('.',$value,2);
            if (preg_match('/[ \x{00A0}\x{202F}]/u',$partsNumber[0])) {
                $whole=vitrine_compact_input($partsNumber[0],'weight');
                if ($whole!==null && $whole!=='') {
                    $partsNumber[0]=str_replace(' ','',$whole);
                    $value=implode('.',$partsNumber);
                }
            }
        }
        if ($field['type']==='packaging') $value=strtoupper($value);
        if (count($parts)===1) $data[$key]=$value;
        else $data['points'][(int)$parts[1]][$parts[2]]=$value;
    }
    return $data;
}

function workspace_ezz_decimal_valid(string $value,array $limits): bool {
    if (!preg_match('/^(\d+)(?:\.(\d+))?$/D',$value,$parts)) return false;
    [$digits,$scale]=$limits;
    $fraction=rtrim($parts[2]??'','0');
    $significant=ltrim($parts[1].$fraction,'0');
    return $significant!=='' && strlen($fraction)<=$scale && strlen($significant)<=$digits;
}

function workspace_ezz_decimal_compare(string $left,string $right): int {
    [$leftWhole,$leftFraction]=array_pad(explode('.',$left,2),2,'');
    [$rightWhole,$rightFraction]=array_pad(explode('.',$right,2),2,'');
    $leftWhole=ltrim($leftWhole,'0');
    $rightWhole=ltrim($rightWhole,'0');
    return (strlen($leftWhole)<=>strlen($rightWhole)) ?: strcmp($leftWhole,$rightWhole)
        ?: strcmp(rtrim($leftFraction,'0'),rtrim($rightFraction,'0'));
}

function workspace_ezz_validate(array $data): array {
    $errors=[];
    foreach (workspace_ezz_field_definitions($data) as $field) {
        $key=$field['key'];
        $parts=explode('.',$key);
        $value=count($parts)===1 ? ($data[$key]??'') : ($data['points'][(int)$parts[1]][$parts[2]]??'');
        if ($value==='') {
            if ($field['required']) $errors[$key]='Заполните поле.';
            continue;
        }
        if (mb_strlen($value)>$field['max'] || preg_match('/[\x00-\x1F\x7F]/u',$value)) {
            $errors[$key]='Проверьте длину и символы.';
            continue;
        }
        $valid=match($field['type']) {
            'date'=>workspace_ezz_date_valid($value),
            'datetime-local'=>preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d$/D',$value)
                && workspace_ezz_date_valid(substr($value,0,10)),
            'inn'=>preg_match('/^(?:\d{10}|\d{12})$/D',$value),
            'uuid'=>preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$value),
            'participant'=>preg_match('/^[A-Za-z0-9@.\-]{4,46}$/D',$value),
            'phone'=>preg_match('/^\+?[\d ()-]+$/D',$value)
                && preg_match('/^\d{6,17}$/D',preg_replace('/\D/','',$value)),
            'packaging'=>preg_match('/^[A-Z0-9]{2}$/D',$value),
            'integer'=>preg_match('/^\d+$/D',$value) && (float)$value>0,
            'decimal'=>workspace_ezz_decimal_valid($value,$field['decimalLimits']),
            'select'=>isset($field['options'][$value]),
            default=>true,
        };
        if (!$valid && !($key==='carrierPhone' && $value===WORKSPACE_EZZ_CARRIER_PHONE_NOT_SPECIFIED)) {
            $errors[$key]='Проверьте формат значения.';
        }
    }
    if (($data['cargoNet']??'')!=='' && ($data['cargoGross']??'')!=='' && !isset($errors['cargoNet']) && !isset($errors['cargoGross'])
        && workspace_ezz_decimal_compare($data['cargoNet'],$data['cargoGross'])>0) $errors['cargoNet']='Нетто должно быть не больше брутто.';
    if (($data['contractNumber']??'')!=='' && ($data['contractDate']??'')==='') $errors['contractDate']='Укажите дату договора.';
    if (($data['contractDate']??'')!=='' && ($data['contractNumber']??'')==='') $errors['contractNumber']='Укажите номер договора.';
    return $errors;
}

function workspace_ezz_readiness(array $data,?array $errors=null): int {
    $errors??=workspace_ezz_validate($data);
    $total=$filled=0;
    foreach (workspace_ezz_field_definitions($data) as $field) {
        if (!$field['required']) continue;
        $total++;
        if (!isset($errors[$field['key']])) $filled++;
    }
    return min($errors ? 99 : 100,intdiv(100*$filled,$total));
}
