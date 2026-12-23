<?php
declare(strict_types=1);

const WORKSPACE_ETRN_COMMON_DEFAULTS_KEY='trip_etrn_common_defaults';
const WORKSPACE_ETRN_COMMON_DEFAULT_FIELDS=[
    'cargoCondition','package','seal','weightMethod','mark','containerCode','loadingPlaces',
    'vehicleOwnership','vehicleMaxWeight','trailerOwnership','trailerMaxWeight','trailerCapacity',
];

function workspace_trip_etrn_common_defaults(bool $lock=false): array {
    $raw=wquery('SELECT value FROM workspace_meta WHERE `key`=?'.($lock ? ' FOR UPDATE' : ''),
        [WORKSPACE_ETRN_COMMON_DEFAULTS_KEY])->fetchColumn();
    $stored=json_decode((string)$raw,true);
    if (!is_array($stored)) return [];
    return array_filter(array_intersect_key($stored,array_fill_keys(WORKSPACE_ETRN_COMMON_DEFAULT_FIELDS,true)),
        static fn(mixed $value): bool=>is_string($value) && $value!=='');
}
