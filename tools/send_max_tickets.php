<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';

try {
    $result = workspace_ticket_max_run();
    if ($result['sent'] || $result['failed']) {
        printf("MAX ticket delivery: sent=%d failed=%d\n", $result['sent'], $result['failed']);
    }
    exit($result['failed'] ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "MAX ticket delivery could not run. Check the runtime configuration and database.\n");
    exit(1);
}
