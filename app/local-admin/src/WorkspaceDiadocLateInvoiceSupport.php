<?php
declare(strict_types=1);

const DIADOC_INCOMING_INVOICE_RELATION_FIELDS=[
    'InitialDocumentIds'=>'diadoc_incoming_invoice_initial_entity',
    'SubordinateDocumentIds'=>'diadoc_incoming_invoice_subordinate_entity',
    'LinkedDocumentIds'=>'diadoc_incoming_invoice_linked_entity',
];
const DIADOC_INCOMING_INVOICE_RELATION_LIMIT=12;

function diadoc_invoice_support_document_links(array $info,string $box): array {
    $result=[];
    foreach (array_keys(DIADOC_INCOMING_INVOICE_RELATION_FIELDS) as $field) {
        $links=$info[$field]??[];
        if (!is_array($links)) continue;
        foreach ($links as $link) {
            if (!is_array($link) || (isset($link['BoxId']) && integration_diadoc_id($link['BoxId'])!==$box)) continue;
            $message=integration_diadoc_id($link['MessageId']??null);
            $entity=integration_diadoc_id($link['EntityId']??null);
            if ($message!==null && $entity!==null) $result[$message.'/'.$entity]=[$message,$entity];
        }
    }
    return $result;
}

function diadoc_incoming_invoice_links_ready(): bool {
    static $ready=null;
    $names=array_values(DIADOC_INCOMING_INVOICE_RELATION_FIELDS);
    return $ready??=(int)wquery("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics
        WHERE table_schema=DATABASE() AND table_name='diadoc_documents' AND index_name IN (?,?,?)",
        $names)->fetchColumn()===count($names);
}

/** Match complete message/entity identities in the same box and with the same sender. */
function diadoc_incoming_invoice_related_rows(array $row,array $invoiceInfo,array &$unresolved): ?array {
    $unresolved=[];
    if (!diadoc_incoming_invoice_links_ready()) return null;
    $box=$row['box_id'];
    $partner=integration_diadoc_id($row['partner']??null);
    if ($partner===null) return [];
    $sourceKey=$row['message_id'].'/'.$row['entity_id'];
    $selectParty=carrier_inbox_partner_expr();
    $select="SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_type,d.payload,$selectParty AS partner,
        m.archive_version,m.pending AS archive_pending,
        (COALESCE(d.payload->>'$.RevocationStatus','')='RevocationAccepted') AS revoked";
    $eligible="$selectParty=? AND d.document_direction='Inbound'
        AND d.document_type IN ('UniversalTransferDocument','AcceptanceCertificate','XmlAcceptanceCertificate','Nonformalized')
        AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
        AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
        AND COALESCE(d.payload->>'$.RevocationStatus','')<>'RevocationAccepted'";
    $join='LEFT JOIN diadoc_messages m USING (box_id,message_id)';
    $source="$join WHERE d.box_id=? AND $eligible AND (d.message_id<>? OR d.entity_id<>?)";
    $params=[$box,$partner,$row['message_id'],$row['entity_id']];
    $guid=diadoc_invoice_workflow_remote_guid($row['entity_id']);
    $entityIds=[$guid,strtoupper($guid),$row['entity_id'],strtoupper($row['entity_id'])];
    $rows=[];
    foreach (DIADOC_INCOMING_INVOICE_RELATION_FIELDS as $field=>$index) {
        $path='$.' . $field.'[*].EntityId';
        $candidates=wquery("$select FROM diadoc_documents d FORCE INDEX ($index) $source
            AND JSON_OVERLAPS(JSON_EXTRACT(d.payload,'$path'),JSON_ARRAY(?,?,?,?)) LIMIT 13",
            [...$params,...$entityIds])->fetchAll();
        if (count($candidates)>DIADOC_INCOMING_INVOICE_RELATION_LIMIT) return null;
        foreach ($candidates as $candidate) {
            $info=json_decode($candidate['payload'],true);
            if (is_array($info) && isset(diadoc_invoice_support_document_links($info,$box)[$sourceKey])) {
                $rows[$candidate['id']]=$candidate;
            }
        }
    }
    $mirrorInfo=[
        'InitialDocumentIds'=>json_decode($row['initial_documents']??'null',true),
        'SubordinateDocumentIds'=>json_decode($row['subordinate_documents']??'null',true),
        'LinkedDocumentIds'=>json_decode($row['linked_documents']??'null',true),
    ];
    $forward=diadoc_invoice_support_document_links($mirrorInfo,$box)+diadoc_invoice_support_document_links($invoiceInfo,$box);
    unset($forward[$sourceKey]);
    if (count($forward)>DIADOC_INCOMING_INVOICE_RELATION_LIMIT) return null;
    if ($forward) {
        // Read exact keys even for unrelated types, so a resolved link can clear the hold.
        $slots=implode(',',array_fill(0,count($forward),'(?,?)'));
        $declared=wquery("$select,($eligible) AS eligible
            FROM diadoc_documents d FORCE INDEX (diadoc_document_source) $join
            WHERE d.box_id=? AND (d.message_id,d.entity_id) IN ($slots)",
            [$partner,$box,...array_merge(...array_values($forward))])->fetchAll();
        foreach ($declared as $child) {
            unset($forward[$child['message_id'].'/'.$child['entity_id']]);
            if ($child['eligible']) $rows[$child['id']]=$child;
        }
        $unresolved=array_keys($forward);
    }
    if (count($rows)>DIADOC_INCOMING_INVOICE_RELATION_LIMIT) return null;
    ksort($rows,SORT_NUMERIC);
    return array_values($rows);
}

function diadoc_invoice_late_support_candidates(
    array $row,array $invoiceInfo,?array $holder,array &$expected,int $deadline,array $previous=[],bool $findByRegister=false
): array {
    $unresolved=[];
    $rows=diadoc_incoming_invoice_related_rows($row,$invoiceInfo,$unresolved);
    if ($rows===null) {
        $expected['unverifiedLinks']='unknown';
        return [];
    }
    foreach ($unresolved as $key) $expected[$row['box_id'].'/'.$key]??='unknown';
    $files=[];
    foreach ($rows as $child) {
        $info=json_decode($child['payload'],true,64,JSON_THROW_ON_ERROR);
        $type=$child['document_type'];
        $kind=diadoc_invoice_support_metadata_kind($type,$info['Title']??null,$info['FileName']??null);
        $knownNonclosing=diadoc_invoice_support_known_nonclosing($type,$info['Title']??null,$info['FileName']??null);
        $key=diadoc_incoming_invoice_transport_key($child);
        if ($key===null) continue;
        $canRead=!$child['archive_pending'] && is_string($child['archive_version']);
        $entity=null;
        if ($kind!==null) $expected[$key]=$kind;
        // A filename in the archive manifest can disclose the kind while the mirror title is generic.
        // During notice polling, never read the body of a PDF to identify a document.
        $inspectManifest=$kind===null || $child['document_type']==='Nonformalized';
        $readNewOriginal=$holder!==null && !isset($previous[$key]) && in_array($kind,['act','upd'],true)
            && $child['message_id']!==$row['message_id'];
        if ($inspectManifest || $readNewOriginal) {
            $zip=$canRead ? diadoc_invoice_connection_open_archive($child) : null;
            if ($zip!==null) try {
                $entity=diadoc_invoice_support_entities($child,$zip)[$child['entity_id']]??null;
                if ($entity!==null) {
                    $archiveType=$entity['AttachmentType']??null;
                    $archiveTitle=$entity['DocumentInfo']['Title']??null;
                    $archiveName=$entity['FileName']??null;
                    $archiveKind=diadoc_invoice_support_metadata_kind($archiveType,$archiveTitle,$archiveName);
                    $knownNonclosing=$knownNonclosing
                        || diadoc_invoice_support_known_nonclosing($archiveType,$archiveTitle,$archiveName);
                    if ($kind!==null && $archiveKind!==null && $kind!==$archiveKind) $kind='unknown';
                    else $kind??=$archiveKind;
                }
                if ($holder!==null && $entity!==null && in_array($kind,['act','upd'],true) && hrtime(true)<$deadline
                    && $child['message_id']!==$row['message_id'] && !isset($previous[$key])) {
                    $file=diadoc_invoice_support_verified_file($holder,$child,$entity,$kind,'direct',$zip,$deadline);
                    if ($file!==null && $file['closing']['date']>=$holder['date']) {
                        $files['late:'.(int)$child['id']]=$file+['relatedDocument'=>(int)$child['id']];
                    }
                }
            } finally { $zip->close(); }
        }
        if ($kind===null && !$knownNonclosing) $kind='unknown';
        if ($kind!==null) $expected[$key]=$kind;
    }
    if (!$files && $findByRegister && $holder!==null && $invoiceInfo && hrtime(true)<$deadline
        && !array_intersect(['unknown','act','upd'],$expected)) {
        return diadoc_invoice_late_register_upd($row,$holder,$deadline);
    }
    return $files;
}

function diadoc_invoice_late_register_upd(array $row,array $holder,int $deadline): array {
    $reference=diadoc_package_invoice_register_reference($holder['description']);
    $partner=integration_diadoc_id($row['partner']??null);
    if (!isset($reference['number'],$reference['date']) || $reference['date']>$holder['date']
        || $partner===null || $holder['date']!==$row['document_date']) return [];
    $party=carrier_inbox_partner_expr();
    $candidates=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_type,d.payload,$party AS partner,
            m.archive_version,m.pending AS archive_pending,
            COALESCE(d.payload->>'$.RevocationStatus','') AS revocation
        FROM diadoc_documents d LEFT JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version
        WHERE d.box_id=? AND d.document_date=? AND $party=? AND d.document_direction='Inbound'
            AND d.document_type IN ('UniversalTransferDocument','ProformaInvoice','XmlProformaInvoice','Nonformalized')
            AND (d.document_type<>'Nonformalized' OR COALESCE(r.is_invoice,1)=1 OR r.retry_at IS NOT NULL OR m.pending=1)
            AND COALESCE(d.payload->>'$.ParentEntityId','null') IN ('','null')
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
        LIMIT 3",[$row['box_id'],$holder['date'],$partner])->fetchAll();
    if (count($candidates)!==2 || !in_array((int)$row['id'],array_map('intval',array_column($candidates,'id')),true)) return [];
    foreach ($candidates as $candidate) {
        if ($candidate['document_type']==='UniversalTransferDocument') $child=$candidate;
    }
    if (!isset($child) || !in_array($child['revocation'],['','RevocationStatusNone'],true)
        || $child['archive_pending'] || $child['message_id']===$row['message_id']
        || hrtime(true)>=$deadline || !($zip=diadoc_invoice_connection_open_archive($child))) return [];
    try {
        $entity=diadoc_invoice_support_entities($child,$zip)[$child['entity_id']]??null;
        $info=json_decode($child['payload'],true);
        if ($entity===null || ($entity['AttachmentType']??null)!=='UniversalTransferDocument' || !is_array($info)) return [];
        foreach (array_keys(DIADOC_INCOMING_INVOICE_RELATION_FIELDS) as $field) {
            if (($info[$field]??[])!==[] || ($entity['DocumentInfo'][$field]??[])!==[]) return [];
        }
        $file=diadoc_invoice_support_verified_file($holder,$child,$entity,'upd','unlinked',$zip,$deadline);
        if ($file===null || diadoc_package_invoice_register_reference($file['closing']['description'])!==$reference) return [];
        $file['closing']['registerReferenceProof']=true;
        return ['late:'.(int)$child['id']=>$file+['relatedDocument'=>(int)$child['id']]];
    } finally { $zip->close(); }
}
