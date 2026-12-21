<?php
declare(strict_types=1);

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

function workspace_trip_etrn_enrich_addresses(array $sources,array &$sourceLabels,?array &$directoryCache=null,
    ?array $pendingSources=null,bool $legacyPending=false,array $addressEntries=[],?array &$selectedAddresses=null): array {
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
        if (($selected['source']??null)===$address && ($selected['state']??null)==='confirmed') {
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
            $confirmed=($pendingSources[$side]['address']??null)===$address ? $pendingSources[$side]['parts'] : [];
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
