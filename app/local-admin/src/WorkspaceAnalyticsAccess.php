<?php
declare(strict_types=1);

const WORKSPACE_ANALYTICS_SHARED_REPORTS=[
    'freight'=>['summary','clients','carriers','managers','logists'],
    'terminal'=>['summary','clients','terminals','managers'],
];
const WORKSPACE_ANALYTICS_SHARED_ROLES=[
    'directory_senior_logist'=>'Старший логист',
    'directory_senior_manager'=>'Старший менеджер',
];
const WORKSPACE_ANALYTICS_ACCESS_PREFIX='analytics-report-access:';

function workspace_analytics_grant_key(string $direction,string $report,string $role): string {
    return WORKSPACE_ANALYTICS_ACCESS_PREFIX.$direction.':'.$report.':'.$role;
}

function workspace_analytics_scoped_tabs(array $roles,array $activeKeys): array {
    $tabs=['freight'=>[],'terminal'=>[]];
    foreach (WORKSPACE_ANALYTICS_SHARED_REPORTS as $direction=>$reports) {
        foreach ($reports as $report) {
            foreach ($roles as $role) {
                if (isset($activeKeys[workspace_analytics_grant_key($direction,$report,$role)])) {
                    $tabs[$direction][]=$report;
                    break;
                }
            }
        }
    }
    return $tabs;
}

function workspace_analytics_active_grants(): array {
    return array_fill_keys(wquery("SELECT `key` FROM workspace_meta WHERE `key` LIKE ? AND JSON_UNQUOTE(value)='true'",
        [WORKSPACE_ANALYTICS_ACCESS_PREFIX.'%'])->fetchAll(PDO::FETCH_COLUMN),true);
}

// A null scope denotes an existing full analytics permission.
function workspace_analytics_access_scope(): ?array {
    if (workspace_role_matrix_can('analytics.view')) return null;
    if (workspace_analytics_can_share()) {
        $tabs=WORKSPACE_ANALYTICS_SHARED_REPORTS;
    } else {
        $roles=array_keys(array_intersect_key(WORKSPACE_ANALYTICS_SHARED_ROLES,array_flip(workspace_current_role_codes())));
        if (!$roles) return ['freight'=>[],'terminal'=>[]];
        $tabs=workspace_analytics_scoped_tabs($roles,workspace_analytics_active_grants());
    }
    if (!$tabs['freight'] && !$tabs['terminal']) return $tabs;
    $tableId=(int)wquery("SELECT id FROM table_definitions WHERE slug='vyvoz'")->fetchColumn();
    if (!$tableId || !workspace_can('table',(string)$tableId,'view',$tableId) ||
        !workspace_can('field','F','view',$tableId)) return ['freight'=>[],'terminal'=>[]];
    if (!workspace_can('field','S','view',$tableId)) {
        $tabs['freight']=array_values(array_diff($tabs['freight'],['carriers']));
    }
    return $tabs;
}

function workspace_analytics_can_enter(): bool {
    $scope=workspace_analytics_access_scope();
    return $scope===null || $scope['freight'] || $scope['terminal'];
}

function workspace_analytics_require_tab(?array $scope,string $direction,string $report): void {
    if ($scope!==null && !in_array($report,$scope[$direction]??[],true)) {
        throw new ApiError('analytics_access','Нет доступа к этому отчёту.',403);
    }
}

function workspace_analytics_can_share(): bool {
    return workspace_role_matrix_can('analytics.share');
}

function workspace_analytics_sharing_controls(string $direction,string $report): ?array {
    if (!in_array($report,WORKSPACE_ANALYTICS_SHARED_REPORTS[$direction]??[],true) ||
        !workspace_analytics_can_share()) return null;
    $grants=workspace_analytics_active_grants();
    $controls=[];
    foreach (WORKSPACE_ANALYTICS_SHARED_ROLES as $role=>$label) {
        $controls[]=['role'=>$role,'label'=>$label,
            'allowed'=>isset($grants[workspace_analytics_grant_key($direction,$report,$role)])];
    }
    return ['direction'=>$direction,'report'=>$report,'roles'=>$controls];
}

function workspace_analytics_save_grant(array $body): array {
    if (!workspace_analytics_can_share()) throw new ApiError('forbidden','Нет права управлять доступом к отчётам.',403);
    $direction=$body['direction']??null;
    $report=$body['report']??null;
    $role=$body['role']??null;
    $allowed=$body['allowed']??null;
    if (!is_string($direction) || !is_string($report) ||
        !in_array($report,WORKSPACE_ANALYTICS_SHARED_REPORTS[$direction]??[],true) ||
        !is_string($role) || !isset(WORKSPACE_ANALYTICS_SHARED_ROLES[$role]) || !is_bool($allowed)) {
        throw new ApiError('analytics_access','Укажите направление, отчёт, роль и состояние доступа.',422);
    }
    $key=workspace_analytics_grant_key($direction,$report,$role);
    return workspace_transaction(static function() use ($key,$direction,$report,$role,$allowed): array {
        $before=wquery('SELECT value FROM workspace_meta WHERE `key`=?',[$key])->fetchColumn()==='true';
        if ($before!==$allowed) {
            wquery('INSERT INTO workspace_meta (`key`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                [$key,wjson($allowed)]);
            $scope=['direction'=>$direction,'report'=>$report,'role'=>WORKSPACE_ANALYTICS_SHARED_ROLES[$role]];
            workspace_audit(['category'=>'management','label'=>'Доступ к сводному отчёту','action'=>'edit',
                'before'=>$scope+['allowed'=>$before],'after'=>$scope+['allowed'=>$allowed]]);
        }
        return ['allowed'=>$allowed];
    });
}
