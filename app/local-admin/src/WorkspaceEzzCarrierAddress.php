<?php
declare(strict_types=1);

function workspace_ezz_carrier_address_identity(array $data,array $organization): ?array {
    $inn=$data['carrierInn']??'';
    $legal=($organization['OrganizationType']??'')==='Juridical';
    if (!is_string($inn) || ($organization['Inn']??null)!==$inn || !empty($organization['IsForeign'])
        || (!$legal && ($organization['OrganizationType']??'')!=='Individual')
        || !preg_match($legal ? '/^[0-9]{10}$/D' : '/^[0-9]{12}$/D',$inn)) return null;
    $kpp=$legal ? ($organization['Kpp']??'') : '';
    if (!is_string($kpp) || ($legal && !preg_match('/^[0-9]{9}$/D',$kpp))) return null;
    $participant=$organization['FnsParticipantId']??'';
    if (!is_string($participant) || $participant==='' || (($data['recipientParticipant']??'')!==''
        && strcasecmp($data['recipientParticipant'],$participant)!==0)) return null;
    return ['inn'=>$inn,'kpp'=>$kpp,'type'=>$legal ? 'LEGAL' : 'INDIVIDUAL'];
}

function workspace_ezz_carrier_address_valid(array $address): bool {
    $lengths=['ZipCode'=>6,'Region'=>2,'Territory'=>255,'City'=>255,'Locality'=>255,'Street'=>255,
        'Building'=>20,'Block'=>20,'Apartment'=>20];
    if (array_diff_key($address,$lengths)) return false;
    foreach ($address as $field=>$value) {
        if (!is_string($value) || trim($value)==='' || mb_strlen($value)>$lengths[$field]
            || preg_match('/[\x00-\x1F\x7F]/u',$value)) return false;
    }
    return preg_match('/^[0-9]{6}$/D',$address['ZipCode']??'')===1
        && preg_match('/^[0-9]{2}$/D',$address['Region']??'')===1
        && isset($address['Building']) && (isset($address['City']) || isset($address['Locality']) || isset($address['Street']));
}

function workspace_ezz_dadata_carrier_party(array $suggestions,array $identity): array {
    if (count($suggestions)!==1) return [];
    $candidate=$suggestions[0]['data']??[];
    if (($candidate['inn']??null)!==$identity['inn'] || (($candidate['kpp']??'')!==$identity['kpp'])
        || ($candidate['type']??null)!==$identity['type'] || ($candidate['state']['status']??null)!=='ACTIVE'
        || !empty($candidate['invalid']) || in_array((string)($candidate['address']['data']['qc']??''),['1','3'],true)) return [];
    return is_array($candidate['address']['data']??null) ? $candidate['address']['data'] : [];
}

function workspace_ezz_carrier_building(string $house,string $type): string {
    return in_array(mb_strtolower(trim($type," .")),['','д','дом'],true) ? $house : trim($type.' '.$house);
}

function workspace_ezz_dadata_carrier_address_fields(array $parts): array {
    $level=(string)($parts['fias_level']??'');
    if (($parts['country_iso_code']??null)!=='RU' || !in_array($level,['8','9','75'],true)
        || !empty($parts['unparsed_parts'])
        || !preg_match('/^([0-9]{2})[0-9]+$/D',(string)($parts['region_kladr_id']??''),$region)) return [];
    $house=$level==='75' ? ($parts['stead']??null) : ($parts['house']??null);
    if (!is_string($house) || trim($house)==='') return [];
    $type=$level==='75' ? 'з/у' : (string)($parts['house_type']??'');
    $building=workspace_ezz_carrier_building($house,$type);
    $fields=['ZipCode'=>$parts['postal_code']??'','Region'=>$region[1],
        'Territory'=>$parts['area_with_type']??'','City'=>$parts['city_with_type']??'',
        'Locality'=>$parts['settlement_with_type']??'','Street'=>$parts['street_with_type']??$parts['planning_structure_with_type']??'',
        'Building'=>$building,'Block'=>$parts['block']??'','Apartment'=>$parts['flat']??''];
    foreach (['Block'=>['block_type','block'],'Apartment'=>['flat_type','flat']] as $target=>[$type,$key]) {
        if ($fields[$target]!=='' && is_string($parts[$type]??null) && is_string($parts[$key]??null)) {
            $fields[$target]=trim($parts[$type].' '.$parts[$key]);
        }
    }
    if (is_string($parts['room']??null) && $parts['room']!=='') {
        $room=trim(($parts['room_type']??'').' '.$parts['room']);
        $fields['Apartment']=$fields['Apartment']==='' ? $room : $fields['Apartment'].', '.$room;
    }
    $fields=array_filter($fields,static fn(mixed $value): bool=>$value!=='');
    return workspace_ezz_carrier_address_valid($fields) ? $fields : [];
}

function workspace_ezz_carrier_address_cache(int $carrierId,array $identity): array {
    if (!$carrierId) return [];
    $profile=workspace_client_catalog_metadata('carrier_legal_address_'.$carrierId);
    $address=$profile['address']??null;
    return ($profile['identity']??null)===$identity && ($profile['checkedAt']??0)>time()-86400
        && is_array($address) && workspace_ezz_carrier_address_valid($address) ? $address : [];
}

function workspace_ezz_onec_carrier_address_fields(array $parties,array $identity,array $region): array {
    if (count($parties)!==1) return [];
    $party=reset($parties);
    if (($party['ИНН']??null)!==$identity['inn']
        || ($identity['type']==='LEGAL' && trim((string)($party['КПП']??''))!==$identity['kpp'])) return [];
    $contacts=$party['КонтактнаяИнформация']??[];
    if (!is_array($contacts)) return [];
    $contacts=array_values(array_filter($contacts,static fn(mixed $contact): bool=>is_array($contact)
        && ($contact['Тип']??null)==='Адрес' && ($contact['Вид_Key']??null)===INTEGRATION_ONEC_COUNTERPARTY_LEGAL_ADDRESS));
    if (count($contacts)!==1) return [];
    $contact=$contacts[0];
    $value=$contact['Значение']??null;
    $xml=$contact['ЗначенияПолей']??null;
    if (!is_string($value) || !is_string($xml) || $xml==='' || strlen($xml)>16384) return [];
    $address=json_decode($value,true);
    if (!is_array($address) || (string)($address['countryCode']??'')!=='643'
        || !is_string($address['houseNumber']??null) || trim($address['houseNumber'])==='') return [];
    $doc=new DOMDocument();
    if (!$doc->loadXML($xml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) || $doc->doctype) return [];
    $xpath=new DOMXPath($doc);
    $xpath->registerNamespace('a','http://www.v8.1c.ru/ssl/contactinfo');
    $xpath->registerNamespace('xsi','http://www.w3.org/2001/XMLSchema-instance');
    $xmlAddressPath='/a:КонтактнаяИнформация/a:Состав/a:Состав[@xsi:type="АдресРФ"]';
    $regionNodes=$xpath->query($xmlAddressPath.'/a:СубъектРФ');
    if (!$regionNodes || $regionNodes->length!==1) return [];
    $zipNodes=$xpath->query($xmlAddressPath.'/a:ДопАдрЭл[@ТипАдрЭл="10100000"]/@Значение');
    if ($zipNodes->length>1 || ($zipNodes->length===1 && $zipNodes->item(0)->textContent!==($address['ZIPcode']??null))) return [];
    $regionName=workspace_trip_etrn_address_key($regionNodes->item(0)->textContent);
    if ($regionName==='') return [];
    $city=trim((string)($address['city']??''));
    $settlementField=!empty($address['locality']) ? 'locality' : 'settlement';
    $locality=trim((string)($address[$settlementField]??''));
    $regionCode='';
    $areaName=workspace_trip_etrn_address_key(trim(($address['area']??'').' '.($address['areaType']??'')));
    if ($areaName===$regionName && preg_match('/^([0-9]{2})0{11}$/D',(string)($address['areaCode']??''),$matches)) {
        $regionCode=$matches[1];
    } elseif (preg_match('/^[0-9]{2}$/D',$region['code']??'')
        && $regionName===workspace_trip_etrn_address_key($region['name']??'')
        && workspace_trip_etrn_address_key($locality ?: $city)===workspace_trip_etrn_address_key($region['settlement']??'')) {
        $regionCode=$region['code'];
    }
    if ($regionCode==='') return [];
    if (workspace_trip_etrn_address_key($locality)===workspace_trip_etrn_address_key($city)) $locality='';
    $street=trim((string)($address['street']??''));
    if ($street==='') return [];
    $extra=[];
    foreach (['buildings'=>'Block','apartments'=>'Apartment'] as $field=>$target) {
        $parts=$address[$field]??[];
        if (!is_array($parts)) return [];
        foreach ($parts as $part) {
            if (!is_array($part) || !is_string($part['number']??null) || trim($part['number'])==='') return [];
            $type=trim((string)($part['type']??''));
            if ($field==='apartments' && in_array(mb_strtolower(trim($type," .")),['кв','квартира'],true)) $type='';
            $extra[$target][]=trim($type.' '.$part['number']);
        }
    }
    $districtField=!empty($address['munDistrict']) ? 'munDistrict' : 'district';
    $fields=array_filter(['ZipCode'=>$address['ZIPcode']??'','Region'=>$regionCode,
        'Territory'=>!empty($address[$districtField]) ? trim(($address[$districtField.'Type']??'').' '.$address[$districtField]) : '',
        'City'=>$city!=='' ? trim(($address['cityType']??'').' '.$city) : '',
        'Locality'=>$locality!=='' ? trim(($address[$settlementField.'Type']??'').' '.$locality) : '',
        'Street'=>trim(($address['streetType']??'').' '.$street),
        'Building'=>workspace_ezz_carrier_building($address['houseNumber'],(string)($address['houseType']??'')),
        'Block'=>implode(', ',$extra['Block']??[]),
        'Apartment'=>implode(', ',$extra['Apartment']??[])],static fn(mixed $value): bool=>$value!=='');
    return workspace_ezz_carrier_address_valid($fields) ? $fields : [];
}

function workspace_ezz_carrier_legal_address(int $carrierId,array $data,array $organization,?string &$source=null): array {
    $source=null;
    $identity=workspace_ezz_carrier_address_identity($data,$organization);
    if ($identity===null || !empty($organization['IsTest'])) return [];
    $address=workspace_ezz_carrier_address_cache($carrierId,$identity);
    if ($address) {
        $source='DaData';
        return $address;
    }
    $result=workspace_trip_etrn_party_lookup('dadata',['ezz-carrier-legal-address-v2',$identity],true,
        static function(array $keys) use($identity): string {
            $query=['query'=>$identity['inn'],'count'=>2];
            if ($identity['kpp']!=='') $query['kpp']=$identity['kpp'];
            $suggestions=integration_dadata_suggestions($keys['apiKey'],'findById/party',$query,
                static fn(string $service,string $url,array $data,array $headers): array=>
                    integration_http_json($service,$url,$data,$headers,timeout:2));
            $parts=workspace_ezz_dadata_carrier_party($suggestions,$identity);
            if (($parts['country_iso_code']??null)!=='RU') return '';
            $fields=workspace_ezz_dadata_carrier_address_fields($parts);
            $region=[];
            $settlement=trim((string)(($parts['settlement']??'') ?: ($parts['city']??'')));
            if ($settlement!=='' && preg_match('/^([0-9]{2})[0-9]+$/D',(string)($parts['region_kladr_id']??''),$matches)
                && !empty($parts['region_with_type'])) {
                $region=['code'=>$matches[1],'name'=>$parts['region_with_type'],'settlement'=>$settlement];
            }
            return $fields || $region ? wjson(['fields'=>$fields,'region'=>$region]) : '';
        });
    $candidate=json_decode($result,true);
    $address=$candidate['fields']??[];
    if (is_array($address) && workspace_ezz_carrier_address_valid($address)) {
        $source='DaData';
        return $address;
    }
    $region=$candidate['region']??[];
    if (!workspace_ezz_contract_cache_available()) return [];
    $inn=$identity['inn'];
    $rows=workspace_contract_party_records('counterparties',[$inn],live:true)[$inn]??[];
    $parties=workspace_contract_parties('counterparties',$inn,$identity['kpp'],$rows,allowBlockedFallback:true);
    $address=workspace_ezz_onec_carrier_address_fields($parties,$identity,$region);
    if ($address) $source='1С';
    return $address;
}

function workspace_ezz_remember_carrier_legal_address(array $table,array $trip,array $data,array $organization,array $address): void {
    $identity=workspace_ezz_carrier_address_identity($data,$organization);
    if ($identity===null || !empty($organization['IsTest']) || !workspace_ezz_carrier_address_valid($address)) return;
    $carrierId=(int)$trip['carrier_id'];
    $catalog=(int)(vitrine_catalog_links($table)['S']['id']??0);
    if ($carrierId && $catalog && workspace_carrier_fleet_can_edit($catalog)) {
        workspace_transaction(static function() use($table,$trip,$identity,$address,$carrierId,$catalog): void {
            workspace_current_role_codes(true);
            workspace_role_matrix_state(true);
            workspace_ezz_require($table);
            $recordId=(int)$trip['id'];
            $fresh=workspace_ezz_trips($table,[$recordId],true,true)[$recordId]??null;
            if (!$fresh || !$fresh['mayManage'] || (int)$fresh['carrier_id']!==$carrierId
                || !workspace_carrier_fleet_can_edit($catalog) || workspace_ezz_carrier_address_cache($carrierId,$identity)) return;
            $carrier=workspace_trip_carrier_name_candidate($table,$carrierId,true);
            if ($carrier===null || $carrier['inn']!==$identity['inn'] || $carrier['catalog']!==$catalog) return;
            $storedKpp=workspace_carrier_entry_details($carrierId)['kpp'];
            if ($storedKpp!=='' && $storedKpp!==$identity['kpp']) return;
            $previous=workspace_client_catalog_metadata('carrier_legal_address_'.$carrierId);
            wquery('INSERT INTO workspace_meta VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                ['carrier_legal_address_'.$carrierId,wjson(['identity'=>$identity,'address'=>$address,'checkedAt'=>time()])]);
            $previousAddress=$previous['address']??[];
            if (($previous['identity']??null)!==$identity || !is_array($previousAddress)
                || !workspace_ezz_carrier_address_valid($previousAddress) || count($previousAddress)!==count($address)
                || array_diff_assoc($previousAddress,$address)) {
                workspace_audit(['category'=>'catalog','action'=>'edit','label'=>'Юридический адрес перевозчика',
                    'after'=>['carrierId'=>$carrierId,'inn'=>$identity['inn'],'kpp'=>$identity['kpp'],'source'=>'DaData']]);
            }
        },stableAccess:true);
    }
}
