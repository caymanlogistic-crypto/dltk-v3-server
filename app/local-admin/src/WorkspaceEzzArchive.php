<?php
declare(strict_types=1);

function workspace_ezz_archive_sources(): array {
    return workspace_client_catalog_metadata('ezz_verified_archive_v1');
}

function workspace_ezz_archived_trips(array $ids): array {
    return array_intersect_key(workspace_ezz_archive_sources()['trips']??[],array_fill_keys($ids,true));
}

function workspace_ezz_require_unissued(int $id): void {
    if (isset(workspace_ezz_archived_trips([$id])[$id])) {
        throw new ApiError('ezz_archived','На этот рейс уже оформлена ЭЗЗ. Откройте её статус для сведений об архивной заявке.',409);
    }
}

function workspace_ezz_archive_guid(mixed $value): ?string {
    if (!is_string($value)) return null;
    $value=strtolower(str_replace('-','',explode('@',$value,2)[0]));
    if (!preg_match('/^[0-9a-f]{32}$/D',$value)) return null;
    return implode('-', [substr($value,0,8),substr($value,8,4),substr($value,12,4),substr($value,16,4),substr($value,20)]);
}

function workspace_ezz_archive_carrier(int $carrierId,array $data): array {
    $source=workspace_ezz_archive_sources()['carriers'][$carrierId]??null;
    if (!$source || ($source['inn']??null)!==$data['carrierInn'] || ($source['senderInn']??null)!==$data['shipperInn']) return [];
    $document=wquery("SELECT d.box_id,d.message_id,d.payload FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.id=? AND d.document_type='LogisticsOrderRequest' AND d.document_direction='Outbound' AND m.archive_version IS NOT NULL",
        [$source['documentId']])->fetch();
    if (!$document || workspace_ezz_archive_guid($document['message_id'])!==($source['messageId']??null)) return [];
    $payload=json_decode($document['payload'],true,flags:JSON_THROW_ON_ERROR);
    if (!empty($payload['IsDeleted']) || !empty($payload['IsTest']) || !empty($payload['IsDraft'])) return [];
    $verifiedSender=false;
    $recipients=[];
    foreach ($payload['Participants']??[] as $item) {
        $party=$item['Participant']??[];
        $box=workspace_ezz_archive_guid($party['BoxId']??null);
        if (($party['Type']??'')==='Sender' && ($party['IsCurrentBox']??false)===true && $box!==null
            && $box===workspace_ezz_archive_guid($document['box_id'])) $verifiedSender=true;
        if (($party['Type']??'')==='Recipient') $recipients[]=$box;
    }
    if (!$verifiedSender || count($recipients)!==1 || $recipients[0]===null || $recipients[0]!==($source['boxId']??null)) return [];
    $fields=['carrierBox'=>$recipients[0]];
    if (!empty($source['legalName'])) $fields['carrierName']=$source['legalName'];
    return $fields;
}

function workspace_ezz_archived_detail(array $trip,array $archive): array {
    $fields=['number'=>$archive['number'],'date'=>$archive['date'],'points'=>[]];
    $local=workspace_ezz_document((int)$trip['id']);
    $history=workspace_ezz_history((int)$trip['id'],(int)($local['revision']??0));
    $history[]=['title'=>'Т1','label'=>'Отправленный титул сохранён в архиве','reason'=>'','observedAt'=>$archive['observedAt']];
    usort($history,static fn(array $a,array $b): int=>strtotime($a['observedAt'])<=>strtotime($b['observedAt']));
    foreach ($history as $index=>&$event) $event['revision']=$index+1;
    unset($event);
    $url=null;
    if (in_array('superadmin',workspace_current_role_codes(),true)) {
        require_once __DIR__.'/WorkspaceDiadocPages.php';
        $original=diadoc_data_record((int)$archive['documentId'],'LogisticsOrderRequest');
        if ($original && $original['archive_version']!==null
            && is_readable(diadoc_archive_path($original['box_id'],$original['message_id'],$original['archive_version']))) {
            $url=app_url_path('/diadoc-data/archive?'.http_build_query(['tab'=>'all','id'=>$archive['documentId']]));
        }
    }
    $changed=(int)$trip['carrier_id']!==($archive['carrierId']??null)
        || trim((string)($trip['values']['H']??''))!==$archive['container']
        || workspace_trip_date_key($trip['values']['F']??null)!==$archive['shipmentDate'];
    return ['recordId'=>(int)$trip['id'],'rowNumber'=>(int)$trip['row_num'],'state'=>'archived',
        'label'=>WORKSPACE_EZZ_STATUS['archived'],'editable'=>false,'revision'=>0,
        'reason'=>$changed ? 'Сверьте архивную заявку с текущими данными рейса' : '',
        'sourceMessage'=>$url ? '' : 'Оригинал можно запросить у администратора ЭДО.',
        'planDate'=>$archive['shipmentDate'],'container'=>$archive['container'],
        'fields'=>workspace_ezz_field_definitions($fields),'data'=>$fields,'errors'=>(object)[],
        'history'=>$history,'providerUrl'=>$url,'reference'=>null];
}
