<?php
declare(strict_types=1);

require __DIR__.'/../app/local-admin/src/bootstrap.php';
require __DIR__.'/../app/local-admin/src/Workspace.php';

if (function_exists('vitrine_data')) {
    throw new RuntimeException('This test must use the undo route dependencies without loading Vitrine.');
}

$record = ['values_json'=>'{"A":"Сдан"}','baseline_json'=>'{"A":"В работе"}','metadata_zlib'=>null];
$cases = [
    [[], 'Сдан', true],
    [['active'=>true,'value'=>'Сдан'], 'Сдан', true],
    [['active'=>true,'value'=>''], '', false],
    [['active'=>false], 'В работе', false],
    [['status_name'=>'Сдан','active'=>true,'value'=>'В работе'], 'Сдан', true],
];
foreach ($cases as [$version,$expected,$locked]) {
    $status = workspace_trip_delivered_status($record,$version);
    if ($status!==$expected || workspace_trip_delivered_name($status)!==$locked) {
        throw new RuntimeException('Undo must resolve the trip status before checking the protected fields.');
    }
}
echo "Undo delivery status checks passed.\n";
