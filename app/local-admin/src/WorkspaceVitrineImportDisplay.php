<?php
declare(strict_types=1);

// Bump the version if the imported display format or the covered fields change.
const VITRINE_IMPORT_DISPLAY_VERSION = 2;
const VITRINE_IMPORT_COMMENT_DISPLAY_VERSION = 1;

function vitrine_import_display_indexes(): array {
    static $indexes;
    if ($indexes!==null) return $indexes;
    $fields=['B','D','E',...WORKSPACE_TRIP_STORAGE_INPUTS,...WORKSPACE_TRIP_STORAGE_FIELDS,
        ...WORKSPACE_TRIP_SERVICE_FIELDS,...array_keys(WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS),
        WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN,...array_keys(WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS)];
    foreach (WORKSPACE_TRIP_TOTAL_FIELDS as $total=>$inputs) array_push($fields,$total,...$inputs);
    return $indexes=array_fill_keys(array_map('column_number',$fields),true);
}

function vitrine_import_display_version(array $indexes): int {
    if (!$indexes || array_diff_key($indexes,vitrine_import_display_indexes())) return 0;
    // A v1 payload cannot distinguish an empty release from a release it never projected.
    return isset($indexes[column_number('D')]) ? 2 : 1;
}

function vitrine_import_display_enabled(int $minimumVersion=1): bool {
    static $enabledVersion;
    $enabledVersion ??= (int)wquery("SELECT JSON_UNQUOTE(value) FROM workspace_meta
        WHERE `key`='vitrine_import_display_projection' AND JSON_TYPE(value)='INTEGER'")->fetchColumn();
    return $enabledVersion >= $minimumVersion && $enabledVersion <= VITRINE_IMPORT_DISPLAY_VERSION;
}

function vitrine_import_display_read(string $fields,string $from,string $where,array $args,bool $project,
    string $needsMetadata='TRUE',int $minimumVersion=1): PDOStatement {
    if ($project && vitrine_import_display_enabled($minimumVersion)) {
        try {
            return wquery("SELECT $fields, p.payload AS import_display,
                IF(($needsMetadata) AND p.record_id IS NULL,r.metadata_zlib,NULL) AS metadata_zlib
                $from LEFT JOIN record_import_display p ON p.record_id=r.id AND ($needsMetadata)
                    AND p.projection_version BETWEEN $minimumVersion AND ".VITRINE_IMPORT_DISPLAY_VERSION."
                    AND JSON_TYPE(p.payload)='OBJECT'
                    AND p.source_sha=UNHEX(SHA2(r.metadata_zlib,256))
                $where",$args);
        } catch (PDOException $error) {
            // An optional projection may be absent, use an earlier schema or lack the reader grant.
            if (!in_array($error->errorInfo[1]??null,[1054,1142,1146],true)) throw $error;
        }
    }
    return wquery("SELECT $fields, IF($needsMetadata,r.metadata_zlib,NULL) AS metadata_zlib $from $where",$args);
}

function vitrine_import_comment_display_read(string $fields,string $from,string $where,array $args,
    string $needsMetadata): ?PDOStatement {
    static $enabled;
    $version=VITRINE_IMPORT_COMMENT_DISPLAY_VERSION;
    $enabled ??= (int)wquery("SELECT JSON_UNQUOTE(value) FROM workspace_meta
        WHERE `key`='vitrine_import_comment_projection' AND JSON_TYPE(value)='INTEGER'")->fetchColumn()===$version;
    if (!$enabled) return null;
    try {
        return wquery("SELECT $fields, p.display_value AS import_comment,
            IF(($needsMetadata) AND p.record_id IS NULL,r.metadata_zlib,NULL) AS metadata_zlib
            $from LEFT JOIN record_import_comment_display p ON p.record_id=r.id AND ($needsMetadata)
                AND p.projection_version=$version AND p.source_sha=UNHEX(SHA2(r.metadata_zlib,256))
            $where",$args);
    } catch (PDOException $error) {
        if (!in_array($error->errorInfo[1]??null,[1054,1142,1146],true)) throw $error;
        $enabled=false;
        return null;
    }
}
