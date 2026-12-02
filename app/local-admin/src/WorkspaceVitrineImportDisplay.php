<?php
declare(strict_types=1);

// Bump the version if the imported display format or the covered fields change.
const VITRINE_IMPORT_DISPLAY_VERSION = 1;

function vitrine_import_display_indexes(): array {
    static $indexes;
    if ($indexes!==null) return $indexes;
    $fields=['B','E',...WORKSPACE_TRIP_STORAGE_INPUTS,...WORKSPACE_TRIP_STORAGE_FIELDS,
        ...WORKSPACE_TRIP_SERVICE_FIELDS,...array_keys(WORKSPACE_TRIP_SERVICE_OPERATION_COLUMNS),
        WORKSPACE_TRIP_SERVICE_EXTRAS_COLUMN,...array_keys(WORKSPACE_TRIP_TERMINAL_TOTAL_LABELS)];
    foreach (WORKSPACE_TRIP_TOTAL_FIELDS as $total=>$inputs) array_push($fields,$total,...$inputs);
    return $indexes=array_fill_keys(array_map('column_number',$fields),true);
}

function vitrine_import_display_enabled(): bool {
    static $enabled;
    return $enabled ??= (int)wquery("SELECT 1 FROM workspace_meta
        WHERE `key`='vitrine_import_display_projection' AND JSON_TYPE(value)='INTEGER' AND JSON_UNQUOTE(value)=?",
        [VITRINE_IMPORT_DISPLAY_VERSION])->fetchColumn()===1;
}

function vitrine_import_display_read(string $fields,string $from,string $where,array $args,bool $project,
    string $needsMetadata='TRUE'): PDOStatement {
    if ($project && vitrine_import_display_enabled()) {
        try {
            return wquery("SELECT $fields, p.payload AS import_display,
                IF(($needsMetadata) AND p.record_id IS NULL,r.metadata_zlib,NULL) AS metadata_zlib
                $from LEFT JOIN record_import_display p ON p.record_id=r.id AND ($needsMetadata)
                    AND p.projection_version=".VITRINE_IMPORT_DISPLAY_VERSION." AND JSON_TYPE(p.payload)='OBJECT'
                    AND p.source_sha=UNHEX(SHA2(r.metadata_zlib,256))
                $where",$args);
        } catch (PDOException $error) {
            // An optional projection may be absent, use an earlier schema or lack the reader grant.
            if (!in_array($error->errorInfo[1]??null,[1054,1142,1146],true)) throw $error;
        }
    }
    return wquery("SELECT $fields, IF($needsMetadata,r.metadata_zlib,NULL) AS metadata_zlib $from $where",$args);
}
