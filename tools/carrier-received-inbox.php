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
    $scope=$document ? ' AND d.id=?' : ' AND d.id<? AND a.document_id IS NULL';
    $documents=wquery(carrier_inbox_document_sql().$scope.' AND m.archive_version IS NOT NULL ORDER BY d.id DESC LIMIT '.(int)$limit,[$document?:$before])->fetchAll();
    $processed=0;
    $missing=0;
    $identified=0;
    $rotated=0;
    foreach ($documents as $row) {
        $result=carrier_inbox_extract($row);
        if ($result===null) { $missing++; continue; }
        if ($apply && !carrier_inbox_store($row,$result)) { $rotated++; continue; }
        if ($result['inn'] && $result['inn']!=='!') $identified++;
        $processed++;
    }
    echo wjson(['mode'=>$apply?'apply':'check','considered'=>count($documents),'analyzed'=>$processed,
        'withSellerEvidence'=>$identified,'missingArchive'=>$missing,'rotatedArchive'=>$rotated,
        'nextBefore'=>count($documents)===$limit ? (int)$documents[array_key_last($documents)]['id'] : null]).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"carrier_inbox_failed\n");
    exit(1);
}
