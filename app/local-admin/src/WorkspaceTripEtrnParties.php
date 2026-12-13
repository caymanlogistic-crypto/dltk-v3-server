<?php
declare(strict_types=1);

require_once __DIR__.'/Integrations.php';

const WORKSPACE_ETRN_DADATA_LIMIT=20;

function workspace_trip_etrn_dadata_kpp(array $companies,string $inn): string {
    if (count($companies)>=WORKSPACE_ETRN_DADATA_LIMIT) return '';
    $values=[];
    foreach ($companies as $company) {
        if (($company['inn']??null)!==$inn || ($company['status']??null)==='LIQUIDATED') continue;
        if (($company['status']??null)!=='ACTIVE') return '';
        $kpp=$company['kpp']??'';
        if (!is_string($kpp) || !preg_match('/^[0-9]{9}$/D',$kpp)) return '';
        $values[$kpp]=true;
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

function workspace_trip_etrn_party_lookup(string $provider,array $criteria,bool $refresh,callable $query,?bool &$unavailable=null): string {
    try {
        $entry=integrations_read()[$provider];
        if (!$entry['enabled'] || !integrations_has_keys($provider,$entry['keys'])) return '';
        $key=hash('sha256',wjson([$provider,$entry['version'],$criteria]));
        $path=private_dir().'/etrn-party-'.$key.'.json';
        $cached=json_decode(is_file($path) ? (string)@file_get_contents($path,false,null,0,2048) : 'null',true);
        if (is_string($cached['value']??null) && ($cached['until']??0)>time()) {
            if (!empty($cached['unavailable'])) $unavailable=true;
            return $cached['value'];
        }
        if (!$refresh) return '';
        try {
            $value=$query($entry['keys']);
            $ttl=$value==='' ? 300 : 3600;
        } catch (IntegrationServiceError $error) {
            $value='';
            $ttl=60;
            $unavailable=true;
        }
        integrations_write_private($path,wjson(['value'=>$value,'until'=>time()+$ttl,'unavailable'=>$ttl===60]));
        return $value;
    } catch (ApiError $error) {
        if ($error->publicCode!=='integration_storage') throw $error;
        return '';
    }
}

function workspace_trip_etrn_enrich_parties(array $sources,array $operators,bool $refresh,array &$sourceLabels,
    ?bool &$diadocUnavailable=null): array {
    foreach (['consignor','carrier','consignee','customer'] as $role) {
        $operator=$operators[$role]??'';
        $inn=$sources[$role.'Inn']??'';
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) continue;
        $kpp=$sources[$role.'Kpp']??'';
        if ($kpp==='' && strlen($inn)===10) {
            $kpp=workspace_trip_etrn_party_lookup('dadata',[$inn,WORKSPACE_ETRN_DADATA_LIMIT],$refresh,
                static fn(array $keys): string=>workspace_trip_etrn_dadata_kpp(
                    integration_dadata_find_company($keys['apiKey'],$inn,completeWithin:WORKSPACE_ETRN_DADATA_LIMIT),$inn));
            if ($kpp!=='') {
                $sources[$role.'Kpp']=$kpp;
                $sourceLabels[$role.'Kpp']='DaData';
            }
        }
        if (!in_array($role,['carrier','consignee'],true) || !array_key_exists($role,$operators) || $sources[$role.'Edo']!=='') continue;
        $id=workspace_trip_etrn_party_lookup('diadoc',[$inn,$kpp,$operator],$refresh,
            static fn(): string=>workspace_trip_etrn_diadoc_participant($inn,$kpp,$operator),$diadocUnavailable);
        if ($id!=='') {
            $sources[$role.'Edo']=$id;
            $sourceLabels[$role.'Edo']='Контур.Диадок';
        }
    }
    return $sources;
}

function workspace_trip_etrn_catalog_updates(string $role,array $card,array $sources,array $values,array $labels): array {
    if (($sources[$role.'Inn']??null)!==$card['inn'] || ($values[$role.'Inn']??null)!==$card['inn']) return [];
    $changes=[];
    $kppField=$role.'Kpp';
    $edoField=$role.'Edo';
    $branch=$sources[$kppField]??'';
    if ($branch!==($values[$kppField]??'')) return [];
    if ($card['kpp']==='' && $branch!=='' && ($labels[$kppField]??null)==='DaData') $changes['kpp']=$branch;
    $cardBranch=$changes['kpp']??$card['kpp'];
    if ($card['edo']==='' && ($labels[$edoField]??null)==='Контур.Диадок'
        && ($sources[$edoField]??'')!=='' && $sources[$edoField]===($values[$edoField]??null)
        && $cardBranch===$branch && ($branch!=='' || strlen($card['inn'])===12)) {
        $changes['edo']=$sources[$edoField];
    }
    return $changes;
}

function workspace_trip_etrn_catalog_candidates(array $cards,array $sources,array $values,array $labels): array {
    $candidates=[];
    foreach ($cards as $role=>$card) {
        $changes=workspace_trip_etrn_catalog_updates($role,$card,$sources,$values,$labels);
        if (!$changes) continue;
        $catalog=(string)$card['catalogId'];
        if (!workspace_catalog_matrix_can_edit($card['kind']) || !workspace_can('catalog',$catalog,'edit')) continue;
        $candidates[$card['id']][$role]=$card+['changes'=>$changes];
    }
    ksort($candidates,SORT_NUMERIC);
    return $candidates;
}

function workspace_trip_etrn_save_catalog_party(array $roles): bool {
    ['id'=>$id,'catalogId'=>$catalog,'kind'=>$kind,'inn'=>$inn,'kpp'=>$kpp,'revision'=>$revision]=reset($roles);
    $entry=wquery("SELECT e.name,e.revision,e.active FROM catalog_entries e JOIN catalogs c ON c.id=e.catalog_id
        WHERE e.id=? AND e.catalog_id=? AND c.kind=? FOR UPDATE",[$id,$catalog,$kind])->fetch();
    if (!$entry || !$entry['active'] || (int)$entry['revision']!==$revision
        || workspace_row_deleted('catalog_deleted_client_',$id)) return false;
    $payload=['catalogId'=>$catalog,'id'=>$id,'revision'=>$revision,'name'=>$entry['name']];
    $carrier=$kind==='carriers';
    $profile=$carrier ? workspace_carrier_entry_details($id) : workspace_client_catalog_metadata('edo_party_'.$id);
    $branchField=$carrier ? 'kpp' : 'C';
    $idField=$carrier ? 'edoId' : 'F';
    if (($profile['B']??'')!==$inn || ($profile[$branchField]??'')!==$kpp) return false;
    $changes=[];
    foreach ($roles as $role) {
        if (!$carrier && ($profile[$role['cardRole']]??null)!=='Да') return false;
        foreach ($role['changes'] as $field=>$value) {
            if (isset($changes[$field]) && $changes[$field]!==$value) return false;
            $changes[$field]=$value;
        }
    }
    $edo=$changes['edo']??null;
    if ($edo!==null) {
        $operator=strtolower((string)($profile['operatorCode']??''));
        if (!empty($profile[$idField]) || (!$carrier && $operator!=='' && $operator!==strtolower(substr($edo,0,3)))) return false;
        $profile[$idField]=$edo;
    }
    if ($carrier) {
        workspace_catalog_write($payload+['carrierDetails'=>$profile],confirmedCarrierKpp:$changes['kpp']??null);
    } else {
        $profile['C']=$changes['kpp']??$kpp;
        if (wquery('SELECT 1 FROM catalog_entries WHERE catalog_id=? AND normalized=? AND id<>?',
            [$catalog,workspace_edo_party_key($entry['name'],$profile),$id])->fetchColumn()) return false;
        workspace_catalog_write($payload+['edoParty'=>$profile]);
    }
    return true;
}
