<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripEtrnParties.php';

function workspace_edo_party_card_endpoint(bool $carrier=false): never {
    $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) throw new ApiError('method','Метод не поддерживается.',405);
    $model=workspace_catalog_directory_model();
    $kind=$carrier ? 'carriers' : 'edo-counterparties';
    if ($model['catalogKind']!==$kind) throw new ApiError('not_found','Справочник не найден.',404);
    $catalogId=$model['catalogId'];
    $canEdit=workspace_catalog_matrix_can_edit($kind) && workspace_can('catalog',(string)$catalogId,'edit');
    $row=filter_var($_GET['row']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if ($row===false) throw new ApiError('invalid_edit','Выберите контрагента.');
    $entry=$row ? wquery('SELECT id,name,revision,active,color FROM catalog_entries WHERE catalog_id=? AND id=?',[$catalogId,$row])->fetch() : null;
    if ($row && (!$entry || workspace_row_deleted('catalog_deleted_client_',$row))) {
        throw new ApiError('not_found','Запись не найдена.',404);
    }
    $canEdit=$canEdit && (!$entry || (bool)$entry['active']);
    $operators=workspace_edo_operator_names();
    $previous=!$carrier && $entry ? workspace_client_catalog_metadata('edo_party_'.$row) : [];
    if ($method==='GET') {
        header('Cache-Control: no-store');
        if ($carrier) json_response(workspace_carrier_card_data($catalogId,$entry,$canEdit)+['operators'=>$operators]);
        $values=workspace_edo_party_values($entry['name']??'',$previous);
        $values['E']=$previous['operatorCode']??strtolower(substr($values['F'],0,3));
        json_response(['values'=>$values,'revision'=>(int)($entry['revision']??0),'canEdit'=>$canEdit,'operators'=>$operators]);
    }
    if (!$canEdit) throw new ApiError('forbidden','Запись доступна только для просмотра.',403);
    $body=wbody();
    if (in_array($body['action']??null,['dadata','diadoc'],true)) {
        $inn=is_string($body['inn']??null) ? trim($body['inn']) : '';
        $kpp=is_string($body['kpp']??null) ? trim($body['kpp']) : '';
        if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn) || ($kpp!=='' && !preg_match('/^[0-9]{9}$/D',$kpp))) {
            throw new ApiError('invalid_edo_party','Проверьте ИНН и КПП.');
        }
        try {
            if ($body['action']==='dadata') {
                json_response(['choices'=>workspace_edo_party_dadata_choices($inn,$kpp,($body['suggestOtherKpp']??false)===true,$carrier)]);
            }
            $operator=is_string($body['operator']??null) ? $body['operator'] : '';
            if (!isset($operators[$operator])) throw new ApiError('invalid_edo_operator','Выберите оператора ЭДО.');
            if (strlen($inn)===10 && $kpp==='') throw new ApiError('invalid_edo_party','Укажите КПП для поиска ID ЭДО.');
            $id=workspace_trip_etrn_diadoc_participant($inn,$kpp,strtoupper($operator));
            if ($id==='') throw new ApiError('edo_lookup','Диадок не вернул единственный ID ЭДО для этих реквизитов.',422);
            json_response(['id'=>$id]);
        } catch (IntegrationServiceError $error) {
            $service=$body['action']==='dadata' ? 'DaData' : 'Контур.Диадок';
            throw new ApiError('edo_lookup_unavailable',$service.' не ответил на поиск. Повторите попытку.',503);
        }
    }
    if (($body['action']??null)!=='save' || !is_array($body['values']??null) || !is_int($body['revision']??null)) {
        throw new ApiError('invalid_edit','Проверьте данные карточки.');
    }
    $values=$body['values'];
    $name=workspace_catalog_validate_name(is_string($values['A']??null) ? $values['A'] : '');
    if ($carrier) {
        json_response(workspace_carrier_card_save($catalogId,$entry,$name,$values,$body));
    }
    $operator=is_string($values['E']??null) ? $values['E'] : '';
    unset($values['operatorCode']);
    $previousOperator=$previous['operatorCode']??strtolower(substr($previous['F']??'',0,3));
    if ($operator!=='' && ($operator!==$previousOperator || isset($previous['operatorCode']))) {
        $values['operatorCode']=$operator;
    }
    $profile=workspace_edo_party_profile($values);
    $sameId=strcasecmp($profile['F'],$previous['F']??'')===0;
    if ($entry && $profile['F']!=='' && $sameId
        && ($profile['B']!==($previous['B']??'') || $profile['C']!==($previous['C']??''))) {
        workspace_edo_party_confirm_id($profile,$previous,$operator,$previousOperator,$operators,
            ($body['verifyId']??false)===true,'workspace_trip_etrn_diadoc_participant');
    }
    if ($operator!=='' && $profile['F']!=='' && strtolower(substr($profile['F'],0,3))!==$operator
        && (!$sameId || $operator!==($previous['operatorCode']??''))) {
        throw new ApiError('invalid_edo_id','ID ЭДО относится к другому оператору.');
    }
    $payload=['catalogId'=>$catalogId,'name'=>$name,'edoParty'=>$profile];
    if ($entry) $payload+=['id'=>$row,'revision'=>$body['revision']];
    json_response(workspace_catalog_save($payload));
}

function workspace_edo_party_confirm_id(array $profile,array $previous,string $operator,string $previousOperator,
    array $operators,bool $verifyId,callable $lookup): void {
    if (!$verifyId || $profile['B']!==($previous['B']??'') || $profile['C']===''
        || $operator!==$previousOperator || !isset($operators[$operator]) || strtolower(substr($profile['F'],0,3))!==$operator) {
        throw new ApiError('invalid_edo_id','После изменения ИНН или КПП обновите или очистите ID ЭДО.');
    }
    try {
        $confirmed=$lookup($profile['B'],$profile['C'],strtoupper($operator));
    } catch (IntegrationServiceError $error) {
        throw new ApiError('edo_lookup_unavailable','Диадок не ответил. Повторите сохранение.',503);
    }
    if (strcasecmp($confirmed,$profile['F'])!==0) {
        throw new ApiError('invalid_edo_id','Диадок не подтвердил ID ЭДО для нового КПП. Нажмите «Заполнить» ещё раз.',422);
    }
}

function workspace_edo_party_dadata_choices(string $inn,string $kpp,bool $suggestOtherKpp=false,bool $carrier=false): array {
    $key=integrations_enabled_keys('dadata')['apiKey'];
    $query=['query'=>$inn,'count'=>25]+($kpp==='' ? [] : ['kpp'=>$kpp]);
    $rows=integration_dadata_suggestions($key,'findById/party',$query,null);
    if (!$rows && $suggestOtherKpp && strlen($inn)===10 && $kpp!=='') {
        $rows=integration_dadata_suggestions($key,'findById/party',['query'=>$inn,'count'=>25],null);
        return workspace_edo_party_dadata_options($rows,$inn,'',true,$carrier);
    }
    return workspace_edo_party_dadata_options($rows,$inn,$kpp,carrier:$carrier);
}

function workspace_carrier_dadata_label(array $data): string {
    $names=$data['name']??[];
    $legal=trim((string)($names['full_with_opf']??''));
    $individual=($data['type']??'')==='INDIVIDUAL' || ($data['opf']['short']??'')==='ИП'
        || preg_match('/^(?:ИП|ИНДИВИДУАЛЬНЫЙ ПРЕДПРИНИМАТЕЛЬ)\s/iu',$legal);
    if ($individual) {
        $fio=$data['fio']??[];
        $surname=trim((string)($fio['surname']??''));
        $given=trim((string)($fio['name']??''));
        $middle=trim((string)($fio['patronymic']??''));
        if ($surname==='' || $given==='') {
            $full=trim((string)($names['full']??'')) ?: ($legal ?: trim((string)($names['short']??'')));
            $full=preg_replace('/^(?:ИП|ИНДИВИДУАЛЬНЫЙ ПРЕДПРИНИМАТЕЛЬ)\s+/iu','',$full);
            $parts=preg_split('/[\s.]+/u',$full,-1,PREG_SPLIT_NO_EMPTY);
            if (count($parts)<2 || count($parts)>3) return '';
            [$surname,$given,$middle]=$parts+['','',''];
        }
        $initials=mb_strtoupper(mb_substr($given,0,1)).'.';
        if ($middle!=='') $initials.=mb_strtoupper(mb_substr($middle,0,1)).'.';
        return $surname.' '.$initials.' ИП';
    }

    $short=trim((string)($names['short']??'')) ?: trim((string)($names['short_with_opf']??''));
    if ($short==='') $short=trim((string)($names['full']??'')) ?: $legal;
    foreach (['short','full'] as $field) {
        $form=trim((string)($data['opf'][$field]??''));
        if ($form!=='') $short=preg_replace('/^'.preg_quote($form,'/').'\s+/iu','',$short);
    }
    $short=preg_replace('/^(?:ООО|АО|ОАО|ПАО|ЗАО|НАО)\s+/iu','',$short);
    if (preg_match('/^(?:"(.+)"|«(.+)»|„(.+)“|“(.+)”)$/uD',$short,$match)) {
        return trim(end($match));
    }
    return $short;
}

function workspace_edo_party_dadata_options(array $rows,string $inn,string $kpp,bool $alternative=false,bool $carrier=false): array {
    if (count($rows)>=25) throw new ApiError('edo_lookup','Укажите КПП подразделения для уточнения поиска.',422);
    $choices=[];
    foreach ($rows as $item) {
        $data=$item['data']??[];
        if (($data['inn']??null)!==$inn || ($kpp!=='' && ($data['kpp']??null)!==$kpp)
            || !empty($data['invalid']) || ($data['state']['status']??null)==='LIQUIDATED') continue;
        if ($alternative && (($data['state']['status']??null)!=='ACTIVE'
            || !preg_match('/^[0-9]{9}$/D',(string)($data['kpp']??''))
            || !preg_match('/^[0-9]{13}$/D',(string)($data['ogrn']??'')))) continue;
        if ($carrier) {
            $name=workspace_carrier_dadata_label($data);
            if ($name==='') continue;
        } else {
            $short=trim((string)($data['name']['short']??$data['name']['full']??''));
            $form=($data['type']??null)==='INDIVIDUAL' ? 'ИП' : (string)($data['opf']['short']??'');
            if (preg_match('/^(ООО|АО|ОАО|ПАО|ЗАО|НАО)\s/u',(string)($data['name']['short_with_opf']??''),$match)) {
                $form=$match[1];
            }
            if ($short==='' || $form==='') continue;
            if (preg_match('/^(?:"([^"]+)"|«([^»]+)»)$/u',$short,$quoted)) $short=$quoted[1]?:$quoted[2];
            $name=$short.', '.$form;
        }
        if (mb_strlen($name)>160 || preg_match('/[\x00-\x1F\x7F]/u',$name)) continue;
        $values=['A'=>$name,'C'=>(string)($data['kpp']??''),'D'=>(string)($data['ogrn']??'')];
        if ($carrier) {
            unset($values['D']);
            $legal=trim((string)($data['name']['full_with_opf']??''));
            if ($legal!=='' && mb_strlen($legal)<=1000) $values['G']=$legal;
        }
        $choices[implode('|',$values)]=['values'=>$values,'main'=>($data['branch_type']??null)==='MAIN'];
    }
    if (!$choices) throw new ApiError('edo_lookup','DaData не нашла действующего контрагента по указанным реквизитам.',422);
    return array_values($choices);
}
