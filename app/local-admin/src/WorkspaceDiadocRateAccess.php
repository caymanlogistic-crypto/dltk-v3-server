<?php
declare(strict_types=1);

function diadoc_rate_full_archive_allowed(): bool {
    return in_array('superadmin',workspace_current_role_codes(),true);
}

function diadoc_incoming_invoice_updated_rules(): bool {
    return function_exists('runtime_config') && (runtime_config()['DIADOC_INCOMING_INVOICE_WORKFLOW_V2']??null)==='1';
}

function diadoc_rate_tab_allowed(string $bucket): bool {
    if (diadoc_rate_full_archive_allowed()) return true;
    return in_array($bucket,['carriers','terminals'],true)
        && (workspace_role_matrix_can('diadoc.inbox.'.$bucket.'.all') || workspace_role_matrix_can('diadoc.rates.'.$bucket)
            || diadoc_invoice_workflow_all_approval_allowed());
}

function diadoc_rate_default_tab(): string {
    return diadoc_rate_full_archive_allowed() || workspace_role_matrix_can('diadoc.rates.carriers')
        || !diadoc_rate_tab_allowed('terminals') ? 'carriers' : 'terminals';
}

function diadoc_rate_read_only(string $bucket): bool {
    return in_array($bucket,['carriers','terminals'],true) && !diadoc_rate_full_archive_allowed()
        && !workspace_role_matrix_can('diadoc.rates.'.$bucket);
}

function diadoc_invoice_require_registry(): void {
    if (!diadoc_rate_full_archive_allowed()) {
        throw new ApiError('forbidden','Реестр Диадока доступен суперадминистратору.',403);
    }
}

function diadoc_invoice_inbox_tab_allowed(string $bucket): bool {
    return in_array($bucket,['carriers','terminals'],true) && diadoc_rate_tab_allowed($bucket);
}

function diadoc_invoice_inbox_available(bool $includeSuperadmin=false): bool {
    return ($includeSuperadmin || !diadoc_rate_full_archive_allowed())
        && (diadoc_invoice_inbox_tab_allowed('carriers') || diadoc_invoice_inbox_tab_allowed('terminals'));
}

function diadoc_invoice_catalog_uses_registry(bool $workingInbox): bool {
    return !$workingInbox && diadoc_rate_full_archive_allowed();
}

function diadoc_rate_require_tab(string $bucket): void {
    if (!diadoc_rate_tab_allowed($bucket)) throw new ApiError('forbidden','Эта вкладка счетов недоступна.',403);
    if (in_array($bucket,['unclassified','sent','archive'],true)) return;
    $table=workspace_table('vyvoz');
    workspace_require('table',(string)$table['id'],'view',$table['id']);
    $partyField=$bucket==='terminals' ? 'E' : 'S';
    foreach ([$partyField,'F','H'] as $field) workspace_require('field',$field,'view',$table['id']);
    $catalog=vitrine_catalog_links($table)[$partyField]['id']??null;
    if ($catalog===null) throw new ApiError('forbidden','Справочник поставщиков недоступен.',403);
    workspace_require('catalog',(string)$catalog,'view',$table['id']);
}

function diadoc_rate_my_carriers(array $table): array {
    $catalog=vitrine_catalog_links($table)['S']['id']??null;
    $actor=(int)workspace_current_user()['id'];
    return $catalog===null ? [] : array_filter(workspace_carrier_logist_accounts($catalog),
        static fn($user): bool=>(int)$user===$actor);
}

function diadoc_rate_carrier_scope(array $table,bool $working=false): ?array {
    if (diadoc_incoming_invoice_updated_rules()) return null;
    $roles=workspace_current_role_codes();
    if (array_intersect(['superadmin','directory_senior_logist'],$roles)
        || (!$working && (workspace_role_matrix_can('diadoc.inbox.carriers.all')
            || diadoc_invoice_workflow_all_approval_allowed()))) return null;
    return diadoc_rate_my_carriers($table);
}

function diadoc_rate_senior_carrier_inbox(string $bucket,bool $working=false): bool {
    if ($bucket!=='carriers' || diadoc_incoming_invoice_updated_rules()) return false;
    $roles=workspace_current_role_codes();
    return in_array('directory_senior_logist',$roles,true) && !in_array('superadmin',$roles,true)
        && ($working || (!workspace_role_matrix_can('diadoc.inbox.carriers.all')
            && !diadoc_invoice_workflow_all_approval_allowed()));
}

function diadoc_rate_carrier_allowed(?string $inn,array $directory,?array $scope): bool {
    if ($scope===null) return true;
    $ids=$directory[1][$inn]??[];
    return $ids!==[] && !array_diff_key(array_fill_keys($ids,true),$scope);
}

function diadoc_rate_override_allowed(string $bucket): bool {
    if (diadoc_rate_full_archive_allowed() && in_array($bucket,['carriers','terminals'],true)) return true;
    $role=$bucket==='carriers' ? 'directory_senior_logist' : 'directory_senior_manager';
    return in_array($role,workspace_current_role_codes(),true)
        && workspace_role_matrix_can('diadoc.rates.'.$bucket);
}

function diadoc_invoice_workflow_all_approval_allowed(): bool {
    return diadoc_rate_full_archive_allowed()
        || ((bool)array_intersect(['directory_senior_logist','directory_senior_manager'],workspace_current_role_codes())
            && workspace_role_matrix_can('diadoc.workflow.approve.all'));
}

function diadoc_invoice_workflow_worker_allowed(string $bucket): bool {
    if (diadoc_rate_full_archive_allowed()) return in_array($bucket,['carriers','terminals'],true);
    if ($bucket==='terminals') return diadoc_incoming_invoice_updated_rules()
        ? workspace_role_matrix_can('diadoc.rates.terminals')
            && (bool)array_intersect(['manager','directory_senior_manager'],workspace_current_role_codes())
        : diadoc_rate_override_allowed($bucket);
    return $bucket==='carriers' && workspace_role_matrix_can('diadoc.rates.carriers')
        && (bool)array_intersect(['logist','directory_senior_logist'],workspace_current_role_codes());
}
