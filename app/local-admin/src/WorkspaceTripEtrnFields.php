<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceVitrineCatalogLinks.php';

const WORKSPACE_TRIP_ETRN_FIELDS=[
    'number'=>['Номер ЭТрН','H',true], 'deliveryDate'=>['Дата доставки','F',true],
    'orderNumber'=>['Номер заказа','H',true], 'orderDate'=>['Дата заказа','F',true],
    'consignor'=>['Грузоотправитель','AA',true], 'consignorInn'=>['ИНН грузоотправителя','AA',true],
    'consignorKpp'=>['КПП грузоотправителя','AA',false], 'consignorEdo'=>['ID ЭДО грузоотправителя','AA',true],
    'forwarder'=>['Грузоотправитель принял груз как экспедитор','AC',false],
    'customer'=>['Заказчик','AC',false], 'customerInn'=>['ИНН заказчика','AC',false],
    'customerKpp'=>['КПП заказчика','AC',false], 'customerContract'=>['Договор заказчика','AC',false],
    'carrier'=>['Перевозчик','S',true], 'carrierInn'=>['ИНН перевозчика','S',true],
    'carrierKpp'=>['КПП перевозчика','S',false], 'carrierEdo'=>['ID ЭДО перевозчика','S',true],
    'consignee'=>['Грузополучатель','AE',true], 'consigneeInn'=>['ИНН грузополучателя','AE',true],
    'consigneeKpp'=>['КПП грузополучателя','AE',false], 'consigneeEdo'=>['ID ЭДО грузополучателя','AE',true],
    'loadingParty'=>['Лицо, осуществляющее погрузку',null,true],
    'origin'=>['Откуда · адрес погрузки','E',true], 'destination'=>['Куда · адрес доставки','K',true],
    'driver'=>['Водитель','P',true], 'vehicle'=>['Тягач','O',true], 'trailer'=>['Полуприцеп','O',false],
    'loadingPlan'=>['План подачи','W',true],
    'cargoName'=>['Отгрузочное наименование','AK',true], 'cargoPlaces'=>['Количество мест','AJ',true],
    'gross'=>['Масса брутто, кг','AI',true], 'net'=>['Масса нетто, кг','AI',false],
    'cargoCondition'=>['Состояние груза',null,true], 'package'=>['Упаковка',null,true],
    'seal'=>['Состояние пломбы',null,true], 'weightMethod'=>['Метод определения массы',null,true],
    'observers'=>['Наблюдатели · ИНН','AG',false],
];

const WORKSPACE_TRIP_ETRN_FIXED_FIELDS=['number','deliveryDate','orderNumber','orderDate','loadingParty','cargoCondition','package','seal','weightMethod'];

function workspace_trip_etrn_manual_sources(array $sources,array $record): array {
    $raw=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $groups=[
        [['AA'],['consignor','consignorInn','consignorKpp','consignorEdo']],
        [['AC'],['customer','customerInn','customerKpp','customerContract']],
        [['AA','AC'],['forwarder']],
        [['S'],['carrier','carrierInn','carrierKpp','carrierEdo']],
        [['AE','tripConsigneeIds'],['consignee','consigneeInn','consigneeKpp','consigneeEdo']],
        [['E'],['origin']], [['K'],['destination']],
        [['E','K','F','W'],['loadingPlan']],
        [['P'],['driver']], [['O'],['vehicle','trailer']], [['AG'],['observers']],
    ];
    $fingerprints=[];
    foreach ($groups as [$columns,$fields]) {
        $parts=[array_intersect_key($sources,array_fill_keys($fields,true)),
            array_map(static fn(string $column): mixed=>$raw[$column]??null,$columns)];
        $fingerprint=hash('sha256',wjson($parts));
        foreach ($fields as $field) $fingerprints[$field]=$fingerprint;
    }
    return $fingerprints;
}

function workspace_trip_etrn_effective_fields(array $sources,array $manualSources,array $saved,array $input,array $edits=[]): array {
    $previous=[];
    foreach ($saved as $field=>$value) {
        if (isset($manualSources[$field]) && ($input['manualSources'][$field]??null)!==$manualSources[$field]) {
            $previous[$field]=$value;
        }
    }
    $before=array_replace($sources,array_diff_key($saved,$previous));
    $values=array_replace($before,$edits);
    $partyFields=[
        'consignor'=>['consignorKpp','consignorEdo'], 'customer'=>['customerKpp','customerContract'],
        'carrier'=>['carrierKpp','carrierEdo'], 'consignee'=>['consigneeKpp','consigneeEdo'],
    ];
    $identities=[];
    $requiredConfirmation=[];
    foreach ($partyFields as $party=>$credentials) {
        $inn=$party.'Inn';
        $original=[$sources[$party]??'',$sources[$inn]??''];
        $needsName=isset($manualSources[$party]) && ($input['pairConfirmation'][$party]??null)===$manualSources[$party];
        $needsInn=isset($manualSources[$inn]) && ($input['pairConfirmation'][$inn]??null)===$manualSources[$inn];
        $nameEdited=array_key_exists($party,$edits);
        $innEdited=array_key_exists($inn,$edits);
        $changedName=$nameEdited && $edits[$party]!==($before[$party]??'');
        $changedInn=$innEdited && $edits[$inn]!==($before[$inn]??'');
        $confirmName=!$nameEdited && ($needsName || $changedInn && !$needsInn);
        $confirmInn=!$innEdited && ($needsInn || $changedName && !$needsName);
        foreach ([$party=>$confirmName,$inn=>$confirmInn] as $field=>$confirm) {
            if (!$confirm) continue;
            if (array_key_exists($field,$saved)) $previous[$field]=$saved[$field];
            $values[$field]='';
            $requiredConfirmation[$field]=$manualSources[$field];
        }
        $current=[$values[$party]??'',$values[$inn]??''];
        if (($nameEdited || $innEdited || $needsName || $needsInn || isset($saved[$party]) || isset($saved[$inn]))
            && ($current[0]==='')!==($current[1]==='')) {
            $missingField=$current[0]==='' ? $party : $inn;
            $requiredConfirmation[$missingField]=$manualSources[$missingField];
        }
        $identity=hash('sha256',wjson($current));
        foreach ($credentials as $field) {
            $identities[$field]=$identity;
            if (array_key_exists($field,$edits)) continue;
            if (array_key_exists($field,$saved) && ($input['partyIdentities'][$field]??null)!==$identity) {
                $previous[$field]=$saved[$field];
            }
            if (array_key_exists($field,$previous) || $current!==$original && !array_key_exists($field,$saved)) {
                $values[$field]=$current===$original ? ($sources[$field]??'') : '';
            }
        }
    }
    return [$values,$previous,$identities,$requiredConfirmation];
}

function workspace_trip_etrn_validate_field(string $name,string $value): string {
    if ($value==='') return $value;
    $valid=match ($name) {
        'deliveryDate','orderDate'=>workspace_trip_move_date_valid($value),
        'loadingPlan'=>preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d$/D',$value)===1
            && workspace_trip_move_date_valid(substr($value,0,10)),
        'gross','net'=>vitrine_grouped_decimal_input($value,3)!==null && vitrine_weight_in_range($value),
        'cargoPlaces'=>preg_match('/^[1-9]\d{0,6}$/D',$value)===1,
        'consignorInn','carrierInn','consigneeInn','customerInn'=>preg_match('/^(?:\d{10}|\d{12})$/D',$value)===1,
        'consignorKpp','carrierKpp','consigneeKpp','customerKpp'=>preg_match('/^\d{9}$/D',$value)===1,
        'forwarder'=>in_array($value,['Да','Нет'],true),
        default=>true,
    };
    if (!$valid) throw new ApiError('etrn_field','Проверьте поле «'.WORKSPACE_TRIP_ETRN_FIELDS[$name][0].'».',422,['field'=>$name]);
    return $value;
}

function workspace_trip_etrn_kpp(string $raw): string {
    return preg_match('/(?:^|[^\pL])КПП\s*[:№]?\s*(\d{9})(?!\d)/iu',$raw,$found) ? $found[1] : '';
}

function workspace_trip_etrn_party(string $label,array $profile=[],?string $canonical=null): array {
    [$person,$contract]=array_pad(explode('//',$label,2),2,'');
    $name=$canonical??trim((string)preg_split('/\s+(?:ИНН\b|\d{10}(?!\d)|\d{12}(?!\d))/iu',$person,2)[0]);
    $inn=$profile['B']??'';
    if ($inn==='') {
        preg_match('/(?<!\d)(\d{12}|\d{10})(?!\d)/',$person,$numbers);
        $inn=$numbers[1]??'';
    }
    return ['name'=>$name,'inn'=>$inn,'kpp'=>$profile['C']??workspace_trip_etrn_kpp($person),
        'edo'=>$profile['F']??'','contract'=>trim($contract)];
}

function workspace_trip_etrn_local_destination(string $address): bool {
    return preg_match('/(?:^|[,;])\s*(?:\d{6}\s*,\s*)?(?:г(?:ород)?\.?\s+москва|москва|московская\s+(?:обл\.?|область)|московская\s+обл\.)\s*(?:[,;]|$)/iu',$address)===1;
}

function workspace_trip_etrn_plan(?string $delivery,mixed $distance,string $destination): string {
    if ($delivery===null || trim($destination)==='' || !is_scalar($distance)) return '';
    $distance=str_replace([" ","\u{00a0}","\u{202f}",","],["","","","."],trim((string)$distance));
    if (!is_numeric($distance) || (float)$distance<0 || (float)$distance>3000) return '';
    $local=workspace_trip_etrn_local_destination($destination);
    $days=$local ? 0 : (int)ceil((float)$distance/1000);
    if ($days===0 && !$local) return '';
    return (new DateTimeImmutable($delivery,new DateTimeZone('Europe/Moscow')))->modify("-$days days")->format('Y-m-d\T00:00');
}

function workspace_trip_etrn_weights(string $raw): array {
    $clean=vitrine_cargo_weights_input($raw);
    if ($clean===null || $clean==='') return ['', ''];
    $parts=explode(' / ',$clean);
    $numbers=array_map(static fn(string $part): string=>str_replace([' ', ','],['','.'],$part),$parts);
    if (count($numbers)===1) return [$numbers[0],''];
    if ($numbers[0]==='—') return ['', $numbers[1]];
    if ((float)$numbers[0]>(float)$numbers[1]) $numbers=array_reverse($numbers);
    return $numbers;
}

function workspace_trip_etrn_source_values(array $table,array $record): array {
    $values=json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR);
    $links=vitrine_catalog_links($table);
    $references=wquery('SELECT field_key,entry_id FROM record_references WHERE record_id=?',[$record['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    $read=static fn(string $field): string=>workspace_can('field',$field,'view',$table['id'])
        ? trim(workspace_string($values[$field]??'')) : '';
    $recipientIds=$values['tripConsigneeIds']??[];
    $parties=[];
    foreach (['AA'=>'consignor','AC'=>'customer','AE'=>'consignee'] as $field=>$role) {
        $label=$read($field);
        $parties[$role]=workspace_trip_etrn_party($role==='consignee' && count($recipientIds)>1 ? '' : $label);
        if ($label==='' || ($role==='consignee' && count($recipientIds)>1)) continue;
        $link=$links[$field]??null;
        $entryId=$references[$field]??null;
        if ($link && $entryId && workspace_can('catalog',(string)$link['id'],'view',$table['id'])) {
            $entry=wquery('SELECT name FROM catalog_entries WHERE id=? AND catalog_id=? AND active=1',[$entryId,$link['id']])->fetchColumn();
            if ($entry!==false) {
                $profile=workspace_edo_party_profiles($link['id'])[$entryId]??[];
                $parties[$role]=workspace_trip_etrn_party($label,$profile,(string)$entry);
            }
        }
    }
    $carrier=workspace_trip_etrn_party($read('S'));
    $carrierCatalog=$links['S']['id']??null;
    if ($carrierCatalog && $carrier['name']!=='' && workspace_can('catalog',(string)$carrierCatalog,'view',$table['id'])) {
        $carrierId=(int)($references['S']??0);
        if ($carrierId) {
            $entry=workspace_carrier_directory_values($carrierCatalog)[$carrierId]??[];
            $carrier['inn']=$entry['B']??$carrier['inn'];
            $carrier['edo']=$entry['C']??$carrier['edo'];
        }
    }
    $parties['carrier']=$carrier;
    $destination=$read('K');
    if (str_contains($destination,"\n")) $destination='';
    $terminalCatalog=$links['E']['id']??null;
    $terminal=$read('E');
    $origin='';
    if ($terminal!=='' && $terminalCatalog && workspace_can('catalog',(string)$terminalCatalog,'view',$table['id'])) {
        $entry=(int)($references['E']??wquery('SELECT id FROM catalog_entries WHERE catalog_id=? AND active=1 AND normalized=?',
            [$terminalCatalog,vitrine_catalog_key($terminal)])->fetchColumn());
        $details=workspace_client_catalog_metadata('catalog_details_'.$terminalCatalog);
        $addresses=array_unique(array_filter(array_map(static fn(array $item): string=>trim((string)($item['values'][1]??'')),
            $details['entries'][$entry]??[])));
        if (count($addresses)===1) $origin=reset($addresses);
    }
    $date=$read('F')==='' ? null : workspace_trip_date_key($values['F']);
    [$vehicle,$trailer]=array_pad(preg_split('~\s*/\s*~u',$read('O'),2),2,'');
    [$net,$gross]=workspace_trip_etrn_weights($read('AI'));
    $observerLabel=$read('AG');
    preg_match_all('/(?<!\d)(?:\d{12}|\d{10})(?!\d)/',$observerLabel,$observerInns);
    $observerLink=$links['AG']??null;
    if ($observerLabel!=='' && $observerLink && workspace_can('catalog',(string)$observerLink['id'],'view',$table['id'])) {
        $profiles=workspace_edo_party_profiles($observerLink['id']);
        foreach (workspace_trip_ordered_party_ids('AG',$values,(int)($references['AG']??0)) as $observerId) {
            if ($inn=$profiles[$observerId]['B']??'') $observerInns[0][]=$inn;
        }
    }
    $fields=['number'=>$read('H'),'deliveryDate'=>$date??'','orderNumber'=>$read('H'),'orderDate'=>$date??'',
        'forwarder'=>'','customerContract'=>$parties['customer']['contract'],
        'loadingParty'=>runtime_config()['TRIP_ETRN_ORGANIZATION']??'ДЛТК',
        'origin'=>$origin,'destination'=>$destination,'driver'=>$read('P'),'vehicle'=>$vehicle,'trailer'=>$trailer,
        'loadingPlan'=>workspace_trip_etrn_plan($date,$read('W'),$destination),
        'cargoName'=>$read('AK'),'cargoPlaces'=>$read('AJ'),'gross'=>$gross,'net'=>$net,'cargoCondition'=>'новое',
        'package'=>'контейнер','seal'=>'За исправной пломбой','weightMethod'=>'01',
        'observers'=>implode(', ',array_unique($observerInns[0]))];
    foreach ($parties as $role=>$party) {
        $fields[$role]=$party['name'];
        $fields[$role.'Inn']=$party['inn'];
        $fields[$role.'Kpp']=$party['kpp'];
        $fields[$role.'Edo']=$party['edo'];
    }
    return array_intersect_key($fields,WORKSPACE_TRIP_ETRN_FIELDS);
}
