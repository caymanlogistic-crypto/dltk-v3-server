<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceCatalog.php';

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
    $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
    if (!$table) throw new RuntimeException('Avtovyvoz table unavailable');
    $table['id']=(int)$table['id'];
    $directories=diadoc_invoice_catalog_directories($table);
    $db=workspace_db();
    $db->beginTransaction();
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
            if (diadoc_invoice_service_review_store($invoice,$register,$record)) $updated++;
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
