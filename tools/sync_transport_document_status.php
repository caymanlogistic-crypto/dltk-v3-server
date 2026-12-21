<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTransportStatusSync.php';

$exitCode=1;
try {
    $result=transport_status_run();
    fwrite(STDOUT,$result.PHP_EOL);
    $exitCode=in_array($result,['idle','busy','ok','partial'],true) ? 0 : 1;
} catch (Throwable) {
    fwrite(STDERR,"Не удалось обновить статусы ЭЗЗ и ЭТрН. Проверьте конфигурацию и журнал подключений.\n");
}

try {
    require_once __DIR__.'/../app/local-admin/src/WorkspaceDirectoryAddressSync.php';
    if (wquery('SELECT value FROM workspace_meta WHERE `key`=?',[WORKSPACE_DIRECTORY_ADDRESS_JOB])->fetchColumn()==='1') {
        workspace_directory_address_sync(true,false,5);
    }
} catch (Throwable) {
    fwrite(STDERR,"Не удалось проверить новые адреса терминалов и точек выгрузки.\n");
}
exit($exitCode);
