<?php
declare(strict_types=1);

require __DIR__.'/../app/local-admin/src/WorkspaceRoleMatrix.php';

function wquery(string $sql,array $args): object {
    if ($args!==[WORKSPACE_ROLE_MATRIX_KEY]) throw new RuntimeException('Unexpected fixture query');
    return new class {
        public function fetchColumn(): string {
            return json_encode(['version'=>5,'overrides'=>[
                'catalog.fleet'=>['manager'=>false],
                'removed.permission'=>['manager'=>true],
                'catalog.carriers'=>['manager'=>false],
                'trip.delete'=>['manager'=>false],
            ]],JSON_THROW_ON_ERROR);
        }
    };
}

$state=workspace_role_matrix_state();
if ($state!==['version'=>5,'overrides'=>[
    'catalog.carriers'=>['manager'=>false],
    'trip.delete'=>['manager'=>false],
]]) throw new RuntimeException('The saved revision and current permission overrides must be preserved');

$delta=workspace_role_matrix_undo_delta(['manager']);
if (($delta['catalog.carriers']??null)!==false || ($delta['trip.delete']??null)!==false
    || isset($delta['catalog.fleet']) || isset($delta['removed.permission'])) {
    throw new RuntimeException('Undo must use the current permission overrides');
}
echo "Role matrix compatibility passed\n";
