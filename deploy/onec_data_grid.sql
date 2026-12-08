SET @onec_record_id_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND COLUMN_NAME='record_id'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records ADD record_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, ADD UNIQUE KEY onec_record_id (record_id)'
);
PREPARE onec_record_id_migration FROM @onec_record_id_ddl;
EXECUTE onec_record_id_migration;
DEALLOCATE PREPARE onec_record_id_migration;

CREATE TABLE IF NOT EXISTS onec_data_fields (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    resource VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    field_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    UNIQUE KEY onec_resource_field (resource, field_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO onec_data_fields (resource, field_key)
SELECT DISTINCT record.resource, fields.field_key
FROM onec_data_records AS record
JOIN JSON_TABLE(JSON_KEYS(record.payload),'$[*]' COLUMNS(field_key VARCHAR(255) PATH '$')) AS fields
ORDER BY record.resource, fields.field_key;
