<?php
declare(strict_types=1);

require_once __DIR__.'/Vitrine.php';
require_once __DIR__.'/WorkspaceDirectoryAddressSync.php';

function workspace_directory_address_card_endpoint(?callable $dadata=null,?callable $kontur=null): never {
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
    $entry=$entryId ? wquery('SELECT id,name,revision,active FROM catalog_entries WHERE catalog_id=? AND id=?',[$catalogId,$entryId])->fetch() : null;
    if ($entryId && (!$entry || !$entry['active'] || workspace_row_deleted('catalog_deleted_client_',$entryId))) {
        throw new ApiError('not_found','Запись недоступна.',404);
    }
    $address=$contact='';
    $clients=[];
    if ($terminal && $entry) {
        $terminalDetails=workspace_terminal_directory_details($catalogId,$entryId);
        if (!workspace_terminal_address_editable($terminalDetails,$entryId)) {
            throw new ApiError('forbidden',WORKSPACE_TERMINAL_REQUISITE_READ_ONLY,403);
        }
        $address=trim(workspace_terminal_requisite_values($terminalDetails,$entryId)['E']??'');
    } elseif (!$terminal) {
        $point=$entry ? (workspace_unload_points($catalogId,$clientId ?: null)[$entryId]??null) : null;
        if ($entry && (!$point || $fromClient && $point['review_required'])) throw new ApiError('not_found','Точка выгрузки недоступна.',404);
        if ($point) {
            $address=trim($point['address']);
            $contact=workspace_unload_contact_line(workspace_unload_primary($point));
            $clientId=(int)$point['client_id'];
            $clients=[['id'=>$clientId,'name'=>$point['client']]];
        } elseif ($clientId) {
            $clientCatalog=(int)(workspace_client_grid_catalog()['id']??0);
            $client=wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? AND id=? AND active=1',[$clientCatalog,$clientId])->fetch();
            if (!$client) throw new ApiError('not_found','Действующий клиент не найден.',404);
            $clients=[$client];
        } elseif ($method==='GET') {
            $clients=workspace_unload_client_entries();
        }
    }
    $scope=[$catalogId,$entryId,$clientId,$fromClient];
    if ($method==='GET') {
        $normalized=workspace_directory_address_card_result($address,$entryId);
        json_response(['kind'=>$kind,'entryId'=>$entryId,'revision'=>$entry ? (int)$entry['revision'] : null,
            'name'=>$entry['name']??'','address'=>$address,'contact'=>$contact,'clients'=>$clients,'clientId'=>$clientId,
            'editContact'=>!$terminal && ($fromClient || !$entry),'requireContact'=>$fromClient && (!$entry || $contact!==''),
            'normalized'=>$normalized]);
    }
    $newAddress=trim($terminal ? workspace_terminal_address_input($body['address']??null) : workspace_unload_text($body['address']??null,6000,true));
    $action=$body['action']??'';
    if ($action==='check') json_response(workspace_directory_address_card_check($scope,$newAddress,$entryId,$dadata,$kontur));
    if ($action==='verify') json_response(workspace_directory_address_card_verify($body['choice']??'',$scope,$newAddress,$kontur,
        acceptedZip:is_string($body['acceptedZip']??null) ? $body['acceptedZip'] : ''));
    if ($action!=='save') throw new ApiError('invalid_action','Проверьте действие.');
    $revision=$body['revision']??null;
    if ($entry && (!is_int($revision) || $revision!==(int)$entry['revision'])) workspace_directory_conflict();
    $choice=$body['choice']??'';
    if (!is_string($choice)) throw new ApiError('address_choice','Выберите адрес для ЭДО.');
    $normalized=$choice==='' ? null : workspace_directory_address_card_selection($choice,$scope,$newAddress);
    $confirmation=$normalized ?? ($entry && $newAddress===$address ? workspace_directory_address_card_result($address,$entryId) : null);
    if (workspace_trip_etrn_gar_id($confirmation['konturFiasId']??null)==='') {
        throw new ApiError('address_unconfirmed','Сначала получите подтверждение адреса в Контуре.',422);
    }
    $clientLocked=$fromClient || (!$entry && $clientId>0);
    $result=workspace_transaction(static function() use($body,$terminal,$catalogId,$entryId,$revision,$clientId,$clientLocked,$fromClient,$entry,$contact,$newAddress,$normalized): array {
        if ($terminal) {
            $payload=['catalogId'=>$catalogId,'terminalAddress'=>$newAddress,'name'=>$body['name']??''];
            if ($entryId) $payload+=['id'=>$entryId,'revision'=>$revision,'active'=>true];
            $saved=workspace_catalog_write($payload);
        } else {
            if (!$entry && !$clientId) throw new ApiError('invalid_unload_client','Выберите клиента.');
            $newContact=$fromClient || !$entry ? workspace_unload_text($body['contact']??null,6000) : null;
            if ($fromClient && $newContact==='' && (!$entry || $contact!=='')) throw new ApiError('invalid_unload_contact','Укажите контакты точки выгрузки.');
            $saved=workspace_unload_write_point($catalogId,['B'=>$newAddress],$entryId ?: null,$revision,
                $clientLocked ? $clientId : null,!$fromClient && $newContact==='' ? null : $newContact);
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

function workspace_directory_address_card_result(string $address,int $entryId): ?array {
    if ($address==='') return null;
    $key=workspace_directory_address_key($address);
    $entryKey=workspace_directory_address_entry_key($entryId);
    $records=workspace_directory_address_records($entryId ? [$entryKey,$key] : [$key]);
    $entry=$records[$entryKey]??null;
    $record=($entry['source']??null)===$address ? $entry : ($records[$key]??null);
    return ($record['source']??null)===$address && ($record['state']??null)==='confirmed' ? $record : null;
}

function workspace_directory_address_card_check(array $scope,string $address,int $entryId,?callable $lookup=null,
    ?callable $kontur=null): array {
    if (($issue=workspace_directory_address_input_issue($address))!==null) return ['choices'=>[],'notice'=>$issue,'automatic'=>false];
    $record=workspace_directory_address_card_result($address,$entryId);
    $choices=[];
    if ($record) {
        $choices[]=$record;
    } else {
        $dadataUnavailable=false;
        try {
            $suggestions=$lookup===null ? integration_dadata_suggest_addresses(integrations_enabled_keys('dadata')['apiKey'],$address) : $lookup($address);
        } catch (ApiError | IntegrationServiceError) {
            $dadataUnavailable=true;
            $suggestions=[];
        }
        $record=workspace_directory_address_result($address,$suggestions);
        if ($record['state']==='confirmed') {
            $choices[]=$record;
        } else {
            foreach ($suggestions as $suggestion) {
                $candidate=workspace_directory_address_result($suggestion['address'],[$suggestion]);
                if ($candidate['state']!=='confirmed') continue;
                $candidate['source']=$address;
                $choices[$candidate['fiasId'] ?: wjson($candidate['parts'])]=$candidate;
            }
        }
        if (!$choices) {
            try {
                $resolved=$kontur ? $kontur($address) : workspace_trip_etrn_gar_read_address($address,false);
                $confirmed=workspace_directory_address_kontur_result($address,$resolved);
                if ($confirmed) $choices[]=$record=$confirmed;
                else $record['reason']='Контур не подтвердил точный адрес по ГАР';
            } catch (ApiError | IntegrationServiceError) {
                $record['reason']=$dadataUnavailable ? 'DaData и Контур недоступны' : 'Контур недоступен';
            }
        }
    }
    $result=[];
    $now=time();
    $reopened=session_status()===PHP_SESSION_NONE && session_id()!=='';
    if ($reopened && !session_start()) throw new ApiError('address_choice','Не удалось сохранить варианты адреса.',503);
    $stored=array_filter($_SESSION['directoryAddressChoices']??[],static fn(array $item): bool=>$item['until']>$now);
    foreach ($choices as $candidate) {
        $token=bin2hex(random_bytes(16));
        $stored[$token]=['scope'=>$scope,'record'=>$candidate,'until'=>$now+1800];
        $result[]=['token'=>$token,'parts'=>$candidate['parts'],'fiasId'=>$candidate['fiasId'],
            'konturFiasId'=>$candidate['konturFiasId']??''];
    }
    $_SESSION['directoryAddressChoices']=array_slice($stored,-30,null,true);
    if ($reopened) session_write_close();
    return ['choices'=>$result,'notice'=>$record['reason']??'','automatic'=>$record['state']==='confirmed'];
}

function workspace_directory_address_kontur_result(string $address,array $resolved): ?array {
    $officialZip=(string)($resolved['ZipCode']??'');
    preg_match('/^\s*(\d{6})[\s,]+/u',$address,$inputZip);
    $sourceZip=$inputZip[1]??$officialZip;
    $comparison=$inputZip ? preg_replace('/^\s*\d{6}/u',$officialZip,$address) : $address;
    $code=workspace_trip_etrn_gar_response_code($comparison,$resolved);
    if ($code==='') return null;
    $component=static fn(array $item): string=>trim(($item['Abbreviation']??'').' '.($item['Name']??''));
    $house=$resolved['Garhouse'];
    $houseType=in_array($house['Abbreviation'],['д','дом'],true) ? '' : $house['Abbreviation'].' ';
    $building=trim($houseType.$house['Number'].' '.($house['AddAbbreviation1']??'').' '.($house['AddNumber1']??'').' '.
        ($house['AddAbbreviation2']??'').' '.($house['AddNumber2']??''));
    $parts=['Zip'=>$sourceZip,'Region'=>(string)($resolved['RegionCode']??''),
        'City'=>$component($resolved['Settlement']??[]) ?: $component($resolved['City']??[]),
        'Street'=>$component($resolved['Street']??[]) ?: $component($resolved['PlanningStructure']??[]),
        'Building'=>$building];
    return workspace_directory_address_valid_for_t1($parts) ?
        ['source'=>$address,'state'=>'confirmed','parts'=>$parts,'fiasId'=>$code,
            'konturFiasId'=>$sourceZip===$officialZip ? $code : ''] : null;
}

function workspace_directory_address_card_verify(mixed $token,array $scope,string $address,?callable $lookup=null,string $acceptedZip=''): array {
    if (!is_string($token)) throw new ApiError('address_choice','Выберите адрес для ЭДО.');
    $record=workspace_directory_address_card_selection($token,$scope,$address);
    $parts=$record['parts'];
    $object=implode(', ',[$parts['City'],$parts['Street'],$parts['Building']]);
    $source=preg_replace('/^\s*\d{6}[\s,]+/u','',$record['formatted']??$address);
    $queries=[$source,$object];
    if ($parts['Region']==='50' && !preg_match('/\bМосковская\h+обл|^МО\b/ui',$source)) {
        $queries[]='Московская область, '.$source;
    }
    $code='';
    try {
        foreach (array_unique($queries) as $query) {
            $resolved=$lookup ? $lookup($query) : workspace_trip_etrn_gar_read_address($query,false);
            $konturZip=(string)($resolved['ZipCode']??'');
            if (!preg_match('/^[0-9]{6}$/D',$konturZip)) continue;
            $matchedCode=workspace_trip_etrn_gar_response_code($konturZip.', '.$object,$resolved);
            if ($matchedCode==='' || ($resolved['RegionCode']??'')!==$parts['Region']
                || ($record['fiasId']!=='' && $record['fiasId']!==$matchedCode)) continue;
            if ($konturZip!==$parts['Zip'] && $acceptedZip!==$konturZip) {
                return ['confirmed'=>false,'officialZip'=>$konturZip,
                    'message'=>'Контур нашёл тот же дом, но указал индекс '.$konturZip.' вместо '.$parts['Zip'].'.'];
            }
            $parts['Zip']=$konturZip;
            $code=$matchedCode;
            break;
        }
    } catch (ApiError | IntegrationServiceError) {
        throw new ApiError('address_kontur','Контур недоступен. Повторите проверку позже.',503);
    }
    if ($code==='') {
        return ['confirmed'=>false,'message'=>'Контур не подтвердил точный адрес. Проверьте город, дом и строение.'];
    }
    $reopened=session_status()===PHP_SESSION_NONE && session_id()!=='';
    if ($reopened && !session_start()) throw new ApiError('address_choice','Не удалось сохранить результат проверки.',503);
    try {
        workspace_directory_address_card_selection($token,$scope,$address);
        $_SESSION['directoryAddressChoices'][$token]['record']['konturFiasId']=$code;
        $_SESSION['directoryAddressChoices'][$token]['record']['parts']=$parts;
    } finally {
        if ($reopened) session_write_close();
    }
    return ['confirmed'=>true,'konturFiasId'=>$code,'parts'=>$parts,'message'=>'Контур подтвердил формат адреса.'];
}

function workspace_directory_address_card_selection(string $token,array $scope,string $address): array {
    $choice=$_SESSION['directoryAddressChoices'][$token]??null;
    if (($choice['scope']??null)!==$scope || ($choice['until']??0)<=time() || ($choice['record']['source']??null)!==$address) {
        throw new ApiError('address_choice','Адрес или карточка изменились. Проверьте адрес ещё раз.',409);
    }
    return $choice['record'];
}
