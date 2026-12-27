<?php
declare(strict_types=1);

require __DIR__.'/../app/local-admin/src/WorkspaceRoleMatrix.php';

function workspace_current_role_codes(): array {
    return ['manager'];
}

function wquery(string $sql,array $args): object {
    if ($args!==[WORKSPACE_ROLE_MATRIX_KEY]) throw new RuntimeException('Unexpected fixture query');
    return new class {
        public function fetchColumn(): string {
            return json_encode(['version'=>5,'overrides'=>[
                'catalog.fleet'=>['manager'=>false],
                'removed.permission'=>['manager'=>true],
                'catalog.carriers'=>['manager'=>false],
                'trip.delete'=>['manager'=>false],
                'trip.row-menu.archive'=>['manager'=>false],
                'trip.row-menu.history'=>['manager'=>true],
            ]],JSON_THROW_ON_ERROR);
        }
    };
}

$state=workspace_role_matrix_state();
if ($state!==['version'=>5,'overrides'=>[
    'catalog.carriers'=>['manager'=>false],
    'trip.delete'=>['manager'=>false],
    'trip.row-menu.archive'=>['manager'=>false],
    'trip.row-menu.history'=>['manager'=>true],
]]) throw new RuntimeException('The saved revision and current permission overrides must be preserved');

$delta=workspace_role_matrix_undo_delta(['manager']);
if (($delta['catalog.carriers']??null)!==false || ($delta['trip.delete']??null)!==false
    || isset($delta['catalog.fleet']) || isset($delta['removed.permission']) || isset($delta['trip.row-menu.archive'])) {
    throw new RuntimeException('Undo must use the current permission overrides');
}
$menuRows=workspace_role_matrix_rows()['menu']['Автовывоз · меню строки'];
if (array_keys($menuRows)!==['trip.row-menu.history','trip.row-menu.archive','trip.row-menu.grey',
    'trip.row-menu.delete','trip.row-menu.restore']
    || !workspace_role_matrix_can('trip.archive')
    || workspace_trip_row_menu(true,false)!==['history'=>false,'archiveToggle'=>false,'grey'=>true,'delete'=>false]
    || workspace_trip_row_menu(true,true)!==['history'=>false,'archiveToggle'=>true,'grey'=>false,'delete'=>false]
    || in_array(true,workspace_trip_row_menu(false,false),true)) {
    throw new RuntimeException('Trip row menu visibility must honor both action permissions and independent item settings');
}
$international=[WORKSPACE_INTERNATIONAL_SENIOR_MANAGER];
$senior=['directory_senior_manager'];
// Turning off preparation must never hide an ETRN from an Avtovyvoz role.
foreach (array_keys(workspace_role_matrix_roles()) as $role) {
    $readOnly=['trip.etrn.prepare'=>[$role=>false]];
    if (!workspace_role_matrix_effective('trip.etrn',[$role],$readOnly)) {
        throw new RuntimeException('Read-only ETRN missing for '.$role);
    }
}
$tripDocuments=['trip.etrn','trip.etrn.prepare','trip.ezz'];
foreach ($tripDocuments as $permission) {
    if (!workspace_role_matrix_can($permission)) throw new RuntimeException('Manager cannot use '.$permission);
    foreach (array_keys(workspace_role_matrix_roles()) as $role) {
        if (!workspace_role_matrix_effective($permission,[$role],[])
            || workspace_role_matrix_effective($permission,[$role],[$permission=>[$role=>false]])) {
            throw new RuntimeException('Unexpected trip document default or override for '.$role.' / '.$permission);
        }
    }
    foreach ([...workspace_international_role_codes(),'external'] as $role) {
        if (workspace_role_matrix_effective($permission,[$role],[])) {
            throw new RuntimeException('Trip documents must stay within the Vitrine role matrix.');
        }
    }
}
foreach (['trip.carrier-invoices','trip.terminal-invoices.view','integrations.view','roles.edit'] as $permission) {
    if (workspace_role_matrix_can($permission)) throw new RuntimeException('Unexpected manager access to '.$permission);
}
$terminalObserver='diadoc.inbox.terminals.all';
$seniorLogist=['directory_senior_logist'];
$terminalObserverOverrides=[$terminalObserver=>['directory_senior_logist'=>true]];
if (workspace_role_matrix_effective($terminalObserver,$seniorLogist,[])
    || !workspace_role_matrix_effective($terminalObserver,$seniorLogist,$terminalObserverOverrides)
    || workspace_role_matrix_effective($terminalObserver,['logist'],$terminalObserverOverrides)
    || workspace_role_matrix_effective('diadoc.rates.terminals',$seniorLogist,$terminalObserverOverrides)
    || !workspace_role_matrix_effective('diadoc.rates.terminals',$senior,$terminalObserverOverrides)) {
    throw new RuntimeException('Terminal invoice viewing must be opt-in and separate from working rights.');
}
$allInvoiceApproval='diadoc.workflow.approve.all';
$allInvoiceOverrides=[$allInvoiceApproval=>['directory_senior_logist'=>true,'directory_senior_manager'=>true]];
if (workspace_role_matrix_effective($allInvoiceApproval,$seniorLogist,[])
    || workspace_role_matrix_effective($allInvoiceApproval,$senior,[])
    || !workspace_role_matrix_effective($allInvoiceApproval,$seniorLogist,$allInvoiceOverrides)
    || !workspace_role_matrix_effective($allInvoiceApproval,$senior,$allInvoiceOverrides)
    || workspace_role_matrix_effective('diadoc.rates.terminals',$seniorLogist,$allInvoiceOverrides)
    || workspace_role_matrix_effective('diadoc.rates.carriers',$senior,$allInvoiceOverrides)) {
    throw new RuntimeException('Approval across invoice categories must stay separate from posting rights.');
}
foreach (workspace_international_role_codes() as $role) {
    foreach (['trip.archive','trip.restore','trip.row-menu.archive','trip.row-menu.restore'] as $permission) {
        if (workspace_role_matrix_effective($permission,[$role],[])) {
            throw new RuntimeException('International roles must not enable retired archive actions');
        }
    }
}
$templateView='accounting.templates.view';
$matrix=workspace_role_matrix_rows();
if (!isset($matrix['menu']['Справочники'][$templateView],$matrix['actions']['Справочники']['accounting.templates.edit'])
    || isset($matrix['menu']['Бухгалтерия'])) {
    throw new RuntimeException('Invoice template permissions belong to the directory menu and actions.');
}
foreach ([$templateView,'accounting.templates.edit','trip.billing.view','trip.billing.prepare','trip.billing.issue'] as $permission) {
    foreach ([...array_keys(workspace_role_matrix_roles()),...workspace_international_role_codes(),'external'] as $role) {
        $expected=in_array($role,['manager','directory_senior_manager','directory_senior_logist','superadmin'],true);
        if (workspace_role_matrix_effective($permission,[$role],[])!==$expected
            || workspace_role_matrix_effective($permission,[$role],[$permission=>[$role=>false]])) {
            throw new RuntimeException('Unexpected billing access for '.$role.' / '.$permission);
        }
    }
}
if (workspace_role_matrix_effective($templateView,$international,[])
    || workspace_role_matrix_effective($templateView,$senior,[$templateView=>['directory_senior_manager'=>false]])) {
    throw new RuntimeException('Invoice template visibility must honor the scope of the role and explicit denial.');
}
foreach (workspace_international_role_codes() as $role) {
    foreach (['trip.archive','trip.restore','trip.row-menu.archive','trip.row-menu.restore'] as $permission) {
        if (workspace_role_matrix_effective($permission,[$role],[])) {
            throw new RuntimeException('International roles must not enable retired archive actions');
        }
    }
}
$overrides=['trip.edit'=>['directory_senior_manager'=>false]];
if (!workspace_role_matrix_effective('trip.edit',$international,[])
    || !workspace_role_matrix_effective('catalog.edit',$international,[])
    || workspace_role_matrix_effective('trip.edit',$international,$overrides)
    || !workspace_role_matrix_effective('users.password',$senior,[])
    || workspace_role_matrix_effective('users.password',$international,[])
    || workspace_role_matrix_effective('display.defaults',$international,[])) {
    throw new RuntimeException('The International role inherits record edits without global employee or layout access');
}

foreach (array_keys(workspace_role_matrix_roles()) as $role) {
    if (!workspace_role_matrix_effective('trip.cell-history',[$role],[])) {
        throw new RuntimeException('Each working Vitrine role can view scoped cell history');
    }
}
foreach (['manager','logist','dispatcher',WORKSPACE_INTERNATIONAL_SENIOR_MANAGER,'external'] as $role) {
    if (workspace_role_matrix_effective('journal.history',[$role],[])) {
        throw new RuntimeException('Trip cell history does not confer journal access');
    }
}
if (workspace_role_matrix_effective('trip.cell-history',$international,[])
    || workspace_role_matrix_effective('trip.cell-history',['external'],[])
    || workspace_role_matrix_effective('trip.cell-history',['manager'],['trip.cell-history'=>['manager'=>false]])) {
    throw new RuntimeException('Cell history remains scoped and can be disabled for a role');
}

echo "Role matrix compatibility passed\n";
