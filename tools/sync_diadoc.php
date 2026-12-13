<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocSync.php';

try {
    $result=diadoc_sync_run(in_array('--drain',$argv,true));
    fwrite(STDOUT,$result.PHP_EOL);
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
    exit(in_array($result,['idle','busy','ok','partial'],true) ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось выполнить загрузку Диадока. Проверьте конфигурацию и журнал подключений.\n");
    exit(1);
}
