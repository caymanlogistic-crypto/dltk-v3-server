<?php
declare(strict_types=1);

const WORKSPACE_EZZ_SOURCE_GROUPS=[
    'carrier'=>'Перевозчик и его реквизиты',
    'loading'=>'Точка погрузки',
    'unloading'=>'Точки выгрузки',
    'planDate'=>'Дата загрузки',
    'container'=>'Контейнер',
    'cargo'=>'Наименование, места и вес груза',
    'shipper'=>'Реквизиты грузоотправителя',
];
const WORKSPACE_EZZ_CARRIER_FIELDS=['carrierName','carrierInn','carrierBox','recipientParticipant'];
const WORKSPACE_EZZ_CARRIER_CONTRACT=['contractNumber','contractDate'];
const WORKSPACE_EZZ_POINT_FIELDS=['address','owner','ownerInn','time'];

function workspace_ezz_source_snapshot(array $table,array $trip): array {
    $rows=vitrine_data([(int)$trip['row_num']],false,table:$table,includeViewOptions:false)['rows'];
    $row=$rows[0]??[];
    $data=workspace_ezz_initial_fields($table,$trip,$row);
    $values=$row['values']??[];
    $references=$row['references']??[];
    $fromFields=static fn(array $keys): array=>array_intersect_key($data,array_fill_keys($keys,true));
    $groups=[
        'carrier'=>[$trip['carrier_id'],$values['S']??null,
            $fromFields(WORKSPACE_EZZ_CARRIER_FIELDS)],
        'loading'=>[$references['E']['id']??null,$values['E']??null,$data['supplyAddress']],
        'unloading'=>[$references['K']['id']??null,$values['K']??null,
            $trip['values']['tripUnloadPoints']??[],$row['tripUnload']['details']??[]],
        'planDate'=>[$values['F']??null,$trip['values']['F']??null],
        'container'=>[$values['H']??null,$trip['values']['H']??null],
        'cargo'=>$fromFields(['cargoName','cargoPlaces','cargoGross']),
        'shipper'=>$fromFields(['creator','shipperName','shipperInn','shipperBox','senderParticipant']),
    ];
    $revision=array_map(static fn(array $group): string=>hash('sha256',wjson([(int)$trip['id'],$group])),$groups);
    $selection=$trip['values']['tripUnloadPoints']??[];
    $details=$row['tripUnload']['details']??[];
    $points=[$revision['loading']];
    foreach ($details as $index=>$point) {
        $identity=count($selection)===count($details) ? ($selection[$index]['pointId']??null) : null;
        $points[]=hash('sha256',wjson([$identity??$revision['unloading'],$point]));
    }
    if (!$details) $points[]=null;
    return ['data'=>$data,'stamp'=>['revision'=>$revision,'carrier'=>(int)$trip['carrier_id'],'points'=>$points]];
}

function workspace_ezz_source_changes(mixed $submitted,array $current): array {
    $changes=[];
    foreach ($current as $key=>$revision) {
        if (!is_array($submitted) || ($submitted[$key]??null)!==$revision) {
            $changes[$key]=WORKSPACE_EZZ_SOURCE_GROUPS[$key];
        }
    }
    return $changes;
}

function workspace_ezz_check_source_revision(array $changes): void {
    if ($changes) {
        throw new ApiError('ezz_sources_changed','Данные рейса изменились. Сверьте изменения перед сохранением.',
            409,['sourceChanges'=>$changes]);
    }
}

function workspace_ezz_version(?string $json): ?array {
    if ($json===null) return null;
    $value=json_decode($json,true,flags:JSON_THROW_ON_ERROR);
    if (isset($value['data'],$value['source'])) return $value;
    $stamp=$value['_ezzSource']??null;
    unset($value['_ezzSource']);
    return ['data'=>$value,'source'=>$stamp];
}

function workspace_ezz_version_json(array $version): string {
    return wjson($version['data']+['_ezzSource'=>$version['source']]);
}

function workspace_ezz_same_version(?array $current,array $wanted): bool {
    return $current!==null && $current['source']==$wanted['source']
        && workspace_ezz_clean_fields($current['data'],count($current['data']['points']))===$wanted['data'];
}

function workspace_ezz_review_token(array $document,?array $previous,array $stamp): string {
    // The form must explicitly accept this particular comparison before posting a new draft version.
    return hash('sha256',wjson([(int)$document['record_id'],(int)$document['revision'],$previous,$stamp]));
}

function workspace_ezz_review_errors(array $payload,array $saved,array $sources,array $changes,mixed $confirmed): array {
    $accepted=is_array($confirmed) ? array_fill_keys(array_filter($confirmed,'is_string'),true) : [];
    $old=$saved['data'];
    $current=$sources['stamp'];
    $previous=$saved['source'];
    $errors=[];
    $rejectOld=static function (string $key,array $values,string $value,string $expected='') use (&$errors,$accepted): void {
        if ($value!=='' && $value!==$expected && in_array($value,$values,true) && !isset($accepted[$key])) {
            $errors[$key]='Здесь остались прежние данные. Сверьте и введите значение заново.';
        }
    };
    if (isset($changes['carrier'])) {
        $keys=WORKSPACE_EZZ_CARRIER_FIELDS;
        if (($previous['carrier']??null)!==$current['carrier']) $keys=[...$keys,...WORKSPACE_EZZ_CARRIER_CONTRACT];
        foreach ($keys as $key) $rejectOld($key,[$old[$key]??''],$payload[$key]??'',$sources['data'][$key]??'');
    }
    if (isset($changes['shipper'])) {
        foreach (['creator','shipperName','shipperInn','senderParticipant'] as $key) {
            $rejectOld($key,[$old[$key]??''],$payload[$key]??'',$sources['data'][$key]??'');
        }
    }
    if (isset($changes['loading'])) {
        $rejectOld('supplyAddress',[$old['supplyAddress']??''],$payload['supplyAddress'],$sources['data']['supplyAddress']);
        $rejectOld('supplyTime',[$old['supplyTime']??''],$payload['supplyTime']);
        foreach (WORKSPACE_EZZ_POINT_FIELDS as $key) {
            $rejectOld('points.0.'.$key,[$old['points'][0][$key]??''],$payload['points'][0][$key]??'',
                $sources['data']['points'][0][$key]??'');
        }
    }
    if (isset($changes['unloading'])) {
        $removed=[];
        foreach (array_slice($old['points'],1,null,true) as $index=>$point) {
            $signature=$previous['points'][$index]??null;
            if ($signature===null || !in_array($signature,$current['points'],true)) $removed[]=$point;
        }
        foreach (array_slice($payload['points'],1,null,true) as $index=>$point) {
            $signature=$current['points'][$index]??null;
            if ($signature!==null && in_array($signature,$previous['points']??[],true)) continue;
            foreach (WORKSPACE_EZZ_POINT_FIELDS as $key) {
                $rejectOld('points.'.$index.'.'.$key,array_column($removed,$key),$point[$key]??'',
                    $sources['data']['points'][$index][$key]??'');
            }
        }
    }
    return $errors;
}

function workspace_ezz_initial_fields(array $table,array $trip,array $row): array {
    $settings=workspace_client_catalog_metadata('ezz_sender');
    $links=vitrine_catalog_links($table);
    $carrierId=(int)($trip['carrier_id']??0);
    $carrierVisible=$carrierId && isset($links['S']) && workspace_can('catalog',(string)$links['S']['id'],'view',$table['id']);
    $carrier=$carrierVisible ? workspace_carrier_entry_details($carrierId) : [];
    $fleet=$carrierVisible ? workspace_client_catalog_metadata('carrier_fleet_'.$carrierId) : [];
    $boxes=$carrierVisible ? workspace_client_catalog_metadata('ezz_carrier_boxes') : [];
    $terminalId=(int)($row['references']['E']['id']??0);
    $terminalAddress='';
    if ($terminalId && isset($links['E']) && workspace_can('catalog',(string)$links['E']['id'],'view',$table['id'])) {
        $terminal=workspace_client_catalog_metadata('catalog_details_'.$links['E']['id']);
        $requisites=workspace_terminal_requisite_values($terminal,$terminalId);
        $terminalAddress=trim((string)($requisites['E']??''));
        if (str_contains($terminalAddress,"\n")) $terminalAddress='';
    }
    $gross=vitrine_grouped_decimal_input((string)($row['values']['J']??''),3)??'';
    $fields=['number'=>'','date'=>(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d'),
        'creator'=>(string)($settings['legalName']??''),
        'shipperName'=>(string)($settings['legalName']??''),'shipperInn'=>(string)($settings['inn']??''),
        'shipperBox'=>(string)($settings['boxId']??''),'carrierName'=>(string)($fleet['legalName']??'') ?: (string)($row['values']['S']??''),
        'carrierInn'=>(string)($carrier['B']??''),'carrierBox'=>(string)($boxes[$carrierId]??''),
        'senderParticipant'=>(string)($settings['participantId']??''),
        'recipientParticipant'=>(string)($carrier['edoId']??''),
        'supplyAddress'=>$terminalAddress,'supplyTime'=>'',
        'cargoName'=>(string)($row['values']['AK']??''),'cargoPlaces'=>(string)($row['values']['AJ']??''),
        'cargoGross'=>str_replace(',','.',preg_replace('/[ \x{00A0}\x{202F}]/u','',$gross)),
        'points'=>[['address'=>$terminalAddress,'time'=>'']]];
    foreach ($row['tripUnload']['details']??[] as $point) $fields['points'][]=['address'=>$point['address'],'time'=>''];
    if (count($fields['points'])===1) $fields['points'][]=['address'=>'','time'=>''];
    return $fields;
}

function workspace_ezz_field_definitions(array $data): array {
    $select=static fn(array $options): array=>['select',120,true,$options];
    $blocks=[
        'Контрагенты'=>[
            'creator'=>['Организация, составившая заказ-заявку','text',1000],
            'shipperName'=>['Грузоотправитель','text',1000],
            'shipperInn'=>['ИНН грузоотправителя','inn',12],
            'shipperBox'=>['Ящик грузоотправителя','uuid',36],
            'senderParticipant'=>['Идентификатор ЭДО отправителя','participant',46,false],
            'carrierName'=>['Юридическое наименование перевозчика','text',1000],
            'carrierInn'=>['ИНН перевозчика','inn',12],
            'carrierBox'=>['Ящик перевозчика','uuid',36],
            'recipientParticipant'=>['Идентификатор ЭДО получателя','participant',46,false],
        ],
        'Заказ-заявка'=>[
            'number'=>['Номер ЭЗЗ','text',1000],
            'date'=>['Дата составления','date',10],
            'contractNumber'=>['Номер договора перевозки','text',1000,false],
            'contractDate'=>['Дата договора перевозки','date',10,false],
        ],
        'Маршрут и сроки'=>[
            'supplyAddress'=>['Адрес подачи автомобиля','text',1000],
            'supplyTime'=>['Дата и время подачи, МСК','datetime-local',16],
            'deadlines'=>['Сроки перевозки','text',1000,false],
        ],
        'Груз'=>[
            'cargoName'=>['Наименование груза','text',2000],
            'cargoCondition'=>['Состояние груза','text',1000],
            'cargoPackaging'=>['Вид упаковки','text',1000],
            'cargoPlaces'=>['Количество мест','integer',10],
            'cargoGross'=>['Масса брутто, кг','decimal',15],
            'cargoVolume'=>['Объём груза, м³','decimal',15],
            'cargoLength'=>['Длина, м','decimal',15],
            'cargoWidth'=>['Ширина, м','decimal',15],
            'cargoHeight'=>['Высота, м','decimal',15],
            'weighing'=>['Способ определения массы','text',1000],
            'distribution'=>['Распределение по платформе',...$select(['Possible'=>'Возможно','NotPossible'=>'Невозможно'])],
            'divisibility'=>['Делимость груза',...$select(['Indivisible'=>'Неделимый','Divisible'=>'Делимый'])],
        ],
        'Требования к автомобилю и перевозке'=>[
            'vehicleType'=>['Тип автомобиля','text',1000],
            'vehicleWeight'=>['Грузоподъёмность, т','decimal',15],
            'vehicleVolume'=>['Вместимость, м³','decimal',15],
            'sanitary'=>['Санитарные требования','text',2000],
            'food'=>['Требования к перевозке пищевых продуктов','text',1000],
            'other'=>['Прочие требования','text',1000,false],
        ],
    ];
    foreach ($data['points']??[] as $index=>$point) {
        $name=$index===0 ? 'Погрузка' : ('Выгрузка '.($index));
        $prefix='points.'.$index.'.';
        $blocks['Маршрут и сроки'][$prefix.'address']=[$name.' · адрес','text',1000];
        $blocks['Маршрут и сроки'][$prefix.'owner']=[$name.' · владелец инфраструктуры','text',1000,false];
        $blocks['Маршрут и сроки'][$prefix.'ownerInn']=[$name.' · ИНН владельца','inn',12,false];
        $blocks['Маршрут и сроки'][$prefix.'time']=[$name.' · дата и время, МСК','datetime-local',16,false];
    }
    $fields=[];
    foreach ($blocks as $section=>$definitions) foreach ($definitions as $key=>$definition) {
        $fields[]=['key'=>$key,'group'=>$section,'label'=>$definition[0],'type'=>$definition[1],
            'max'=>$definition[2],'required'=>$definition[3]??true,'options'=>$definition[4]??null];
    }
    return $fields;
}

function workspace_ezz_clean_fields(mixed $input,int $pointCount): array {
    if (!is_array($input)) throw new ApiError('ezz_fields','Проверьте поля черновика.');
    $data=['points'=>array_fill(0,$pointCount,[])];
    foreach (workspace_ezz_field_definitions($data) as $field) {
        $key=$field['key'];
        $parts=explode('.',$key);
        $value=count($parts)===1 ? ($input[$key]??'') : ($input['points'][(int)$parts[1]][$parts[2]]??'');
        if (!is_string($value)) throw new ApiError('ezz_fields','Проверьте тип значений в черновике.');
        $value=trim($value);
        if (in_array($field['type'],['integer','decimal'],true)) $value=str_replace(',','.',$value);
        if (count($parts)===1) $data[$key]=$value;
        else $data['points'][(int)$parts[1]][$parts[2]]=$value;
    }
    return $data;
}

function workspace_ezz_validate(array $data): array {
    $errors=[];
    $dateValid=static fn(string $value): bool=>preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)
        && checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4));
    foreach (workspace_ezz_field_definitions($data) as $field) {
        $key=$field['key'];
        $parts=explode('.',$key);
        $value=count($parts)===1 ? ($data[$key]??'') : ($data['points'][(int)$parts[1]][$parts[2]]??'');
        if ($value==='') {
            if ($field['required']) $errors[$key]='Заполните поле.';
            continue;
        }
        if (mb_strlen($value)>$field['max'] || preg_match('/[\x00-\x1F\x7F]/u',$value)) {
            $errors[$key]='Проверьте длину и символы.';
            continue;
        }
        $valid=match($field['type']) {
            'date'=>$dateValid($value),
            'datetime-local'=>preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d$/D',$value)
                && $dateValid(substr($value,0,10)),
            'inn'=>preg_match('/^(?:\d{10}|\d{12})$/D',$value),
            'uuid'=>preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$value),
            'participant'=>preg_match('/^[A-Za-z0-9@.\-]{4,46}$/D',$value),
            'integer'=>preg_match('/^\d+$/D',$value) && (float)$value>0,
            'decimal'=>preg_match('/^\d+(?:\.\d+)?$/D',$value) && (float)$value>0,
            'select'=>isset($field['options'][$value]),
            default=>true,
        };
        if (!$valid) $errors[$key]='Проверьте формат значения.';
    }
    if (($data['contractNumber']??'')!=='' && ($data['contractDate']??'')==='') $errors['contractDate']='Укажите дату договора.';
    if (($data['contractDate']??'')!=='' && ($data['contractNumber']??'')==='') $errors['contractNumber']='Укажите номер договора.';
    foreach ($data['points']??[] as $index=>$point) {
        if ((($point['owner']??'')==='')!== (($point['ownerInn']??'')==='')) {
            $key=($point['owner']??'')==='' ? 'owner' : 'ownerInn';
            $errors['points.'.$index.'.'.$key]='Укажите имя и ИНН владельца.';
        }
    }
    return $errors;
}
