<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

function diadoc_invoice_confirmation_participant(string $xml,string $file): ?array {
    $document=new DOMDocument();
    if (!@$document->loadXML($xml,LIBXML_NONET) || $document->doctype!==null || $document->documentElement?->namespaceURI!==null) return null;
    $query=new DOMXPath($document);
    $notices=$query->query('/*[local-name()="Файл"]/*[local-name()="Документ"]');
    $notice=$notices->length===1 ? $notices->item(0) : null;
    if (!$notice instanceof DOMElement || $notice->getAttribute('КНД')!=='1115111') return null;
    $senders=$query->query('./*[local-name()="СвОтпрДок"]',$notice);
    $sender=$senders->length===1 ? $senders->item(0) : null;
    if (!$sender instanceof DOMElement) return null;
    $inns=$query->query('./*[local-name()="ИП"]/@*[local-name()="ИННФЛ"] | ./*[local-name()="ЮЛ"]/@*[local-name()="ИННЮЛ"]',$sender);
    $inn=$inns->length===1 ? diadoc_original_invoice_inn($inns->item(0)->nodeValue) : null;
    $edo=$sender->getAttribute('ИдУчастЭДО');
    $files=$query->query('./*[local-name()="СведПодтв"]/*[local-name()="СведОтпрФайл"]',$notice);
    $confirmedFile=$files->length===1 ? $files->item(0) : null;
    if ($inn===null || !diadoc_original_invoice_inn_checksum($inn) || $edo==='' || !$confirmedFile instanceof DOMElement
        || $confirmedFile->getAttribute('ИмяОтпрФайла')!==pathinfo($file,PATHINFO_FILENAME)) return null;
    return ['inn'=>$inn,'edo'=>$edo];
}

function diadoc_invoice_confirmation_entities(array $manifest,array $row): ?array {
    if (integration_diadoc_id($manifest['MessageId']??null)!==$row['message_id']
        || integration_diadoc_id($manifest['FromBoxId']??null)!==$row['partner']
        || integration_diadoc_id($manifest['ToBoxId']??null)!==$row['box_id'] || $row['partner']===$row['box_id']
        || !empty($manifest['IsInternal']) || !empty($manifest['IsProxified']) || !empty($manifest['IsDraft'])
        || !empty($manifest['IsTest']) || !empty($manifest['IsDeleted'])) return null;
    $entities=$manifest['Entities']??null;
    if (!is_array($entities) || !array_is_list($entities) || count($entities)>120) return null;
    $ids=$confirmations=$senders=$operators=[];
    $original=null;
    $originalOrdinal=null;
    foreach ($entities as $index=>$entity) {
        if (!is_array($entity)) return null;
        $id=integration_diadoc_id($entity['EntityId']??null);
        if ($id===null || isset($ids[$id])) return null;
        $ids[$id]=true;
        $parent=integration_diadoc_id($entity['ParentEntityId']??null);
        $type=$entity['EntityType']??null;
        if ($id===$row['entity_id']) {
            $original=$entity;
            $originalOrdinal=$index+1;
        } elseif ($parent===$row['entity_id'] && $type==='Attachment' && ($entity['AttachmentType']??null)==='InvoiceConfirmation') {
            if (($entity['ContentTypeId']??null)!=='delivery_confirmation_133_01_03' || !empty($entity['IsEncryptedContent'])) return null;
            $confirmations[$id]=[$index+1,$entity['RawCreationDate']??null,$entity['Content']['Size']??null];
        } elseif ($type==='Signature' && $parent!==null && empty($entity['IsApprovementSignature']) && empty($entity['IsEncryptedContent'])) {
            $signer=integration_diadoc_id($entity['SignerBoxId']??null);
            if ($parent===$row['entity_id'] && $signer===$row['partner']) $senders[]=$index+1;
            if ($signer===str_repeat('0',32)) $operators[$parent][]=[$index+1,$entity['RawCreationDate']??null];
        }
    }
    $file=$original['FileName']??null;
    $info=$original['DocumentInfo']??[];
    if (($original['EntityType']??null)!=='Attachment' || ($original['AttachmentType']??null)!=='Nonformalized'
        || empty($file) || !is_string($file) || !preg_match('/\.pdf$/iuD',$file)
        || integration_diadoc_id($info['EntityId']??null)!==$row['entity_id']
        || integration_diadoc_id($info['MessageId']??null)!==$row['message_id']
        || integration_diadoc_id($info['CounteragentBoxId']??null)!==$row['partner']
        || ($info['DocumentDirection']??null)!=='Inbound' || ($info['RevocationStatus']??null)!=='RevocationStatusNone'
        || ($info['SenderSignatureStatus']??null)!=='SenderSignatureCheckedAndValid'
        || !empty($original['IsEncryptedContent']) || !empty($info['IsEncryptedContent'])
        || !empty($info['IsDeleted']) || !empty($info['IsTest']) || count($confirmations)!==1 || count($senders)!==1) return null;
    $confirmation=array_key_first($confirmations);
    if (count($operators[$confirmation]??[])!==1) return null;
    [$xmlOrdinal,$xmlTime,$xmlSize]=$confirmations[$confirmation];
    [$operatorOrdinal,$signatureTime]=$operators[$confirmation][0];
    $received=$info['ConfirmationMetadata']['DateTimeTicks']??null;
    $fileSize=$original['Content']['Size']??null;
    if (!is_int($received) || $received<=0 || $received!==$xmlTime || $received!==$signatureTime
        || !is_int($xmlSize) || !is_int($fileSize)) return null;
    return ['file'=>$file,'pdf'=>$originalOrdinal,'pdfSize'=>$fileSize,'xml'=>$xmlOrdinal,'xmlSize'=>$xmlSize,
        'sender'=>$senders[0],'operator'=>$operatorOrdinal];
}

function diadoc_invoice_confirmed_carrier(array $row,array $carriers,array $terminals): ?array {
    if (($row['document_type']??null)!=='Nonformalized' || empty($row['partner']) || empty($row['current_recognition'])
        || !empty($row['revoked'])) return null;
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return null;
    try {
        $json=$zip->getFromName('diadoc-message.json',2_000_000);
        $manifest=is_string($json) ? json_decode($json,true) : null;
        $proof=is_array($manifest) ? diadoc_invoice_confirmation_entities($manifest,$row) : null;
        if ($proof===null) return null;
        $needed=[$proof['pdf']=>'pdf',$proof['xml']=>'xml',$proof['sender']=>'sig',$proof['operator']=>'sig'];
        $files=[];
        for ($i=0;$i<$zip->numFiles;$i++) {
            $member=$zip->statIndex($i);
            if (!$member || !preg_match('/^(\d{3})-.+\.(pdf|xml|sig)$/iD',$member['name'],$parts)) continue;
            $ordinal=(int)$parts[1];
            if (!isset($needed[$ordinal])) continue;
            if (isset($files[$ordinal]) || strtolower($parts[2])!==$needed[$ordinal] || $member['size']<=0) return null;
            if ($ordinal===$proof['pdf']) {
                if ($member['size']!==$proof['pdfSize'] || DiadocPdfIndex::prefix($zip,$i,5)!=='%PDF-') return null;
                $files[$ordinal]=true;
                continue;
            }
            if ($member['size']>150_000 || ($ordinal===$proof['xml'] && $member['size']!==$proof['xmlSize'])) return null;
            $bytes=$zip->getFromIndex($i);
            if (!is_string($bytes) || ($needed[$ordinal]==='sig' && !str_starts_with($bytes,"\x30"))) return null;
            $files[$ordinal]=$bytes;
        }
        if (count($files)!==count($needed)) return null;
        $sender=diadoc_invoice_confirmation_participant($files[$proof['xml']],$proof['file']);
        if ($sender===null || !empty($terminals[$sender['inn']])) return null;
        $matches=[];
        foreach ($carriers[1][$sender['inn']]??[] as $id) {
            $carrier=$carriers[0][$id];
            if (!empty($carrier['active']) && $carrier['edoId']===$sender['edo']) $matches[]=$carrier;
        }
        return count($matches)===1 ? $matches[0] : null;
    } finally { $zip->close(); }
}
