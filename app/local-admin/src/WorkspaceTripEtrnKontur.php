<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationKontur.php';

function workspace_trip_etrn_kontur_enabled(): bool {
    return !workspace_trip_etrn_identity()['demo'] && (runtime_config()['TRIP_ETRN_KONTUR_ENABLED']??'')==='1';
}

function workspace_trip_etrn_kontur_saved(?array $doc): bool {
    return ($doc['phase']??null)==='linked' && workspace_trip_etrn_uuid($doc['transportation_id']??null)
        && workspace_trip_etrn_uuid($doc['title_id']??null) && ($doc['document_id']??null)===$doc['transportation_id']
        && (json_decode($doc['document_input']??'null',true,32,JSON_THROW_ON_ERROR)['draftProvider']??null)==='kontur';
}

function workspace_trip_etrn_kontur_submission(string $xml,string $senderId,string $senderInn,string $operation): array {
    $document=new DOMDocument();
    if (!$document->loadXML($xml,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype!==null) {
        throw new ApiError('etrn_xml','Сервис не сформировал XML Т1 для Контур.Логистики.',422);
    }
    $root=$document->documentElement;
    $xpath=new DOMXPath($document);
    $header=$root->getElementsByTagName('Документ')->item(0);
    $party=$header?->getElementsByTagName('РекИдентГО')->item(0);
    $inn=$party ? $xpath->evaluate('string((.//@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ"])[1])',$party) : '';
    $fileId=$root->getAttribute('ИдФайл');
    $parts=explode('_',$fileId);
    $last=array_key_last($parts);
    if ($root->localName!=='Файл' || $root->getAttribute('ВерсФорм')!=='5.01'
        || $header?->getAttribute('КНД')!=='1110339' || $inn!==$senderInn || $senderInn===''
        || !str_starts_with($fileId,'ON_TRNACLGROT_')
        || !preg_match('/^[A-Za-z0-9._@-]+$/D',$fileId)
        || !workspace_trip_etrn_uuid($parts[$last]) || !workspace_trip_etrn_uuid($operation)
        || $senderId==='' || !in_array(strtoupper($senderId),array_map('strtoupper',$parts),true)) {
        throw new ApiError('etrn_kontur_title','Сверьте формат Т1, ИНН и ID ЭДО отправителя.',422);
    }
    $parts[$last]=$operation;
    $fileId=implode('_',$parts);
    $root->setAttribute('ИдФайл',$fileId);
    return ['filename'=>$fileId.'.xml','xml'=>$document->saveXML()];
}

function workspace_trip_etrn_kontur_parse_saved(array $response): array {
    $transportation=$response['transportationId']??null;
    $draft=$response['draftId']??null;
    if (!integration_kontur_uuid($transportation) || !integration_kontur_uuid($draft)
        || strcasecmp((string)($response['draftAction']??''),'SavedDraft')!==0) {
        throw new IntegrationServiceError('response','Контур.Логистика не подтвердила сохранение черновика.',200);
    }
    return ['transportation'=>strtolower($transportation),'draft'=>strtolower($draft)];
}

function workspace_trip_etrn_kontur_title_matches(string $archive,string $filename): bool {
    $path=tempnam(private_dir(),'.etrn-title-');
    if ($path===false) throw new IntegrationServiceError('storage','Не удалось прочитать архив черновика.');
    try {
        if (file_put_contents($path,$archive)!==strlen($archive)) {
            throw new IntegrationServiceError('storage','Не удалось прочитать архив черновика.');
        }
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::RDONLY)!==true) return false;
        try {
            $xml=$zip->getFromName($filename,1048576,ZipArchive::FL_NODIR);
            if ($xml===false) return false;
            $document=new DOMDocument();
            return $document->loadXML($xml,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && $document->doctype===null
                && $document->documentElement->getAttribute('ИдФайл')===substr($filename,0,-4);
        } finally {
            $zip->close();
        }
    } finally {
        unlink($path);
    }
}

function workspace_trip_etrn_kontur_recover(callable $request,string $box,array $attempt): ?array {
    $started=new DateTimeImmutable($attempt['at']);
    $start=$started->modify('-1 minute')->format('Y-m-d\TH:i:s');
    $end=$started->modify('+3 minutes')->format('Y-m-d\TH:i:s');
    $candidates=wquery("SELECT DISTINCT transportation_id, payload->>'$.details.detailsExtended.draftId' AS draft
        FROM kontur_logistics_events WHERE box_id=? AND happened_at>=? AND happened_at<?
            AND JSON_TYPE(payload->'$.details.detailsExtended.draftId')='STRING'
            AND (payload->>'$.details.detailsExtended.senderBoxId' IS NULL
                OR LOWER(payload->>'$.details.detailsExtended.senderBoxId')=?)
        LIMIT 9",[$box,$start,$end,$box])->fetchAll();
    if (count($candidates)>8) return null;
    $match=null;
    foreach ($candidates as $candidate) {
        $transportation=$candidate['transportation_id'];
        $draft=$candidate['draft'];
        if (!integration_kontur_uuid($transportation) || !integration_kontur_uuid($draft)) continue;
        try {
            $archive=$request('title',['transportation'=>$transportation,'draft'=>$draft]);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus===404 || $error->httpStatus===410) continue;
            throw $error;
        }
        if (!workspace_trip_etrn_kontur_title_matches($archive,$attempt['file'])) continue;
        if ($match!==null) return null;
        $match=['transportation'=>strtolower($transportation),'draft'=>strtolower($draft)];
    }
    return $match;
}

function workspace_trip_etrn_kontur_bind(array $doc,array $input,array $saved): void {
    unset($input['diadocXml'],$input['konturAttempt']);
    $at=gmdate(DATE_ATOM);
    $snapshot=['state'=>'new','updatedAt'=>$at,'sourceAt'=>null,'transportationId'=>$saved['transportation'],
        'initialTitleId'=>$saved['draft'],'titles'=>[['id'=>$saved['draft'],'title'=>'Т1','actor'=>'Грузоотправитель',
            'status'=>'draft','label'=>'Черновик','at'=>$at,'reason'=>'']]];
    workspace_transaction(static function() use ($doc,$input,$saved,$snapshot): void {
        if (workspace_trip_etrn_repeat_archived($doc['box_id'],$saved['transportation'])) {
            throw new ApiError('etrn_repeat_old_document','Контур вернул предыдущую ЭТрН. Проверьте создание нового черновика.',409,
                ['reopened'=>true]);
        }
        wquery("UPDATE trip_etrn_drafts SET phase='linked',document_id=?,title_id=?,transportation_id=?,document_input=?,provider_snapshot=?,revision=revision+1
            WHERE record_id=? AND operation_id=? AND phase='pending'",
            [$saved['transportation'],$saved['draft'],$saved['transportation'],wjson($input),wjson($snapshot),$doc['record_id'],$doc['operation_id']]);
    });
}

function workspace_trip_etrn_kontur_draft_error(string $stage,IntegrationServiceError $error): ApiError {
    $service=in_array($stage,['sender','generate'],true) ? 'Диадок' : 'Контур.Логистика';
    $action=match ($stage) {
        'sender'=>'проверить отправителя в Диадоке',
        'generate'=>'сформировать Т1 в Диадоке',
        'save'=>'сохранить черновик Т1 в Контур.Логистике',
        default=>'проверить организацию в Контур.Логистике',
    };
    $status=$error->httpStatus;
    $rejected=in_array($status,[400,422],true) && in_array($stage,['generate','save'],true);
    $message=match (true) {
        in_array($error->kind,['configuration','disabled'],true)=>"Попросите администратора проверить подключение к сервису «$service».",
        in_array($status,[401,403],true) || $status===null && $error->kind==='credentials'=>
            "Не удалось $action. Попросите администратора проверить доступ к сервису «$service».",
        $status===429=>"Сервис «$service» ограничил частоту запросов. Повторите попытку позже.",
        $rejected && $stage==='generate'=>'Диадок не смог сформировать Т1. '.workspace_trip_etrn_kontur_send_error($error),
        $rejected=>'Контур.Логистика не смогла сохранить черновик Т1. '.workspace_trip_etrn_service_problem($error),
        default=>"Не удалось $action. Повторите попытку позже.",
    };
    $details=['reopened'=>true];
    if ($stage==='generate' && workspace_trip_etrn_diadoc_rejected_driver_inn($error)) $details['field']='driverInn';
    return new ApiError('etrn_kontur',$message,$rejected ? 422 : 503,$details);
}

function workspace_trip_etrn_kontur_complete(array $doc,array $table,array $record,
    ?callable $diadocRequest=null,?callable $konturRequest=null): void {
    $input=json_decode($doc['document_input'],true,64,JSON_THROW_ON_ERROR);
    $attempted=isset($input['konturAttempt']);
    $firstAttempt=false;
    $stage='organization';
    if (!$attempted && !workspace_trip_etrn_kontur_enabled()) {
        throw new ApiError('etrn_kontur_disabled','Создание черновиков в Контур.Логистике отключено.',409);
    }
    try {
        if ($konturRequest===null) {
            $integration=integrations_read()[INTEGRATION_KONTUR_PROVIDER];
            $key=$integration['keys']['apiKey']??'';
            if (!$integration['enabled'] || $key==='') {
                throw new IntegrationServiceError('configuration','Подключение Контур.Логистики не настроено.');
            }
            $konturRequest=static function(string $action,array $payload=[]) use ($key): array|string {
                return match($action) {
                    'organization'=>integration_kontur_organization($key),
                    'save'=>integration_kontur_save_waybill_draft($key,$payload['xml'],$payload['filename']),
                    'title'=>integration_http_bytes(INTEGRATION_KONTUR_TITLE,INTEGRATION_KONTUR_URL.'/v1/transportations/'.$payload['transportation']
                        .'/titles/'.$payload['draft'],['x-kontur-apikey: '.$key,'Accept: application/zip'],
                        limit:4194304,timeout:5),
                };
            };
        }
        $identity=workspace_trip_etrn_identity();
        $organization=$konturRequest('organization');
        $box=$identity['box'];
        if (strtolower((string)($organization['diadocBoxId']??''))!==strtolower($box)
            || ($organization['inn']??null)!==$identity['inn'] || $doc['box_id']!==$box) {
            throw new ApiError('etrn_kontur_box','Ключ Контур.Логистики должен принадлежать рабочему ящику ДЛТК.',422);
        }
        if ($attempted) {
            $saved=workspace_trip_etrn_kontur_recover($konturRequest,$box,$input['konturAttempt']);
            if ($saved!==null) {
                workspace_trip_etrn_kontur_bind($doc,$input,$saved);
                return;
            }
            throw new ApiError('etrn_kontur_pending',
                'Контур.Логистика пока не подтвердила сохранение. Проверьте накладную в разделе «На подпись» и повторите проверку.',409);
        }
        $permissions=$organization['permittedOperations']??[];
        if (!is_array($permissions)) throw new IntegrationServiceError('response','Контур.Логистика не подтвердила доступ к организации.',200);
        if ($permissions && !in_array('trn-create',$permissions,true)) {
            throw new ApiError('etrn_kontur_rights','В Контур.Логистике требуется право создавать черновики ЭТрН.',403);
        }
        $diadocRequest??=workspace_trip_etrn_diadoc_transport();
        $senderId=$input['fields']['consignorEdo']??'';
        $stage='sender';
        $sender=$diadocRequest('/GetOrganization',['boxId'=>$box]);
        if (empty($sender['Inn']) || !is_string($sender['FnsParticipantId']??null) || $sender['FnsParticipantId']==='') {
            throw new IntegrationServiceError('response','Диадок не подтвердил отправителя.');
        }
        if ($sender['Inn']!==$identity['inn'] || $senderId==='' || strcasecmp($sender['FnsParticipantId'],$senderId)!==0) {
            throw new ApiError('etrn_kontur_title','ID ЭДО отправителя должен соответствовать рабочему ящику ДЛТК.',422,['field'=>'consignorEdo']);
        }
        $xml=workspace_trip_etrn_diadoc_observers($diadocRequest,$input['diadocXml'],$input['observerParties']??[]);
        $stage='generate';
        $generated=workspace_trip_etrn_diadoc_generate($diadocRequest,$box,$xml,!empty($input['diadocPartial']));
        $submission=workspace_trip_etrn_kontur_submission($generated,$senderId,$identity['inn'],$doc['operation_id']);
        $fresh=workspace_trip_etrn_record($table,(int)$record['id'],true);
        $form=workspace_trip_etrn_view($table,$fresh);
        if ($form['owner']!=='dltk' || !$form['canRetry'] || $form['sourceRevision']!==$input['sourceRevision']) {
            throw new ApiError('etrn_sources','Данные рейса изменились. Сверьте форму перед созданием.',409,['reviewSources'=>true]);
        }
        $input['konturAttempt']=['file'=>$submission['filename'],'at'=>gmdate(DATE_ATOM)];
        wquery('UPDATE trip_etrn_drafts SET document_input=? WHERE record_id=? AND operation_id=? AND phase=\'pending\'',
            [wjson($input),$doc['record_id'],$doc['operation_id']]);
        $attempted=$firstAttempt=true;
        $stage='save';
        $saved=workspace_trip_etrn_kontur_parse_saved($konturRequest('save',$submission));
        workspace_trip_etrn_kontur_bind($doc,$input,$saved);
    } catch (IntegrationServiceError $error) {
        if (!$attempted || ($firstAttempt && in_array($error->httpStatus,[400,401,403,429],true))) {
            workspace_trip_etrn_diadoc_return_to_local($doc,$input);
            throw workspace_trip_etrn_kontur_draft_error($stage,$error);
        }
        throw new ApiError('etrn_kontur_pending',
            'Контур.Логистика ещё не подтвердила сохранение. Проверьте накладную в разделе «На подпись».',503,['reopened'=>true]);
    } catch (ApiError $error) {
        if (!$attempted && $error->publicCode!=='etrn_repeat_old_document') {
            workspace_trip_etrn_diadoc_return_to_local($doc,$input);
            throw new ApiError($error->publicCode,$error->publicMessage,$error->httpStatus,$error->details+['reopened'=>true]);
        }
        throw $error;
    }
}
