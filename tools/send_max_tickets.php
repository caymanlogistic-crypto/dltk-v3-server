<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';

$failed=false;
foreach (['ticket'=>'workspace_ticket_max_run','trip expense'=>'workspace_trip_expense_max_run'] as $label=>$deliver) {
    try {
        $result=$deliver();
        if ($result['sent'] || $result['failed']) {
            printf("MAX %s delivery: sent=%d failed=%d\n",$label,$result['sent'],$result['failed']);
        }
        $failed=$failed || $result['failed']>0;
        if ($label==='ticket' && ($result['sent'] || $result['failed'])) usleep(600000);
    } catch (Throwable) {
        fwrite(STDERR,"MAX $label delivery could not run. Check the runtime configuration and database.\n");
        $failed=true;
    }
}
exit($failed ? 1 : 0);
