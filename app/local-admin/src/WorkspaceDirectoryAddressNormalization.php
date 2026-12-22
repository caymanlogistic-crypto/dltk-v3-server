<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripEtrnXml.php';
require_once __DIR__.'/WorkspaceTripEtrnParties.php';

const WORKSPACE_DIRECTORY_ADDRESS_PREFIX='etrn_directory_address_';

function workspace_directory_address_key(string $address): string {
    return WORKSPACE_DIRECTORY_ADDRESS_PREFIX.hash('sha256',trim($address));
}

function workspace_directory_address_entry_key(int $entryId): string {
    return 'etrn_directory_address_entry_'.$entryId;
}

function workspace_directory_address_store_entry(int $entryId,array $record): bool {
    $key=workspace_directory_address_entry_key($entryId);
    $before=workspace_directory_address_records([$key])[$key]??null;
    if ($before==$record) return false;
    wquery('INSERT INTO workspace_meta(`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=?',
        [$key,wjson($record),wjson($record)]);
    workspace_audit(['category'=>'catalog','label'=>'Адрес для ЭДО','action'=>'edit',
        'before'=>$before===null ? null : ['id'=>$entryId]+$before,'after'=>['id'=>$entryId]+$record]);
    return true;
}

function workspace_directory_address_records(array $keys): array {
    $records=[];
    foreach (array_chunk(array_values(array_unique($keys)),200) as $batch) {
        $placeholders=implode(',',array_fill(0,count($batch),'?'));
        foreach (wquery('SELECT `key`,value FROM workspace_meta WHERE `key` IN ('.$placeholders.')',$batch) as $row) {
            $record=json_decode($row['value'],true);
            if (is_array($record)) $records[$row['key']]=$record;
        }
    }
    return $records;
}

function workspace_directory_edo_address(string $source,?array $record): ?array {
    if (($record['source']??null)!==trim($source) || ($record['state']??null)!=='confirmed') return null;
    if (($record['confirmationMethod']??null)==='dadata') {
        $address=$record['verifiedAddress']??null;
        if (!is_string($address) || !workspace_trip_etrn_address_line_valid($address)
            || workspace_trip_etrn_gar_id($record['fiasId']??null)===''
            || !in_array($record['fiasLevel']??null,['8','75'],true)) return null;
        return ['address'=>$address,'code'=>'','parts'=>[]];
    }
    $code=workspace_trip_etrn_gar_id($record['konturFiasId']??null);
    $parts=$record['parts']??[];
    if ($code==='' || !is_array($parts) || array_filter($parts,static fn($part): bool=>!is_string($part))
        || !workspace_directory_address_valid_for_t1($parts,verifiedGar:true)
        || isset($record['officialZip']) && $record['officialZip']!==$parts['Zip']) return null;
    $building=trim($parts['Building']);
    if (preg_match('/^\d/u',$building)) $building='д. '.$building;
    $segments=array_filter(array_map('trim',[$parts['Zip'],$parts['City'],$parts['Street'],$building]));
    $address=$record['verifiedAddress']??implode(', ',$segments);
    if (!is_string($address) || !workspace_trip_etrn_address_line_valid($address)) return null;
    return ['address'=>$address,'code'=>$code,'parts'=>$parts];
}

function workspace_directory_address_confirmation_issue(string $source,?array $record): ?string {
    $reason=$record['reason']??null;
    return ($record['source']??null)===trim($source) && ($record['state']??null)==='review'
        && is_string($reason) && $reason!=='' ? $reason : null;
}

function workspace_directory_address_store_review(int $entryId,string $ordinary,array $review): bool {
    if (($review['source']??null)!==$ordinary || ($review['state']??null)!=='review') return false;
    $key=workspace_directory_address_entry_key($entryId);
    $legacyKey=workspace_directory_address_key($ordinary);
    $records=workspace_directory_address_records([$key,$legacyKey]);
    $current=$records[$key]??null;
    if (workspace_directory_edo_address($ordinary,$current)!==null
        || workspace_directory_edo_address($ordinary,$records[$legacyKey]??null)!==null
        || workspace_directory_address_confirmation_issue($ordinary,$current)===$review['reason']) return false;
    return workspace_directory_address_store_entry($entryId,$review);
}

function workspace_trip_etrn_dadata_suggestion_address(array $item): ?string {
    if (!is_string($item['address']??null)) return null;
    $address=trim($item['address']);
    foreach (['house','street','region_kladr_id','city','city_district','flat'] as $name) {
        if (isset($item[$name]) && !is_string($item[$name])) return $address;
    }
    $house=trim($item['house']??'');
    $street=workspace_trip_etrn_gar_component_key($item['street']??'');
    if ($house==='' || $street==='' || !preg_match('/^77[0-9]*$/D',$item['region_kladr_id']??'')
        || workspace_trip_etrn_gar_component_key($item['city']??'')!=='москва') return $address;

    $parts=array_map('trim',explode(',',$address));
    $keys=array_map('workspace_trip_etrn_gar_component_key',$parts);
    $cityIndex=array_search('москва',$keys,true);
    $streetIndex=array_search($street,$keys,true);
    if ($cityIndex===false || $streetIndex===false || $streetIndex<=$cityIndex) return $address;
    $housePattern='~^(?:д(?:ом)?|зд(?:ание)?|влд?|владение|домовладение)\.?\h*'.preg_quote($house,'~').'(?=\h|$)~ui';
    if (!preg_grep($housePattern,array_slice($parts,$streetIndex+1))) return $address;

    $district=workspace_trip_etrn_gar_component_key($item['city_district']??'');
    $remove=[];
    foreach (array_slice($parts,0,$streetIndex,true) as $index=>$part) {
        if ($district!=='' && $keys[$index]===$district
            && preg_match('/^(?:район|р-н)\.?\h+|\h+(?:район|р-н)\.?$/uiD',$part)) {
            $remove[$index]=true;
        }
    }
    $flat=trim($item['flat']??'');
    $tail=array_key_last($parts);
    if ($flat!=='' && preg_match('~^(?:кв|квартира)\.?\h+(?:№\h*)?'.preg_quote($flat,'~').'$~uiD',$parts[$tail])) {
        $remove[$tail]=true;
    }
    return $remove ? implode(', ',array_diff_key($parts,$remove)) : $address;
}

function workspace_directory_address_dadata_check(string $address,?callable $lookup=null): array {
    $check=['source'=>$address,'confirmationMethod'=>'dadata','checkedAt'=>gmdate(DATE_ATOM)];
    $review=static fn(string $reason): array=>$check+['state'=>'review','reason'=>$reason];
    if (mb_strlen($address)>300 || !workspace_trip_etrn_address_line_valid($address)) {
        return $review('Введите адрес одной строкой до 300 символов. Уберите телефон, почту и другие контакты.');
    }
    try {
        $items=$lookup!==null ? $lookup($address,1)
            : integration_dadata_suggest_addresses(integrations_enabled_keys('dadata')['apiKey']??'',$address,1);
    } catch (ApiError|IntegrationServiceError) {
        throw new ApiError('address_verification_unavailable','ДаДата недоступна. Повторите проверку позже.',503);
    }
    if (!$items) return $review('ДаДата не нашла этот адрес. Уточните населённый пункт, улицу и номер дома или участка.');
    if (count($items)!==1 || !is_array($items[0]??null)) {
        return $review('ДаДата не определила один точный адрес. Выберите конкретный дом, строение или участок.');
    }
    $item=$items[0];
    $formatted=workspace_trip_etrn_dadata_suggestion_address($item);
    [$enteredParts,$enteredBuilding]=workspace_trip_etrn_gar_split_address($address);
    [$actualParts,$actualBuilding]=workspace_trip_etrn_gar_split_address($formatted??'');
    $level=$item['fias_level']??'';
    if (is_int($level)) $level=(string)$level;
    if (!in_array($level,['8','75'],true)) {
        $object=$enteredBuilding!=='' ? ' «'.$enteredBuilding.'»' : '';
        return $review('ДаДата не подтвердила дом, строение или участок'.$object.'. Выберите точный адрес объекта из подсказок.');
    }
    $isPlot=$level==='75';
    $type=$item[$isPlot ? 'stead_type' : 'house_type']??null;
    $number=$item[$isPlot ? 'stead' : 'house']??null;
    $code=workspace_trip_etrn_gar_id($item['fias_id']??null);
    $objectCode=workspace_trip_etrn_gar_id($item[$isPlot ? 'stead_fias_id' : 'house_fias_id']??null);
    if ($code==='' || (($isPlot || ($item['house_fias_id']??'')!=='') && $code!==$objectCode)
        || !is_string($type) || $type==='' || !is_string($number) || $number==='') {
        return $review($isPlot ? 'ДаДата не подтвердила отдельный код ФИАС участка. Уточните номер участка.'
            : 'ДаДата не подтвердила отдельный код ФИАС здания. Уточните дом, корпус и строение.');
    }
    if (!in_array($item['fias_actuality_state']??'0',['0',0],true)) {
        return $review('ДаДата нашла устаревший адрес. Выберите действующий адрес из подсказок.');
    }
    $object=$type.' '.$number;
    if (!$isPlot && ($item['block']??'')!=='') {
        if (!is_string($item['block_type']??null) || $item['block_type']==='' || !is_string($item['block'])) {
            return $review('ДаДата не подтвердила тип корпуса или строения. Уточните эту часть адреса.');
        }
        $object.=' '.$item['block_type'].' '.$item['block'];
    }
    $buildingKey=static fn(string $value): string=>workspace_trip_etrn_gar_building_key(
        (string)preg_replace('/^(?:земельный\h+участок|участок|уч)(?=\.?\h|\d)\.?\h*/ui','уч ',$value));
    if (($isPlot && $buildingKey($type.' 1')!=='уч1') || $buildingKey($actualBuilding)!==$buildingKey($object)
        || ($buildingKey($enteredBuilding)!==$buildingKey($object)
            && !(!$isPlot && $buildingKey($type)==='д' && ($item['block']??'')==='' && $buildingKey($enteredBuilding)===$buildingKey($number)))) {
        return $review('ДаДата указала объект «'.$object.'». Сверьте номер и тип дома, корпуса, строения или участка.');
    }
    preg_match('/^\d{6}(?=[,\h]|$)/u',$address,$enteredZip);
    preg_match('/^\d{6}(?=[,\h]|$)/u',$formatted??'',$formattedZip);
    $postalCode=$item['postal_code']??'';
    if (!is_string($postalCode) || ($postalCode!=='' && !preg_match('/^\d{6}$/D',$postalCode))) {
        return $review('ДаДата вернула некорректный индекс. Уточните адрес объекта.');
    }
    if (($enteredZip[0]??null)!==null && $enteredZip[0]!==$postalCode) {
        return $review($postalCode!=='' ? 'ДаДата указала индекс '.$postalCode.' вместо '.$enteredZip[0].'. Уточните индекс.'
            : 'ДаДата не подтвердила указанный индекс '.$enteredZip[0].'. Уточните индекс.');
    }
    $key=static fn(string $value): string=>workspace_trip_etrn_gar_component_key(
        (string)preg_replace('/[‐‑‒–—−]/u','-',$value));
    $keepAddressPart=static fn(string $part): bool=>!in_array($key($part),['россия','рф'],true);
    $enteredKeys=array_values(array_map($key,array_filter($enteredParts,$keepAddressPart)));
    $actualParts=array_values(array_filter($actualParts,$keepAddressPart));
    $actualKeys=array_map($key,$actualParts);
    $region=$item['region_kladr_id']??'';
    $country=$item['country_iso_code']??'';
    $city=$item['city']??'';
    $settlement=$item['settlement']??'';
    if ($country!=='RU' || !is_string($region) || !preg_match('/^\d{2}\d*$/D',$region)
        || !is_string($city) || !is_string($settlement) || ($city==='' && $settlement==='')
        || $formatted===null || !workspace_trip_etrn_address_line_valid($formatted)
        || ($formattedZip[0]??'')!==$postalCode) {
        return $review('ДаДата не подтвердила регион и населённый пункт одной строкой. Выберите адрес из подсказок и повторите проверку.');
    }
    // The provider can append a locality in parentheses to a street or planning structure.
    $geography=$actualKeys;
    foreach ($actualParts as $part) {
        if (preg_match('/^(.+?)\h+\(([^()]+)\)$/u',$part,$parenthetical)) {
            $geography[]=$key($parenthetical[1]);
            $geography[]=$key($parenthetical[2]);
        }
    }
    $matchesGeography=static function(string $value) use($key,$geography): bool {
        if (in_array($key($value),$geography,true)) return true;
        return preg_match('/^(.+?)\h+\(([^()]+)\)$/u',$value,$parenthetical)
            && in_array($key($parenthetical[1]),$geography,true) && in_array($key($parenthetical[2]),$geography,true);
    };
    foreach (['region'=>'регион','city'=>'город','settlement'=>'населённый пункт',
        'street'=>'улицу','settlement_area'=>'территорию'] as $name=>$label) {
        $structured=$item[$name]??'';
        if (!is_string($structured) || (($structured!=='' || $name==='region') && !$matchesGeography($structured))) {
            return $review('В ответе ДаДаты расходятся строка и её части. Уточните '.$label.' и повторите проверку.');
        }
    }
    if ($enteredKeys!==$actualKeys) {
        foreach (array_keys($enteredKeys+$actualKeys) as $index) {
            if (($enteredKeys[$index]??null)===($actualKeys[$index]??null)) continue;
            $part=$actualParts[$index]??'';
            if ($part!=='') return $review('ДаДата указала «'.$part.'» в этой части адреса. Сверьте с вариантом «'.$formatted.'».');
            break;
        }
        return $review('ДаДата не подтвердила лишнюю часть адреса. Сверьте с вариантом «'.$formatted.'».');
    }
    return $check+['state'=>'confirmed','verifiedAddress'=>$formatted,'fiasId'=>$code,'fiasLevel'=>$level,'parts'=>[]];
}

function workspace_trip_etrn_enrich_addresses(array $sources,array &$sourceLabels,?array &$directoryCache=null,
    ?array $pendingSources=null,bool $legacyPending=false,array $addressEntries=[],?array &$selectedAddresses=null,
    ?array &$storedAddresses=null): array {
    $keys=[];
    foreach (['origin','destination'] as $side) {
        if (trim($sources[$side]??'')!=='') $keys[$side]=workspace_directory_address_key($sources[$side]);
    }
    $records=$directoryCache['normalizedAddresses']??[];
    $entryKeys=array_map('workspace_directory_address_entry_key',$addressEntries);
    $missing=$legacyPending || $pendingSources!==null ? [] :
        array_diff_key(array_fill_keys([...array_values($keys),...array_values($entryKeys)],null),$records);
    if ($missing) {
        $records+=workspace_directory_address_records(array_keys($missing))+$missing;
        if ($directoryCache!==null) $directoryCache['normalizedAddresses']=$records;
    }
    foreach ($keys as $side=>$key) {
        $address=trim($sources[$side]);
        $record=$records[$key]??null;
        $selected=$records[$entryKeys[$side]??'']??null;
        if (isset($entryKeys[$side])) $storedAddresses[$side]=$selected;
        if ($side==='origin' && ($selected['source']??null)===$address && ($selected['state']??null)==='confirmed') {
            $record=$selected;
            $selectedAddresses[$side]=workspace_trip_etrn_gar_id($selected['konturFiasId']??null);
        }
        $confirmed=($record['source']??null)===$address && ($record['state']??null)==='confirmed' ? $record['parts'] : [];
        if ($legacyPending) {
            if (mb_strlen($address)>300) continue;
            // Older pending snapshots were fingerprinted against the then-current result of this read-only lookup.
            $rule=workspace_trip_etrn_site_address_parts($address) ? 'address-v3' : 'address-v2';
            $confirmed=json_decode(workspace_trip_etrn_party_lookup('dadata',[$rule,$address],false,static fn(): string=>''),true)??[];
        } elseif ($pendingSources!==null) {
            $saved=$pendingSources[$side]??[];
            if (($saved['sourceAddress']??$saved['address']??null)===$address) {
                $sources[$side]=$address=$saved['address'];
                $confirmed=$saved['parts']??[];
            } else {
                $confirmed=[];
            }
        } elseif (($edo=workspace_directory_edo_address($address,$selected))!==null) {
            $sources[$side]=$address=$edo['address'];
            $sourceLabels[$side]='Адрес для ЭДО';
            $confirmed=$edo['parts'];
            $selectedAddresses[$side]=$edo['code'];
        }
        if (mb_strlen($address)>300 && !$confirmed) continue;
        $parts=$confirmed+workspace_trip_etrn_explicit_address_parts($address);
        if (!$legacyPending) {
            // JSON columns can reorder object keys. Keep sourceRevision stable after a pending snapshot is saved.
            $parts=array_replace(array_intersect_key(array_fill_keys(WORKSPACE_ETRN_ADDRESS_PARTS,''),$parts),$parts);
        }
        foreach ($parts as $field=>$value) {
            $sources[$side.$field]=$value;
            $sourceLabels[$side.$field]=isset($confirmed[$field]) ? 'Справочник · проверенный адрес'
                : ($sourceLabels[$side]??($side==='origin' ? 'Адрес терминала · E' : 'Адрес точки выгрузки · K'));
        }
    }
    return $sources;
}

function workspace_directory_address_valid_for_t1(array $parts,bool $verifiedGar=false): bool {
    return workspace_trip_etrn_structured_address_valid($parts,$verifiedGar);
}
