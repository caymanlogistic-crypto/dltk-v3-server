<?php
declare(strict_types=1);
require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';

if (PHP_SAPI!=='cli' || $argc!==2 || $argv[1]!=='--apply') {
    fwrite(STDERR,"Usage: run with the database administrator's DLTK_CONFIG_FILE: php tools/install_workspace_undo.php --apply\n");
    exit(2);
}

$db = workspace_db();
$db->exec('SET SESSION lock_wait_timeout=5');
$db->exec('SET SESSION innodb_lock_wait_timeout=5');
$tables = wquery('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND GENERATION_EXPRESSION=\'\'
    ORDER BY TABLE_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_COLUMN);
$optional = ['client_manager_links','manager_profiles','trip_carrier_idle_plan'];
$projections = [];
foreach (WORKSPACE_UNDO_TABLES as $table=>$keys) {
    if (!isset($tables[$table]) && in_array($table,$optional,true)) continue;
    $omitted = match ($table) {
        'records'=>['baseline_json','metadata_zlib'],
        'users'=>['password_hash'],
        default=>[],
    };
    $columns = array_values(array_diff($tables[$table]??[],$omitted));
    if (!$columns || array_diff($keys,$columns)) {
        throw new RuntimeException("Undo needs the current workspace schema ($table)");
    }
    $projections[$table] = $columns;
}

$db->exec('CREATE TABLE IF NOT EXISTS workspace_undo_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NOT NULL,
    authority CHAR(64) NOT NULL,
    protected_change BOOLEAN NOT NULL DEFAULT FALSE,
    check_dependencies BOOLEAN NOT NULL DEFAULT FALSE,
    outbox_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
    audit_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
    undone BOOLEAN NOT NULL DEFAULT FALSE,
    transition BIGINT UNSIGNED NOT NULL DEFAULT 0,
    scope_table_id BIGINT UNSIGNED DEFAULT NULL,
    INDEX actor_latest(actor_id,id),
    INDEX actor_scope_latest(actor_id,scope_table_id,id)
) ENGINE=InnoDB');
$db->exec('CREATE TABLE IF NOT EXISTS workspace_undo_changes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_id BIGINT UNSIGNED NOT NULL,
    table_name VARCHAR(64) NOT NULL,
    before_row JSON,
    after_row JSON,
    expected_row JSON,
    protected_change BOOLEAN NOT NULL,
    check_dependencies BOOLEAN NOT NULL,
    INDEX batch_order(batch_id,id),
    FOREIGN KEY (batch_id) REFERENCES workspace_undo_batches(id) ON DELETE CASCADE
) ENGINE=InnoDB');

foreach ([
    'workspace_undo_batches'=>['undone'=>'BOOLEAN NOT NULL DEFAULT FALSE',
        'transition'=>'BIGINT UNSIGNED NOT NULL DEFAULT 0','scope_table_id'=>'BIGINT UNSIGNED DEFAULT NULL'],
    'workspace_undo_changes'=>['expected_row'=>'JSON'],
] as $table=>$definitions) {
    $name = workspace_undo_identifier($table);
    $existing = wquery("SHOW COLUMNS FROM $name")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff_key($definitions,array_flip($existing)) as $column=>$definition) {
        $column = workspace_undo_identifier($column);
        $db->exec("ALTER TABLE $name ADD COLUMN $column $definition");
    }
}

if (!wquery("SHOW INDEX FROM workspace_undo_batches WHERE Key_name='actor_scope_latest'")->fetch()) {
    $db->exec('ALTER TABLE workspace_undo_batches ADD INDEX actor_scope_latest(actor_id,scope_table_id,id)');
}

do {
    $legacy=wquery('SELECT id FROM workspace_undo_batches WHERE scope_table_id IS NULL ORDER BY id LIMIT 200')
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($legacy as $batch) {
        wquery('UPDATE workspace_undo_batches SET scope_table_id=? WHERE id=? AND scope_table_id IS NULL',
            [workspace_undo_scope_table_id($batch),$batch]);
    }
} while (count($legacy)===200);

function undo_projection(string $source,array $columns): string {
    $fields = [];
    foreach ($columns as $column) {
        $name = workspace_undo_identifier($column);
        $fields[] = "'$column',CAST($source.$name AS CHAR CHARACTER SET utf8mb4)";
    }
    return 'JSON_OBJECT('.implode(',',$fields).')';
}

foreach ($projections as $table=>$columns) {
    foreach (['INSERT','UPDATE','DELETE'] as $action) {
        $before = $action==='INSERT' ? 'NULL' : undo_projection('OLD',$columns);
        $after = $action==='DELETE' ? 'NULL' : undo_projection('NEW',$columns);
        $protected = $table==='users' && $action==='UPDATE'
            ? 'NOT (CAST(OLD.password_hash AS BINARY) <=> CAST(NEW.password_hash AS BINARY))' : 'FALSE';
        $dependencies = match ($table) {
            'catalogs','catalog_bindings','roles','users','user_roles'=>'TRUE',
            'catalog_entries'=>$action==='UPDATE'
                ? 'NOT (OLD.active <=> NEW.active AND OLD.normalized <=> NEW.normalized)' : 'TRUE',
            'workspace_meta'=>(($action==='DELETE' ? 'OLD' : 'NEW').".`key` LIKE 'directory_archived_roles'"),
            default=>'FALSE',
        };
        $changed = $action==='UPDATE' ? "AND (NOT (CAST($before AS BINARY) <=> CAST($after AS BINARY)) OR ($protected))" : '';
        $triggerName = 'dltk_undo_'.$table.'_'.strtolower($action);
        $trigger = workspace_undo_identifier($triggerName);
        $name = workspace_undo_identifier($table);
        if ($table==='unload_point_contacts' && in_array('phone_extension',$columns,true)) {
            $definition=wquery('SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?',[$triggerName])->fetchColumn();
            if (is_string($definition) && !str_contains($definition,"'phone_extension'")) {
                $db->exec("DROP TRIGGER $trigger");
            }
        }
        $db->exec("CREATE TRIGGER IF NOT EXISTS $trigger AFTER $action ON $name FOR EACH ROW
            BEGIN
                IF @dltk_undo_batch IS NOT NULL $changed THEN
                    INSERT INTO workspace_undo_changes(batch_id,table_name,before_row,after_row,protected_change,check_dependencies)
                    VALUES (@dltk_undo_batch,'$table',$before,$after,($protected),($dependencies));
                END IF;
            END");
    }
}
fwrite(STDOUT,"Undo and redo schema is ready. Grant application access and enable user_undo_v1 as documented.\n");
