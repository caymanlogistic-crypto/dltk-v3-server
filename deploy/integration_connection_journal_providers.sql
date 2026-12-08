SET @connection_provider_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'integration_connection_journal'
            AND COLUMN_NAME = 'provider'
    ),
    'SELECT 1',
    'ALTER TABLE integration_connection_journal ADD COLUMN provider VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''onec-demo'' AFTER id'
);
PREPARE connection_provider_stmt FROM @connection_provider_sql;
EXECUTE connection_provider_stmt;
DEALLOCATE PREPARE connection_provider_stmt;
