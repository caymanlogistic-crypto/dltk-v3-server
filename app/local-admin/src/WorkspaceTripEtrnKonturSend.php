<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceKonturSync.php';

const WORKSPACE_ETRN_KONTUR_TIME_ATTRIBUTES=[
    'loadingPlan'=>['ЗаявПогр','НалКоорТочВрЗаяв'],
    'loadingArrival'=>['ФДатВрПриб','НалКоорТочВрФПогр'],
    'loadingDeparture'=>['ФДатВрУбыт','НалКоорТочВрФУбыт'],
];

function workspace_trip_etrn_kontur_send_enabled(): bool {
    return workspace_trip_etrn_kontur_enabled() && (runtime_config()['TRIP_ETRN_KONTUR_SEND_ENABLED']??null)==='1';
}

function workspace_trip_etrn_kontur_signing_restricted(array $values,array $visibleFields,bool $observersRestricted): bool {
    $hidden=array_diff_key(array_intersect_key($values,WORKSPACE_TRIP_ETRN_FIELDS+WORKSPACE_ETRN_DIADOC_FIELDS),$visibleFields);
    return $observersRestricted || (bool)array_filter($hidden,static fn(mixed $value): bool=>$value!==null && $value!=='');
}

function workspace_trip_etrn_kontur_sendable(array $table,array $record,mixed $revision): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    if (!workspace_trip_etrn_kontur_send_enabled()) {
        throw new ApiError('etrn_send','Отправка ЭТрН из ЛК отключена.',403);
    }
    $form=workspace_trip_etrn_view($table,$record,loadContracts:false);
    if ($form['draftConflict']) throw new ApiError('etrn_duplicate',WORKSPACE_ETRN_DRAFT_CONFLICT,409);
    if ($form['signingRestricted']) {
        throw new ApiError('forbidden','Для подписи Т1 нужен доступ ко всем заполненным полям документа.',403);
    }
    $doc=workspace_trip_etrn_document((int)$record['id']);
    if (!$doc || $form['revision']!==$revision || (int)$doc['revision']!==$revision || !$form['canSendT1']) {
        throw new ApiError('etrn_send','Откройте актуальный неподписанный черновик Т1.',409);
    }
    return [$doc,json_decode($doc['document_input'],true,64,JSON_THROW_ON_ERROR),(array)$form['fields']];
}

function workspace_trip_etrn_kontur_open_draft(string $key,array $doc): array {
    $organization=integration_kontur_organization($key);
    $identity=workspace_trip_etrn_identity();
    if (strtolower($organization['diadocBoxId'])!==$doc['box_id'] || $organization['inn']!==$identity['inn']) {
        throw new ApiError('etrn_send','Подключение Контур.Логистики относится к другой организации.',403);
    }
    $id=$doc['transportation_id'];
    $detail=integration_kontur_get($key,'/v2/transportations/'.$id);
    $info=$detail['transportationInfo']??[];
    $titles=array_values(array_filter($detail['docflow']['titles']??[],static fn(array $title): bool=>
        lcfirst($title['type']??'')==='consignorReceptionTitle'));
    $actions=array_map(static fn(mixed $action): string=>strtolower((string)(is_array($action) ? ($action['type']??'') : $action)),
        $info['availableActions']??[]);
    if (($info['id']??null)!==$id || !empty($info['isTrashed']) || strcasecmp((string)($info['status']??''),'Archived')===0
        || count($titles)!==1
        || ($titles[0]['id']??null)!==$doc['title_id'] || lcfirst($titles[0]['status']??'')!=='new'
        || !in_array('consignorcansignreception',$actions,true)) {
        throw new ApiError('etrn_send','Контур уже изменил черновик или закрыл его для подписи. Обновите карточку.',409);
    }
    $archive=integration_http_bytes(INTEGRATION_KONTUR_TITLE,INTEGRATION_KONTUR_URL.'/v1/transportations/'.$id
        .'/titles/'.$doc['title_id'],['x-kontur-apikey: '.$key,'Accept: application/zip'],limit:4194304,timeout:10);
    return $titles[0]+['transportationModified'=>$info['lastModified']??null,
        'draftXml'=>workspace_trip_etrn_kontur_read_draft_xml($archive,$doc['operation_id'])];
}

function workspace_trip_etrn_kontur_read_draft_xml(string $archive,string $operation): string {
    $path=tempnam(private_dir(),'.etrn-send-');
    if ($path===false) throw new IntegrationServiceError('storage','Не удалось открыть файл черновика Т1.');
    try {
        if (file_put_contents($path,$archive)!==strlen($archive)) {
            throw new IntegrationServiceError('storage','Не удалось прочитать файл черновика Т1.');
        }
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new IntegrationServiceError('response','Контур вернул неизвестный архив.');
        try {
            $files=[];
            for ($i=0;$i<$zip->numFiles;++$i) {
                $name=$zip->getNameIndex($i);
                if (!is_string($name) || !preg_match('/^ON_TRNACLGROT_[A-Za-z0-9._@-]+_'.preg_quote($operation,'/').'\.xml$/iD',basename($name))) continue;
                $files[]=$zip->getFromIndex($i,1048576);
            }
            if (count($files)===1 && is_string($files[0]) && $files[0]!=='') return $files[0];
            throw new ApiError('etrn_send','Файл черновика изменился в Контуре. Сверьте его с карточкой ЛК.',409);
        } finally {
            $zip->close();
        }
    } finally {
        unlink($path);
    }
}

function workspace_trip_etrn_kontur_xml_document(string $xml): DOMElement {
    $file=new DOMDocument();
    $file->preserveWhiteSpace=false;
    if (!$file->loadXML($xml,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $file->doctype!==null) {
        throw new ApiError('etrn_send','Не удалось сверить содержание черновика Т1.',422);
    }
    $doc=$file->documentElement?->getElementsByTagName('Документ')->item(0);
    if (!$doc instanceof DOMElement) throw new ApiError('etrn_send','В XML черновика отсутствует Т1.',422);
    return $doc;
}

function workspace_trip_etrn_kontur_business_xml(string $xml,array $editedTimes=[],bool $completeMissingDirectives=false): string {
    $doc=workspace_trip_etrn_kontur_xml_document($xml);
    foreach (['ДатИнфГО','ВрИнфГО','ДатИнф','ВрИнф'] as $name) $doc->removeAttribute($name);
    foreach (iterator_to_array($doc->getElementsByTagName('Подписант')) as $signer) $signer->parentNode->removeChild($signer);
    foreach ($doc->getElementsByTagName('СвПогруз') as $loading) {
        foreach (WORKSPACE_ETRN_KONTUR_TIME_ATTRIBUTES as $name=>[$attribute,$zone]) {
            if (isset($editedTimes[$name])) {
                $loading->removeAttribute($attribute);
                $loading->removeAttribute($zone);
                continue;
            }
            $date=$loading->getAttribute($zone)==='1' ? workspace_trip_etrn_kontur_actual_date($loading->getAttribute($attribute)) : null;
            if ($date!==null) $loading->setAttribute($attribute,$date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));
        }
    }
    foreach ($doc->getElementsByTagName('ДогУслПер') as $contract) {
        $details=workspace_trip_etrn_xml_contract($contract->getAttribute('НаимДок'));
        if (!$contract->hasAttribute('ИдДок') && !$contract->hasAttribute('НомерДок') && !$contract->hasAttribute('ДатаДок')
            && isset($details['DocumentNumber'],$details['DocumentDate'])) {
            $contract->setAttribute('НомерДок',$details['DocumentNumber']);
            $contract->setAttribute('ДатаДок',$details['DocumentDate']);
        }
    }
    if ($completeMissingDirectives) {
        $directives=$doc->getElementsByTagName('УказГО')->item(0);
        if ($directives instanceof DOMElement && trim($directives->getAttribute('УкНормПрвз'))==='') {
            $directives->setAttribute('УкНормПрвз',WORKSPACE_ETRN_DEFAULT_DIRECTIVES);
        }
    }
    return $doc->C14N() ?: throw new ApiError('etrn_send','Не удалось сверить содержание черновика Т1.',422);
}

function workspace_trip_etrn_kontur_draft_stamp(array $draft): string {
    return hash('sha256',wjson(array_diff_key($draft,['draftXml'=>true])).(string)($draft['draftXml']??''));
}

function workspace_trip_etrn_kontur_actual_date(string $value): ?DateTimeImmutable {
    $format='d.m.Y\TH:i:sP';
    $date=DateTimeImmutable::createFromFormat('!'.$format,$value);
    return $date && $date->format($format)===$value ? $date : null;
}

function workspace_trip_etrn_kontur_loading_facts(array $fields,string $draftXml): array {
    if (!empty($fields['loadingArrival']) && !empty($fields['loadingDeparture'])) return $fields;
    $loading=workspace_trip_etrn_kontur_xml_document($draftXml)->getElementsByTagName('СвПогруз');
    if ($loading->length!==1) return $fields;
    foreach (WORKSPACE_ETRN_KONTUR_TIME_ATTRIBUTES as $name=>[$key,$zone]) {
        if ($name==='loadingPlan' || ($fields[$name]??'')!=='') continue;
        if ($loading->item(0)->getAttribute($zone)!=='1') continue;
        $date=workspace_trip_etrn_kontur_actual_date($loading->item(0)->getAttribute($key));
        if ($date===null) continue;
        $fields[$name]=$date->setTimezone(new DateTimeZone(($fields['loadingTimezone']??'')?:'+03:00'))->format('Y-m-d\TH:i:s');
    }
    return $fields;
}

function workspace_trip_etrn_kontur_edited_times(mixed $values,array $visible): array {
    if (!is_array($values) || array_diff_key($values,WORKSPACE_ETRN_KONTUR_TIME_ATTRIBUTES)) {
        throw new ApiError('etrn_field','В черновике можно изменить только время в блоке «Время погрузки».',422);
    }
    foreach ($values as $name=>$value) {
        if (!isset($visible[$name]) || $visible[$name]['readOnly']) {
            throw new ApiError('forbidden','Нет доступа к этому полю времени погрузки.',403,['field'=>$name]);
        }
        if (!is_string($value) || workspace_trip_etrn_loading_timestamp($value)===null) {
            throw new ApiError('etrn_field','Заполните дату и время в блоке «Время погрузки».',422,['field'=>$name]);
        }
    }
    return $values;
}

function workspace_trip_etrn_kontur_check_edited_times(string $xml,array $edits,string $timezone): void {
    if (!$edits) return;
    $loading=workspace_trip_etrn_kontur_xml_document($xml)->getElementsByTagName('СвПогруз');
    $point=$loading->length===1 ? $loading->item(0) : null;
    $localZone=new DateTimeZone($timezone ?: '+03:00');
    foreach ($edits as $name=>$value) {
        [$attribute,$zone]=WORKSPACE_ETRN_KONTUR_TIME_ATTRIBUTES[$name];
        $date=$point?->getAttribute($zone)==='1' ? workspace_trip_etrn_kontur_actual_date($point->getAttribute($attribute)) : null;
        if ($date?->setTimezone($localZone)->format('Y-m-d\\TH:i:s')!==workspace_trip_etrn_loading_timestamp($value)) {
            throw new ApiError('etrn_send','Время в подготовленном Т1 отличается от введённого. Подготовьте документ заново.',409,['field'=>$name]);
        }
    }
}

function workspace_trip_etrn_kontur_require_signing_times(array $fields): void {
    $errors=workspace_trip_etrn_signing_time_errors($fields);
    if ($errors) {
        $field=array_key_first($errors);
        throw new ApiError('etrn_field',$errors[$field],422,['field'=>$field]);
    }
}

function workspace_trip_etrn_kontur_signer_xml(string $xml,string $box,array $profile): string {
    $document=new DOMDocument();
    if (!$document->loadXML($xml,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype!==null) {
        throw new ApiError('etrn_send','Не удалось подготовить XML черновика Т1.',422);
    }
    $title=$document->documentElement;
    $signers=workspace_ezz_diadoc_signers($document,['shipperBox'=>$box],
        $profile['thumbprint'],$profile['fullId'],$profile['position']??null);
    $signers->getElementsByTagName('Signer')->item(0)->setAttribute('SignerStatus',$profile['fullId']===null ? '1' : '2');
    $old=$title->getElementsByTagName('Signers')->item(0);
    if ($old) $title->replaceChild($signers,$old);
    else $title->appendChild($signers);
    return $document->saveXML();
}

function workspace_trip_etrn_kontur_send_error(IntegrationServiceError $error): string {
    $details=$error->validationBody??'';
    $fields=[];
    foreach (['@TransportationDirectives'=>'указания отправителя','/ForwardingContract'=>'номер и дата договора'] as $path=>$label) {
        if (str_contains($details,$path)) $fields[]=$label;
    }
    if (str_contains($details,'@ActualArrivalDateTime') || str_contains($details,'@ActualDepartureDateTime')) {
        return 'В Т1 требуется фактическое время прибытия и убытия с погрузки. Дождитесь фактических отметок.'
            .($fields ? ' Также требуется заполнить поля — '.implode(', ',$fields).'.' : '');
    }
    return $fields
        ? 'Для отправки заполните поля в Т1 — '.implode(', ',$fields).'.'
        : workspace_ezz_diadoc_error_message($error);
}

function workspace_trip_etrn_kontur_send_request(string $action,array $payload): array|string {
    $doc=$payload['doc'];
    $inn=workspace_trip_etrn_identity()['inn'];
    if ($action==='generate') {
        $request=workspace_trip_etrn_diadoc_transport();
        $xml=workspace_trip_etrn_diadoc_observers($request,$payload['xml'],$payload['observers']);
        return workspace_trip_etrn_diadoc_generate($request,$doc['box_id'],$xml,false);
    }
    return match ($action) {
        'draft'=>workspace_trip_etrn_kontur_open_draft(integrations_enabled_keys(INTEGRATION_KONTUR_PROVIDER)['apiKey'],$doc),
        'profile'=>workspace_ezz_diadoc_signing_profile(integration_diadoc_access(true),['shipperBox'=>$doc['box_id'],'shipperInn'=>$inn]),
        'signer'=>workspace_trip_etrn_signer_defaults($inn,true),
        'sentTitle'=>workspace_trip_etrn_kontur_read_draft_xml(integration_http_bytes(
            INTEGRATION_KONTUR_TITLE,INTEGRATION_KONTUR_URL.'/v1/transportations/'.$doc['transportation_id'].'/titles/'.$payload['titleId'],
            ['x-kontur-apikey: '.integrations_enabled_keys(INTEGRATION_KONTUR_PROVIDER)['apiKey'],'Accept: application/zip'],
            limit:4194304,timeout:10),$doc['operation_id']),
        'send'=>integration_kontur_send_waybill(integrations_enabled_keys(INTEGRATION_KONTUR_PROVIDER)['apiKey'],
            $doc['transportation_id'],$payload['filename'],$payload['xml'],$payload['signature']),
    };
}

function workspace_trip_etrn_kontur_prepare_send(array $table,array $record,array $body,?callable $request=null): array {
    session_start();
    unset($_SESSION['etrn_prepared_send']);
    session_write_close();
    [$doc,$input,$visible]=workspace_trip_etrn_kontur_sendable($table,$record,$body['revision']??null);
    $enteredTimes=workspace_trip_etrn_kontur_edited_times($body['loadingTimes']??[],$visible);
    $storedFields=$input['fields']??[];
    $fields=workspace_trip_etrn_diadoc_with_directives($storedFields);
    $completedDirectives=$fields!==$storedFields;
    $identity=workspace_trip_etrn_identity();
    $request??='workspace_trip_etrn_kontur_send_request';
    try {
        $draft=$request('draft',['doc'=>$doc]);
        $fields=workspace_trip_etrn_kontur_loading_facts($fields,$draft['draftXml']);
        $editedTimes=array_filter($enteredTimes,static fn(string $name): bool=>
            workspace_trip_etrn_loading_timestamp($enteredTimes[$name])!==workspace_trip_etrn_loading_timestamp($fields[$name]??''),
            ARRAY_FILTER_USE_KEY);
        $fields=array_replace($fields,$editedTimes);
        workspace_trip_etrn_kontur_require_signing_times($fields);
        $profile=$request('profile',['doc'=>$doc]);
        if ($profile['fullId']!==null) {
            $signer=$request('signer',['doc'=>$doc]);
            if (!$signer) throw new ApiError('etrn_send','МЧД и сертификат представителя для Т1 не подтверждены.',422);
            if (($fields['signer']??'')!==$signer['signer'] || ($fields['signerPosition']??'')!==$signer['signerPosition']) {
                throw new ApiError('etrn_send','Подписант черновика отличается от представителя по МЧД. Сверьте подписанта в черновике.',422);
            }
        }
        $userXml=workspace_trip_etrn_diadoc_xml($fields+['container'=>$input['container']],$input['ownershipGrounds']??[]);
        $userXml=workspace_trip_etrn_kontur_signer_xml($userXml,$doc['box_id'],$profile);
        $generated=$request('generate',['doc'=>$doc,'xml'=>$userXml,'observers'=>$input['observerParties']??[]]);
        $title=workspace_trip_etrn_kontur_submission($generated,$fields['consignorEdo'],$identity['inn'],$doc['operation_id']);
        workspace_trip_etrn_kontur_check_signer_xml($title['xml'],$profile);
        workspace_trip_etrn_kontur_check_edited_times($title['xml'],$editedTimes,$fields['loadingTimezone']??'');
        if (workspace_trip_etrn_kontur_business_xml($title['xml'],$editedTimes)
            !==workspace_trip_etrn_kontur_business_xml($draft['draftXml'],$editedTimes,$completedDirectives)) {
            throw new ApiError('etrn_send','Реквизиты в Контуре отличаются от сохранённой формы ЛК. Сверьте черновик перед подписью.',409);
        }
    } catch (IntegrationServiceError $error) {
        throw new ApiError('etrn_send','Не удалось подготовить Т1 к подписи. '.workspace_trip_etrn_kontur_send_error($error)
            .' Если данные нужно ввести в ЛК, удалите черновик в Контуре, сбросьте привязку и сохраните исправленный Т1.',422);
    }
    $token=bin2hex(random_bytes(24));
    session_start();
    $_SESSION['etrn_prepared_send']=['token'=>$token,'record'=>(int)$record['id'],'revision'=>(int)$doc['revision'],
        'operation'=>$doc['operation_id'],'draftStamp'=>workspace_trip_etrn_kontur_draft_stamp($draft),
        'sourceAt'=>$draft['transportationModified']??null,'profile'=>$profile,'title'=>$title,'loadingTimes'=>$editedTimes,
        'completedDirectives'=>$completedDirectives,'expires'=>time()+600];
    session_write_close();
    return ['token'=>$token,'thumbprint'=>$profile['thumbprint'],'content'=>base64_encode($title['xml']),
        'plan'=>$fields['loadingPlan']??null,'arrival'=>$fields['loadingArrival']??null,'departure'=>$fields['loadingDeparture']??null];
}

function workspace_trip_etrn_kontur_check_signer_xml(string $xml,array $profile): void {
    $document=new DOMDocument();
    if (!$document->loadXML($xml,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype!==null) {
        throw new ApiError('etrn_send','Диадок вернул некорректный Т1.',422);
    }
    $signers=$document->getElementsByTagName('Подписант');
    $signer=$signers->item(0);
    $fullId=$profile['fullId'];
    $status=$fullId===null ? '1' : '2';
    $authority=$signer?->getElementsByTagName('СвДовер')->item(0);
    if ($signers->length!==1 || $signer->getAttribute('СтатПодп')!==$status
        || ($fullId!==null && (!$authority
            || stripos($authority->getAttribute('ИдентДовер'),$fullId['RegistrationNumber'])===false
            || $authority->getAttribute('ДатаДовер')===''))) {
        throw new ApiError('etrn_send','Диадок не включил в Т1 подтверждённые реквизиты подписанта и его полномочий.',422);
    }
}

function workspace_trip_etrn_kontur_submit_send(array $table,array $record,array $body,?callable $request=null): array {
    $token=$body['token']??null;
    $encoded=$body['signature']??null;
    $signature=is_string($encoded) && strlen($encoded)<=65536 ? base64_decode($encoded,true) : false;
    session_start();
    $prepared=$_SESSION['etrn_prepared_send']??[];
    if (!$signature || !is_string($token) || !hash_equals($prepared['token']??'',$token)
        || ($prepared['expires']??0)<time() || ($prepared['record']??null)!==(int)$record['id']
        || ($prepared['revision']??null)!==($body['revision']??null)) {
        session_write_close();
        throw new ApiError('etrn_send','Подготовьте и подпишите актуальный черновик Т1 заново.',422);
    }
    unset($_SESSION['etrn_prepared_send']);
    session_write_close();
    $request??='workspace_trip_etrn_kontur_send_request';
    return workspace_trip_etrn_with_document_lock((int)$record['id'],static function() use($table,$record,$prepared,$signature,$request): array {
        $record=workspace_trip_etrn_record($table,(int)$record['id'],true);
        [$doc,$input,$visible]=workspace_trip_etrn_kontur_sendable($table,$record,$prepared['revision']);
        $editedTimes=workspace_trip_etrn_kontur_edited_times($prepared['loadingTimes']??[],$visible);
        if ($doc['operation_id']!==$prepared['operation']) {
            throw new ApiError('etrn_send','Черновик изменился. Откройте его заново.',409);
        }
        try {
            $draft=$request('draft',['doc'=>$doc]);
            if (workspace_trip_etrn_kontur_draft_stamp($draft)!==$prepared['draftStamp']) {
                throw new ApiError('etrn_send','Контур обновил черновик. Сверьте данные перед отправкой.',409);
            }
            $fields=workspace_trip_etrn_kontur_loading_facts($input['fields']??[],$draft['draftXml']);
            workspace_trip_etrn_kontur_require_signing_times(array_replace($fields,$editedTimes));
            $profile=$request('profile',['doc'=>$doc]);
            if ($profile!==$prepared['profile']) {
                throw new ApiError('etrn_send','Сертификат или МЧД изменились. Подготовьте подпись заново.',409);
            }
        } catch (IntegrationServiceError $error) {
            throw new ApiError('etrn_send','Не удалось сверить черновик и сертификат. Повторите проверку.',503);
        }
        // The mirror can advance while the certificate and the draft are being checked.
        $candidates=workspace_trip_etrn_mirror_candidates([$record]);
        $current=workspace_trip_etrn_resolve_document($table,$record,$doc,$candidates);
        if (!empty($current['supersedesDraft'])) throw new ApiError('etrn_duplicate',WORKSPACE_ETRN_DRAFT_CONFLICT,409);
        $title=$prepared['title'];
        $input['konturSendAttempt']=['at'=>gmdate(DATE_ATOM),'actor'=>(int)workspace_current_user()['id'],
            'draftStamp'=>$prepared['draftStamp'],'loadingTimes'=>$editedTimes,
            'completedDirectives'=>!empty($prepared['completedDirectives']),
            'businessHash'=>hash('sha256',workspace_trip_etrn_kontur_business_xml($title['xml']))];
        wquery('UPDATE trip_etrn_drafts SET document_input=? WHERE record_id=?',[wjson($input),$record['id']]);
        try {
            $result=$request('send',['doc'=>$doc,'signature'=>$signature]+$title);
        } catch (IntegrationServiceError $error) {
            if (in_array($error->httpStatus,[400,401,403,429],true)) {
                unset($input['konturSendAttempt']);
                wquery('UPDATE trip_etrn_drafts SET document_input=? WHERE record_id=?',[wjson($input),$record['id']]);
                throw new ApiError('etrn_send','Контур отклонил отправку Т1. '.workspace_trip_etrn_kontur_send_error($error),422);
            }
            throw new ApiError('etrn_send_pending','Контур ещё не подтвердил отправку. ЛК сверит статус Т1.',409);
        }
        $at=gmdate(DATE_ATOM);
        $titleId=strtolower($result['titleId']);
        $previous=workspace_trip_etrn_snapshot($doc);
        $snapshot=['state'=>'r-consignor-signed','updatedAt'=>$at,
            'sourceAt'=>$prepared['sourceAt'],'transportationId'=>$doc['transportation_id'],
            'initialTitleId'=>$titleId];
        $event=['id'=>$titleId,'title'=>'Т1','actor'=>'Грузоотправитель','status'=>'verifying',
            'label'=>'Проверка подписи','at'=>$at,'reason'=>''];
        $snapshot['currentTitles']=[$event];
        $snapshot['titles']=array_merge($previous['titles']??[],[$event]);
        workspace_trip_etrn_kontur_commit_send($input,$table,$record,$doc,$snapshot);
        return ['form'=>workspace_trip_etrn_view($table,$record)];
    });
}

function workspace_trip_etrn_kontur_commit_send(array $input,array $table,array $record,array $doc,array $snapshot): void {
    $input['fields']=array_replace($input['fields']??[],$input['konturSendAttempt']['loadingTimes']??[]);
    if (!empty($input['konturSendAttempt']['completedDirectives'])) {
        $input['fields']=workspace_trip_etrn_diadoc_with_directives($input['fields']);
    }
    unset($input['konturSendAttempt']);
    workspace_transaction(static function() use($input,$table,$record,$snapshot,$doc): void {
        wquery('UPDATE trip_etrn_drafts SET document_input=?,title_id=?,provider_snapshot=?,revision=revision+1 WHERE record_id=?',
            [wjson($input),$snapshot['initialTitleId'],wjson($snapshot),$record['id']]);
        kontur_sync_touch_etrn_status();
        workspace_audit(['tableId'=>$table['id'],'recordId'=>$record['id'],'row'=>$record['row_num'],'column'=>'DY',
            'label'=>'Отправка Т1','category'=>'trip_etrn','action'=>'edit','before'=>'Черновик',
            'after'=>'На проверке','operationId'=>$doc['operation_id']]);
    });
}

function workspace_trip_etrn_kontur_recheck_send(array $table,array $record,?callable $request=null): array {
    workspace_role_matrix_require('trip.etrn.prepare');
    $request??='workspace_trip_etrn_kontur_send_request';
    return workspace_trip_etrn_with_document_lock((int)$record['id'],static function() use($table,$record,$request): array {
        $form=workspace_trip_etrn_view($table,$record,loadContracts:false);
        $doc=workspace_trip_etrn_document((int)$record['id']);
        if (!$doc || !workspace_trip_etrn_kontur_send_enabled() || $form['incomingOnly']
            || $form['owner']!=='dltk' || $form['cancelled']) {
            throw new ApiError('etrn_send','У этого рейса проверка отправки Т1 недоступна.',403);
        }
        if (!$form['sendT1Pending']) return ['form'=>$form,'retry'=>false];
        $input=json_decode($doc['document_input'],true,64,JSON_THROW_ON_ERROR);
        $attempt=$input['konturSendAttempt'];
        $snapshot=workspace_trip_etrn_snapshot($doc);
        $titleId=$snapshot['initialTitleId']??null;
        $titles=workspace_trip_etrn_uuid($titleId) ? array_filter($snapshot['currentTitles']??$snapshot['titles']??[],
            static fn(array $event): bool=>($event['id']??null)===$titleId && $event['title']==='Т1'
                && in_array($event['status'],['verifying','sent','signature-error'],true)) : [];
        if ($titles && empty($snapshot['unconfirmed']) && isset($attempt['businessHash'])) {
            try {
                $xml=$request('sentTitle',['doc'=>$doc,'titleId'=>$titleId]);
                $hash=hash('sha256',workspace_trip_etrn_kontur_business_xml($xml));
            } catch (IntegrationServiceError | ApiError $error) {
                throw new ApiError('etrn_send_pending','Т1 больше не черновик. ЛК ещё не сверил отправленный титул.',409);
            }
            if (!hash_equals($attempt['businessHash'],$hash)) {
                throw new ApiError('etrn_send_pending','Отправленный титул в Контуре отличается от подготовленного в ЛК.',409);
            }
            workspace_trip_etrn_kontur_commit_send($input,$table,$record,$doc,$snapshot);
            return ['form'=>workspace_trip_etrn_view($table,$record),'retry'=>false];
        }
        if (time()-(strtotime($attempt['at']??'')?:time())<60) {
            throw new ApiError('etrn_send_pending','Результат ещё уточняется. Повторите проверку через минуту.',409);
        }
        try {
            $draft=$request('draft',['doc'=>$doc]);
        } catch (IntegrationServiceError | ApiError $error) {
            throw new ApiError('etrn_send_pending','Контур пока не подтвердил, что Т1 остаётся черновиком. Обновите статус позднее.',409);
        }
        if (workspace_trip_etrn_kontur_draft_stamp($draft)!==($attempt['draftStamp']??null)) {
            throw new ApiError('etrn_send_pending','Контур изменил Т1. Дождитесь обновления статуса в ЛК.',409);
        }
        unset($input['konturSendAttempt']);
        wquery('UPDATE trip_etrn_drafts SET document_input=?,revision=revision+1 WHERE record_id=?',[wjson($input),$record['id']]);
        $form=workspace_trip_etrn_view($table,$record);
        $visibleTimes=array_intersect_key((array)$form['fields'],WORKSPACE_ETRN_KONTUR_TIME_ATTRIBUTES);
        $editableTimes=array_filter($visibleTimes,static fn(array $field): bool=>!$field['readOnly']);
        $loadingTimes=array_intersect_key($attempt['loadingTimes']??[],$editableTimes);
        return ['form'=>$form,'retry'=>true,'loadingTimes'=>(object)$loadingTimes];
    });
}
