<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalInvoiceImport.php';

$options=getopt('', ['recognize:'],$rest);
$document=filter_var($options['recognize']??false,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$document || $rest!==count($argv)) {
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
