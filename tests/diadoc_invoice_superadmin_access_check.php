<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocRateAccess.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDiadocInvoiceWorkflow.php';

function workspace_current_role_codes(): array { return [$GLOBALS['role']]; }
function workspace_role_matrix_can(string $permission): bool {
    return match ($GLOBALS['role']) {
        'logist'=>$permission==='diadoc.rates.carriers',
        'manager'=>$permission==='diadoc.rates.terminals',
        default=>false,
    };
}
function require_invoice_acl(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$role='superadmin';
require_invoice_acl(diadoc_invoice_inbox_available(includeSuperadmin:true) && !diadoc_invoice_inbox_available()
    && diadoc_invoice_catalog_uses_registry(false) && !diadoc_invoice_catalog_uses_registry(true),
    'Superadmin can open the operational inbox without switching the archive or its notification recipients');
foreach (['carriers','terminals'] as $bucket) {
    require_invoice_acl(diadoc_invoice_inbox_tab_allowed($bucket) && diadoc_invoice_workflow_worker_allowed($bucket)
        && diadoc_rate_override_allowed($bucket),'Superadmin can take the permitted decisions in both categories');
    require_invoice_acl(in_array('revoke',diadoc_invoice_workflow_actions($bucket,'senior_review',
        ['state'=>'different'],[[]],null,null,true),true),'Superadmin has the existing revocation action');
    require_invoice_acl(diadoc_invoice_workflow_actions($bucket,'review',['state'=>'different'],
        [[]],null,null,true)===['approve','revoke'],'Superadmin has the existing senior approval on verified originals');
    require_invoice_acl(!in_array('approve',diadoc_invoice_workflow_actions($bucket,'senior_review',
        ['state'=>'different'],[[]],'A trip or rate is missing.',null),true),'Superadmin must pass the approval validation');
}
foreach (['archive','sent','unclassified'] as $bucket) {
    require_invoice_acl(diadoc_rate_tab_allowed($bucket) && !diadoc_invoice_inbox_tab_allowed($bucket)
        && !diadoc_invoice_workflow_worker_allowed($bucket),'Registry-only categories must stay outside the operational inbox');
}

$role='logist';
require_invoice_acl(diadoc_invoice_inbox_tab_allowed('carriers') && !diadoc_invoice_inbox_tab_allowed('terminals')
    && diadoc_invoice_workflow_worker_allowed('carriers') && !diadoc_rate_override_allowed('carriers')
    && !diadoc_invoice_catalog_uses_registry(false),'Ordinary logist retains carrier-only access and no senior override');
$role='manager';
require_invoice_acl(!diadoc_invoice_inbox_tab_allowed('carriers') && diadoc_invoice_inbox_tab_allowed('terminals')
    && !diadoc_rate_override_allowed('terminals') && !diadoc_invoice_catalog_uses_registry(false),
    'Ordinary manager retains terminal-only access and no senior override');
echo "Superadmin invoice registry and operational permissions passed.\n";
