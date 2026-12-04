<?php
declare(strict_types=1);

$targetPrefix='--target=';
if (PHP_SAPI!=='cli' || $argc!==3 || $argv[1]!=='--apply' || !str_starts_with($argv[2],$targetPrefix)
    || !getenv('DLTK_CONFIG_FILE')) {
    fwrite(STDERR,"Set DLTK_CONFIG_FILE to a private backfill profile and run php tools/backfill_vitrine_import_comment_display.php --apply --target=HOST:PORT/SCHEMA\n");
    exit(2);
}

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';

$config=runtime_config();
$endpoint=$config['DB_SOCKET']!=='' ? 'unix:'.$config['DB_SOCKET'] : $config['DB_HOST'].':'.$config['DB_PORT'];
if (substr($argv[2],strlen($targetPrefix))!==$endpoint.'/'.$config['DB_NAME']) {
    fwrite(STDERR,"The configured MySQL endpoint and schema must match --target.\n");
    exit(2);
}

$db=workspace_db();
$db->exec('SET SESSION innodb_lock_wait_timeout=5');
$tableId=(int)wquery("SELECT id FROM table_definitions WHERE slug='vyvoz'")->fetchColumn();
if (!$tableId) throw new RuntimeException('Avtovyvoz table is missing.');

$column=column_number('V');
$version=VITRINE_IMPORT_COMMENT_DISPLAY_VERSION;
$after=0;
$written=$changed=$invalid=0;
$upsert=$db->prepare('INSERT INTO record_import_comment_display(record_id,projection_version,source_sha,display_value)
    SELECT incoming.record_id,incoming.projection_version,incoming.source_sha,incoming.display_value FROM (
        SELECT id AS record_id,? AS projection_version,UNHEX(SHA2(metadata_zlib,256)) AS source_sha,
            ? AS display_value FROM records
        WHERE id=? AND table_id=? AND SHA2(metadata_zlib,256)=?
    ) AS incoming
    ON DUPLICATE KEY UPDATE projection_version=incoming.projection_version,
        source_sha=incoming.source_sha,display_value=incoming.display_value');

while ($rows=wquery('SELECT r.id,r.metadata_zlib FROM records r LEFT JOIN record_import_comment_display p ON p.record_id=r.id
    AND p.projection_version=? AND p.source_sha=UNHEX(SHA2(r.metadata_zlib,256))
    WHERE r.table_id=? AND r.id>? AND r.metadata_zlib IS NOT NULL AND p.record_id IS NULL ORDER BY r.id LIMIT 64',
    [$version,$tableId,$after])->fetchAll()) {
    $pending=[];
    foreach ($rows as $record) {
        $after=(int)$record['id'];
        try {
            $cells=vitrine_filter_cell_metadata($record['metadata_zlib'],[$column=>true]);
            $pending[]=[$version,display_cell($cells[$column]??[]),$after,$tableId,hash('sha256',$record['metadata_zlib'])];
        } catch (ApiError|JsonException|TypeError) {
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

fwrite(STDOUT,"Comment projection version $version. Written $written, changed during scan or already current $changed, invalid legacy snapshots $invalid.\n");
