CREATE TABLE IF NOT EXISTS onec_sync_scope (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    document_start DATE NOT NULL
) ENGINE=InnoDB;

SET @onec_source_present_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND COLUMN_NAME='source_present'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records ADD source_present TINYINT(1) NOT NULL DEFAULT 1'
);
PREPARE onec_source_present_migration FROM @onec_source_present_ddl;
EXECUTE onec_source_present_migration;
DEALLOCATE PREPARE onec_source_present_migration;
