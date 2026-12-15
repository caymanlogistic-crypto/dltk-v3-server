<?php
declare(strict_types=1);
require_once __DIR__.'/WorkspaceClientAccountManagers.php';

function workspace_client_id_filter(string $column,int|array|null $ids,array &$args): string {
    if ($ids===null) return '';
    $ids=(array)$ids;
    if ($ids===[]) return ' AND FALSE';
    array_push($args,...$ids);
    return ' AND '.$column.' IN ('.implode(',',array_fill(0,count($ids),'?')).')';
}

function workspace_client_manager_values(int $catalogId,?array $clientIds=null): array {
    if ($clientIds===[]) return [];
    $accounts=workspace_client_account_managers_enabled();
    if ($accounts || workspace_manager_catalog_id()) {
        $names=[];
        $links=$accounts ? workspace_client_account_manager_links($catalogId,$clientIds) : workspace_client_manager_links($catalogId,$clientIds);
        foreach ($links as $row) $names[$row['client_id']][]=$row['name'];
        return array_map(static fn(array $value): string=>implode(', ',$value),$names);
    }
    $names=workspace_client_manager_legacy_values($catalogId);
    return $clientIds===null ? $names : array_intersect_key($names,array_fill_keys($clientIds,true));
}

function workspace_client_manager_legacy_values(int $catalogId): array {
    $source = workspace_client_catalog_metadata('catalog_managers_'.$catalogId);
    $local = workspace_client_catalog_metadata('catalog_manager_overrides_'.$catalogId);
    return array_replace($source, $local);
}

function workspace_client_catalog_aliases(int $catalogId): array {
    return workspace_client_catalog_metadata('catalog_client_aliases_'.$catalogId);
}

function workspace_client_remember_alias(int $catalogId, int $entryId, string $normalized): void {
    $key = 'catalog_client_aliases_'.$catalogId;
    $aliases = workspace_client_catalog_metadata($key);
    $aliases[$normalized] = $entryId;
    wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [$key, wjson((object)$aliases)]);
}

function workspace_client_set_manager(int $catalogId, int $entryId, string $manager): void {
    if (workspace_client_account_managers_enabled()) {
        $accounts=array_column(workspace_employee_records(),null,'id');
        $links=workspace_client_account_manager_links($catalogId,$entryId,$accounts);
        $choices=workspace_client_account_manager_choices($accounts,$links);
        $ids=workspace_client_manager_match_names($manager,$choices,$links);
        if ($ids!==array_column($links,'manager_id')) {
            workspace_client_account_manager_replace($entryId,$ids,$choices,$links);
        }
        return;
    }
    if (workspace_manager_catalog_id()) {
        workspace_client_replace_manager_links($entryId,workspace_client_manager_ids($manager));
        return;
    }
    $key = 'catalog_manager_overrides_'.$catalogId;
    $values = workspace_client_catalog_metadata($key);
    $values[$entryId] = $manager;
    wquery('INSERT INTO workspace_meta VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [$key, wjson((object)$values)]);
}

function workspace_client_manager_ids(string $manager,?int $catalogId=null,?int $clientId=null): array {
    if (workspace_client_account_managers_enabled()) {
        $accounts=array_column(workspace_employee_records(),null,'id');
        $links=$catalogId!==null && $clientId!==null ? workspace_client_account_manager_links($catalogId,$clientId,$accounts) : [];
        return workspace_client_manager_match_names($manager,workspace_client_account_manager_choices($accounts,$links),$links);
    }
    $managerCatalog=workspace_manager_catalog_id();
    $byName=[];
    foreach (workspace_manager_entries($managerCatalog) as $entry) {
        if ($entry['active']) $byName[vitrine_catalog_key($entry['name'])][]=(int)$entry['id'];
    }
    $ids=[];
    foreach (preg_split('~[/;,\n]+~u',$manager,-1,PREG_SPLIT_NO_EMPTY) as $name) {
        $key=vitrine_catalog_key($name);
        if ($key==='') continue;
        $matches=$byName[$key]??[];
        if (count($matches)!==1) throw new ApiError('invalid_manager','Выберите менеджеров из справочника.');
        $ids[]=$matches[0];
    }
    return array_values(array_unique($ids));
}

function workspace_client_manager_links(int $catalogId,int|array|null $entryId=null): array {
    $args=[$catalogId];
    $filter=workspace_client_id_filter('l.client_id',$entryId,$args);
    return wquery('SELECT l.client_id,l.manager_id,m.name FROM client_manager_links l
        JOIN catalog_entries client ON client.id=l.client_id JOIN catalog_entries m ON m.id=l.manager_id
        WHERE client.catalog_id=?'.$filter.' ORDER BY l.client_id,l.position',$args)->fetchAll();
}

function workspace_client_replace_manager_links(int $clientId,array $ids): void {
    wquery('DELETE FROM client_manager_links WHERE client_id=?',[$clientId]);
    foreach ($ids as $position=>$managerId) {
        wquery('INSERT INTO client_manager_links(client_id,manager_id,position) VALUES(?,?,?)',[$clientId,$managerId,$position+1]);
    }
}

function workspace_client_manager_card(int $clientId,?array $body=null): array {
    $catalogId=(int)(workspace_client_grid_catalog()['id']??0);
    if ($catalogId && workspace_client_account_managers_enabled()) {
        return workspace_client_account_manager_card($catalogId,$clientId,$body);
    }
    $managerCatalog=workspace_manager_catalog_id();
    if (!$catalogId || !$managerCatalog) throw new ApiError('not_found','Справочник «Сотрудники» не найден.',404);
    workspace_require('catalog',(string)$managerCatalog,'view');
    if ($body!==null) {
        workspace_require('catalog',(string)$catalogId,'edit');
        workspace_begin();
    }
    try {
        $client=wquery('SELECT name,active,revision FROM catalog_entries WHERE catalog_id=? AND id=?'.
            ($body!==null?' FOR UPDATE':''),[$catalogId,$clientId])->fetch();
        if (!$client) throw new ApiError('not_found','Клиент не найден.',404);
        $canEdit=$client['active'] && workspace_can('catalog',(string)$catalogId,'edit');
        $canEditProfiles=$canEdit && workspace_can('catalog',(string)$managerCatalog,'edit');
        $canCreate=$canEditProfiles && isset(workspace_manager_roles()['Менеджер']);
        $existing=array_map('intval',array_column(workspace_client_manager_links($catalogId,$clientId),'manager_id'));
        $createdId=null;
        $profileChanged=false;
        if ($body!==null) {
            if (!$canEdit) throw new ApiError('forbidden','Менеджеры этого клиента доступны только для просмотра.',403);
            if (($body['revision']??null)!==(int)$client['revision']) workspace_directory_conflict();
            if (array_key_exists('employee',$body)) {
                $employee=$body['employee'];
                if (!is_array($employee) || array_key_exists('managerIds',$body)) {
                    throw new ApiError('invalid_manager','Проверьте данные сотрудника.');
                }
                $entryId=$employee['id']??null;
                $profileRevision=$employee['revision']??null;
                if ($entryId===null && !$canCreate || $entryId!==null && !$canEditProfiles) {
                    throw new ApiError('forbidden','Нет права изменять справочник сотрудников.',403);
                }
                if ($entryId!==null && (!is_int($entryId) || !is_int($profileRevision) || !in_array($entryId,$existing,true))) {
                    throw new ApiError('invalid_manager','Выберите назначенного сотрудника.');
                }
                $profiles=$entryId===null ? [] : array_column(workspace_manager_entries($managerCatalog),null,'id');
                $profile=$profiles[$entryId]??null;
                if ($entryId!==null && (!$profile || !$profile['active'])) workspace_directory_conflict();
                $role=$profile ? workspace_manager_values($profile)['D'] : 'Менеджер';
                $saved=workspace_manager_write($managerCatalog,[
                    'A'=>$employee['surname']??'', 'B'=>$employee['name']??'', 'C'=>$employee['patronymic']??'',
                    'D'=>$role, 'E'=>$employee['phone']??'', 'F'=>$employee['email']??'',
                ],$entryId,$profileRevision);
                $profileChanged=$entryId!==null;
                $createdId=$profileChanged ? null : $saved['id'];
            }
        }
        $options=[];
        $requestedIds=$body['managerIds']??[];
        $detailsIds=[...$existing,...(is_array($requestedIds)?$requestedIds:[]),$createdId];
        foreach (workspace_manager_entries($managerCatalog) as $entry) {
            $id=(int)$entry['id'];
            if (!$entry['active'] && !in_array($id,$existing,true)) continue;
            $surname=$entry['surname']==='Неизвестно' ? '' : $entry['surname'];
            $patronymic=$entry['patronymic']==='Неизвестно' ? '' : $entry['patronymic'];
            $label=implode(' ',array_filter([$surname,$entry['name'],$patronymic],'strlen'));
            $options[$id]=['id'=>$id,'name'=>$entry['name'],'label'=>$label,'active'=>(bool)$entry['active']];
            if (in_array($id,$detailsIds,true)) {
                $options[$id]+=['phone'=>workspace_phone_display($entry['phone']),'email'=>$entry['email'],'surname'=>$entry['surname'],
                    'patronymic'=>$entry['patronymic'],'revision'=>(int)$entry['revision']];
            }
        }
        if ($body!==null) {
            $ids=$profileChanged ? $existing : ($createdId===null ? ($body['managerIds']??null) : [...$existing,$createdId]);
            if (!is_array($ids) || !array_is_list($ids) || count($ids)>150 ||
                array_filter($ids,static fn($id): bool=>!is_int($id)||!isset($options[$id])) ||
                count($ids)!==count(array_unique($ids))) {
                throw new ApiError('invalid_manager','Выберите действующих менеджеров из справочника.');
            }
            if ($ids!==$existing) {
                workspace_client_replace_manager_links($clientId,$ids);
                wquery('UPDATE catalog_entries SET revision=revision+1 WHERE id=?',[$clientId]);
                $client['revision']++;
                workspace_audit(['category'=>'catalog','label'=>'Менеджеры клиента','before'=>['id'=>$clientId,'managerIds'=>$existing],
                    'after'=>['id'=>$clientId,'managerIds'=>$ids],'action'=>'edit']);
                workspace_event('directory.changed',['key'=>$catalogId]);
                $existing=$ids;
            } elseif ($profileChanged) {
                workspace_event('directory.changed',['key'=>$catalogId]);
            }
            workspace_commit();
        }
        $names=[];
        foreach ($existing as $id) if (isset($options[$id])) $names[]=$options[$id]['name'];
        return ['client'=>$client['name'],'canEdit'=>$canEdit,'canCreate'=>$canCreate,'canEditProfiles'=>$canEditProfiles,
            'createdId'=>$createdId,'revision'=>(int)$client['revision'],
            'options'=>array_values($options),'managerIds'=>$existing,'summary'=>implode(', ',$names)];
    } catch (Throwable $error) {
        if ($body!==null && workspace_db()->inTransaction()) workspace_db()->rollBack();
        throw $error;
    }
}

function workspace_client_catalog_metadata(string $key,bool $lockForShare=false): array {
    $raw = wquery('SELECT value FROM workspace_meta WHERE `key`=?'.($lockForShare ? ' FOR SHARE' : ''), [$key])->fetchColumn();
    $values = json_decode((string)$raw, true);
    return is_array($values) ? $values : [];
}

function workspace_client_validate_manager(mixed $value,bool $accountList=false): string {
    $maxLength=$accountList ? WORKSPACE_CLIENT_ACCOUNT_MANAGER_LIMIT*162-2 : 160;
    if (!is_string($value) || mb_strlen($value)>$maxLength || preg_match('/[\x00-\x1f]/u',$value)) {
        throw new ApiError('invalid_manager',$accountList
            ? 'Проверьте список менеджеров.' : 'Укажите имя менеджера длиной до 160 символов.');
    }
    return trim($value);
}
