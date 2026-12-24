<?php
declare(strict_types=1);

require_once __DIR__.'/Vitrine.php';
require_once __DIR__.'/WorkspaceUnloadPoints.php';
require_once __DIR__.'/WorkspaceTripEtrnParties.php';
require_once __DIR__.'/WorkspaceTripEtrnXml.php';
require_once __DIR__.'/WorkspaceDirectoryAddressNormalization.php';

const WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED='Контур не подтвердил точный адрес для ЭДО.';

function workspace_directory_address_card_endpoint(?callable $dadata=null,?callable $kontur=null,?callable $yandex=null): never {
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $body=$method==='POST' ? wbody() : $_GET;
    $catalogId=(int)($body['catalogId']??0);
    $entryId=(int)($body['entryId']??0);
    $clientId=(int)($body['clientId']??0);
    $fromClient=($body['fromClient']??null)===true || ($body['fromClient']??null)==='1';
    $kind=wquery('SELECT kind FROM catalogs WHERE id=?',[$catalogId])->fetchColumn();
    if (!in_array($kind,['terminals-main','unload-points'],true)) throw new ApiError('not_found','Справочник не найден.',404);
    $terminal=$kind==='terminals-main';
    workspace_require_catalog_directory($kind);
    workspace_require('catalog',(string)$catalogId,'edit');
    if (!workspace_catalog_matrix_can_edit($kind)) throw new ApiError('forbidden','Справочник доступен только для просмотра.',403);
    if ($terminal) workspace_role_matrix_require('terminal.main');
    if ($fromClient) {
        if ($terminal || $catalogId!==workspace_unload_catalog_id() || !$clientId) throw new ApiError('not_found','Клиент не найден.',404);
        workspace_role_matrix_require('catalog.clients');
        workspace_role_matrix_require('client-unload.edit');
        $clientCatalog=(int)(workspace_client_grid_catalog()['id']??0);
        if (!wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND id=? AND active=1',[$clientCatalog,$clientId])->fetchColumn()) {
            throw new ApiError('not_found','Действующий клиент не найден.',404);
        }
    }
    if ($entryId<=0) throw new ApiError('address_entry_required','Сначала добавьте запись в справочник.',422);
    $entry=wquery('SELECT id,name,revision,active FROM catalog_entries WHERE catalog_id=? AND id=?',[$catalogId,$entryId])->fetch();
    if (!$entry || !$entry['active'] || workspace_row_deleted('catalog_deleted_client_',$entryId)) {
        throw new ApiError('not_found','Запись недоступна.',404);
    }
    if ($terminal) {
        $terminalDetails=workspace_terminal_directory_details($catalogId,$entryId);
        if (!workspace_terminal_address_editable($terminalDetails,$entryId)) {
            throw new ApiError('forbidden',WORKSPACE_TERMINAL_REQUISITE_READ_ONLY,403);
        }
        $address=trim(workspace_terminal_requisite_values($terminalDetails,$entryId)['E']??'');
    } else {
        $point=workspace_unload_points($catalogId,$clientId ?: null)[$entryId]??null;
        if (!$point || $fromClient && $point['review_required']) throw new ApiError('not_found','Точка выгрузки недоступна.',404);
        $address=trim($point['address']);
        $clientId=(int)$point['client_id'];
    }
    $scope=[$catalogId,$entryId,$clientId,$fromClient];
    if ($method==='GET') {
        $normalized=workspace_directory_address_card_result($address,$entryId,$stored);
        $verified=workspace_directory_edo_address($address,$normalized);
        json_response(['kind'=>$kind,'entryId'=>$entryId,'revision'=>(int)$entry['revision'],
            'address'=>$address,'clientId'=>$clientId,'confirmed'=>$verified!==null,'confirmedAddress'=>$verified['address']??null,
            'confirmationMethod'=>$verified===null ? null : ($normalized['confirmationMethod']??'kontur'),
            'confirmationIssue'=>$verified===null ? workspace_directory_address_confirmation_issue($address,$stored) : null]);
    }
    $newAddress=trim($terminal ? workspace_terminal_address_input($body['address']??null) : workspace_unload_text($body['address']??null,6000,true));
    $action=$body['action']??'';
    if ($action==='check') json_response(workspace_directory_address_card_check($scope,$newAddress,$entryId,$dadata,$address,(int)$entry['revision']));
    if ($action==='verify') {
        $token=$body['choice']??null;
        if (!is_string($token)) throw new ApiError('address_choice','Выберите адрес для ЭДО.');
        $choice=workspace_directory_address_card_selection($token,$scope,$newAddress,(int)$entry['revision']);
        $verified=workspace_directory_edo_address($newAddress,$choice);
        if ($verified===null) throw new ApiError('address_unconfirmed','Сначала проверьте адрес.',422);
        json_response(['confirmed'=>true,'address'=>$verified['address'],'parts'=>$verified['parts'],
            'konturFiasId'=>$choice['konturFiasId']??'','confirmationMethod'=>$choice['confirmationMethod']??'kontur',
            'message'=>'Адрес подтверждён.']);
    }
    if ($action!=='save') throw new ApiError('invalid_action','Проверьте действие.');
    $revision=$body['revision']??null;
    if (!is_int($revision) || $revision!==(int)$entry['revision']) workspace_directory_conflict();
    $choice=$body['choice']??'';
    if (!is_string($choice)) throw new ApiError('address_choice','Выберите адрес для ЭДО.');
    $normalized=$choice==='' ? null : workspace_directory_address_card_selection($choice,$scope,$newAddress,$revision);
    $confirmation=$normalized ?? ($newAddress===$address ? workspace_directory_address_card_result($address,$entryId) : null);
    if (workspace_directory_edo_address($newAddress,$confirmation)===null) {
        throw new ApiError('address_unconfirmed','Сначала проверьте адрес.',422);
    }
    $result=workspace_transaction(static function() use($terminal,$catalogId,$entryId,$revision,$clientId,$fromClient,$entry,$newAddress,$normalized): array {
        if ($terminal) {
            $saved=workspace_catalog_write(['catalogId'=>$catalogId,'id'=>$entryId,'revision'=>$revision,
                'active'=>true,'name'=>$entry['name'],'terminalAddress'=>$newAddress]);
        } else {
            $saved=workspace_unload_write_point($catalogId,['B'=>$newAddress],$entryId,$revision,$fromClient ? $clientId : null);
        }
        if ($normalized!==null && workspace_directory_address_store_entry((int)$saved['id'],$normalized) && $terminal) {
            if ($revision===$saved['revision']) {
                wquery('UPDATE catalog_entries SET revision=revision+1 WHERE id=?',[$saved['id']]);
                ++$saved['revision'];
            }
            workspace_event('directory.changed',['key'=>$catalogId]);
        }
        return $saved;
    });
    json_response(['id'=>$result['id'],'revision'=>$result['revision']]);
}

function workspace_directory_address_card_result(string $address,int $entryId,?array &$stored=null): ?array {
    if ($address==='') return null;
    $key=workspace_directory_address_key($address);
    $entryKey=workspace_directory_address_entry_key($entryId);
    $records=workspace_directory_address_records($entryId ? [$entryKey,$key] : [$key]);
    $stored=$records[$entryKey]??null;
    $record=($stored['source']??null)===$address ? $stored : ($records[$key]??null);
    return workspace_directory_edo_address($address,$record)!==null ? $record : null;
}

function workspace_directory_address_input_issue(string $address): ?string {
    if ($address==='') return 'Адрес не указан';
    if (mb_strlen($address)>300 || preg_match('/[\r\n]/u',$address)) return 'Многострочный или слишком длинный адрес';
    if (preg_match('/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu',$address) || preg_match(workspace_unload_full_phone_pattern(),$address)) {
        return 'В строке адреса содержатся контакты';
    }
    return null;
}

function workspace_directory_address_result(string $address,array $suggestions): array {
    $parts=workspace_trip_etrn_address_details($address,$suggestions,$fiasId);
    if ($parts && workspace_directory_address_valid_for_t1($parts)) {
        $formatted=$address;
        foreach ($suggestions as $suggestion) {
            if (($suggestion['fias_id']??null)===$fiasId) {
                $formatted=$suggestion['address'];
                break;
            }
        }
        return ['source'=>$address,'state'=>'confirmed','parts'=>$parts,'fiasId'=>workspace_trip_etrn_gar_id($fiasId),'formatted'=>$formatted];
    }
    $reason=$parts ? 'Разобранный адрес не укладывается в формат Т1' : match(count($suggestions)) {
        0=>'Адрес не найден в DaData',
        1=>'Совпадение частей адреса не подтверждено',
        default=>'Среди вариантов нет однозначного совпадения',
    };
    return ['source'=>$address,'state'=>'review','reason'=>$reason,
        'suggestions'=>array_values(array_unique(array_filter(array_column(array_slice($suggestions,0,3),'address'))))];
}

function workspace_directory_address_card_check(array $scope,string $address,int $entryId,?callable $lookup=null,
    ?string $ordinary=null,?int $revision=null): array {
    if (($issue=workspace_directory_address_input_issue($address))!==null) {
        $advice=match($issue) {
            'В строке адреса содержатся контакты'=>'Уберите телефон и почту, затем повторите проверку.',
            'Многострочный или слишком длинный адрес'=>'Оставьте только адрес одной строкой, до 300 символов.',
            default=>'Введите адрес и повторите проверку.',
        };
        return ['choices'=>[],'notice'=>$issue.'. '.$advice,'automatic'=>false];
    }
    // A provisional edit can be offered for saving but cannot update the existing entry on refusal.
    $record=$ordinary===null || $address===$ordinary ? workspace_directory_address_card_result($address,$entryId) : null;
    $record??=workspace_directory_address_dadata_check($address,$lookup);
    if ($record['state']==='review' && $address===$ordinary && $revision!==null) {
        workspace_transaction(static function() use($scope,$entryId,$revision,$address,$record): void {
            $current=wquery('SELECT revision FROM catalog_entries WHERE catalog_id=? AND id=? AND active=1 FOR UPDATE',
                [$scope[0],$entryId])->fetchColumn();
            if ($current===false || (int)$current!==$revision || workspace_row_deleted('catalog_deleted_client_',$entryId)) {
                workspace_directory_conflict();
            }
            if (workspace_directory_address_store_review($entryId,$address,$record)) {
                workspace_event('directory.changed',['key'=>$scope[0]]);
            }
        });
    }
    $choices=$record['state']==='confirmed' ? [$record] : [];
    $result=[];
    $now=time();
    $reopened=session_status()===PHP_SESSION_NONE && session_id()!=='';
    if ($reopened && !session_start()) throw new ApiError('address_choice','Не удалось сохранить варианты адреса.',503);
    $stored=array_filter($_SESSION['directoryAddressChoices']??[],static fn(array $item): bool=>$item['until']>$now);
    foreach ($choices as $candidate) {
        $token=bin2hex(random_bytes(16));
        $stored[$token]=['scope'=>$scope,'record'=>$candidate,'revision'=>$revision,'until'=>$now+1800];
        $verified=workspace_directory_edo_address($address,$candidate);
        $result[]=['token'=>$token,'parts'=>$verified['parts'],'fiasId'=>$candidate['fiasId']??$verified['code'],
            'konturFiasId'=>$candidate['konturFiasId']??'','confirmed'=>true,'address'=>$verified['address'],
            'confirmationMethod'=>$candidate['confirmationMethod']??'kontur'];
    }
    $_SESSION['directoryAddressChoices']=array_slice($stored,-30,null,true);
    if ($reopened) session_write_close();
    return ['choices'=>$result,'notice'=>$record['reason']??'','automatic'=>$record['state']==='confirmed'];
}

function workspace_directory_address_card_resolve(string $address,callable $read,?callable $lookup=null,?callable $yandex=null): array {
    $asReview=static fn(string $reason): array=>['source'=>$address,'state'=>'review','reason'=>$reason];
    try {
        try {
            $resolved=$read($address);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus!==400) throw $error;
            $resolved=[];
        }
        $exact=workspace_directory_address_kontur_result($address,$resolved);
        if ($exact!==null) return $exact;

        $withoutZip=preg_replace('/^\s*\d{6}[\s,]+/u','',$address);
        if (empty($resolved['Garhouse']['Number']) && $withoutZip!==$address) {
            $resolved=$read($withoutZip);
            $exact=workspace_directory_address_kontur_result($address,$resolved);
            if ($exact!==null) return $exact;
        }
    } catch (ApiError | IntegrationServiceError) {
        return $asReview('Контур недоступен. Повторите проверку позже.');
    }

    $specificIssue=workspace_directory_address_card_gar_notice($address,$resolved);
    if ($specificIssue!==null && !empty($resolved['Garhouse']['Number'])) return $asReview($specificIssue);

    try {
        $suggestions=$lookup ? $lookup($address)
            : integration_dadata_suggest_addresses(integrations_enabled_keys('dadata')['apiKey'],$address);
    } catch (ApiError | IntegrationServiceError) {
        $suggestions=[];
    }
    $candidate=workspace_directory_address_result($address,$suggestions);
    if ($candidate['state']==='confirmed') return $candidate;
    try {
        $fallbackResponse=[];
        $fallbackError='';
        $readCandidate=static fn(string $query): array=>$read(preg_replace('/^\s*\d{6}[\s,]+/u','',$query));
        $match=workspace_directory_address_card_yandex_result($address,$readCandidate,$lookup,$yandex,$fallbackResponse,$fallbackError);
        if ($match!==null) return $match;
        return $asReview(workspace_directory_address_card_gar_notice($address,$fallbackResponse)
            ?? $specificIssue ?? ($fallbackError ?: workspace_directory_address_card_unconfirmed($address,$suggestions,$readCandidate)));
    } catch (ApiError | IntegrationServiceError) {
        return $asReview('Контур недоступен. Повторите проверку позже.');
    }
}

function workspace_directory_address_kontur_result(string $address,array $resolved,bool $allowMunicipalCityAlias=true): ?array {
    $officialZip=(string)($resolved['ZipCode']??'');
    if (!preg_match('/^[0-9]{6}$/D',$officialZip)) return null;
    preg_match('/^\s*(\d{6})[\s,]+/u',$address,$inputZip);
    $sourceZip=$inputZip[1]??$officialZip;
    $comparison=$inputZip ? preg_replace('/^\s*\d{6}/u',$officialZip,$address) : $address;
    $code=workspace_trip_etrn_gar_response_code($comparison,$resolved,$allowMunicipalCityAlias);
    if ($code==='') return null;
    $component=static fn(array $item): string=>trim(($item['Abbreviation']??'').' '.($item['Name']??''));
    $house=$resolved['Garhouse'];
    $houseType=in_array($house['Abbreviation'],['д','дом'],true) ? '' : $house['Abbreviation'].' ';
    $building=trim($houseType.$house['Number'].' '.($house['AddAbbreviation1']??'').' '.($house['AddNumber1']??'').' '.
        ($house['AddAbbreviation2']??'').' '.($house['AddNumber2']??''));
    $region=(string)($resolved['RegionCode']??'');
    $city=$component($resolved['Settlement']??[]) ?: $component($resolved['City']??[]);
    if ($city==='' && $region==='77') $city='г Москва';
    $parts=['Zip'=>$sourceZip,'Region'=>$region,'City'=>$city,
        'Street'=>$component($resolved['Street']??[]) ?: $component($resolved['PlanningStructure']??[]),
        'Building'=>$building];
    return workspace_directory_address_valid_for_t1($parts,verifiedGar:true) ?
        ['source'=>$address,'state'=>'confirmed','parts'=>$parts,'fiasId'=>$code,
            'konturFiasId'=>$sourceZip===$officialZip ? $code : '','officialZip'=>$officialZip] : null;
}

function workspace_directory_address_card_yandex_result(string $address,callable $kontur,?callable $dadata=null,?callable $yandex=null,
    ?array &$konturResponse=null,?string &$fallbackError=null): ?array {
    $key=$yandex===null ? trim(runtime_config()['DIRECTORY_ADDRESS_YANDEX_API_KEY']??'') : '';
    if ($yandex===null && $key==='') return null;
    $service='Геокодер Яндекса';
    try {
        $houses=$yandex ? $yandex($address) : integration_yandex_geocoder_houses($key,$address);
        $service='ДаДата';
        $candidates=[];
        foreach (array_unique($houses) as $house) {
            $suggestions=$dadata ? $dadata($house) : integration_dadata_suggest_addresses(integrations_enabled_keys('dadata')['apiKey'],$house);
            $first=$suggestions[0]??[];
            $id=workspace_trip_etrn_gar_id($first['fias_id']??null);
            if ($id!=='' && (string)($first['fias_level']??'')==='8' && !empty($first['house']) && !empty($first['address'])) {
                $candidates[$id]=$first['address'];
            }
        }
    } catch (ApiError | IntegrationServiceError) {
        $fallbackError='Повторная проверка не завершилась. Не удалось получить ответ от сервиса «'.$service.'». Повторите проверку позже.';
        return null;
    }
    if (count($candidates)!==1) return null;
    $konturResponse=$kontur(reset($candidates));
    $result=workspace_directory_address_kontur_result($address,$konturResponse);
    return ($result['fiasId']??'')===key($candidates) ? $result : null;
}

function workspace_directory_address_card_gar_notice(string $address,array $resolved): ?string {
    if (!$resolved) return null;
    $explicit=workspace_trip_etrn_explicit_address_parts(rtrim($address,". ,"));
    $house=$resolved['Garhouse']['Number']??'';
    if ($house==='') return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' Контур не нашёл дом или сооружение. Проверьте номер дома и строения.';
    if (!preg_match('/^[0-9]{6}$/D',(string)($resolved['ZipCode']??''))) {
        return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' Контур вернул дом без почтового индекса.';
    }
    foreach ([
        ['округ','(?:городской\h+округ|муниципальный\h+округ|г\.\h*о\.?|м\.\h*о\.?)',$resolved['MunicipalDistrict']['Name']??''],
        ['район','(?:район|р-н)\.?',$resolved['District']['Name']??''],
    ] as [$label,$division,$district]) {
        if ($district==='' || !preg_match('~(?:^|,)\h*(?:'.$division.'\h+(?<prefix>[^,]+)|(?<suffix>[^,]+?)\h+'.$division.')\h*(?=,|$)~ui',$address,$inputDistrict)) continue;
        $inputDistrictName=trim($inputDistrict['suffix']??$inputDistrict['prefix']);
        if (workspace_trip_etrn_gar_component_key($inputDistrictName)!==workspace_trip_etrn_gar_component_key($district)) {
            return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' В адресе указан '.$label.' «'.$inputDistrictName.
                '», в ответе Контура — «'.$district.'». Проверьте '.$label.'.';
        }
    }
    $locality=$resolved['Settlement']['Name']??$resolved['City']['Name']??'';
    $localityKey=static fn(string $value): string=>workspace_trip_etrn_gar_component_key(
        preg_replace('/^(?:гор(?:од)?|г|пгт|рп|пос[её]лок|пос|п|село|с|деревня|дер|д)\.?\h+/ui','',$value));
    if ($locality!=='' && isset($explicit['City']) && $localityKey($explicit['City'])!==$localityKey($locality)) {
        return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' В ответе Контура другой населённый пункт — «'.$locality.'». Проверьте населённый пункт в исходном адресе.';
    }
    [, $last]=workspace_trip_etrn_gar_split_address(rtrim($address,". ,"));
    $inputBuilding=$explicit['Building']??(preg_match('/^(?:\d|(?:влд?|владение)\.?\h*\d)/ui',$last) ? $last : '');
    if ($inputBuilding!=='') {
        $parts=$resolved['Garhouse'];
        $type=(string)($parts['Abbreviation']??'');
        $officialHouse=trim($house.' '.($parts['AddAbbreviation1']??'').' '.($parts['AddNumber1']??'').' '.
            ($parts['AddAbbreviation2']??'').' '.($parts['AddNumber2']??''));
        if ($type!=='' && !workspace_trip_etrn_gar_building_matches($inputBuilding,$type,$officialHouse)) {
            return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' В адресе указано «'.$inputBuilding.
                '», в ответе Контура — «'.$type.' '.$officialHouse.'». Проверьте дом, корпус и строение.';
        }
    }
    $street=$resolved['Street']['Name']??'';
    $streetKey=static fn(string $value): string=>workspace_trip_etrn_gar_component_key(
        preg_replace('/^(?:ул(?:ица)?|пер(?:еулок)?|проспект|пр-т|ш(?:оссе)?)\.?\h+/ui','',$value));
    if ($street!=='' && isset($explicit['Street']) && $streetKey($explicit['Street'])!==$streetKey($street)) {
        return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' В ответе Контура другая улица — «'.$street.'». Проверьте улицу в исходном адресе.';
    }
    return null;
}

function workspace_directory_address_card_unconfirmed(string $address,array $suggestions=[],?callable $lookup=null): string {
    $fallback=WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' Контур не указал причину.';
    if ($suggestions && !array_filter(array_column($suggestions,'house'))) {
        return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' ДаДата не подтвердила номер дома или сооружения. Проверьте дом и строение.';
    }
    // A house and a possession with identical numbers are distinct. A corrected type is a hint, never a confirmation.
    $key=static fn(string $text): string=>workspace_trip_etrn_address_key(
        preg_replace('/,\h*(?:влд?|владение|домовладение|д(?:ом)?)\.?\h*(?=\d[^,]*$)/ui',', ',$text));
    $matches=[];
    foreach ($suggestions as $suggestion) {
        $id=workspace_trip_etrn_gar_id($suggestion['fias_id']??null);
        if ($id==='' || (string)($suggestion['fias_level']??'')!=='8' || $key($address)!==$key($suggestion['address'])) continue;
        $matches[$id]=$suggestion;
    }
    if (count($matches)!==1) return $fallback;
    $candidate=reset($matches);
    try {
        $resolved=$lookup ? $lookup($candidate['address']) : workspace_trip_etrn_gar_read_address($candidate['address'],false);
    } catch (ApiError | IntegrationServiceError) {
        return $fallback;
    }
    if (workspace_trip_etrn_gar_id($resolved['FiasId']??null)!==key($matches)
        || !preg_match('/\bвлд?\.?\h*\d/ui',$candidate['address'])
        || preg_match('/\bвлд?\.?\h*\d/ui',$address)) return $fallback;
    $component=static fn(array $item): string=>trim(($item['Abbreviation']??'').' '.($item['Name']??''));
    $house=$resolved['Garhouse']??[];
    $building=trim(($house['Abbreviation']??'').' '.($house['Number']??'').' '.
        ($house['AddAbbreviation1']??'').' '.($house['AddNumber1']??'').' '.
        ($house['AddAbbreviation2']??'').' '.($house['AddNumber2']??''));
    $corrected=implode(', ',array_filter([$resolved['ZipCode']??'',$candidate['region']??'',
        $component($resolved['MunicipalDistrict']??[]),$component($resolved['Settlement']??[]) ?: $component($resolved['City']??[]),
        $component($resolved['Street']??[]) ?: $component($resolved['PlanningStructure']??[]),$building]));
    if (!workspace_directory_address_kontur_result($corrected,$resolved)) return $fallback;
    return WORKSPACE_DIRECTORY_ADDRESS_UNCONFIRMED.' Контур нашёл объект с другим типом здания: '.$corrected.'.';
}

function workspace_directory_address_card_verify(mixed $token,array $scope,string $address,?callable $lookup=null,
    string $acceptedZip='',?callable $dadata=null,?callable $yandex=null): array {
    if (!is_string($token)) throw new ApiError('address_choice','Выберите адрес для ЭДО.');
    $record=workspace_directory_address_card_selection($token,$scope,$address);
    if (($verified=workspace_directory_edo_address($address,$record))!==null) {
        return ['confirmed'=>true,'address'=>$verified['address'],'parts'=>$verified['parts'],
            'konturFiasId'=>$record['konturFiasId']??'','confirmationMethod'=>$record['confirmationMethod']??'kontur',
            'message'=>'Адрес подтверждён.'];
    }
    $parts=$record['parts'];
    $object=implode(', ',[$parts['City'],$parts['Street'],$parts['Building']]);
    $source=preg_replace('/^\s*\d{6}[\s,]+/u','',$record['formatted']??$address);
    $queries=[$source,$object];
    if ($parts['Region']==='50' && !preg_match('/\bМосковская\h+обл|^МО\b/ui',$source)) {
        $queries[]='Московская область, '.$source;
    }
    $code='';
    $konturZip='';
    $sourceResponse=$fallbackResponse=[];
    $fallbackError='';
    try {
        $read=$lookup ?? static fn(string $query): array=>workspace_trip_etrn_gar_read_address($query,false);
        $responses=[];
        foreach (array_unique($queries) as $query) {
            $resolved=$responses[$query]=$read($query);
            $zip=(string)($resolved['ZipCode']??'');
            if (!preg_match('/^[0-9]{6}$/D',$zip)) continue;
            $matchedCode=workspace_trip_etrn_gar_response_code($zip.', '.$object,$resolved);
            if ($matchedCode==='' || ($resolved['RegionCode']??'')!==$parts['Region']
                || ($record['fiasId']!=='' && $record['fiasId']!==$matchedCode)
                || workspace_directory_address_card_gar_notice($address,$resolved)!==null) continue;
            $konturZip=$zip;
            $code=$matchedCode;
            break;
        }
        if ($code==='') {
            $raw=preg_replace('/^\s*\d{6}[\s,]+/u','',$address);
            $sourceResponse=$responses[$raw]??$read($raw);
            $alternative=workspace_directory_address_kontur_result($address,$sourceResponse)
                ?? workspace_directory_address_card_yandex_result($address,$read,$dadata,$yandex,$fallbackResponse,$fallbackError);
            if ($alternative!==null) {
                $parts=$alternative['parts'];
                $code=$alternative['fiasId'];
                $konturZip=$alternative['officialZip'];
            }
        }
    } catch (ApiError | IntegrationServiceError) {
        throw new ApiError('address_kontur','Контур недоступен. Повторите проверку позже.',503);
    }
    if ($code==='') {
        $reason=workspace_directory_address_card_gar_notice($address,$sourceResponse)
            ?? workspace_directory_address_card_gar_notice($address,$fallbackResponse);
        foreach (array_filter($responses) as $response) {
            $reason??=workspace_directory_address_card_gar_notice($address,$response);
        }
        $reason??=$fallbackError ?: workspace_directory_address_card_unconfirmed($address);
        return ['confirmed'=>false,'message'=>$reason];
    }
    if ($konturZip!==$parts['Zip'] && $acceptedZip!==$konturZip) {
        return ['confirmed'=>false,'officialZip'=>$konturZip,
            'message'=>'Контур нашёл тот же дом, но указал индекс '.$konturZip.' вместо '.$parts['Zip'].'.'];
    }
    $parts['Zip']=$konturZip;
    $reopened=session_status()===PHP_SESSION_NONE && session_id()!=='';
    if ($reopened && !session_start()) throw new ApiError('address_choice','Не удалось сохранить результат проверки.',503);
    try {
        workspace_directory_address_card_selection($token,$scope,$address);
        $_SESSION['directoryAddressChoices'][$token]['record']['fiasId']=$code;
        $_SESSION['directoryAddressChoices'][$token]['record']['konturFiasId']=$code;
        $_SESSION['directoryAddressChoices'][$token]['record']['parts']=$parts;
    } finally {
        if ($reopened) session_write_close();
    }
    return ['confirmed'=>true,'konturFiasId'=>$code,'parts'=>$parts,'message'=>'Контур подтвердил формат адреса.'];
}

function workspace_directory_address_card_selection(string $token,array $scope,string $address,?int $revision=null): array {
    $choice=$_SESSION['directoryAddressChoices'][$token]??null;
    if (($choice['scope']??null)!==$scope || ($choice['until']??0)<=time() || ($choice['record']['source']??null)!==$address
        || ($revision!==null && ($choice['revision']??null)!==$revision)) {
        throw new ApiError('address_choice','Адрес или карточка изменились. Проверьте адрес ещё раз.',409);
    }
    return $choice['record'];
}
