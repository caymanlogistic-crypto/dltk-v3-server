<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli' || ($argv[1]??null)!=='--apply' || count($argv)!==2) {
    fwrite(STDERR,"Usage: php tools/backfill_vitrine_import_display.php --apply\n");
    exit(2);
}

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceVitrineImportDisplay.php';

$db=workspace_db();
$db->exec('SET SESSION innodb_lock_wait_timeout=5');
$tableId=(int)wquery("SELECT id FROM table_definitions WHERE slug='vyvoz'")->fetchColumn();
if (!$tableId) throw new RuntimeException('Avtovyvoz table is missing.');

$indexes=vitrine_import_display_indexes();
$version=VITRINE_IMPORT_DISPLAY_VERSION;
$after=0;
$written=$changed=$invalid=0;
$upsert=$db->prepare('INSERT INTO record_import_display(record_id,projection_version,source_sha,payload)
    SELECT incoming.record_id,incoming.projection_version,incoming.source_sha,incoming.payload FROM (
        SELECT id AS record_id,? AS projection_version,UNHEX(SHA2(metadata_zlib,256)) AS source_sha,
            CAST(? AS JSON) AS payload FROM records
        WHERE id=? AND table_id=? AND SHA2(metadata_zlib,256)=?
    ) AS incoming
    ON DUPLICATE KEY UPDATE projection_version=incoming.projection_version,
        source_sha=incoming.source_sha,payload=incoming.payload');

while ($rows=wquery('SELECT r.id,r.metadata_zlib FROM records r LEFT JOIN record_import_display p ON p.record_id=r.id
    AND p.projection_version=? AND p.source_sha=UNHEX(SHA2(r.metadata_zlib,256))
    WHERE r.table_id=? AND r.id>? AND r.metadata_zlib IS NOT NULL AND p.record_id IS NULL ORDER BY r.id LIMIT 64',
    [$version,$tableId,$after])->fetchAll()) {
    $pending=[];
    foreach ($rows as $record) {
        $after=(int)$record['id'];
        try {
            $cells=vitrine_filter_cell_metadata($record['metadata_zlib'],$indexes);
            $values=[];
            foreach ($cells as $column=>$cell) {
                $value=display_cell($cell);
                if ($value!==null) $values[$column]=$value;
            }
            $pending[]=[$version,wjson((object)$values),$after,$tableId,hash('sha256',$record['metadata_zlib'])];
        } catch (ApiError|JsonException|TypeError) {
            // The old application reader remains responsible for unavailable legacy snapshots.
            ++$invalid;
        }
    }
    if (!$pending) continue;
    $db->beginTransaction();
    try {
        foreach ($pending as $parameters) {
            $upsert->execute($parameters);
            if ($upsert->rowCount()>0) ++$written;
            else ++$changed;
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

fwrite(STDOUT,"Projection version $version. Written $written, changed during scan or already current $changed, invalid legacy snapshots $invalid.\n");
