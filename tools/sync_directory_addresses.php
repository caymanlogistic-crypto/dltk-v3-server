<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
$options=getopt('', ['database:','apply','suggestions:','enable-background']);
if (!is_string($options['database']??null) || isset($options['enable-background']) && !isset($options['apply'])) {
    fwrite(STDERR,"Usage: php tools/sync_directory_addresses.php --database=NAME [--apply] [--suggestions=PRIVATE_JSON] [--enable-background]\n");
    exit(2);
}

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDirectoryAddressSync.php';

try {
    if (wquery('SELECT DATABASE()')->fetchColumn()!==$options['database']) throw new RuntimeException('Unexpected database');
    $lookup=null;
    if (isset($options['suggestions'])) {
        $payload=json_decode((string)file_get_contents($options['suggestions']),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($payload['suggestions']??null)) throw new RuntimeException('Invalid fixture');
        $lookup=static fn(string $address): ?array=>$payload['suggestions'][$address]??null;
    }
    $result=workspace_directory_address_sync(isset($options['apply']),true,PHP_INT_MAX,$lookup);
    if (isset($options['enable-background']) && empty($result['busy']) && $result['deferred']===0) {
        wquery('INSERT INTO workspace_meta(`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=?',
            [WORKSPACE_DIRECTORY_ADDRESS_JOB,'1','1']);
    }
    echo wjson($result),PHP_EOL;
    exit(!empty($result['busy']) || $result['deferred'] ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR,"Разбор адресов остановлен. Проверьте выбранную БД и файл ответов.\n");
    exit(1);
}
