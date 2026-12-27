<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTripMargin.php';
require_once __DIR__.'/WorkspaceDiadocSeparateRegisters.php';
require_once __DIR__.'/WorkspaceDiadocRegisterDecision.php';

const DIADOC_REGISTER_REQUESTED=1;
const DIADOC_REGISTER_IN_PACKAGE=2;
const DIADOC_REGISTER_PACKAGE_CHECKED=4;
const DIADOC_REGISTER_AMBIGUOUS=8;

function diadoc_invoice_mentions_register(string $text): bool {
    return preg_match('~(?:\b(?:согласно|по)\s+(?:прилагаем(?:ого|ому|ым)|приложенн(?:ого|ому|ым))\s+реестр[ауом]*\b'
        .'|\bреестр(?:\s+к\s+(?:настоящему\s+)?сч[её]ту)?\s+прилагается\b'
        .'|\b(?:согласно|по)\s+реестр[ау]\s*(?:№|(?:от|за|с)\s+\d|за\s+период\s+с\s+\d))~iu',$text)===1;
}

const DIADOC_INVOICE_REFERENCE='(?<number>[\p{L}\d][\p{L}\d./-]{0,79})\h+от\h+'
    .'(?<day>\d{1,2})(?:\.(?<numeric_month>\d{1,2})\.|\h+(?<written_month>[а-яё]+)\h+)(?<year>\d{4})(?!\d)';

function diadoc_invoice_reference_date(array $fields): ?string {
    $months=['января'=>1,'февраля'=>2,'марта'=>3,'апреля'=>4,'мая'=>5,'июня'=>6,
        'июля'=>7,'августа'=>8,'сентября'=>9,'октября'=>10,'ноября'=>11,'декабря'=>12];
    $month=$fields['numeric_month']!=='' ? (int)$fields['numeric_month'] : ($months[mb_strtolower($fields['written_month'])]??0);
    $day=(int)$fields['day'];
    $year=(int)$fields['year'];
    return checkdate($month,$day,$year) ? sprintf('%04d-%02d-%02d',$year,$month,$day) : null;
}

function diadoc_invoice_register_reference(string $text): ?array {
    if (preg_match_all('~^\h*реестр\h+к\h+сч[её]ту\h+№\h*'.DIADOC_INVOICE_REFERENCE.'~imu',$text,$references,PREG_SET_ORDER)!==1) return null;
    $date=diadoc_invoice_reference_date($references[0]);
    return $date===null ? null : ['number'=>mb_strtoupper($references[0]['number']),'date'=>$date];
}

function diadoc_invoice_printed_references(string $text): array {
    preg_match_all('~^\h*(?<title>сч[её]т\h*(?:на\h+оплату\h*)?№\h*'.DIADOC_INVOICE_REFERENCE.'[^\r\n]{0,60})~imu',
        $text,$headings,PREG_SET_ORDER);
    $references=[];
    foreach ($headings as $heading) {
        $day=diadoc_invoice_reference_date($heading);
        if ($day===null) continue;
        $number=mb_strtoupper($heading['number']);
        $references[$number."\0".$day]=['number'=>$number,'date'=>$day,'title'=>trim($heading['title'])];
    }
    return $references;
}

function diadoc_invoice_document_reference(array $row): ?array {
    $formal=in_array($row['document_type'],['ProformaInvoice','XmlProformaInvoice'],true);
    $number=trim($row['document_number']??'');
    $structured=$formal && preg_match('~^[\p{L}\d][\p{L}\d./-]{0,79}$~uD',$number)
        ? ['number'=>mb_strtoupper($number),'date'=>$row['document_date']] : null;
    if (preg_match('~^\h*сч[её]т\h*(?:на\h+оплату\h*)?№\h*'.DIADOC_INVOICE_REFERENCE.'~iu',$row['invoice_title']??'',$heading)) {
        $date=diadoc_invoice_reference_date($heading);
        if ($date===null) return null;
        $printed=['number'=>mb_strtoupper($heading['number']),'date'=>$date];
        return $structured===null || $structured===$printed ? $printed : null;
    }
    return $structured;
}

function diadoc_invoice_register_total(string $text): ?int {
    if (preg_match_all('~^\h*итого\h*:?\h*([\d\h]+[,.]\d{2})\h*(?:руб\.?|р\.?)?\h*\r?$~imu',$text,$totals)!==1) return null;
    return diadoc_invoice_register_minor($totals[1][0]);
}

function diadoc_invoice_register_minor(mixed $value): ?int {
    $minor=workspace_trip_amount_minor($value);
    return $minor!==null && $minor>=0 ? $minor : null;
}

function diadoc_invoice_metadata_total(array $payload): ?int {
    $metadata=$payload['Metadata']??[];
    foreach (is_array($metadata) ? $metadata : [] as $item) {
        if (is_array($item) && ($item['Key']??null)==='TotalSum') return diadoc_invoice_register_minor($item['Value']??null);
    }
    return diadoc_invoice_register_minor($payload['ProformaInvoiceMetadata']['Total']??null);
}

function diadoc_invoice_register_sellers(ZipArchive $zip,array $row,array $payload,array $reference): array {
    $sellers=$reference['seller']===null ? [] : [$reference['seller']];
    $linked=[];
    $documents=$payload['InitialDocumentIds']??[];
    foreach (is_array($documents) ? $documents : [] as $document) {
        if (!is_array($document)) continue;
        $id=integration_diadoc_id($document['EntityId']??null);
        if ($id!==null && integration_diadoc_id($document['MessageId']??null)===$row['message_id']) $linked[$id]=true;
    }
    if (!$linked) return $sellers;
    $manifest=$zip->getFromName('diadoc-message.json',2_000_000);
    if (!is_string($manifest)) return $sellers;
    $entities=json_decode($manifest,true)['Entities']??[];
    $date=(new DateTimeImmutable($reference['date']))->format('d.m.Y');
    foreach ($entities as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        $info=$entity['DocumentInfo']??[];
        if (!isset($linked[$id]) || ($entity['AttachmentType']??null)!=='UniversalTransferDocument'
            || mb_strtoupper(trim((string)($info['DocumentNumber']??'')))!==$reference['number']
            || ($info['DocumentDate']??null)!==$date) continue;
        array_push($sellers,...diadoc_original_invoice_metadata_sellers($info));
    }
    return array_values(array_unique(array_filter($sellers,'diadoc_original_invoice_inn_checksum')));
}

function diadoc_invoice_payable_total(string $text): ?int {
    if (preg_match_all('~^\h*(?:всего|итого)\h+к\h+оплате\h*:?\h*([\d\h]+(?:[,.]\d{1,2})?)\h*(?:руб\.?|р\.?|₽)?\h*\r?$~imu',
        $text,$amounts)!==1) return null;
    return diadoc_invoice_register_minor($amounts[1][0]);
}

function diadoc_invoice_workbook_register_reference(array $sheets): ?array {
    $registers=array_values(array_filter($sheets,static fn(array $sheet): bool=>mb_strtolower(trim($sheet['name']))==='реестр'));
    if (count($registers)!==1) return null;
    $references=$totals=$sellers=[];
    foreach ($registers[0]['rows'] as $cells) {
        $line=trim(implode(' ',$cells));
        if (!$references && preg_match_all('~\bИНН\h*[:№]?\h*(\d{12}|\d{10})(?!\d)~iu',$line,$inns)) {
            array_push($sellers,...array_filter($inns[1],'diadoc_original_invoice_inn_checksum'));
        }
        if (preg_match('~\b(реестр\h+к\h+сч[её]ту\h+№.*)$~iuD',$line,$heading)) {
            $reference=diadoc_invoice_register_reference($heading[1]);
            if ($reference!==null) $references[]=$reference;
        }
        if (preg_match('~^итого\h*:?\h+((?:[0-9][\d\h]*)(?:[,.]\d{1,2})?)$~iuD',$line,$amount)) {
            $total=diadoc_invoice_register_minor($amount[1]);
            if ($total!==null) $totals[]=$total;
        }
    }
    $sellers=array_values(array_unique($sellers));
    return count($references)===1 && count($totals)===1 && count($sellers)===1
        ? $references[0]+['total'=>$totals[0],'seller'=>$sellers[0]] : null;
}

function diadoc_invoice_workbook_register(ZipArchive $zip,string $name,string $bytes,int $index,?int $deadline): ?array {
    if (!preg_match('~^\h*реестр\h+к\h+сч[её]ту\h+№~iu',$name)) return null;
    [$members,$parents]=workspace_carrier_register_diadoc_members($zip,PHP_INT_MAX);
    $bills=$registers=[];
    foreach ($members as $slot=>[$size,$filename,$entity]) {
        if (isset($parents[$entity])) continue;
        if (preg_match('~\.pdf$~iD',$filename)) $bills[$slot]=[$size,$filename,$entity];
        if (preg_match('~\.xlsx?$~iD',$filename)) $registers[]=$slot;
    }
    if (count($bills)!==1 || $registers!==[$index]) return null;
    $workbook=diadoc_invoice_presentation_workbook_stream($bytes);
    if ($workbook===null) return null;
    $reference=diadoc_invoice_workbook_register_reference(diadoc_invoice_presentation_xls($workbook));
    if ($reference===null) return null;
    [$size,$filename,$target]=reset($bills);
    if ($size>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT) return null;
    $pdf=DiadocPdfIndex::member($zip,array_key_first($bills));
    if ($pdf===false || !diadoc_invoice_is_pdf($pdf)) return null;
    $invoice=$pdf instanceof DiadocPdfReading
        ? $pdf->invoice()
        : diadoc_original_invoice_file($filename,$pdf,deadline:$deadline);
    $identified=count($invoice['printed_references'])===1 ? reset($invoice['printed_references']) : null;
    if (!$invoice['contrary'] && $identified!==null && $identified['number']===$reference['number'] && $identified['date']===$reference['date']
        && $invoice['sellers']===[$reference['seller']] && $invoice['payable_total']===$reference['total']) {
        return $reference+['index'=>$index,'target'=>$target];
    }
    return null;
}

function diadoc_invoice_register_store(array $row,?array $register): void {
    $partner=integration_diadoc_id($row['partner']??null);
    if ($register===null || $partner===null) {
        wquery('DELETE FROM diadoc_invoice_registers WHERE document_id=?',[(int)$row['id']]);
        return;
    }
    wquery('INSERT INTO diadoc_invoice_registers (document_id,archive_version,box_id,partner_box_id,invoice_number,invoice_date,
        seller_inn,total_minor,archive_member,target_entity_id) VALUES (?,?,?,?,?,?,?,?,?,?) AS incoming ON DUPLICATE KEY UPDATE
        archive_version=incoming.archive_version,box_id=incoming.box_id,partner_box_id=incoming.partner_box_id,
        invoice_number=incoming.invoice_number,invoice_date=incoming.invoice_date,seller_inn=incoming.seller_inn,
        total_minor=incoming.total_minor,archive_member=incoming.archive_member,target_entity_id=incoming.target_entity_id',
        [(int)$row['id'],$row['archive_version'],$row['box_id'],$partner,$register['number'],$register['date'],
            $register['seller'],$register['total'],$register['index'],$register['target']??null]);
}

function diadoc_invoice_package_document_ids(array $documents,string $message): ?array {
    $entities=[];
    foreach ($documents as $document) {
        if (!is_array($document) || integration_diadoc_id($document['MessageId']??null)!==$message) return null;
        $id=integration_diadoc_id($document['EntityId']??null);
        if ($id===null || isset($entities[$id])) return null;
        $entities[$id]=true;
    }
    return array_keys($entities);
}

function diadoc_invoice_package_upd_register(array $invoice,array $manifest,string $inn,?int $total,?Closure $equivalent=null,
    ?Closure $verifiedWorkbook=null,?Closure $verifiedPdf=null): array {
    if (integration_diadoc_id($manifest['MessageId']??null)!==$invoice['message_id']) return [false,null,false];
    $byId=[];
    foreach ($manifest['Entities']??[] as $entity) {
        $id=integration_diadoc_id($entity['EntityId']??null);
        if ($id===null || isset($byId[$id])) return [true,null,false];
        $byId[$id]=$entity;
    }
    $bill=$byId[$invoice['entity_id']]??[];
    $links=$bill['DocumentInfo']['InitialDocumentIds']??[];
    if (!is_array($links)) return [true,null,false];
    $initial=diadoc_invoice_package_document_ids($links,$invoice['message_id']);
    if (!$initial) return [false,null,false];
    if (count($initial)!==1) return [true,null,false];
    $upd=$byId[$initial[0]]??[];
    if (($upd['AttachmentType']??null)!=='UniversalTransferDocument') return [false,null,false];
    $subordinates=$upd['DocumentInfo']['SubordinateDocumentIds']??[];
    if (!is_array($subordinates)) return [true,null,false];
    $source=diadoc_invoice_package_document_ids($subordinates,$invoice['message_id']);
    if ($source===null || !in_array($invoice['entity_id'],$source,true)) return [true,null,false];
    if (count($source)!==2) {
        $candidates=array_values(array_filter($source,static fn(string $id): bool=>$id!==$invoice['entity_id']
            && isset($byId[$id]) && diadoc_invoice_package_register_file($byId[$id],$invoice['message_id'],$initial)));
        if ($equivalent!==null && count($source)===3 && count($candidates)===2) {
            foreach ($candidates as $candidate) {
                $explicit=diadoc_invoice_register_reference((string)($byId[$candidate]['DocumentInfo']['Title']??''));
                if ($explicit!==null && $explicit!==diadoc_invoice_document_reference($invoice)) return [true,null,true];
            }
            $sellers=diadoc_original_invoice_metadata_sellers($upd['DocumentInfo']);
            $updTotal=diadoc_invoice_metadata_total($upd['DocumentInfo']);
            if ((!$sellers || $sellers===[$inn]) && ($total===null || $updTotal===null || $total===$updTotal)) {
                $chosen=$equivalent($candidates,$updTotal);
                if (in_array($chosen,$candidates,true)) return [true,$chosen,false];
            }
        }
        return [true,null,(bool)$candidates];
    }
    $id=($source[0]===$invoice['entity_id'] ? $source[1] : $source[0]);
    $register=$byId[$id]??[];
    if (!diadoc_invoice_package_register_file($register,$invoice['message_id'],$initial,false)) return [true,null,false];
    $title=(string)($register['DocumentInfo']['Title']??'');
    $explicit=diadoc_invoice_register_reference($title);
    if ($explicit!==null && $explicit!==diadoc_invoice_document_reference($invoice)) return [true,null,false];
    $sellers=diadoc_original_invoice_metadata_sellers($upd['DocumentInfo']);
    $updTotal=diadoc_invoice_metadata_total($upd['DocumentInfo']);
    if (($sellers && $sellers!==[$inn]) || ($total!==null && $updTotal!==null && $total!==$updTotal)) return [true,null,false];
    $knownWorkbook=$verifiedWorkbook!==null && $verifiedWorkbook($id,$upd,$updTotal);
    if ($knownWorkbook || diadoc_invoice_package_register_file($register,$invoice['message_id'],$initial)) return [true,$id,false];
    return [true,$verifiedPdf!==null && $verifiedPdf($id,$initial[0]) ? $id : null,false];
}

function diadoc_invoice_package_register_file(array $entity,string $message,array $initial,bool $requireName=true): bool {
    $links=$entity['DocumentInfo']['InitialDocumentIds']??[];
    if (($entity['EntityType']??null)!=='Attachment' || ($entity['AttachmentType']??null)!=='Nonformalized'
        || !empty($entity['ParentEntityId']) || !is_array($links)
        || diadoc_invoice_package_document_ids($links,$message)!==$initial) return false;
    return !$requireName || diadoc_invoice_register_attachment_name((string)($entity['FileName']??''))
        || diadoc_invoice_register_attachment_name((string)($entity['DocumentInfo']['Title']??''));
}

function diadoc_invoice_register_attachment_name(string $text): bool {
    return preg_match('~^\s*(?:реестр(?:[^\p{L}\d]|$)|reestr[_ -]ot[_ -]\d{2}\.\d{2}\.\d{4}\.xlsx?$)~iu',$text)===1;
}

function diadoc_invoice_direct_register(array $invoice,ZipArchive $zip): array {
    $registries=[];
    foreach (diadoc_invoice_connection_members($invoice,$zip) as $index=>$member) {
        if (!$member[2] && diadoc_invoice_register_attachment_name($member[1])
            && diadoc_invoice_presentation_kind($zip,$index,$member)!==null) $registries[]=$index;
    }
    if (!$registries) return [false,null,false];
    if (count($registries)!==1) return [true,null,true];
    [$members]=workspace_carrier_register_diadoc_members($zip,PHP_INT_MAX);
    $index=$registries[0];
    return [true,['archive_member'=>$index,'entity_id'=>$members[$index][2],'is_attachment'=>true]+$invoice,false];
}

function diadoc_invoice_package_equivalent_terminal_register(array $invoice,ZipArchive $zip,array $candidates,
    string $inn,?int $total,?int $updTotal,int $deadline): ?string {
    require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
    $variants=[];
    foreach ([$invoice['entity_id'],...$candidates] as $entity) {
        $row=['entity_id'=>$entity]+$invoice;
        $roots=array_filter(diadoc_invoice_connection_members($row,$zip,DIADOC_PRESENTATION_WORKBOOK_BYTES),
            static fn(array $member): bool=>$member[2]);
        if (count($roots)!==1) return null;
        $index=array_key_first($roots);
        $extension=strtolower(pathinfo($roots[$index][1],PATHINFO_EXTENSION));
        $bytes=DiadocPdfIndex::member($zip,$index);
        if ($bytes===false) return null;
        if ($entity===$invoice['entity_id']) {
            if ($extension!=='pdf' || !diadoc_invoice_is_pdf($bytes)) return null;
            $facts=terminal_invoice_pdf_parties(diadoc_register_pdf_text($bytes,'-raw',1,$deadline),$inn);
            if ($facts===null || ($total!==null && $facts['totalMinor']!==$total)
                || ($updTotal!==null && $facts['totalMinor']!==$updTotal)) return null;
            $total=$facts['totalMinor'];
            $buyer=$facts['buyerInn'];
            continue;
        }
        if (isset($variants[$extension]) || !in_array($extension,['pdf','xlsx'],true)) return null;
        if ($extension==='pdf') {
            if (!diadoc_invoice_is_pdf($bytes)) return null;
            $lines=terminal_invoice_recognition_registry(diadoc_register_pdf_text($bytes,'-layout',10,$deadline),$inn,$buyer,$total);
            $keys=$lines===null ? null : terminal_invoice_registry_comparison_keys($lines);
        } else {
            $truncated=false;
            $book=diadoc_invoice_presentation_xlsx($bytes,$truncated);
            $keys=$truncated ? null : terminal_invoice_registry_workbook_keys($book,$inn,$buyer,$total);
        }
        if ($keys===null || hrtime(true)>=$deadline) return null;
        $variants[$extension]=[$entity,$keys];
    }
    return isset($variants['pdf'],$variants['xlsx']) && $variants['pdf'][1]===$variants['xlsx'][1] ? $variants['pdf'][0] : null;
}

function diadoc_invoice_package_closing_pdf_register(
    array $invoice,ZipArchive $zip,string $id,string $closingId,string $inn,?int $total,int $deadline
): bool {
    if (hrtime(true)>=$deadline || $total===null || $total<=0) return false;
    $entities=diadoc_invoice_support_entities($invoice,$zip);
    if (!isset($entities[$id],$entities[$closingId])
        || !diadoc_invoice_support_entity($entities[$id]) || !diadoc_invoice_support_entity($entities[$closingId])
        || diadoc_invoice_support_kind($entities[$id])!==null) return false;
    $closingRoot=diadoc_invoice_support_root(['entity_id'=>$closingId]+$invoice,$zip);
    $registerRoot=diadoc_invoice_support_root(['entity_id'=>$id]+$invoice,$zip);
    if ($closingRoot===null || $registerRoot===null
        || $closingRoot[1][0]>DIADOC_PRESENTATION_XML_BYTES || $registerRoot[1][0]>DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT
        || strtolower(pathinfo($registerRoot[1][1],PATHINFO_EXTENSION))!=='pdf') return false;
    $closingBytes=DiadocPdfIndex::member($zip,$closingRoot[0]);
    $registerBytes=DiadocPdfIndex::member($zip,$registerRoot[0]);
    if (!is_string($closingBytes) || $registerBytes===false || !diadoc_invoice_is_pdf($registerBytes)) return false;
    $upd=diadoc_invoice_support_upd($closingBytes);
    $facts=$upd===null ? null : diadoc_invoice_support_upd_facts($upd);
    if ($facts===null || $facts['seller']!==$inn || $facts['total']!==$total) return false;
    $holder=diadoc_invoice_support_holder($invoice,$zip,$deadline);
    if ($holder===null || $holder['buyer']!==$facts['buyer'] || $holder['total']!==$total) return false;
    $text=diadoc_register_pdf_text($registerBytes,'-raw',11,$deadline);
    return diadoc_package_pdf_closing_register_matches($text,$facts);
}

function diadoc_invoice_package_register(array $invoice,string $inn,?int $total,?ZipArchive $zip=null,?int $deadline=null): array {
    $initial=json_decode($invoice['initial_documents']??'[]',true);
    $owned=$zip===null;
    $zip??=diadoc_invoice_connection_open_archive($invoice);
    if ($zip===null) return [false,null,false];
    try {
        $direct=diadoc_invoice_direct_register($invoice,$zip);
        if ($direct[0] || !$initial) return $direct;
        $data=$zip->getFromName('diadoc-message.json',2_000_000);
        $manifest=is_string($data) ? json_decode($data,true) : null;
        if (!is_array($manifest)) return [false,null,false];
        $deadline??=hrtime(true)+4_000_000_000;
        $terminalWorkbook=null;
        $verifyWorkbook=null;
        $equivalentEntities=[];
        if (in_array($inn,['5009089644','7731179571'],true)) {
            require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
            $verifyWorkbook=static function(string $id,array $upd,?int $updTotal) use ($invoice,$zip,$inn,$deadline,&$terminalWorkbook): bool {
                $terminalWorkbook=terminal_invoice_linked_workbook($invoice,$zip,$id,$upd,$inn,$updTotal,$deadline);
                return $terminalWorkbook!==null;
            };
        }
        [$found,$id,$ambiguous]=diadoc_invoice_package_upd_register($invoice,$manifest,$inn,$total,
            static function(array $candidates,?int $updTotal) use ($invoice,$zip,$inn,$total,$deadline,&$equivalentEntities): ?string {
                $selected=diadoc_invoice_package_equivalent_terminal_register($invoice,$zip,$candidates,$inn,$total,$updTotal,$deadline);
                if ($selected!==null) $equivalentEntities=array_values(array_diff($candidates,[$selected]));
                return $selected;
            },$verifyWorkbook,
            static fn(string $id,string $closingId): bool=>
                diadoc_invoice_package_closing_pdf_register($invoice,$zip,$id,$closingId,$inn,$total,$deadline));
        if ($id===null) return [$found,null,$ambiguous];
        $register=['entity_id'=>$id]+$invoice;
        if ($equivalentEntities) $register['equivalent_register_entities']=$equivalentEntities;
        if ($terminalWorkbook!==null) return [true,$terminalWorkbook+$register,false];
        foreach (diadoc_invoice_connection_members($register,$zip) as $index=>$member) {
            if ($member[2] && diadoc_invoice_presentation_kind($zip,$index,$member)!==null) {
                return [true,['archive_member'=>$index]+$register,false];
            }
        }
        return [true,null,false];
    } finally { if ($owned) $zip->close(); }
}

function diadoc_invoice_register_meta_total(array $invoice): ?int {
    return diadoc_invoice_metadata_total([
        'Metadata'=>json_decode($invoice['document_metadata']??'[]',true)??[],
        'ProformaInvoiceMetadata'=>json_decode($invoice['proforma_metadata']??'{}',true)??[],
    ]);
}

function diadoc_invoice_register_lookup(array $invoice,?string $inn): ?array {
    $reference=diadoc_invoice_document_reference($invoice);
    $partner=integration_diadoc_id($invoice['partner']??null);
    if ($reference===null || $partner===null || $inn===null || $invoice['seller_conflict']
        || !empty($invoice['revoked']) || !empty($invoice['review_revoked']) || !empty($invoice['archive_pending'])) return null;
    return ['id'=>(int)$invoice['id'],'box'=>$invoice['box_id'],'partner'=>$partner,'inn'=>$inn,
        'total'=>diadoc_invoice_register_meta_total($invoice),'message'=>$invoice['message_id'],'entity'=>$invoice['entity_id'],
        'version'=>$invoice['archive_version'],'source'=>$invoice]+$reference;
}

function diadoc_invoice_indexed_register_matches(array $requests): array {
    if (!$requests) return [];
    $requests=array_column($requests,null,'id');
    $partners=carrier_inbox_partner_expr();
    $live=diadoc_register_active_sql('d');
    $rows=wquery("SELECT q.invoice_id,d.id,d.box_id,d.message_id,d.entity_id,r.archive_version,r.archive_member,
            d.fingerprint,r.total_minor AS verified_total,r.seller_inn,d.payload->>'$.InitialDocumentIds' AS parents,
            d.payload->>'$.LinkedDocumentIds' AS links
        FROM JSON_TABLE(?, '$[*]' COLUMNS (
            invoice_id BIGINT UNSIGNED PATH '$.id', box_id CHAR(32) PATH '$.box', partner_box_id CHAR(32) PATH '$.partner',
            invoice_number VARCHAR(80) PATH '$.number', invoice_date DATE PATH '$.date', seller_inn VARCHAR(12) PATH '$.inn',
            total_minor BIGINT UNSIGNED PATH '$.total', message_id CHAR(32) PATH '$.message', entity_id CHAR(32) PATH '$.entity')) AS q
        JOIN diadoc_invoice_registers r ON r.box_id=CONVERT(q.box_id USING ascii) COLLATE ascii_bin
          AND r.partner_box_id=CONVERT(q.partner_box_id USING ascii) COLLATE ascii_bin
          AND r.invoice_number=CONVERT(q.invoice_number USING utf8mb4) COLLATE utf8mb4_0900_bin AND r.invoice_date=q.invoice_date
        JOIN diadoc_documents d ON d.id=r.document_id AND d.box_id=r.box_id
        JOIN diadoc_messages m ON m.box_id=d.box_id AND m.message_id=d.message_id AND m.archive_version=r.archive_version
        WHERE d.id<>q.invoice_id AND m.pending=0 AND $live AND d.document_direction='Inbound'
          AND $partners=CONVERT(q.partner_box_id USING ascii) COLLATE ascii_bin
          AND d.document_type='Nonformalized'
          AND (r.seller_inn IS NULL OR r.seller_inn=CONVERT(q.seller_inn USING ascii) COLLATE ascii_bin)
          AND (q.total_minor IS NULL OR r.total_minor IS NULL OR r.total_minor=q.total_minor)
          AND (r.target_entity_id IS NULL OR (r.target_entity_id=CONVERT(q.entity_id USING ascii) COLLATE ascii_bin
              AND d.message_id=CONVERT(q.message_id USING ascii) COLLATE ascii_bin))
        ORDER BY q.invoice_id,d.id",[json_encode(array_map(static fn(array $q): array=>array_diff_key($q,['source'=>true]),
            array_values($requests)),JSON_THROW_ON_ERROR)])->fetchAll();
    $related=[];
    foreach ($rows as $file) {
        $id=(int)$file['invoice_id'];
        $request=$requests[$id];
        $remote=$file['message_id']!==$request['message'];
        if ($remote && !diadoc_register_separate_proof($request,$file)) continue;
        $related[$id][]=$file;
    }
    return $related;
}

function diadoc_invoice_register_matches(array $requests,?array &$options=null): array {
    if (!$requests) return [];
    $bills=diadoc_register_current_bills(array_column($requests,'source'));
    $requests=array_values(array_filter($requests,static fn(array $request): bool=>isset($bills[$request['id']])));
    if (!$requests) return [];
    $claims=diadoc_verified_pdf_claims(array_column($requests,'id'));
    $related=diadoc_invoice_indexed_register_matches($requests);
    $separate=diadoc_separate_register_matches(array_map(static fn(array $request): array=>
        array_intersect_key($request,['id'=>true,'inn'=>true,'version'=>true]),$requests));
    foreach ($claims as $id=>$_) {
        $verified=$separate[$id]??null;
        if ($verified===null) {
            unset($related[$id]);
            continue;
        }
        $related[$id]=[$verified,...array_values(array_filter($related[$id]??[],static fn(array $candidate): bool=>
            (int)$candidate['id']!==(int)$verified['id'] || $candidate['archive_version']!==$verified['archive_version']
                || (int)$candidate['archive_member']!==(int)$verified['archive_member']))];
        unset($separate[$id]);
    }
    foreach ($separate as $id=>$row) {
        if ($row['message_id']!==$bills[$id]['message_id']
            && !diadoc_register_package_safe($row,diadoc_register_current_package($row))) continue;
        $related[$id][]=$row;
    }
    diadoc_register_apply_package_decisions($bills,$related);
    foreach ($related as $id=>$files) {
        $unique=[];
        foreach ($files as $file) $unique[$file['id'].':'.$file['archive_member']]=$file;
        ksort($unique,SORT_STRING);
        $related[$id]=array_values($unique);
    }
    $options=$related;
    foreach ($related as $id=>$files) {
        if (count($files)<2) continue;
        [$choice]=diadoc_register_link_result($bills[$id],$files,$bills[$id]['seller_inn']);
        if ($choice!==null) $related[$id]=[$choice];
    }
    return $related;
}

function diadoc_invoice_resolve_register(array $invoice,?string $inn): array {
    if (integration_diadoc_id($invoice['partner']??null)===null || $inn===null || $invoice['seller_conflict']) return [null,false];
    if (!empty($invoice['revoked']) || !empty($invoice['review_revoked']) || !empty($invoice['archive_pending'])) return [null,true];
    [$structured,$register,$ambiguous]=diadoc_invoice_package_register($invoice,$inn,diadoc_invoice_register_meta_total($invoice));
    $requested=(int)($invoice['register_flags']??0) & (DIADOC_REGISTER_AMBIGUOUS|DIADOC_REGISTER_REQUESTED|DIADOC_REGISTER_IN_PACKAGE);
    if ($structured && !$ambiguous && ($register!==null || !$requested)) {
        if (diadoc_verified_pdf_claims([(int)$invoice['id']])) return [null,true];
        if ($register===null || diadoc_register_package_member_active($invoice,$register)) return [$register,false];
        $ambiguous=true;
    }
    $query=diadoc_invoice_register_lookup($invoice,$inn);
    $rows=($query===null ? [] : diadoc_invoice_register_matches([$query]))[(int)$invoice['id']]??[];
    if (count($rows)!==1) return [null,$ambiguous || count($rows)>1];
    $zip=diadoc_invoice_connection_open_archive($rows[0]);
    if (!$zip) return [null,true];
    try {
        $index=(int)$rows[0]['archive_member'];
        $member=diadoc_invoice_connection_members($rows[0],$zip)[$index]??null;
        if ($member===null || diadoc_invoice_presentation_kind($zip,$index,$member)===null) return [null,true];
        return [$rows[0],false];
    } finally { $zip->close(); }
}

function diadoc_invoice_related_register(array $invoice,?string $inn): ?array {
    return diadoc_invoice_resolve_register($invoice,$inn)[0];
}

function diadoc_invoice_pair_temp(array $row,?int $index,?string $filename=null): array {
    $source=diadoc_invoice_connection_open_archive($row);
    if (!$source) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        $members=diadoc_invoice_connection_members($row,$source);
        if ($index===null) {
            $roots=array_keys(array_filter($members,static fn(array $member): bool=>$member[2]));
            if (count($roots)===1) $index=$roots[0];
        }
        $member=$members[$index]??null;
        if (!$member || !$member[2]) throw new ApiError('not_found','Оригинал документа не найден.',404);
        $stream=$source->getStreamIndex($index);
        if (!is_resource($stream)) throw new ApiError('not_found','Оригинал документа не найден.',404);
        $temp=null;
        try {
            $temp=tempnam(private_dir(),'diadoc-pair-member-');
            $file=$temp!==false ? fopen($temp,'wb') : false;
            if (!is_resource($file)) throw new RuntimeException('Cannot write the invoice package');
            try {
                if (stream_copy_to_stream($stream,$file)!==$member[0]) throw new RuntimeException('Incomplete Diadoc original');
            } finally { fclose($file); }
        } catch (Throwable $failure) {
            if (is_string($temp)) @unlink($temp);
            throw $failure;
        } finally { fclose($stream); }
        $name=$filename===null ? basename(str_replace('\\','/',$member[1])) : str_replace(['\\','/'],'_',$filename);
        $name=preg_replace('~[[:cntrl:]:?<>|*"]~u','_',$name)??'';
        return [$temp,trim($name,'. ')==='' ? 'document' : $name];
    } finally { $source->close(); }
}

function diadoc_invoice_bundle_download(array $invoice,?array $register,array $supportFiles): never {
    $path=tempnam(private_dir(),'diadoc-pair-');
    if ($path===false) throw new RuntimeException('Cannot create the invoice package');
    $files=[];
    try {
        $files[]=diadoc_invoice_pair_temp($invoice,null);
        if ($register!==null) $files[]=diadoc_invoice_pair_temp($register,(int)$register['archive_member']);
        foreach ($supportFiles as $support) {
            $extension=strtolower($support['preview']['format']);
            $files[]=diadoc_invoice_pair_temp($support['row'],$support['index'],$support['name'].'.'.$extension);
        }
        $zip=new ZipArchive();
        if ($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Cannot open the invoice package');
        try {
            foreach ($files as $index=>[$file,$name]) {
                $entry=sprintf('%02d-%s',$index+1,$name);
                if (!$zip->addFile($file,$entry) || !$zip->setCompressionName($entry,ZipArchive::CM_STORE)) {
                    throw new RuntimeException('Cannot add the invoice original to the package');
                }
            }
        } finally {
            if (!$zip->close()) throw new RuntimeException('Cannot finalize the invoice package');
        }
        $stream=fopen($path,'rb');
        if (!is_resource($stream)) throw new RuntimeException('Cannot read the invoice package');
        $size=fstat($stream);
        if (!$size || !$size['size']) {
            fclose($stream);
            throw new RuntimeException('Cannot read the invoice package size');
        }
        $name=$supportFiles ? 'Комплект-счёта-' : 'Счёт-и-реестр-';
        diadoc_invoice_connection_attachment($stream,$name.(int)$invoice['id'].'.zip',(int)$size['size'],'application/zip');
    } finally {
        foreach ($files as [$file]) @unlink($file);
        @unlink($path);
    }
    exit;
}
