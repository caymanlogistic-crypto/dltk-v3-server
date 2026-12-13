<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocSeparateRegisterFacts.php';

const DIADOC_SEPARATE_REGISTER_CHECK_VERSION=2;

function diadoc_separate_register_original(array $row,int $byteLimit): ?array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return null;
    try {
        $members=array_filter(diadoc_invoice_connection_members($row,$zip,$byteLimit),static fn(array $member): bool=>$member[2]);
        if (count($members)!==1) return null;
        $member=array_key_first($members);
        $bytes=$zip->getFromIndex($member);
        return is_string($bytes) ? ['bytes'=>$bytes,'member'=>$member,'name'=>$members[$member][1]] : null;
    } finally { $zip->close(); }
}

function diadoc_separate_register_pdf(array $invoice,int $deadline): ?array {
    $file=diadoc_separate_register_original($invoice,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT);
    if ($file===null || !str_starts_with($file['bytes'],'%PDF-')) return null;
    $tmp=tempnam(private_dir(),'diadoc-register-check-');
    if ($tmp===false) return null;
    try {
        if (file_put_contents($tmp,$file['bytes'])!==strlen($file['bytes'])) return null;
        $text=workspace_carrier_register_tool('pdftotext',['-raw','-l','1','-enc','UTF-8',$tmp,'-'],$deadline);
        if (!preg_match('/[а-яё]{4}/iu',$text) && hrtime(true)<$deadline) {
            $text=workspace_carrier_register_pdf_ocr($tmp,1,$deadline)??'';
        }
        return diadoc_transport_invoice_facts($text);
    } finally { @unlink($tmp); }
}

function diadoc_separate_register_candidates(array $invoice): array {
    $partner=carrier_inbox_partner_expr();
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.fingerprint,m.archive_version,m.pending,
            (COALESCE(r.is_invoice,0) OR d.document_type IN ('ProformaInvoice','XmlProformaInvoice')) AS is_invoice,
            (r.document_id IS NULL OR r.retry_at IS NOT NULL OR m.pending=1) AS recognition_pending,
            REGEXP_LIKE(COALESCE(NULLIF(NULLIF(d.payload->>'$.FileName','null'),''),d.payload->>'$.Title',''), '[.]xlsx?$', 'i') AS is_workbook
        FROM diadoc_documents d LEFT JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version
            AND r.recognition_version BETWEEN ".DIADOC_ORIGINAL_INVOICE_SUPPORTED_VERSION." AND ".DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION."
        WHERE d.box_id=? AND d.document_number=? AND BINARY d.document_number=BINARY ? AND $partner=? AND d.id<>?
            AND d.document_direction='Inbound' AND d.document_type IN ('Nonformalized','ProformaInvoice','XmlProformaInvoice')
            AND COALESCE(d.payload->>'$.ParentEntityId','null') IN ('','null')
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1') ORDER BY d.id",
        [$invoice['box_id'],$invoice['document_number'],$invoice['document_number'],$invoice['partner'],$invoice['id']])->fetchAll();
    $result=[];
    foreach ($rows as $row) {
        if ($row['is_invoice'] || (!$row['is_workbook'] && $row['recognition_pending'])) {
            $result[]=$row;
            continue;
        }
        if (!$row['is_workbook'] || $row['message_id']===$invoice['message_id']) continue;
        $path=diadoc_invoice_connection_archive_path($row);
        $result[]=$row+['available'=>$path!==null && is_file($path) && !$row['pending']];
    }
    return $result;
}

function diadoc_separate_register_evaluate(array $invoice,array $candidates,int $deadline): array {
    if (!$candidates) return ['reason'=>'no_candidate'];
    $original=null; $digest=null; $register=null;
    foreach ($candidates as $candidate) {
        if (hrtime(true)>=$deadline) return ['reason'=>'time_limit'];
        if ($candidate['is_invoice']) return ['reason'=>'duplicate_invoice_number'];
        if (!$candidate['is_workbook']) return ['reason'=>'invoice_recognition_pending'];
        if (!$candidate['available']) return ['reason'=>'archive_pending'];
        $file=diadoc_separate_register_original($candidate,DIADOC_PRESENTATION_WORKBOOK_BYTES);
        if ($file===null) return ['reason'=>'unreadable_register'];
        $hash=hash('sha256',$file['bytes']);
        if ($digest!==null && $digest!==$hash) return ['reason'=>'ambiguous_registers'];
        if ($digest===null) {
            $digest=$hash;
            $original=$file;
            $register=$candidate;
        }
    }
    $expected=diadoc_separate_register_pdf($invoice,$deadline);
    if (hrtime(true)>=$deadline) return ['reason'=>'time_limit'];
    $reference=diadoc_invoice_document_reference($invoice);
    if ($expected===null || $expected['sellerInn']!==$invoice['seller_inn'] || $reference===null ||
        $expected['invoiceNumber']!==$reference['number'] || $expected['invoiceDate']!==$reference['date']) return ['reason'=>'unreadable_invoice'];
    $metadataTotal=diadoc_invoice_register_meta_total($invoice);
    if ($metadataTotal!==null && $metadataTotal!==$expected['totalMinor']) return ['reason'=>'invoice_amount_conflict'];
    $ext=strtolower(pathinfo($original['name'],PATHINFO_EXTENSION));
    $truncated=false;
    $book=match($ext) {
        'xls'=>($stream=diadoc_invoice_presentation_workbook_stream($original['bytes']))!==null ? diadoc_invoice_presentation_xls($stream,$truncated) : [],
        'xlsx'=>diadoc_invoice_presentation_xlsx($original['bytes'],$truncated),
        default=>[],
    };
    $facts=$truncated ? null : diadoc_transport_sheet_facts($book);
    if ($facts===null) return ['reason'=>'unreadable_or_inconsistent_register'];
    foreach (['registerNumber','from','to','seller','buyer','totalMinor'] as $field) {
        if ($expected[$field]!==$facts[$field]) return ['reason'=>'register_facts_conflict'];
    }
    return ['reason'=>'linked','register'=>$register,'archiveMember'=>$original['member'],
        'facts'=>$expected+['rows'=>$facts['rows'],'registerDigest'=>$digest]];
}

function diadoc_separate_register_batch(int $limit=40,int $timeBudget=25): array {
    $partner=carrier_inbox_partner_expr();
    $registerFlags=DIADOC_REGISTER_REQUESTED|DIADOC_REGISTER_IN_PACKAGE|DIADOC_REGISTER_PACKAGE_CHECKED|DIADOC_REGISTER_AMBIGUOUS;
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.fingerprint,d.document_number,d.document_date,d.document_type,
        d.payload->'$.Metadata' AS document_metadata,d.payload->'$.ProformaInvoiceMetadata' AS proforma_metadata,
        $partner AS partner,m.archive_version,r.seller_inn,r.invoice_title,s.input_signature,
        s.register_id AS previous_register,s.register_archive_version AS previous_register_version
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version
            AND r.recognition_version BETWEEN ".DIADOC_ORIGINAL_INVOICE_SUPPORTED_VERSION." AND ".DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION."
        LEFT JOIN diadoc_invoice_separate_registers s ON s.invoice_id=d.id
        WHERE r.is_invoice=1 AND r.seller_conflict=0 AND r.seller_inn IS NOT NULL AND m.pending=0
            AND TRIM(d.document_number)<>'' AND (r.register_flags & $registerFlags)=".DIADOC_REGISTER_REQUESTED
            ." AND ".diadoc_original_invoice_candidate_condition()."
        ORDER BY d.id")->fetchAll();
    $exclusions=diadoc_invoice_exclusions();
    $deadline=hrtime(true)+$timeBudget*1_000_000_000;
    $result=['processed'=>0,'linked'=>0,'review'=>0];
    foreach ($rows as $invoice) {
        if ($result['processed']>=$limit || hrtime(true)>=$deadline) break;
        if (integration_diadoc_id($invoice['partner'])===null || in_array(true,diadoc_invoice_exclusion_state($exclusions,(int)$invoice['id'],$invoice['seller_inn']),true)) continue;
        $path=diadoc_invoice_connection_archive_path($invoice);
        if ($path===null || !is_file($path)) continue;
        $candidates=diadoc_separate_register_candidates($invoice);
        $signature=hash('sha256',wjson([DIADOC_SEPARATE_REGISTER_CHECK_VERSION,$invoice['fingerprint'],$invoice['archive_version'],
            $invoice['seller_inn'],$invoice['invoice_title'],$candidates]));
        if ($signature===$invoice['input_signature']) continue;
        $check=diadoc_separate_register_evaluate($invoice,$candidates,$deadline);
        if ($check['reason']==='time_limit') break;
        $register=$check['register']??null;
        $evidence=['reason'=>$check['reason'],'candidates'=>array_map('intval',array_column($candidates,'id'))];
        if ($register!==null) $evidence['facts']=$check['facts'];
        wquery('INSERT INTO diadoc_invoice_separate_registers (invoice_id,invoice_archive_version,input_signature,seller_inn,
            register_id,register_archive_version,archive_member,evidence,checked_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)) AS incoming
            ON DUPLICATE KEY UPDATE invoice_archive_version=incoming.invoice_archive_version,input_signature=incoming.input_signature,
                seller_inn=incoming.seller_inn,register_id=incoming.register_id,register_archive_version=incoming.register_archive_version,
                archive_member=incoming.archive_member,evidence=incoming.evidence,checked_at=incoming.checked_at',
            [$invoice['id'],$invoice['archive_version'],$signature,$invoice['seller_inn'],$register['id']??null,
                $register['archive_version']??null,$check['archiveMember']??null,wjson($evidence)]);
        $result['processed']++;
        if ($register!==null) {
            if ((int)$invoice['previous_register']!==(int)$register['id'] ||
                $invoice['previous_register_version']!==$register['archive_version']) $result['linked']++;
        } elseif ($check['reason']!=='no_candidate') $result['review']++;
    }
    return $result;
}

function diadoc_separate_register_matches(array $requests): array {
    if (!$requests) return [];
    $sourcePartner=carrier_inbox_partner_expr('source');
    $registerPartner=carrier_inbox_partner_expr();
    return array_column(wquery("SELECT s.invoice_id,d.id,d.box_id,d.message_id,d.entity_id,s.register_archive_version AS archive_version,s.archive_member
        FROM JSON_TABLE(?, '$[*]' COLUMNS (invoice_id BIGINT UNSIGNED PATH '$.id',
            invoice_version CHAR(64) PATH '$.version',seller_inn VARCHAR(12) PATH '$.inn')) AS q
        JOIN diadoc_invoice_separate_registers s ON s.invoice_id=q.invoice_id
            AND s.invoice_archive_version=CONVERT(q.invoice_version USING ascii) COLLATE ascii_bin
            AND s.seller_inn=CONVERT(q.seller_inn USING ascii) COLLATE ascii_bin
        JOIN diadoc_documents source ON source.id=s.invoice_id
        JOIN diadoc_documents d ON d.id=s.register_id AND d.box_id=source.box_id AND d.message_id<>source.message_id
            AND BINARY d.document_number=BINARY source.document_number AND $registerPartner=$sourcePartner
        JOIN diadoc_messages m ON m.box_id=d.box_id AND m.message_id=d.message_id AND m.archive_version=s.register_archive_version
        WHERE d.document_direction='Inbound' AND d.document_type='Nonformalized'
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')",
        [json_encode(array_values($requests),JSON_THROW_ON_ERROR)])->fetchAll(),null,'invoice_id');
}
