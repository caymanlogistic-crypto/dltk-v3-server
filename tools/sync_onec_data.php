<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceOnecSync.php';

try {
    if ($argc>2 || ($argc===2 && !preg_match('/^--from=(\d{4}-\d{2}-\d{2})$/D',$argv[1],$args))) {
        throw new InvalidArgumentException('Использование: php tools/sync_onec_data.php [--from=ГГГГ-ММ-ДД]');
    }
    $outcome=onec_sync_run(null,$args[1]??null);
    fwrite(STDOUT,$outcome.PHP_EOL);
    exit(in_array($outcome,['idle','busy','ok','awaiting_initial_import'],true) ? 0 : 1);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось выполнить задание 1С. Проверьте БД и журнал подключений.\n");
    exit(1);
}
