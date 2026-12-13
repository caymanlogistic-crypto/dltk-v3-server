<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocSync.php';

try {
    if (in_array('--invoice-preview-backfill',$argv,true)) {
        require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceRecognition.php';
        $previewIndex=diadoc_original_invoice_preview_backfill();
        fwrite(STDOUT,wjson(['diadocInvoicePreviewIndex'=>$previewIndex]).PHP_EOL);
        exit($previewIndex['error']===0 ? 0 : 1);
    }
    $invoiceDrain=in_array('--invoice-drain',$argv,true);
    $invoiceOffline=in_array('--invoice-offline',$argv,true);
    $invoiceOnly=$invoiceDrain || $invoiceOffline || in_array('--invoice-only',$argv,true);
    $result=$invoiceOnly ? 'idle' : diadoc_sync_run(in_array('--drain',$argv,true));
    if (!$invoiceOnly) fwrite(STDOUT,$result.PHP_EOL);
    require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceSync.php';
    try {
        $invoice=diadoc_invoice_connection_run($invoiceDrain,$invoiceOffline,in_array($result,['ok','partial'],true));
        fwrite(STDOUT,wjson(['diadocInvoices'=>$invoice]).PHP_EOL);
    } catch (Throwable) {
        $invoice=['status'=>'unavailable'];
        fwrite(STDERR,"Не удалось запустить синхронизацию счетов Диадока.\n");
    }
    if (in_array($result,['ok','partial'],true)) {
        try {
            require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalReceivedIndex.php';
            fwrite(STDOUT,wjson(['terminalReceived'=>terminal_received_tick()]).PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR,"Не удалось обновить входящие документы терминалов.\n");
        }
        try {
            require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
            require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierRegisters.php';
            fwrite(STDOUT,wjson(['carrierReceived'=>carrier_inbox_archive_batch(true,24,timeBudget:6)]).PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR,"Не удалось обновить входящие документы перевозчиков.\n");
        }
    }
    $success=['idle','busy','ok','partial'];
    exit(in_array($result,$success,true) && in_array($invoice['status'],$success,true) ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось выполнить загрузку Диадока. Проверьте конфигурацию и журнал подключений.\n");
    exit(1);
}
