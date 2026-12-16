<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceFleetPhones.php';

function workspace_ezz_onec_phone(string $resource,string $inn,string $kpp): string {
    if (!preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$inn) || (strlen($inn)===10 && $kpp==='')) return '';
    $parties=workspace_contract_parties($resource,$inn,$kpp);
    if (count($parties)!==1) return '';
    $phones=[];
    foreach (reset($parties)['КонтактнаяИнформация']??[] as $contact) {
        if (($contact['Тип']??null)!=='Телефон') continue;
        $phone=workspace_fleet_phone_number((string)(($contact['НомерТелефона']??'')?:($contact['Представление']??'')));
        if ($phone!==null) $phones[$phone]=true;
    }
    return count($phones)===1 ? array_key_first($phones) : '';
}

function workspace_ezz_sender(): array {
    $settings=workspace_client_catalog_metadata('ezz_sender');
    $inn=(string)($settings['inn']??'');
    $box=workspace_ezz_archive_guid($settings['boxId']??null);
    $matches=[];
    foreach (wquery('SELECT box_id,payload FROM kontur_logistics_organizations')->fetchAll() as $row) {
        $org=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        $orgBox=workspace_ezz_archive_guid($org['diadocBoxId']??null);
        if ($orgBox===null || $orgBox!==workspace_ezz_archive_guid($row['box_id'])
            || !is_string($org['inn']??null) || !preg_match('/^(?:[0-9]{10}|[0-9]{12})$/D',$org['inn'])
            || ($inn!=='' && $inn!==$org['inn']) || ($box!==null && $box!==$orgBox)) continue;
        $matches[$orgBox]=$org;
    }
    if (count($matches)!==1) return $settings;
    $org=reset($matches);
    $fallback=['legalName'=>trim((string)($org['fullName']??'')),'inn'=>$org['inn'],
        'kpp'=>trim((string)($org['kpp']??'')),
        'boxId'=>array_key_first($matches)];
    if (empty($settings['phone'])) {
        $fallback['phone']=workspace_ezz_onec_phone('organizations',$org['inn'],(string)($org['kpp']??''));
    }
    return array_filter($settings,static fn(mixed $value): bool=>is_string($value) && trim($value)!=='')+$fallback;
}

function workspace_ezz_mirror_title(array $row,string $senderInn,string $senderBox): ?array {
    $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
    $message=workspace_ezz_archive_guid($payload['MessageId']??null);
    if (!empty($payload['IsDeleted']) || !empty($payload['IsTest']) || !empty($payload['IsDraft'])
        || !empty($payload['IsEncryptedContent']) || ($payload['SenderSignatureStatus']??null)!=='SenderSignatureCheckedAndValid'
        || $message===null || $message!==workspace_ezz_archive_guid($row['message_id'])) return null;
    $content=$payload['Content']['Data']??null;
    if (!is_string($content) || $content==='' || strlen($content)>700_000 || ($raw=base64_decode($content,true))===false
        || stripos($raw,'<!DOCTYPE')!==false || str_contains($raw,"\0")) return null;
    $doc=new DOMDocument();
    if (!$doc->loadXML($raw,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype!==null) return null;
    $xml=simplexml_import_dom($doc);
    if ($xml===false || $xml->getName()!=='Файл' || (string)$xml->{'Документ'}['КНД']!=='1110361') return null;
    $order=$xml->{'Документ'}->{'СодИнфГО'};
    $parties=[];
    foreach (['СвГО','СвПрв'] as $side) {
        if (!isset($order->{$side}->{'ИдСв'})) return null;
        $identities=$order->{$side}->{'ИдСв'}->children();
        if (count($identities)!==1) return null;
        foreach ($identities as $identity) {
            $parties[$side]=(string)($identity['ИННЮЛ']??$identity['ИННФЛ']??$identity['ИНН']??'');
        }
    }
    if ($parties['СвГО']!==$senderInn) return null;
    $fileId=(string)$xml['ИдФайл'];
    if (strcasecmp($fileId.'.xml',(string)($payload['FileName']??''))!==0
        || !preg_match('/^ON_ZAKZVGO_(2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155})_(2[A-Z0-9]{2}-?[A-Z0-9][A-Z0-9@.\-]{0,155})_/iD',
            $fileId,$identifiers)) return null;
    $senders=$recipients=[];
    foreach ($payload['Participants']??[] as $item) {
        $party=$item['Participant']??[];
        if (($party['Type']??'')==='Sender' && ($party['IsCurrentBox']??false)===true) {
            $senders[]=workspace_ezz_archive_guid($party['BoxId']??null);
        }
        if (($party['Type']??'')==='Recipient') $recipients[]=workspace_ezz_archive_guid($party['BoxId']??null);
    }
    if ($senders!==[$senderBox] || count($recipients)!==1 || $recipients[0]===null
        || $recipients[0]!==workspace_ezz_archive_guid($payload['CounteragentBoxId']??null)) return null;
    return ['carrierInn'=>$parties['СвПрв'],'carrierBox'=>$recipients[0],
        'recipientParticipant'=>$identifiers[1],'senderParticipant'=>$identifiers[2],'message'=>$message];
}

function workspace_ezz_mirror_titles(string $senderBox,string $participant): array {
    $query="SELECT message_id,payload FROM diadoc_documents WHERE box_id IN (?,?) AND document_type='LogisticsOrderRequest'
        AND document_direction='Outbound' AND payload->>'$.SenderSignatureStatus'='SenderSignatureCheckedAndValid'
        AND COALESCE(payload->>'$.RevocationStatus','RevocationStatusNone')='RevocationStatusNone'
        AND payload->>'$.Content.Data' IS NOT NULL";
    $parameters=[$senderBox,str_replace('-','',$senderBox)];
    if ($participant!=='') {
        $query.=" AND LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(payload->>'$.FileName','_',3),'_',-1))=?";
        $parameters[]=strtolower($participant);
    }
    return wquery($query.' ORDER BY document_date DESC,id DESC LIMIT 25',$parameters)->fetchAll();
}

function workspace_ezz_mirror_parties(array $data): array {
    $senderBox=workspace_ezz_archive_guid($data['shipperBox']);
    if ($senderBox===null || $data['shipperInn']==='' || ($data['senderParticipant']!==''
        && ($data['carrierBox']!=='' || $data['recipientParticipant']===''))) return [];
    $recipientId=$data['recipientParticipant'];
    $senders=$boxes=[];
    $rows=workspace_ezz_mirror_titles($senderBox,$recipientId);
    foreach ($rows as $row) {
        $title=workspace_ezz_mirror_title($row,$data['shipperInn'],$senderBox);
        if ($title===null) continue;
        $senders[strtoupper($title['senderParticipant'])]=$title['senderParticipant'];
        if ($recipientId!=='' && $data['carrierInn']===$title['carrierInn']
            && strcasecmp($recipientId,$title['recipientParticipant'])===0) $boxes[$title['carrierBox']][$title['message']]=true;
    }
    if ($senders===[] && $recipientId!=='' && $data['senderParticipant']==='') {
        foreach (workspace_ezz_mirror_titles($senderBox,'') as $row) {
            $title=workspace_ezz_mirror_title($row,$data['shipperInn'],$senderBox);
            if ($title!==null) $senders[strtoupper($title['senderParticipant'])]=$title['senderParticipant'];
        }
    }
    $found=[];
    if (count($boxes)===1) {
        $key=count(reset($boxes))>=2 ? 'carrierBox' : 'unconfirmedCarrierBox';
        $found[$key]=array_key_first($boxes);
    }
    if (count($boxes)>1) $found['carrierBox']=null;
    if (count($senders)===1) $found['senderParticipant']=reset($senders);
    return $found;
}
