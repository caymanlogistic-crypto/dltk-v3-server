<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceVitrineCatalogLinks.php';
require_once __DIR__.'/WorkspaceTripTransport.php';

const WORKSPACE_ETRN_TRANSPORT_DEFAULTS=[
    'vehicleOwnership'=>'1','vehicleMaxWeight'=>'14','vehicleCapacity'=>'0',
    'trailerOwnership'=>'1','trailerMaxWeight'=>'30','trailerCapacity'=>'67.7',
];

const WORKSPACE_ETRN_FIXED_TRACTOR=['vehicleType'=>'Седельный тягач','vehicleCapacity'=>'0'];
const WORKSPACE_ETRN_SIGNING_TIME_FIELDS=['loadingPlan','loadingArrival','loadingDeparture'];

const WORKSPACE_TRIP_ETRN_FIELDS=[
    'number'=>['Номер ЭТрН','H',true], 'deliveryDate'=>['Дата доставки','F',true],
    'orderNumber'=>['Номер заказа','H',true], 'orderDate'=>['Дата заказа','F',true],
    'consignor'=>['Грузоотправитель','AA',true], 'consignorInn'=>['ИНН грузоотправителя','AA',true],
    'consignorKpp'=>['КПП грузоотправителя','AA',false], 'consignorEdo'=>['ID ЭДО грузоотправителя','AA',true],
    'forwarder'=>['Грузоотправитель принял груз как экспедитор','AC',false],
    'customer'=>['Заказчик','AC',false], 'customerInn'=>['ИНН заказчика','AC',false],
    'customerKpp'=>['КПП заказчика','AC',false], 'customerEdo'=>['ID ЭДО заказчика','AC',false],
    'customerContract'=>['Договор заказчика','AC',false],
    'carrier'=>['Перевозчик','S',true], 'carrierInn'=>['ИНН перевозчика','S',true],
    'carrierKpp'=>['КПП перевозчика','S',false], 'carrierEdo'=>['ID ЭДО перевозчика','S',true],
    'consignee'=>['Грузополучатель','AE',true], 'consigneeInn'=>['ИНН грузополучателя','AE',true],
    'consigneeKpp'=>['КПП грузополучателя','AE',false], 'consigneeEdo'=>['ID ЭДО грузополучателя','AE',true],
    'loadingParty'=>['Лицо, осуществляющее погрузку',null,true],
    'origin'=>['Откуда · адрес погрузки','E',true], 'destination'=>['Куда · адрес доставки','K',true],
    'driver'=>['Водитель','P',true], 'vehicle'=>['Тягач','O',true], 'trailer'=>['Полуприцеп','O',false],
    'loadingPlan'=>['План подачи на выгрузку','G',true],
    'cargoName'=>['Отгрузочное наименование','AK',true], 'cargoPlaces'=>['Мест','AJ',true],
    'containerType'=>['Тип контейнера','I',false],
    'gross'=>['Масса брутто, кг','AI',true], 'net'=>['Масса нетто, кг','AI',false],
    'cargoCondition'=>['Состояние груза',null,true], 'package'=>['Упаковка',null,true],
    'seal'=>['Состояние пломбы',null,true], 'weightMethod'=>['Метод определения массы',null,true],
    'observers'=>['Наблюдатели · ИНН','AG',false],
];

const WORKSPACE_TRIP_ETRN_FIXED_FIELDS=['number','deliveryDate','orderNumber','orderDate','loadingParty','cargoCondition','package','seal','weightMethod','observers','loadingTimezone','containerType','originAddressCode','destinationAddressCode'];

function workspace_trip_etrn_manual_sources(array $sources,array $record,array $route): array {
    $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    if (isset($sources['waybillDate'])) {
        // Keep stamps tied to the trip and compatible with drafts saved before provider enrichment.
        $sources['waybillDate']=$sources['orderNumber']=$sources['orderDate']='';
        foreach (['origin','destination'] as $name) {
            preg_match('/^\s*(\d{6})(?:\D|$)/u',$sources[$name]??'',$postal);
            $sources[$name.'Zip']=$postal[1]??'';
            foreach (['Region','City','Street','Building'] as $part) unset($sources[$name.$part]);
        }
        unset($sources['loadingTimezone'],$sources['loaderMode'],$sources['loaderName'],$sources['loaderInn']);
    }
    $groups=[
        [['AA'],['consignor','consignorInn','consignorKpp','consignorEdo','consignorPhone','signer','signerPosition','directives','redirectPhone']],
        [['AC'],['customer','customerInn','customerKpp','customerContract','customerPhone']],
        [['AC'],['customerEdo']],
        [['AA','AC'],['forwarder']],
        [['S'],['carrier','carrierInn','carrierKpp','carrierEdo','carrierPhone']],
        [['AE','L','tripConsigneeIds'],['consignee','consigneeInn','consigneeKpp','consigneeEdo','consigneePhone']],
        [['E'],['origin','originZip','originRegion','originCity','originStreet','originBuilding','loadingTimezone',
            'loaderMode','loaderName','loaderInn','loaderPhone','loadingOwnerMode','loadingOwnerName','loadingOwnerInn','loadingOwnerPhone','loadingOwnerReason']],
        [['K'],['destination','destinationZip','destinationRegion','destinationCity','destinationStreet','destinationBuilding']],
        [['F','G'],['loadingPlan']],
        [['P','Q'],['driver','driverPhone','driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate']],
        [['O','S'],['vehicle','trailer','vehicleModel','vehicleType','vehicleOwnership','vehicleMaxWeight','vehicleCapacity',
            'trailerModel','trailerType','trailerOwnership','trailerMaxWeight','trailerCapacity']],
        [['F','H'],['number','waybillDate','orderNumber','orderDate']],
        [['E','F','O','P','C'],['loadingArrival','loadingDeparture']],
        [['AI','J'],['gross']], [['AI'],['net']],
        [['J','AI','AJ','AK','I','H'],['loadingPlaces','mark','containerCode']], [['AG'],['observers']],
    ];
    $fingerprints=[];
    $ownerSources=array_intersect_key($sources,array_flip(['loadingOwnerMode','loadingOwnerName','loadingOwnerInn','loadingOwnerPhone']));
    $sources=array_diff_key($sources,$ownerSources);
    foreach ($groups as [$columns,$fields]) {
        $parts=[array_intersect_key($sources,array_fill_keys($fields,true)),
            array_map(static fn(string $column): mixed=>$raw[$column]??null,$columns)];
        if (in_array('K',$columns,true)) $parts[]=$route['deliveries'];
        $fingerprint=hash('sha256',wjson($parts));
        foreach ($fields as $field) $fingerprints[$field]=$fingerprint;
        if ($fields===['loadingArrival','loadingDeparture']) {
            $fingerprints['legacyLoadingFacts']=hash('sha256',wjson([[],$parts[1]]));
        }
        if ($fields===['loadingPlan']) {
            $legacyColumns=array_map(static fn(string $column): mixed=>$raw[$column]??null,['E','K','F','W']);
            $legacyPlan=workspace_trip_etrn_plan(workspace_trip_date_key($raw['F']??''),$raw['W']??'',$sources['destination']??'');
            $legacySlot=workspace_trip_etrn_slot_time(workspace_string($raw['C']??''));
            foreach (['legacyLoadingPlan'=>$legacyPlan,'legacySlotLoadingPlan'=>$legacySlot] as $key=>$value) {
                $fingerprints[$key]=hash('sha256',wjson([['loadingPlan'=>$value],$legacyColumns,$route['deliveries']]));
            }
        }
    }
    if ($ownerSources) {
        $stamp=hash('sha256',wjson([$fingerprints['loadingOwnerMode'],$ownerSources]));
        foreach (['loadingOwnerMode','loadingOwnerName','loadingOwnerInn','loadingOwnerPhone','loadingOwnerReason'] as $field) {
            $fingerprints[$field]=$stamp;
        }
    }
    return $fingerprints;
}

function workspace_trip_etrn_effective_fields(array $sources,array $manualSources,array $saved,array $input,array $edits=[],
    bool $useTransportDefaults=true,bool $fixTractor=true): array {
    $previous=[];
    foreach ($saved as $field=>$value) {
        $stamp=$input['manualSources'][$field]??null;
        $legacyWeight=$stamp===null && in_array($field,['gross','net'],true)
            && ($value!=='' || ($sources[$field]??'')==='');
        $legacyFacts=in_array($field,['loadingArrival','loadingDeparture'],true) && $stamp!==null
            && $stamp===($manualSources['legacyLoadingFacts']??null);
        $legacyPlan=$field==='loadingPlan' && $stamp!==null && in_array($stamp,
            [$manualSources['legacyLoadingPlan']??null,$manualSources['legacySlotLoadingPlan']??null],true);
        if (isset($manualSources[$field]) && $stamp!==$manualSources[$field] && !$legacyWeight && !$legacyFacts && !$legacyPlan) {
            $previous[$field]=$value;
        }
    }
    $before=array_replace($sources,array_diff_key($saved,$previous));
    $values=array_replace($before,$edits);
    $partyFields=[
        'consignor'=>['consignorKpp','consignorEdo','consignorPhone','signer','signerPosition','directives','redirectPhone'],
        'customer'=>['customerKpp','customerEdo','customerContract','customerPhone'],
        'carrier'=>['carrierKpp','carrierEdo','carrierPhone'], 'consignee'=>['consigneeKpp','consigneeEdo','consigneePhone'],
        'loaderName'=>['loaderPhone'], 'loadingOwnerName'=>['loadingOwnerPhone'],
    ];
    $identities=[];
    $requiredConfirmation=[];
    foreach ($partyFields as $party=>$credentials) {
        $role=match($party) {'loaderName'=>'loader', 'loadingOwnerName'=>'loadingOwner', default=>$party};
        $usesLoadingAddress=$role!==$party;
        $inn=$role.'Inn';
        $original=[$sources[$party]??'',$sources[$inn]??''];
        $needsName=isset($manualSources[$party]) && ($input['pairConfirmation'][$party]??null)===$manualSources[$party];
        $needsInn=isset($manualSources[$inn]) && ($input['pairConfirmation'][$inn]??null)===$manualSources[$inn];
        $nameEdited=array_key_exists($party,$edits);
        $innEdited=array_key_exists($inn,$edits);
        $changedName=$nameEdited && $edits[$party]!==($before[$party]??'');
        $changedInn=$innEdited && $edits[$inn]!==($before[$inn]??'');
        $confirmName=!$nameEdited && ($needsName || $changedInn && !$needsInn);
        $confirmInn=!$innEdited && ($needsInn || $changedName && !$needsName);
        foreach ([$party=>$confirmName,$inn=>$confirmInn] as $field=>$confirm) {
            if (!$confirm) continue;
            if (array_key_exists($field,$saved)) $previous[$field]=$saved[$field];
            $values[$field]='';
            $requiredConfirmation[$field]=$manualSources[$field];
        }
        $current=[$values[$party]??'',$values[$inn]??''];
        if (($nameEdited || $innEdited || $needsName || $needsInn || isset($saved[$party]) || isset($saved[$inn]))
            && ($current[0]==='')!==($current[1]==='')) {
            $missingField=$current[0]==='' ? $party : $inn;
            $requiredConfirmation[$missingField]=$manualSources[$missingField];
        }
        if ($usesLoadingAddress) {
            $current[]=$values['origin']??'';
            $original[]=$sources['origin']??'';
        }
        $identity=hash('sha256',wjson($current));
        $kpp=$role.'Kpp';
        $sourceBranch=$sources[$kpp]??'';
        foreach ($credentials as $field) {
            $isEdo=$field===$party.'Edo';
            $needsBranch=$isEdo || $field===$role.'Phone' && !$usesLoadingAddress;
            $branch=$values[$kpp]??'';
            $identities[$field]=$needsBranch ? hash('sha256',wjson([...$current,$branch])) : $identity;
            if (array_key_exists($field,$edits)) continue;
            $savedIdentity=$input['partyIdentities'][$field]??null;
            $legacyBranchMatches=$isEdo && $savedIdentity===$identity && !array_key_exists($kpp,$edits)
                && ($input['fields'][$kpp]??$sourceBranch)===$branch;
            if (array_key_exists($field,$saved) && $savedIdentity!==$identities[$field] && !$legacyBranchMatches) {
                $previous[$field]=$saved[$field];
            }
            if (array_key_exists($field,$previous) || $current!==$original && !array_key_exists($field,$saved)) {
                $values[$field]=$current===$original ? ($sources[$field]??'') : '';
            }
            if ($needsBranch && $branch!==$sourceBranch && (!array_key_exists($field,$saved) || array_key_exists($field,$previous))) {
                $values[$field]='';
            }
        }
    }
    foreach ([
        'origin'=>['originAddressCode','originZip','originRegion','originCity','originStreet','originBuilding','loadingTimezone','loaderMode',
            'loaderName','loaderInn','loadingOwnerMode','loadingOwnerName','loadingOwnerInn','loadingOwnerReason',
            'loadingArrival','loadingDeparture'],
        'destination'=>['destinationAddressCode','destinationZip','destinationRegion','destinationCity','destinationStreet','destinationBuilding'],
        'driver'=>['driverPhone','driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate'],
        'vehicle'=>['vehicleModel','vehicleType','vehicleOwnership','vehicleMaxWeight','vehicleCapacity'],
        'trailer'=>['trailerModel','trailerType','trailerOwnership','trailerMaxWeight','trailerCapacity'],
    ] as $parent=>$fields) {
        $target=$values[$parent]??'';
        $current=($sources[$parent]??'')===$target;
        $identity=hash('sha256',wjson($target));
        foreach ($fields as $field) {
            $identities[$field]=$identity;
            if (array_key_exists($field,$edits)) continue;
            if (array_key_exists($field,$saved) && ($input['partyIdentities'][$field]??null)!==$identity) $previous[$field]=$saved[$field];
            if (array_key_exists($field,$previous) || (!$current && !array_key_exists($field,$saved))) {
                $values[$field]=$current ? ($sources[$field]??'') : '';
            }
        }
    }
    $manual=$edits+array_diff_key($saved,$previous);
    if (array_key_exists('loadingArrival',$values) && !array_key_exists('loadingDeparture',$manual)) {
        $values['loadingDeparture']=$values['loadingArrival'];
    }
    $defaults=$useTransportDefaults ? workspace_trip_etrn_default_transport($values,$manual,
        $input['commonDefaults']??[]) : [];
    if ($useTransportDefaults && $fixTractor) {
        $values=array_replace($values,WORKSPACE_ETRN_FIXED_TRACTOR);
        $previous=array_diff_key($previous,WORKSPACE_ETRN_FIXED_TRACTOR);
        $defaults=array_diff_key($defaults,WORKSPACE_ETRN_FIXED_TRACTOR);
    }
    return [array_replace($values,$defaults),$previous,$identities,$requiredConfirmation,$defaults];
}

function workspace_trip_etrn_default_transport(array $fields,array $manual,array $overrides=[]): array {
    $vehicleType=vitrine_catalog_key($fields['vehicleType']??'');
    $tractor=in_array($vehicleType,['тягач','седельный тягач'],true);
    $trailerType=vitrine_catalog_key($fields['trailerType']??'');
    $vehicleAssigned=workspace_fleet_plate_format($fields['vehicle']??'')!==null;
    $trailerAssigned=workspace_fleet_plate_format($fields['trailer']??'',true)!==null;
    $applicable=[
        'vehicleOwnership'=>$vehicleAssigned,
        'vehicleMaxWeight'=>$vehicleAssigned,
        'vehicleCapacity'=>$vehicleAssigned && $tractor,
        'trailerOwnership'=>$trailerAssigned,
        'trailerMaxWeight'=>$trailerAssigned,
        'trailerCapacity'=>$trailerAssigned && ($trailerType==='' || preg_match('/(?<!\pL)полуприцеп(?!\pL)/u',$trailerType)),
    ];
    return array_filter(array_replace(WORKSPACE_ETRN_TRANSPORT_DEFAULTS,array_intersect_key($overrides,WORKSPACE_ETRN_TRANSPORT_DEFAULTS)),
        static fn(string $name): bool=>
        $applicable[$name] && ($fields[$name]??'')==='' && !array_key_exists($name,$manual),ARRAY_FILTER_USE_KEY);
}

function workspace_trip_etrn_pair_active(string $field,array $values): bool {
    return match ($field) {
        'loaderName','loaderInn'=>($values['loaderMode']??'')==='2',
        'loadingOwnerName','loadingOwnerInn'=>($values['loadingOwnerMode']??'')==='2',
        default=>true,
    };
}

function workspace_trip_etrn_field_message(string $name,string $label): string {
    $hint=match (true) {
        str_ends_with($name,'Kpp')=>'КПП должен содержать 9 цифр.',
        $name==='driverInn'=>'Укажите 12 цифр ИНН водителя.',
        str_ends_with($name,'Inn')=>'Укажите 10 цифр для организации или 12 цифр для ИП.',
        str_ends_with($name,'Edo')=>'Скопируйте полный идентификатор участника ЭДО из карточки контрагента.',
        in_array($name,WORKSPACE_ETRN_SIGNING_TIME_FIELDS,true)=>'Укажите дату и время.',
        str_ends_with($name,'Date')=>'Укажите дату в формате ДД.ММ.ГГГГ.',
        in_array($name,['gross','net'],true)=>'Укажите массу в килограммах. После запятой допустимо до трёх цифр.',
        in_array($name,['cargoPlaces','loadingPlaces'],true)=>'Укажите целое число от 1 до 9999.',
        in_array($name,WORKSPACE_ETRN_PHONE_FIELDS,true)=>'Укажите телефон с кодом страны. Допустимы цифры, пробелы, скобки и дефисы.',
        in_array($name,['driver','signer'],true)=>'Укажите фамилию, имя и отчество, если оно есть.',
        in_array($name,['driverLicenseSeries','driverLicenseNumber'],true)=>'Укажите до 20 символов. Допустимы буквы, цифры, пробелы и дефис.',
        str_ends_with($name,'Zip')=>'Укажите 6 цифр почтового индекса.',
        str_ends_with($name,'Region')=>'Укажите две цифры кода региона.',
        str_ends_with($name,'AddressCode')=>'Выберите адрес из списка и нажмите «Подобрать и проверить».',
        in_array($name,['origin','destination'],true)=>'Укажите адрес одной строкой, без телефонов и контактов.',
        $name==='containerCode'=>'Укажите две заглавные латинские буквы или цифры.',
        $name==='loadingTimezone'=>'Укажите смещение от +02:00 до +12:00 с целым числом часов.',
        in_array($name,['vehicleCapacity','trailerCapacity','vehicleMaxWeight','trailerMaxWeight'],true)
            =>'Допустимо до трёх цифр перед запятой и до двух после неё.',
        default=>'Выберите значение из списка.',
    };
    return 'Проверьте поле «'.$label.'». '.$hint;
}

function workspace_trip_etrn_validate_field(string $name,string $value): string {
    if ($value==='') return $value;
    $valid=match ($name) {
        'deliveryDate','orderDate','waybillDate','driverLicenseDate'=>workspace_trip_move_date_valid($value),
        'loadingPlan','loadingArrival','loadingDeparture'=>workspace_trip_etrn_loading_timestamp($value)!==null,
        'gross','net'=>workspace_trip_etrn_weight_number($value)!==null,
        'cargoPlaces'=>preg_match('/^[1-9]\d{0,6}$/D',$value)===1,
        'consignorInn','carrierInn','consigneeInn','customerInn'=>preg_match('/^(?:\d{10}|\d{12})$/D',$value)===1,
        'consignorKpp','carrierKpp','consigneeKpp','customerKpp'=>preg_match('/^\d{9}$/D',$value)===1,
        'forwarder'=>in_array($value,['Да','Нет'],true),
        default=>true,
    };
    if (!$valid) {
        $label=(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS)[$name][0];
        throw new ApiError('etrn_field',workspace_trip_etrn_field_message($name,$label),422,['field'=>$name]);
    }
    return $value;
}

function workspace_trip_etrn_weight_number(string $value): ?float {
    $formatted=vitrine_grouped_decimal_input($value,3);
    if ($formatted===null || $formatted==='') return null;
    $number=(float)str_replace([' ', ','],['','.'],$formatted);
    [$min,$max]=vitrine_compact_integer_bounds('weight');
    return $number>=$min && $number<=$max ? $number : null;
}

function workspace_trip_etrn_kpp(string $raw): string {
    return preg_match('/(?:^|[^\pL])КПП\s*[:№]?\s*(\d{9})(?!\d)/iu',$raw,$found) ? $found[1] : '';
}

function workspace_trip_etrn_party(string $label,array $profile=[],?string $canonical=null): array {
    [$person,$contract]=array_pad(explode('//',$label,2),2,'');
    $name=$canonical??trim((string)preg_split('/\s+(?:ИНН\b|\d{10}(?!\d)|\d{12}(?!\d))/iu',$person,2)[0]);
    preg_match('/(?<!\d)(\d{12}|\d{10})(?!\d)/',$person,$numbers);
    $labelInn=$numbers[1]??'';
    $inn=($profile['B']??'') ?: $labelInn;
    $labelKpp=$labelInn==='' || $labelInn===$inn ? workspace_trip_etrn_kpp($person) : '';
    return ['name'=>$name,'inn'=>$inn,'kpp'=>($profile['C']??'') ?: $labelKpp,
        'edo'=>$profile['F']??'','contract'=>trim($contract)];
}

function workspace_trip_etrn_local_destination(string $address): bool {
    $address=preg_replace('/^\s*(?:ООО|АО|ПАО|ЗАО|ОАО)\s+(?:«[^»]+»|"[^"]+")\s*/iu','',$address);
    return preg_match('/(?:^|[,;])\s*(?:\d{6}\s*,\s*)?(?:г(?:ород)?\.?\s+москва|москва|московская\s+(?:обл\.?|область)|московская\s+обл\.)\s*(?:[,;]|$)/iu',$address)===1;
}

function workspace_trip_etrn_plan(?string $delivery,mixed $distance,string $destination): string {
    if ($delivery===null || trim($destination)==='' || !is_scalar($distance)) return '';
    $distance=str_replace([" ","\u{00a0}","\u{202f}",","],["","","","."],trim((string)$distance));
    if (!is_numeric($distance) || (float)$distance<0 || (float)$distance>3000) return '';
    $local=workspace_trip_etrn_local_destination($destination);
    $days=$local ? 0 : (int)ceil((float)$distance/1000);
    if ($days===0 && !$local) return '';
    return (new DateTimeImmutable($delivery,new DateTimeZone('Europe/Moscow')))->modify("-$days days")->format('Y-m-d\T00:00');
}

function workspace_trip_etrn_slot_time(string $raw): string {
    $slot=vitrine_slot_input($raw);
    return $slot!==null && str_starts_with($slot,'с ') ? workspace_ezz_slot_start($slot) : '';
}

function workspace_trip_etrn_loading_times(?string $date,string $time,string $slot): array {
    $start=workspace_ezz_slot_start($slot);
    $midnight=$start==='' ? '' : substr($start,0,10).'T00:00';
    $hours=vitrine_time_input($time) ?? vitrine_time_range_input($time);
    return ['loadingPlan'=>$date!==null && $hours ? $date.'T'.substr($hours,0,5) : '',
        'loadingArrival'=>$midnight,'loadingDeparture'=>$midnight];
}

function workspace_trip_etrn_loading_timestamp(string $value): ?string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$value)
        || !workspace_trip_move_date_valid(substr($value,0,10))) return null;
    return strlen($value)===16 ? $value.':00' : $value;
}

function workspace_trip_etrn_signing_time_errors(array $fields): array {
    $errors=$times=[];
    foreach (WORKSPACE_ETRN_SIGNING_TIME_FIELDS as $name) {
        $time=workspace_trip_etrn_loading_timestamp($fields[$name]??'');
        if ($time===null) {
            $label=(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS)[$name][0];
            $errors[$name]='В блоке «Время погрузки» укажите дату и время в поле «'.$label.'».';
            continue;
        }
        $times[$name]=$time;
    }
    if (isset($times['loadingArrival'],$times['loadingDeparture']) && $times['loadingDeparture']<$times['loadingArrival']) {
        $errors['loadingDeparture']='Убытие с погрузки раньше прибытия. Проверьте обе даты и время.';
    }
    return $errors;
}

function workspace_trip_etrn_weights(string $raw): array {
    $clean=vitrine_cargo_weights_input($raw);
    if ($clean===null || $clean==='') return ['', ''];
    $parts=explode(' / ',$clean);
    $numbers=array_map(static fn(string $part): string=>str_replace([' ', ','],['','.'],$part),$parts);
    if (count($numbers)===1) return [$numbers[0],''];
    if ($numbers[0]==='—') return ['', $numbers[1]];
    if ((float)$numbers[0]>(float)$numbers[1]) $numbers=array_reverse($numbers);
    return $numbers;
}

function workspace_trip_etrn_trip_gross(string $raw,string $net): string {
    $formatted=vitrine_grouped_decimal_input($raw,2);
    if ($formatted===null) return '';
    $gross=workspace_trip_etrn_weight_number($formatted);
    if ($gross===null || $gross<(workspace_trip_etrn_weight_number($net)??0)) return '';
    return str_replace([' ', ','],['','.'],$formatted);
}

function workspace_trip_etrn_cargo_places(string $raw): string {
    if (!preg_match('/^([1-9](?:\d{0,6}|\d{0,2}(?:\h\d{3}){1,2}))(?:\h+мест(?:о|а)?)?$/iuD',$raw,$parts)) return '';
    $count=preg_replace('/\h/u','',$parts[1]);
    return strlen($count)<=7 ? $count : '';
}

function workspace_trip_etrn_carrier_operator(int $catalogId,int $carrierId,string $legacy): string {
    $names=workspace_edo_operator_names();
    $source=workspace_client_catalog_metadata('catalog_details_'.$catalogId);
    $column=array_search('Оператор ЭДО',$source['columns']??[],true);
    $labels=[$legacy];
    if ($column!==false) {
        foreach ($source['entries'][$carrierId]??[] as $occurrence) {
            $labels[]=(string)($occurrence['values'][$column]??'');
        }
    }
    $codes=[];
    foreach ($labels as $label) {
        $key=vitrine_catalog_key($label);
        foreach ($names as $code=>$name) {
            if ($key===$code || $key===vitrine_catalog_key($name)) $codes[$code]=true;
        }
    }
    return count($codes)===1 ? strtoupper((string)array_key_first($codes)) : '';
}

function workspace_trip_etrn_driver_reference(int $recordId,?int $reference=null): int {
    $reference??=(int)wquery("SELECT entry_id FROM record_references WHERE record_id=? AND field_key='P'",[$recordId])->fetchColumn();
    return $reference ?: (int)wquery("SELECT o.entry_id FROM fleet_trip_origins o
        WHERE o.record_id=? AND o.field_key='P' AND NOT EXISTS
        (SELECT 1 FROM cell_versions v WHERE v.record_id=o.record_id AND v.field_key='P' AND v.active=TRUE)",[$recordId])->fetchColumn();
}

function workspace_trip_etrn_driver_sources(array $table,int $recordId,int $catalogId,int $reference,
    string $name,string $tripPhone,string $legacyDocuments,?array &$sourceLabels=null,?array &$sourceCatalogs=null): array {
    $sources=['driverPhone'=>workspace_trip_etrn_contact_phone($tripPhone)];
    $sourceLabels['driverPhone']='Q «Телефон» в рейсе';
    $tableId=$table['id'];
    if (!$catalogId || $name==='' || !workspace_can('catalog',(string)$catalogId,'view',$tableId)) return $sources;
    $linked=workspace_trip_etrn_driver_reference($recordId,$reference);
    $reference=$linked ?: (int)(vitrine_find_trip_driver($catalogId,$name)['id']??0);
    $driver=$reference ? wquery("SELECT e.name,p.phone,p.additional_phone FROM catalog_entries e JOIN fleet_driver_profiles p ON p.entry_id=e.id
        WHERE e.id=? AND e.catalog_id=? AND e.active=1 AND NOT EXISTS
        (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))",[$reference,$catalogId])->fetch() : false;
    $matched=$driver && in_array(vitrine_catalog_key($name),[
        vitrine_catalog_key($driver['name']),vitrine_catalog_key($driver['name'].' · №'.$reference),
    ],true);
    if ($matched) {
        $sources['driver']=$driver['name'];
        $sourceCatalogs['driver']='Водители';
        if (($linked || $sources['driverPhone']==='') && workspace_can('field','Q','view',$tableId)) {
            [$primary,$additional]=workspace_fleet_phone_pair($driver['phone'],$driver['additional_phone']);
            $sources['driverPhone']=workspace_trip_etrn_contact_phone(workspace_phone_display($primary))
                ?: workspace_trip_etrn_contact_phone(workspace_phone_display($additional));
            $sourceLabels['driverPhone']='Водители · телефон карточки, выбранной в P «ФИО»';
            $sourceCatalogs['driverPhone']='Водители';
        }
    }
    if (!workspace_fleet_trip_documents_can_view($tableId)) return $sources;
    $documents=$matched ? (workspace_driver_directory_requisites([$reference])[$reference]??[])
        : (!$reference && $legacyDocuments!=='' ? workspace_fleet_legacy_trip_documents($legacyDocuments)['values'] : []);
    $inn=$documents['N']??'';
    if ($matched && preg_match('/^[0-9]{12}$/D',$inn)) $sources['driverInn']=$inn;
    $sources+=workspace_trip_etrn_license_fields($documents['K']??'',$documents['L']??'');
    if ($matched) {
        foreach (array_intersect_key($sources,array_flip(['driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate'])) as $field=>$value) {
            if ($value!=='') $sourceCatalogs[$field]='Водители';
        }
    }
    return $sources;
}

function workspace_trip_etrn_license_fields(string $number,string $issued): array {
    $fields=[];
    if (preg_match('/^\s*([0-9]{2}[\h-]*[0-9]{2})[\h№-]*([0-9]{6})\s*$/uD',$number,$license)
        || preg_match('/^\s*([0-9]{0,2}\h*\p{L}{2})[\h№-]*([0-9]{6,8})\s*$/uD',$number,$license)) {
        $fields['driverLicenseSeries']=preg_replace('/[\h-]+/u','',$license[1]);
        $fields['driverLicenseNumber']=$license[2];
    }
    $date=implode('-',array_reverse(explode('.',$issued)));
    if (workspace_trip_move_date_valid($date)) $fields['driverLicenseDate']=$date;
    return $fields;
}

function workspace_trip_etrn_contact_phone(string $value): string {
    $phone=(workspace_fleet_phone_list($value)??[])[0]??$value;
    return preg_match('/^\+?[0-9 ()-]{7,20}$/D',$phone) ? $phone : '';
}

function workspace_trip_etrn_vehicle_sources(array $table,array $values,array $links,array $fields,int $carrierId,
    ?array &$sourceCatalogs=null): array {
    if ($fields['vehicle']==='') return [];
    $rawVehicle=trim(workspace_string($values['O']??''));
    $carrierCatalog=$links['S']['id']??null;
    $assignedCarrier=$carrierId;
    $brands=[];
    $savedBrands=[];
    $trailerType='';
    if ($carrierCatalog && $fields['carrier']!=='' && workspace_can('catalog',(string)$carrierCatalog,'view',$table['id'])) {
        $carrierName=trim(workspace_string($values['S']??''));
        if (!$carrierId) $carrierId=(int)(vitrine_find_catalog_entry($carrierCatalog,$carrierName)['id']??0);
        if ($carrierId) {
            $assignment=[
                'values'=>['O'=>$rawVehicle,'S'=>$carrierName],
                'tripVehicleBrands'=>$values['tripVehicleBrands']??null,
                'references'=>['S'=>['id'=>$carrierId,'catalogId'=>$carrierCatalog]],
            ];
            $savedBrands=workspace_trip_transport_saved_brands($assignment);
            $brands=workspace_trip_transport_brands($table,$assignment,null);
            $fleet=workspace_trip_transport_options(wjson(workspace_client_catalog_metadata('carrier_fleet_'.$carrierId)));
            $tractorKey=workspace_fleet_plate_key($fields['vehicle']);
            $trailerKey=workspace_fleet_plate_key($fields['trailer']);
            if ($assignedCarrier) {
                if (isset($fleet['tractors'][$tractorKey])) $sourceCatalogs['vehicle']='Транспорт перевозчика';
                if (isset($fleet['trailers'][$trailerKey])) $sourceCatalogs['trailer']='Транспорт перевозчика';
            }
            $brands+=['Марка тягача'=>$fleet['tractors'][$tractorKey]['brand']??'',
                'Марка полуприцепа'=>$fleet['trailers'][$trailerKey]['brand']??''];
            if (isset($fleet['trailers'][$trailerKey])) {
                $trailerType='Полуприцеп';
                $sourceCatalogs['trailerType']='Транспорт перевозчика';
            }
        }
    }
    $model=$brands['Марка тягача']??'';
    $trailer=$brands['Марка полуприцепа']??'';
    if ($model!=='' && empty($savedBrands['Марка тягача'])) $sourceCatalogs['vehicleModel']='Транспорт перевозчика';
    if ($trailer!=='' && empty($savedBrands['Марка полуприцепа'])) $sourceCatalogs['trailerModel']='Транспорт перевозчика';
    $type='';
    $catalog=workspace_fleet_catalog('fleet-vehicles');
    if ($catalog && workspace_can('catalog',(string)$catalog,'view',$table['id'])) {
        $vehicles=wquery("SELECT p.brand,p.vehicle_type FROM fleet_vehicle_profiles p JOIN catalog_entries e ON e.id=p.entry_id
            WHERE e.catalog_id=? AND e.active=1 AND e.normalized=? AND NOT EXISTS
            (SELECT 1 FROM workspace_meta m WHERE m.key=CONCAT('catalog_deleted_client_',e.id))",
            [$catalog,workspace_fleet_plate_key($fields['vehicle'])])->fetchAll();
        if (count($vehicles)===1) {
            $vehicle=$vehicles[0];
            if ($model==='' || $vehicle['brand']==='' || vitrine_catalog_key($model)===vitrine_catalog_key($vehicle['brand'])) {
                $candidate=trim($vehicle['vehicle_type']);
                // Some legacy profiles store container sizes in the vehicle type column.
                if (!preg_match('~^(20|40|45)(\h*/\h*(20|40|45))*$~D',$candidate)) $type=$candidate;
            }
            if ($model==='' && $vehicle['brand']!=='') {
                $model=$vehicle['brand'];
                $sourceCatalogs['vehicleModel']='Автопарк';
            }
        }
        $key=workspace_fleet_trailer_profile_key($fields['trailer']);
        if ($trailer==='' && $key!=='') {
            $trailer=(string)wquery('SELECT brand FROM fleet_trailer_profiles WHERE plate_key=?',[$key])->fetchColumn();
            if ($trailer!=='') $sourceCatalogs['trailerModel']='Автопарк';
        }
    }
    return ['vehicleModel'=>$model,'vehicleType'=>$type,'trailerModel'=>$fields['trailer']!=='' ? $trailer : '',
        'trailerType'=>$trailerType];
}

function workspace_trip_etrn_source_values(array $table,array $record,?array &$observerDetails=null,?array &$routeDetails=null,
    ?array &$operators=null,bool $diadoc=false,?array &$sourceLabels=null,?array &$partyCards=null,bool $freshObservers=false,
    ?array &$directoryCache=null,?array &$sentEzzFields=null,?array &$draftDefaults=null,?array &$addressEntries=null,
    ?array &$sourceCatalogs=null,?array &$ownershipGrounds=null): array {
    $addressEntries=[];
    $ownershipGrounds=[];
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $links=vitrine_catalog_links($table);
    $references=wquery('SELECT field_key,entry_id FROM record_references WHERE record_id=?',[$record['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    $read=static fn(string $field): string=>workspace_can('field',$field,'view',$table['id'])
        ? trim(workspace_string($values[$field]??'')) : '';
    $recipientIds=workspace_trip_ordered_party_ids('AE',$values,(int)($references['AE']??0));
    $operators=[];
    $partyCards=[];
    $parties=[];
    foreach (['AA'=>'consignor','AC'=>'customer','AE'=>'consignee'] as $field=>$role) {
        $isConsignee=$role==='consignee';
        $reference=(int)($references[$field]??0);
        $entryId=$isConsignee ? (int)($recipientIds[0]??0) : $reference;
        $changedRecipient=$isConsignee && $entryId!==$reference;
        $label=$read($field);
        $ambiguous=$isConsignee && count($recipientIds)>1;
        $parties[$role]=workspace_trip_etrn_party($changedRecipient || $ambiguous ? '' : $label);
        if ($ambiguous || !workspace_can('field',$field,'view',$table['id']) || ($label==='' && !$changedRecipient)) continue;
        $link=$links[$field]??null;
        if ($link && $entryId && workspace_can('catalog',(string)$link['id'],'view',$table['id'])) {
            $entry=wquery('SELECT name,revision FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1',[$entryId,$link['id']])->fetch();
            if ($entry) {
                $profile=workspace_edo_party_profiles($link['id'])[$entryId]??[];
                $parties[$role]=workspace_trip_etrn_party($changedRecipient ? '' : $label,$profile,$entry['name']);
                $sourceCatalogs[$role]='Контрагенты ЭДО';
                foreach (['B'=>'Inn','C'=>'Kpp','F'=>'Edo'] as $key=>$suffix) {
                    if (!empty($profile[$key])) $sourceCatalogs[$role.$suffix]='Контрагенты ЭДО';
                }
                $operators[$role]=strtoupper((string)($profile['operatorCode']??''));
                if (!empty($profile['B']) && ($profile[$link['role']]??'')==='Да') {
                    if (workspace_catalog_directory_available($link['kind'])) {
                        $parties[$role]['phone']=workspace_trip_etrn_contact_phone((string)($profile[WORKSPACE_EDO_PARTY_PHONE_COLUMN]??''));
                    }
                    $partyCards[$role]=['id'=>$entryId,'catalogId'=>$link['id'],'kind'=>$link['kind'],
                        'revision'=>(int)$entry['revision'],'inn'=>$profile['B'],'kpp'=>$profile['C']??'','edo'=>$profile['F']??'',
                        'cardRole'=>$link['role']];
                }
            }
        }
    }
    $carrier=workspace_trip_etrn_party($read('S'));
    $carrierCatalog=$links['S']['id']??null;
    $carrierId=0;
    if ($carrierCatalog && $carrier['name']!=='' && workspace_can('catalog',(string)$carrierCatalog,'view',$table['id'])) {
        $candidateId=(int)($references['S']??0);
        $catalogEntry=$candidateId ? wquery('SELECT name,revision FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1',
            [$candidateId,$carrierCatalog])->fetch() : false;
        if ($catalogEntry) {
            $carrierId=$candidateId;
            $entry=workspace_carrier_entry_details($carrierId);
            $official=workspace_carrier_official_name($entry,workspace_client_catalog_metadata('carrier_fleet_'.$carrierId));
            if ($official!=='') {
                $carrier['name']=$official;
                $sourceLabels['carrier']='Перевозчики · G «Официальное наименование»';
                $sourceCatalogs['carrier']='Перевозчики';
            } elseif (vitrine_catalog_key($carrier['name'])===vitrine_catalog_key($catalogEntry['name'])) {
                $sourceLabels['carrier']='Перевозчики · A «Перевозчик»';
                $sourceCatalogs['carrier']='Перевозчики';
            }
            $carrier['inn']=$entry['B'] ?: $carrier['inn'];
            $carrier['kpp']=$entry['kpp'] ?: $carrier['kpp'];
            $carrier['edo']=$entry['edoId'];
            $carrier['phone']=workspace_trip_etrn_contact_phone(workspace_phone_display($entry['phone']));
            foreach (['B'=>'Inn','kpp'=>'Kpp','edoId'=>'Edo'] as $key=>$suffix) {
                if ($entry[$key]!=='') $sourceCatalogs['carrier'.$suffix]='Перевозчики';
            }
            $operators['carrier']=$carrier['edo']==='' ? workspace_trip_etrn_carrier_operator($carrierCatalog,$carrierId,$entry['C']) : '';
            if ($entry['B']!=='') {
                $partyCards['carrier']=['id'=>$carrierId,'catalogId'=>$carrierCatalog,'kind'=>'carriers',
                    'revision'=>(int)$catalogEntry['revision'],'inn'=>$entry['B'],'kpp'=>$entry['kpp'],'edo'=>$entry['edoId'],'official'=>$official];
            }
        }
    }
    $parties['carrier']=$carrier;
    $destination=$read('K');
    $deliveries=array_values(array_filter(array_map('trim',preg_split('/\R/u',$destination)?:[])));
    $listedDeliveries=[];
    $redirectedDestination=false;
    $consigneePhone='';
    $unloadCatalog=$links['K']['id']??null;
    if ($destination!=='' && $unloadCatalog && workspace_can('catalog',(string)$unloadCatalog,'view',$table['id'])) {
        $selections=$values['tripUnloadPoints']??[];
        if (!$selections && !empty($references['K'])) $selections=[['pointId'=>(int)$references['K'],'redirected'=>false]];
        if ($selections) {
            $points=$directoryCache===null ? workspace_unload_points($unloadCatalog)
                : ($directoryCache['unload'][$unloadCatalog]??=workspace_unload_points($unloadCatalog));
            $pointView=workspace_trip_unload_view($selections,$points,[],false);
            $redirected=array_values(array_filter($selections,static fn(array $selection): bool=>($selection['redirected']??false)===true));
            $redirectPoint=count($redirected)===1 ? workspace_trip_unload_point_id($redirected[0]['pointId']??null) : null;
            if ($redirectPoint!==null && isset($points[$redirectPoint])) {
                $listedDeliveries=array_column($pointView['details'],'address');
                $selections=$redirected;
                $pointView=workspace_trip_unload_view($selections,$points,[],false);
                $redirectedDestination=true;
            }
            if ($pointView['details']) $deliveries=array_column($pointView['details'],'address');
            if (count($selections)>1 && count($deliveries)<count($selections)) $deliveries=[];
            $point=$points[(int)($pointView['pointId']??0)]??null;
            if (count($selections)===1 && count($deliveries)===1 && $point && $point['active'] && !$point['review_required']) {
                $addressEntries['destination']=(int)$point['id'];
            }
            if (count($selections)===1 && $point && $point['active'] && !$point['review_required']
                && workspace_can('field','L','view',$table['id'])) {
                $consigneePhone=workspace_trip_etrn_contact_phone(workspace_phone_display((string)$point['phone']));
            }
        }
    }
    $destination=count($deliveries)===1 ? $deliveries[0] : '';
    $terminalCatalog=$links['E']['id']??null;
    $terminal=$read('E');
    $origin='';
    $terminalOwner=[];
    if ($terminal!=='' && $terminalCatalog && workspace_can('catalog',(string)$terminalCatalog,'view',$table['id'])) {
        $entry=(int)($references['E']??wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND active=1 AND normalized=?',
            [$terminalCatalog,vitrine_catalog_key($terminal)])->fetchColumn());
        $details=$directoryCache===null ? workspace_terminal_directory_details((int)$terminalCatalog,$entry)
            : ($directoryCache['terminal'][$terminalCatalog]??=workspace_terminal_directory_details((int)$terminalCatalog));
        $requisites=workspace_terminal_requisite_values($details,$entry);
        $address=trim((string)($requisites['E']??''));
        $addresses=array_unique(array_filter(array_map(static fn(array $item): string=>trim((string)($item['values'][1]??'')),
            $details['entries'][$entry]??[])));
        if ($address!=='' && !str_contains($address,"\n")) $origin=$address;
        elseif ($address==='' && count($addresses)===1) $origin=reset($addresses);
        if ($origin!=='' && $entry) $addressEntries['origin']=$entry;
        if ($origin!=='' && workspace_role_matrix_can('terminal.main')) {
            $selectedTerminal=workspace_ezz_loading_terminal_details($details['entries'][$entry]??[]);
            if ($selectedTerminal['address']===$origin && $selectedTerminal['ownerInn']!=='') {
                $inn=$selectedTerminal['ownerInn'];
                $name=trim((string)($details['officialRequisites'][$inn]['name']??''));
                if ($name==='') {
                    $names=$directoryCache===null ? workspace_ezz_loading_owner_names()
                        : ($directoryCache['loadingOwnerNames']??=workspace_ezz_loading_owner_names());
                    $name=$names[$inn]??'';
                }
                $terminalOwner=['inn'=>$inn,'name'=>$name,'nameInDirectory'=>!empty($details['officialRequisites'][$inn]['name'])];
            }
        }
    }
    $routeDetails=['origin'=>$origin,'deliveries'=>$deliveries];
    if (count($listedDeliveries)>1) $routeDetails['listedDeliveries']=$listedDeliveries;
    if ($redirectedDestination && $destination!=='') $routeDetails['redirectedDestination']=true;
    $date=$read('F')==='' ? null : workspace_trip_date_key($values['F']);
    [$vehicle,$trailer]=array_pad(preg_split('~\s*/\s*~u',$read('O'),2),2,'');
    [$net,$gross]=workspace_trip_etrn_weights($read('AI'));
    if ($gross==='') {
        $gross=workspace_trip_etrn_trip_gross($read('J'),$net);
        if ($gross!=='') $sourceLabels['gross']='Вес (брутто) · J';
    }
    $observerDetails=[];
    $observerLabel=$read('AG');
    $observerLink=$links['AG']??null;
    if ($observerLink && workspace_can('field','AG','view',$table['id'])
        && workspace_can('catalog',(string)$observerLink['id'],'view',$table['id'])) {
        $ids=workspace_trip_ordered_party_ids('AG',$values,(int)($references['AG']??0));
        $profiles=$ids ? workspace_edo_party_profiles($observerLink['id'],$freshObservers) : [];
        $directory=$ids ? workspace_trip_ordered_party_directory($observerLink['id'],$freshObservers) : [];
        $showOperator=workspace_can('field',WORKSPACE_TRIP_OBSERVER_EDO_COLUMN,'view',$table['id']);
        foreach ($ids as $id) {
            $party=$directory[$id]??null;
            if (!$party || !workspace_trip_ordered_party_available('AG',$party)) {
                if ($diadoc) $observerDetails[]=['label'=>$party['label']??'Наблюдатель','inn'=>'','operator'=>'','unavailable'=>true];
                continue;
            }
            $profile=$profiles[$id]??[];
            $observer=['label'=>$party['label'],'inn'=>$profile['B']??'',
                'operator'=>$showOperator ? $party['operator'] : ''];
            if ($diadoc) {
                $observer+=array_filter([
                    'kpp'=>$profile['C']??'',
                    'participantId'=>$profile['F']??'',
                    'operatorCode'=>$showOperator ? strtoupper($profile['operatorCode']??'') : '',
                ],static fn(string $value): bool=>$value!=='');
            }
            if ($diadoc && $showOperator && $observer['inn']!=='') {
                $revision=wquery('SELECT revision FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1',
                    [$id,$observerLink['id']])->fetchColumn();
                if ($revision!==false) {
                    $partyCards['observer'.count($observerDetails)]=['id'=>$id,'catalogId'=>$observerLink['id'],
                        'kind'=>$observerLink['kind'],'revision'=>(int)$revision,'inn'=>$observer['inn'],
                        'kpp'=>$observer['kpp']??'','edo'=>$observer['participantId']??'','cardRole'=>$observerLink['role']];
                }
            }
            $observerDetails[]=$observer;
        }
        if (!$ids) {
            preg_match_all('/(?<!\d)(?:\d{12}|\d{10})(?!\d)/',$observerLabel,$numbers);
            foreach (array_unique($numbers[0]) as $inn) $observerDetails[]=['label'=>$inn,'inn'=>$inn,'operator'=>''];
        }
    }
    $loadingTimes=workspace_trip_etrn_loading_times($date,$read('G'),$read('C'));
    $sourceLabels['loadingPlan']='F «Дата» и G «Время»';
    $sourceLabels['loadingArrival']=$sourceLabels['loadingDeparture']='Предложение по дате из C «Слот»';
    $fields=['number'=>$read('H'),'deliveryDate'=>$date??'','orderNumber'=>$read('H'),'orderDate'=>$date??'',
        'forwarder'=>$parties['customer']['name']!=='' ? 'Да' : 'Нет','customerContract'=>$parties['customer']['contract'],
        'loadingParty'=>runtime_config()['TRIP_ETRN_ORGANIZATION']??'ДЛТК',
        'origin'=>$origin,'destination'=>$destination,'driver'=>$read('P'),'vehicle'=>$vehicle,'trailer'=>$trailer,
        'cargoName'=>$read('AK'),'cargoPlaces'=>workspace_trip_etrn_cargo_places($read('AJ')),'gross'=>$gross,'net'=>$net,'cargoCondition'=>'новое',
        'package'=>'контейнер','seal'=>'За исправной пломбой','weightMethod'=>'01','containerType'=>$read('I'),
        'observers'=>implode(', ',array_unique(array_filter(array_column($observerDetails,'inn'))))];
    foreach ($parties as $role=>$party) {
        $fields[$role]=$party['name'];
        $fields[$role.'Inn']=$party['inn'];
        $fields[$role.'Kpp']=$party['kpp'];
        $fields[$role.'Edo']=$party['edo'];
    }
    $fields=array_intersect_key($fields,WORKSPACE_TRIP_ETRN_FIELDS)+$loadingTimes;
    if ($fields['cargoPlaces']!=='') $sourceLabels['cargoPlaces']='AJ «Места» в рейсе';
    $sourceLabels['forwarder']='Правило по наличию заказчика в AC «Заказчик»';
    foreach (['vehicle','trailer'] as $name) {
        if ($fields[$name]!=='') $sourceLabels[$name]='Сохранённое назначение в O «АМ»';
    }
    if ($diadoc) {
        if ($terminalOwner && $fields['consignorInn']!=='') {
            $fields['loadingOwnerMode']=$terminalOwner['inn']===$fields['consignorInn'] ? '1' : '2';
            if ($fields['loadingOwnerMode']==='2') {
                $fields['loadingOwnerInn']=$terminalOwner['inn'];
                $fields['loadingOwnerName']=$terminalOwner['name'];
                $sourceCatalogs['loadingOwnerInn']='Терминалы';
                if ($terminalOwner['nameInDirectory']) $sourceCatalogs['loadingOwnerName']='Терминалы';
            }
            $sourceLabels['loadingOwnerMode']='Сравнение ИНН владельца терминала и грузоотправителя';
            foreach (['loadingOwnerInn','loadingOwnerName'] as $name) {
                if (!empty($fields[$name])) $sourceLabels[$name]='Владелец площадки · Терминалы';
            }
        }
        $orgInn=workspace_trip_etrn_identity()['inn'];
        if ($orgInn!=='' && $fields['consignorInn']!=='') {
            $fields['loaderMode']=$fields['consignorInn']===$orgInn ? '1' : '2';
            if ($fields['loaderMode']==='2') {
                $fields['loaderName']=$fields['loadingParty'];
                $fields['loaderInn']=$orgInn;
            }
            $sourceLabels['loaderMode']='Сравнение ИНН ДЛТК и грузоотправителя';
            $sourceLabels['loaderName']=$sourceLabels['loaderInn']='Настройки организации ДЛТК';
        }
        $fields=array_replace($fields,workspace_trip_etrn_driver_sources($table,(int)$record['id'],(int)($links['P']['id']??0),
            (int)($references['P']??0),$fields['driver'],$read('Q'),$read('R'),$sourceLabels,$sourceCatalogs));
        $fields+=workspace_trip_etrn_vehicle_sources($table,$values,$links,$fields,$carrierId,$sourceCatalogs);
        $fields['loadingTimezone']='+03:00';
        $sourceLabels['loadingTimezone']='Московское время';
        if ($destination!=='') {
            $fields['consigneePhone']=$consigneePhone ?: workspace_trip_etrn_contact_phone($read('L'));
            if ($consigneePhone!=='') {
                $sourceLabels['consigneePhone']='Основной телефон выбранной точки выгрузки';
                $sourceCatalogs['consigneePhone']='Точки выгрузки';
            }
        }
        foreach (['consignor','customer','consignee'] as $role) {
            $phone=$parties[$role]['phone']??'';
            if ($phone==='' || !empty($fields[$role.'Phone'])) continue;
            $draftDefaults[$role.'Phone']=[$phone,'Контрагенты ЭДО · K «Телефон»','Контрагенты ЭДО'];
        }
        if (!empty($carrier['phone'])) {
            $draftDefaults['carrierPhone']=[$carrier['phone'],'Перевозчики · '.WORKSPACE_CARRIER_PHONE_COLUMN.' «Телефон»','Перевозчики'];
        }
        if (vitrine_container_input($fields['number'])) {
            $draftDefaults['containerCode']=['CN','Номер контейнера · H'];
            $draftDefaults['mark']=['Отсутствует','Значение по умолчанию для контейнерного рейса'];
            $draftDefaults['loadingPlaces']=['1','При погрузке считается один контейнер'];
        }
        foreach (['driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate'] as $name) {
            if (!empty($fields[$name])) $sourceLabels[$name]='Документы водителя';
        }
        foreach (['vehicleModel','vehicleType','trailerModel','trailerType'] as $name) {
            if (!empty($fields[$name])) $sourceLabels[$name]='Транспорт рейса';
        }
        $sentEzzFields=[];
        $signed=workspace_trip_etrn_ezz_sources($table,(int)$record['id'],$fields,$routeDetails,$operators,$sentEzzFields);
        if ($signed) {
            $canView=static fn(string $column): bool=>workspace_can('field',$column,'view',$table['id']);
            [$confirmed,$changed]=workspace_trip_etrn_signed_dispatch_fields($signed,$fields,$canView('P'),$canView('O'),
                $canView('Q'),workspace_fleet_trip_documents_can_view($table['id']));
            // Reuse trip values only while they describe the same driver or vehicle.
            foreach ($changed as $name) unset($fields[$name],$sourceLabels[$name],$sourceCatalogs[$name]);
            if (array_intersect(['vehicleModel','trailerModel'],$changed)) {
                $assignment=array_replace($fields,$confirmed);
                $vehicleValues=$values;
                $vehicleValues['O']=trim($assignment['vehicle'].' / '.$assignment['trailer'],' /');
                unset($vehicleValues['tripVehicleBrands']);
                $catalogs=[];
                $fleet=workspace_trip_etrn_vehicle_sources($table,$vehicleValues,$links,$assignment,$carrierId,$catalogs);
                foreach (array_intersect_key($fleet,array_fill_keys($changed,true)) as $name=>$value) {
                    $fields[$name]=$value;
                    if (isset($catalogs[$name])) $sourceCatalogs[$name]=$catalogs[$name];
                }
            }
            $fields=array_replace($fields,$confirmed);
            foreach (['tractor'=>'vehicle','trailer'=>'trailer'] as $side=>$name) {
                if (isset($confirmed[$name.'Ownership']) && !empty($signed[$side]['leasingGrounds'])) {
                    $ownershipGrounds[$name]=['carrierInn'=>$fields['carrierInn']]
                        +array_intersect_key($signed[$side],array_flip(['plate','ownership','leasingGrounds']));
                }
            }
            foreach ($confirmed as $name=>$value) {
                $sourceLabels[$name]='Т2 ЭЗЗ';
                unset($sourceCatalogs[$name]);
            }
        }
    }
    return $fields;
}

function workspace_trip_etrn_ezz_sources(array $table,int $recordId,array $fields,array $route,array $operators,
    array &$sentFields): array {
    if ($fields['carrierInn']==='') return [];
    $saved=wquery("SELECT d.payload_json,d.state,d.box_id,d.message_id,d.entity_id,d.title_id AS document_title,
        d.pending_json IS NOT NULL OR d.send_pending_json IS NOT NULL AS pending,r.transport_details FROM trip_ezz_documents d
        LEFT JOIN trip_ezz_carrier_replies r ON d.state='accepted' AND r.record_id=d.record_id
            AND r.title_id=d.title_id
        WHERE d.record_id=? AND d.state IN ('sent','accepted') AND d.message_id<>'' AND d.entity_id<>''",[$recordId])->fetch();
    if (!$saved && (!workspace_ezz_synced_status_available()
        || !wquery('SELECT 1 FROM trip_ezz_synced_status WHERE record_id=? AND evidence IS NOT NULL',[$recordId])->fetchColumn())) return [];
    // Prefilling an accessible T1 reads the trip and does not require rights to manage its EZZ.
    $trip=workspace_ezz_trips($table,[$recordId],byRecord:true)[$recordId]??null;
    if ($trip===null || workspace_trip_etrn_incoming_only_client($trip['client_name']??null,
        workspace_string($trip['values']['B']??''))) return [];
    $version=$saved ? workspace_ezz_version($saved['payload_json']) : [];
    $data=$version['data']??[];
    $container=vitrine_container_input($fields['number']);
    $stamp=$version['source']??[];
    $numberContainers=workspace_trip_etrn_document_containers((string)($data['number']??''))
        ?: workspace_trip_etrn_document_containers((string)($stamp['planDefaults']['number']??''));
    if ($saved && ($data['carrierInn']??'')!==$fields['carrierInn']) return [];
    if ($saved && $numberContainers===[$container] && workspace_ezz_can_view($table)) {
        $candidates=workspace_trip_etrn_sent_ezz_fields($data,$stamp,$fields,$route,$trip['values'],$operators);
        $definitions=WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS;
        foreach ($candidates as $name=>$value) {
            $column=$definitions[$name][1];
            if ($column!==null && !workspace_can('field',$column,'view',$table['id'])) continue;
            if ($name==='loadingPlan' && !workspace_can('field','C','view',$table['id'])) continue;
            $sentFields[$name]=$value;
        }
    }

    if (!empty($saved['pending'])
        || ($numberContainers && $numberContainers!==workspace_trip_etrn_document_containers($fields['number']))) return [];
    $accepted=[];
    $resolved=workspace_ezz_trip_documents([$trip],$accepted);
    $selected=$accepted[$recordId]??null;
    $own=$saved ? [
        'box'=>$saved['box_id'],'message'=>$saved['message_id'],'entity'=>$saved['entity_id'],
    ] : null;
    $details=json_decode($saved['transport_details']??'null',true)??[];
    if (!$selected) {
        // Older accepted rows may only have vehicle properties. Keep those only for the exact saved assignment.
        if (!$own || $saved['state']!=='accepted' || isset($resolved[$recordId]) || isset($details['dispatch'])
            || !empty(workspace_ezz_synced_own_statuses([$recordId]))) return [];
        $plates=workspace_ezz_trip_dispatch($trip);
        foreach (['tractor','trailer'] as $side) {
            if (workspace_fleet_plate_key((string)($details[$side]['plate']??''))!==$plates[$side]) return [];
        }
        return $details;
    }
    if (($selected['assignment']['inn']??'')!==$fields['carrierInn']
        || ($own && workspace_ezz_candidate_key($selected)!==workspace_ezz_candidate_key($own))) return [];
    // Older saved replies may omit fields that are present in the signed archive.
    $driverDetails=$details['driverDetails']??null;
    $missingGrounds=false;
    foreach (['tractor','trailer'] as $side) {
        if (in_array($details[$side]['ownership']??null,['3','4','5'],true) && !isset($details[$side]['leasingGrounds'])) {
            $missingGrounds=true;
        }
    }
    if ((!$missingGrounds && ($driverDetails===[] || isset($driverDetails['licenseDate'])))
        || !workspace_ezz_synced_status_available()) return $details;
    $ids=array_map('integration_diadoc_id',[$selected['box'],$selected['message'],$selected['entity']]);
    if (!in_array(null,$ids,true)) {
        $archive=wquery("SELECT t.box_id,t.message_id,t.entity_id,t.state,t.reply_confirmed,m.archive_version
            FROM transport_ezz_documents t JOIN diadoc_messages m ON m.box_id=t.box_id AND m.message_id=t.message_id
            WHERE t.box_id=? AND t.message_id=? AND t.entity_id=? AND t.state='accepted'
                AND t.reply_confirmed AND m.pending=0",$ids)->fetch();
        if ($archive) {
            $archive['reply_title_id']=($saved['state']??null)==='accepted' ? $saved['document_title'] : null;
            $assignment=workspace_ezz_archive_assignment($archive,carrierReply:$reply);
            if ($reply && ($assignment['inn']??'')===$fields['carrierInn']) return workspace_ezz_reply_details($reply);
        }
    }
    return $details;
}

function workspace_trip_etrn_sent_ezz_fields(array $data,array $stamp,array $fields,array $route,array $tripValues,array $operators=[]): array {
    $points=$data['points']??[];
    $slot=workspace_string($tripValues['C']??'');
    $parties=$stamp['contractParties']??[];
    $plan=workspace_ezz_slot_start($slot);
    $containerPlaces=in_array('cargoPlaces',$stamp['selections']['cargoLength']['keys']??[],true);
    $candidates=[
        'origin'=>trim(workspace_string($tripValues['E']??''))==='' ? ($points[0]['address']??'') : '',
        'destination'=>trim(workspace_string($tripValues['K']??''))==='' && count($points)===2 && count($route['deliveries'])<=1
            ? ($points[1]['address']??'') : '',
        'loadingPlan'=>($slot==='' || ($plan!=='' && $plan===($stamp['planDefaults']['supplyTime']??null)))
            ? ($data['supplyTime']??'') : '',
        'cargoName'=>$data['cargoName']??'',
        'cargoPlaces'=>$containerPlaces ? '' : ($data['cargoPlaces']??''),
        'containerCode'=>($data['cargoPackaging']??'')==='CN' ? 'CN' : '',
        'gross'=>$data['cargoGross']??'',
        'net'=>$data['cargoNet']??'',
        // The T1 capacities describe the whole combination, not the tractor or trailer individually.
        'vehicleType'=>$data['vehicleType']??'',
    ];
    foreach (['consignor'=>['shipper','senderParticipant'],'carrier'=>['carrier','recipientParticipant']] as $role=>[$party,$participant]) {
        $inn=$fields[$role.'Inn']??'';
        if ($inn==='' || $inn!==($data[$party.'Inn']??'')) continue;
        $kpp=$fields[$role.'Kpp']??'';
        $sentKpp=$parties[$party.'Kpp']??'';
        if ($kpp!=='' && $sentKpp!=='' && $kpp!==$sentKpp) continue;
        $candidates[$role.'Phone']=workspace_trip_etrn_contact_phone((string)($data[$party.'Phone']??''));
        if (strlen($inn)===12 || ($kpp!=='' && $kpp===$sentKpp)) {
            $id=$data[$participant]??'';
            $operator=$operators[$role]??'';
            if (preg_match('/^[A-Za-z0-9@.\-]{4,46}$/D',$id) && ($operator==='' || strcasecmp(substr($id,0,3),$operator)===0)) {
                $candidates[$role.'Edo']=$id;
            }
        }
    }

    $values=[];
    foreach ($candidates as $name=>$value) {
        $hasSource=($fields[$name]??'')!=='' && ($name!=='loadingPlan' || workspace_trip_etrn_slot_time($slot)!=='');
        if ($hasSource || !is_string($value) || trim($value)==='' || mb_strlen($value)>1000
            || preg_match('/[\x00-\x1f]/',$value)) continue;
        $value=trim($value);
        try {
            workspace_trip_etrn_validate_field($name,$value);
        } catch (ApiError) {
            continue;
        }
        $values[$name]=$value;
    }
    $gross=workspace_trip_etrn_weight_number($values['gross']??$fields['gross']??'');
    $net=workspace_trip_etrn_weight_number($values['net']??$fields['net']??'');
    if ($gross!==null && $net!==null && $net>$gross) unset($values['gross'],$values['net']);
    return $values;
}

function workspace_trip_etrn_signed_dispatch_fields(array $signed,array $fields,bool $driverVisible,bool $vehiclesVisible,
    bool $phoneVisible,bool $documentsVisible): array {
    $result=$changed=[];
    $dispatch=$signed['dispatchValues']??[];
    $driver=trim((string)($dispatch['driver']??''));
    if ($driverVisible && preg_match('/^\S{1,60}\h+\S{1,60}(?:\h+\S{1,60})?$/uD',$driver)) {
        $result['driver']=$driver;
        $driverDetails=$signed['driverDetails']??[];
        $license=[];
        foreach (['licenseSeries'=>'driverLicenseSeries','licenseNumber'=>'driverLicenseNumber'] as $key=>$name) {
            $part=(string)($driverDetails[$key]??'');
            if (preg_match('/^[\p{L}0-9][\p{L}0-9 -]{0,19}$/uD',$part)) $license[$name]=$part;
        }
        $oldName=preg_replace('/\s+·\s*№\d+$/u','',$fields['driver']??'');
        $driverChanged=vitrine_catalog_key($oldName)!==vitrine_catalog_key($driver);
        if ($license!==[]) {
            // A partial or unavailable licence cannot distinguish drivers with the same name.
            $driverChanged=$driverChanged || !$documentsVisible || count($license)!==2
                || workspace_ezz_driver_license($fields['driverLicenseSeries']??'')!==workspace_ezz_driver_license($license['driverLicenseSeries'])
                || workspace_ezz_driver_license($fields['driverLicenseNumber']??'')!==workspace_ezz_driver_license($license['driverLicenseNumber']);
        }
        if ($driverChanged) $changed=['driverPhone','driverInn','driverLicenseSeries','driverLicenseNumber','driverLicenseDate'];
        if ($phoneVisible) {
            foreach ($driverDetails['phones']??[] as $phone) {
                $phone=workspace_trip_etrn_contact_phone($phone);
                if ($phone==='') continue;
                $result['driverPhone']=$phone;
                break;
            }
        }
        if ($documentsVisible && count($license)===2) {
            $date=(string)($driverDetails['licenseDate']??'');
            if (preg_match('/^([0-9]{2})\.([0-9]{2})\.([0-9]{4})$/D',$date,$parts)) {
                $date=$parts[3].'-'.$parts[2].'-'.$parts[1];
            }
            if (workspace_trip_move_date_valid($date)) $license['driverLicenseDate']=$date;
            $result+=$license;
        }
    }
    if (!$vehiclesVisible) return [$result,$changed];
    foreach (['tractor'=>'vehicle','trailer'=>'trailer'] as $side=>$prefix) {
        $details=$signed[$side]??[];
        $plate=workspace_fleet_plate_format((string)($dispatch[$side]??$details['plate']??''),$side==='trailer');
        if ($plate===null) continue;
        $result[$prefix]=$plate;
        $properties=['brand'=>'Model','type'=>'Type','ownership'=>'Ownership','weight'=>'MaxWeight','volume'=>'Capacity'];
        if (workspace_fleet_plate_key($plate)!==workspace_fleet_plate_key($fields[$prefix]??'')) {
            foreach ($properties as $suffix) $changed[]=$prefix.$suffix;
        }
        if (workspace_fleet_plate_key($plate)!==workspace_fleet_plate_key((string)($details['plate']??''))) continue;
        foreach ($properties as $key=>$suffix) {
            if (($details[$key]??'')!=='') $result[$prefix.$suffix]=$details[$key];
        }
    }
    return [$result,$changed];
}
