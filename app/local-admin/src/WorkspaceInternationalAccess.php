<?php
declare(strict_types=1);

const WORKSPACE_INTERNATIONAL_TABLE = 'international';
const WORKSPACE_INTERNATIONAL_ORDER_DATE = 'C';
const WORKSPACE_INTERNATIONAL_MONTH_FIELDS = ['M','L','W','R'];
const WORKSPACE_INTERNATIONAL_SENIOR_MANAGER = 'directory_intl_senior_manager';
const WORKSPACE_INTERNATIONAL_SENIOR_MANAGER_NAME = 'Старший менеджер (международка)';

function workspace_vitrine_order_date_field(?string $slug): ?string {
    return match ($slug) {
        'vyvoz'=>'F',
        WORKSPACE_INTERNATIONAL_TABLE=>WORKSPACE_INTERNATIONAL_ORDER_DATE,
        default=>null,
    };
}

function workspace_international_only(): bool {
    return in_array(WORKSPACE_INTERNATIONAL_SENIOR_MANAGER,workspace_current_role_codes(),true);
}

function workspace_international_resources(): array {
    static $resources;
    if ($resources!==null) return $resources;

    $table=(int)wquery('SELECT id FROM table_definitions WHERE slug=?',[WORKSPACE_INTERNATIONAL_TABLE])->fetchColumn();
    $catalogs=[];
    foreach (wquery("SELECT c.id,(c.scope='local'
            AND EXISTS (SELECT 1 FROM catalog_bindings b WHERE b.catalog_id=c.id AND b.table_id=?)
            AND NOT EXISTS (SELECT 1 FROM catalog_bindings b WHERE b.catalog_id=c.id AND b.table_id<>?)) AS exclusive
        FROM catalogs c WHERE c.kind LIKE 'international-%'
            OR EXISTS (SELECT 1 FROM catalog_bindings b WHERE b.catalog_id=c.id AND b.table_id=?)",[$table,$table,$table]) as $row) {
        $catalogs[(int)$row['id']]=(bool)$row['exclusive'];
    }
    return $resources=['table'=>$table,'catalogs'=>$catalogs];
}

function workspace_international_access_allowed(string $type,string $resource,string $action,?int $tableId,array $rules): bool {
    $scoped=workspace_international_only();
    if (!in_array($type,['table','field','catalog'],true)) return !$scoped;

    ['table'=>$international,'catalogs'=>$catalogs]=workspace_international_resources();
    $catalog=$type==='catalog' && array_key_exists($resource,$catalogs);
    $ownTable=$international>0 && ($type==='table'
        ? $resource===(string)$international && ($tableId===null || $tableId===$international)
        : $tableId===$international);
    if ($scoped) {
        if ($type==='catalog') return ($catalogs[$resource]??false) && ($tableId===null || $ownTable);
        return $ownTable;
    }
    if (!$ownTable && !$catalog) return true;
    if ($catalog && (!$catalogs[$resource] || ($tableId!==null && !$ownTable))) return false;
    if (in_array('superadmin',workspace_current_role_codes(),true)) return true;
    foreach ($rules as $rule) {
        if ($international>0 && $rule['effect']==='allow' && $rule['resource_type']==='table'
            && $rule['resource_id']===(string)$international && in_array($rule['action'],['*',$action],true)) {
            return true;
        }
    }
    return false;
}

function workspace_international_catalog_owner(int $catalogId): int {
    $resources=workspace_international_resources();
    return ($resources['catalogs'][$catalogId]??false) ? $resources['table'] : 0;
}

function workspace_international_audit_scope(array $event): int {
    if (workspace_international_only()) return workspace_international_resources()['table'];
    $catalogId=$event['after']['_historyCatalogId']??$event['after']['_historySource']['catalogId']
        ??$event['before']['_historyCatalogId']??null;
    $tableIds=$event['after']['tableIds']??[];
    if ($catalogId===null && !$tableIds) return 0;
    $resources=workspace_international_resources();
    return isset($resources['catalogs'][(int)$catalogId]) || in_array($resources['table'],$tableIds,true)
        ? $resources['table'] : 0;
}

function workspace_international_senior_permission(string $permission): bool {
    return in_array($permission,[
        'trip.main','trip.edit','trip.archive','trip.restore','trip.delete',
        'trip.row-menu.archive','trip.row-menu.restore','trip.row-menu.delete','trip.row-menu.grey',
        'catalog.edit','status.trips','status.edit',
        'display.personal','display.colors','display.lines','display.width','colors.personal',
    ],true);
}
