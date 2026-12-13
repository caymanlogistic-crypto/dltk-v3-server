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
foreach (['trip.billing.view','trip.billing.prepare','trip.billing.issue'] as $permission) {
    if (!workspace_role_matrix_effective($permission,['superadmin'],[])) {
        throw new RuntimeException('Superadmin must retain access to trip billing.');
    }
    foreach (array_keys(workspace_role_matrix_roles()) as $role) {
        if ($role!=='superadmin' && workspace_role_matrix_effective($permission,[$role],[$permission=>[$role=>true]])) {
            throw new RuntimeException('Trip billing visibility cannot be granted to '.$role);
        }
    }
}
foreach (workspace_international_role_codes() as $role) {
    foreach (['trip.archive','trip.restore','trip.row-menu.archive','trip.row-menu.restore'] as $permission) {
        if (workspace_role_matrix_effective($permission,[$role],[])) {
            throw new RuntimeException('International roles must not enable retired archive actions');
        }
    }
}
$templateView='accounting.templates.view';
foreach (workspace_role_matrix_roles() as $role=>$label) {
    $expected=in_array($role,[...WORKSPACE_ROLE_MATRIX_SENIOR,'superadmin'],true);
    if (workspace_role_matrix_effective($templateView,[$role],[])!==$expected) {
        throw new RuntimeException('Unexpected invoice template visibility for '.$role);
    }
}
if (workspace_role_matrix_effective($templateView,$international,[])
    || workspace_role_matrix_effective($templateView,$senior,[$templateView=>['directory_senior_manager'=>false]])) {
    throw new RuntimeException('Invoice template visibility must honor the scope of the role and explicit denial.');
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
