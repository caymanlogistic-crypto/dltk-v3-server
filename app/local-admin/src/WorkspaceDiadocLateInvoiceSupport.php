<?php
declare(strict_types=1);

function diadoc_invoice_support_document_links(array $entity): array {
    $result=[];
    foreach (['InitialDocumentIds','SubordinateDocumentIds','LinkedDocumentIds'] as $field) {
        $links=$entity['DocumentInfo'][$field]??[];
        if (!is_array($links)) continue;
        foreach ($links as $link) {
            if (!is_array($link)) continue;
            $message=integration_diadoc_id($link['MessageId']??null);
            $id=integration_diadoc_id($link['EntityId']??null);
            if ($message!==null && $id!==null) $result[$message.':'.$id]=$id;
        }
    }
    return $result;
}

function diadoc_invoice_late_support_candidates(array $row,ZipArchive $invoiceZip,array $localFiles): array {
    $invoice=diadoc_invoice_support_entities($row,$invoiceZip)[$row['entity_id']]??null;
    if ($invoice===null || empty($row['seller_inn']) || !empty($row['seller_conflict'])) return [];
    $sourceKey=$row['message_id'].':'.$row['entity_id'];
    $forward=diadoc_invoice_support_document_links($invoice);
    if (count($forward)>12) return [];
    $partner=carrier_inbox_partner_expr();
    $externalIds=array_values(array_unique($forward));
    $explicit=$externalIds ? ' OR d.entity_id IN ('.implode(',',array_fill(0,count($externalIds),'?')).')' : '';
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_type,$partner AS partner,
            m.archive_version,m.pending AS archive_pending,
            (COALESCE(d.payload->>'$.RevocationStatus','')='RevocationAccepted') AS revoked
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.box_id=? AND d.message_id<>? AND $partner=? AND d.document_direction='Inbound'
          AND d.document_type IN ('UniversalTransferDocument','AcceptanceCertificate','XmlAcceptanceCertificate','Nonformalized')
          AND m.pending=0 AND m.archive_version IS NOT NULL
          AND (LOWER(REPLACE(JSON_EXTRACT(d.payload,'$.InitialDocumentIds','$.SubordinateDocumentIds','$.LinkedDocumentIds'),'-',''))
              LIKE ?$explicit)
        ORDER BY d.id LIMIT 13",[$row['box_id'],$row['message_id'],$row['partner'],'%'.$row['entity_id'].'%',...$externalIds])->fetchAll();
    if (!$rows || count($rows)>12) return [];
    $deadline=hrtime(true)+DIADOC_INVOICE_SUPPORT_PDF_BUDGET_NS;
    $holder=diadoc_invoice_support_holder($row,$invoiceZip,$deadline);
    if ($holder===null) return [];
    $files=[];
    $known=array_column($localFiles,'kind');
    foreach ($rows as $child) {
        if (hrtime(true)>=$deadline) return [];
        $zip=diadoc_invoice_connection_open_archive($child);
        if ($zip===null) continue;
        try {
            $entity=diadoc_invoice_support_entities($child,$zip)[$child['entity_id']]??null;
            if ($entity===null || ($kind=diadoc_invoice_support_kind($entity))===null) continue;
            $targetKey=$child['message_id'].':'.$child['entity_id'];
            if (!isset($forward[$targetKey]) && !isset(diadoc_invoice_support_document_links($entity)[$sourceKey])) continue;
            $file=diadoc_invoice_support_verified_file($holder,$child,$entity,$kind,'direct',$zip,$deadline);
            if ($file===null || in_array($file['kind'],$known,true)) continue;
            $files[$file['kind']]['late:'.(int)$child['id']]=$file+['relatedDocument'=>(int)$child['id']];
        } finally { $zip->close(); }
    }
    $result=[];
    foreach ($files as $sameType) {
        if (count($sameType)===1) $result+=$sameType;
    }
    return $result;
}
