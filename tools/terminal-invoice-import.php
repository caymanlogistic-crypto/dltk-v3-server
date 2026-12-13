<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceImport.php';

$options=getopt('', ['manifest:','check','apply','recognize:']);
$manifest=$options['manifest']??null;
$check=array_key_exists('check',$options);
$apply=array_key_exists('apply',$options);
if (array_key_exists('recognize',$options)) {
    $document=filter_var($options['recognize'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$document || $manifest!==null || $check || $apply) {
        fwrite(STDERR,"Usage: php tools/terminal-invoice-import.php --recognize=<diadoc-id>\n");
        exit(2);
    }
    require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceServiceRecognition.php';
    try {
        echo wjson(terminal_invoice_recognition_document($document)).PHP_EOL;
    } catch (ApiError $error) {
        fwrite(STDERR,$error->publicCode.' — '.$error->publicMessage.PHP_EOL);
        exit(1);
    } catch (Throwable $error) {
        fwrite(STDERR,'terminal_invoice_recognition_failed'.PHP_EOL);
        exit(1);
    }
    exit(0);
}
if (!is_string($manifest) || !is_readable($manifest) || $check===$apply) {
    fwrite(STDERR,"Usage: php tools/terminal-invoice-import.php --manifest=<private.json> (--check|--apply)\n");
    exit(2);
}
try {
    $bytes=file_get_contents($manifest,false,null,0,5_000_001);
    if (!is_string($bytes) || strlen($bytes)>5_000_000) throw new RuntimeException('Invalid manifest size');
    $input=json_decode(preg_replace('/^\xEF\xBB\xBF/','',$bytes),true,64,JSON_THROW_ON_ERROR);
    if (!is_array($input) || !array_is_list($input) || !$input || count($input)>200) {
        throw new RuntimeException('Expected a list of up to 200 verified documents');
    }
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $results=[];
        foreach ($input as $index=>$source) {
            if (!is_array($source)) throw new RuntimeException('Invalid document at position '.($index+1));
            $results[]=terminal_invoice_save_import(terminal_invoice_prepare_import($source),$check);
        }
        if ($check) $db->rollBack();
        else $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    echo wjson(['mode'=>$check ? 'check' : 'apply','results'=>$results]).PHP_EOL;
} catch (ApiError $error) {
    fwrite(STDERR,$error->publicCode.' — '.$error->publicMessage.PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR,'terminal_invoice_import_failed'.PHP_EOL);
    exit(1);
}
