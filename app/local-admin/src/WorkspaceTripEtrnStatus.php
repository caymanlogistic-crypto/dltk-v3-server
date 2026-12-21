<?php
declare(strict_types=1);

const WORKSPACE_ETRN_RELEASE_LABEL='Выпустить ЭТрН';

function workspace_trip_etrn_cell_label(array $stage,bool $canOpen,bool $cancelled): string {
    if ($stage['label']!=='') return $stage['label'];
    if ($cancelled) return 'Рейс отменён';
    return $canOpen ? WORKSPACE_ETRN_RELEASE_LABEL : 'Т1 не создан';
}

function workspace_trip_etrn_cell_status(string $label,array $entries,bool $external=false): array {
    $entry=$entries[vitrine_catalog_key($label)]??null;
    if (!$entry && $label===WORKSPACE_ETRN_RELEASE_LABEL) {
        $entry=$entries[vitrine_catalog_key('СЭТ (сделать ЭТРН)')]??null;
    }
    $stageName=$label;
    if (preg_match('/^(.*) · (Т[1-7])$/uD',$label,$parts)) {
        $stageName=$parts[1];
        if (!$entry) {
            $entry=$entries[vitrine_catalog_key($stageName)]??null;
            if ($entry) $entry['name'].=' · '.$parts[2];
        }
    }
    $equivalent=match ($stageName) {
        'Черновик ДЛТК','Локальный черновик','Создан черновик в Контур.Логистике','Создан черновик в Диадоке'=>'draft',
        'Ожидает подтверждения'=>'sending',
        'Передано перевозчику','Ждём перевозчика'=>'sent',
        'Завершена'=>'accepted',
        'Отказ в приёме','Отказ в приёмке','Ошибка подписи'=>'rejected',
        default=>null,
    };
    $fill=$external ? workspace_directory_color('Серый') : (workspace_ezz_status_color($equivalent)??(string)($entry['color']??''));
    return ['label'=>$label===WORKSPACE_ETRN_RELEASE_LABEL ? $label : ($entry['name']??$label),
        'fill'=>preg_match('/^#[0-9a-f]{6}$/iD',$fill) ? $fill : ''];
}

function workspace_trip_etrn_status(array $snapshot): array {
    $state=$snapshot['state']??'';
    $titles=$snapshot['titles']??[];
    $stage=match ($state) {
        'new', 'r-wait-storekeeper', 'r-wait-consignor-sign'=>['Черновик ДЛТК · Т1','Т1','ДЛТК'],
        'wait-mintrans-api', 'r-consignor-signed'=>['На проверке · Т1','Т1','ГИС ЭПД'],
        'r-wait-driver-approve'=>['Ждём водителя · Т2','Т2','Водитель'],
        'r-wait-carrier-sign'=>['Ждём перевозчика · Т2','Т2','Перевозчик'],
        'r-carrier-signed'=>['На проверке · Т2','Т2','ГИС ЭПД'],
        'r-rejected'=>['Отказ в приёме · Т2','Т2','Перевозчик'],
        'on-the-way', 'd-wait-storekeeper', 'd-wait-consignee-sign', 'pd-wait-storekeeper', 'pd-wait-consignee-sign'
            =>['Ждём получателя · Т3','Т3','Грузополучатель'],
        'd-consingee-singed', 'pd-consingee-singed'=>['На проверке · Т3','Т3','ГИС ЭПД'],
        'd-wait-driver-approve', 'pd-wait-driver-approve'=>['Ждём водителя · Т4','Т4','Водитель'],
        'd-wait-carrier-sign', 'pd-wait-carrier-sign'=>['Ждём перевозчика · Т4','Т4','Перевозчик'],
        'd-carrier-signed', 'pd-carrier-signed'=>['На проверке · Т4','Т4','ГИС ЭПД'],
        'pd-wait-carrier-readdress-sign', 'pd-on-the-way'=>['Переадресовка · Т7','Т7','Перевозчик'],
        'completed'=>['Завершена','Т4','Перевозчик'],
        'revoked'=>['Аннулирована','',''],
        'draft-deleted'=>['Черновик удалён в Контур.Логистике','',''],
        default=>['Статус уточняется','',''],
    };
    $draftOnly=$stage[1]==='Т1' && in_array($state,['new','r-wait-storekeeper','r-wait-consignor-sign'],true);
    $latest=$titles ? $titles[array_key_last($titles)] : [];
    if ($draftOnly && array_filter($titles,static fn(array $t): bool=>$t['title']==='Т1' && $t['status']==='sent')) {
        $stage=['На проверке · Т1','Т1','ГИС ЭПД'];
        $draftOnly=false;
    }
    if (($latest['status']??'')==='signature-error') {
        $stage=['Ошибка подписи · '.$latest['title'],$latest['title'],$latest['actor']];
        $draftOnly=false;
    } elseif (str_starts_with($state,'pd-') && !in_array($state,['pd-wait-carrier-readdress-sign','pd-on-the-way'],true)) {
        if (($snapshot['acceptance']??'')==='rejected') $stage=['Отказ в приёмке · Т3','Т3','Грузополучатель'];
        if (($snapshot['acceptance']??'')==='partial') $stage=['Частичная приёмка · Т3','Т3','Грузополучатель'];
    }
    return ['label'=>$stage[0],'title'=>$stage[1],'actor'=>$stage[2],'draft'=>$draftOnly,
        'history'=>$titles,'updatedAt'=>$snapshot['updatedAt']??null,'unconfirmed'=>!empty($snapshot['unconfirmed'])];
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
        $initial=array_filter($titles,static fn(array $title): bool=>
            strcasecmp((string)($title['type']??''),'consignorReceptionTitle')===0
            && strcasecmp((string)($title['status']??''),'signed')===0);
    }
    $uid=$info['mintransStatus']['id']??null;
    if (($info['id']??null)!==$link['transportation_id'] || $link['document_id']!==$link['transportation_id']
        || !$initial || ($link['etrn_uid']!==null && (!is_string($uid) || strcasecmp($link['etrn_uid'],$uid)!==0))) return null;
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
        $event=['title'=>$title,'actor'=>$actor,'status'=>$status,'label'=>$label,'at'=>$item['createdAt']??null,
            'reason'=>'','id'=>workspace_trip_etrn_uuid($item['id']??null) ? $item['id'] : null];
        if ($status==='signature-error' && is_string($item['signingOperationInfo']['result']??null)) {
            $event['reason']=$item['signingOperationInfo']['result'];
        }
        if (in_array('superadmin',workspace_current_role_codes(),true)) {
            $event['href']=app_url_path('/kontur-data?tab=etrn&id='.(int)$record['id']);
        }
        $history[]=$event;
    }
    usort($history,static fn(array $a,array $b): int=>(strtotime($a['at']??'')?:0)<=>(strtotime($b['at']??'')?:0));
    if ($acceptance!==null) {
        $recipientTitles=array_keys(array_filter($history,static fn(array $entry): bool=>$entry['title']==='Т3' && $entry['status']==='sent'));
        if ($recipientTitles) {
            $history[end($recipientTitles)]['label']=$acceptance==='partial' ? 'Частичная приёмка' : 'Отказ в приёмке';
        }
    }
    return ['state'=>$state,'titles'=>$history,'acceptance'=>$acceptance,'updatedAt'=>utc_iso($record['source_modified'])];
}

function workspace_trip_etrn_operation_id(): string {
    $hex=bin2hex(random_bytes(16));
    return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20);
}
