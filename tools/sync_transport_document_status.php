<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTransportStatusSync.php';

try {
    $result=transport_status_run();
    fwrite(STDOUT,$result.PHP_EOL);
    exit(in_array($result,['idle','busy','ok','partial'],true) ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось обновить статусы ЭЗЗ и ЭТрН. Проверьте конфигурацию и журнал подключений.\n");
    exit(1);
}
