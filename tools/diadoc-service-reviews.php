<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocSync.php';

function diadoc_review_validate(array $record): void {
    $validHash=static fn(mixed $value): bool=>is_string($value) && preg_match('/^[a-f0-9]{64}$/D',$value)===1;
    if (!is_int($record['id']??null) || $record['id']<=0 || !$validHash($record['archiveVersion']??null)
        || !$validHash($record['invoiceHash']??null) || (isset($record['registerHash']) && !$validHash($record['registerHash']))
        || !in_array($record['status']??null,['recognized','review','revoked'],true) || !is_string($record['note']??null)
        || !is_int($record['totalMinor']??null) || $record['totalMinor']<0 || !is_array($record['lines']??null)
        || !array_is_list($record['lines']) || !$record['lines'] || count($record['lines'])>500) {
        throw new RuntimeException('Invalid reviewed invoice '.($record['id']??'?'));
    }
    $sum=0;
    foreach ($record['lines'] as $line) {
        $fields=$line['fields']??null;
        $container=$line['container']??null;
        $date=$line['date']??null;
        $amount=$line['amountMinor']??null;
        if (!is_string($line['label']??null) || trim($line['label'])==='' || mb_strlen($line['label'])>1500
            || !is_string($line['source']??null) || !is_string($line['note']??null) || !is_int($amount) || $amount<0
            || !in_array($fields,[[],['Y','CW','CX'],['DL','DM']],true) || ($record['status']==='revoked' && $fields)
            || ($container!==null && (!is_string($container) || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)))
            || ($date!==null && (!is_string($date) || workspace_carrier_register_date($date)!==$date))) {
            throw new RuntimeException('Invalid service row on invoice '.$record['id']);
        }
        $sum+=$amount;
    }
    if ($sum!==$record['totalMinor']) throw new RuntimeException('Service total differs for '.$record['id']);
    if (array_key_exists('registerDocumentId',$record)) {
        if (!is_int($record['registerDocumentId']) || $record['registerDocumentId']<=0 || $record['registerDocumentId']===$record['id']
            || !$validHash($record['registerArchiveVersion']??null) || !$validHash($record['registerHash']??null)
            || $record['status']!=='recognized' || $record['totalMinor']<=0 || trim($record['note'])===''
            || !is_string($record['invoiceNumber']??null) || !preg_match('~^[\pL\d][\pL\d./-]{0,79}$~uD',$record['invoiceNumber'])
            || !is_string($record['invoiceDate']??null) || workspace_carrier_register_date($record['invoiceDate'])!==$record['invoiceDate']
            || !is_string($record['sellerInn']??null) || !diadoc_original_invoice_inn_checksum($record['sellerInn'])) {
            throw new RuntimeException('Invalid verified PDF register on invoice '.$record['id']);
        }
        $trips=[];
        $lineKeys=['label','type','fields','container','date','amountMinor','source','note'];
        foreach ($record['lines'] as $line) {
            if (!isset($line['container'],$line['date']) || $line['date']>$record['invoiceDate'] || $line['amountMinor']<=0
                || trim($line['source'])==='' || $line['fields']!==['Y','CW','CX'] || ($line['type']??null)!=='transport'
                || array_diff(array_keys($line),$lineKeys) || isset($trips[$line['container'].':'.$line['date']])) {
                throw new RuntimeException('Verified PDF register requires a dated service for every charge on invoice '.$record['id']);
            }
            $trips[$line['container'].':'.$line['date']]=true;
        }
    }
}

function diadoc_review_archive_member(array $invoice,string $hash): ?int {
    $zip=diadoc_invoice_connection_open_archive($invoice);
    if ($zip===null) return null;
    try {
        for ($index=0;$index<$zip->numFiles;$index++) {
            $item=$zip->statIndex($index);
            if (!$item || $item['size']<=0 || $item['size']>DIADOC_PRESENTATION_WORKBOOK_BYTES
                || !preg_match('/\.(?:pdf|xlsx?|xml)$/iD',$item['name'])) continue;
            $bytes=$zip->getFromIndex($index);
            if (is_string($bytes) && hash_equals($hash,hash('sha256',$bytes))) return $index;
        }
        return null;
    } finally { $zip->close(); }
}

function diadoc_review_verified_pdf_invoice(array $invoice,array $record,array $original): void {
    $document=diadoc_invoice_presentation_xml($original['bytes']);
    $xpath=$document===null ? null : new DOMXPath($document->ownerDocument);
    $totals=$xpath?->query('.//*[local-name()="ВсегоОпл"]/@СтТовУчНалВсего',$document);
    $positions=diadoc_invoice_trip_xml_services($original['bytes']);
    $registerReference=count($positions)===1 ? diadoc_package_invoice_register_reference($positions[0]['label']) : null;
    $seller=diadoc_original_invoice_xml($original['bytes'])['sellers'];
    $metadataTotal=diadoc_invoice_register_meta_total($invoice);
    if ($document?->localName!=='СодСч' || diadoc_rate_currency_xml($document)!==true
        || $document->getAttribute('НомерДок')!==$record['invoiceNumber']
        || diadoc_transport_numeric_date($document->getAttribute('ДатаДок'))!==$record['invoiceDate']
        || $registerReference===null || ($registerReference['number']??null)!==$record['invoiceNumber']
        || $seller!==[$record['sellerInn']] || $invoice['seller_inn']!==$record['sellerInn']
        || $totals?->length!==1 || diadoc_invoice_register_minor($totals->item(0)->nodeValue)!==$record['totalMinor']
        || array_sum(array_column($positions,'amountMinor'))!==$record['totalMinor']
        || ($metadataTotal!==null && $metadataTotal!==$record['totalMinor'])) {
        throw new RuntimeException('XML invoice number, date, supplier, currency, register reference or total differs for '.$record['id']);
    }
}

function diadoc_review_verified_pdf(array $invoice,array $record,array $original): array {
    diadoc_review_verified_pdf_invoice($invoice,$record,$original);
    $partner=carrier_inbox_partner_expr();
    $invoiceState=wquery("SELECT d.fingerprint,m.archive_version,m.pending,
        COALESCE(d.payload->>'$.RevocationStatus','') AS revocation
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id) WHERE d.id=? FOR SHARE",
        [$invoice['id']])->fetch();
    if (!$invoiceState || $invoiceState['archive_version']!==$record['archiveVersion'] || $invoiceState['pending']
        || !in_array($invoiceState['revocation'],['','RevocationStatusNone'],true)) {
        throw new RuntimeException('XML invoice changed, is updating or has a revocation on invoice '.$record['id']);
    }
    $register=wquery("SELECT d.id,d.box_id,d.message_id,d.entity_id,d.fingerprint,$partner AS partner,m.archive_version
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN diadoc_invoice_recognition r ON r.document_id=d.id AND r.archive_version=m.archive_version
        WHERE d.id=? AND d.document_direction='Inbound' AND d.document_type='Nonformalized' AND m.pending=0
            AND COALESCE(r.is_invoice,0)=0
            AND COALESCE(d.payload->>'$.ParentEntityId','null') IN ('','null')
            AND COALESCE(d.payload->>'$.RevocationStatus','') IN ('','RevocationStatusNone')
            AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1') FOR SHARE",[$record['registerDocumentId']])->fetch();
    if (!$register || $register['archive_version']!==$record['registerArchiveVersion'] || $register['box_id']!==$invoice['box_id']
        || $register['message_id']===$invoice['message_id'] || integration_diadoc_id($register['partner'])===null
        || $register['partner']!==$invoice['partner']) {
        throw new RuntimeException('PDF register archive, sender, status or message differs for '.$record['id']);
    }
    $file=diadoc_separate_register_original($register,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    if (!$file || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='pdf' || !str_starts_with($file['bytes'],'%PDF-')
        || !hash_equals($record['registerHash'],hash('sha256',$file['bytes']))) {
        throw new RuntimeException('Original PDF register differs for '.$record['id']);
    }
    [$packageChecked]=diadoc_invoice_package_register($invoice,$record['sellerInn'],$record['totalMinor']);
    $lookup=diadoc_invoice_register_lookup($invoice,$record['sellerInn']);
    if ($packageChecked || $lookup===null) throw new RuntimeException('Independent register already supplied or invoice cannot be matched for '.$record['id']);
    wquery('SELECT invoice_id FROM diadoc_invoice_separate_registers WHERE invoice_id=? FOR UPDATE',[$invoice['id']])->fetchColumn();
    $separate=diadoc_separate_register_matches([$lookup])[(int)$invoice['id']]??null;
    $automatic=diadoc_invoice_indexed_register_matches([$lookup])[(int)$invoice['id']]??[];
    if (array_any($separate===null ? $automatic : [...$automatic,$separate],static fn(array $candidate): bool=>
            (int)$candidate['id']!==(int)$register['id'] || $candidate['archive_version']!==$register['archive_version']
                || (int)$candidate['archive_member']!==$file['member'])) {
        throw new RuntimeException('Competing registry found for '.$record['id']);
    }
    return [$invoice+['fingerprint'=>$invoiceState['fingerprint']],$register+['archive_member'=>$file['member']]];
}

function diadoc_review_store_verified_pdf(array $invoice,array $register,array $record): bool {
    $evidence=['scope'=>'verified_pdf','reason'=>'verified_originals','invoiceFingerprint'=>$invoice['fingerprint'],
        'registerFingerprint'=>$register['fingerprint'],'invoiceHash'=>$record['invoiceHash'],'registerHash'=>$record['registerHash'],
        'facts'=>['number'=>$record['invoiceNumber'],'date'=>$record['invoiceDate'],'totalMinor'=>$record['totalMinor']]];
    $input=hash('sha256',wjson([$invoice['id'],$invoice['archive_version'],$register['id'],$register['archive_version'],
        $register['archive_member'],$evidence]));
    return wquery('INSERT INTO diadoc_invoice_separate_registers (invoice_id,invoice_archive_version,input_signature,seller_inn,
        register_id,register_archive_version,archive_member,evidence,checked_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)) AS proposed
        ON DUPLICATE KEY UPDATE checked_at=IF(diadoc_invoice_separate_registers.input_signature=proposed.input_signature,
            diadoc_invoice_separate_registers.checked_at,proposed.checked_at),
        invoice_archive_version=proposed.invoice_archive_version,input_signature=proposed.input_signature,seller_inn=proposed.seller_inn,
        register_id=proposed.register_id,register_archive_version=proposed.register_archive_version,
        archive_member=proposed.archive_member,evidence=proposed.evidence',
        [(int)$invoice['id'],$invoice['archive_version'],$input,$record['sellerInn'],(int)$register['id'],$register['archive_version'],
            (int)$register['archive_member'],wjson($evidence)])->rowCount()!==0;
}

function diadoc_review_evidence(array $record,array $directories): array {
    $invoice=wquery(diadoc_invoice_catalog_query(true).' AND d.id=?',[$record['id']])->fetch();
    $boxes=[];
    if (!$invoice || $invoice['archive_version']!==$record['archiveVersion']
        || diadoc_invoice_catalog_decision($invoice,$directories,$boxes,diadoc_invoice_exclusions())[0]!=='carriers') {
        throw new RuntimeException('Invoice archive or classification changed for '.$record['id']);
    }
    $original=diadoc_separate_register_original($invoice,DIADOC_ORIGINAL_INVOICE_BYTE_LIMIT);
    if (!$original || !hash_equals($record['invoiceHash'],hash('sha256',$original['bytes']))) {
        throw new RuntimeException('Invoice original changed for '.$record['id']);
    }
    if (isset($record['registerDocumentId'])) return diadoc_review_verified_pdf($invoice,$record,$original);
    $register=null;
    if (isset($record['registerHash'])) {
        $related=diadoc_invoice_related_register($invoice,$invoice['seller_inn']);
        if ($related) {
            $zip=diadoc_invoice_connection_open_archive($related);
            try { $bytes=$zip?->getFromIndex((int)$related['archive_member']); }
            finally { if ($zip) $zip->close(); }
            if (!is_string($bytes) || !hash_equals($record['registerHash'],hash('sha256',$bytes))) {
                throw new RuntimeException('Linked registry original changed for '.$record['id']);
            }
            $register=$related;
        } else {
            $member=diadoc_review_archive_member($invoice,$record['registerHash']);
            if ($member===null) {
                throw new RuntimeException('Registry original unavailable for '.$record['id']);
            }
            $register=['archive_member'=>$member]+$invoice;
        }
    }
    return [$invoice,$register];
}

try {
    if (PHP_SAPI!=='cli') throw new RuntimeException('Diadoc service reviews are available from the CLI.');
    $file=$argv[1]??'';
    $mode=$argv[2]??'--check';
    if (!$file || !is_file($file) || !in_array($mode,['--check','--apply'],true) || filesize($file)>2_000_000) {
        throw new RuntimeException('Usage: php tools/diadoc-service-reviews.php private.json [--check|--apply]');
    }
    $records=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($records) || !array_is_list($records) || !$records || count($records)>250) throw new RuntimeException('Invalid review list');
    $ids=array_column($records,'id');
    if (count($ids)!==count($records) || count($ids)!==count(array_unique($ids))) throw new RuntimeException('Duplicated or missing invoice ID');
    foreach ($records as $record) diadoc_review_validate($record);
    $db=workspace_db();
    if (array_any($records,static fn(array $record): bool=>isset($record['registerDocumentId']))) {
        $syncLock=diadoc_sync_lock_name();
        if ((int)wquery('SELECT GET_LOCK(?,5)',[$syncLock])->fetchColumn()!==1) {
            throw new RuntimeException('Diadoc sync is running, retry the import after it completes');
        }
    }
    $db->beginTransaction();
    $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
    if (!$table) throw new RuntimeException('Avtovyvoz table unavailable');
    $table['id']=(int)$table['id'];
    $directories=diadoc_invoice_catalog_directories($table);
    $updated=0;
    foreach ($records as $record) {
        [$invoice,$register]=diadoc_review_evidence($record,$directories);
        if ($mode==='--apply') {
            $archives=$register===null ? [$invoice] : [$invoice,$register];
            foreach ($archives as $archive) {
                $version=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? FOR SHARE',
                    [$archive['box_id'],$archive['message_id']])->fetchColumn();
                if ($version!==$archive['archive_version']) throw new RuntimeException('Archive changed during import for '.$record['id']);
            }
            $linked=isset($record['registerDocumentId']) && diadoc_review_store_verified_pdf($invoice,$register,$record);
            $reviewed=diadoc_invoice_service_review_store($invoice,$register,$record);
            if ($linked || $reviewed) $updated++;
        }
    }
    if ($mode==='--apply') $db->commit();
    else $db->rollBack();
    echo wjson(['mode'=>$mode,'checked'=>count($ids),'updated'=>$updated]).PHP_EOL;
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
