<?php
declare(strict_types=1);

require_once __DIR__.'/IntegrationDiadoc.php';

function workspace_trip_etrn_diadoc_enabled(): bool {
    return !workspace_trip_etrn_identity()['demo'] && (runtime_config()['TRIP_ETRN_DIADOC_ENABLED']??'')==='1';
}

function workspace_trip_etrn_diadoc_guid(mixed $id): ?string {
    $hex=integration_diadoc_id($id);
    if ($hex===null) return null;
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function workspace_trip_etrn_diadoc_is_linked(?array $doc): bool {
    return ($doc['phase']??null)==='linked'
        && workspace_trip_etrn_diadoc_guid($doc['diadoc_box_id']??null)!==null
        && workspace_trip_etrn_diadoc_guid($doc['diadoc_message_id']??null)!==null
        && workspace_trip_etrn_diadoc_guid($doc['diadoc_entity_id']??null)!==null;
}

function workspace_trip_etrn_diadoc_box(array $organizations,string $inn,string $configured=''): string {
    $expected=workspace_trip_etrn_diadoc_guid($configured);
    $boxes=[];
    foreach ($organizations as $organization) {
        if (($organization['Inn']??null)!==$inn || ($organization['IsTest']??false) || ($organization['IsRoaming']??false)) continue;
        foreach ($organization['Boxes']??[] as $box) {
            $id=workspace_trip_etrn_diadoc_guid($box['BoxIdGuid']??$box['BoxId']??null);
            if ($id!==null && ($configured==='' || $id===$expected)) $boxes[$id]=true;
        }
    }
    if (count($boxes)!==1) throw new ApiError('etrn_box','Укажите однозначный основной ящик Диадока для ИНН ДЛТК.',422);
    return array_key_first($boxes);
}

function workspace_trip_etrn_diadoc_request(string $access,string $path,array $params=[],?string $body=null,bool $xml=false): array|string {
    $url=INTEGRATION_DIADOC_API.$path.($params ? '?'.http_build_query($params,'','&',PHP_QUERY_RFC3986) : '');
    $headers=['Authorization: Bearer '.$access,'Accept: '.($xml ? 'application/xml' : 'application/json')];
    if ($body!==null) $headers[]='Content-Type: '.($xml ? 'application/xml' : 'application/json').'; charset=utf-8';
    $result=integration_diadoc_http($url,$headers,$body,4194304);
    if ($xml || $path==='/RecycleDraft') return $result;
    return integration_diadoc_json($result);
}

function workspace_trip_etrn_diadoc_attachment(array $message,string $box,?string $expectedMessage=null,?string $expectedEntity=null,
    ?string $expectedOperation=null): ?array {
    $messageId=workspace_trip_etrn_diadoc_guid($message['MessageId']??null);
    if (!$messageId || workspace_trip_etrn_diadoc_guid($message['FromBoxId']??null)!==$box
        || ($expectedMessage!==null && $expectedMessage!==$messageId)
        || !in_array($message['MessageType']??(!empty($message['IsDraft']) ? 'Draft' : null),['Draft',2],true)
        || !empty($message['DraftIsTransformedToMessageIdList'])) return null;
    $titles=[];
    foreach ($message['Entities']??[] as $entity) {
        if (in_array($entity['EntityType']??null,['Signature',2],true)) return null;
        $document=$entity['DocumentInfo']??[];
        $type=$document['TypeNamedId']??$document['DocumentType']??'';
        if ($type==='') continue;
        if ($type!=='LogisticsWaybill' || ($document['Function']??null)!=='reception'
            || ($document['Version']??null)!=='kl_trn_mt_05_01') return null;
        if (isset($document['SenderSignatureStatus'])
            && !in_array($document['SenderSignatureStatus'],['WaitingForSenderSignature',1],true)) return null;
        $entityId=workspace_trip_etrn_diadoc_guid($entity['EntityId']??null);
        if (!$entityId || ($expectedEntity!==null && $entityId!==$expectedEntity)
            || ($expectedOperation!==null && ($document['CustomDocumentId']??null)!==$expectedOperation)) return null;
        $titles[]=$entityId;
    }
    return count($titles)===1 ? ['message'=>$messageId,'entity'=>$titles[0],
        'removed'=>!empty($message['DraftIsRecycled']) || !empty($message['IsDeleted'])] : null;
}

function workspace_trip_etrn_diadoc_post_body(string $box,string $content,string $operation,bool $partial=false): array {
    return ['FromBoxId'=>$box,'IsDraft'=>true,'StrictDraftValidation'=>!$partial,'DocumentAttachments'=>[[
        'TypeNamedId'=>'LogisticsWaybill','Function'=>'reception','Version'=>'kl_trn_mt_05_01',
        'SignedContent'=>['Content'=>$content],'CustomDocumentId'=>$operation,
    ]]];
}

function workspace_trip_etrn_diadoc_find_prior(callable $request,array $doc,array $input): ?array {
    $box=$doc['diadoc_box_id'];
    $params=['boxId'=>$box,'messageType'=>'Draft','typeNamedId'=>'LogisticsWaybill','limit'=>40,
        'timestampFromTicks'=>$input['diadocAttemptTicks']];
    $matches=[];
    for ($page=0;$page<3;$page++) {
        $events=$request('/V8/GetNewEvents',$params)['Events']??[];
        foreach ($events as $event) {
            $eventMessage=$event['Message']??[];
            $id=workspace_trip_etrn_diadoc_guid($eventMessage['MessageId']??null);
            if (!$id || isset($matches[$id])) continue;
            foreach ($eventMessage['Entities']??[] as $item) {
                if (($item['DocumentInfo']['CustomDocumentId']??null)!==$doc['operation_id']) continue;
                $entity=workspace_trip_etrn_diadoc_guid($item['EntityId']??null);
                if (!$entity) continue;
                $message=$request('/V6/GetMessage',['boxId'=>$box,'messageId'=>$id]);
                $link=workspace_trip_etrn_diadoc_attachment($message,$box,$id,$entity,$doc['operation_id']);
                if ($link && !$link['removed']) $matches[$id]=$link;
            }
        }
        if (count($events)<$params['limit']) return count($matches)===1 ? reset($matches) : null;
        $next=$events[array_key_last($events)]['IndexKey']??null;
        if (!$next || $next===($params['afterIndexKey']??null)) return null;
        $params['afterIndexKey']=$next;
    }
    return null;
}

function workspace_trip_etrn_diadoc_bind(array $doc,array $input,array $link): void {
    unset($input['diadocContent'],$input['diadocXml']);
    workspace_transaction(static function() use ($doc,$input,$link): void {
        wquery("UPDATE trip_etrn_drafts SET phase='linked',diadoc_message_id=?,diadoc_entity_id=?,document_input=?,revision=revision+1
            WHERE record_id=? AND operation_id=? AND phase='pending'",[$link['message'],$link['entity'],wjson($input),$doc['record_id'],$doc['operation_id']]);
    });
}

function workspace_trip_etrn_observer_operator(array $observer): string {
    $operator=$observer['operatorCode']??'';
    if ($operator!=='' || empty($observer['operator'])) return $operator;
    return strtoupper((string)array_search($observer['operator'],workspace_edo_operator_names(),true));
}

function workspace_trip_etrn_diadoc_observer_id(array $organizations,string $inn,string $kpp,string $operator,string $participantId='',
    ?string &$reason=null): string {
    $candidates=[];
    $matched=$inactive=$active=false;
    foreach ($organizations as $org) {
        if (($org['Inn']??null)!==$inn || ($kpp!=='' && ($org['Kpp']??null)!==$kpp)) continue;
        $matched=true;
        $id=$org['FnsParticipantId']??'';
        if (!workspace_trip_etrn_participant_id_valid($id,$operator) || strlen($id)>46
            || ($participantId!=='' && strcasecmp($id,$participantId)!==0)) continue;
        if (($org['IsActive']??true)!==true || ($org['IsTest']??false)!==false) {
            $inactive=true;
            continue;
        }
        $active=true;
        foreach ($org['Boxes']??[] as $box) {
            $boxId=workspace_trip_etrn_diadoc_guid($box['BoxIdGuid']??$box['BoxId']??null);
            if ($boxId!==null) $candidates[$boxId.':'.strtoupper($id)]=$id;
        }
    }
    $reason=match (true) {
        count($candidates)===1=>'',
        count($candidates)>1=>'ambiguous',
        !$matched=>'missing',
        $active=>'box',
        $inactive=>'inactive',
        default=>'identity',
    };
    return $reason==='' ? reset($candidates) : '';
}

function workspace_trip_etrn_observer_kpp_hint(callable $request,string $inn,string $kpp,string $participantId,string $operator,
    string $name): string {
    if (!preg_match('/^[0-9]{9}$/D',$kpp) || strlen($participantId)>46
        || !workspace_trip_etrn_participant_id_valid($participantId,$operator)) return '';
    try {
        $organization=$request('/GetOrganization',['fnsParticipantId'=>$participantId]);
    } catch (IntegrationServiceError $error) {
        if ($error->httpStatus===404) return '';
        throw $error;
    }
    $actual=$organization['Kpp']??'';
    if (($organization['Inn']??null)!==$inn || !is_string($organization['FnsParticipantId']??null)
        || strcasecmp($organization['FnsParticipantId'],$participantId)!==0 || ($organization['IsActive']??null)!==true
        || ($organization['IsTest']??false)!==false || !is_string($actual) || !preg_match('/^[0-9]{9}$/D',$actual)
        || $actual===$kpp) return '';
    return "Проверьте КПП $name. В справочнике «Контрагенты ЭДО» указан $kpp, в Диадоке — $actual. Сверьте подразделение и исправьте карточку.";
}

function workspace_trip_etrn_observer_recipient(callable $request,array $observer): string {
    $label=trim($observer['label']??'');
    $name='наблюдателя'.($label!=='' ? ' «'.$label.'»' : '');
    if (!empty($observer['unavailable'])) {
        throw new ApiError('etrn_observer',"Проверьте доступность карточки $name в справочнике «Контрагенты ЭДО».",422);
    }
    $inn=$observer['inn']??'';
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn)) {
        throw new ApiError('etrn_observer',"Укажите корректный ИНН $name в справочнике «Контрагенты ЭДО».",422);
    }
    $kpp=$observer['kpp']??'';
    $operator=workspace_trip_etrn_observer_operator($observer);
    $participantId=$observer['participantId']??'';
    $tax="ИНН $inn".($kpp==='' ? '' : " и КПП $kpp");
    try {
        $response=$request('/GetOrganizationsByInnKpp',['inn'=>$inn]+($kpp==='' ? [] : ['kpp'=>$kpp]));
        $organizations=$response['Organizations']??null;
        if (!is_array($organizations) || !array_is_list($organizations)) {
            throw new IntegrationServiceError('response','Диадок не вернул список организаций.');
        }
        $id=workspace_trip_etrn_diadoc_observer_id($organizations,$inn,$kpp,$operator,$participantId,$reason);
        if ($id!=='') return $id;
        if ($reason==='missing') {
            $hint=workspace_trip_etrn_observer_kpp_hint($request,$inn,$kpp,$participantId,$operator,$name);
            if ($hint!=='') throw new ApiError('etrn_observer',$hint,422);
        }
    } catch (IntegrationServiceError $error) {
        $next=match ($error->httpStatus) {
            401,403=>'Попросите администратора проверить доступ к Диадоку.',
            429=>'Диадок ограничил частоту запросов. Повторите проверку позже.',
            default=>'Повторите проверку позже.',
        };
        throw new ApiError('etrn_observer',"Не удалось проверить $name в Диадоке. $next",503);
    }
    $message=match ($reason) {
        'missing'=>"Диадок не нашёл $name по $tax. Проверьте реквизиты в справочнике «Контрагенты ЭДО».",
        'ambiguous'=>"В Диадоке несколько подходящих ящиков для $name. Сверьте КПП и ID ЭДО в справочнике «Контрагенты ЭДО».",
        'inactive'=>"Диадок вернул для $name только неактивные или тестовые организации. Проверьте рабочий ID ЭДО.",
        'box'=>"Диадок не подтвердил ящик $name. Уточните у контрагента ID ЭДО действующего ящика.",
        default=>"По $tax Диадок не подтвердил оператора или ID ЭДО $name. Сверьте их в справочнике «Контрагенты ЭДО».",
    };
    throw new ApiError('etrn_observer',$message,422);
}

function workspace_trip_etrn_diadoc_observers(callable $request,string $xml,array $observers): string {
    if (!$observers) return $xml;
    $dom=new DOMDocument();
    if (!$dom->loadXML($xml,LIBXML_NONET)) throw new ApiError('etrn_xml','Проверьте реквизиты Т1.',422);
    $title=$dom->documentElement;
    $list=$dom->createElement('OtherRecipientIds');
    $title->insertBefore($list,$title->firstChild);
    $recipients=[];
    foreach ($observers as $observer) {
        $id=workspace_trip_etrn_observer_recipient($request,$observer);
        $recipients[strtoupper($id)]=$id;
    }
    foreach ($recipients as $id) workspace_trip_etrn_xml_node($list,'OtherRecipientId',[],$id);
    return $dom->saveXML();
}

function workspace_trip_etrn_diadoc_transport(): callable {
    return static function(string $path,array $params=[],?string $body=null,bool $xml=false): array|string {
        static $access=null;
        $access??=integration_diadoc_access(true);
        try {
            return workspace_trip_etrn_diadoc_request($access,$path,$params,$body,$xml);
        } catch (IntegrationServiceError $error) {
            if ($error->httpStatus!==401) throw $error;
            $access=integration_diadoc_access(true,refresh:true);
            return workspace_trip_etrn_diadoc_request($access,$path,$params,$body,$xml);
        }
    };
}

function workspace_trip_etrn_diadoc_rejected_driver_inn(IntegrationServiceError $error): bool {
    if (!in_array($error->httpStatus,[400,422],true) || $error->validationBody===null) return false;
    $decoded=json_decode($error->validationBody,true,16);
    $message=is_array($decoded) ? ($decoded['Message']??$decoded['message']??'') : $error->validationBody;
    return is_string($message) && preg_match('~/(?:СвВодит|DriverInfo)(?:\[\d+\])?/@(?:ИННФЛ|Inn)\b~u',$message)===1;
}

function workspace_trip_etrn_diadoc_generate(callable $request,string $box,string $xml,bool $partial): string {
    // A pending draft can contain XML built before the local validation was introduced.
    $document=new DOMDocument();
    if ($xml==='' || !@$document->loadXML($xml,LIBXML_NONET)) {
        throw new ApiError('etrn_xml','ЛК не смог прочитать реквизиты Т1. Откройте форму и подготовьте Т1 заново.',422);
    }
    $xpath=new DOMXPath($document);
    foreach ($xpath->query('/LogisticsWaybillConsignorTitle/WaybillInfo/Drivers/DriverInfo/@Inn') as $inn) {
        workspace_trip_etrn_diadoc_validate('driverInn',$inn->nodeValue);
    }
    $parameters=['boxId'=>$box,'documentTypeNamedId'=>'LogisticsWaybill','documentFunction'=>'reception',
        'documentVersion'=>'kl_trn_mt_05_01','titleIndex'=>0];
    if ($partial) $parameters['disableValidation']='true';
    $generated=$request('/GenerateTitleXml',$parameters,$xml,true);
    if (!is_string($generated) || trim($generated)==='') throw new IntegrationServiceError('response','Диадок не вернул XML Т1.');
    return $generated;
}

function workspace_trip_etrn_diadoc_complete(array $doc,array $form,array $table,array $record,?callable $request=null,
    bool $allowCreation=true): void {
    $input=json_decode($doc['document_input'],true,64,JSON_THROW_ON_ERROR);
    $discard=$doc['phase']==='linked';
    $partial=!empty($input['diadocPartial']);
    $attempted=!empty($input['diadocContent']);
    $firstPost=false;
    $generating=false;
    $request??=workspace_trip_etrn_diadoc_transport();
    try {
        if ($discard) {
            $box=$doc['diadoc_box_id'];
            $message=$doc['diadoc_message_id'];
            $entity=$doc['diadoc_entity_id'];
            $params=['boxId'=>$box,'messageId'=>$message];
            $state=workspace_trip_etrn_diadoc_attachment($request('/V6/GetMessage',$params),$box,$message,$entity);
            if (!$state) throw new ApiError('etrn_diadoc_state','Черновик изменился в Диадоке. Сверьте его состояние в ящике ДЛТК.',409);
            if (!$state['removed']) {
                try {
                    $request('/RecycleDraft',['boxId'=>$box,'draftId'=>$message],'');
                } catch (IntegrationServiceError $error) {
                    if ($error->httpStatus!==409) throw $error;
                }
                $state=workspace_trip_etrn_diadoc_attachment($request('/V6/GetMessage',$params),$box,$message,$entity);
            }
            if (!$state || !$state['removed']) throw new ApiError('etrn_diadoc_pending','Удаление ещё не подтверждено Диадоком. Повторите проверку.',409);
            workspace_transaction(static function() use ($table,$record,$doc): void {
                workspace_trip_etrn_discard($table,$record,$doc);
            });
            return;
        }
        if (!$allowCreation || !workspace_trip_etrn_diadoc_enabled()) {
            if ($attempted && ($link=workspace_trip_etrn_diadoc_find_prior($request,$doc,$input))) {
                workspace_trip_etrn_diadoc_bind($doc,$input,$link);
                return;
            }
            throw new ApiError('etrn_diadoc_disabled','Создание черновиков в Диадоке отключено.',409);
        }
        if (($input['sourceRevision']??null)!==$form['sourceRevision']) {
            if (!$attempted) {
                throw new ApiError('etrn_sources','Данные рейса изменились. Сверьте форму перед созданием.',409,['reviewSources'=>true]);
            }
            if ($link=workspace_trip_etrn_diadoc_find_prior($request,$doc,$input)) {
                workspace_trip_etrn_diadoc_bind($doc,$input,$link);
                return;
            }
            throw new ApiError('etrn_sources','Данные рейса изменились после запроса в Диадок. Проверьте прежний черновик в ящике ДЛТК.',409);
        }
        $box=$doc['diadoc_box_id'] ?: workspace_trip_etrn_diadoc_box($request('/GetMyOrganizations')['Organizations']??[],
            workspace_trip_etrn_identity()['inn'],runtime_config()['TRIP_ETRN_DIADOC_BOX_ID']??'');
        if (!$attempted) {
            $xml=workspace_trip_etrn_diadoc_observers($request,$input['diadocXml'],$input['observerParties']??[]);
            $generating=true;
            $generated=workspace_trip_etrn_diadoc_generate($request,$box,$xml,$partial);
            $generating=false;
            $fresh=workspace_trip_etrn_record($table,(int)$record['id'],true);
            $current=workspace_trip_etrn_view($table,$fresh);
            if ($current['owner']!=='dltk' || !$current['canRetry'] || $current['sourceRevision']!==$input['sourceRevision']) {
                throw new ApiError('etrn_sources','Данные рейса изменились. Сверьте форму перед созданием.',409,['reviewSources'=>true]);
            }
            $input['diadocContent']=base64_encode($generated);
            $input['diadocAttemptTicks']=621355968000000000+(time()-60)*10000000;
            wquery('UPDATE trip_etrn_drafts SET diadoc_box_id=?,document_input=? WHERE record_id=? AND operation_id=?',
                [$box,wjson($input),$doc['record_id'],$doc['operation_id']]);
            $attempted=true;
            $firstPost=true;
        }
        $message=$request('/V3/PostMessage',['operationId'=>$doc['operation_id']],
            wjson(workspace_trip_etrn_diadoc_post_body($box,$input['diadocContent'],$doc['operation_id'],$partial)));
        $link=workspace_trip_etrn_diadoc_attachment($message,$box);
        if (!$link || $link['removed']) throw new ApiError('etrn_diadoc_state','Диадок не подтвердил неподписанный черновик Т1.',409);
        workspace_trip_etrn_diadoc_bind($doc,$input,$link);
    } catch (IntegrationServiceError $error) {
        if (!$discard && (!$attempted || $firstPost && $error->httpStatus===400)) {
            workspace_trip_etrn_diadoc_return_to_local($doc,$input);
            $rejected=($error->httpStatus===400 && $firstPost) || ($generating && in_array($error->httpStatus,[400,422],true));
            $message=match (true) {
                $rejected=>'Диадок не смог подготовить Т1. '.workspace_trip_etrn_kontur_send_error($error),
                in_array($error->httpStatus,[401,403],true)=>'Попросите администратора проверить доступ к Диадоку.',
                $error->httpStatus===429=>'Диадок ограничил частоту запросов. Повторите попытку позже.',
                default=>'Не удалось подготовить Т1 в Диадоке. Повторите попытку позже.',
            };
            $details=['reopened'=>true];
            if ($rejected && workspace_trip_etrn_diadoc_rejected_driver_inn($error)) $details['field']='driverInn';
            throw new ApiError('etrn_diadoc_fields',$message,$rejected ? 422 : 503,$details);
        }
        throw new ApiError('etrn_diadoc_pending','Диадок не подтвердил операцию. Проверьте состояние черновика повторно.',503,
            ['reopened'=>!$discard]);
    } catch (ApiError $error) {
        if (!$discard && !$attempted) {
            workspace_trip_etrn_diadoc_return_to_local($doc,$input);
            throw new ApiError($error->publicCode,$error->publicMessage,$error->httpStatus,$error->details+['reopened'=>true]);
        }
        throw $error;
    }
}

function workspace_trip_etrn_diadoc_return_to_local(array $doc,array $input): void {
    if (isset($doc['beforeSigning'])) {
        // Restore only the original preparation. Never change a linked or uncertain delivery.
        $previous=$doc['beforeSigning'];
        wquery("UPDATE trip_etrn_drafts SET phase=?,fields=?,document_input=?,actor_id=?,operation_id=?,revision=revision+1
            WHERE record_id=? AND operation_id=? AND phase='pending' AND document_id IS NULL",
            [$previous['phase']??'discarded',$previous['fields']??'{}',$previous['document_input']??null,
             $previous['actor_id']??$doc['actor_id'],workspace_trip_etrn_operation_id(),$doc['record_id'],$doc['operation_id']]);
        return;
    }
    unset($input['diadocContent'],$input['diadocXml'],$input['konturAttempt']);
    wquery("UPDATE trip_etrn_drafts SET phase='local',diadoc_box_id=NULL,operation_id=?,document_input=?,revision=revision+1
        WHERE record_id=? AND operation_id=?", [workspace_trip_etrn_operation_id(),wjson($input),$doc['record_id'],$doc['operation_id']]);
}
