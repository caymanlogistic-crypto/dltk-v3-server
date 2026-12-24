<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripExpenseVat.php';

function workspace_ezz_trip_snapshot(array $trip): string {
    $values=$trip['values'];
    $cells=wquery("SELECT field_key,revision FROM cell_versions WHERE record_id=?
        AND field_key IN ('A','F','H','S','O','P','X','Y') ORDER BY field_key",[$trip['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    $refs=wquery("SELECT field_key,entry_id FROM record_references WHERE record_id=?
        AND field_key IN ('S','P') ORDER BY field_key",[$trip['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    $protected=array_intersect_key($values,array_flip(['A','O','P','S','X','Y','tripExpenseVatRate','tripManualGrey']));
    ksort($protected);
    return hash('sha256',wjson([(int)$trip['carrier_id'],$cells,$refs,$protected]));
}

function workspace_ezz_capture_reply_snapshot(array $trip,bool $newAttempt=false): void {
    $snapshot=workspace_ezz_trip_snapshot($trip);
    wquery('INSERT INTO trip_ezz_carrier_replies(record_id,trip_snapshot,pending_trip_snapshot) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE pending_trip_snapshot=VALUES(pending_trip_snapshot),
        trip_snapshot=IF(?,VALUES(trip_snapshot),trip_snapshot),
        post_attempted=FALSE,post_content=NULL,review_draft_json=NULL,review_kind=NULL',
        [$trip['id'],$snapshot,$snapshot,$newAttempt ? 1 : 0]);
}

function workspace_ezz_reply_xml(string $xml): SimpleXMLElement {
    if ($xml==='' || strlen($xml)>2_000_000) throw new ApiError('ezz_reply_xml','Не удалось прочитать ответ перевозчика.',422);
    $root=simplexml_load_string($xml,SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    if (!$root || dom_import_simplexml($root)->ownerDocument->doctype!==null) {
        throw new ApiError('ezz_reply_xml','Контур вернул некорректный XML.',422);
    }
    return $root;
}

function workspace_ezz_driver_license(string $value): string {
    return mb_strtoupper(preg_replace('/[\s.\-]+/u','',trim($value)));
}

function workspace_ezz_reply_vehicle(SimpleXMLElement $vehicle): array {
    $plate=trim((string)$vehicle['РегНомер']);
    $details=['plate'=>$plate];
    $ownership=(string)$vehicle['ТипВлад'];
    if (preg_match('/^[1-5]$/D',$ownership)) $details['ownership']=$ownership;
    if (in_array($ownership,['3','4','5'],true)) {
        $details['leasingGrounds']=[];
        foreach ($vehicle->ОснАрЛиз as $ground) {
            $document=['Id'=>trim((string)$ground['ИдДок']),'DocumentName'=>trim((string)$ground['НаимДок']),
                'DocumentNumber'=>trim((string)$ground['НомерДок']),'DocumentDate'=>trim((string)$ground['ДатаДок'])];
            $parties=[];
            foreach ($ground->ИдРекСост as $party) {
                $inn=trim((string)($party->ИННЮЛ??$party->ИННФЛ??''));
                if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) continue;
                $parties[$inn]=['Inn'=>$inn];
            }
            $date=$document['DocumentDate'];
            $validDate=preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/D',$date,$parts)
                && checkdate((int)$parts[2],(int)$parts[1],(int)$parts[3]);
            if (($document['Id']!=='' || $document['DocumentName']!=='' && $document['DocumentNumber']!=='' && $validDate)
                && $parties) {
                $details['leasingGrounds'][]=['document'=>$document,'parties'=>array_values($parties)];
            }
        }
    }
    if (count($vehicle->ПарТС)!==1) return $details;
    foreach (['brand'=>'Марка','type'=>'Тип','weight'=>'Грузопод','volume'=>'Вместим'] as $name=>$attribute) {
        $value=trim((string)$vehicle->ПарТС[$attribute]);
        if ($value==='' || mb_strlen($value)>255 || preg_match('/[\x00-\x1F\x7F]/u',$value)) continue;
        if (in_array($name,['weight','volume'],true) && !preg_match('/^[0-9]{1,3}(?:[.,][0-9]{1,2})?$/D',$value)) continue;
        $details[$name]=$value;
    }
    return $details;
}

function workspace_ezz_reply_details(array $reply): array {
    return ($reply['transport']??[])+['dispatch'=>workspace_ezz_dispatch($reply['name'],$reply['tractor'],$reply['trailer']),
        'dispatchValues'=>['driver'=>$reply['name'],'tractor'=>$reply['tractor'],'trailer'=>$reply['trailer']],
        'driverDetails'=>$reply['driverDetails']??[]];
}

const WORKSPACE_EZZ_REPLY_MISSING_DETAILS_SQL="transport_details IS NULL OR transport_details->'$.driverDetails' IS NULL
    OR (JSON_TYPE(transport_details->'$.driverDetails')='OBJECT' AND transport_details->'$.driverDetails.licenseDate' IS NULL)
    OR (JSON_UNQUOTE(transport_details->'$.tractor.ownership') IN ('3','4','5') AND transport_details->'$.tractor.leasingGrounds' IS NULL)
    OR (JSON_UNQUOTE(transport_details->'$.trailer.ownership') IN ('3','4','5') AND transport_details->'$.trailer.leasingGrounds' IS NULL)";

function workspace_ezz_reply_pending_details(int $recordId,?string $titleId): array {
    if (!$titleId) return [];
    $pending=wquery("SELECT (".WORKSPACE_EZZ_REPLY_MISSING_DETAILS_SQL.") AS transport,
        signed_at IS NULL AS signingTime FROM trip_ezz_carrier_replies WHERE record_id=? AND title_id=?",
        [$recordId,$titleId])->fetch();
    return array_filter($pending ?: []);
}

function workspace_ezz_reply_store_signature_time(int $recordId,string $titleId,string $signedAt): void {
    wquery('UPDATE trip_ezz_carrier_replies SET signed_at=? WHERE record_id=? AND title_id=? AND signed_at IS NULL',
        [$signedAt,$recordId,$titleId]);
}

function workspace_ezz_reply_parse(string $xml,string $senderTitle): array {
    $root=workspace_ezz_reply_xml($xml);
    $document=$root->Документ;
    $data=$document->СодИнфПрв;
    if ($root->getName()!=='Файл' || !str_starts_with((string)$root['ИдФайл'],'ON_ZAKZVPER_')
        || (string)$document['КНД']!=='1110362' || count($data??[])!==1
        || (string)$document->ИдИнфГО['ИдФайлИнфГО']!==$senderTitle || $senderTitle==='') {
        throw new ApiError('ezz_reply_link','Не удалось подтвердить связь ответа с этой заявкой.',422);
    }
    $outcome=(string)$data['СодОпер'];
    if (!in_array($outcome,['1','2'],true)) throw new ApiError('ezz_reply_xml','В ответе перевозчика неизвестное решение.',422);
    if ($outcome==='2') return ['state'=>'rejected','reason'=>mb_substr(trim((string)$data['ПричОтк']),0,1000)];

    $driver=$data->СвВодит;
    $vehicles=$data->СвТС;
    $singleVehicleGroup=count($vehicles??[])===1;
    $singleTractor=$singleVehicleGroup && count($vehicles->ТС??[])===1;
    $trailers=$singleVehicleGroup ? count($vehicles->Прицеп??[]) : 0;
    $transport=[];
    if ($singleTractor && $trailers<=1) {
        $transport=['tractor'=>workspace_ezz_reply_vehicle($vehicles->ТС),
            'trailer'=>$trailers===1 ? workspace_ezz_reply_vehicle($vehicles->Прицеп) : []];
    }
    $payment=$data->РазмПлатРасчет;
    $fio=count($driver??[])===1 ? $driver->ФИО : null;
    $phones=[];
    if ($fio && count($fio)===1) {
        foreach ($driver->Тлф??[] as $phone) $phones[]=trim((string)$phone);
    }
    $rate=trim(mb_strtolower((string)$payment['НалСт']));
    $rate=match ($rate) {
        'без ндс','безндс','без налога (ндс)'=>'none',
        '0','0%'=>'0',
        '5','5%','5/105'=>'5',
        '7','7%','7/107'=>'7',
        '10','10%','10/110'=>'10',
        '20','20%','20/120'=>'20',
        '22','22%','22/122'=>'22',
        default=>null,
    };
    $gross=(string)$payment['СтТовУчНал'];
    $net=(string)$payment['СтТовБезНДС'];
    $amount=static fn(string $value): ?int=>preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$value)
        ? workspace_trip_amount_minor($value) : null;
    $grossMinor=count($payment??[])===1 ? $amount($gross) : null;
    $netMinor=$amount($net);
    if ($net!=='' && $netMinor===null) $grossMinor=null;
    if ($grossMinor!==null && $netMinor!==null && $rate!==null
        && abs(workspace_expense_vat_amounts($grossMinor,'gross',$rate)['net']-$netMinor)>1) $grossMinor=null;
    return ['state'=>'accepted','reason'=>'',
        'name'=>$fio && count($fio)===1 ? trim(implode(' ',[(string)$fio['Фамилия'],(string)$fio['Имя'],(string)$fio['Отчество']])) : '',
        'license'=>workspace_ezz_driver_license((string)$driver['СерВУ'].(string)$driver['НомВУ']),
        'phones'=>$phones,
        'driverDetails'=>$fio && count($fio)===1 ? ['phones'=>$phones,
            'licenseSeries'=>trim((string)$driver['СерВУ']),'licenseNumber'=>trim((string)$driver['НомВУ']),
            'licenseDate'=>trim((string)$driver['ДатаВыдВУ'])] : [],
        'tractor'=>$singleTractor ? (string)$vehicles->ТС['РегНомер'] : '',
        'trailer'=>$singleVehicleGroup && $trailers<=1 ? (string)($vehicles->Прицеп['РегНомер']??'') : null,
        'transport'=>$transport,
        'rate'=>$rate,'gross'=>$grossMinor,'currency'=>(string)$payment['КодОКВ']];
}

function workspace_ezz_reply_driver(int $catalog,array $reply): ?array {
    $name=vitrine_catalog_key($reply['name']);
    $options=array_filter(vitrine_trip_driver_options($catalog),
        static fn(array $driver): bool=>vitrine_catalog_key($driver['name'])===$name);
    if (!$name || !$options) return null;
    $ids=array_keys($options);
    $documents=workspace_driver_directory_documents($ids);
    $localPhones=workspace_fleet_driver_phone_values($ids);
    $replyPhones=array_filter(array_map('workspace_fleet_phone_number',$reply['phones']));
    $matches=[];
    foreach ($options as $id=>$option) {
        $license=workspace_ezz_driver_license((string)($documents[$id]['values']['K']??''));
        if ($reply['license']!=='' && $license!=='') {
            if ($license===$reply['license']) $matches[$id]=$option;
            continue;
        }
        $phones=array_filter(array_map('workspace_fleet_phone_number',explode(', ',$localPhones[$id]??'')));
        if (array_intersect($replyPhones,$phones)) $matches[$id]=$option;
    }
    return count($matches)===1 ? reset($matches) : null;
}

function workspace_ezz_reply_apply(array $table,array $trip,array $document,string $titleId,array $reply,
    ?string $senderTitle=null,?string $senderDraftId=null): void {
    $id=(int)$document['record_id'];
    $previous=wquery('SELECT * FROM trip_ezz_carrier_replies WHERE record_id=? FOR UPDATE',[$id])->fetch();
    if (!empty($previous['title_id'])) return;
    $version=workspace_ezz_document_version($document);
    $sources=workspace_ezz_source_snapshot($table,$trip);
    $message='';
    if ($senderTitle!==null && ($senderTitle!==($previous['original_title_file']??null)
        || $senderDraftId===null || $senderDraftId!==($previous['original_draft_id']??null))) {
        $message='Перед отправкой заявка изменилась в Контуре. Сверьте её с рейсом.';
    } elseif ($senderTitle!==null && !empty($previous['review_draft_json'])) {
        $message='Остались несогласованные правки черновика. Сверьте ответ перевозчика с рейсом.';
    } elseif (!$previous || !hash_equals($previous['trip_snapshot'],workspace_ezz_trip_snapshot($trip))
        || workspace_ezz_source_changes($version['source']['revision']??null,$sources['stamp']['revision'])
        || workspace_ezz_restriction_code($trip)!=='' || workspace_trip_delivered_name($trip['status_name']??'')) {
        $message='Данные рейса изменились. Сверьте ответ перевозчика с назначением и расходом.';
    } else {
        $db=workspace_db();
        $activity=WorkspaceActivityOperation::$current;
        if ($activity!==null) $activity=clone $activity;
        $db->exec('SAVEPOINT ezz_apply_reply');
        try {
            workspace_ezz_reply_write($table,$trip,$titleId,$reply);
        } catch (ApiError $error) {
            $db->exec('ROLLBACK TO SAVEPOINT ezz_apply_reply');
            WorkspaceActivityOperation::$current=$activity;
            $message=mb_substr('Перенос требует проверки. '.$error->publicMessage,0,500);
        } finally {
            $db->exec('RELEASE SAVEPOINT ezz_apply_reply');
        }
    }
    wquery('INSERT INTO trip_ezz_carrier_replies(record_id,trip_snapshot,title_id,application_status,application_message,transport_details)
        VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE title_id=VALUES(title_id),
        application_status=VALUES(application_status),application_message=VALUES(application_message),transport_details=VALUES(transport_details)',
        [$id,$previous['trip_snapshot']??workspace_ezz_trip_snapshot($trip),$titleId,
            $message==='' ? 'applied' : 'review',$message ?: 'Водитель, машина и расход сверены с рейсом.',
            wjson(workspace_ezz_reply_details($reply))]);
}

function workspace_ezz_reply_write(array $table,array $trip,string $titleId,array $reply): void {
    foreach (['O','P','Y'] as $field) {
        workspace_require('field',$field,'view',$table['id']);
        workspace_require('field',$field,'edit',$table['id']);
    }
    $links=workspace_trip_transport_links($table);
    if (!isset($links['P'])) throw new ApiError('ezz_reply_driver','Справочник водителей недоступен.',409);
    foreach (['S','P'] as $field) workspace_require('catalog',(string)$links[$field]['id'],'view',$table['id']);
    $driver=workspace_ezz_reply_driver((int)$links['P']['id'],$reply);
    if ($driver===null) throw new ApiError('ezz_reply_driver','Сопоставьте водителя со справочником.',409);
    $phoneInTrip=array_filter(array_map('workspace_fleet_phone_number',
        explode(', ',workspace_fleet_driver_phones($driver['id']))));
    $phoneInReply=array_filter(array_map('workspace_fleet_phone_number',$reply['phones']));
    if (!array_intersect($phoneInTrip,$phoneInReply)) {
        throw new ApiError('ezz_reply_driver_phone','Сверьте телефон водителя из ответа с его карточкой.',409);
    }
    $vehicle=workspace_trip_transport_selection([
        'carrierId'=>(int)$trip['carrier_id'],'tractor'=>workspace_fleet_plate_key($reply['tractor']),
        'trailer'=>workspace_fleet_plate_key($reply['trailer']??''),
    ],(int)$links['S']['id'])['O'];
    if ($vehicle==='' || $reply['trailer']===null) throw new ApiError('ezz_reply_vehicle','Сверьте машину в парке перевозчика.',409);
    if ($reply['currency']!=='643' || $reply['rate']===null || $reply['gross']===null) {
        throw new ApiError('ezz_reply_expense','Сверьте сумму расхода в рублях и ставку НДС из Т2.',409);
    }
    $tripValues=$trip['values'];
    $cost=workspace_trip_amount_minor($tripValues['Y']??null);
    $vat=$tripValues['tripExpenseVatRate']??null;
    $currentVehicle=workspace_string($tripValues['O']??'');
    if ($currentVehicle!=='' && vitrine_catalog_key($currentVehicle)!==vitrine_catalog_key($vehicle)) {
        throw new ApiError('ezz_reply_existing','В рейсе уже сохранена другая машина.',409);
    }
    if (workspace_string($tripValues['P']??'')!=='' && (int)wquery(
        "SELECT entry_id FROM record_references WHERE record_id=? AND field_key='P'",[$trip['id']])->fetchColumn()!==$driver['id']) {
        throw new ApiError('ezz_reply_existing','Проверьте карточку назначенного водителя в рейсе.',409);
    }
    if (workspace_string($tripValues['Y']??'')!=='' && ($cost!==$reply['gross'] || $vat!==$reply['rate'])) {
        throw new ApiError('ezz_reply_expense','В рейсе уже сохранён другой расход или ставка НДС.',409);
    }
    $row=workspace_trip_transport_row((int)$trip['row_num']);
    if ((int)$row['recordId']!==(int)$trip['id']) throw new ApiError('ezz_reply_link','Обновите рейс.',409);
    $request='ezz.reply.'.substr(hash('sha256',$trip['id'].':'.$titleId),0,45);
    if ($cost===null) {
        vitrine_store([
            'action'=>'save','row'=>$row['rowIndex'],'column'=>'Y','value'=>workspace_trip_amount_label($reply['gross']),
            'revision'=>(int)($row['edits']['Y']['revision']??0),'reset'=>false,'requestId'=>$request.'.y',
            'editAction'=>'edit','expenseVat'=>['rate'=>$reply['rate'],'side'=>'gross'],
        ],table:$table,verifiedEzzExpenseRate:$reply['rate']);
    }
    $values=array_filter(['O'=>$vehicle,'P'=>$driver['value']],static fn(string $value,string $field): bool=>
        workspace_string($tripValues[$field]??'')==='',ARRAY_FILTER_USE_BOTH);
    if ($values) {
        $revisions=[];
        foreach ($values as $field=>$value) $revisions[$field]=(int)($row['edits'][$field]['revision']??0);
        workspace_trip_transport_write($table,$row,$values,$revisions,$request,['action'=>'save','reset'=>false],null);
    }
}
