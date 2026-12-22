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

function workspace_trip_etrn_organization_name_key(string $name): string {
    $name=str_replace('ё','е',mb_strtolower($name));
    $form='(?:общество с ограниченной ответственностью|публичное акционерное общество|акционерное общество|индивидуальный предприниматель|ооо|пао|ао|зао|оао|ип)';
    $name=trim(preg_replace('/[«»"„“”]/u','',$name),' ,');
    $name=preg_replace('/^(?:'.$form.')\h+|(?:[,\h]+)'.$form.'$/u','',$name);
    return preg_replace('/[^\pL\d]+/u','',$name);
}

function workspace_trip_etrn_choose_participant(array $participants,string $inn,string $kpp,string $operator,string $name): string {
    $ids=workspace_trip_etrn_participant_ids($participants,$inn,$kpp,$operator);
    if (count($ids)<2) return $ids[0]??'';
    $nameKey=workspace_trip_etrn_organization_name_key($name);
    $ready=array_filter($participants,static function(array $party) use ($nameKey): bool {
        return $nameKey!=='' && ($party['ReadyForEpdStatus']??null)==='Ready'
            && in_array($nameKey,array_map('workspace_trip_etrn_organization_name_key',
                [(string)($party['FullName']??''),(string)($party['ShortName']??'')]),true);
    });
    $ids=workspace_trip_etrn_participant_ids($ready,$inn,$kpp,$operator);
    return count($ids)===1 ? $ids[0] : '';
}

function workspace_trip_etrn_diadoc_search(string $inn,string $kpp,string $operator,callable $request,callable $findBoxes,
    string $name=''): string {
    if (strlen($inn)===10 && !preg_match('/^[0-9]{9}$/D',$kpp)) return '';
    $organizations=$request('/GetOrganizationsByInnKpp',['inn'=>$inn]+($kpp==='' ? [] : ['kpp'=>$kpp]));
    $parties=$organizations['Organizations']??[];
    if ($operator==='2BM') return workspace_trip_etrn_choose_participant($parties,$inn,$kpp,$operator,$name);
    $boxes=$findBoxes();
    if (count($boxes)!==1) return '';
    $response=$request('/SearchFnsParticipants',['myBoxId'=>$boxes[0]],['Inn'=>$inn]+($kpp==='' ? [] : ['Kpp'=>$kpp]));
    $status=$response['Status']??null;
    if ($status==='NotFoundFnsParticipantSearchStatus') return workspace_trip_etrn_choose_participant($parties,$inn,$kpp,$operator,$name);
    if ($status!=='OkFnsParticipantSearchStatus' || empty($response['Participants'])) return '';
    return workspace_trip_etrn_choose_participant([...$parties,...$response['Participants']],$inn,$kpp,$operator,$name);
}

function workspace_trip_etrn_diadoc_participant(string $inn,string $kpp,string $operator,bool $observer=false,string $name=''): string {
    $lookup=static function(string $access) use($inn,$kpp,$operator,$observer,$name): string {
        $request=static fn(string $path,array $params,?array $body=null): array=>integration_diadoc_request($access,$path,$params,$body);
        if (!$observer) return workspace_trip_etrn_diadoc_search($inn,$kpp,$operator,$request,
            static fn(): array=>integration_diadoc_boxes($access),$name);
        $response=$request('/GetOrganizationsByInnKpp',['inn'=>$inn]+($kpp==='' ? [] : ['kpp'=>$kpp]));
        return workspace_trip_etrn_diadoc_observer_id($response['Organizations']??[],$inn,$kpp,$operator);
    };
    try {
        return $lookup(integration_diadoc_access(true));
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus!==401) throw $error;
        return $lookup(integration_diadoc_access(true,refresh:true));
    }
}

function workspace_trip_etrn_party_lookup(string $provider,array $criteria,bool $refresh,callable $query,?bool &$unavailable=null,
    int $positiveTtl=3600): string {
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
            $ttl=$value==='' ? 300 : $positiveTtl;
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
    ?bool &$diadocUnavailable=null,array $roles=['consignor','carrier','consignee','customer'],bool $observers=false): array {
    foreach ($roles as $role) {
        $operator=$operators[$role]??'';
        $inn=$sources[$role.'Inn']??'';
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) continue;
        $kpp=$sources[$role.'Kpp']??'';
        $storedId=$sources[$role.'Edo']??'';
        if ($kpp==='' && strlen($inn)===10) {
            $kpp=workspace_trip_etrn_party_lookup('dadata',[$inn,WORKSPACE_ETRN_DADATA_LIMIT],$refresh,
                static fn(array $keys): string=>workspace_trip_etrn_dadata_kpp(
                    integration_dadata_find_company($keys['apiKey'],$inn,completeWithin:WORKSPACE_ETRN_DADATA_LIMIT),$inn));
            if ($kpp!=='' && $storedId!=='') {
                $chosenOperator=$operator ?: strtoupper(substr($storedId,0,3));
                $verified=workspace_trip_etrn_lookup_edo($inn,$kpp,$chosenOperator,$refresh,$diadocUnavailable,$observers);
                if (strcasecmp($verified,$storedId)!==0) $kpp='';
            }
            if ($kpp!=='') {
                $sources[$role.'Kpp']=$kpp;
                $sourceLabels[$role.'Kpp']='DaData';
            }
        }
        if (!array_key_exists($role,$operators) || $storedId!=='' || strlen($inn)===10 && $kpp===''
            || $observers && $operator==='') continue;
        $id=workspace_trip_etrn_lookup_edo($inn,$kpp,$operator,$refresh,$diadocUnavailable,$observers,$sources[$role]??'');
        if ($id!=='') {
            $sources[$role.'Edo']=$id;
            $sourceLabels[$role.'Edo']='Контур.Диадок';
        }
    }
    return $sources;
}

function workspace_trip_etrn_lookup_edo(string $inn,string $kpp,string $operator,bool $refresh,?bool &$unavailable,bool $observer,
    string $name=''): string {
    if (!$observer) {
        $known=workspace_trip_etrn_party_lookup('diadoc',['unique-participant-v2',$inn,$kpp,$operator],false,
            static fn(): string=>'');
        if ($known!=='') return $known;
    }
    $criteria=$observer ? ['unique-observer-box-v1',$inn,$kpp,$operator]
        : ['unique-participant-v3',$inn,$kpp,$operator,workspace_trip_etrn_organization_name_key($name)];
    return workspace_trip_etrn_party_lookup('diadoc',$criteria,$refresh,
        static fn(): string=>workspace_trip_etrn_diadoc_participant($inn,$kpp,$operator,$observer,$name),$unavailable);
}

function workspace_trip_etrn_enrich_observers(array &$observers,array $cards,bool $refresh,array &$sourceLabels,?bool &$unavailable): array {
    $sources=$operators=[];
    foreach ($observers as $index=>$observer) {
        $role='observer'.$index;
        if (!isset($cards[$role])) continue;
        $operators[$role]=workspace_trip_etrn_observer_operator($observer);
        $sources+=[$role.'Inn'=>$observer['inn'],$role.'Kpp'=>$observer['kpp']??'',
            $role.'Edo'=>$observer['participantId']??''];
    }
    $sources=workspace_trip_etrn_enrich_parties($sources,$operators,$refresh,$sourceLabels,$unavailable,array_keys($operators),true);
    foreach ($observers as $index=>&$observer) {
        foreach (['Kpp'=>'kpp','Edo'=>'participantId'] as $field=>$target) {
            $value=$sources['observer'.$index.$field]??'';
            if ($value!=='') $observer[$target]=$value;
        }
    }
    unset($observer);
    return $sources;
}

function workspace_trip_etrn_address_key(string $value): string {
    $value=mb_strtolower(trim($value));
    $value=preg_replace('/^\d{6}[\s,]+/u','',$value);
    $value=preg_replace('/^(?:россия|рф)\s*,\s*/u','',$value);
    $value=preg_replace('/^(?:ооо|ао|пао|зао|оао)\s+(?:«[^»]+»|"[^"]+")[\s,]*/u','',$value);
    $value=preg_replace('/\b(?:город|г\.?)\s+(?=москва\b)/u','',$value);
    $value=preg_replace_callback('/\b(город|область|строение|корпус|улица|дом|здание|район|деревня|село)\b/u',
        static fn(array $word): string=>['город'=>'г','область'=>'обл','строение'=>'стр','корпус'=>'корп',
            'улица'=>'ул','дом'=>'д','здание'=>'зд','район'=>'р-н','деревня'=>'д','село'=>'с'][$word[0]],$value);
    return preg_replace('/[^\p{L}0-9\/\-]+/u','',str_replace('ё','е',$value));
}

function workspace_trip_etrn_address_details(string $address,array $suggestions,?string &$fiasId=null): array {
    $fiasId=null;
    $key=workspace_trip_etrn_address_key($address);
    preg_match('/^\s*(\d{6})(?:\D|$)/u',$address,$zip);
    preg_match('/(?:^|,)\h*([^,]+?)\h+(?:район|р-н)\b/ui',$address,$district);
    $explicit=workspace_trip_etrn_explicit_address_parts($address);
    $site=workspace_trip_etrn_site_address_parts($address);
    $matches=$structuredMatches=[];
    foreach ($suggestions as $item) {
        $level=(string)$item['fias_level'];
        if (!in_array($level,['8','65'],true)
            || empty($item['fias_id']) || empty($item['house']) || (isset($zip[1]) && $zip[1]!==$item['postal_code'])
            || !preg_match('/^([0-9]{2})[0-9]+$/D',(string)$item['region_kladr_id'],$region)) continue;
        if ($level==='65' || ($site && empty($item['street']))) {
            $block=empty($item['block']) ? '' : ' '.trim(($item['block_type']??'').' '.$item['block']);
            $house=$item['house'].$block;
            if (isset($zip[1],$site['City'],$site['Street'],$site['Building'])
                && empty($item['street'])
                && ($level!=='65' || empty($item['block']))
                && ($site['Region']??$region[1])===$region[1]
                && workspace_trip_etrn_address_key(preg_replace(
                    '/^(?:домовладение|владение|влд?|д(?:ом)?|зд(?:ание)?)\.?\h*(?=\d)/ui','',$site['Building']))
                    ===workspace_trip_etrn_address_key($house)
                && workspace_trip_etrn_site_address_matches($address,$item)) {
                $parts=['Zip'=>(string)$item['postal_code'],'Region'=>$region[1],'City'=>$site['City'],
                    'Street'=>$site['Street'],'Building'=>$house];
                $matches[wjson([$item['fias_id'],$parts])]=[$parts,$item['fias_id']];
            }
            continue;
        }
        $extra=[];
        foreach (['area','city_area','city_district'] as $field) {
            $part=workspace_trip_etrn_address_key($item[$field]??'');
            if ($part!=='' && !str_contains($key,$part)) $extra[$part]=true;
        }
        $elements=array_filter(explode(',',$item['address']),static fn(string $part): bool=>
            !isset($extra[workspace_trip_etrn_address_key($part)]));
        $city=implode(', ',array_values(array_unique(array_filter([$item['city'],$item['settlement']]))));
        $block=empty($item['block']) ? '' : ' '.trim(($item['block_type']??'').' '.$item['block']);
        $parts=array_filter(['Zip'=>(string)$item['postal_code'],'Region'=>$region[1],
            'City'=>$city,'Street'=>$item['street']??$item['settlement_area']??'', 'Building'=>$item['house'].$block]);
        $identity=wjson([$item['fias_id'],$parts]);
        if ($key===workspace_trip_etrn_address_key(implode(',',$elements))) {
            $matches[$identity]=[$parts,$item['fias_id']];
        } elseif (isset($zip[1]) && workspace_trip_etrn_explicit_address_matches($explicit,$parts,$item['settlement']??$item['city']??'')) {
            $hasMatchingDistrict=false;
            $hasDistrict=false;
            foreach (['area','city_district'] as $name) {
                if (!preg_match('/^(.+?)\h+(?:район|р-н)\.?$/uiD',$item[$name]??'',$candidateDistrict)) continue;
                $hasDistrict=true;
                $hasMatchingDistrict=$hasMatchingDistrict || !isset($district[1])
                    || workspace_trip_etrn_address_key($candidateDistrict[1])===workspace_trip_etrn_address_key($district[1]);
            }
            if ($hasDistrict && !$hasMatchingDistrict) continue;
            $structuredMatches[$identity]=[$parts,$item['fias_id']];
        }
    }
    if (!$matches) $matches=$structuredMatches;
    if (count($matches)!==1) return [];
    [$parts,$fiasId]=reset($matches);
    return $parts;
}

function workspace_trip_etrn_explicit_address_parts(string $address): array {
    $pattern='~(?:^|,\h*|\bр-н\.\h+)(?<City>(?:г(?:ород)?|пгт|п|пос(?:[её]лок)?|рп|с(?:ело)?|дер(?:евня)?|д)\.?\h+'.
        '[\pL\d][\pL\d\h.-]*),\h*(?<Street>(?:ул(?:ица)?|пер(?:еулок)?|проспект|пр-т|ш(?:оссе)?)\.?\h+'.
        '[\pL\d][\pL\d\h.-]*),\h*(?<Building>(?:д(?:ом)?|стр(?:оение)?|зд(?:ание)?)\.?\h*'.
        '\d+[\pL\d]*(?:[/\-]\d+[\pL\d]*)?(?:\h+[\pL])?(?:[,\h]+(?:корп(?:ус)?|стр(?:оение)?)\.?\h*\d+[\pL\d]*)?)$~uiD';
    if (!preg_match($pattern,trim($address),$matches)) return workspace_trip_etrn_site_address_parts($address);
    $parts=array_intersect_key($matches,array_flip(['City','Street','Building']));
    if (preg_match('/(?:^|,)\h*(?:московская\h+обл(?:асть)?\.?|МО)\h*(?=,|$)/ui',$address)) $parts['Region']='50';
    return $parts;
}

function workspace_trip_etrn_site_address_parts(string $address): array {
    $city=$streets=$buildings=$blocks=[];
    $region='';
    $streetType='(?:улица|ул|переулок|пер|проспект|пр-т|шоссе|ш|проезд|пр-д|прд|бульвар|б-р|'
        .'набережная|наб|аллея|площадь|пл|тупик|туп|дорога|дор|линия|лин|тракт|съезд|въезд|спуск)';
    foreach (array_map('trim',explode(',',$address)) as $part) {
        if (preg_match('/^(?:г(?:ород)?\.?\h+Москва|Москва(?:\h+г\.?)?)$/uiD',$part)) {
            $region='77';
            $city['москва']='г Москва';
        } elseif (preg_match('/^(?:московская\h+обл(?:асть)?\.?|МО)$/uiD',$part)) {
            $region='50';
        } elseif (preg_match('/^(?:тер(?:ритория)?\.?\h+[\pL\d].*|[\pL\d].*\h+промышленная\h+зона|(?:квартал|кв-л)\.?\h+[\pL\d-]+)$/uiD',$part)) {
            $territory=preg_replace('/^тер(?:ритория)?\.?\h+/ui','',$part);
            $streets[workspace_trip_etrn_address_key($territory)]=$territory;
        } elseif (preg_match('/(?:^'.$streetType.'\.?\h+|\h+'.$streetType.'\.?$)/ui',$part)) {
            return [];
        } elseif (preg_match('~^(?<base>(?:влд?|владение|домовладение|д(?:ом)?|зд(?:ание)?)\.?\h*\d+[\pL\d]*(?:[/\-]\d+[\pL\d]*)?)'.
            '(?:\h+(?<block>(?:стр(?:оение)?|корп(?:ус)?)\.?\h*\d+[\pL\d]*))?$~uiD',$part,$number)) {
            $buildings[workspace_trip_etrn_address_key($number['base'])]=$number['base'];
            if (isset($number['block'])) $blocks[workspace_trip_etrn_address_key($number['block'])]=$number['block'];
        } elseif (preg_match('/^(?:стр(?:оение)?|корп(?:ус)?)\.?\h*\d+[\pL\d]*$/uiD',$part)) {
            $blocks[workspace_trip_etrn_address_key($part)]=$part;
        } elseif (preg_match('/^(?:вн\.тер\.г\.\h*)?(?:г(?:ород)?|с(?:ело)?|пос(?:еление|[её]лок)?|пгт|дер(?:евня)?|д)\.?\h+[\pL\d][\pL\d\h.-]*$/uiD',$part)) {
            $locality=preg_replace('/^вн\.тер\.г\.\h*/ui','',$part);
            $city[workspace_trip_etrn_address_key($locality)]=$locality;
        }
    }
    if (count($streets)!==1) return [];
    $parts=['Street'=>reset($streets)];
    if ($region!=='') $parts['Region']=$region;
    if (count($city)===1 || $region==='77' && isset($city['москва']) && count($city)===2) {
        $parts['City']=implode(', ',$city);
    }
    if (count($buildings)===1 && count($blocks)<=1) {
        $parts['Building']=trim(reset($buildings).' '.(reset($blocks) ?: ''));
    }
    return $parts;
}

function workspace_trip_etrn_site_address_key(string $address): string {
    $address=preg_replace('/,\h*тер(?:ритория)?\.?\h+/ui',', ',$address);
    $address=preg_replace('/,\h*(?:домовладение|владение|влд?)\.?\h*(?=\d)/ui',', вл ',$address);
    $address=preg_replace('/,\h*квартал\.?\h+/ui',', кв-л ',$address);
    return workspace_trip_etrn_address_key($address);
}

function workspace_trip_etrn_site_address_matches(string $address,array $suggestion): bool {
    $formatted=$suggestion['address'];
    if (workspace_trip_etrn_site_address_key($address)===workspace_trip_etrn_site_address_key($formatted)) return true;

    $parts=static function(string $value): array {
        $value=preg_replace('/^\s*\d{6}[\s,]+/u','',$value);
        $value=preg_replace('/,\h*(?=(?:стр(?:оение)?|корп(?:ус)?)\.?\h*\d)/ui',' ',$value);
        return array_map(static fn(string $part): string=>trim($part),explode(',',$value));
    };
    $source=$parts($address);
    $candidate=$parts($formatted);
    $region=workspace_trip_etrn_address_key($suggestion['region']??'');
    $city=workspace_trip_etrn_address_key($suggestion['city']??'');
    if ($region==='' || $city==='' || workspace_trip_etrn_address_key($candidate[0])!==$region) return false;
    if (workspace_trip_etrn_address_key($source[0])===$region) array_shift($source);
    array_shift($candidate);

    // The verified city and a same-named urban district can introduce the same settlement and site.
    if (!isset($source[0],$candidate[0]) || workspace_trip_etrn_address_key($candidate[0])!==$city
        || !preg_match('/^(?:г\.?\h*о\.?|городск(?:ой|ого)\h+округ(?:а)?)\h+(.+)$/uiD',$source[0],$district)
        || workspace_trip_etrn_address_key('г '.$district[1])!==$city) return false;

    $comparable=static fn(string $part): string=>workspace_trip_etrn_site_address_key(', '.$part);
    return array_map($comparable,array_slice($source,1))===array_map($comparable,array_slice($candidate,1));
}

function workspace_trip_etrn_explicit_address_matches(array $explicit,array $parts,string $locality): bool {
    if (!isset($explicit['Region'],$explicit['City'],$explicit['Street'],$explicit['Building'])
        || $explicit['Region']!==$parts['Region'] || empty($parts['Street'])) return false;
    $localityKey=static fn(string $name): string=>workspace_trip_etrn_address_key(
        preg_replace('/^(?:п|пос|пос[её]лок)\.?\h+/ui','п ',$name));
    // A standalone structure in a directory address is not a house number from a suggestion.
    return preg_match('/^д(?:ом)?\.?\h*(\d.*)$/uiD',$explicit['Building'],$house)
        && $localityKey($explicit['City'])===$localityKey($locality)
        && workspace_trip_etrn_address_key($explicit['Street'])===workspace_trip_etrn_address_key($parts['Street'])
        && workspace_trip_etrn_address_key($house[1])===workspace_trip_etrn_address_key($parts['Building']);
}

function workspace_trip_etrn_gar_component_key(string $value): string {
    $value=preg_replace('/^(?:р-н|район)\.?\h+(.+)$/ui','$1 район',trim($value));
    $value=preg_replace('/^(?:квартал)(?=\h)/ui','кв-л',$value);
    $value=preg_replace('/^Москва\h+г\.?$/ui','Москва',$value);
    foreach (['шоссе'=>'ш(?:оссе)?','улица'=>'ул(?:ица)?','переулок'=>'пер(?:еулок)?',
        'проспект'=>'проспект|пр-кт|пр-т','проезд'=>'проезд|пр-д','набережная'=>'наб(?:ережная)?',
        'бульвар'=>'бульвар|б-р','площадь'=>'пл(?:ощадь)?'] as $label=>$spelling) {
        $type='(?:'.$spelling.')';
        $value=preg_replace('/^'.$type.'\.?\h+(.+)$/ui',$label.' $1',$value);
        $value=preg_replace('/^(.+?)\h+'.$type.'\.?$/ui',$label.' $1',$value);
    }
    foreach (['городской округ'=>'(?:г\.?\h*о\.?|городской\h+округ)',
        'муниципальный округ'=>'(?:м\.?\h*о\.?|муниципальный\h+округ)'] as $label=>$spelling) {
        $value=preg_replace('/^'.$spelling.'\h+(.+)$/ui',$label.' $1',$value);
        $value=preg_replace('/^(.+?)\h+'.$spelling.'$/ui',$label.' $1',$value);
    }
    return workspace_trip_etrn_address_key($value);
}

function workspace_trip_etrn_gar_building_key(string $value): string {
    $value=preg_replace('/\bк\.?\h*(?=\d)/ui','корп ',$value);
    $value=preg_replace('/^(?:домовладение|владение|влд?)\.?\h*(?=\d)/ui','вл ',$value);
    return workspace_trip_etrn_address_key($value);
}

function workspace_trip_etrn_gar_building_matches(string $input,string $type,string $number): bool {
    $key=workspace_trip_etrn_gar_building_key($input);
    return $key===workspace_trip_etrn_gar_building_key($type.' '.$number)
        || (in_array($type,['д','дом'],true) && $key===workspace_trip_etrn_gar_building_key($number));
}

function workspace_trip_etrn_gar_split_address(string $address): array {
    $address=preg_replace('/^\s*\d{6}[\s,]+/u','',$address);
    $components=array_values(array_filter(array_map('trim',explode(',',$address)),'strlen'));
    $building=array_pop($components)??'';
    while ($components && preg_match('/^(?:корп(?:ус)?|к|стр(?:оение)?)\.?\h*\d/ui',$building)
        && preg_match('/^(?:(?:д(?:ом)?|влд?|владение|корп(?:ус)?|к|стр(?:оение)?)\.?\h*)?\d/ui',end($components))) {
        $building=array_pop($components).' '.$building;
    }
    return [$components,$building];
}

function workspace_trip_etrn_gar_municipal_context(string $address,array $resolved): ?array {
    $district=$resolved['MunicipalDistrict']??[];
    $settlement=$resolved['Settlement']??[];
    if (!empty($resolved['City']['Name'])
        || !in_array($district['Abbreviation']??null,['м.о.','муниципальный округ','г.о.','городской округ'],true)
        || !is_string($district['Name']??null) || $district['Name']===''
        || !is_string($settlement['Name']??null) || $settlement['Name']==='') return null;
    [$parts,$building]=workspace_trip_etrn_gar_split_address($address);
    $settlementKeys=[
        workspace_trip_etrn_gar_component_key($settlement['Name']),
        workspace_trip_etrn_gar_component_key(($settlement['Abbreviation']??'').' '.$settlement['Name']),
    ];
    $city=null;
    foreach ($parts as $index=>$part) {
        if (!preg_match('/^(?:г|город)\.?\h+\p{L}/ui',$part)) continue;
        if ($city!==null) return null;
        $city=$index;
    }
    if ($city===null || !isset($parts[$city+1])
        || !in_array(workspace_trip_etrn_gar_component_key($parts[$city+1]),$settlementKeys,true)) return null;

    $cityName=$parts[$city];
    $districtName=$district['Abbreviation'].' '.$district['Name'];
    $parts[$city]=$districtName;
    if (preg_match('/^\s*(\d{6})[\s,]+/u',$address,$zip)) array_unshift($parts,$zip[1]);
    $parts[]=$building;
    return ['address'=>implode(', ',$parts),'city'=>$cityName,'municipality'=>$districtName];
}

function workspace_trip_etrn_gar_municipal_context_matches(array $data,array $candidate,array $context): bool {
    if (count($data)!==1 || !is_array($data[0]??null)) return false;
    $data=$data[0];
    $municipal=$data['divisions']['municipal']??[];
    $administrative=$data['divisions']['administrative']??[];
    $city=$administrative['city']['name_with_type']??null;
    $settlement=$municipal['settlement']['name_with_type']??null;
    $municipality=$municipal['area']['name_with_type']??null;
    $region=$data['region_kladr_id']??null;
    if (!is_string($city) || !is_string($settlement) || !is_string($municipality) || !is_string($region)) return false;
    $key='workspace_trip_etrn_gar_component_key';
    return workspace_trip_etrn_gar_id($data['fias_id']??null)===$candidate['konturFiasId']
        && in_array($data['fias_level']??null,['8',8],true)
        && substr($region,0,2)===$candidate['parts']['Region']
        && $key($city)===$key($context['city'])
        && $key($settlement)===$key($candidate['parts']['City'])
        && $key($municipality)===$key($context['municipality']);
}

function workspace_trip_etrn_gar_response_code(string $address,array $resolved,bool $allowMunicipalCityAlias=true): string {
    $code=workspace_trip_etrn_gar_id($resolved['FiasId']??null);
    $house=$resolved['Garhouse']['Number']??'';
    $region=$resolved['RegionCode']??null;
    if ($code==='' || !is_string($house) || $house==='' || isset($resolved['RoomWithinBuilding']['Number'])
        || isset($resolved['RoomWithinApartment']['Number']) || !is_string($resolved['Garhouse']['Abbreviation']??null)
        || !is_string($region) || !preg_match('/^\d{2}$/D',$region)) return '';
    $houseType=$resolved['Garhouse']['Abbreviation'];
    $foundZip=preg_match('/^\s*(\d{6})(?:\D|$)/u',$address,$zip)===1;
    if ($foundZip && $zip[1]!==($resolved['ZipCode']??null)) return '';
    [$components,$building]=workspace_trip_etrn_gar_split_address($address);
    // A house, a structure and a plot with the same number are different objects.
    for ($index=1;$index<=2;$index++) {
        $number=$resolved['Garhouse']['AddNumber'.$index]??'';
        $abbreviation=$resolved['Garhouse']['AddAbbreviation'.$index]??'';
        if (!is_string($number) || !is_string($abbreviation)) return '';
        if ($number!=='') $house.=' '.$abbreviation.' '.$number;
    }
    if (!workspace_trip_etrn_gar_building_matches($building,$houseType,$house)) return '';
    $parts=[];
    foreach (['MunicipalDistrict','UrbanSettlement','District','City','Settlement','PlanningStructure','Street'] as $name) {
        $value=$resolved[$name]['Name']??null;
        $abbr=$resolved[$name]['Abbreviation']??'';
        if (!is_string($value) || $value==='' || !is_string($abbr)) continue;
        $keys=[workspace_trip_etrn_gar_component_key($abbr.' '.$value)];
        if (in_array($name,['City','Settlement','Street','PlanningStructure'],true)) $keys[]=workspace_trip_etrn_gar_component_key($value);
        if ($name==='MunicipalDistrict' && $region==='77' && preg_match('/^муниципальный\h+округ\h+(.+)$/ui',$value,$district)) {
            $keys[]=workspace_trip_etrn_gar_component_key($district[1].' район');
        }
        if ($name==='MunicipalDistrict' && empty($resolved['District']['Name'])
            && in_array($abbr,['м.о.','м.р-н','муниципальный округ','муниципальный район'],true)) {
            $keys[]=workspace_trip_etrn_gar_component_key($value.' район');
        }
        if ($allowMunicipalCityAlias && $name==='MunicipalDistrict' && empty($resolved['City']['Name']) && !empty($resolved['Settlement']['Name'])
            && in_array($abbr,['м.о.','муниципальный округ'],true)) {
            // Some address suggestions name the municipality as a city. The separate settlement must still match.
            $keys[]=workspace_trip_etrn_gar_component_key('г '.$value);
        }
        $parts[$name]=array_unique($keys);
    }
    if ($region==='77') $parts['City']??=['москва'];
    $matched=[];
    foreach ($components as $component) {
        $key=workspace_trip_etrn_gar_component_key($component);
        if (in_array($key,['россия','рф'],true)) continue;
        if ($key==='москва' && $region!=='77') return '';
        if (in_array($key,['московскаяобл','мо'],true)) {
            if ($region!=='50') return '';
            $matched['Region']=true;
            continue;
        }
        $matches=array_keys(array_filter($parts,static fn(array $keys): bool=>in_array($key,$keys,true)));
        if (count($matches)!==1) return '';
        $matched[$matches[0]]=true;
    }
    if (!$foundZip && !isset($matched['Region']) && !isset($matched['City'])) return '';
    $street=isset($parts['Street']) ? 'Street' : 'PlanningStructure';
    if (!isset($matched[isset($parts['Settlement']) ? 'Settlement' : 'City'])
        || (isset($parts[$street]) && !isset($matched[$street]))) return '';
    return $code;
}

function workspace_trip_etrn_gar_read_address(string $address,?bool $administrative=null,bool $includePostalCode=false): array {
    $params=['address'=>$includePostalCode ? $address : preg_replace('/^\s*\d{6}[\s,]+/u','',$address)];
    if ($administrative!==null) $params['isAdministrativeDivision']=$administrative ? 'true' : 'false';
    $query=http_build_query($params,'','&',PHP_QUERY_RFC3986);
    $lookup=static function(string $access) use($query): array {
        $body=integration_diadoc_http(INTEGRATION_DIADOC_API.'/V1/ParseGarAddress?'.$query,
            ['Authorization: Bearer '.$access,'Accept: application/json'],null,1048576);
        return trim($body)==='' ? [] : integration_diadoc_json($body);
    };
    try {
        return $lookup(integration_diadoc_access(true));
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus!==401) throw $error;
        return $lookup(integration_diadoc_access(true,refresh:true));
    }
}

function workspace_trip_etrn_gar_lookup(string $address,bool $refresh): string {
    if ($address==='' || mb_strlen($address)>300) return '';
    return workspace_trip_etrn_party_lookup('diadoc',['gar-address-v1',$address],$refresh,
        static fn(): string=>workspace_trip_etrn_gar_response_code($address,workspace_trip_etrn_gar_read_address($address)),
        positiveTtl:7776000);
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
