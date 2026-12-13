<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceEmployeeRoster.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceInternationalRegisters.php';

if (PHP_SAPI!=='cli') exit(1);
$options=getopt('',['database:','actor:','accounts:','active-sha:','apply']);
$database=$options['database']??'';
$actor=$options['actor']??'';
$apply=isset($options['apply']);
$config=runtime_config();
if ($database!==$config['DB_NAME'] || $actor==='') {
    fwrite(STDERR,"Use --database=<configured database> --actor=<superadmin login> and optionally --apply.\n");
    exit(2);
}
if ($apply && parse_url($config['APP_URL'],PHP_URL_SCHEME)==='https') {
    // Older releases do not recognize the new restricted roles or guard the second register.
    $expected=$options['active-sha']??'';
    $url=rtrim($config['APP_URL'],'/').$config['APP_BASE_PATH'].'/assets/deployment-version.json';
    $context=stream_context_create(['http'=>['timeout'=>8,'follow_location'=>0]]);
    $published=preg_match('/^[a-f0-9]{40}$/D',$expected)
        ? json_decode((string)@file_get_contents($url,false,$context),true) : null;
    $asset='/assets/vitrine-international-editor.js';
    $served=($published['commit']??null)===$expected
        ? @file_get_contents(rtrim($config['APP_URL'],'/').$config['APP_BASE_PATH'].$asset,false,$context) : false;
    $checked=file_get_contents(__DIR__.'/../app/local-admin/public'.$asset);
    if ($served===false || $checked===false || str_replace("\r\n","\n",$served)!==str_replace("\r\n","\n",$checked)) {
        throw new RuntimeException('Publish and verify the compatible application SHA before applying the migration.');
    }
}
$actorRow=wquery("SELECT u.id,u.auth_version FROM users u JOIN user_roles ur ON ur.user_id=u.id
    JOIN roles r ON r.id=ur.role_id WHERE r.code='superadmin' AND u.login=? AND u.active=1",[$actor])->fetch();
if (!$actorRow) throw new RuntimeException('An active superadministrator is required.');
$_SESSION=['user_id'=>(int)$actorRow['id'],'auth_version'=>(int)$actorRow['auth_version']];
$accounts=isset($options['accounts'])
    ? json_decode(file_get_contents($options['accounts']),true,512,JSON_THROW_ON_ERROR)
    : [];
if (!is_array($accounts) || !array_is_list($accounts)) throw new RuntimeException('Expected a private accounts list.');

function international_migration_catalog(string $kind,string $title,array $bindings): int {
    $id=(int)wquery("SELECT id FROM catalogs WHERE kind=? AND scope='local' ORDER BY id LIMIT 1",[$kind])->fetchColumn();
    if (!$id) {
        wquery("INSERT INTO catalogs(title,scope,kind) VALUES(?,'local',?)",[$title,$kind]);
        $id=(int)workspace_db()->lastInsertId();
    }
    international_migration_bind($id,$bindings);
    return $id;
}

function international_migration_bind(int $catalog,array $bindings): void {
    foreach ($bindings as [$table,$field]) {
        wquery('INSERT IGNORE INTO catalog_bindings(catalog_id,table_id,field_key) VALUES(?,?,?)',[$catalog,$table,$field]);
    }
}

function international_migration_add_options(int $catalog,array $entries,bool $applyPalette=false): void {
    $fills=array_column(workspace_palette(),'fill','name');
    foreach ($entries as $name=>$group) {
        $key=vitrine_catalog_key($name);
        $color=$group===null ? null : $fills[$group];
        if ($applyPalette) {
            // Existing stage IDs are retained so old revisions and exports keep their references.
            wquery('UPDATE catalog_entries SET color=? WHERE catalog_id=? AND normalized=? AND NOT (color <=> ?)',
                [$color,$catalog,$key,$color]);
        }
        wquery('INSERT IGNORE INTO catalog_entries(catalog_id,name,normalized,color) VALUES(?,?,?,?)',[$catalog,$name,$key,$color]);
    }
}

function international_migration_existing_catalog(int $table,string $field): int {
    $id=(int)wquery("SELECT c.id FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id
        WHERE b.table_id=? AND b.field_key=? AND c.scope='local' ORDER BY b.catalog_id LIMIT 1",[$table,$field])->fetchColumn();
    if (!$id) throw new RuntimeException('Missing local catalog for International field '.$field);
    return $id;
}

function international_migration_remove_inline_catalogs(int $main,int $requests): void {
    $bindingsByKind=[
        'international-staff'=>[[$main,'D'],[$requests,'D']],
        'international-pickup-options'=>[[$main,'W']],
        'international-rail-parties'=>[[$requests,'T']],
    ];
    foreach ($bindingsByKind as $kind=>$expected) {
        $catalogs=wquery('SELECT id,scope FROM catalogs WHERE kind=? FOR UPDATE',[$kind])->fetchAll();
        foreach ($catalogs as $catalog) {
            $id=(int)$catalog['id'];
            $actual=wquery('SELECT table_id,field_key FROM catalog_bindings WHERE catalog_id=?',[$id])->fetchAll();
            if ($catalog['scope']!=='local') throw new RuntimeException('Unexpected catalog scope for '.$kind);
            foreach ($actual as $binding) {
                if (!in_array([(int)$binding['table_id'],$binding['field_key']],$expected,true)) {
                    throw new RuntimeException('Unexpected catalog binding for '.$kind);
                }
            }
            $invalid=wquery("SELECT 1 FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id
                JOIN records r ON r.id=rr.record_id LEFT JOIN catalog_bindings b
                ON b.catalog_id=e.catalog_id AND b.table_id=r.table_id AND b.field_key=rr.field_key
                LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key=rr.field_key
                WHERE e.catalog_id=? AND (b.catalog_id IS NULL OR
                NOT (BINARY (CASE WHEN v.record_id IS NULL THEN JSON_UNQUOTE(JSON_EXTRACT(r.values_json,CONCAT('$.',rr.field_key)))
                    WHEN v.active THEN v.value ELSE JSON_UNQUOTE(JSON_EXTRACT(r.baseline_json,CONCAT('$.',rr.field_key))) END)
                    <=> BINARY e.name)) LIMIT 1",[$id])->fetchColumn();
            if ($invalid) throw new RuntimeException('A saved value cannot be kept without the catalog '.$kind);
            if (workspace_undo_enabled()) {
                $batches=wquery("SELECT DISTINCT batch_id FROM workspace_undo_changes
                    JOIN workspace_undo_batches b ON b.id=batch_id WHERE b.scope_table_id IN (?,?) AND (
                    (table_name='catalogs' AND ? IN (before_row->>'$.id',after_row->>'$.id')) OR
                    (table_name IN ('catalog_bindings','catalog_entries') AND ? IN (before_row->>'$.catalog_id',after_row->>'$.catalog_id')) OR
                    (table_name='record_references' AND EXISTS (SELECT 1 FROM catalog_entries e WHERE e.catalog_id=?
                        AND e.id IN (before_row->>'$.entry_id',after_row->>'$.entry_id'))))",[$main,$requests,$id,$id,$id])->fetchAll(PDO::FETCH_COLUMN);
                foreach ($batches as $batch) wquery('DELETE FROM workspace_undo_batches WHERE id=?',[$batch]);
            }
            wquery('DELETE rr FROM record_references rr JOIN catalog_entries e ON e.id=rr.entry_id WHERE e.catalog_id=?',[$id]);
            wquery('DELETE FROM catalog_bindings WHERE catalog_id=?',[$id]);
            wquery('DELETE FROM catalog_entries WHERE catalog_id=?',[$id]);
            wquery('DELETE FROM catalogs WHERE id=?',[$id]);
            wquery('DELETE FROM workspace_meta WHERE `key`=?',['directory_excel_order_'.$id]);
            workspace_audit(['tableId'=>$expected[0][0],'category'=>'catalog','label'=>'Служебный справочник Международки',
                'action'=>'delete','before'=>['kind'=>$kind]]);
        }
    }
}

function international_migration_account(array $entry): array {
    $role=$entry['role']??'';
    if (!in_array($role,[WORKSPACE_INTERNATIONAL_LOGIST,WORKSPACE_INTERNATIONAL_GROUPAGE_LOGIST],true)) {
        throw new RuntimeException('The accounts list may contain only the two International logistics roles.');
    }
    $login=workspace_employee_profile_value('login',$entry['login']??null,null);
    $name=workspace_employee_profile_value('name',$entry['name']??null,null);
    $current=wquery('SELECT id FROM users WHERE login=?',[$login])->fetchColumn();
    $existing=$current ? (workspace_employee_records((int)$current)[0]??null) : null;
    if ($current && !$existing) throw new RuntimeException('An account already exists in the archive.');
    if ($existing && array_diff(array_column($existing['roles'],'code'),workspace_international_role_codes())) {
        throw new RuntimeException('An existing account has a role outside International.');
    }
    $id=workspace_roster_role_id($role);
    if ($existing && $existing['active'] && $existing['name']===$name && array_column($existing['roles'],'id')===[$id]) {
        return ['unchanged'=>true,'name'=>$name];
    }
    $password=$existing ? '' : ($entry['password']??'');
    if (!$existing && (!is_string($password) || $password==='')) throw new RuntimeException('A new account needs a private password.');
    workspace_employee_write(['id'=>$current ?: null,'login'=>$login,'name'=>$name,'password'=>$password,
        'active'=>true,'roleIds'=>[$id]],privateRoster:true);
    return ['changed'=>true,'name'=>$name];
}

$db=workspace_db();
workspace_begin();
try {
    $main=(int)wquery('SELECT id FROM table_definitions WHERE slug=? AND is_demo=0 FOR UPDATE',
        [WORKSPACE_INTERNATIONAL_TABLE])->fetchColumn();
    if (!$main) throw new RuntimeException('The current International register is missing.');
    $requests=(int)wquery('SELECT id FROM table_definitions WHERE slug=? FOR UPDATE',
        [WORKSPACE_INTERNATIONAL_REQUESTS])->fetchColumn();
    $newMain=wjson(workspace_international_register_columns('main'));
    $newRequests=wjson(workspace_international_register_columns('req'));
    wquery('UPDATE table_definitions SET columns_json=? WHERE id=? AND NOT (columns_json <=> CAST(? AS JSON))',
        [$newMain,$main,$newMain]);
    $installed=wquery('SELECT value FROM workspace_meta WHERE `key`=?',
        ['international_registers_v1'])->fetchColumn();
    if (!$requests) {
        wquery('INSERT INTO table_definitions(slug,title,columns_json,is_demo) VALUES(?,?,?,0)',
            [WORKSPACE_INTERNATIONAL_REQUESTS,'Запросы',$newRequests]);
        $requests=(int)$db->lastInsertId();
    } else {
        wquery('UPDATE table_definitions SET columns_json=? WHERE id=? AND NOT (columns_json <=> CAST(? AS JSON))',
            [$newRequests,$requests,$newRequests]);
    }
    foreach (['E'=>'E','R'=>'G','O'=>'H','L'=>'K','P'=>'N','I'=>'R','J'=>'S'] as $mainField=>$requestField) {
        international_migration_bind(international_migration_existing_catalog($main,$mainField),[[$requests,$requestField]]);
    }
    $existingStatus=international_migration_existing_catalog($main,'A');
    $documentStatus=international_migration_catalog('international-order-statuses','Статусы заявки',[[$main,'AU']]);
    $requestStatus=(int)wquery("SELECT c.id FROM catalogs c JOIN catalog_bindings b ON b.catalog_id=c.id
        WHERE b.table_id=? AND b.field_key='A' AND c.kind='status' AND c.scope='local'",[$requests])->fetchColumn();
    if (!$requestStatus) {
        wquery("INSERT INTO catalogs(title,scope,kind) VALUES('Статусы запросов','local','status')");
        $requestStatus=(int)$db->lastInsertId();
        international_migration_bind($requestStatus,[[$requests,'A']]);
    }
    if ($installed===false) {
        international_migration_add_options($existingStatus,[
            'Забукирован'=>null,'Ждем место'=>null,'Место подтверждено, ожидает затарку'=>'Оранжевый',
            'Затарен, ожидает погрузку на борт'=>'Фиолетовый','В пути'=>'Синий','В пути по Китаю'=>'Синий',
            'В пути по РФ'=>'Синий','Прибытие в ближайшие 3–5 дней'=>'Жёлтый','Ожидает выпуск ГТД'=>'Красный',
            'Ожидает перегрузку на границе'=>'Красный','Подать данные, передать на ЖД'=>'Красный','Передан на ЖД'=>'Зелёный',
            'Ожидает автовывоз'=>'Зелёный','Процесс завершения'=>'Розовый','Перевозка закрыта'=>'Серый',
        ],true);
        international_migration_add_options($documentStatus,[
            'Заполнена'=>null,'Отправлена'=>'Жёлтый','Ждем с подписью'=>'Красный','Подписана'=>'Зелёный',
        ]);
        international_migration_add_options($requestStatus,[
            'Создан'=>null,'Ждем ставки'=>'Красный','Прокотировано'=>'Жёлтый',
            'Не прошли'=>'Серый','Получен заказ'=>'Зелёный',
        ]);
        wquery('UPDATE catalogs SET title=? WHERE id=?',['Статусы перевозки',$existingStatus]);
    }
    international_migration_remove_inline_catalogs($main,$requests);
    foreach ([WORKSPACE_INTERNATIONAL_LOGIST,WORKSPACE_INTERNATIONAL_GROUPAGE_LOGIST] as $role) workspace_roster_role_id($role);
    $changed=0;
    foreach ($accounts as $entry) {
        $saved=international_migration_account($entry);
        $changed+=isset($saved['changed']) ? 1 : 0;
    }
    if ($installed===false) {
        wquery('INSERT INTO workspace_meta(`key`,value) VALUES(?,?)',
            ['international_registers_v1',wjson(['main'=>$main,'requests'=>$requests])]);
        workspace_audit(['tableId'=>$main,'category'=>'table','label'=>'Вкладки Международки','action'=>'edit',
            'after'=>['tableIds'=>[$main,$requests]]]);
    }
    if ($apply) workspace_commit();
    else $db->rollBack();
    echo ($apply ? 'Applied' : 'Dry run').'; two registers, account changes '.$changed.PHP_EOL;
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
