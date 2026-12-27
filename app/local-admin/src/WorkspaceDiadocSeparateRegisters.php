<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocPdfIndex.php';

require_once __DIR__.'/WorkspaceDiadocSeparateRegisterFacts.php';
require_once __DIR__.'/WorkspaceDiadocPackageRegisterFacts.php';
require_once __DIR__.'/WorkspaceDiadocReferencedPdfRegister.php';
require_once __DIR__.'/WorkspaceDiadocChasovskikhRegister.php';

const DIADOC_SEPARATE_REGISTER_CHECK_VERSION=7;
const DIADOC_NUMBERED_PDF_REGISTER_FILENAME='^(?:[A-Z]{2,5}-){3}[0-9]{2}-[0-9]{3}_ot_[0-9]{2}[.][0-9]{2}[.][0-9]{4}[.]pdf$';

function diadoc_separate_register_original(array $row,int $byteLimit): ?array {
    $zip=diadoc_invoice_connection_open_archive($row);
    if ($zip===null) return null;
    try {
        $members=array_filter(diadoc_invoice_connection_members($row,$zip,$byteLimit),static fn(array $member): bool=>$member[2]);
        if (count($members)!==1) return null;
        $member=array_key_first($members);
        $bytes=DiadocPdfIndex::member($zip,$member);
        return $bytes!==false ? ['bytes'=>$bytes,'member'=>$member,'name'=>$members[$member][1]] : null;
    } finally { $zip->close(); }
}

function diadoc_separate_register_pdf(array $invoice,int $deadline): ?array {
    $file=diadoc_separate_register_original($invoice,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT);
    if ($file===null || !diadoc_invoice_is_pdf($file['bytes'])) return null;
    return diadoc_transport_invoice_facts(diadoc_register_pdf_text($file['bytes'],'-raw',1,$deadline));
}

function diadoc_register_pdf_text(string|DiadocPdfReading $bytes,string $mode,int $pages,int $deadline): string {
    if ($bytes instanceof DiadocPdfReading) return $bytes->text($mode,$pages);
    $tmp=tempnam(private_dir(),'diadoc-register-check-');
    if ($tmp===false) return '';
    try {
        if (file_put_contents($tmp,$bytes)!==strlen($bytes)) return '';
        $text=workspace_carrier_register_tool('pdftotext',[$mode,'-l',(string)$pages,'-enc','UTF-8',$tmp,'-'],$deadline);
        if ($mode==='-raw' && !preg_match('/[а-яё]{4}/iu',$text) && hrtime(true)<$deadline) {
            $text=workspace_carrier_register_pdf_ocr($tmp,1,$deadline)??'';
        }
        return $text;
    } finally { @unlink($tmp); }
}

function diadoc_package_register_candidates(array $invoice,bool $forReview=false): array {
    $partner=carrier_inbox_partner_expr();
    $result=['bills'=>0,'pending'=>false,'registers'=>[]];
    $reviewColumns=$forReview ? ',d.payload' : '';
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.fingerprint,d.document_type,$partner AS partner,
        COALESCE(NULLIF(d.payload->>'$.Title',''),d.payload->>'$.FileName','') AS title,
        COALESCE(d.payload->>'$.FileName','') AS filename,r.is_invoice,r.retry_at$reviewColumns
        FROM diadoc_documents d LEFT JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=?
        WHERE d.box_id=? AND d.message_id=? AND d.document_direction='Inbound'
          AND COALESCE(d.payload->>'$.ParentEntityId','null') IN ('','null')
          AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
          AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
          AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')",
        [$invoice['archive_version'],$invoice['box_id'],$invoice['message_id']])->fetchAll();
    usort($rows,static fn(array $left,array $right): int=>(int)$left['id']<=>(int)$right['id']);
    foreach ($rows as $row) {
        if ($forReview && (int)$row['id']===(int)$invoice['id']) $result['invoicePayload']=$row['payload'];
        if ((int)$row['id']===(int)$invoice['id'] || $row['is_invoice'] || in_array($row['document_type'],['ProformaInvoice','XmlProformaInvoice'],true)) {
            $result['bills']++;
        } elseif ($row['document_type']==='Nonformalized' && (diadoc_invoice_register_attachment_name($row['title'])
            || diadoc_invoice_register_attachment_name($row['filename'])
            || ($forReview && diadoc_invoice_support_register_copy_name($row['filename']))
            || diadoc_referenced_pdf_register_filename($row['filename'])!==null
            || preg_match('~'.DIADOC_NUMBERED_PDF_REGISTER_FILENAME.'~iD',$row['filename'])===1)) {
            $result['registers'][]=$row+['archive_version'=>$invoice['archive_version']];
        } elseif ($row['document_type']==='Nonformalized' && !$row['is_invoice']
            && ($row['is_invoice']===null || $row['retry_at']!==null) && preg_match('/\.pdf$/iu',$row['filename'])) {
            $result['pending']=true;
        }
    }
    return $result;
}

function diadoc_package_register_evaluate(array $invoice,array $package,int $deadline): array {
    if ($package['bills']!==1 || count($package['registers'])!==1) return ['reason'=>'ambiguous_package'];
    if ($package['pending']) return ['reason'=>'package_recognition_pending'];
    $register=$package['registers'][0];
    if ($register['partner']!==$invoice['partner'] || $register['is_invoice']) return ['reason'=>'package_sender_conflict'];
    $file=diadoc_separate_register_original($invoice,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT);
    if ($file===null) return ['reason'=>'unreadable_invoice'];
    $reference=diadoc_invoice_document_reference($invoice);
    $text='';
    if (diadoc_invoice_is_pdf($file['bytes'])) {
        $text=diadoc_register_pdf_text($file['bytes'],'-raw',1,$deadline);
        $printed=array_values(diadoc_invoice_printed_references($text));
        $sellers=diadoc_original_invoice_text($text)['sellers'];
        $total=diadoc_invoice_payable_total($text);
    } elseif (strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))==='xml'
        && ($document=diadoc_invoice_presentation_xml($file['bytes']))!==null
        && $document->namespaceURI===DIADOC_COMMERCEML_NAMESPACE) {
        $items=diadoc_commerceml_invoice_items($document);
        $text=implode("\n",array_column($items,'label'));
        $printed=array_filter([diadoc_commerceml_invoice_reference($document)]);
        $sellers=diadoc_commerceml_party_inns($document,'Продавец');
        $total=$items ? array_sum(array_column($items,'amountMinor')) : null;
    } else return ['reason'=>'unreadable_invoice'];
    $expected=diadoc_package_invoice_register_reference($text);
    $metadataTotal=diadoc_invoice_register_meta_total($invoice);
    if (hrtime(true)>=$deadline) return ['reason'=>'time_limit'];
    if ($reference===null || count($printed)!==1 || $printed[0]['number']!==$reference['number']
        || $printed[0]['date']!==$reference['date'] || $sellers!==[$invoice['seller_inn']] || $expected===null
        || $total===null || $total===0 || ($metadataTotal!==null && $metadataTotal!==$total)) return ['reason'=>'package_invoice_facts_conflict'];

    $original=diadoc_separate_register_original($register,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    if ($original===null) return ['reason'=>'unreadable_register'];
    $extension=strtolower(pathinfo($original['name'],PATHINFO_EXTENSION));
    $truncated=false;
    $facts=null;
    if ($extension==='pdf' && diadoc_invoice_is_pdf($original['bytes'])) {
        $registry=diadoc_register_pdf_text($original['bytes'],'-layout',10,$deadline);
        if (diadoc_referenced_pdf_register_filename($original['name'])!==null) {
            $bbox=diadoc_register_pdf_text($original['bytes'],'-bbox',2,$deadline);
            if ($bbox==='' || $registry==='') return ['reason'=>hrtime(true)>=$deadline ? 'time_limit' : 'retry_pdf_coordinates'];
            $facts=diadoc_referenced_pdf_register_facts($original['name'],$registry,$bbox);
            if ($facts!==null) {
                $buyer=diadoc_referenced_pdf_register_party($text,'покупатель');
                $seller=diadoc_referenced_pdf_register_party($text,'поставщик');
                if ($seller!==$facts['sellerInn'] || $buyer!==$facts['buyerInn']) {
                    return ['reason'=>'package_register_parties_conflict'];
                }
                if (!diadoc_referenced_pdf_register_matches($facts,$reference,$expected) || diadoc_rate_currency_text($text)!==true) {
                    return ['reason'=>'package_register_facts_conflict'];
                }
                unset($facts['services'],$facts['sellerInn'],$facts['buyerInn']);
                $facts['referencedPdfVersion']=DIADOC_REFERENCED_PDF_REGISTER_VERSION;
            }
        } else {
            $numbered=diadoc_package_numbered_pdf_register($registry);
            if ($numbered!==null) {
                if ($numbered['seller']!==diadoc_transport_invoice_party($text,'поставщик')
                    || $numbered['buyer']!==diadoc_transport_invoice_party($text,'покупатель')) return ['reason'=>'package_register_parties_conflict'];
                unset($numbered['services'],$numbered['seller'],$numbered['buyer']);
            }
            $facts=$numbered??diadoc_package_pdf_register_facts($registry)??diadoc_package_period_register_facts($registry,$total);
        }
    } elseif (in_array($extension,['xls','xlsx'],true)) {
        $book=$extension==='xlsx' ? diadoc_invoice_presentation_xlsx($original['bytes'],$truncated)
            : (($stream=diadoc_invoice_presentation_workbook_stream($original['bytes']))===null
                ? [] : diadoc_invoice_presentation_xls($stream,$truncated));
        $facts=diadoc_package_workbook_register_facts($book)??diadoc_package_dated_workbook_facts($book,$total);
        if ($facts===null && !$truncated && $extension==='xlsx' && $invoice['seller_inn']===DIADOC_CHASOVSKIKH_REGISTER_INN
            && isset($expected['number'],$expected['date']) && diadoc_rate_currency_text($text)===true) {
            $parts=diadoc_chasovskikh_workbook_facts($book,$total);
            if ($parts!==null && diadoc_chasovskikh_register_link($invoice,$register)) {
                unset($parts['services']);
                $facts=$parts+['chasovskikhWorkbookVersion'=>DIADOC_CHASOVSKIKH_REGISTER_VERSION];
            }
        }
    }
    if (hrtime(true)>=$deadline) return ['reason'=>'time_limit'];
    if (isset($expected['number']) && array_key_exists('year',$expected) && $expected['year']===null) {
        $expected['year']=substr($reference['date'],0,4);
    }
    if (isset($facts['containers']) && preg_match('~\bавтоперевозка\s+контейнеров\s*\(\h*(\d+)\h+шт\.?\h*\)~iu',$text,$count)) {
        $listed=array_values(array_unique(array_column(carrier_inbox_text_trip_lines($text),'container')));
        if ((int)$count[1]!==count($listed) || count($listed)!==$facts['rows']
            || array_diff($listed,$facts['containers'])) return ['reason'=>'package_register_containers_conflict'];
    }
    if ($truncated || $facts===null || array_diff_assoc($expected,array_intersect_key($facts,$expected))!==[] || $facts['totalMinor']!==$total) {
        return ['reason'=>'package_register_facts_conflict'];
    }
    return ['reason'=>'linked','register'=>$register,'archiveMember'=>$original['member'],'facts'=>$facts,
        'registerDigest'=>diadoc_invoice_content_digest($original['bytes'])];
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
            AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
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
        $hash=diadoc_invoice_content_digest($file['bytes']);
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

function diadoc_separate_numbered_workbooks(array $invoice): array {
    $partner=carrier_inbox_partner_expr();
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.fingerprint,m.archive_version,m.pending,
        d.payload->>'$.FileName' AS filename
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.box_id=? AND d.document_number='' AND $partner=? AND d.message_id<>?
          AND d.document_direction='Inbound' AND d.document_type='Nonformalized'
          AND REGEXP_LIKE(d.payload->>'$.FileName','^реестр[[:space:]].*[(][0-9]+[)][.]xlsx$','i')
          AND COALESCE(d.payload->>'$.ParentEntityId','null') IN ('','null')
          AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
          AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')
          AND COALESCE(d.payload->>'$.RevocationStatus','')<>'RevocationAccepted'
        ORDER BY d.id",[$invoice['box_id'],$invoice['partner'],$invoice['message_id']])->fetchAll();
    return array_map(static function(array $row): array {
        $path=diadoc_invoice_connection_archive_path($row);
        return $row+['available'=>!$row['pending'] && $path!==null && is_file($path)];
    },$rows);
}

function diadoc_separate_numbered_workbook_evaluate(array $invoice,array $candidates,int $deadline): array {
    $original=diadoc_separate_register_original($invoice,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT);
    if ($original===null || !diadoc_invoice_is_pdf($original['bytes'])) return ['reason'=>'unreadable_invoice'];
    $expected=diadoc_numbered_register_invoice_facts(diadoc_register_pdf_text($original['bytes'],'-raw',1,$deadline));
    if (hrtime(true)>=$deadline) return ['reason'=>'time_limit'];
    if ($expected===null) return ['reason'=>'no_candidate'];
    $reference=diadoc_invoice_document_reference($invoice);
    if ($reference===null || $expected['invoiceNumber']!==$reference['number']
        || $expected['invoiceDate']!==$reference['date'] || $expected['sellerInn']!==$invoice['seller_inn']) {
        return ['reason'=>'unreadable_invoice'];
    }
    $metadataTotal=diadoc_invoice_register_meta_total($invoice);
    if ($metadataTotal!==null && $metadataTotal!==$expected['totalMinor']) return ['reason'=>'invoice_amount_conflict'];
    $linked=null;
    foreach ($candidates as $candidate) {
        if (hrtime(true)>=$deadline) return ['reason'=>'time_limit'];
        if (!str_ends_with(mb_strtolower($candidate['filename']),'('.$expected['registerNumber'].').xlsx')) continue;
        if (!$candidate['available']) return ['reason'=>'archive_pending'];
        $file=diadoc_separate_register_original($candidate,DIADOC_PRESENTATION_WORKBOOK_BYTES);
        if ($file===null || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='xlsx') return ['reason'=>'unreadable_register'];
        $truncated=false;
        $book=diadoc_invoice_presentation_xlsx($file['bytes'],$truncated);
        $facts=$truncated ? null : diadoc_numbered_workbook_facts($book);
        if ($facts===null) return ['reason'=>'unreadable_or_inconsistent_register'];
        if ($facts['invoiceNumber']!==$expected['invoiceNumber'] || $facts['invoiceDate']!==$expected['invoiceDate']) continue;
        foreach (['registerNumber','seller','buyer','totalMinor'] as $field) {
            if ($facts[$field]!==$expected[$field]) return ['reason'=>'register_facts_conflict'];
        }
        if ($linked!==null) return ['reason'=>'ambiguous_registers'];
        $linked=['reason'=>'linked','register'=>$candidate,'archiveMember'=>$file['member'],
            'facts'=>$expected+['rows'=>$facts['rows']],'registerDigest'=>diadoc_invoice_content_digest($file['bytes'])];
    }
    return hrtime(true)>=$deadline ? ['reason'=>'time_limit'] : ($linked??['reason'=>'no_candidate']);
}

function diadoc_separate_register_batch(int $limit=40,int $timeBudget=25): array {
    $partner=carrier_inbox_partner_expr();
    $resolved=DIADOC_REGISTER_IN_PACKAGE|DIADOC_REGISTER_PACKAGE_CHECKED|DIADOC_REGISTER_AMBIGUOUS;
    $separate="(TRIM(d.document_number)<>'' AND (r.register_flags & ".DIADOC_REGISTER_REQUESTED.")<>0)";
    $hasPackage="EXISTS (SELECT 1 FROM diadoc_documents part WHERE part.box_id=d.box_id AND part.message_id=d.message_id
            AND part.id<>d.id AND part.document_direction='Inbound' AND part.document_type='Nonformalized'
            AND (LOWER(part.payload->>'$.Title') LIKE 'реестр%' OR LOWER(part.payload->>'$.FileName') LIKE 'реестр%'
                OR LOWER(part.payload->>'$.FileName') LIKE 'reestr%'
                OR REGEXP_LIKE(COALESCE(part.payload->>'$.FileName',''),?, 'i'))
            AND COALESCE(part.payload->>'$.ParentEntityId','null') IN ('','null')
            AND COALESCE(part.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND COALESCE(part.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(part.payload->>'$.IsTest','false') NOT IN ('true','1'))";
    $rows=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.fingerprint,d.document_number,d.document_date,d.document_type,
        d.payload->'$.Metadata' AS document_metadata,d.payload->'$.ProformaInvoiceMetadata' AS proforma_metadata,
        $partner AS partner,m.archive_version,r.seller_inn,r.invoice_title,s.input_signature,$hasPackage AS has_package,$separate AS has_separate,
        s.register_id AS previous_register,s.register_archive_version AS previous_register_version
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version
            AND r.recognition_version BETWEEN ".DIADOC_ORIGINAL_INVOICE_SUPPORTED_VERSION." AND ".DIADOC_ORIGINAL_INVOICE_RECOGNITION_VERSION."
        LEFT JOIN diadoc_invoice_separate_registers s ON s.invoice_id=d.id
        WHERE r.is_invoice=1 AND r.seller_conflict=0 AND r.seller_inn IS NOT NULL AND m.pending=0
            AND COALESCE(s.evidence->>'$.scope','')<>'verified_pdf'
            AND (r.register_flags & $resolved)=0
            AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND ($separate OR $hasPackage)"
            ." AND ".diadoc_original_invoice_candidate_condition()."
        ORDER BY d.id",[DIADOC_NUMBERED_PDF_REGISTER_FILENAME,DIADOC_NUMBERED_PDF_REGISTER_FILENAME])->fetchAll();
    $exclusions=diadoc_invoice_exclusions();
    $deadline=hrtime(true)+$timeBudget*1_000_000_000;
    $result=['processed'=>0,'linked'=>0,'review'=>0];
    foreach ($rows as $invoice) {
        if ($result['processed']>=$limit || hrtime(true)>=$deadline) break;
        if (integration_diadoc_id($invoice['partner'])===null || in_array(true,diadoc_invoice_exclusion_state($exclusions,(int)$invoice['id'],$invoice['seller_inn']),true)) continue;
        $path=diadoc_invoice_connection_archive_path($invoice);
        if ($path===null || !is_file($path)) continue;
        $package=$invoice['has_package'] ? diadoc_package_register_candidates($invoice) : null;
        $candidates=$invoice['has_separate'] ? diadoc_separate_register_candidates($invoice) : [];
        $numbered=$invoice['has_separate'] && !$candidates && $package===null ? diadoc_separate_numbered_workbooks($invoice) : [];
        $signatureParts=[DIADOC_SEPARATE_REGISTER_CHECK_VERSION,$invoice['fingerprint'],$invoice['archive_version'],
            $invoice['seller_inn'],$invoice['invoice_title'],$candidates];
        if ($package!==null) {
            $signatureParts[]=['package',$package];
            if ($invoice['seller_inn']===DIADOC_CHASOVSKIKH_REGISTER_INN) {
                $signatureParts[]=['chasovskikh_workbook',DIADOC_CHASOVSKIKH_REGISTER_VERSION];
            }
            if (array_any($package['registers'],static fn(array $row): bool=>diadoc_referenced_pdf_register_filename($row['filename'])!==null)) {
                $signatureParts[]=['referenced_pdf',DIADOC_REFERENCED_PDF_REGISTER_VERSION];
            }
        }
        if ($numbered) $signatureParts[]=['numbered_workbook',$numbered];
        $signature=hash('sha256',wjson($signatureParts));
        if ($signature===$invoice['input_signature']) continue;
        DiadocPdfIndex::checkpoint();
        $check=$numbered ? diadoc_separate_numbered_workbook_evaluate($invoice,$numbered,$deadline)
            : diadoc_separate_register_evaluate($invoice,$candidates,$deadline);
        $scope=$numbered ? 'numbered_workbook' : null;
        if ($package!==null && $check['reason']!=='time_limit') {
            $packageCheck=diadoc_package_register_evaluate($invoice,$package,$deadline);
            if ($packageCheck['reason']==='time_limit') break;
            if ($packageCheck['reason']==='retry_pdf_coordinates') continue;
            if ($check['reason']==='linked' && $packageCheck['reason']==='linked'
                && !hash_equals($check['registerDigest'],$packageCheck['registerDigest'])) {
                $check=['reason'=>'competing_registers'];
                $scope='package';
            } elseif ($check['reason']!=='linked') {
                $check=$packageCheck;
                $scope='package';
            }
        }
        if (DiadocPdfIndex::incomplete()) continue;
        if ($check['reason']==='time_limit') break;
        $register=$check['register']??null;
        $allCandidates=[...$candidates,...$numbered,...($package['registers']??[])];
        $evidence=['reason'=>$check['reason'],'candidates'=>array_map('intval',array_column($allCandidates,'id'))];
        if ($scope!==null) $evidence['scope']=$scope;
        if ($register!==null) $evidence['facts']=$check['facts'];
        if ($register!==null && $scope==='numbered_workbook') {
            $evidence['invoiceFingerprint']=$invoice['fingerprint'];
            $evidence['registerFingerprint']=$register['fingerprint'];
        }
        wquery("INSERT INTO diadoc_invoice_separate_registers (invoice_id,invoice_archive_version,input_signature,seller_inn,
            register_id,register_archive_version,archive_member,evidence,checked_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)) AS incoming
            ON DUPLICATE KEY UPDATE
                invoice_archive_version=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.invoice_archive_version,incoming.invoice_archive_version),
                input_signature=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.input_signature,incoming.input_signature),
                seller_inn=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.seller_inn,incoming.seller_inn),
                register_id=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.register_id,incoming.register_id),
                register_archive_version=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.register_archive_version,incoming.register_archive_version),
                archive_member=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.archive_member,incoming.archive_member),
                checked_at=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.checked_at,incoming.checked_at),
                evidence=IF(diadoc_invoice_separate_registers.evidence->>'$.scope'='verified_pdf',
                    diadoc_invoice_separate_registers.evidence,incoming.evidence)",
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

function diadoc_verified_pdf_claims(array $invoiceIds): array {
    if (!$invoiceIds) return [];
    return array_fill_keys(wquery("SELECT invoice_id FROM diadoc_invoice_separate_registers
        WHERE invoice_id IN (".implode(',',array_fill(0,count($invoiceIds),'?')).") AND evidence->>'$.scope'='verified_pdf'",
        $invoiceIds)->fetchAll(PDO::FETCH_COLUMN),true);
}

function diadoc_separate_register_matches(array $requests): array {
    if (!$requests) return [];
    $sourcePartner=carrier_inbox_partner_expr('source');
    $registerPartner=carrier_inbox_partner_expr();
    return array_column(wquery("SELECT s.invoice_id,d.id,d.box_id,d.message_id,d.entity_id,s.register_archive_version AS archive_version,s.archive_member,
            s.evidence->>'$.facts.totalMinor' AS verified_total,s.evidence->>'$.scope' AS register_scope,
            s.evidence->>'$.facts.referencedPdfVersion' AS referenced_pdf_version,
            s.evidence->>'$.facts.chasovskikhWorkbookVersion' AS chasovskikh_workbook_version
        FROM JSON_TABLE(?, '$[*]' COLUMNS (invoice_id BIGINT UNSIGNED PATH '$.id',
            invoice_version CHAR(64) PATH '$.version',seller_inn VARCHAR(12) PATH '$.inn')) AS q
        JOIN diadoc_invoice_separate_registers s ON s.invoice_id=q.invoice_id
            AND s.invoice_archive_version=CONVERT(q.invoice_version USING ascii) COLLATE ascii_bin
            AND s.seller_inn=CONVERT(q.seller_inn USING ascii) COLLATE ascii_bin
        JOIN diadoc_documents source ON source.id=s.invoice_id
        JOIN diadoc_messages source_message ON source_message.box_id=source.box_id AND source_message.message_id=source.message_id
        JOIN diadoc_documents d ON d.id=s.register_id AND d.box_id=source.box_id AND $registerPartner=$sourcePartner
            AND ((d.message_id=source.message_id AND s.evidence->>'$.scope'='package')
                OR (d.message_id<>source.message_id AND BINARY d.document_number=BINARY source.document_number
                    AND COALESCE(s.evidence->>'$.scope','') NOT IN ('numbered_workbook','verified_pdf'))
                OR (d.message_id<>source.message_id AND d.document_number='' AND s.evidence->>'$.scope'='numbered_workbook'
                    AND s.evidence->>'$.invoiceFingerprint'=source.fingerprint AND s.evidence->>'$.registerFingerprint'=d.fingerprint
                    AND COALESCE(d.payload->>'$.RevocationStatus','')<>'RevocationAccepted')
                OR (d.message_id<>source.message_id AND s.evidence->>'$.scope'='verified_pdf'
                    AND s.evidence->>'$.invoiceFingerprint'=source.fingerprint AND s.evidence->>'$.registerFingerprint'=d.fingerprint
                    AND s.invoice_archive_version=source_message.archive_version AND source_message.pending=0
                    AND source.document_direction='Inbound'
                    AND COALESCE(source.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
                    AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
                    AND COALESCE(source.payload->>'$.IsDeleted','false') NOT IN ('true','1')
                    AND COALESCE(d.payload->>'$.ParentEntityId','null') IN ('','null')))
        JOIN diadoc_messages m ON m.box_id=d.box_id AND m.message_id=d.message_id AND m.archive_version=s.register_archive_version
        WHERE source_message.pending=0 AND m.pending=0 AND source.document_direction='Inbound'
            AND COALESCE(source.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND COALESCE(source.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(source.payload->>'$.IsTest','false') NOT IN ('true','1')
            AND d.document_direction='Inbound' AND d.document_type='Nonformalized'
            AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')",
        [json_encode(array_values($requests),JSON_THROW_ON_ERROR)])->fetchAll(),null,'invoice_id');
}

function diadoc_package_register_reviews(array $invoices): array {
    if (!$invoices) return [];
    $current=array_column($invoices,'archive_version','id');
    $ids=array_keys($current);
    $rows=wquery("SELECT invoice_id,invoice_archive_version FROM diadoc_invoice_separate_registers
        WHERE invoice_id IN (".implode(',',array_fill(0,count($ids),'?')).") AND register_id IS NULL
          AND evidence->>'$.scope'='package'",$ids)->fetchAll();
    $reviews=[];
    foreach ($rows as $row) {
        if ($current[$row['invoice_id']]===$row['invoice_archive_version']) $reviews[(int)$row['invoice_id']]=true;
    }
    return $reviews;
}
