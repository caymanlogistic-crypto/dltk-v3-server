<?php
declare(strict_types=1);
require_once __DIR__.'/Format.php';

const WORKSPACE_TRIP_DELIVERED = 'сдан';
const WORKSPACE_TRIP_DELIVERED_MESSAGE = 'Рейс сдан. Чтобы изменить его, сначала выберите другой статус в столбце A.';

function vitrine_status_key(string $name): string {
    return mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u',' ',$name)), 'UTF-8');
}

function workspace_trip_delivered_name(string $name): bool {
    return vitrine_status_key($name)===WORKSPACE_TRIP_DELIVERED;
}

function workspace_trip_delivery_versions(array $ids): array {
    if (!$ids) return [];
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    return array_column(wquery("SELECT record_id,value,active,status_id FROM cell_versions
        WHERE field_key='A' AND record_id IN ($placeholders)",$ids)->fetchAll(),null,'record_id');
}

function workspace_trip_delivery_statuses(array $table): array {
    static $statuses=[];
    return $statuses[$table['id']] ??= array_column(workspace_status_catalog($table)['statuses'], 'name', 'id');
}

function workspace_trip_delivered_record(array $record,array $version,array $statusNames,
    ?array $metadata=null,?array $values=null,?array $baseline=null): bool {
    if (isset($statusNames[$version['status_id']??0])) {
        return workspace_trip_delivered_name($statusNames[$version['status_id']]);
    }
    if (!empty($version['active'])) return workspace_trip_delivered_name((string)$version['value']);
    $metadata ??= blob_json($record['metadata_zlib']??null);
    $imported=display_cell($metadata[1]??[]);
    if ($imported!==null) return workspace_trip_delivered_name($imported);
    $stored=$version
        ? ($baseline ?? json_decode($record['baseline_json'],true,512,JSON_THROW_ON_ERROR))
        : ($values ?? json_decode($record['values_json'],true,512,JSON_THROW_ON_ERROR));
    return is_string($stored['A']??null) && workspace_trip_delivered_name($stored['A']);
}

function workspace_trip_delivered_error(array $table): never {
    throw new ApiError('trip_delivered',workspace_can('field','A','view',$table['id'])
        ? WORKSPACE_TRIP_DELIVERED_MESSAGE : 'Рейс доступен только для просмотра.',409);
}

function workspace_trip_require_open_records(array $table,array $records): void {
    if ($table['slug']!=='vyvoz' || !$records) return;
    $versions=workspace_trip_delivery_versions(array_column($records,'id'));
    $statusNames=workspace_trip_delivery_statuses($table);
    foreach ($records as $record) {
        if (workspace_trip_delivered_record($record,$versions[$record['id']]??[],$statusNames)) {
            workspace_trip_delivered_error($table);
        }
    }
}
