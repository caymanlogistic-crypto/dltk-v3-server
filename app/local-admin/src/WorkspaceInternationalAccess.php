<?php
declare(strict_types=1);

const WORKSPACE_INTERNATIONAL_TABLE = 'international';
const WORKSPACE_INTERNATIONAL_REQUESTS = 'international-requests';
const WORKSPACE_INTERNATIONAL_REQUEST_DERIVED_FIELDS = ['F','U','V'];
const WORKSPACE_INTERNATIONAL_LOGIST = 'directory_intl_logist';
const WORKSPACE_INTERNATIONAL_GROUPAGE_LOGIST = 'directory_intl_groupage';
const WORKSPACE_INTERNATIONAL_VIEWS = [
    WORKSPACE_INTERNATIONAL_TABLE=>'Основное',
    WORKSPACE_INTERNATIONAL_REQUESTS=>'Запросы',
];
const WORKSPACE_INTERNATIONAL_ORDER_DATE = 'C';
const WORKSPACE_INTERNATIONAL_SENIOR_MANAGER = 'directory_intl_senior_manager';
const WORKSPACE_INTERNATIONAL_SENIOR_MANAGER_NAME = 'Старший менеджер (международка)';

function workspace_vitrine_order_date_field(?string $slug): ?string {
    return match ($slug) {
        'vyvoz'=>'F',
        WORKSPACE_INTERNATIONAL_TABLE=>WORKSPACE_INTERNATIONAL_ORDER_DATE,
        WORKSPACE_INTERNATIONAL_REQUESTS=>'B',
        default=>null,
    };
}

function workspace_international_table(?string $slug): bool {
    return isset(WORKSPACE_INTERNATIONAL_VIEWS[$slug]);
}

function workspace_require_table_archive(string $slug): void {
    if (workspace_international_table($slug)) {
        throw new ApiError('archive_unavailable','В этой таблице архив отключён.',404);
    }
}

function workspace_international_role_codes(): array {
    return [WORKSPACE_INTERNATIONAL_SENIOR_MANAGER,WORKSPACE_INTERNATIONAL_LOGIST,
        WORKSPACE_INTERNATIONAL_GROUPAGE_LOGIST];
}

function workspace_international_only(): bool {
    return array_intersect(workspace_international_role_codes(),workspace_current_role_codes())!==[];
}

function workspace_international_resources(): array {
    static $resources;
    if ($resources!==null) return $resources;

    $tables=array_map('intval',wquery("SELECT slug,id FROM table_definitions WHERE slug IN (?,?)",
        array_keys(WORKSPACE_INTERNATIONAL_VIEWS))->fetchAll(PDO::FETCH_KEY_PAIR));
    $catalogs=[];
    foreach (wquery("SELECT c.id,c.scope,c.kind,t.id AS table_id,t.slug
        FROM catalogs c LEFT JOIN catalog_bindings b ON b.catalog_id=c.id
        LEFT JOIN table_definitions t ON t.id=b.table_id
        WHERE LEFT(c.kind,14)='international-' OR EXISTS (
            SELECT 1 FROM catalog_bindings ib JOIN table_definitions it ON it.id=ib.table_id
            WHERE ib.catalog_id=c.id AND it.slug IN (?,?))",array_keys(WORKSPACE_INTERNATIONAL_VIEWS)) as $row) {
        $id=(int)$row['id'];
        $catalogs[$id]??=['local'=>$row['scope']==='local','tables'=>[]];
        if (!workspace_international_table($row['slug'])) $catalogs[$id]['local']=false;
        else $catalogs[$id]['tables'][(int)$row['table_id']]=(int)$row['table_id'];
    }
    return $resources=['table'=>$tables[WORKSPACE_INTERNATIONAL_TABLE]??0,'tables'=>$tables,'catalogs'=>$catalogs];
}

function workspace_international_access_allowed(string $type,string $resource,string $action,?int $tableId,array $rules): bool {
    $scoped=workspace_international_only();
    if (!in_array($type,['table','field','catalog'],true)) return !$scoped;
    ['tables'=>$tables,'catalogs'=>$catalogs]=workspace_international_resources();
    $catalog=$type==='catalog' ? ($catalogs[$resource]??null) : null;
    $target=$type==='table' && $tableId===null ? (int)$resource : $tableId;
    $ownTable=in_array($target,$tables,true) && ($type!=='table' || $resource===(string)$target);
    if ($catalog!==null && (!$catalog['local'] || ($tableId!==null && !isset($catalog['tables'][$tableId])))) return false;
    if ($scoped) return $type==='catalog' ? $catalog!==null : $ownTable;
    if (!$ownTable && $catalog===null) return true;
    if (in_array('superadmin',workspace_current_role_codes(),true)) return true;

    $allowedTables=$tableId!==null || $ownTable ? [$target] : array_values($catalog['tables']??[]);
    foreach ($rules as $rule) {
        if ($rule['effect']==='allow' && $rule['resource_type']==='table'
            && in_array((string)$rule['resource_id'],array_map('strval',$allowedTables),true)
            && in_array($rule['action'],['*',$action],true)) {
            return true;
        }
    }
    return false;
}

function workspace_international_catalog_owner(int $catalogId): int {
    $catalog=workspace_international_resources()['catalogs'][$catalogId]??null;
    return !empty($catalog['local']) ? (int)reset($catalog['tables']) : 0;
}

function workspace_international_audit_scope(array $event): int {
    $resources=workspace_international_resources();
    $catalogId=$event['after']['_historyCatalogId']??$event['after']['_historySource']['catalogId']
        ??$event['before']['_historyCatalogId']??null;
    if ($catalogId!==null && isset($resources['catalogs'][(int)$catalogId])) {
        return workspace_international_catalog_owner((int)$catalogId) ?: $resources['table'];
    }
    foreach ($event['after']['tableIds']??[] as $tableId) {
        if (in_array((int)$tableId,$resources['tables'],true)) return (int)$tableId;
    }
    return workspace_international_only() ? $resources['table'] : 0;
}

function workspace_international_senior_permission(string $permission): bool {
    return in_array($permission,[
        'trip.main','trip.edit','trip.delete','trip.row-menu.delete','trip.row-menu.grey',
        'catalog.edit','status.trips','status.edit',
        'display.personal','display.colors','display.lines','display.width','colors.personal',
    ],true);
}
