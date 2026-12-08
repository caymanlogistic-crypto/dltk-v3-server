<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') return;
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceVyvozDocumentBot.php';

$action=$argv[1]??null;
if (count($argv)!==2 || !in_array($action,['issue','revoke'],true)) {
    fwrite(STDERR,"Usage: php tools/provision_vyvoz_document_bot.php issue|revoke\n");
    exit(2);
}

$keyFile=private_dir().'/'.WorkspaceVyvozDocumentBot::KEY_FILE;
if ($action==='revoke') {
    if (is_file($keyFile) && !unlink($keyFile)) exit(1);
    exit(0);
}

workspace_transaction(static function (): void {
    $login=WorkspaceVyvozDocumentBot::LOGIN;
    $marker=WorkspaceVyvozDocumentBot::PASSWORD_DISABLED;
    $account=wquery('SELECT id,password_hash FROM users WHERE login=?',[$login])->fetch();
    if ($account) {
        if ($account['password_hash']!==$marker) throw new RuntimeException('Unexpected account for the integration login.');
        return;
    }
    $role=wquery("SELECT id FROM roles WHERE code='dispatcher'")->fetchColumn();
    if ($role===false) throw new RuntimeException('The dispatcher role is missing.');
    wquery('INSERT INTO users(login,name,password_hash,active) VALUES(?,?,?,TRUE)',
        [$login,'Бот документов Автовывоза',$marker]);
    $id=(int)workspace_db()->lastInsertId();
    wquery('INSERT INTO user_roles(user_id,role_id) VALUES(?,?)',[$id,$role]);
});

$key=bin2hex(random_bytes(32));
$temporary=$keyFile.'.'.bin2hex(random_bytes(8));
umask(0077);
try {
    if (file_put_contents($temporary,hash('sha256',$key)."\n")!==65 || !rename($temporary,$keyFile)) {
        throw new RuntimeException('Could not install the new key.');
    }
} finally {
    if (is_file($temporary)) unlink($temporary);
}
fwrite(STDOUT,$key."\n");
