<?php
declare(strict_types=1);

require_once __DIR__.'/Format.php';
require_once __DIR__.'/WorkspaceUnloadPoints.php';

const WORKSPACE_ETRN_PHONE_NOT_SPECIFIED='Не указан';
const WORKSPACE_ETRN_PHONE_FIELDS=['consignorPhone','carrierPhone','consigneePhone','customerPhone',
    'driverPhone','loaderPhone','loadingOwnerPhone','redirectPhone'];
const WORKSPACE_ETRN_ADDRESS_PARTS=['Zip','Region','City','Street','Building'];

const WORKSPACE_ETRN_DIADOC_FIELDS=[
    'waybillDate'=>['Дата накладной','F',true],
    'originAddressCode'=>['Код ФИАС погрузки','E',false],
    'destinationAddressCode'=>['Код ФИАС выгрузки','K',false],
    'originZip'=>['Индекс погрузки','E',true], 'originRegion'=>['Код региона погрузки','E',true],
    'originCity'=>['Населённый пункт погрузки','E',true], 'originStreet'=>['Улица или территория погрузки','E',true],
    'originBuilding'=>['Дом или строение погрузки','E',true],
    'destinationZip'=>['Индекс выгрузки','K',true], 'destinationRegion'=>['Код региона выгрузки','K',true],
    'destinationCity'=>['Населённый пункт выгрузки','K',true], 'destinationStreet'=>['Улица или территория выгрузки','K',true],
    'destinationBuilding'=>['Дом или строение выгрузки','K',true],
    'consignorPhone'=>['Телефон грузоотправителя','AA',true], 'carrierPhone'=>['Телефон перевозчика','S',true],
    'consigneePhone'=>['Телефон грузополучателя','L',true], 'customerPhone'=>['Телефон заказчика','AC',false],
    'driverPhone'=>['Телефон водителя','Q',true],
    'driverInn'=>['ИНН водителя','R',false], 'driverLicenseSeries'=>['Серия водительского удостоверения','R',false],
    'driverLicenseNumber'=>['Номер водительского удостоверения','R',false], 'driverLicenseDate'=>['Дата выдачи удостоверения','R',false],
    'vehicleModel'=>['Марка и модель тягача','O',true], 'vehicleType'=>['Тип тягача','O',true],
    'vehicleOwnership'=>['Код владения тягачом','O',true], 'vehicleMaxWeight'=>['Грузоподъёмность тягача, т','O',true],
    'vehicleCapacity'=>['Вместимость тягача, м³','O',true],
    'trailerModel'=>['Марка и модель прицепа','O',false], 'trailerType'=>['Тип прицепа','O',false],
    'trailerOwnership'=>['Код владения прицепом','O',false], 'trailerMaxWeight'=>['Грузоподъёмность прицепа, т','O',false],
    'trailerCapacity'=>['Вместимость прицепа, м³','O',false],
    'loadingArrival'=>['Фактическое прибытие на погрузку','F',true],
    'loadingDeparture'=>['Фактическое убытие с погрузки','F',true], 'loadingPlaces'=>['Итого мест при погрузке','AJ',true],
    'loadingTimezone'=>['Смещение времени погрузки','E',true],
    'loaderMode'=>['Погрузку выполнил','E',true], 'loaderName'=>['Погрузившая организация','E',false],
    'loaderInn'=>['ИНН погрузившей организации','E',false], 'loaderPhone'=>['Телефон погрузившей организации','E',false],
    'loadingOwnerMode'=>['Владелец места погрузки','E',true], 'loadingOwnerName'=>['Организация-владелец','E',false],
    'loadingOwnerInn'=>['ИНН владельца места погрузки','E',false], 'loadingOwnerPhone'=>['Телефон владельца места погрузки','E',false],
    'loadingOwnerReason'=>['Причина отсутствия сведений о владельце','E',false],
    'mark'=>['Маркировка груза','AK',true], 'containerCode'=>['Код вида тары','I',true],
    'directives'=>['Указания грузоотправителя','AA',true], 'redirectPhone'=>['Телефон для переадресовки','AA',true],
    'signer'=>['ФИО подписанта','AA',true], 'signerPosition'=>['Должность подписанта','AA',true],
];

function workspace_trip_etrn_diadoc_required(array $fields): array {
    $required=['forwarder'];
    foreach (WORKSPACE_ETRN_DIADOC_FIELDS as $name=>[,, $always]) {
        if ($always || str_starts_with($name,'trailer') && ($fields['trailer']??'')!==''
            || $name==='customerPhone' && ($fields['forwarder']??'')==='Да') $required[]=$name;
    }
    foreach (['origin','destination'] as $side) {
        if (workspace_trip_etrn_address_mode($fields,$side)==='structured') continue;
        $parts=array_map(static fn(string $suffix): string=>$side.$suffix,WORKSPACE_ETRN_ADDRESS_PARTS);
        $required=array_values(array_diff($required,$parts));
    }
    if (($fields['loaderMode']??'')==='2') $required=[...$required,'loaderName','loaderInn','loaderPhone'];
    if (($fields['loadingOwnerMode']??'')==='2') $required=[...$required,'loadingOwnerName','loadingOwnerInn','loadingOwnerPhone'];
    if (($fields['loadingOwnerMode']??'')==='3') $required[]='loadingOwnerReason';
    if (($fields['driverInn']??'')==='') $required=[...$required,'driverLicenseSeries','driverLicenseNumber','driverLicenseDate'];
    return $required;
}

const WORKSPACE_ETRN_DRIVER_INN_INVALID='Неверный ИНН водителя. Сверьте номер или очистите поле и заполните данные ВУ.';

function workspace_trip_etrn_driver_inn_issue(string $value): ?string {
    if ($value==='') return null;
    if (!preg_match('/^[0-9]{12}$/D',$value)) {
        return 'Введите 12 цифр ИНН водителя или очистите поле и заполните данные ВУ.';
    }
    if ($value==='000000000000') return WORKSPACE_ETRN_DRIVER_INN_INVALID;
    return workspace_inn_checksum_valid($value) ? null
        : 'Контрольные цифры ИНН водителя не совпадают. Сверьте номер или очистите поле и заполните данные ВУ.';
}

function workspace_trip_etrn_diadoc_validate(string $name,string $value): void {
    if ($value==='') return;
    if ($name==='driverInn' && ($issue=workspace_trip_etrn_driver_inn_issue($value))!==null) {
        throw new ApiError('etrn_field',$issue,422,['field'=>$name]);
    }
    $ok=in_array($name,WORKSPACE_ETRN_PHONE_FIELDS,true)
        ? $value===WORKSPACE_ETRN_PHONE_NOT_SPECIFIED || preg_match('/^\+?[0-9 ()-]{7,20}$/D',$value)===1
        : match ($name) {
        'originAddressCode','destinationAddressCode'=>workspace_trip_etrn_gar_id($value)!=='',
        'originZip','destinationZip'=>preg_match('/^[0-9]{6}$/D',$value)===1,
        'originRegion','destinationRegion'=>preg_match('/^[0-9]{2}$/D',$value)===1,
        'origin','destination'=>workspace_trip_etrn_address_line_valid($value),
        'containerCode'=>preg_match('/^[0-9A-Z]{2}$/D',$value)===1,
        'vehicleOwnership','trailerOwnership'=>preg_match('/^[1-5]$/D',$value)===1,
        'loaderMode'=>in_array($value,['1','2'],true),
        'loadingOwnerMode'=>in_array($value,['1','2','3'],true),
        'loadingTimezone'=>preg_match('/^\+(?:0[2-9]|1[0-2]):00$/D',$value)===1,
        'loaderInn','loadingOwnerInn'=>preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$value)===1,
        'driverLicenseSeries','driverLicenseNumber'=>preg_match('/^[\p{L}0-9][\p{L}0-9 -]{0,19}$/uD',$value)===1,
        'vehicleMaxWeight','vehicleCapacity','trailerMaxWeight','trailerCapacity'=>preg_match('/^[0-9]{1,3}(?:[.,][0-9]{1,2})?$/D',$value)===1,
        'loadingPlaces','cargoPlaces'=>preg_match('/^[1-9][0-9]{0,3}$/D',$value)===1,
        'signer','driver'=>preg_match('/^\S{1,60}\h+\S{1,60}(?:\h+\S{1,60})?$/uD',$value)===1,
        'consignorEdo','carrierEdo','consigneeEdo','customerEdo'=>preg_match('/^2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155}$/iD',$value)===1,
        default=>true,
    };
    if (!$ok) {
        $label=(WORKSPACE_ETRN_DIADOC_FIELDS+WORKSPACE_TRIP_ETRN_FIELDS)[$name][0];
        throw new ApiError('etrn_field',workspace_trip_etrn_field_message($name,$label),422,['field'=>$name]);
    }
}

function workspace_trip_etrn_gar_id(mixed $value): string {
    return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$value)
        && $value!=='00000000-0000-0000-0000-000000000000' ? strtolower($value) : '';
}

function workspace_trip_etrn_address_part_side(string $name): string {
    foreach (['origin','destination'] as $side) {
        if (str_starts_with($name,$side) && in_array(substr($name,strlen($side)),WORKSPACE_ETRN_ADDRESS_PARTS,true)) return $side;
    }
    return '';
}

function workspace_trip_etrn_address_line_valid(string $address): bool {
    return mb_strlen($address)<=1000 && preg_match('/\p{L}/u',$address)===1
        && preg_match('/[\p{Cc}\x{2028}\x{2029}\x{FFFE}\x{FFFF}]/u',$address)===0
        && preg_match('/^порожн\p{L}*(?:\h+контейнер\p{L}*)?[.!]?$/iuD',trim($address))===0
        && preg_match('/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu',$address)===0
        && preg_match(workspace_unload_full_phone_pattern(),$address)===0;
}

function workspace_trip_etrn_address_mode(array $values,string $side): string {
    if (workspace_trip_etrn_gar_id($values[$side.'AddressCode']??null)!=='') return 'code';
    $parts=[];
    foreach (WORKSPACE_ETRN_ADDRESS_PARTS as $part) $parts[$part]=$values[$side.$part]??'';
    if (!workspace_trip_etrn_structured_address_valid($parts)
        && workspace_trip_etrn_address_line_valid($values[$side]??'')) return 'text';
    return 'structured';
}

function workspace_trip_etrn_address_modes(array $values): array {
    return ['origin'=>workspace_trip_etrn_address_mode($values,'origin'),
        'destination'=>workspace_trip_etrn_address_mode($values,'destination')];
}

function workspace_trip_etrn_structured_address_valid(array $parts,bool $verifiedGar=false): bool {
    if (array_diff(WORKSPACE_ETRN_ADDRESS_PARTS,array_keys($parts))
        || !preg_match('/^[0-9]{6}$/D',$parts['Zip']) || !preg_match('/^[0-9]{2}$/D',$parts['Region'])) return false;
    // Lengths of City, Street and Building in RussianAddressLogisticsWaybill (UserDataXsd 5.01).
    foreach (['City'=>50,'Street'=>50,'Building'=>20] as $field=>$limit) {
        if ($field==='Street' && $verifiedGar && $parts[$field]==='') continue;
        if (trim($parts[$field])==='' || mb_strlen($parts[$field])>$limit
            || preg_match('/[\x00-\x1F\x7F]/u',$parts[$field])) return false;
    }
    return true;
}

function workspace_trip_etrn_xml_node(DOMNode $parent,string $name,array $attributes=[],?string $text=null): DOMElement {
    $document=$parent instanceof DOMDocument ? $parent : $parent->ownerDocument;
    $node=$document->createElement($name);
    foreach ($attributes as $key=>$value) if ($value!=='') $node->setAttribute($key,$value);
    if ($text!==null) $node->appendChild($document->createTextNode($text));
    $parent->appendChild($node);
    return $node;
}

function workspace_trip_etrn_xml_party(DOMElement $parent,string $tag,array $fields,string $role): DOMElement {
    $node=workspace_trip_etrn_xml_node($parent,$tag);
    $inn=$fields[$role.'Inn'];
    $details=workspace_trip_etrn_xml_node($node,'OrganizationDetails',['OrgType'=>match(strlen($inn)) {12=>'1',10=>'2',default=>''},
        'OrgName'=>$fields[$role]??$fields[$role.'Name'],'Inn'=>$inn,'Kpp'=>$fields[$role.'Kpp']??'',
        'FnsParticipantId'=>$fields[$role.'Edo']??'']);
    if ($fields[$role.'Phone']!=='') {
        workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($details,'Phones'),'Phone',[],$fields[$role.'Phone']);
    }
    return $node;
}

function workspace_trip_etrn_xml_address(DOMElement $parent,string $tag,array $fields,string $name,string $mode): void {
    $node=workspace_trip_etrn_xml_node($parent,$tag,$mode==='text' ? [] : ['Comment'=>$fields[$name]]);
    $node=workspace_trip_etrn_xml_node($node,'AddressLogisticsWaybill');
    if ($mode==='code') {
        workspace_trip_etrn_xml_node($node,'AddressCode',[],workspace_trip_etrn_gar_id($fields[$name.'AddressCode']));
        return;
    }
    if ($mode==='text') {
        // The UserData name maps to АдресИнф with КодСтр and АдрТекст in the generated title.
        workspace_trip_etrn_xml_node($node,'ForeignAddress',['Country'=>'643','Address'=>$fields[$name]]);
        return;
    }
    workspace_trip_etrn_xml_node($node,'RussianAddress',['ZipCode'=>$fields[$name.'Zip'],'Region'=>$fields[$name.'Region'],
        'City'=>$fields[$name.'City'],'Street'=>$fields[$name.'Street'],'Building'=>$fields[$name.'Building']]);
}

function workspace_trip_etrn_vehicle_requires_grounds(string $ownership): bool {
    return in_array($ownership,['3','4','5'],true);
}

function workspace_trip_etrn_matching_ownership_grounds(array $fields,array $sources): array {
    $matched=[];
    $carrierInn=$fields['carrierInn']??'';
    foreach (['vehicle','trailer'] as $name) {
        $source=$sources[$name]??[];
        $plate=workspace_fleet_plate_key($fields[$name]??'');
        if ($carrierInn!=='' && $carrierInn===($source['carrierInn']??null)
            && $plate!=='' && $plate===workspace_fleet_plate_key($source['plate']??'')
            && ($fields[$name.'Ownership']??'')===($source['ownership']??null) && !empty($source['leasingGrounds'])) {
            $matched[$name]=$source;
        }
    }
    return $matched;
}

function workspace_trip_etrn_xml_vehicle(DOMElement $parent,string $tag,array $fields,string $name,array $grounds): void {
    $vehicle=workspace_trip_etrn_xml_node($parent,$tag,['Number'=>workspace_fleet_plate_compact($fields[$name]),
        'Ownership'=>$fields[$name.'Ownership'],'Type'=>$fields[$name.'Type'],'Model'=>$fields[$name.'Model'],
        'MaxWeight'=>str_replace(',','.',$fields[$name.'MaxWeight']),'Capacity'=>str_replace(',','.',$fields[$name.'Capacity'])]);
    $ownershipField=$name.'Ownership';
    if (!workspace_trip_etrn_vehicle_requires_grounds($fields[$ownershipField])) return;
    if (!$grounds) {
        $equipment=$name==='vehicle' ? 'тягача' : 'прицепа';
        throw new ApiError('etrn_field','В Т2 ЭЗЗ нет подтверждённых реквизитов договора на '.$equipment.'. Сверьте основание владения.',
            422,['field'=>$ownershipField]);
    }
    $list=workspace_trip_etrn_xml_node($vehicle,'LeasingOrRentGrounds');
    foreach ($grounds as $ground) {
        $document=workspace_trip_etrn_xml_node($list,'LeasingOrRentGround',$ground['document']);
        $parties=workspace_trip_etrn_xml_node($document,'PartiesRequisites');
        foreach ($ground['parties'] as $party) workspace_trip_etrn_xml_node($parties,'PartiesRequisite',$party);
    }
}

function workspace_trip_etrn_xml_name(string $text): array {
    [$surname,$name,$middle]=array_pad(preg_split('/\h+/u',$text,3),3,'');
    return ['LastName'=>$surname,'FirstName'=>$name,'MiddleName'=>$middle];
}

function workspace_trip_etrn_xml_contract(string $label): array {
    $label=trim($label);
    $details=['DocumentName'=>$label];
    if (preg_match('/^(.+?)\h+от\h+(\d{2})\.(\d{2})\.(\d{4})$/uD',$label,$parts)
        && checkdate((int)$parts[3],(int)$parts[2],(int)$parts[4])) {
        $details+=['DocumentNumber'=>$parts[1],'DocumentDate'=>"$parts[2].$parts[3].$parts[4]"];
    }
    return $details;
}

function workspace_trip_etrn_contract_issue(string $label): ?string {
    if (trim($label)==='') return 'Выберите договор заказчика с номером и датой.';
    if (isset(workspace_trip_etrn_xml_contract($label)['DocumentDate'])) return null;
    if (preg_match('/^от\h+\d{2}\.\d{2}\.\d{4}$/iuD',trim($label))) {
        return 'Укажите номер договора заказчика перед датой.';
    }
    return 'Укажите номер и действительную дату договора заказчика в формате «номер от ДД.ММ.ГГГГ».';
}

const WORKSPACE_ETRN_DEFAULT_DIRECTIVES='Отсутствуют';

function workspace_trip_etrn_diadoc_with_directives(array $fields): array {
    if (trim($fields['directives']??'')==='') {
        $fields['directives']=WORKSPACE_ETRN_DEFAULT_DIRECTIVES;
    }
    return $fields;
}

function workspace_trip_etrn_diadoc_xml(array $f,array $ownershipGrounds=[]): string {
    $f=workspace_trip_etrn_diadoc_with_directives($f);
    $f+=array_fill_keys(array_keys(WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS),'')+['container'=>''];
    $values=$f;
    $addressModes=[];
    foreach (['origin','destination'] as $side) {
        $mode=workspace_trip_etrn_address_line_valid($f[$side]) ? 'text' : workspace_trip_etrn_address_mode($f,$side);
        $addressModes[$side]=$mode;
        if ($mode==='structured') continue;
        if ($mode==='text') unset($values[$side.'AddressCode']);
        foreach (WORKSPACE_ETRN_ADDRESS_PARTS as $part) unset($values[$side.$part]);
    }
    foreach ($values as $name=>$value) workspace_trip_etrn_diadoc_validate($name,$value);
    $arrival=workspace_trip_etrn_loading_timestamp($f['loadingArrival']);
    $departure=workspace_trip_etrn_loading_timestamp($f['loadingDeparture']);
    if ($arrival!==null && $departure!==null && $departure<$arrival) {
        throw new ApiError('etrn_field','Убытие с погрузки раньше прибытия.',422,['field'=>'loadingDeparture']);
    }
    $date=static fn(string $value): string=>$value==='' ? '' : (new DateTimeImmutable($value))->format('d.m.Y');
    $time=static fn(string $value): string=>$value==='' || $f['loadingTimezone']==='' ? ''
        : (new DateTimeImmutable($value,new DateTimeZone($f['loadingTimezone'])))->format('d.m.Y\TH:i:sP');
    $mass=static fn(string $value): string=>$value==='' ? '' : str_replace([' ', ','],['','.'],vitrine_grouped_decimal_input($value,3));
    $doc=new DOMDocument('1.0','UTF-8');
    $title=workspace_trip_etrn_xml_node($doc,'LogisticsWaybillConsignorTitle',['Number'=>$f['number'],'Date'=>$date($f['waybillDate']),
        'OrderNumber'=>$f['orderNumber'],'OrderDate'=>$date($f['orderDate'])]);
    $waybill=workspace_trip_etrn_xml_node($title,'WaybillInfo');
    $shipper=workspace_trip_etrn_xml_node($waybill,'ShipperInfo',['IsFreightForwarder'=>
        match($f['forwarder']) {'Да'=>'1','Нет'=>'0',default=>''}]);
    workspace_trip_etrn_xml_party($shipper,'Shipper',$f,'consignor');
    if ($f['forwarder']==='Да') {
        $issue=workspace_trip_etrn_contract_issue($f['customerContract']);
        if ($issue!==null) throw new ApiError('etrn_field',$issue,422,['field'=>'customerContract']);
        $client=workspace_trip_etrn_xml_node($waybill,'ClientInfo');
        workspace_trip_etrn_xml_party($client,'Client',$f,'customer');
        $contract=workspace_trip_etrn_xml_node($client,'ForwardingContract',workspace_trip_etrn_xml_contract($f['customerContract']));
        $parties=workspace_trip_etrn_xml_node($contract,'PartiesRequisites');
        foreach (['consignor','customer'] as $role) {
            workspace_trip_etrn_xml_node($parties,'PartiesRequisite',['Inn'=>$f[$role.'Inn'],'OrgName'=>$f[$role]]);
        }
    }
    $consignee=workspace_trip_etrn_xml_node($waybill,'ConsigneeInfo');
    workspace_trip_etrn_xml_party($consignee,'Consignee',$f,'consignee');
    workspace_trip_etrn_xml_address($consignee,'DeliveryAddres',$f,'destination',$addressModes['destination']);
    $cargo=workspace_trip_etrn_xml_node($waybill,'CargoInfo');
    $descriptions=workspace_trip_etrn_xml_node($cargo,'ItemDescriptions');
    $item=workspace_trip_etrn_xml_node($descriptions,'ItemDescription',['Name'=>$f['cargoName'],'Condition'=>$f['cargoCondition'],
        'PackageMethod'=>$f['package'],'ContainerType'=>$f['containerCode'],'CargoSpaceQuantity'=>$f['cargoPlaces']]);
    if ($f['mark']!=='') workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($item,'Marks'),'Mark',[],$f['mark']);
    if ($f['containerCode']!=='00' && $f['container']!=='') {
        $container=workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($item,'TransportContainers'),'TransportContainer',['Quantity'=>'1']);
        workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($container,'ContainerIds'),'ContainerId',[],$f['container']);
    }
    workspace_trip_etrn_xml_node($item,'PlannedMass',['GrossWeight'=>$mass($f['gross']),'NetWeight'=>$mass($f['net']??'')]);
    $directives=workspace_trip_etrn_xml_node($waybill,'ConsignorDirectives',['TransportationDirectives'=>$f['directives'],'SealDetails'=>$f['seal']??'']);
    if ($f['redirectPhone']!=='') {
        $redirect=workspace_trip_etrn_xml_node($directives,'ReaddressDetails',['AccountableSide'=>'Consignor']);
        workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($redirect,'Phones'),'Phone',[],$f['redirectPhone']);
    }
    workspace_trip_etrn_xml_party($waybill,'Carrier',$f,'carrier');
    $drivers=workspace_trip_etrn_xml_node($waybill,'Drivers');
    $driverIdentity=($f['driverInn']??'')!=='' ? ['Inn'=>$f['driverInn']] : ['LicenseSeries'=>$f['driverLicenseSeries'],
        'LicenseNumber'=>$f['driverLicenseNumber'],'LicenseDate'=>$date($f['driverLicenseDate'])];
    $driver=workspace_trip_etrn_xml_node($drivers,'DriverInfo',workspace_trip_etrn_xml_name($f['driver'])+$driverIdentity);
    if ($f['driverPhone']!=='') {
        workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($driver,'Phones'),'Phone',[],$f['driverPhone']);
    }
    $vehicle=workspace_trip_etrn_xml_node($waybill,'VehicleInfo');
    $grounds=workspace_trip_etrn_matching_ownership_grounds($f,$ownershipGrounds);
    workspace_trip_etrn_xml_vehicle($vehicle,'Vehicle',$f,'vehicle',$grounds['vehicle']['leasingGrounds']??[]);
    if ($f['trailer']!=='') workspace_trip_etrn_xml_vehicle(workspace_trip_etrn_xml_node($vehicle,'Trailers'),'Trailer',$f,
        'trailer',$grounds['trailer']['leasingGrounds']??[]);
    $times=[];
    foreach (['StatedArrivalDateTime'=>'loadingPlan','ActualArrivalDateTime'=>'loadingArrival',
        'ActualDepartureDateTime'=>'loadingDeparture'] as $name=>$field) {
        $value=$time($f[$field]);
        if ($value!=='') {
            $times[$name]=$value;
            $times[$name.'EnablingTimeZone']='1';
        }
    }
    $loading=workspace_trip_etrn_xml_node($waybill,'LoadingInfo',$times+[
        'GrossWeight'=>$mass($f['gross']),'NumberOfPlaces'=>$f['loadingPlaces'],'WeighingMethod'=>$f['weightMethod']]);
    workspace_trip_etrn_xml_address($loading,'ActualLoadingAddress',$f,'origin',$addressModes['origin']);
    $party=workspace_trip_etrn_xml_node($loading,'LoadingPartyDetails',['MatchingShipper'=>$f['loaderMode']]);
    $owner=workspace_trip_etrn_xml_node($loading,'LoadingOwnerDetails',['Type'=>$f['loadingOwnerMode'],
        'OwnerInfoAbsenceReason'=>$f['loadingOwnerMode']==='3' ? $f['loadingOwnerReason'] : '']);
    foreach ([[$party,$f['loaderMode'],'loader'],[$owner,$f['loadingOwnerMode'],'loadingOwner']] as [$node,$mode,$role]) {
        if ($mode==='1') workspace_trip_etrn_xml_node($node,'RequisitesShipper',['Inn'=>$f['consignorInn'],'OrgName'=>$f['consignor']]);
        if ($mode==='2') workspace_trip_etrn_xml_party($node,'Requisites',$f,$role);
    }
    if ($f['signer']!=='') {
        $signer=workspace_trip_etrn_xml_node(workspace_trip_etrn_xml_node($title,'Signers'),'Signer');
        workspace_trip_etrn_xml_node($signer,'SignerDetails',workspace_trip_etrn_xml_name($f['signer'])+['Position'=>$f['signerPosition']]);
    }
    return $doc->saveXML();
}
