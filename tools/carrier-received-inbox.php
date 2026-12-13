<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceCarrierRegisters.php';
$options=getopt('', ['limit:','before:','document:','check','apply']);
$check=array_key_exists('check',$options);
$apply=array_key_exists('apply',$options);
if ($check===$apply) { fwrite(STDERR,"Usage: php tools/carrier-received-inbox.php --check|--apply [--limit=250] [--before=document_id] [--document=id]\n"); exit(2); }
$limit=max(1,min(2500,(int)($options['limit']??250)));
$before=max(1,(int)($options['before']??PHP_INT_MAX));
$document=max(0,(int)($options['document']??0));
try {
    echo wjson(carrier_inbox_archive_batch($apply,$limit,$before,$document)).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"carrier_inbox_failed\n");
    exit(1);
}
