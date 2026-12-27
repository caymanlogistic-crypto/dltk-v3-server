<?php
declare(strict_types=1);

const TRIP_BILLING_RECIPIENT_PROPERTY='ДиадокИдентификаторЭДО';
const TRIP_BILLING_SENDER_PROPERTY='ДиадокИдентификаторЭДОДляОрганизации';

function trip_billing_draft_routing_error(string $message): ApiError {
    return new ApiError('billing_recipient',$message,409);
}

/** Read the live publication configured in Integrations even when all invoice writes are disabled. */
function trip_billing_draft_onec_reader(): Closure {
    $provider=INTEGRATION_ONEC_LIVE_PROVIDER;
    $keys=integrations_enabled_keys($provider);
    $mode=trip_billing_onec_parameters($provider,$keys);
    $configFile=getenv('DLTK_CONFIG_FILE') ?: project_root().'/config/runtime.ini';
    $ca=dirname($configFile).'/ca-bundle.pem';
    if (is_readable($ca)) $mode['caFile']=$ca;
    return static fn(string $path): array=>trip_billing_onec_http(
        ['keys'=>$keys,'mode'=>$mode],'GET',$mode['url'].$path,null,null,150000);
}

function trip_billing_draft_edo_properties(callable $read): array {
    $names=[TRIP_BILLING_RECIPIENT_PROPERTY,TRIP_BILLING_SENDER_PROPERTY];
    [$buyer,$seller]=$names;
    $result=$read(rawurlencode('ChartOfCharacteristicTypes_ДополнительныеРеквизитыИСведения').'?'
        .http_build_query(['$format'=>'json','$select'=>'Ref_Key,Имя',
            '$filter'=>"DeletionMark eq false and (Имя eq '$buyer' or Имя eq '$seller')",'$top'=>3],'','&',PHP_QUERY_RFC3986));
    $rows=$result['data']['value']??null;
    $refs=[];
    if (($result['http']??null)===200 && is_array($rows) && count($rows)===count($names)) {
        foreach ($rows as $row) {
            $name=$row['Имя']??null;
            $ref=onec_data_guid($row['Ref_Key']??null);
            if (!in_array($name,$names,true) || $ref===null || isset($refs[$name]) || in_array($ref,$refs,true)) break;
            $refs[$name]=$ref;
        }
    }
    if (count($refs)!==count($names)) {
        throw trip_billing_draft_routing_error('Проверьте свойства отправителя и получателя Диадока в 1С.');
    }
    return $refs;
}

function trip_billing_draft_edo_value(callable $read,string $refType,string $object,string $property): ?string {
    $type='StandardODATA.'.$refType;
    $path=rawurlencode('InformationRegister_ДополнительныеСведения')
        .'('.rawurlencode('Объект')."='$object',".rawurlencode('Свойство_Key')."=guid'$property',"
        .rawurlencode('Объект_Type')."='".rawurlencode($type)."')?"
        .http_build_query(['$format'=>'json','$select'=>'Объект,Объект_Type,Свойство_Key,Значение_Type,Значение'],
            '','&',PHP_QUERY_RFC3986);
    $result=$read($path);
    if (($result['http']??null)===404) return null;
    $row=$result['data']??[];
    $value=$row['Значение']??null;
    if (($result['http']??null)!==200 || onec_data_guid($row['Объект']??null)!==$object || ($row['Объект_Type']??null)!==$type
        || onec_data_guid($row['Свойство_Key']??null)!==$property || ($row['Значение_Type']??null)!=='Edm.String'
        || !is_string($value) || !preg_match('/^[0-9A-Za-z-]{4,100}$/D',$value)) {
        throw trip_billing_draft_routing_error('Не удалось подтвердить идентификатор ЭДО в 1С.');
    }
    return $value;
}

function trip_billing_draft_edo_organization(array $organization,string $participant,string $inn): bool {
    return ($organization['IsActive']??false)===true && ($organization['IsTest']??null)===false
        && ($organization['Inn']??null)===$inn && is_string($organization['FnsParticipantId']??null)
        && strcasecmp($organization['FnsParticipantId'],$participant)===0;
}

function trip_billing_draft_edo_boxes(array $organization): array {
    $boxes=$organization['Boxes']??null;
    if (!is_array($boxes)) return [];
    return array_map(static fn(mixed $box): ?string=>integration_diadoc_id(is_array($box) ? ($box['BoxId']??null) : null),$boxes);
}

/** Resolve the recipient by the exact 1C EDI identifier. A roaming box can have a different KPP. */
function trip_billing_draft_edo_route(array $details,array $seller,string $sendingBox,callable $read,callable $diadoc): array {
    $refs=[];
    foreach (['buyer','contract','seller'] as $name) {
        $refs[$name]=onec_data_guid($details[$name]??null);
        if ($refs[$name]===null) throw trip_billing_draft_routing_error('Сверьте в 1С договор, поставщика и покупателя.');
    }
    $buyerInn=$details['buyerDetails']['inn']??'';
    $senderBox=integration_diadoc_id($sendingBox);
    if ($senderBox===null || !preg_match('/^\d{10}(?:\d{2})?$/D',$buyerInn) || $buyerInn===$seller['inn']) {
        throw trip_billing_draft_routing_error('Сверьте в ЛК отправителя и покупателя.');
    }

    $properties=trip_billing_draft_edo_properties($read);
    $recipientProperty=$properties[TRIP_BILLING_RECIPIENT_PROPERTY];
    $recipient=trip_billing_draft_edo_value($read,'Catalog_ДоговорыКонтрагентов',$refs['contract'],$recipientProperty)
        ?? trip_billing_draft_edo_value($read,'Catalog_Контрагенты',$refs['buyer'],$recipientProperty);
    $sender=trip_billing_draft_edo_value($read,'Catalog_Организации',$refs['seller'],$properties[TRIP_BILLING_SENDER_PROPERTY]);
    if ($recipient===null || $sender===null || strcasecmp($recipient,$sender)===0) {
        throw trip_billing_draft_routing_error('Проверьте в 1С ящики Диадока для договора, покупателя и поставщика.');
    }

    $from=$diadoc('/GetOrganization',['fnsParticipantId'=>$sender]);
    if (!trip_billing_draft_edo_organization($from,$sender,$seller['inn']) || ($from['Kpp']??null)!==$seller['kpp']
        || count(array_keys(trip_billing_draft_edo_boxes($from),$senderBox,true))!==1) {
        throw trip_billing_draft_routing_error('Ящик отправителя Диадока не совпадает с настройкой 1С.');
    }
    $to=$diadoc('/GetOrganization',['fnsParticipantId'=>$recipient]);
    $boxes=trip_billing_draft_edo_boxes($to);
    $box=count($boxes)===1 ? reset($boxes) : null;
    if (!trip_billing_draft_edo_organization($to,$recipient,$buyerInn) || $box===null || $box===$senderBox) {
        throw trip_billing_draft_routing_error('Для получателя из 1С нужен один действующий ящик Диадока.');
    }
    $relationship=$diadoc('/V3/GetCounteragent',['myBoxId'=>$senderBox,'counteragentBoxId'=>$box]);
    if (($relationship['CurrentStatus']??null)!=='IsMyCounteragent') {
        throw trip_billing_draft_routing_error('Получатель из 1С не подтверждён как контрагент в Диадоке.');
    }
    return ['box'=>$box,'sender'=>$from['FnsParticipantId'],'recipient'=>$to['FnsParticipantId']];
}

function trip_billing_resolve_draft_recipient(array $details,string $box): array {
    try {
        $read=trip_billing_draft_onec_reader();
        $seller=trip_billing_print_party(trip_billing_offline_party('organizations',$details['seller']),true);
        return trip_billing_draft_edo_route($details,$seller,$box,$read,
            static fn(string $path,array $params): array=>integration_diadoc_request(integration_diadoc_access(true),$path,$params,null,false,12));
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus===404) {
            throw trip_billing_draft_routing_error('Ящик из настройки 1С не найден в Диадоке.');
        }
        throw new ApiError('billing_recipient','Не удалось получить ящик Диадока из 1С. Проверьте подключения и повторите.',503);
    }
}
