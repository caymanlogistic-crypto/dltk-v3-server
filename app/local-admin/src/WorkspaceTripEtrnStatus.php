<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripEtrnStatusCatalog.php';

function workspace_trip_etrn_cell_label(array $stage,bool $canOpen,bool $cancelled,string $owner,bool $canChooseIssuer): string {
    if ($stage['label']!=='') return $stage['label'];
    if ($cancelled) return 'Рейс отменён';
    if (!$canOpen) return 'Т1 не создан';
    return match ($owner) {
        'client'=>'Оформляет клиент',
        'unknown'=>$canChooseIssuer ? 'Выбрать оформителя' : 'Оформитель не определён',
        default=>'Т1 не создан',
    };
}

function workspace_trip_etrn_cell_status(string $label,array $entries,array $stage=[]): array {
    return isset($stage['code']) ? workspace_trip_etrn_status_display($stage['code'],$stage['displayTitle']??'',$entries)
        : ['label'=>$label,'fill'=>''];
}

function workspace_trip_etrn_grid_status(array $cell,?array $doc): array {
    if (($doc['phase']??null)!=='external' || $cell['label']==='') return $cell;
    $cell['origin']='Вне ЛК';
    $cell['label']=$cell['origin'].' · '.$cell['label'];
    return $cell;
}

function workspace_trip_etrn_status(array $snapshot): array {
    $state=$snapshot['state']??'';
    $titles=$snapshot['titles']??[];
    $current=$snapshot['currentTitles']??$titles;
    [$code,$title,$actor]=match ($state) {
        'new', 'r-wait-storekeeper', 'r-wait-consignor-sign'=>['draft','Т1','Грузоотправитель'],
        'wait-mintrans-api', 'r-consignor-signed'=>['checking','Т1','ГИС ЭПД'],
        'r-wait-driver-approve'=>['waiting-driver','Т2','Водитель'],
        'r-wait-carrier-sign'=>['waiting-carrier','Т2','Перевозчик'],
        'r-carrier-signed'=>['checking','Т2','ГИС ЭПД'],
        'r-rejected'=>['reception-rejected','Т2','Перевозчик'],
        'on-the-way', 'd-wait-storekeeper', 'd-wait-consignee-sign', 'pd-wait-storekeeper', 'pd-wait-consignee-sign'
            =>['waiting-consignee','Т3','Грузополучатель'],
        'd-consingee-singed', 'pd-consingee-singed'=>['checking','Т3','ГИС ЭПД'],
        'd-wait-driver-approve', 'pd-wait-driver-approve'=>['waiting-driver','Т4','Водитель'],
        'd-wait-carrier-sign', 'pd-wait-carrier-sign'=>['waiting-carrier','Т4','Перевозчик'],
        'd-carrier-signed', 'pd-carrier-signed'=>['checking','Т4','ГИС ЭПД'],
        'pd-wait-carrier-readdress-sign', 'pd-on-the-way'=>['readdressing','Т7','Перевозчик'],
        'completed'=>['completed','Т4','Перевозчик'],
        'revoked'=>['revoked','',''],
        'draft-deleted'=>['draft-deleted','',''],
        default=>['observed','',''],
    };
    $latest=$current ? $current[array_key_last($current)] : [];
    if (!in_array($code,['revoked','draft-deleted'],true)) {
        if (($latest['status']??'')==='signature-error') {
            [$code,$title,$actor]=['signature-error',$latest['title'],$latest['actor']];
        } elseif (($latest['status']??'')==='verifying'
            || $code==='draft' && array_filter($current,static fn(array $t): bool=>$t['title']==='Т1' && $t['status']==='sent')) {
            [$code,$title,$actor]=['checking',$latest['title']??'Т1','ГИС ЭПД'];
        } elseif (str_starts_with($state,'pd-') && ($snapshot['acceptance']??'')==='rejected') {
            [$code,$title,$actor]=['delivery-rejected','Т3','Грузополучатель'];
        } elseif (str_starts_with($state,'pd-') && ($snapshot['acceptance']??'')==='partial') {
            [$code,$title,$actor]=['partial','Т3','Грузополучатель'];
        }
    }
    $displayTitle=$code==='completed' ? '' : $title;
    $label=WORKSPACE_ETRN_STATUS_DEFAULTS[$code][0].($displayTitle!=='' ? ' · '.$displayTitle : '');
    return ['code'=>$code,'label'=>$label,'title'=>$title,'displayTitle'=>$displayTitle,'actor'=>$actor,'draft'=>$code==='draft',
        'history'=>$titles,'updatedAt'=>$snapshot['updatedAt']??null,'unconfirmed'=>!empty($snapshot['unconfirmed'])];
}

function workspace_trip_etrn_event_key(array $event): string {
    $id=$event['id']??$event['entity']??null;
    return $id!==null ? $id.'|'.$event['status']
        : implode('|',[$event['title'],$event['actor'],$event['at']??'',$event['status']]);
}

// The send receipt can identify the submission, while the subsequent docflow identifies the actual T1.
// Only the local, pending signature check can make this transition. The confirmed mirror stays bound to its T1.
function workspace_trip_etrn_submission_history(array $doc,array $saved,array $incoming): ?array {
    $id=$saved['initialTitleId']??null;
    $current=$saved['currentTitles']??[];
    if (($saved['state']??'')!=='r-consignor-signed' || !array_key_exists('sourceAt',$saved)
        || ($saved['transportationId']??null)!==$doc['transportation_id'] || $id!==$doc['title_id']
        || ($incoming['transportationId']??null)!==$doc['transportation_id'] || !workspace_trip_etrn_uuid($incoming['initialTitleId'])
        || !empty($incoming['unconfirmed']) || count($current)!==1 || ($current[0]['title']??null)!=='Т1'
        || ($current[0]['status']??null)!=='verifying' || ($current[0]['id']??null)!==$id) return null;

    $initial=array_values(array_filter($incoming['currentTitles']??$incoming['titles'],static fn(array $t): bool=>$t['title']==='Т1'));
    if (count($initial)!==1 || $initial[0]['id']!==$incoming['initialTitleId']
        || !in_array($initial[0]['status'],['sent','signature-error'],true)) return null;

    // Merge the local stages with the same provider stages only for display.
    // A signature can already be confirmed by the time the send response arrives.
    $draftId=$incoming['initialTitleId'];
    foreach ($incoming['titles'] as $event) {
        if ($event['title']==='Т1' && $event['status']==='draft') $draftId=$event['id']??$draftId;
    }
    $history=$saved['titles']??[];
    foreach ($history as &$event) {
        if ($event['title']!=='Т1' || !in_array($event['status'],['draft','verifying'],true)) continue;
        $event['id']=$event['status']==='draft' ? $draftId : $incoming['initialTitleId'];
        if ($event['status']==='verifying' && isset($initial[0]['at'],$event['at'])
            && new DateTimeImmutable($initial[0]['at'])<new DateTimeImmutable($event['at'])) {
            $event['at']=$initial[0]['at'];
        }
    }
    return $history;
}

function workspace_trip_etrn_confirmed_snapshot(array $snapshot,?array $previous,?array $submission=null): array {
    if (!$previous) return $snapshot;
    if (isset($snapshot['transportationId'],$previous['transportationId'])
        && $snapshot['transportationId']!==$previous['transportationId']) return $previous;
    $incomingAt=array_key_exists('sourceAt',$snapshot) ? $snapshot['sourceAt'] : ($snapshot['updatedAt']??null);
    $previousAt=array_key_exists('sourceAt',$previous) ? $previous['sourceAt'] : ($previous['updatedAt']??null);
    $incomingAt=$incomingAt===null ? null : new DateTimeImmutable($incomingAt);
    $previousAt=$previousAt===null ? null : new DateTimeImmutable($previousAt);
    if ($previousAt && (!$incomingAt || $incomingAt<$previousAt)) return $previous;

    $code=workspace_trip_etrn_status($snapshot)['code'];
    $previousCode=workspace_trip_etrn_status($previous)['code'];
    if ($code==='observed' && $previousCode!=='observed') return array_replace($previous,['unconfirmed'=>true]);
    if ($previousAt && $incomingAt && $incomingAt==$previousAt
        && isset($snapshot['transportationId'],$previous['transportationId'])
        && $code!==$previousCode && $previousCode!=='observed') return $previous;

    $history=$previous['titles']??[];
    if ($previousCode!=='draft' && isset($snapshot['initialTitleId'],$previous['initialTitleId'])
        && $snapshot['initialTitleId']!==$previous['initialTitleId']) {
        $history=$submission ? workspace_trip_etrn_submission_history($submission,$previous,$snapshot) : null;
        if ($history===null) return $previous;
    }

    $snapshot['currentTitles']=$snapshot['currentTitles']??$snapshot['titles']??[];
    $events=[];
    foreach (array_merge($history,$snapshot['titles']??[]) as $event) {
        $key=workspace_trip_etrn_event_key($event);
        // Keep when this stage was first seen, even when the provider later repeats the event.
        $events[$key]=isset($events[$key]) ? array_replace($event,['at'=>$events[$key]['at']??$event['at']??null]) : $event;
    }
    uasort($events,static fn(array $a,array $b): int=>(strtotime($a['at']??'')?:0)<=>(strtotime($b['at']??'')?:0));
    $snapshot['titles']=array_values($events);
    return $snapshot;
}

function workspace_trip_etrn_uuid(mixed $value): bool {
    return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$value)===1;
}

function workspace_trip_etrn_from_kontur(array $detail,array $link,array $record): ?array {
    $info=$detail['transportationInfo']??[];
    $titles=$detail['docflow']['titles']??[];
    $initial=array_values(array_filter($titles,static fn(array $t): bool=>
        strcasecmp((string)($t['type']??''),'consignorReceptionTitle')===0 && ($t['id']??null)===$link['title_id']));
    if (!$initial && !empty($link['konturDraftBound'])) {
        $initial=array_values(array_filter($titles,static fn(array $title): bool=>
            strcasecmp((string)($title['type']??''),'consignorReceptionTitle')===0
            && workspace_trip_etrn_uuid($title['id']??null)
            && in_array(lcfirst($title['status']??''),['signed','signatureVerifying','invalidSignature'],true)));
    }
    $uid=$info['mintransStatus']['id']??null;
    if (($info['id']??null)!==$link['transportation_id'] || $link['document_id']!==$link['transportation_id']
        || count($initial)!==1 || ($link['etrn_uid']!==null && (!is_string($uid) || strcasecmp($link['etrn_uid'],$uid)!==0))) return null;
    $state=match(lcfirst($info['status']??'')) {
        'newTransportation', 'waybillReceptionWaitConsignorConfirmation', 'waybillReceptionWaitConsignorSignature'=>'new',
        'requestingMintransId'=>'wait-mintrans-api',
        'waybillReceptionWaitConsignorSignatureDelivery'=>'r-consignor-signed',
        'waybillReceptionWaitDriverConfirmation'=>'r-wait-driver-approve',
        'waybillReceptionWaitCarrierSignature','carrierWaitingForWaybillReceptionSigned'=>'r-wait-carrier-sign',
        'waybillReceptionWaitCarrierSignatureDelivery'=>'r-carrier-signed',
        'onTheWay'=>'on-the-way',
        'waybillDeliveryWaitConsigneeConfirmation', 'waybillDeliveryWaitConsigneeSignature'=>'d-wait-consignee-sign',
        'waybillDeliveryWaitConsigneeSignatureDelivery'=>'d-consingee-singed',
        'waybillDeliveryWaitDriverConfirmation'=>'d-wait-driver-approve',
        'waybillDeliveryWaitCarrierSignature','carrierWaitingForWaybillDeliverySigned'=>'d-wait-carrier-sign',
        'waybillDeliveryWaitCarrierSignatureDelivery'=>'d-carrier-signed',
        'partialDeliveryWaitCarrierReaddressSign','deliveryRejectedWaitCarrierReaddressSign','waitCarrierReaddressResponse'
            =>'pd-wait-carrier-readdress-sign',
        'transferredToAnotherConsignee'=>'pd-on-the-way',
        'completed'=>'completed',
        'revoked'=>'revoked',
        'waybillReceptionRejected'=>'r-rejected',
        'draftDeleted'=>'draft-deleted',
        default=>'',
    };
    $acceptance=match(lcfirst($info['status']??'')) {
        'partialDeliveryWaitCarrierReaddressSign'=>'partial','deliveryRejectedWaitCarrierReaddressSign'=>'rejected',default=>null,
    };
    $history=[];
    foreach ($titles as $item) {
        [$title,$actor]=match(lcfirst($item['type']??'')) {
            'consignorReceptionTitle'=>['Т1','Грузоотправитель'],
            'carrierReceptionTitle'=>['Т2','Перевозчик'],
            'consigneeDeliveryTitle'=>['Т3','Грузополучатель'],
            'carrierDeliveryTitle'=>['Т4','Перевозчик'],
            'carrierCostTitle'=>['Т5','Перевозчик'],
            'consignorCostTitle'=>['Т6','Грузоотправитель'],
            'carrierReaddressTitle','consignorReaddressTitle'=>['Т7','Переадресовка'],
            'carrierRelayTitle'=>['Т8','Перевозчик'],
            default=>['',''],
        };
        if ($title==='') continue;
        [$status,$label]=match(lcfirst($item['status']??'')) {
            'new'=>['draft','Черновик'], 'signatureVerifying'=>['verifying','Проверка подписи'],
            'signed'=>['sent','Подписан'], 'invalidSignature'=>['signature-error','Ошибка подписи'],
            default=>['unknown','Статус уточняется'],
        };
        $event=['title'=>$title,'actor'=>$actor,'status'=>$status,'label'=>$label,
            'at'=>$item['lastModified']??$item['createdAt']??null,
            'reason'=>'','id'=>workspace_trip_etrn_uuid($item['id']??null) ? $item['id'] : null];
        if ($status==='signature-error' && is_string($item['signingOperationInfo']['result']??null)) {
            $event['reason']=$item['signingOperationInfo']['result'];
        }
        $history[workspace_trip_etrn_event_key($event)]=$event;
    }
    usort($history,static fn(array $a,array $b): int=>(strtotime($a['at']??'')?:0)<=>(strtotime($b['at']??'')?:0));
    if ($acceptance!==null) {
        $recipientTitles=array_keys(array_filter($history,static fn(array $entry): bool=>$entry['title']==='Т3' && $entry['status']==='sent'));
        if ($recipientTitles) {
            $history[end($recipientTitles)]['label']=$acceptance==='partial' ? 'Частичная приёмка' : 'Отказ в приёмке';
        }
    }
    return ['state'=>$state,'titles'=>$history,'acceptance'=>$acceptance,'updatedAt'=>utc_iso($record['source_modified']),
        'transportationId'=>$link['transportation_id'],'initialTitleId'=>$initial[0]['id']];
}

function workspace_trip_etrn_mirror_snapshot(string $id,string $modified,?array $detail,?array $old): ?array {
    $previous=json_decode($old['etrn_status_snapshot']??'null',true,64,JSON_THROW_ON_ERROR);
    if (!$previous && !empty($old['detail'])) {
        $previous=workspace_trip_etrn_mirror_snapshot($id,$old['source_modified'],
            json_decode($old['detail'],true,64,JSON_THROW_ON_ERROR),null);
    }
    if ($detail===null) {
        return $previous ? workspace_trip_etrn_confirmed_snapshot(['state'=>'draft-deleted','titles'=>[],
            'updatedAt'=>utc_iso($modified),'transportationId'=>$id,'initialTitleId'=>$previous['initialTitleId']],$previous) : null;
    }
    $initialId=$previous['initialTitleId']??null;
    if ($initialId===null) {
        $initial=array_values(array_filter($detail['docflow']['titles']??[],static fn(array $title): bool=>
            lcfirst($title['type']??'')==='consignorReceptionTitle' && workspace_trip_etrn_uuid($title['id']??null)));
        if (count($initial)!==1) return null;
        $initialId=$initial[0]['id'];
    }
    $next=workspace_trip_etrn_from_kontur($detail,['transportation_id'=>$id,'document_id'=>$id,
        'title_id'=>$initialId,'etrn_uid'=>null,'konturDraftBound'=>$previous && workspace_trip_etrn_status($previous)['draft']],
        ['source_modified'=>$modified]);
    return $next ? workspace_trip_etrn_confirmed_snapshot($next,$previous)
        : ($previous ? array_replace($previous,['unconfirmed'=>true]) : null);
}

function workspace_trip_etrn_operation_id(): string {
    $hex=bin2hex(random_bytes(16));
    return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20);
}
