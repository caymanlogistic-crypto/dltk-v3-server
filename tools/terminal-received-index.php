<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTerminalReceivedIndex.php';

$options=getopt('', ['limit:','refresh-partners','offline']);
$limit=filter_var($options['limit']??12,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]]);
if (!$limit || (isset($options['offline']) && isset($options['refresh-partners']))) exit(2);
try {
    $result=terminal_received_tick($limit,array_key_exists('refresh-partners',$options),array_key_exists('offline',$options));
    fwrite(STDOUT,wjson($result).PHP_EOL);
    exit($result['status']==='partial' ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось обновить входящие документы терминалов.\n");
    exit(1);
}
