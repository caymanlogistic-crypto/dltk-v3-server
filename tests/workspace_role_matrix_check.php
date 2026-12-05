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
echo "Role matrix compatibility passed\n";
