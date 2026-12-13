<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';

function workspace_trip_etrn_dadata_kpp(array $companies,string $inn): string {
    $values=[];
    foreach ($companies as $company) {
        if (($company['inn']??null)!==$inn || ($company['status']??null)!=='ACTIVE') continue;
        $kpp=$company['kpp']??'';
        if (is_string($kpp) && preg_match('/^[0-9]{9}$/D',$kpp)) $values[$kpp]=true;
    }
    return count($values)===1 ? (string)array_key_first($values) : '';
}

function workspace_trip_etrn_participant_ids(array $participants,string $inn,string $kpp,string $operator): array {
    $ids=[];
    foreach ($participants as $party) {
        if (($party['Inn']??null)!==$inn || ($kpp!=='' && ($party['Kpp']??null)!==$kpp)
            || ($party['IsActive']??true)!==true || ($party['IsTest']??false)!==false) continue;
        $id=$party['FnsParticipantId']??'';
        if (!is_string($id) || !preg_match('/^2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155}$/iD',$id)) continue;
        if ($operator!=='' && strtoupper(substr($id,0,3))!==$operator) continue;
        $ids[strtoupper($id)]=$id;
    }
    return array_values($ids);
}

function workspace_trip_etrn_diadoc_search(string $inn,string $kpp,string $operator,callable $request,callable $findBoxes): string {
    $organizations=$request('/GetOrganizationsByInnKpp',['inn'=>$inn]+($kpp==='' ? [] : ['kpp'=>$kpp]));
    $ids=workspace_trip_etrn_participant_ids($organizations['Organizations']??[],$inn,$kpp,$operator);
    if ($ids) return count($ids)===1 ? $ids[0] : '';
    if ($operator!=='' && $operator!=='2BM' && (strlen($inn)===12 || $kpp!=='')) {
        $boxes=$findBoxes();
        if (count($boxes)!==1) return '';
        $response=$request('/SearchFnsParticipants',['myBoxId'=>$boxes[0]],['Inn'=>$inn]+($kpp==='' ? [] : ['Kpp'=>$kpp]));
        if (($response['Status']??null)!=='OkFnsParticipantSearchStatus') return '';
        $roaming=workspace_trip_etrn_participant_ids($response['Participants']??[],$inn,$kpp,$operator);
        return count($roaming)===1 ? $roaming[0] : '';
    }
    return '';
}

function workspace_trip_etrn_diadoc_participant(string $inn,string $kpp,string $operator): string {
    $lookup=static fn(string $access): string=>workspace_trip_etrn_diadoc_search($inn,$kpp,$operator,
        static fn(string $path,array $params,?array $body=null): array=>integration_diadoc_request($access,$path,$params,$body),
        static fn(): array=>integration_diadoc_boxes($access));
    try {
        return $lookup(integration_diadoc_access(true));
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus!==401) throw $error;
        return $lookup(integration_diadoc_access(true,refresh:true));
    }
}

function workspace_trip_etrn_party_lookup(string $provider,array $criteria,bool $refresh,callable $query): string {
    try {
        $entry=integrations_read()[$provider];
        if (!$entry['enabled'] || !integrations_has_keys($provider,$entry['keys'])) return '';
        $key=hash('sha256',wjson([$provider,$entry['version'],$criteria]));
        $path=private_dir().'/etrn-party-'.$key.'.json';
        $cached=json_decode(is_file($path) ? (string)@file_get_contents($path,false,null,0,2048) : 'null',true);
        if (is_string($cached['value']??null) && ($cached['until']??0)>time()) return $cached['value'];
        if (!$refresh) return '';
        try {
            $value=$query($entry['keys']);
            $ttl=$value==='' ? 300 : 3600;
        } catch (IntegrationServiceError $error) {
            $value='';
            $ttl=60;
        }
        integrations_write_private($path,wjson(['value'=>$value,'until'=>time()+$ttl]));
        return $value;
    } catch (ApiError $error) {
        if ($error->publicCode!=='integration_storage') throw $error;
        return '';
    }
}

function workspace_trip_etrn_enrich_parties(array $sources,array $operators,bool $refresh,array &$sourceLabels): array {
    foreach ($operators as $role=>$operator) {
        $inn=$sources[$role.'Inn']??'';
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) continue;
        $kpp=$sources[$role.'Kpp']??'';
        if ($kpp==='' && strlen($inn)===10) {
            $kpp=workspace_trip_etrn_party_lookup('dadata',[$inn],$refresh,
                static fn(array $keys): string=>workspace_trip_etrn_dadata_kpp(integration_dadata_find_company($keys['apiKey'],$inn),$inn));
            if ($kpp!=='') {
                $sources[$role.'Kpp']=$kpp;
                $sourceLabels[$role.'Kpp']='DaData';
            }
        }
        if (!in_array($role,['carrier','consignee'],true) || $sources[$role.'Edo']!=='') continue;
        $id=workspace_trip_etrn_party_lookup('diadoc',[$inn,$kpp,$operator],$refresh,
            static fn(): string=>workspace_trip_etrn_diadoc_participant($inn,$kpp,$operator));
        if ($id!=='') {
            $sources[$role.'Edo']=$id;
            $sourceLabels[$role.'Edo']='Контур.Диадок';
        }
    }
    return $sources;
}
