<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecReceivablesSync.php';

try {
    $outcome=onec_receivables_sync_run();
    fwrite(STDOUT,$outcome.PHP_EOL);
    exit(in_array($outcome,['idle','busy','ok'],true) ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось обновить дебиторскую задолженность 1С. Проверьте БД и журнал подключений.\n");
    exit(1);
}
