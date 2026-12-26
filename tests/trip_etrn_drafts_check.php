<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripEtrn.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripEtrnTrial.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDirectoryAddressCard.php';

function expect_etrn(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$clientVehicle=['carrier_id'=>9,'carrier_name'=>'  АВТО  Клиента ','values'=>['S'=>'Старое значение']];
expect_etrn(workspace_ezz_restriction_code($clientVehicle)==='client_vehicle'
    && workspace_ezz_status_caption('client_vehicle')==='—'
    && workspace_ezz_status_color('client_vehicle')===null
    && !workspace_ezz_unprepared_trips([['id'=>45]+$clientVehicle],[]),
    'Для авто клиента нет готовности ЭЗЗ и цвета статуса');
expect_etrn(workspace_ezz_restriction_code(['values'=>['S'=>'Авто Клиента']])==='client_vehicle'
    && workspace_ezz_restriction_code(['values'=>[]])==='no_carrier'
    && !workspace_trip_client_vehicle('Авто Клиента Плюс',['S'=>'Авто Клиента'])
    && !workspace_trip_client_vehicle('Другой',['B'=>'Авто Клиента','S'=>'Авто Клиента']),
    'Сверяем перевозчика по справочнику или сохранённому S без поиска по подстроке');
$vehicleRecord=['id'=>45,'values_json'=>'{"S":"Авто Клиента"}'];
$clientVehicleOnly=workspace_trip_etrn_client_vehicle([],$vehicleRecord,[]);
expect_etrn($clientVehicleOnly && !workspace_trip_etrn_client_vehicle([],$vehicleRecord,[45=>'Другой'])
    && workspace_trip_etrn_not_required(null,false,$clientVehicleOnly)
    && workspace_trip_etrn_not_required(['phase'=>'discarded'],false,$clientVehicleOnly)
    && !workspace_trip_etrn_not_required(null,false,false)
    && !workspace_trip_etrn_not_required(null,true,$clientVehicleOnly),
    'Для авто клиента сохраняем отмену и скрываем готовность без документа');
foreach (['linked','external','local','pending','sent'] as $phase) {
    expect_etrn(!workspace_trip_etrn_not_required(['phase'=>$phase],false,$clientVehicleOnly),
        'Сохраняем статус документа при смене перевозчика: '.$phase);
}

foreach (['driverInn'=>'12 цифр','carrierKpp'=>'9 цифр','destinationZip'=>'6 цифр','loadingArrival'=>'дату и время'] as $name=>$expectation) {
    try {
        workspace_trip_etrn_validate_draft_field($name,'?');
        throw new RuntimeException('Invalid field accepted: '.$name);
    } catch (ApiError $problem) {
        expect_etrn(($problem->details['field']??null)===$name && str_contains($problem->publicMessage,$expectation),
            'An invalid field must include its label, hint and focus target: '.$name);
    }
}
foreach (WORKSPACE_ETRN_SIGNING_TIME_FIELDS as $name) {
    $labels=WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS;
    expect_etrn(str_contains(workspace_trip_etrn_signing_time_errors([])[$name],$labels[$name][0]),'Name each missing loading time.');
}
foreach ([401=>'вход',403=>'права',429=>'запрос',503=>'позже'] as $status=>$expected) {
    $problem=new IntegrationServiceError('network','hidden fixture data',$status);
    $notice=workspace_trip_etrn_profile_problem($problem);
    expect_etrn(str_contains($notice,$expected) && !str_contains($notice,'fixture'),'Certificate lookup hint '.$status);
}
foreach ([400,401,402,403,404,409,422,429,503] as $status) {
    $notice=workspace_trip_etrn_kontur_send_error(new IntegrationServiceError('network','hidden fixture data',$status));
    expect_etrn(!str_contains($notice,'ЭЗЗ') && !str_contains($notice,'fixture'),'Send T1 without leaking EZZ or transport debug output.');
}

$signedFields=['loadingPlan'=>'2026-12-22T09:15','driverLicenseNumber'=>'123456','redirectPhone'=>''];
expect_etrn(workspace_trip_etrn_kontur_signing_restricted($signedFields,['loadingPlan'=>[]],false),
    'Signing cannot return a draft containing a hidden driver license number.');
expect_etrn(!workspace_trip_etrn_kontur_signing_restricted($signedFields,['loadingPlan'=>[],'driverLicenseNumber'=>[]],false),
    'An empty optional field does not prevent signing.');
expect_etrn(workspace_trip_etrn_kontur_signing_restricted(['loadingPlan'=>'2026-12-22T09:15'],['loadingPlan'=>[]],true),
    'Signing cannot return hidden observer details.');

expect_etrn(workspace_trip_etrn_document_containers('5895 / abcu 1234567','ABCU1234567_1')===['ABCU1234567'],
    'Old numbers can embed the same normalized container in the waybill and order.');
expect_etrn(workspace_trip_etrn_document_containers('ABCU1234567_XYZU7654321')===['ABCU1234567','XYZU7654321'],
    'Multiple container numbers require inspection.');
expect_etrn(workspace_trip_etrn_document_containers('ABCU12345678')===[],
    'Do not treat a longer number as a container.');
expect_etrn(workspace_trip_etrn_document_containers('ABCU12345678 / XYZU7654321')===['XYZU7654321'],
    'Keep searching after an unrelated longer number.');
foreach (['2026-12-25'=>false,'2026-12-26'=>true,'2027-01-02'=>true,'2027-01-09'=>true,'2027-01-10'=>false] as $day=>$matches) {
    expect_etrn(workspace_trip_etrn_match_day($day,'2027-01-02')===$matches,"Inclusive seven-day matching across years: $day");
}
expect_etrn(!workspace_trip_etrn_match_day(null,'2027-01-02'),'A trip needs a date to match');
expect_etrn(workspace_trip_etrn_effective_issuer(null,false)==='dltk'
    && workspace_trip_etrn_effective_issuer('client',false)==='client'
    && workspace_trip_etrn_effective_issuer('dltk',true)==='client',
    'Issuer defaults to DLTK, preserves a manual choice and keeps incoming-only clients incoming');
$signedVehicles=[
    'tractor'=>['plate'=>'А187АА77','ownership'=>'1','weight'=>'20.00'],
    'trailer'=>['plate'=>'АА187577','ownership'=>'3','weight'=>'25.00','volume'=>'100.00'],
];
$assignedTransport=['vehicle'=>'A 187 AA 77','trailer'=>'РР187577','trailerModel'=>'Марка из рейса'];
[$merged,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,true,true,true);
expect_etrn($merged===['vehicle'=>'А 187 АА 77','vehicleOwnership'=>'1','vehicleMaxWeight'=>'20.00',
    'trailer'=>'АА1875 77','trailerOwnership'=>'3','trailerMaxWeight'=>'25.00','trailerCapacity'=>'100.00']
    && in_array('trailerModel',$clear,true) && !in_array('vehicleModel',$clear,true),
    'Prefer signed plates and preserve fallback properties only for the same vehicle.');
$signedVehicles['trailer']=[];
$signedVehicles['dispatchValues']=['driver'=>'Другой Тестовый Водитель','tractor'=>'А187АА77','trailer'=>''];
$signedVehicles['driverDetails']=['phones'=>['+79000001875'],'licenseSeries'=>'7700','licenseNumber'=>'000123'];
$assignedTransport+=['driver'=>'Первый Тестовый Водитель','driverLicenseDate'=>'2022-01-01'];
[$merged,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,true,true,true);
$merged+=array_diff_key($assignedTransport,array_fill_keys($clear,true));
expect_etrn($merged['trailer']==='РР187577' && $merged['trailerModel']==='Марка из рейса'
    && $merged['driver']==='Другой Тестовый Водитель'
    && workspace_fleet_phone_number($merged['driverPhone'])===workspace_fleet_phone_number('+79000001875')
    && $merged['driverLicenseSeries']==='7700' && $merged['driverLicenseNumber']==='000123'
    && !isset($merged['driverLicenseDate']),
    'Keep the omitted trailer and use the signed driver while clearing another driver’s credentials.');
expect_etrn(workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,false,false,true,true)===[[],[]],
    'A hidden driver or vehicle does not expose T2 values.');
[$limited]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,false,false,false);
expect_etrn($limited===['driver'=>'Другой Тестовый Водитель'],'Respect phone and driver-document permissions.');
$signedVehicles['driverDetails']['licenseDate']='15.06.2024';
[$signedDate,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,false,true,true);
expect_etrn($signedDate['driverLicenseDate']==='2024-06-15' && in_array('driverLicenseDate',$clear,true),
    'Replace a previous driver’s date with the date from the signed reply.');
[$limited]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,false,true,false);
expect_etrn(!isset($limited['driverLicenseDate']),'Apply the existing licence permissions to the signed date.');
$signedVehicles['driverDetails']['licenseDate']='31.02.2024';
[$invalidDate]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,false,true,true);
expect_etrn(!isset($invalidDate['driverLicenseDate']) && $invalidDate['driverLicenseNumber']==='000123',
    'Ignore an invalid signed date and retain the other valid licence fields.');
$signedVehicles['driverDetails']=['licenseSeries'=>'9900'];
$assignedTransport['driver']='Другой Тестовый Водитель';
$assignedTransport['driverLicenseSeries']='7700';
[$partial,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,false,true,true);
expect_etrn(!isset($partial['driverLicenseSeries']) && in_array('driverLicenseNumber',$clear,true)
    && in_array('driverPhone',$clear,true),'Do not join partial licence details or use credentials of another driver with the same name.');
unset($assignedTransport['driverLicenseSeries']);
[$hidden,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$assignedTransport,true,false,true,false);
expect_etrn($hidden===['driver'=>'Другой Тестовый Водитель'] && in_array('driverPhone',$clear,true),
    'Do not reuse contact details of a same-name driver when the signed licence cannot be compared.');
$sameNameDriver=$assignedTransport+['driverPhone'=>'+79000001987','driverInn'=>'123456789012'];
$signedVehicles['driverDetails']=['licenseSeries'=>'9900','licenseNumber'=>'000123'];
[$signedDriver,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$sameNameDriver,true,false,true,true);
expect_etrn($signedDriver['driverLicenseNumber']==='000123' && in_array('driverPhone',$clear,true)
    && in_array('driverInn',$clear,true),'A new licence with no matching trip licence must clear the old driver’s contact and INN.');
$sameNameDriver+=['driverLicenseSeries'=>'9900','driverLicenseNumber'=>'000123'];
[$signedDriver,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$sameNameDriver,true,false,true,true);
expect_etrn($clear===[],'The same full licence preserves the existing driver details.');
unset($signedVehicles['driverDetails']['licenseNumber']);
[$signedDriver,$clear]=workspace_trip_etrn_signed_dispatch_fields($signedVehicles,$sameNameDriver,true,false,true,true);
expect_etrn(!isset($signedDriver['driverLicenseSeries']) && in_array('driverPhone',$clear,true)
    && in_array('driverInn',$clear,true),'A matching series alone must not confirm the driver’s identity.');

$assigned=['vehicle'=>'А187АА77','vehicleType'=>'Седельный тягач','trailer'=>'АА187577','trailerType'=>'Полуприцеп'];
[$equipment,,,, $defaults]=workspace_trip_etrn_effective_fields($assigned,[],[],[]);
expect_etrn($defaults===array_diff_key(WORKSPACE_ETRN_TRANSPORT_DEFAULTS,WORKSPACE_ETRN_FIXED_TRACTOR)
    && $equipment===$assigned+WORKSPACE_ETRN_FIXED_TRACTOR+$defaults,
    'Assigned transport gets the fixed tractor fields and remaining transport defaults');
[$equipment]=workspace_trip_etrn_effective_fields($assigned+[
    'vehicleOwnership'=>'4','vehicleMaxWeight'=>'21','trailerOwnership'=>'3','trailerMaxWeight'=>'36',
],[],[],[],['trailerMaxWeight'=>'38']);
expect_etrn($equipment['vehicleOwnership']==='4' && $equipment['vehicleMaxWeight']==='21'
    && $equipment['trailerOwnership']==='3' && $equipment['trailerMaxWeight']==='38',
    'Confirmed fields and manual edits override the defaults');
[$equipment,,,, $defaults]=workspace_trip_etrn_effective_fields($assigned,[],[],[],
    ['vehicleType'=>'Грузовой автомобиль','vehicleCapacity'=>'80','trailer'=>'','vehicleOwnership'=>'3']);
expect_etrn($defaults===['vehicleMaxWeight'=>'14'] && $equipment['vehicleOwnership']==='3' && $equipment['vehicleMaxWeight']==='14'
    && $equipment['vehicleType']==='Седельный тягач' && $equipment['vehicleCapacity']==='0',
    'Changing the assignment cannot override fixed fields and removes the trailer defaults');
$otherTractor=array_replace($assigned,['vehicleType'=>'Грузовой автомобиль','vehicleCapacity'=>'62','trailerCapacity'=>'80']);
[$equipment,$previous]=workspace_trip_etrn_effective_fields($otherTractor,['vehicleCapacity'=>'current'],
    ['vehicleCapacity'=>'85'],['manualSources'=>['vehicleCapacity'=>'old']]);
expect_etrn($equipment['vehicleType']==='Седельный тягач' && $equipment['vehicleCapacity']==='0'
    && $equipment['vehicleMaxWeight']==='14' && $equipment['trailerCapacity']==='80' && !isset($previous['vehicleCapacity']),
    'Use the weight default when signed T2 supplies a vehicle type but no weight.');
[$equipment]=workspace_trip_etrn_effective_fields($otherTractor+['vehicleMaxWeight'=>'17.5'],[],[],[]);
expect_etrn($equipment['vehicleMaxWeight']==='17.5','Keep a weight supplied by signed T2.');
[$equipment]=workspace_trip_etrn_effective_fields($assigned,[],['vehicleType'=>'Грузовой автомобиль'],
    ['partyIdentities'=>['vehicleType'=>hash('sha256',wjson($assigned['vehicle']))]]);
expect_etrn($equipment['vehicleType']==='Седельный тягач' && $equipment['vehicleCapacity']==='0'
    && $equipment['vehicleMaxWeight']==='14',
    'A legacy manual type does not suppress the tractor weight default.');
[$equipment]=workspace_trip_etrn_effective_fields([],[],[],[]);
expect_etrn($equipment===WORKSPACE_ETRN_FIXED_TRACTOR,'The fixed fields are available before a plate is assigned');
[$equipment]=workspace_trip_etrn_effective_fields($otherTractor,[],[],[],fixTractor:false);
expect_etrn($equipment['vehicleType']==='Грузовой автомобиль' && $equipment['vehicleCapacity']==='62',
    'Pending documents continue to use their existing transport inputs');
[$equipment]=workspace_trip_etrn_effective_fields($assigned,[],[],[],useTransportDefaults:false);
expect_etrn($equipment===$assigned,'A view outside preparation does not present default transport properties as facts');

$sentEzz=[
    'cargoName'=>'Груз из заявки','cargoPlaces'=>'42','cargoGross'=>'24918','cargoNet'=>'22000',
    'supplyTime'=>'2026-12-22T18:00','vehicleType'=>'Седельный автопоезд','vehicleWeight'=>'21','vehicleVolume'=>'90',
    'shipperInn'=>'7700000001','shipperPhone'=>'+7 900 000 00 04','senderParticipant'=>'2BM-EXAMPLE',
    'carrierInn'=>'770000000002','carrierPhone'=>'Не указан','recipientParticipant'=>'2BM-CARRIER',
    'points'=>[['address'=>'Учебная погрузка'],['address'=>'Учебная выгрузка']],
];
$sentStamp=['contractParties'=>['shipperKpp'=>'770001001'],'planDefaults'=>['supplyTime'=>'2026-12-22T18:00']];
$tripFields=['cargoName'=>'Название из рейса','gross'=>'24000','consignorInn'=>'7700000001',
    'consignorKpp'=>'770001001','carrierInn'=>'770000000002'];
$route=['deliveries'=>[]];
$defaults=workspace_trip_etrn_sent_ezz_fields($sentEzz,$sentStamp,$tripFields,$route,['C'=>'с 18 до 20 - 22.12.26']);
expect_etrn($defaults===['origin'=>'Учебная погрузка','destination'=>'Учебная выгрузка','loadingPlan'=>'2026-12-22T18:00',
    'cargoPlaces'=>'42','net'=>'22000','vehicleType'=>'Седельный автопоезд','consignorPhone'=>'+7 (900) 000 00 04',
    'consignorEdo'=>'2BM-EXAMPLE','carrierEdo'=>'2BM-CARRIER'],
    'Sent T1 supplies missing equivalents without waiting for a carrier reply or inventing assigned equipment');
$changed=workspace_trip_etrn_sent_ezz_fields($sentEzz,$sentStamp,
    array_replace($tripFields,['gross'=>'21000','consignorKpp'=>'770002001']),['deliveries'=>['A','B']],
    ['C'=>'с 10 до 12 - 23.12.26','E'=>'Другой терминал','K'=>'Несколько точек']);
expect_etrn($changed===['cargoPlaces'=>'42','vehicleType'=>'Седельный автопоезд','carrierEdo'=>'2BM-CARRIER'],
    'Changed sources and an incompatible gross preserve the current trip and do not mix the old values');
$fromContainer=$sentStamp+['selections'=>['cargoLength'=>['keys'=>['cargoPlaces','cargoLength']]]];
$defaults=workspace_trip_etrn_sent_ezz_fields($sentEzz,$fromContainer,$tripFields,$route,[],['carrier'=>'2BE']);
expect_etrn(!isset($defaults['cargoPlaces']) && !isset($defaults['carrierEdo']),
    'One selected container is not a cargo count and a different operator does not supply an EDO ID');

expect_etrn(workspace_trip_etrn_readiness([
    'cargoPlaces'=>['required'=>true,'value'=>'3'],
    'gross'=>['required'=>true,'value'=>''],
    'net'=>['required'=>false,'value'=>''],
],[])===50,'Readiness counts applicable required fields');
expect_etrn(workspace_trip_etrn_readiness([
    'cargoPlaces'=>['value'=>'3'],
    'gross'=>['value'=>'1200'],
    'net'=>['value'=>''],
    'loadingArrival'=>['value'=>''],
],['cargoPlaces'=>'3','gross'=>'1200'])===100,'A ready T1 may leave later driver events and optional net weight empty');
expect_etrn(workspace_trip_etrn_readiness([
    'gross'=>['required'=>true,'value'=>'1000'],
    'net'=>['required'=>false,'value'=>'1200'],
],['gross'=>'1000','net'=>'1200'])===0,'Inconsistent weights do not count as complete');

$phoneFields=array_fill_keys(WORKSPACE_ETRN_PHONE_FIELDS,[]);
$phoneValues=workspace_trip_etrn_phone_values(['carrierPhone'=>'+79990000001','driverPhone'=>''], $phoneFields);
foreach ($phoneFields as $name=>$_) {
    $value=$name==='carrierPhone' ? '+79990000001' : WORKSPACE_ETRN_PHONE_NOT_SPECIFIED;
    expect_etrn($phoneValues[$name]===$value,'Keep a source phone and fill a missing phone: '.$name);
    workspace_trip_etrn_validate_draft_field($name,$value);
}
expect_etrn(workspace_trip_etrn_phone_values([],[])===[],'Phone defaults do not add inaccessible fields');
$edits=['carrierPhone'=>'+79990000002','customerPhone'=>''];
[$phones]=workspace_trip_etrn_draft_values($phoneFields,['carrierPhone'=>'+79990000001'],[],[],[],$edits);
expect_etrn($phones['carrierPhone']==='+79990000002' && $phones['customerPhone']===WORKSPACE_ETRN_PHONE_NOT_SPECIFIED,
    'Draft validation uses the typed phone and fills a cleared phone');
$phoneFields=array_map(static fn(string $value): array=>['value'=>$value],$phones);
expect_etrn(workspace_trip_etrn_readiness($phoneFields,$phones+['forwarder'=>'Да','loaderMode'=>'2'])===100,
    'Phone defaults satisfy every applicable phone requirement');

$draftFields=['cargoPlaces'=>['value'=>'3'],'gross'=>['value'=>'1200']];
$draftValues=['cargoPlaces'=>'3','gross'=>''];
expect_etrn(workspace_trip_etrn_draft_readiness($draftFields,$draftValues,[],'',$bad,$missing,$restricted)<100
    && $bad===[] && $missing===['gross'] && $restricted,
    'Draft validation checks effective values and restricts save without exposing hidden required fields');
$routeValues=['origin'=>'г. Березовский, ул. Веерная, д. 26','destination'=>'г. Чехов, ул. Складская, д. 1'];
$routeFields=array_map(static fn(string $value): array=>['value'=>$value],$routeValues);
foreach ([[[],0,['origin','destination']],[['origin'=>$routeValues['origin']],50,['destination']],[$routeValues,100,[]]]
    as [$confirmedAddresses,$readiness,$unconfirmedAddresses]) {
    expect_etrn(workspace_trip_etrn_readiness($routeFields,$routeValues,invalidFields:$bad,missingFields:$missing,
        confirmedAddresses:$confirmedAddresses)===$readiness && $bad===[] && $missing===$unconfirmedAddresses,
        'Each address must exactly match a current directory confirmation when the gate is active');
}
$changedRoute=array_replace($routeValues,['destination'=>'г. Чехов, ул. Складская, д. 2']);
expect_etrn(workspace_trip_etrn_readiness(array_map(static fn(string $value): array=>['value'=>$value],$changedRoute),$changedRoute,
    missingFields:$missing,confirmedAddresses:$routeValues)===50 && $missing===['destination'],
    'Replacing a confirmed address in the form does not inherit the directory confirmation');
$unboundRoute=$routeValues+['destinationAddressCode'=>'00000000-0000-4000-8000-000000000033'];
expect_etrn(workspace_trip_etrn_readiness($routeFields,$unboundRoute,missingFields:$missing,
    confirmedAddresses:['origin'=>$routeValues['origin']])===50 && $missing===['destination']
    && workspace_trip_etrn_readiness($routeFields,$unboundRoute)===100,
    'A free-standing GAR code does not replace the linked directory confirmation or change the legacy readiness helper');
$tripParties=['consignor'=>'','carrier'=>'7700000001','consignee'=>'7700000002'];
$mirrorParties=['consignor'=>['7700000003'],'carrier'=>['7700000001'],'consignee'=>['7700000002']];
expect_etrn(workspace_trip_etrn_mirror_parties_match($tripParties,$mirrorParties,true)
    && !workspace_trip_etrn_mirror_parties_match($tripParties,$mirrorParties,false),
    'Only the scoped incoming lookup can proceed with an empty consignor on the trip');
expect_etrn(!workspace_trip_etrn_mirror_parties_match($tripParties,array_replace($mirrorParties,['carrier'=>['7700000004']]),true)
    && !workspace_trip_etrn_mirror_parties_match($tripParties,array_replace($mirrorParties,['consignor'=>['7700000003','7700000004']]),true)
    && !workspace_trip_etrn_mirror_parties_match($tripParties,array_replace($mirrorParties,['consignor'=>[]]),true),
    'Known conflicting parties and an absent or ambiguous consignor prevent a match');
expect_etrn(workspace_trip_etrn_known_party_conflict(['carrierInn'=>'7700000004'],$mirrorParties)
    && !workspace_trip_etrn_known_party_conflict(['carrierInn'=>'7700000001'],$mirrorParties)
    && !workspace_trip_etrn_known_party_conflict(['carrierInn'=>'не указан'],$mirrorParties)
    && !workspace_trip_etrn_known_party_conflict(['carrierInn'=>'770000000'],$mirrorParties)
    && !workspace_trip_etrn_known_party_conflict(['carrierInn'=>'7700000001'],['carrier'=>['—']])
    && !workspace_trip_etrn_known_party_conflict([],$mirrorParties),
    'Only a known conflicting party eliminates another trip from the window');

expect_etrn(integration_diadoc_cached_access(['oidc'=>['access'=>['broken'],'expires'=>time()+600]])===null,
    'A legacy malformed OAuth value triggers a refresh rather than breaking the form');
expect_etrn(integration_diadoc_cached_access(['oidc'=>['access'=>'demo.access-token','expires'=>time()+600]])==='demo.access-token',
    'A valid current access token can be reused');
try {
    vitrine_require_manual_field(['slug'=>'vyvoz'],'DX');
    throw new RuntimeException('An issuer edit must use the dedicated route');
} catch (ApiError $error) {
    expect_etrn($error->httpStatus===403,'Direct writes to the issuer column are denied');
}

$draftTitle=['title'=>'Т1','status'=>'draft'];
expect_etrn(workspace_trip_etrn_trial_is_initial_draft(['state'=>'new','titles'=>[$draftTitle]]),'Only initial T1 can be discarded');
expect_etrn(!workspace_trip_etrn_trial_is_initial_draft(['state'=>'new','titles'=>[$draftTitle],'unconfirmed'=>true]),'Unconfirmed result cannot be discarded');
expect_etrn(!workspace_trip_etrn_trial_is_initial_draft(['state'=>'new','titles'=>[['title'=>'Т1','status'=>'sent'],$draftTitle]]),'Sent title with a later draft cannot be discarded');
expect_etrn(!workspace_trip_etrn_trial_is_initial_draft(['state'=>'on-the-way','titles'=>[$draftTitle]]),'Transport in progress cannot be discarded');

$statuses=['waiting-driver'=>['name'=>'Ожидаем водителя','color'=>'#D8E6F4']];
expect_etrn(workspace_trip_etrn_cell_status('Выбрать оформителя',$statuses)===['label'=>'Выбрать оформителя','fill'=>''],
    'Choosing the issuer is preparation and does not receive a document status fill');
$firstTitle=['label'=>''];
foreach (['dltk'=>'Оформляет ДЛТК','client'=>'Оформляет клиент','unknown'=>'Оформитель не определён'] as $owner=>$formLabel) {
    expect_etrn(workspace_trip_etrn_form_label($owner,$firstTitle,$owner==='dltk',false)===$formLabel,
        'The first-title form explains '.$owner);
}
expect_etrn(workspace_trip_etrn_cell_label($firstTitle,true,false,'unknown',true)==='Выбрать оформителя'
    && workspace_trip_etrn_cell_label($firstTitle,true,false,'unknown',false)==='Оформитель не определён'
    && workspace_trip_etrn_cell_label($firstTitle,true,false,'client',true)==='Оформляет клиент'
    && workspace_trip_etrn_cell_label($firstTitle,false,false,'unknown',true)==='Т1 не создан'
    && workspace_trip_etrn_cell_label($firstTitle,true,true,'unknown',true)==='Рейс отменён',
    'Show the applicable preparation step and preserve inaccessible and cancelled states');
expect_etrn(workspace_trip_etrn_cell_label(['label'=>'Ждём получателя · Т3'],true,false,'unknown',true)==='Ждём получателя · Т3',
    'An existing title keeps its status in the grid');
expect_etrn(workspace_trip_etrn_cell_status('Ждём водителя · Т4',$statuses,
    ['code'=>'waiting-driver','displayTitle'=>'Т4'])===['label'=>'Ожидаем водителя · Т4','fill'=>'#D8E6F4'],
    'An edited automatic dictionary label retains its title and palette group');
$externalLabel=workspace_trip_etrn_cell_status('Ждём водителя · Т4',$statuses,
    ['code'=>'waiting-driver','displayTitle'=>'Т4']);
expect_etrn(workspace_trip_etrn_grid_status($externalLabel,['phase'=>'external'])===
    ['label'=>'Вне ЛК · Ожидаем водителя · Т4','fill'=>'#D8E6F4','origin'=>'Вне ЛК']
    && workspace_trip_etrn_grid_status(['label'=>'Завершена'],['phase'=>'external'])['label']==='Вне ЛК · Завершена',
    'Only an external waybill gets an origin prefix before the configured status and title');
foreach ([null,'local','pending','discarded','linked'] as $phase) {
    expect_etrn(workspace_trip_etrn_grid_status($externalLabel,$phase===null ? null : ['phase'=>$phase])===$externalLabel,
        'Do not mark an unlinked or locally created waybill as external');
}
foreach (['draft'=>'Жёлтый','checking'=>'Оранжевый','waiting-carrier'=>'Синий','completed'=>'Зелёный',
    'revoked'=>'Красный','signature-error'=>'Красный','delivery-rejected'=>'Красный'] as $code=>$color) {
    expect_etrn(workspace_trip_etrn_status_display($code,'')['fill']===workspace_directory_color($color),
        'Automatic palette group for '.$code);
}

$date='2026-12-15';
$destination='г. Новосибирск, ул. Учебная, д. 2';
foreach ([
    ['г. Москва, ул. Учебная',20,'2026-12-15T00:00'],
    ['г. Химки, Московская область',70,'2026-12-15T00:00'],
    ['ООО "Учебный получатель" Московская обл., г. Ногинск',90,'2026-12-15T00:00'],
    ['ООО «Московская область», г. Тверь',120,'2026-12-14T00:00'],
    [$destination,1000,'2026-12-14T00:00'],
    [$destination,1001,'2026-12-13T00:00'],
    [$destination,2000,'2026-12-13T00:00'],
    [$destination,2001,'2026-12-12T00:00'],
    [$destination,3000,'2026-12-12T00:00'],
    [$destination,3001,''],
    [$destination,'',''],
] as [$address,$distance,$expected]) {
    expect_etrn(workspace_trip_etrn_plan($date,$distance,$address)===$expected,'Incorrect loading date at '.$distance);
}
expect_etrn(workspace_trip_etrn_weights('5 589 / 4580.4')===['4580.4','5589'],'Legacy pair order');
expect_etrn(workspace_trip_etrn_slot_time('с 18 до 21 - 21.12.26')==='2026-12-21T18:00',
    'The supply time comes from the explicit pickup slot');
expect_etrn(workspace_trip_etrn_slot_time('с 00 до 03 - 21.12.26')==='2026-12-21T00:00',
    'Midnight is a real time when explicitly scheduled');
expect_etrn(workspace_trip_etrn_slot_time('20–21/12/26')==='' && workspace_trip_etrn_slot_time('')==='',
    'A date range does not specify a pickup hour');
expect_etrn(workspace_trip_etrn_loading_times('2026-12-22','9:15','с 21 до 00 - 20.12.26')===[
    'loadingPlan'=>'2026-12-22T09:15','loadingArrival'=>'2026-12-20T00:00','loadingDeparture'=>'2026-12-20T00:00',
], 'Take planned date and time from F/G and take only the date from the slot');
expect_etrn(workspace_trip_etrn_loading_times(null,'','31/12/26–01/01/27')===[
    'loadingPlan'=>'','loadingArrival'=>'2026-12-31T00:00','loadingDeparture'=>'2026-12-31T00:00',
], 'Use the first calendar day even across the year boundary');
expect_etrn(workspace_trip_etrn_loading_times('2026-12-22','21:00–22:00','Слот?')===[
    'loadingPlan'=>'2026-12-22T21:00','loadingArrival'=>'','loadingDeparture'=>'',
], 'Take the start from a time interval and leave actual times blank for a slot request');
$loadingTimes=workspace_trip_etrn_loading_times('2026-12-22','9:15','20.12.26');
$draftWithoutTimes=['cargoName'=>'Груз']+array_fill_keys(WORKSPACE_ETRN_SIGNING_TIME_FIELDS,'');
$draftTimeFields=array_map(static fn(string $value): array=>['value'=>$value],$draftWithoutTimes);
expect_etrn(workspace_trip_etrn_readiness($draftTimeFields,$draftWithoutTimes,invalidFields:$bad,missingFields:$missing)===100
    && $bad===[] && $missing===[],'Draft readiness excludes all three signing times.');
expect_etrn(array_keys(workspace_trip_etrn_signing_time_errors($draftWithoutTimes))===WORKSPACE_ETRN_SIGNING_TIME_FIELDS,
    'Signing requires all three dates and times.');
$signingTimes=workspace_trip_etrn_loading_times('2026-12-22','9:15','с 21 до 00 - 20.12.26');
expect_etrn(workspace_trip_etrn_signing_time_errors(array_replace($signingTimes,['loadingArrival'=>'2026-12-20T00:00:00']))===[],
    'Equivalent minute and second precision times pass.');
workspace_trip_etrn_validate_draft_field('loadingArrival','2026-12-20T00:00:00');
workspace_trip_etrn_diadoc_xml(array_replace($signingTimes,['loadingArrival'=>'2026-12-20T00:00:00']));
$reversedTimes=array_replace($signingTimes,['loadingDeparture'=>'2026-12-19T23:59']);
expect_etrn(array_keys(workspace_trip_etrn_signing_time_errors($reversedTimes))===['loadingDeparture'],
    'Reject a departure before arrival when signing.');
try {
    workspace_trip_etrn_kontur_require_signing_times($draftWithoutTimes);
    throw new RuntimeException('An incomplete draft could be signed.');
} catch (ApiError $error) {
    expect_etrn($error->publicCode==='etrn_field' && $error->details['field']==='loadingPlan','The signing API requires the plan.');
}
$arrivalEdit=['loadingArrival'=>'2026-12-20T08:30'];
[$effective]=workspace_trip_etrn_effective_fields($loadingTimes,[],[],[],$arrivalEdit);
expect_etrn($effective['loadingDeparture']===$arrivalEdit['loadingArrival'],'Default departure follows arrival on the server');
foreach (['2026-12-20T00:00',''] as $departure) {
    [$effective]=workspace_trip_etrn_effective_fields($loadingTimes,[],['loadingDeparture'=>$departure],
        ['partyIdentities'=>['loadingDeparture'=>hash('sha256',wjson(''))]],$arrivalEdit);
    expect_etrn($effective['loadingDeparture']===$departure,'Preserve explicitly saved departure, including an empty field');
}
expect_etrn(workspace_trip_etrn_weights('4580,400 / 5589')===['4580.4','5589'],'Typed pair order');
expect_etrn(workspace_trip_etrn_weights('4500')===['4500',''],'Standalone net');
expect_etrn(workspace_trip_etrn_weights('— / 5000')===['','5000'],'Standalone gross');
expect_etrn(workspace_trip_etrn_weights('— / 18 300')===['','18300'],'The gross-only format must not fill net');
expect_etrn(workspace_trip_etrn_trip_gross('12 800','9100')==='12800','Use the separate trip gross when AI contains only net');
expect_etrn(workspace_trip_etrn_trip_gross('12 800,25','9100')==='12800.25','Preserve decimals from the trip gross field');
expect_etrn(workspace_trip_etrn_trip_gross('9000','9100')==='','A gross smaller than net requires review');
expect_etrn(workspace_trip_etrn_trip_gross('12 000 / 12 800','9100')==='','The trip gross fallback only accepts one weight');
$massSources=['gross'=>'12800','net'=>'9100'];
$massStamps=workspace_trip_etrn_manual_sources($massSources,['values_json'=>wjson(['AI'=>'9100','J'=>'12800'])],['deliveries'=>[]]);
[$values,$previous]=workspace_trip_etrn_effective_fields($massSources,$massStamps,['gross'=>''],[]);
expect_etrn($values['gross']==='12800' && $previous['gross']==='','A legacy empty draft field must not mask fallback gross');
[$values,$previous]=workspace_trip_etrn_effective_fields($massSources,$massStamps,['gross'=>'13500'],[]);
expect_etrn($values['gross']==='13500' && !isset($previous['gross']),'Keep an explicit legacy weight without a source stamp');
$updatedMassSources=['gross'=>'15000','net'=>'9100'];
$updatedMassStamps=workspace_trip_etrn_manual_sources($updatedMassSources,
    ['values_json'=>wjson(['AI'=>'9100 / 15000','J'=>'12800'])],['deliveries'=>[]]);
[$values,$previous]=workspace_trip_etrn_effective_fields($updatedMassSources,$updatedMassStamps,
    ['gross'=>'13500'],['manualSources'=>$massStamps]);
expect_etrn($values['gross']==='15000' && $previous['gross']==='13500','Changed weights expose the prior manual gross for review');
expect_etrn(workspace_trip_etrn_party('Организация ИНН 7700000001 КПП 770001001',['B'=>'7700000001','C'=>''])['kpp']
    ==='770001001','Use explicit trip KPP when the directory field is empty');
expect_etrn(workspace_trip_etrn_party('Организация ИНН 7700000001 КПП 770001001',['B'=>'7700000002','C'=>''])['kpp']
    ==='','Never carry over KPP from a label with a different INN');
foreach (['25'=>'25','1 место'=>'1','4 места'=>'4','1 234 мест'=>'1234','2+5 мест'=>'','по 10 мест'=>'','0'=>'','100 000 000 мест'=>''] as $raw=>$count) {
    expect_etrn(workspace_trip_etrn_cargo_places((string)$raw)===$count,'Incorrect cargo count for '.$raw);
}
expect_etrn(workspace_trip_etrn_validate_field('loadingPlan','2026-12-14T00:00')!=='','Valid loading datetime');
expect_etrn(workspace_trip_etrn_weight_number('9 450,125')===9450.125,'Decimal weight within bounds');
expect_etrn(workspace_trip_etrn_weight_number('50 000,001')===null,'Decimal weight above upper bound');
$cargo=['cargoInfo'=>['cargoItems'=>[['numberOfCargoSpaces'=>227,
    'plannedWeight'=>['gross'=>['unit'=>'kilograms','value'=>14530]]]],'declaredCargo'=>['totalNumberCargoSpaces'=>1]]];
expect_etrn(workspace_trip_etrn_kontur_cargo($cargo)===['cargoPlaces'=>'227','gross'=>'14530'],'Cargo line count and weight without invented net');
$numbered=['number'=>'TEST1234567_00001','order_number'=>'TEST1234567_00001','etrn_uid'=>'11111111-1111-4111-8111-111111111111'];
$route=['waybillDocument'=>['number'=>$numbered['number']],'status'=>'onTheWay','routePoints'=>[['type'=>'loading'],['type'=>'unloading']]];
expect_etrn(workspace_trip_etrn_numbered_loading_allowed('TEST1234567',$numbered,$route),'Allow a first numbered waybill');
$waitingForCarrier=['status'=>'waybillReceptionWaitCarrierSignature']+$route;
expect_etrn(!workspace_trip_etrn_numbered_loading_allowed('TEST1234567',$numbered,$waitingForCarrier)
    && workspace_trip_etrn_numbered_loading_allowed('TEST1234567',$numbered,$waitingForCarrier,true),
    'Only a saved draft may check a competing numbered T1 while waiting for the carrier');
foreach (['waybillReceptionWaitConsignorConfirmation','archived','draftDeleted','revoked','unknown'] as $inactive) {
    expect_etrn(!workspace_trip_etrn_numbered_loading_allowed('TEST1234567',$numbered,['status'=>$inactive]+$route,true),
        'An unsigned or inactive competitor does not replace a draft');
}
expect_etrn(!workspace_trip_etrn_numbered_loading_allowed('TEST1234567',$numbered,
    ['hasUnsignedReceptionRevision'=>true]+$waitingForCarrier,true),'Pending correction keeps the draft protected');

foreach (['number'=>'TEST1234567_00002','order_number'=>'TEST9876543_00001','etrn_uid'=>null] as $field=>$value) {
    expect_etrn(!workspace_trip_etrn_numbered_loading_allowed('TEST1234567',[$field=>$value]+$numbered,$route),
        'Ambiguous numbered waybill: '.$field);
}
foreach (['TEST1234567 extra','prefix TEST1234567_00001','123','TEST1234567_000010','TEST1234567_00001_2'] as $badNumber) {
    expect_etrn(!workspace_trip_etrn_numbered_loading_allowed('TEST1234567',['number'=>$badNumber]+$numbered,$route),
        'Do not match by a container in the order alone: '.$badNumber);
}
foreach (['waybillDocument'=>['number'=>'TEST9876543_00001'],'status'=>'Archived','isTest'=>true,'isTrashed'=>true,
    'hasUnsignedReceptionRevision'=>true,'hasUnsignedDeliveryRevision'=>true,
    'routePoints'=>[...$route['routePoints'],['type'=>'unloading']]] as $field=>$value) {
    expect_etrn(!workspace_trip_etrn_numbered_loading_allowed('TEST1234567',$numbered,[$field=>$value]+$route),
        'An unsafe or ambiguous route cannot use the numbered fallback: '.$field);
}
$loading=['vehicles'=>['currentVehicle'=>['vehicle'=>['registrationNumber'=>'Т974ВК997']]],
    'routePoints'=>[['type'=>'loading','actionStartedAt'=>'2026-12-12T21:15:00Z']]];
expect_etrn(workspace_trip_etrn_loading_day($loading,'с 10 до 12 - 13.12.26','T 974 BK 997')==='2026-12-13',
    'Loading day in Moscow and normalized vehicle');
expect_etrn(workspace_trip_etrn_loading_day($loading,'с 10 до 12 - 12.12.26','T 974 BK 997')===null,'Different loading day');
expect_etrn(workspace_trip_etrn_loading_day($loading,'с 10 до 12 - 13.12.26','T 111 BK 997')===null,'Different assigned vehicle');
$invalidLoading=$loading;
$invalidLoading['routePoints'][0]['actionStartedAt']='2026-12-12T24:15:00Z';
expect_etrn(workspace_trip_etrn_loading_day($invalidLoading,'с 10 до 12 - 13.12.26','T 974 BK 997')===null,
    'Invalid loading time must not roll over into the next Moscow day');
expect_etrn(workspace_trip_etrn_license_fields('10 20 № 000123','01.06.2022')===['driverLicenseSeries'=>'1020',
    'driverLicenseNumber'=>'000123','driverLicenseDate'=>'2022-06-01'],'Keep a numerical license and leading zero');
expect_etrn(workspace_trip_etrn_license_fields('АБ 00001234','01.06.2022')===['driverLicenseSeries'=>'АБ',
    'driverLicenseNumber'=>'00001234','driverLicenseDate'=>'2022-06-01'],'Keep a letter series and the entire number');
expect_etrn(workspace_trip_etrn_license_fields('неоднозначный номер','01.06.2022')===['driverLicenseDate'=>'2022-06-01'],
    'A known license issue date is independent of parsing the number');
$address='127000, Москва, ул. Учебная, д. 7, стр. 2';
$building=['address'=>'127000, г Москва, ул Учебная, д 7 стр 2','fias_level'=>'8','fias_id'=>'qa-house',
    'house'=>'7','block'=>'2','block_type'=>'стр','postal_code'=>'127000','region_kladr_id'=>'7700000000000',
    'city'=>'г Москва','settlement'=>null,'street'=>'ул Учебная'];
expect_etrn(workspace_trip_etrn_address_details($address,[$building])===['Zip'=>'127000','Region'=>'77',
    'City'=>'г Москва','Street'=>'ул Учебная','Building'=>'7 стр 2'],'Resolve an exact normalized address');
$withDistrict=['address'=>'127000, город Москва, Учебный район, улица Учебная, дом 7 строение 2',
    'city_district'=>'Учебный район']+$building;
expect_etrn(workspace_trip_etrn_dadata_suggestion_address([
    'address'=>'127000, г Москва, Очаково-Матвеевское р-н, ул Учебная, д 7 стр 2, кв. 6',
    'city_district'=>'р-н Очаково-Матвеевское','flat'=>'6',
]+$building)==='127000, г Москва, ул Учебная, д 7 стр 2',
    'Moscow ETRN suggestions keep the building and remove the named district and matched apartment.');
expect_etrn(workspace_trip_etrn_dadata_suggestion_address([
    'address'=>'127000, г Москва, р-н Кунцево, ул Учебная, д 7, корп 2',
    'city_district'=>'Кунцево район',
]+$building)==='127000, г Москва, ул Учебная, д 7, корп 2',
    'Moscow ETRN suggestions recognize the other district spelling and preserve a separate block.');
foreach (['50'=>'Московская обл','40'=>'Калужская обл'] as $region=>$label) {
    $regional='143999, '.$label.', Учебный р-н, г Учебный, ул Учебная, д 7, кв 6';
    expect_etrn(workspace_trip_etrn_dadata_suggestion_address([
        'address'=>$regional,'city'=>'г Учебный','region_kladr_id'=>$region.'00000000000',
        'city_district'=>'Учебный р-н','flat'=>'6',
    ]+$building)===$regional,'ETRN suggestions preserve regional districts and other address parts outside Moscow.');
}
$differentApartment='127000, г Москва, р-н Другой, ул Учебная, д 7, кв. 8';
expect_etrn(workspace_trip_etrn_dadata_suggestion_address([
    'address'=>$differentApartment,'city_district'=>'Кунцево район','flat'=>'6',
]+$building)===$differentApartment,'Only a district and an apartment backed by the structured suggestion may be removed.');
expect_etrn(workspace_trip_etrn_address_details($address,[$withDistrict])===workspace_trip_etrn_address_details($address,[$building]),
    'DaData may add a separately identified administrative district');
expect_etrn(workspace_trip_etrn_address_details(str_replace('Москва,','Москва, Другой район,',$address),[$withDistrict])===[],
    'An explicit different district is not an address match');
expect_etrn(workspace_trip_etrn_address_details($address,[['address'=>str_replace('д 7','д 8',$building['address'])]+$building])===[],
    'A different house is not an address match');
expect_etrn(workspace_trip_etrn_address_details($address,[$building,['fias_id'=>'qa-other-house']+$building])===[],
    'Different building identities are ambiguous');
$terminalAddress='143999, Россия, Московская обл., Учебный р-н. пгт. Учебный, ул. Складская, стр. 2А';
expect_etrn(workspace_trip_etrn_explicit_address_parts($terminalAddress)===['City'=>'пгт. Учебный','Street'=>'ул. Складская',
    'Building'=>'стр. 2А','Region'=>'50'],'Directory address includes explicitly named settlement, street and structure');
$unloadAddress='143999, МО, Учебный, п. Учебный, ул. Складская, д 30';
$unloadBuilding=['address'=>'143999, Московская обл, г Другой, поселок Учебный, ул Складская, д 30',
    'postal_code'=>'143999','region_kladr_id'=>'5000000000000','house'=>'30','block'=>null,'city'=>'г Другой',
    'settlement'=>'поселок Учебный','street'=>'ул Складская']+$building;
$otherHouse=['address'=>str_replace('д 30','д 30Б',$unloadBuilding['address']),'house'=>'30Б']+$unloadBuilding;
expect_etrn(workspace_trip_etrn_address_details($unloadAddress,[$otherHouse,$unloadBuilding])['Building']==='30',
    'The normalized suggestion must match settlement, street and complete house number');
expect_etrn(workspace_trip_etrn_address_details($unloadAddress,[$unloadBuilding,['fias_id'=>'qa-other-house']+$unloadBuilding])===[],
    'A directory address cannot disambiguate equal house parts with different FIAS identifiers');
$differentDistrict=['area'=>'Другой район','address'=>str_replace('г Другой','Другой район, г Другой',$unloadBuilding['address'])]+$unloadBuilding;
expect_etrn(workspace_trip_etrn_address_details(str_replace('МО, Учебный,','МО, Учебный район,',$unloadAddress),[$differentDistrict])===[],
    'Spelling normalization does not accept a conflicting explicitly named district');
$siteAddress='249999, Учебная область, Тестовый район, с. Учебное, Северная промышленная зона, вл. 6';
$siteBuilding=['address'=>'249999, Учебная обл, Тестовый р-н, село Учебное, тер Северная промышленная зона, влд 6',
    'postal_code'=>'249999','region_kladr_id'=>'4000000000000','fias_level'=>'65','house'=>'6','block'=>null,
    'city'=>null,'settlement'=>'тер Северная промышленная зона (село Учебное)','street'=>null]+$building;
$nearbyBuilding=['address'=>$siteBuilding['address'].' стр 1','fias_level'=>'8','block'=>'1']+$siteBuilding;
expect_etrn(workspace_trip_etrn_address_details($siteAddress,[$siteBuilding,$nearbyBuilding])===['Zip'=>'249999',
    'Region'=>'40','City'=>'с. Учебное','Street'=>'Северная промышленная зона','Building'=>'6'],
    'An exact territory estate is accepted while a neighboring structure is ignored');
expect_etrn(workspace_trip_etrn_address_details(str_replace('Тестовый район','Другой район',$siteAddress),[$siteBuilding])===[],
    'A territorial lookup requires the exact source district');
expect_etrn(workspace_trip_etrn_address_details($siteAddress,[['house'=>'19']+$siteBuilding])===[],
    'The provider house number must agree with the text of the estate');
$districtAddress='143999 г.о. Учебный, д. Тестовая, тер. промышленного парка Тестовый, д. 4, стр. 2';
$districtBuilding=['address'=>'143999, Московская обл, г Учебный, деревня Тестовая, тер промышленного парка Тестовый, д 4 стр 2',
    'postal_code'=>'143999','region'=>'Московская обл','region_kladr_id'=>'5000000000000',
    'city'=>'г Учебный','settlement'=>'деревня Тестовая','street'=>null,'house'=>'4','block'=>'2']+$building;
$swappedBuilding=['address'=>str_replace('д 4 стр 2','д 2 стр 4',$districtBuilding['address']),
    'house'=>'2','block'=>'4','fias_id'=>'qa-other-building']+$districtBuilding;
expect_etrn(workspace_trip_etrn_address_details($districtAddress,[$swappedBuilding,$districtBuilding])===['Zip'=>'143999',
    'Region'=>'50','City'=>'д. Тестовая','Street'=>'промышленного парка Тестовый','Building'=>'4 стр 2'],
    'Match the same city and urban district when the verified region is absent from the source');
expect_etrn(workspace_trip_etrn_address_details($districtAddress,[$swappedBuilding])===[],
    'Reject a swapped house and structure');
foreach (['г.о. Учебный'=>'г.о. Другой','д. Тестовая'=>'д. Соседняя',
            'парка Тестовый'=>'парка Другой','143999 '=>'143998 '] as $original=>$replacement) {
    expect_etrn(workspace_trip_etrn_address_details(str_replace($original,$replacement,$districtAddress),[$districtBuilding])===[],
        'Reject a different component of a territorial address');
}
expect_etrn(workspace_trip_etrn_address_details(str_replace('143999 ','143999, Калужская обл, ',$districtAddress),[$districtBuilding])===[],
    'An explicitly different region must not be discarded');
expect_etrn(workspace_trip_etrn_address_details($districtAddress,[$districtBuilding,['fias_id'=>'qa-duplicate-building']+$districtBuilding])===[],
    'Different FIAS identifiers remain ambiguous when the territorial parts agree');
$verifiedFias='00000000-0000-4000-8000-000000000003';
$resolved=workspace_trip_etrn_address_details($districtAddress,[['fias_id'=>$verifiedFias]+$districtBuilding],$matchedFias);
expect_etrn($matchedFias===$verifiedFias && workspace_directory_address_valid_for_t1($resolved),
    'Keep the FIAS identifier of the exact building and validate its T1 address fields');
expect_etrn(!workspace_directory_address_valid_for_t1(['Building'=>str_repeat('1',21)]+$resolved),
    'Reject a building value exceeding the published T1 format');
expect_etrn(!workspace_directory_address_valid_for_t1(['City'=>'']+$resolved),
    'An incomplete structured address is not marked confirmed');
expect_etrn(workspace_directory_address_key($districtAddress)!==workspace_directory_address_key(str_replace('стр. 2','стр. 3',$districtAddress)),
    'Editing the source building invalidates the association with the stored address');
$quarterAddress='108999, г Москва, Тестовый р-н, кв-л 63, д 1А стр 2';
$quarterBuilding=['address'=>$quarterAddress,'postal_code'=>'108999','house'=>'1А','street'=>null,
    'settlement'=>'кв-л 63']+$building;
expect_etrn(workspace_trip_etrn_address_details($quarterAddress,[$quarterBuilding])===['Zip'=>'108999','Region'=>'77',
    'City'=>'г Москва','Street'=>'кв-л 63','Building'=>'1А стр 2'],'Use the quarter when the confirmed house has no street');
expect_etrn(workspace_trip_etrn_address_details(str_replace('д 1А ','',$quarterAddress),[$quarterBuilding])===[],
    'A free-standing structure cannot confirm a quarter house');
expect_etrn(workspace_trip_etrn_address_details($quarterAddress,[['block'=>'3']+$quarterBuilding])===[],
    'The provider structure number must agree with the text of the quarter address');
foreach (['проезд Складской','б-р Учебный','наб. Тестовая','Учебная набережная'] as $street) {
    $mixedAddress='108999, г Москва, тер Тестовая, '.$street.', д 23';
    $mixedBuilding=['address'=>$mixedAddress,'postal_code'=>'108999','house'=>'23',
        'block'=>null,'street'=>$street]+$building;
    expect_etrn(workspace_trip_etrn_address_details($mixedAddress,[$mixedBuilding])===['Zip'=>'108999','Region'=>'77',
        'City'=>'г Москва','Street'=>$street,'Building'=>'23'],'Keep a verified street inside a territory: '.$street);
    expect_etrn(workspace_trip_etrn_site_address_parts($mixedAddress)===[],
        'Do not substitute the territory for an explicit street: '.$street);
}
$siteRoad='Подход к терминалу';
$mixedAddress='108999, г Москва, тер Тестовая, '.$siteRoad.', д 23';
$mixedBuilding=['address'=>$mixedAddress,'postal_code'=>'108999','house'=>'23','block'=>null,'street'=>$siteRoad]+$building;
expect_etrn(workspace_trip_etrn_address_details($mixedAddress,[$mixedBuilding])['Street']===$siteRoad,
    'An exact FIAS house with a street still uses the normal matching path');
$garCode='00000000-0000-4000-8000-000000000001';
$garQuarter=['FiasId'=>$garCode,'ZipCode'=>'108999','RegionCode'=>'77','City'=>['Name'=>'Москва'],
    'District'=>['Abbreviation'=>'р-н','Name'=>'Тестовый'],
    'PlanningStructure'=>['Abbreviation'=>'кв-л','Name'=>'63'],
    'Garhouse'=>['Abbreviation'=>'д','Number'=>'1А','AddAbbreviation1'=>'стр','AddNumber1'=>'2']];
expect_etrn(workspace_trip_etrn_gar_response_code($quarterAddress,$garQuarter)===$garCode,
    'A matching quarter and exact building can use a GAR identifier');
expect_etrn(workspace_trip_etrn_gar_response_code(str_replace('стр 2','стр 3',$quarterAddress),$garQuarter)===''
    && workspace_trip_etrn_gar_response_code(str_replace('кв-л 63','кв-л 36',$quarterAddress),$garQuarter)===''
    && workspace_trip_etrn_gar_response_code(str_replace('108999','108998',$quarterAddress),$garQuarter)===''
    && workspace_trip_etrn_gar_response_code($quarterAddress,['Garhouse'=>[]]+$garQuarter)==='',
    'A different structure, quarter or postal code and a coarse lookup cannot acquire the code');
$parsedKontur=workspace_directory_address_kontur_result($quarterAddress,$garQuarter);
expect_etrn(($parsedKontur['parts']['Building']??null)==='1А стр 2' && ($parsedKontur['konturFiasId']??null)===$garCode,
    'GAR can confirm a directory address independently of DaData');
expect_etrn(workspace_directory_address_kontur_result(str_replace('стр 2','стр 3',$quarterAddress),$garQuarter)===null,
    'The directory address cannot acquire the GAR code of another structure');
$suburbanAddress='249999, Калужская обл, г Учебный, Складское шоссе, д 64';
$garSuburban=['FiasId'=>$garCode,'ZipCode'=>'249999','RegionCode'=>'40',
    'City'=>['Abbreviation'=>'г.','Name'=>'Учебный'],
    'Street'=>['Abbreviation'=>'ш.','Name'=>'Складское'],
    'Garhouse'=>['Abbreviation'=>'д','Number'=>'64']];
$regionGarId='00000000-0000-4000-8000-000000000002';
$readSuburban=static fn(string $query): array=>str_contains($query,',') ? $garSuburban
    : ['FiasId'=>$regionGarId,'RegionCode'=>$query==='Калужская обл' ? '40' : '50','DivisionType'=>0];
$suburban=workspace_trip_etrn_verify_edo_address($suburbanAddress,$readSuburban);
expect_etrn(($suburban['konturFiasId']??null)===$garCode && $suburban['verifiedAddress']===$suburbanAddress,
    'GAR can verify a spelled-out region and a street type with a different word order');
expect_etrn(isset(workspace_trip_etrn_verify_edo_address(str_replace('Калужская','Московская',$suburbanAddress),$readSuburban)['message'])
    && isset(workspace_trip_etrn_verify_edo_address(str_replace('Складское шоссе','Складская улица',$suburbanAddress),$readSuburban)['message'])
    && isset(workspace_trip_etrn_verify_edo_address(str_replace('249999','249998',$suburbanAddress),$readSuburban)['message']),
    'A different region, street type or postcode must still be rejected');
$compoundRegion='Кемеровская область - Кузбасс';
$compoundAddress='652427, '.$compoundRegion.', г Березовский, ул Веерная, д 26, стр 2';
$garCompound=['FiasId'=>$garCode,'ZipCode'=>'652427','RegionCode'=>'42',
    'City'=>['Abbreviation'=>'г','Name'=>'Березовский'],
    'Street'=>['Abbreviation'=>'ул','Name'=>'Веерная'],
    'Garhouse'=>['Abbreviation'=>'д','Number'=>'26','AddAbbreviation1'=>'стр','AddNumber1'=>'2']];
$compoundRegionReply=['FiasId'=>$regionGarId,'RegionCode'=>'42','DivisionType'=>0];
$regionQueries=[];
$readCompound=static function(string $query) use(&$regionQueries,$garCompound,$compoundRegionReply): array {
    $regionQueries[]=$query;
    return str_contains($query,',') ? $garCompound : $compoundRegionReply;
};
$compound=workspace_trip_etrn_verify_edo_address($compoundAddress,$readCompound);
expect_etrn(($compound['konturFiasId']??null)===$garCode && $compound['verifiedAddress']===$compoundAddress
    && $regionQueries===[$compoundAddress,$compoundRegion],
    'The compound region name is resolved after the full address while preserving the original string and building ID');
foreach ([
    ['RegionCode'=>'50']+$compoundRegionReply,
    [],
    ['FiasId'=>$garCode]+$compoundRegionReply,
    ['FiasId'=>'not-a-fias-id']+$compoundRegionReply,
    ['City'=>['Name'=>'Кемерово']]+$compoundRegionReply,
    ['UrbanSettlement'=>['Name'=>'Березовский']]+$compoundRegionReply,
    ['MunicipalDistrict'=>['Name'=>'Березовский']]+$compoundRegionReply,
    ['Stead'=>'12']+$compoundRegionReply,
    ['Garhouse'=>['Number'=>'26']]+$compoundRegionReply,
] as $reply) {
    $unconfirmed=workspace_trip_etrn_verify_edo_address($compoundAddress,
        static fn(string $query): array=>str_contains($query,',') ? $garCompound : $reply);
    expect_etrn(!isset($unconfirmed['konturFiasId']) && str_contains($unconfirmed['message']??'',$compoundRegion),
        'Reject unresolved, foreign or non-region objects even with the same region code');
}
foreach ([['652427','652428'],['Березовский','Другой'],['Веерная','Другая'],['д 26','д 27'],['стр 2','стр 3']]
    as [$correct,$incorrect]) {
    $regionQueries=[];
    $wrong=str_replace($correct,$incorrect,$compoundAddress);
    $unconfirmed=workspace_trip_etrn_verify_edo_address($wrong,$readCompound);
    expect_etrn(!isset($unconfirmed['konturFiasId']) && isset($unconfirmed['message']) && $regionQueries===[$wrong],
        'Do not look up the region when the postcode, locality, street, building or structure differs');
}
$unexpected='652427, г Кемерово, г Березовский, ул Веерная, д 26, стр 2';
$cityReply=['City'=>['Name'=>'Кемерово']]+$compoundRegionReply;
$unexpectedResult=workspace_trip_etrn_verify_edo_address($unexpected,
    static fn(string $query): array=>str_contains($query,',') ? $garCompound : $cityReply);
expect_etrn(str_contains($unexpectedResult['message']??'','«г Кемерово»'),
    'An extra non-region segment is not silently stripped');
$unavailableRegion=workspace_trip_etrn_verify_edo_address($compoundAddress,
    static fn(string $query): array=>str_contains($query,',') ? $garCompound : throw new IntegrationServiceError('test','Unavailable',503));
expect_etrn(str_contains($unavailableRegion['message']??'','Повторите проверку позже'),
    'Preserve the retry message for a region lookup outage');

$dadataHouse=['address'=>$compoundAddress,'house'=>'26','fias_id'=>$garCode,'fias_level'=>'8'];
$suggestionCalls=$addressCodeCalls=[];
$suggestHouse=static function(string $query,int $count) use(&$suggestionCalls,$dadataHouse): array {
    $suggestionCalls[]=[$query,$count];
    return [$dadataHouse];
};
$readByCode=static function(string $query) use(&$addressCodeCalls,$garCode,$garCompound,$compoundRegionReply): array {
    $addressCodeCalls[]=$query;
    return $query===$garCode ? $garCompound : $compoundRegionReply;
};
$checkedByCode=workspace_trip_etrn_verify_edo_address($compoundAddress,$readByCode,$suggestHouse);
expect_etrn(($checkedByCode['konturFiasId']??'')===$garCode && $checkedByCode['verifiedAddress']===$compoundAddress
    && $checkedByCode['parts']['Building']==='26 стр 2'
    && $suggestionCalls===[[$compoundAddress,1]] && $addressCodeCalls===[$garCode,$compoundRegion],
    'Verify the house by the exact DaData GUID and resolve the region name only after matching the building');
$houseFiasCandidate=['house_fias_id'=>$garCode,'fias_level'=>9,'fias_id'=>$regionGarId]+$dadataHouse;
expect_etrn(workspace_trip_etrn_dadata_fias_house($compoundAddress,static fn(): array=>[$houseFiasCandidate])===$garCode,
    'Use the explicit house FIAS ID even when DaData returned an apartment-level FIAS ID');
foreach ([
    ['FiasId'=>$regionGarId]+$garCompound,
    ['Garhouse'=>[]]+$garCompound,
    ['Garhouse'=>['Abbreviation'=>'д','Number'=>'27','AddAbbreviation1'=>'стр','AddNumber1'=>'2']]+$garCompound,
] as $garMismatch) {
    $addressCodeCalls=[];
    $unconfirmed=workspace_trip_etrn_verify_edo_address($compoundAddress,
        static function(string $query) use(&$addressCodeCalls,$garMismatch): array {
            $addressCodeCalls[]=$query;
            return $garMismatch;
        },$suggestHouse);
    expect_etrn(isset($unconfirmed['message']) && !isset($unconfirmed['konturFiasId']) && $addressCodeCalls===[$garCode],
        'Once a precise code is requested, a wrong ID, an incomplete result or a different building cannot be confirmed by direct fallback');
}
foreach ([
    [$dadataHouse,['fias_id'=>$regionGarId]+$dadataHouse],
    [['address'=>str_replace('д 26','д 27',$compoundAddress)]+$dadataHouse],
    [['address'=>str_replace('стр 2','стр 3',$compoundAddress)]+$dadataHouse],
    [['address'=>str_replace('652427','652428',$compoundAddress)]+$dadataHouse],
    [['fias_level'=>'7']+$dadataHouse],
    [['house'=>'']+$dadataHouse],
] as $suggestionsWithoutExactBuilding) {
    $regionQueries=[];
    $direct=workspace_trip_etrn_verify_edo_address($compoundAddress,$readCompound,
        static fn(): array=>$suggestionsWithoutExactBuilding);
    expect_etrn(($direct['konturFiasId']??'')===$garCode && $regionQueries===[$compoundAddress,$compoundRegion],
        'An ambiguous, similar or non-building suggestion falls back to strict full text verification');
}
$regionQueries=[];
$direct=workspace_trip_etrn_verify_edo_address($compoundAddress,$readCompound,
    static fn(): array=>throw new IntegrationServiceError('test','DaData unavailable',503));
expect_etrn(($direct['konturFiasId']??'')===$garCode && $regionQueries===[$compoundAddress,$compoundRegion],
    'DaData unavailability does not block full text GAR verification');

$namedTerritory='142999, д. Учебная, промышленного парка Тестовый, 4 стр 2';
$garTerritory=['FiasId'=>$garCode,'ZipCode'=>'142999','RegionCode'=>'50',
    'Settlement'=>['Abbreviation'=>'д','Name'=>'Учебная'],
    'PlanningStructure'=>['Abbreviation'=>'тер','Name'=>'промышленного парка Тестовый'],
    'Garhouse'=>['Abbreviation'=>'д','Number'=>'4','AddAbbreviation1'=>'стр','AddNumber1'=>'2']];
expect_etrn(workspace_directory_address_kontur_result($namedTerritory,$garTerritory)['konturFiasId']===$garCode &&
    workspace_directory_address_kontur_result(str_replace('4 стр 2','2 стр 4',$namedTerritory),$garTerritory)===null,
    'Match a planning structure by its name while rejecting a swapped house and structure');
$directoryScope=[18,1461,229,true];
$municipalAddress='142450, Московская область, Богородский городской округ, город Старая Купавна, улица Дорожная, дом 15';
$garMunicipal=['FiasId'=>$garCode,'ZipCode'=>'142450','RegionCode'=>'50',
    'MunicipalDistrict'=>['Abbreviation'=>'г.о.','Name'=>'Богородский'],
    'City'=>['Abbreviation'=>'г.','Name'=>'Старая Купавна'],'Street'=>['Abbreviation'=>'ул.','Name'=>'Дорожная'],
    'Garhouse'=>['Abbreviation'=>'д','Number'=>'15']];
expect_etrn(workspace_directory_address_kontur_result($municipalAddress,$garMunicipal)['konturFiasId']===$garCode
    && workspace_directory_address_kontur_result(str_replace('Богородский','Другой',$municipalAddress),$garMunicipal)===null
    && workspace_directory_address_kontur_result(str_replace('улица Дорожная, ','',$municipalAddress),$garMunicipal)===null,
    'Match the full name of the municipal district and keep the street and district checks');
$possession='141870, Московская обл, м.о. Дмитровский, с. Белый Раст, влд 112 стр 1';
$garPossession=['FiasId'=>$garCode,'ZipCode'=>'141870','RegionCode'=>'50',
    'MunicipalDistrict'=>['Abbreviation'=>'м.о.','Name'=>'Дмитровский'],
    'Settlement'=>['Abbreviation'=>'с.','Name'=>'Белый Раст'],
    'Garhouse'=>['Abbreviation'=>'влд','Number'=>'112','AddAbbreviation1'=>'стр','AddNumber1'=>'1']];
$confirmedPossession=workspace_directory_address_kontur_result($possession,$garPossession);
expect_etrn(($confirmedPossession['konturFiasId']??'')===$garCode && $confirmedPossession['parts']['Street']===''
    && workspace_directory_address_kontur_result(str_replace('стр 1','стр 2',$possession),$garPossession)===null,
    'An exact GAR possession can lack a street while a different building is refused');
$cityPossession=str_replace('м.о. Дмитровский','г Дмитров',$possession);
$possessionQueries=[];
$possessionSuggestion=static fn(string $query): array=>[['address'=>$query,'house'=>'112','fias_id'=>$garCode,'fias_level'=>'8']];
$readPossession=static function(string $query) use(&$possessionQueries,$garPossession): array {
    $possessionQueries[]=$query;
    return $garPossession;
};
$dadataPossession=['fias_id'=>$garCode,'fias_level'=>'8','region_kladr_id'=>'5000000000000','divisions'=>[
    'administrative'=>['city'=>['name_with_type'=>'г Дмитров']],
    'municipal'=>['area'=>['name_with_type'=>'м.о. Дмитровский'],'settlement'=>['name_with_type'=>'село Белый Раст']],
]];
$possessionFiasQueries=[];
$findPossession=static function(string $id) use(&$possessionFiasQueries,$dadataPossession): array {
    $possessionFiasQueries[]=$id;
    return [$dadataPossession];
};
$possessed=workspace_trip_etrn_verify_edo_address($cityPossession,$readPossession,$possessionSuggestion,$findPossession);
expect_etrn(($possessed['konturFiasId']??'')===$garCode && $possessed['verifiedAddress']===$cityPossession
    && $possessionQueries===[$garCode] && $possessionFiasQueries===[$garCode],
    'Confirm the extra city against the administrative address returned by the building ID, not against the submitted text');
foreach (['г Яхрома','г Димтров'] as $wrongCity) {
    $possessionQueries=$possessionFiasQueries=[];
    $wrongAddress=str_replace('г Дмитров',$wrongCity,$cityPossession);
    $conflicting=workspace_trip_etrn_verify_edo_address($wrongAddress,$readPossession,$possessionSuggestion,$findPossession);
    expect_etrn(!isset($conflicting['konturFiasId']) && str_contains($conflicting['message']??'',$wrongCity)
        && $possessionQueries===[$garCode] && $possessionFiasQueries===[$garCode],
        'Reject another city or typo even when GAR returns the same valid building and the text suggestions claim a match');
}
foreach ([
    ['fias_id'=>$regionGarId]+$dadataPossession,
    ['region_kladr_id'=>'7700000000000']+$dadataPossession,
    ['divisions'=>array_replace_recursive($dadataPossession['divisions'],
        ['municipal'=>['area'=>['name_with_type'=>'м.о. Другой']]])]+$dadataPossession,
    ['divisions'=>array_replace_recursive($dadataPossession['divisions'],
        ['municipal'=>['settlement'=>['name_with_type'=>'село Другое']]])]+$dadataPossession,
] as $conflictingFias) {
    $conflicting=workspace_trip_etrn_verify_edo_address($cityPossession,$readPossession,$possessionSuggestion,
        static fn(): array=>[$conflictingFias]);
    expect_etrn(!isset($conflicting['konturFiasId']),'Reject an official record with a different GUID, region, municipality or settlement');
}
$possessionQueries=$possessionFiasQueries=[];
$directPossession=workspace_trip_etrn_verify_edo_address($cityPossession,$readPossession,findAddressByFias:$findPossession);
expect_etrn(($directPossession['konturFiasId']??'')===$garCode && $possessionQueries===[$cityPossession]
    && $possessionFiasQueries===[$garCode],
    'In manual mode the official administrative address also comes from the building ID');
expect_etrn(isset(workspace_trip_etrn_verify_edo_address($cityPossession,$readPossession)['message']),
    'Without independent proof, a complete GAR response does not validate the extra city');
$sameNameMunicipality=['MunicipalDistrict'=>['Abbreviation'=>'м.о.','Name'=>'Дмитров']]+$garPossession;
$readSameNameMunicipality=static fn(): array=>$sameNameMunicipality;
expect_etrn(isset(workspace_trip_etrn_verify_edo_address($cityPossession,$readSameNameMunicipality,$possessionSuggestion)['message'])
    && isset(workspace_trip_etrn_verify_edo_address($cityPossession,$readSameNameMunicipality,$possessionSuggestion,$findPossession)['message']),
    'Even with the same name as the extra city, a municipality cannot confirm the address without independent proof');
$dadataSameNameMunicipality=array_replace_recursive($dadataPossession,[
    'divisions'=>['municipal'=>['area'=>['name_with_type'=>'м.о. Дмитров']]],
]);
$withProof=workspace_trip_etrn_verify_edo_address($cityPossession,$readSameNameMunicipality,$possessionSuggestion,
    static fn(): array=>[$dadataSameNameMunicipality]);
expect_etrn(($withProof['konturFiasId']??'')===$garCode,'An independently verified city can have the same name as its municipality');
$urbanAddress='141104, Московская обл, г Щёлково, деревня Соколово, ул Промышленная, стр 6';
$urbanFias='e9914db8-153d-4445-b52a-a4959917cd3a';
$urbanSuggestion=static fn(string $query): array=>[['address'=>$query,'house'=>'6','fias_id'=>$urbanFias,'fias_level'=>'8']];
$urbanProof=static fn(string $id): array=>$id===$urbanFias ? [[
    'fias_id'=>$id,'fias_level'=>'8','region_kladr_id'=>'5000000000000','divisions'=>[
        'administrative'=>['city'=>['name_with_type'=>'г Щёлково']],
        'municipal'=>['area'=>['name_with_type'=>'г.о. Щёлково'],'settlement'=>['name_with_type'=>'деревня Соколово']],
    ],
]] : [];
foreach (['г.о.','городской округ'] as $districtType) {
    $readUrban=static fn(): array=>[
        'FiasId'=>$urbanFias,'ZipCode'=>'141104','RegionCode'=>'50',
        'MunicipalDistrict'=>['Abbreviation'=>$districtType,'Name'=>'Щёлково'],
        'Settlement'=>['Abbreviation'=>'д.','Name'=>'Соколово'],
        'Street'=>['Abbreviation'=>'ул.','Name'=>'Промышленная'],
        'Garhouse'=>['Abbreviation'=>'стр','Number'=>'6'],
    ];
    $urban=workspace_trip_etrn_verify_edo_address($urbanAddress,$readUrban,$urbanSuggestion,$urbanProof);
    expect_etrn(($urban['konturFiasId']??'')===$urbanFias && $urban['verifiedAddress']===$urbanAddress,
        'Use the building FIAS to match the administrative city to an urban district');
    expect_etrn(isset(workspace_trip_etrn_verify_edo_address($urbanAddress,$readUrban,$urbanSuggestion)['message'])
        && isset(workspace_trip_etrn_verify_edo_address(str_replace('г Щёлково','г Фрязино',$urbanAddress),$readUrban,$urbanSuggestion,$urbanProof)['message'])
        && isset(workspace_trip_etrn_verify_edo_address(str_replace('стр 6','стр 7',$urbanAddress),$readUrban,$urbanSuggestion,$urbanProof)['message']),
        'An urban district requires proof and cannot confirm the wrong city or structure');
}
$geoFeature=static fn(string $accuracy,string $label,?string $zip): array=>['GeoObject'=>['metaDataProperty'=>[
    'GeocoderMetaData'=>['kind'=>'house','precision'=>$accuracy,'Address'=>[
        'country_code'=>'RU','formatted'=>$label,'postal_code'=>$zip]]]]];
$addresses=integration_yandex_geocoder_houses('protected_fixture_key',$municipalAddress,
    static function(string $url) use($geoFeature): array {
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        expect_etrn(!str_starts_with($query['geocode'],'142450') && $query['lang']==='ru_RU',
            'Yandex search does not use a possibly incorrect postcode as input');
        return ['response'=>['GeoObjectCollection'=>['featureMember'=>[
            $geoFeature('number','Россия, Старая Купавна, Дорожная улица, 15с2','142450'),
            $geoFeature('exact','Россия, Старая Купавна, Дорожная улица, 15','142450'),
            $geoFeature('exact','Россия, Старая Купавна, Дорожная улица, 18',null),
        ]]]];
    });
expect_etrn($addresses===['142450, Старая Купавна, Дорожная улица, 15','Старая Купавна, Дорожная улица, 18'],
    'Yandex accepts exact houses, preserves reported postcode and leaves an unknown postcode blank');
$verifyFlow=[];
$foundThroughBoth=workspace_directory_address_card_yandex_result($municipalAddress,
    static function(string $candidate) use(&$verifyFlow,$garMunicipal): array {
        $verifyFlow[]='kontur';
        expect_etrn(str_contains($candidate,'ул Дорожная'),'Kontur receives the DaData address');
        return $garMunicipal;
    },static function(string $candidate) use(&$verifyFlow,$garCode): array {
        $verifyFlow[]='dadata';
        expect_etrn($candidate==='Старая Купавна, Дорожная улица, 15','DaData receives the Yandex address, including when postcode is missing');
        return [['address'=>'142450, Московская обл, г Старая Купавна, ул Дорожная, д 15',
            'house'=>'15','fias_id'=>$garCode,'fias_level'=>'8']];
    },static function(string $address) use(&$verifyFlow,$municipalAddress): array {
        $verifyFlow[]='yandex';
        expect_etrn($address===$municipalAddress,'Yandex receives the original input');
        return ['Старая Купавна, Дорожная улица, 15'];
    });
expect_etrn($verifyFlow===['yandex','dadata','kontur'] && ($foundThroughBoth['konturFiasId']??'')===$garCode
    && $foundThroughBoth['parts']['Zip']==='142450','Use one matching GAR house and its postcode');
$returnedOtherHouse=['Garhouse'=>['Abbreviation'=>'д','Number'=>'15','AddAbbreviation1'=>'стр','AddNumber1'=>'2']]+$garMunicipal;
$notOurHouse=workspace_directory_address_card_yandex_result($municipalAddress,static fn()=> $returnedOtherHouse,
    static fn()=> [['address'=>'Старая Купавна, Дорожная улица, д 15 стр 2','house'=>'15','fias_id'=>$garCode,'fias_level'=>'8']],
    static fn()=> ['Старая Купавна, Дорожная улица, 15с2']);
expect_etrn($notOurHouse===null && str_contains(workspace_directory_address_card_gar_notice($municipalAddress,$returnedOtherHouse)??'','15 стр 2'),
    'An official result for a different structure is refused with its specific difference');
expect_etrn(workspace_directory_address_card_gar_notice($municipalAddress,[])===null,
    'An empty GAR response cannot provide a field-specific reason');
expect_etrn(workspace_directory_address_kontur_result($municipalAddress,['ZipCode'=>'']+$garMunicipal)===null
    && str_contains(workspace_directory_address_card_gar_notice($municipalAddress,['ZipCode'=>'']+$garMunicipal)??'','без почтового индекса'),
    'Empty postcodes never enter the confirmed record');
$wrongDistrict=str_replace('Богородский','Другой',$municipalAddress);
$_SESSION['directoryAddressChoices']['qa-district']=['scope'=>$directoryScope,
    'record'=>['source'=>$wrongDistrict,'fiasId'=>$garCode,'parts'=>['Zip'=>'142450','Region'=>'50',
        'City'=>'г Старая Купавна','Street'=>'ул Дорожная','Building'=>'15']],'until'=>time()+60];
$districtConflict=workspace_directory_address_card_verify('qa-district',$directoryScope,$wrongDistrict,static fn()=> $garMunicipal,
    yandex:static fn()=>[]);
expect_etrn(!$districtConflict['confirmed'] && str_contains($districtConflict['message'],'Богородский'),
    'An explicit wrong district cannot be overridden by a matching DaData candidate');
$officialHouseInsteadOfPossession=['Garhouse'=>['Abbreviation'=>'д','Number'=>'4','AddAbbreviation1'=>'стр','AddNumber1'=>'2']]+$garTerritory;
$possessionWithTerritory='142999, д. Учебная, тер. промышленного парка Тестовый, влд 4 стр 2';
$typeNotice=workspace_directory_address_card_gar_notice($possessionWithTerritory,$officialHouseInsteadOfPossession);
expect_etrn(str_contains($typeNotice??'','влд 4 стр 2') && str_contains($typeNotice??'','д 4 стр 2'),
    'Show a mismatch in the type of the house even when the number matches');
$moscow='127486, Москва, ул. Учебная, д. 7, стр. 1';
$moscowGar=['ZipCode'=>'127486','RegionCode'=>'77','FiasId'=>$garCode,'City'=>[],'Settlement'=>[],
    'Street'=>['Abbreviation'=>'ул','Name'=>'Учебная'],
    'Garhouse'=>['Abbreviation'=>'д','Number'=>'7','AddAbbreviation1'=>'стр','AddNumber1'=>'1']];
$checked=workspace_trip_etrn_verify_edo_address($moscow,static fn()=> $moscowGar);
expect_etrn($checked['konturFiasId']===$garCode && $checked['parts']['City']==='г Москва'
    && $checked['verifiedAddress']===$moscow,'Confirm a Moscow house whose GAR response identifies only region 77');
$checked=workspace_trip_etrn_verify_edo_address(str_replace('127486','127400',$moscow),static fn()=> $moscowGar);
expect_etrn(str_contains($checked['message']??'','127486') && empty($checked['verifiedAddress']),
    'The trip check reports the official index without storing a mismatched input');
$checked=workspace_trip_etrn_verify_edo_address(str_replace('д. 7, стр. 1','7 стр 9',$moscow),static fn()=> $moscowGar);
expect_etrn(str_contains($checked['message']??'','7 стр 9') && str_contains($checked['message']??'','7 стр 1'),
    'The trip check reports the building discrepancy for a number without a house prefix');
$garWithDistrict=['District'=>['Abbreviation'=>'р-н','Name'=>'Богородский']]+$garMunicipal;
foreach (['район Другой','Другой район'] as $label) {
    $wrongDistrictArea=str_replace('Богородский городской округ',$label,$municipalAddress);
    $_SESSION['directoryAddressChoices']['qa-district']['record']['source']=$wrongDistrictArea;
    $districtConflict=workspace_directory_address_card_verify('qa-district',$directoryScope,$wrongDistrictArea,static fn()=> $garWithDistrict,
        yandex:static fn()=>[]);
    expect_etrn(!$districtConflict['confirmed'] && str_contains($districtConflict['message'],'район «Другой»'),
        'Reject an explicit district mismatch in either word order');
}
$requests=[];
$unexpectedGeocoder=static function(): never {
    throw new RuntimeException('An exact Kontur response must not call geocoders.');
};
$direct=workspace_directory_address_card_resolve($quarterAddress,static function(string $address) use(&$requests,$garQuarter): array {
    $requests[]=$address;
    return $garQuarter;
},$unexpectedGeocoder,$unexpectedGeocoder);
expect_etrn($requests===[$quarterAddress] && $direct['konturFiasId']===$garCode && $direct['source']===$quarterAddress,
    'Send the full original string to Kontur first and stop after an exact result');
$requests=[];
$withoutZip=preg_replace('/^\d{6}, /u','',$quarterAddress);
$direct=workspace_directory_address_card_resolve($quarterAddress,static function(string $address) use(&$requests,$withoutZip,$garQuarter): array {
    $requests[]=$address;
    return $address===$withoutZip ? $garQuarter : [];
},$unexpectedGeocoder,$unexpectedGeocoder);
expect_etrn($requests===[$quarterAddress,$withoutZip] && $direct['parts']['Zip']==='108999',
    'Retry without the initial postcode and compare the official result to the original');
$conflict=workspace_directory_address_card_resolve($quarterAddress,
    static fn(): array=>['ZipCode'=>'108998']+$garQuarter,$unexpectedGeocoder,$unexpectedGeocoder);
expect_etrn($conflict['konturFiasId']==='' && $conflict['officialZip']==='108998',
    'Conflicting postcode must be explicitly confirmed before saving');
$fallbackCalls=[];
$fallback=workspace_directory_address_card_resolve($quarterAddress,static function() use(&$fallbackCalls): array {
    $fallbackCalls[]='kontur';
    return [];
},static function(string $address) use(&$fallbackCalls,$garCode): array {
    $fallbackCalls[]='dadata';
    return [['address'=>$address,'fias_id'=>$garCode,'fias_level'=>'8','postal_code'=>'108999',
        'region_kladr_id'=>'7700000000000','city_with_type'=>'г Москва','house'=>'1А','block_type'=>'стр','block'=>'2',
        'stead'=>'','street_with_type'=>'','planning_structure_with_type'=>'кв-л 63']];
},static function() use(&$fallbackCalls): array {
    $fallbackCalls[]='yandex';
    return [];
});
expect_etrn(array_slice($fallbackCalls,0,3)===['kontur','kontur','dadata'] && !isset($fallback['konturFiasId']),
    'Try the previous address lookup only after Kontur returns no house, without granting confirmation');
$fallbackCalls=[];
$retried=workspace_directory_address_card_resolve($municipalAddress,
    static function(string $query) use(&$fallbackCalls,$garMunicipal): array {
        $fallbackCalls[]=$query;
        if ($query==='Московская обл, г Старая Купавна, ул Дорожная, д 15') return $garMunicipal;
        return array_diff_key($garMunicipal,['Garhouse'=>true]);
    },static fn(string $address): array=>str_starts_with($address,'Старая Купавна') ?
        [['address'=>'142450, Московская обл, г Старая Купавна, ул Дорожная, д 15',
            'house'=>'15','fias_id'=>$garCode,'fias_level'=>'8']] : [],
    static fn(): array=>['Старая Купавна, Дорожная улица, 15']);
expect_etrn(($retried['konturFiasId']??'')===$garCode && end($fallbackCalls)==='Московская обл, г Старая Купавна, ул Дорожная, д 15',
    'Incomplete GAR hits still use the combined geocoder fallback and probe the resulting candidate without its zip');

$unavailable=workspace_directory_address_card_resolve($quarterAddress,
    static fn()=>throw new IntegrationServiceError('unavailable','Fixture error',503),$unexpectedGeocoder,$unexpectedGeocoder);
expect_etrn($unavailable['state']==='review' && str_contains($unavailable['reason'],'Контур недоступен'),
    'Keep a connection failure distinct from an unrecognized address');

$pendingKontur=$parsedKontur;
unset($pendingKontur['konturFiasId']);
$_SESSION['directoryAddressChoices']['qa']=['scope'=>$directoryScope,'record'=>$pendingKontur,'until'=>time()+60];
$konturPreview=workspace_directory_address_card_verify('qa',$directoryScope,$quarterAddress,static fn()=> $garQuarter);
expect_etrn($konturPreview['confirmed'] && workspace_directory_address_card_selection('qa',$directoryScope,$quarterAddress)['konturFiasId']===$garCode,
    'A successful check binds the confirmed GAR code to the same entry and address');
$otherZip=['ZipCode'=>'108998']+$garQuarter;
$parsedZipConflict=workspace_directory_address_kontur_result($quarterAddress,$otherZip);
expect_etrn(($parsedZipConflict['fiasId']??null)===$garCode && $parsedZipConflict['konturFiasId']===''
    && $parsedZipConflict['parts']['Zip']==='108999',
    'A direct GAR lookup can offer the exact house with a different postal code, pending explicit confirmation');
$_SESSION['directoryAddressChoices']['qa-index']=['scope'=>$directoryScope,'record'=>$pendingKontur,'until'=>time()+60];
$indexConflict=workspace_directory_address_card_verify('qa-index',$directoryScope,$quarterAddress,static fn()=> $otherZip);
expect_etrn(!$indexConflict['confirmed'] && $indexConflict['officialZip']==='108998'
    && !isset(workspace_directory_address_card_selection('qa-index',$directoryScope,$quarterAddress)['konturFiasId']),
    'A different official index must be shown before it can be accepted');
$indexAgreed=workspace_directory_address_card_verify('qa-index',$directoryScope,$quarterAddress,static fn()=> $otherZip,'108998');
expect_etrn($indexAgreed['confirmed'] && $indexAgreed['parts']['Zip']==='108998'
    && workspace_directory_address_card_selection('qa-index',$directoryScope,$quarterAddress)['source']===$quarterAddress,
    'Explicit acceptance changes only the EDO index and preserves the source string');
try {
    workspace_directory_address_card_selection('qa',$directoryScope,$quarterAddress.' стр. 3');
    throw new RuntimeException('An edited address inherited another address confirmation');
} catch (ApiError $error) {
    expect_etrn($error->publicCode==='address_choice','Reject confirmation after changing the source');
}
unset($_SESSION['directoryAddressChoices']);
$garDraft=['destination'=>$quarterAddress,'destinationAddressCode'=>$garCode,'destinationZip'=>'108999'];
[$garEdited]=workspace_trip_etrn_effective_fields($garDraft,[],[],[],['destination'=>'Другой адрес выгрузки']);
expect_etrn($garEdited['destinationAddressCode']==='','A code cannot survive an edit of the full address');
$addressFields=['destinationAddressCode'=>['value'=>$garCode,'readOnly'=>true],'destinationZip'=>['value'=>'']];
expect_etrn(workspace_trip_etrn_readiness($addressFields,['destinationAddressCode'=>$garCode])===100
    && workspace_trip_etrn_readiness(['destinationAddressCode'=>['value'=>''],'destinationZip'=>['value'=>'']],[])===0,
    'A confirmed GAR code satisfies the address without requiring its parts');
$profile=['fullId'=>['IssuerInn'=>'7700000010','RepresentativeInn'=>'770000001011'],'position'=>'Диспетчер'];
$proof=['FullId'=>$profile['fullId'],'StartAt'=>['Ticks'=>10],'ExpireAt'=>['Ticks'=>30],
    'Confidant'=>['Inn'=>'770000001011','PersonName'=>['LastName'=>'Иванов','FirstName'=>'Иван']],
    'PermissionsInfo'=>['JointPermissions'=>'personal','Permissions'=>[['MachineReadablePermission'=>[
        ['Code'=>'KLASS_2.0_SIGN_ELECTRONIC_DOCUMENTS','Restrictions'=>[['Code'=>'LIM_01','ValueCode'=>'LIM_01_10']]],
    ]]]]];
expect_etrn(workspace_trip_etrn_mchd_signer($proof,$profile,20)===['signer'=>'Иванов Иван','signerPosition'=>'Диспетчер'],
    'The dedicated T1 profile uses the representative of the confirmed power of attorney');
expect_etrn(workspace_trip_etrn_mchd_signer($proof,$profile,30)===[], 'An expired power of attorney does not propose a signer');
$demoSigner=['signer'=>'Учебный Подписант','signerPosition'=>'Учебная должность'];
$demoAuthority=$demoSigner+['issuerInn'=>'0000000000','validUntil'=>30];
expect_etrn(workspace_trip_etrn_demo_mchd_signer($demoAuthority,'0000000000',20)===$demoSigner,
    'A currently valid demo profile provides only the two display fields');
expect_etrn(workspace_trip_etrn_demo_mchd_signer($demoAuthority,'1111111111',20)===[]
    && workspace_trip_etrn_demo_mchd_signer($demoAuthority,'0000000000',30)===[]
    && workspace_trip_etrn_demo_mchd_signer(['signerPosition'=>'']+$demoAuthority,'0000000000',20)===[],
    'A demo profile must match the issuer and contain two nonempty fields within its validity');
$proof['PermissionsInfo']['Permissions'][0]['MachineReadablePermission'][0]['Restrictions'][0]['Code']='LIM_02';
expect_etrn(workspace_trip_etrn_mchd_signer($proof,$profile,20)===[], 'An unrecognized authority restriction does not propose a signer');
$tripRow=['values_json'=>wjson(['F'=>'12.12.26','H'=>'TSTU0000001','E'=>'Учебный терминал','K'=>'Учебная выгрузка'])];
$route=['deliveries'=>['Учебная выгрузка']];
$earlier=['number'=>'TSTU0000001','orderNumber'=>'','orderDate'=>'','origin'=>$address,'destination'=>'Учебная выгрузка','waybillDate'=>'',
    'originZip'=>'127000','destinationZip'=>''];
$manual=['number'=>'ТН-123','orderNumber'=>'ЗАКАЗ-456','waybillDate'=>'2026-12-12','origin'=>'Уточнённый адрес'];
$stamps=workspace_trip_etrn_manual_sources($earlier,$tripRow,$route);
$later=array_replace($earlier,['waybillDate'=>'2026-12-14','orderNumber'=>'TSTU0000001','orderDate'=>'2026-12-12',
    'originRegion'=>'77','originCity'=>'г Москва','originStreet'=>'ул Учебная','originBuilding'=>'7 стр 2',
    'loadingTimezone'=>'+03:00','loaderMode'=>'1']);
[$values,$prior]=workspace_trip_etrn_effective_fields($later,workspace_trip_etrn_manual_sources($later,$tripRow,$route),
    $manual,['manualSources'=>$stamps]);
expect_etrn(array_diff_assoc($manual,$values)===[] && $prior===[],
    'Date and address enrichment must preserve manual fields for the same trip and terminal');

$columns=array_map(static fn(string $letter): array=>['letter'=>$letter,'label'=>$letter],['P','R','U','U2','F','H','B','S','DX','DP','DC']);
$layout=workspace_trip_view_layout(['slug'=>'vyvoz','columns'=>$columns],'etrn');
$keys=array_column($layout['columns'],'letter');
expect_etrn(array_slice($keys,0,10)===[...WORKSPACE_ETRN_LEGACY_COLUMNS,'DX','P','R','DP'] && count($keys)===13,
    'All source columns may be selected in the ETrN layout');
expect_etrn($layout['defaultHiddenColumns']===['U','U2','DC'],'The ETrN layout shows supported trip sources by default');
expect_etrn(count(array_filter($layout['columns'],static fn(array $column): bool=>$column['readOnly'] && !$column['export']))===13,
    'The ETrN projection is read-only');
$withEzz=workspace_trip_view_layout(['slug'=>'vyvoz','columns'=>$columns],'etrn',true);
$statusColumns=array_column($withEzz['columns'],'letter');
$etrnPosition=array_search('DY',$statusColumns,true);
expect_etrn($withEzz['ezzInEtrn'] && $statusColumns[$etrnPosition-1]==='EZS'
    && !in_array('EZS',$withEzz['defaultHiddenColumns'],true),'Show the permitted EZZ status before the ETrN status');
$oldOrder=workspace_upgrade_grid_order($withEzz,['settings'=>['order'=>['F','DW','DY','S'],'pinned'=>['DW','DY']]]);
expect_etrn($oldOrder['settings']['pinned']===['DW','EZS','DY'],'Keep the status columns together when ETrN was pinned');
expect_etrn($oldOrder['settings']['order']===['F','DW','EZS','DY','S'],
    'Add the new status column before the existing ETrN column in saved layouts');
$old=workspace_upgrade_grid_preferences($layout,['settings'=>['order'=>['F','DW','H','B','S','DY'],'hidden'=>['B','P','R','DX','DP']]],true);
expect_etrn($old['settings']['hidden']===['B',...$layout['defaultHiddenColumns']],
    'Older personal layouts show the new sources and retain other visibility decisions');
$saved=['settings'=>['hidden'=>['P','U']],'columnVisibilityVersion'=>2];
expect_etrn(workspace_upgrade_grid_preferences($layout,$saved,true)===$saved,'Subsequent source visibility changes are retained');

$query=$_GET;
$_GET=['tripView'=>'etrn'];
expect_etrn(array_column(workspace_project_trip_api_columns($layout['columns']),'letter')===WORKSPACE_ETRN_LEGACY_COLUMNS,
    'An open tab with previous assets retains the six-column API response');
$_GET['tripEtrnAllColumns']='1';
expect_etrn(workspace_project_trip_api_columns($layout['columns'])===$layout['columns'],'New tabs can connect every offered column');
expect_etrn(workspace_project_trip_api_columns($withEzz['columns'])===$layout['columns'],
    'Cached tabs with expanded ETrN columns do not receive an extra cell');
$_GET['tripEtrnEzzColumn']='1';
expect_etrn(workspace_project_trip_api_columns($withEzz['columns'])===$withEzz['columns'],'Current tabs receive both status columns');
$_GET=$query;

$inn='7700000001';
$kpp='770001001';
$company=['inn'=>$inn,'kpp'=>$kpp,'status'=>'ACTIVE'];
expect_etrn(workspace_trip_etrn_dadata_kpp([$company,['status'=>'LIQUIDATED','kpp'=>'770002001']+$company],$inn)===$kpp,
    'Only active DaData branches');
expect_etrn(workspace_trip_etrn_dadata_kpp([$company,['kpp'=>'770002001']+$company],$inn)==='','Ambiguous DaData branches');
expect_etrn(workspace_trip_etrn_dadata_kpp([$company,['kpp'=>null]+$company],$inn)==='',
    'An active branch with incomplete details prevents an automatic match');
expect_etrn(workspace_trip_etrn_dadata_kpp(array_fill(0,WORKSPACE_ETRN_DADATA_LIMIT,$company),$inn)==='',
    'A full response can omit more branches and must not fill a catalogue record');
$party=['Inn'=>$inn,'Kpp'=>$kpp,'FnsParticipantId'=>'2BM-EXAMPLE','IsActive'=>true];
$participants=[$party,['FnsParticipantId'=>'2SB-EXAMPLE']+$party,['FnsParticipantId'=>'2BM-TEST','IsTest'=>true]+$party,
    ['FnsParticipantId'=>'2BM-BRANCH','Kpp'=>'770002001']+$party,['FnsParticipantId'=>'2BM-INACTIVE','IsActive'=>false]+$party];
expect_etrn(workspace_trip_etrn_participant_ids($participants,$inn,$kpp,'2BM')===['2BM-EXAMPLE'],
    'Diadoc participant by exact tax identity and operator');
expect_etrn(count(workspace_trip_etrn_participant_ids($participants,$inn,'',''))===3,
    'Without operator and KPP the result stays ambiguous');
$request=static function(string $path,array $params,?array $body=null) use ($inn,$kpp,$participants,$party): array {
    if ($path==='/GetOrganizationsByInnKpp') {
        expect_etrn($params===['inn'=>$inn,'kpp'=>$kpp] && $body===null,'Organization lookup criteria');
        return ['Organizations'=>[$participants[0]]];
    }
    expect_etrn($path==='/SearchFnsParticipants' && $params===['myBoxId'=>'training-box']
        && $body===['Inn'=>$inn,'Kpp'=>$kpp],'Read-only FNS lookup by the selected organization and box');
    return ['Status'=>'OkFnsParticipantSearchStatus','Participants'=>[['FnsParticipantId'=>'2SB-EXAMPLE']+$party]];
};
expect_etrn(workspace_trip_etrn_diadoc_search($inn,$kpp,'2BM',$request,static fn()=>[])==='2BM-EXAMPLE','Direct Diadoc lookup');
expect_etrn(workspace_trip_etrn_diadoc_search($inn,$kpp,'2SB',$request,static fn()=>['training-box'])==='2SB-EXAMPLE','Roaming lookup');
expect_etrn(workspace_trip_etrn_diadoc_search($inn,$kpp,'2SB',$request,static fn()=>['box1','box2'])==='','Ambiguous own box');
expect_etrn(workspace_trip_etrn_diadoc_search($inn,$kpp,'',$request,static fn()=>['training-box'])==='','A second operator across both searches is ambiguous');
expect_etrn(workspace_trip_etrn_diadoc_search($inn,'','2BM',$request,static fn()=>[])==='','A company requires an exact branch before lookup');
$readyParty=['FullName'=>'Общество с ограниченной ответственностью «Учебное»','ReadyForEpdStatus'=>'Ready']+$party;
$otherParty=['FnsParticipantId'=>'2SB-EXAMPLE','ReadyForEpdStatus'=>'UndefinedEpdStatus']+$readyParty;
$multiple=static fn(string $path): array=>$path==='/GetOrganizationsByInnKpp'
    ? ['Organizations'=>[$readyParty,$otherParty]]
    : ['Status'=>'OkFnsParticipantSearchStatus','Participants'=>[$otherParty]];
expect_etrn(workspace_trip_etrn_diadoc_search($inn,$kpp,'',$multiple,static fn()=>['training-box'],'Учебное, ООО')==='2BM-EXAMPLE',
    'Select the only transport-ready mailbox of the named legal entity');
expect_etrn(workspace_trip_etrn_choose_participant([$readyParty,$otherParty],$inn,$kpp,'','Другой контрагент')==='',
    'An unrelated name cannot disambiguate eligible mailboxes');
expect_etrn(workspace_trip_etrn_choose_participant([$readyParty,$otherParty],$inn,$kpp,'2SB','Учебное, ООО')==='2SB-EXAMPLE',
    'Transport readiness does not override the explicitly selected operator');
expect_etrn(workspace_trip_etrn_choose_participant([$readyParty,['ReadyForEpdStatus'=>'Ready']+$otherParty],$inn,$kpp,'','Учебное, ООО')==='',
    'Two transport-ready boxes remain ambiguous');
$sameParticipant=static fn(string $path): array=>$path==='/GetOrganizationsByInnKpp'
    ? ['Organizations'=>[['FnsParticipantId'=>'2SB-example']+$party]]
    : ['Status'=>'OkFnsParticipantSearchStatus','Participants'=>[['FnsParticipantId'=>'2SB-EXAMPLE']+$party]];
expect_etrn(strtoupper(workspace_trip_etrn_diadoc_search($inn,$kpp,'2SB',$sameParticipant,static fn()=>['training-box']))==='2SB-EXAMPLE',
    'Case differences across searches describe the same participant');
$denied=static fn(string $path): array=>$path==='/GetOrganizationsByInnKpp'
    ? ['Organizations'=>[$party]] : ['Status'=>'NotAllowedFnsParticipantSearchStatus','Participants'=>[]];
expect_etrn(workspace_trip_etrn_diadoc_search($inn,$kpp,'',$denied,static fn()=>['training-box'])==='','A restricted FNS result cannot prove uniqueness');
$observerId=['FnsParticipantId'=>'2SB-EXAMPLE']+$party;
$oneBox=[['BoxIdGuid'=>'00000000-0000-4000-8000-000000000001']];
expect_etrn(workspace_trip_etrn_diadoc_observer_id([$observerId+['Boxes'=>$oneBox]],$inn,$kpp,'2SB')==='2SB-EXAMPLE',
    'The observer lookup and T1 use the same verified box');
expect_etrn(workspace_trip_etrn_diadoc_observer_id([$observerId],$inn,$kpp,'2SB')==='',
    'A participant without a confirmed box is insufficient for an observer');
expect_etrn(workspace_trip_etrn_diadoc_observer_id([$observerId+['Boxes'=>[...$oneBox,
    ['BoxIdGuid'=>'00000000-0000-4000-8000-000000000002']]]],$inn,$kpp,'2SB')==='',
    'One participant with two boxes is not a unique observer destination');
$defaultFields=[
    'vehicleMaxWeight'=>['manual'=>false,'readOnly'=>false],
    'vehicleType'=>['manual'=>false,'readOnly'=>true],
    'carrier'=>['manual'=>false,'readOnly'=>false],
    'trailerMaxWeight'=>['manual'=>true,'readOnly'=>true],
    'redirectPhone'=>['manual'=>false,'readOnly'=>false],
];
$defaultValues=['vehicleMaxWeight'=>'14','vehicleType'=>'Седельный тягач','carrier'=>'Из справочника',
    'trailerMaxWeight'=>'30','redirectPhone'=>WORKSPACE_ETRN_PHONE_NOT_SPECIFIED];
$defaultSources=array_intersect_key($defaultValues,array_flip(['vehicleMaxWeight','vehicleType','trailerMaxWeight']));
expect_etrn(workspace_trip_etrn_prefilled_fields($defaultFields,$defaultSources,$defaultValues)
    ===['vehicleMaxWeight','vehicleType','redirectPhone'],'Only actual defaults receive the prefilled state, including fixed fields');
expect_etrn(workspace_trip_etrn_prefilled_fields($defaultFields,$defaultSources,$defaultValues,['vehicleMaxWeight'=>'16'])
    ===['vehicleType','redirectPhone'],'An explicit edit removes the default state');
$branchSource=['carrier'=>'Компания','carrierInn'=>$inn,'carrierKpp'=>$kpp,'carrierEdo'=>'2BM-EXAMPLE'];
[$mixed]=workspace_trip_etrn_effective_fields($branchSource,[],[],[],['carrierKpp'=>'770002001']);
expect_etrn($mixed['carrierEdo']==='','A changed branch cannot keep its previous auto-resolved Diadoc ID');
[$mixed,$previous]=workspace_trip_etrn_effective_fields($branchSource,['carrierEdo'=>'new'],
    ['carrierEdo'=>'2BM-OLD'],['manualSources'=>['carrierEdo'=>'old']],['carrierKpp'=>'770002001']);
expect_etrn($mixed['carrierEdo']==='' && $previous['carrierEdo']==='2BM-OLD','A stale manual ID cannot restore the source branch ID');
[$new,,$confirmed]=workspace_trip_etrn_effective_fields($branchSource,[],[],[],['carrierKpp'=>'770002001','carrierEdo'=>'2BM-BRANCH']);
expect_etrn($new['carrierEdo']==='2BM-BRANCH','Save the credentials for the reviewed branch');
[$mixed]=workspace_trip_etrn_effective_fields($branchSource,[],['carrierKpp'=>'770002001','carrierEdo'=>'2BM-BRANCH'],
    ['partyIdentities'=>$confirmed],['carrierKpp'=>'770003001']);
expect_etrn($mixed['carrierEdo']==='','A manually confirmed ID cannot carry over to another branch');

try {
    workspace_trip_etrn_validate_field('loadingPlan','2026-12-14T99:00');
    throw new RuntimeException('Invalid loading datetime accepted');
} catch (ApiError $error) {
    expect_etrn($error->details['field']==='loadingPlan','Missing field context');
}

$sources=['carrier'=>'Исходный перевозчик','carrierInn'=>'7700000001','carrierEdo'=>'directory-edo'];
$fingerprints=['carrier'=>'original-source','carrierInn'=>'original-source','carrierEdo'=>'original-source'];
$saved=['carrierEdo'=>'existing-edo','cargoPlaces'=>'3'];
$input=['manualSources'=>$fingerprints,'partyIdentities'=>['carrierEdo'=>hash('sha256',wjson(['Исходный перевозчик','7700000001']))]];
[$effective,$previous]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,['carrierInn'=>'7700000002']);
expect_etrn($effective['carrierEdo']==='' && $previous['carrierEdo']==='existing-edo'
    && $effective['cargoPlaces']==='3','Party replacement must invalidate old credentials but keep cargo');
[$effective]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,
    ['carrierInn'=>'7700000002','carrierEdo'=>'verified-new-edo']);
expect_etrn($effective['carrierEdo']==='verified-new-edo','Explicit credentials must bind to the new party');
[$effective,,,$confirmation]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,
    ['carrier'=>'Новый перевозчик','carrierEdo'=>'different-edo']);
expect_etrn($effective['carrierInn']==='' && isset($confirmation['carrierInn']),
    'A new party name and EDI ID require an explicitly confirmed taxpayer ID');
[$effective]=workspace_trip_etrn_effective_fields($sources,$fingerprints,$saved,$input,
    ['carrier'=>'Уточнённое наименование','carrierInn'=>'7700000001','carrierEdo'=>'verified-edo']);
expect_etrn($effective['carrierInn']==='7700000001','A corrected name can use the same explicitly confirmed taxpayer ID');
[$effective,,,$confirmation]=workspace_trip_etrn_effective_fields($sources,$fingerprints,
    $saved,$input,['carrierInn'=>'7700000002','carrierEdo'=>'different-edo']);
expect_etrn($effective['carrier']==='' && isset($confirmation['carrier']),
    'A new taxpayer ID and EDI ID require an explicitly confirmed party name');
$customerSources=['customer'=>'Исходный заказчик','customerInn'=>'7700000003'];
$customerContext=['customer'=>'current-source','customerInn'=>'current-source'];
[, , , $confirmation]=workspace_trip_etrn_effective_fields($customerSources,$customerContext,[],[],
    ['customer'=>'Новый заказчик','customerInn'=>'']);
expect_etrn(isset($confirmation['customerInn']),'Empty taxpayer ID cannot confirm a partially supplied optional party');
[, , , $confirmation]=workspace_trip_etrn_effective_fields($customerSources,$customerContext,[],[],
    ['customer'=>'','customerInn'=>'']);
expect_etrn($confirmation===[],'The optional party can be cleared as a whole');

foreach ([
    'new'=>'Черновик · Т1','r-consignor-signed'=>'На проверке · Т1',
    'r-wait-driver-approve'=>'Ждём водителя · Т2','r-wait-carrier-sign'=>'Ждём перевозчика · Т2',
    'd-wait-storekeeper'=>'Ждём получателя · Т3','d-wait-carrier-sign'=>'Ждём перевозчика · Т4',
    'completed'=>'Завершена','pd-wait-carrier-readdress-sign'=>'Переадресовка · Т7',
] as $state=>$label) expect_etrn(workspace_trip_etrn_status(['state'=>$state])['label']===$label,'Unexpected stage '.$state);
$initial=['title'=>'Т1','actor'=>'ДЛТК','at'=>'2026-12-12T12:00:00Z','status'=>'sent','label'=>'Отправлен'];
$recipient=['title'=>'Т3','actor'=>'Грузополучатель','at'=>'2026-12-12T15:00:00Z','status'=>'draft','label'=>'Черновик'];
$history=workspace_trip_etrn_status(['state'=>'d-wait-storekeeper','titles'=>[$initial,$recipient]]);
expect_etrn($history['label']==='Ждём получателя · Т3' && $history['history'][0]===$initial && !$history['draft'],'T3 draft erased T1');
expect_etrn(workspace_trip_etrn_status(['state'=>'new','titles'=>[$initial]])['label']==='На проверке · Т1','A stale tag erased a submitted T1');
expect_etrn(workspace_trip_etrn_status(['state'=>'pd-carrier-signed','acceptance'=>'rejected'])['label']==='Отказ в приёмке · Т3','Refusal');
expect_etrn(workspace_trip_etrn_status(['state'=>'pd-carrier-signed','acceptance'=>'partial'])['label']==='Частичная приёмка · Т3','Partial acceptance');
expect_etrn(workspace_trip_etrn_status(['state'=>'pd-carrier-signed'])['label']==='На проверке · Т4','Cannot infer partial acceptance from a tag');
$rejected=['title'=>'Т2','actor'=>'Перевозчик','status'=>'signature-error'];
expect_etrn(workspace_trip_etrn_status(['state'=>'completed','titles'=>[$initial,$rejected]])['label']==='Ошибка подписи · Т2','Signature failure');
$raw='ООО «Учебный склад», 142143, д. Валищево, тер. промпарка Валищево, 4 стр 2';
$expected='142143, д. Валищево, тер. промпарка Валищево, д. 4 стр 2';
$parts=['Zip'=>'142143','Region'=>'50','City'=>'д. Валищево','Street'=>'тер. промпарка Валищево','Building'=>'4 стр 2'];
$fias='6262bd0a-8c5a-4bb5-89b4-127103a8ec20';
$verification=['source'=>$raw,'state'=>'confirmed','parts'=>$parts,'konturFiasId'=>$fias,'officialZip'=>'142143'];
expect_etrn(workspace_directory_edo_address($raw,$verification)===['address'=>$expected,'code'=>$fias,'parts'=>$parts],
    'The EDO address comes from verified parts and preserves the building and structure');
expect_etrn(workspace_directory_edo_address(str_replace('стр 2','стр 3',$raw),$verification)===null
    && workspace_directory_edo_address($raw,array_replace($verification,['konturFiasId'=>'']))===null
    && workspace_directory_edo_address($raw,array_replace($verification,['officialZip'=>'142184']))===null,
    'Reject a changed structure, a geocoder-only result and an unconfirmed postal code');
$directoryCache=['normalizedAddresses'=>[
    workspace_directory_address_key($raw)=>null,workspace_directory_address_entry_key(43)=>$verification,
]];
$labels=$selected=[];
$normalized=workspace_trip_etrn_enrich_addresses(['destination'=>$raw],$labels,$directoryCache,
    addressEntries:['destination'=>43],selectedAddresses:$selected);
expect_etrn($normalized['destination']===$expected && $normalized['destinationBuilding']==='4 стр 2'
    && $selected['destination']===$fias,'T1 and the unload directory use the same verified address evidence');
$rural=workspace_directory_edo_address($raw,array_replace($verification,['parts'=>array_replace($parts,['Street'=>''])]));
expect_etrn($rural['address']==='142143, д. Валищево, д. 4 стр 2','GAR can confirm a building without a street');
$invalidCache=$directoryCache;
$invalidCache['normalizedAddresses'][workspace_directory_address_entry_key(43)]['officialZip']='142184';
$labels=$selected=[];
$unverified=workspace_trip_etrn_enrich_addresses(['destination'=>$raw],$labels,$invalidCache,
    addressEntries:['destination'=>43],selectedAddresses:$selected);
expect_etrn($unverified['destination']===$raw && $selected===[],'A conflicting postal code does not become an EDO address or T1 FIAS');
$pendingAddress=['destination'=>['sourceAddress'=>$raw,'address'=>$expected,'parts'=>$parts]];
$normalized=workspace_trip_etrn_enrich_addresses(['destination'=>$raw],$labels,$directoryCache,$pendingAddress);
expect_etrn($normalized['destination']===$expected && $normalized['destinationZip']==='142143',
    'An in-progress T1 retains the exact address snapshot on retry');

$dadataAddress='142324, Московская обл, г Чехов, деревня Люторецкое, тер Промзона Люторецкое, влд 1а стр 1';
$dadataHouse=[
    'address'=>$dadataAddress,'fias_id'=>$fias,'house_fias_id'=>$fias,'fias_level'=>'8',
    'country_iso_code'=>'RU','postal_code'=>'142324','region_kladr_id'=>'5000000000000',
    'region'=>'Московская обл','city'=>'г Чехов','settlement'=>'тер Промзона Люторецкое (деревня Люторецкое)',
    'house_type'=>'влд','house'=>'1а','block_type'=>'стр','block'=>'1',
];
$calls=0;
$dadataCheck=workspace_directory_address_dadata_check($dadataAddress,static function(string $query,int $limit) use($dadataAddress,$dadataHouse,&$calls): array {
    expect_etrn($query===$dadataAddress && $limit===1,'Verify the exact selected address with a single DaData result');
    ++$calls;
    return [$dadataHouse];
});
expect_etrn($calls===1 && $dadataCheck['state']==='confirmed' && $dadataCheck['confirmationMethod']==='dadata'
    && $dadataCheck['checkedAt']!=='' && workspace_directory_edo_address($dadataAddress,$dadataCheck)
    ===['address'=>$dadataAddress,'code'=>'','parts'=>[]],'A fully confirmed house gives its normalized address line without a structured address override');

$plotAddress='142435, Московская обл, г Ногинск, деревня Тимохово, ул Совхозная, уч 25';
$plotPlace=[
    'country_iso_code'=>'RU','postal_code'=>'142435','region_kladr_id'=>'5000000000000',
    'region'=>'Московская обл','city'=>'г Ногинск','settlement'=>'деревня Тимохово','street'=>'ул Совхозная',
];
$plot=$plotPlace+['address'=>$plotAddress,'stead_type'=>'уч','stead'=>'25'];
expect_etrn(workspace_directory_address_dadata_check($plotAddress,static fn()=>[$plot])['state']==='confirmed',
    'A plot with a matching text address and explicit structured number is confirmed without a FIAS identifier');

$graivorAddress='109518, г Москва, 1-й Грайвороновский пр-д, д 20 стр 3';
$graivorResult=[
    'address'=>'109518, г Москва, р-н Текстильщики, 1-й Грайвороновский пр-д, д 20 стр 3',
    'country_iso_code'=>'RU','postal_code'=>'109518','region_kladr_id'=>'7700000000000',
    'region'=>'г Москва','city'=>'г Москва','city_district'=>'р-н Текстильщики','street'=>'1-й Грайвороновский пр-д',
    'house_type'=>'д','house'=>'20','block_type'=>'стр','block'=>'3',
    'fias_id'=>$fias,'fias_level'=>'7','house_fias_id'=>null,
];
$graivorCheck=workspace_directory_address_dadata_check($graivorAddress,static fn()=>[$graivorResult]);
expect_etrn($graivorCheck['state']==='confirmed' && !isset($graivorCheck['fiasId'])
    && workspace_directory_edo_address($graivorAddress,$graivorCheck)===['address'=>$graivorAddress,'code'=>'','parts'=>[]],
    'Match the selected house and building as a single line when DaData supplies only a street FIAS identifier');

$streetOnly='142435, Московская обл, г Ногинск, деревня Тимохово, ул Совхозная';
$streetResult=$plotPlace+['address'=>$streetOnly,'fias_id'=>$fias,'fias_level'=>'7'];
foreach ([
    [$streetOnly.', д 25',[$streetResult],'без номера или типа объекта'],
    [$graivorAddress,[array_replace($graivorResult,['block'=>'20'])],'д 20 стр 20'],
    [str_replace('стр 3','стр 20',$graivorAddress),[$graivorResult],'д 20 стр 3'],
    [$plotAddress,[array_replace($plot,['stead'=>null])],'без номера или типа объекта'],
    [$dadataAddress,[array_replace($dadataHouse,['settlement'=>'деревня Другая'])],'населённый пункт'],
    [$dadataAddress,[array_replace($dadataHouse,['street'=>'ул Другая'])],'улицу'],
    [$dadataAddress,[array_replace($dadataHouse,['region'=>'Тульская обл'])],'регион'],
    [$dadataAddress,[array_replace($dadataHouse,['city'=>['name'=>'г Чехов']])],'населённый пункт'],
    [str_replace('стр 1','стр 2',$dadataAddress),[$dadataHouse],'влд 1а стр 1'],
    [str_replace('142324','142325',$dadataAddress),[$dadataHouse],'142324 вместо 142325'],
    [str_replace('г Чехов','г Серпухов',$dadataAddress),[$dadataHouse],'г Чехов'],
    [$dadataAddress,[$dadataHouse,$dadataHouse],'один точный адрес'],
] as [$query,$suggestions,$hint]) {
    $review=workspace_directory_address_dadata_check($query,static fn()=>$suggestions);
    expect_etrn($review['state']==='review' && str_contains($review['reason'],$hint)
        && workspace_directory_edo_address($query,$review)===null,'Refuse uncertain DaData evidence with a concrete reason: '.$hint);
}
$withContact=$dadataAddress.', support@example.invalid';
$contactReview=workspace_directory_address_dadata_check($withContact,static fn()=>throw new LogicException('Contact must not reach DaData'));
expect_etrn($contactReview['state']==='review','A point with contacts can be stored without sending them to DaData');
$_SESSION['directoryAddressChoices']['qa-dadata']=['scope'=>$directoryScope,'record'=>$dadataCheck,'revision'=>29,'until'=>time()+60];
expect_etrn(workspace_directory_address_card_selection('qa-dadata',$directoryScope,$dadataAddress,29)===$dadataCheck,
    'A verified directory choice remains bound to its entry revision');
try {
    workspace_directory_address_card_selection('qa-dadata',$directoryScope,$dadataAddress,30);
    throw new RuntimeException('An outdated directory choice can replace the newer address confirmation');
} catch (ApiError $error) {
    expect_etrn($error->httpStatus===409,'Reject a directory choice after another route changed the address');
}

$transportation='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$t1='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$t3='cccccccc-cccc-4ccc-8ccc-cccccccccccc';
$draft=['transportationId'=>$transportation,'initialTitleId'=>$t1,'state'=>'new',
    'updatedAt'=>'2026-12-12T11:00:00.001Z','titles'=>[array_replace($initial,['id'=>$t1,'status'=>'draft'])]];
$checking=['transportationId'=>$transportation,'initialTitleId'=>$t1,'state'=>'r-consignor-signed',
    'updatedAt'=>'2026-12-12T12:00:00.002Z','titles'=>[$initial+['id'=>$t1]]];
$checking=workspace_trip_etrn_confirmed_snapshot($checking,$draft);
expect_etrn(workspace_trip_etrn_confirmed_snapshot($checking,$checking)===$checking
    && count($checking['titles'])===2,'Replaying a T1 status keeps one history row per event');
expect_etrn(workspace_trip_etrn_confirmed_snapshot($draft,$checking)===$checking,'Late draft does not roll back T1');
$unknown=array_replace($checking,['updatedAt'=>'2026-12-12T13:00:00Z','state'=>'','titles'=>[],'currentTitles'=>[]]);
expect_etrn(workspace_trip_etrn_status(workspace_trip_etrn_confirmed_snapshot($unknown,$checking))['code']==='checking',
    'Unknown provider state does not erase the confirmed state');
$wrongTitle=array_replace($checking,['initialTitleId'=>$t3,'state'=>'completed','updatedAt'=>'2026-12-12T14:00:00Z']);
expect_etrn(workspace_trip_etrn_confirmed_snapshot($wrongTitle,$checking)===$checking,
    'Reject a different initial title for the same confirmed waybill');
$verifying=array_replace($recipient,['id'=>$t3,'status'=>'verifying']);
expect_etrn(workspace_trip_etrn_status(['state'=>'d-wait-consignee-sign','titles'=>[$initial,$verifying]])['label']==='На проверке · Т3',
    'Use the actual title receiving provider validation');
$linked=['phase'=>'linked','document_id'=>$transportation,'transportation_id'=>$transportation,'title_id'=>$t1,
    'etrn_uid'=>null,'document_input'=>wjson(['draftProvider'=>'kontur'])];
$providerDetail=['transportationInfo'=>['id'=>$transportation,'status'=>'WaybillReceptionRejected'],
    'docflow'=>['titles'=>[['id'=>$t1,'type'=>'consignorReceptionTitle','status'=>'signed']]]];
$providerRecord=['detail'=>wjson($providerDetail),'source_modified'=>'2026-12-24 07:00:00',
    'provider_status'=>'WaybillReceptionRejected','etrn_status_snapshot'=>null];
expect_etrn(workspace_trip_etrn_repeat_mirror_stage($linked,$providerRecord,$t1)['code']==='reception-rejected',
    'A matching locked provider record confirms refusal');
$providerDetail['docflow']['titles'][0]['id']=$t3;
$providerRecord['detail']=wjson($providerDetail);
$receiptEvent=['id'=>$t1,'title'=>'Т1','actor'=>'Грузоотправитель','status'=>'verifying','at'=>'2026-12-24T06:59:59Z'];
$receipt=['state'=>'r-consignor-signed','sourceAt'=>'2026-12-24T06:59:50Z','transportationId'=>$transportation,
    'initialTitleId'=>$t1,'currentTitles'=>[$receiptEvent],'titles'=>[$receiptEvent]];
$flow=$providerDetail;
$flow['docflow']['titles'][0]['createdAt']='2026-12-24T06:59:58Z';
$binding=$linked+['konturDraftBound'=>true];
$signed=workspace_trip_etrn_from_kontur($flow,$binding,$providerRecord);
$accepted=workspace_trip_etrn_confirmed_snapshot($signed,$receipt,$linked);
expect_etrn($accepted['initialTitleId']===$t3 && workspace_trip_etrn_status($accepted)['code']==='reception-rejected'
    && array_column($accepted['titles'],'status')===['verifying','sent'],
    'A unique signed T1 can supersede a local receipt before the send response arrives');
expect_etrn(workspace_trip_etrn_confirmed_snapshot($signed,$receipt)===$receipt
    && workspace_trip_etrn_confirmed_snapshot($signed,$accepted,$linked)===$accepted,
    'Require a validated submission binding and keep event history stable on refresh');
foreach ([
    ['transportationId'=>$t1], ['updatedAt'=>'2026-12-24T06:59:49Z'], ['updatedAt'=>$receipt['sourceAt']],
    ['unconfirmed'=>true], ['currentTitles'=>[]], ['currentTitles'=>[$receiptEvent,$signed['titles'][0]]],
] as $conflict) {
    expect_etrn(workspace_trip_etrn_confirmed_snapshot(array_replace($signed,$conflict),$receipt,$linked)===$receipt,
        'Reject stale, foreign, ambiguous or unconfirmed evidence without changing the saved receipt');
}
expect_etrn(workspace_trip_etrn_confirmed_snapshot($signed,$receipt,array_replace($linked,['title_id'=>$t3]))===$receipt,
    'A receipt belonging to another send cannot be promoted');
$invalid=$flow;
$invalid['docflow']['titles'][0]['status']='invalidSignature';
$failed=workspace_trip_etrn_from_kontur($invalid,$binding,$providerRecord);
expect_etrn(workspace_trip_etrn_status(workspace_trip_etrn_confirmed_snapshot($failed,$receipt,$linked))['code']==='signature-error',
    'A rejected signature must also leave pending verification');
$flow['docflow']['titles'][]=array_replace($flow['docflow']['titles'][0],['id'=>$transportation]);
expect_etrn(workspace_trip_etrn_from_kontur($flow,$binding,$providerRecord)===null
    && workspace_trip_etrn_from_kontur($providerDetail,$linked,$providerRecord)===null,
    'Only one eligible provider T1 can reconcile a receipt');
expect_etrn(workspace_trip_etrn_repeat_mirror_stage($linked,$providerRecord,$t1)===null,
    'An older refusal cannot confirm repeat after the provider initial title changes');
expect_etrn(workspace_trip_etrn_repeat_mirror_stage($linked,$providerRecord,$t3)['code']==='reception-rejected',
    'A previously confirmed provider title can replace the locally stored draft title');
$providerRecord['provider_status']='OnTheWay';
expect_etrn(workspace_trip_etrn_repeat_mirror_stage($linked,$providerRecord,$t3)===null,
    'A disagreement between the latest summary and raw detail cannot confirm repeat');
$providerRecord['provider_status']='WaybillReceptionRejected';
$providerRecord['etrn_status_snapshot']=wjson(['unconfirmed'=>true]);
expect_etrn(workspace_trip_etrn_repeat_mirror_stage($linked,$providerRecord,$t3)===null,
    'The unconfirmed mirror cannot authorize repeat even if cached details show a refusal');
echo "ЭТрН · календарь, массы, валидация и состояния Т1–Т7 проверены.\n";
