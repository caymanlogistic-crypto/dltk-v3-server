CREATE TABLE IF NOT EXISTS diadoc_invoice_separate_registers (
    invoice_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    invoice_archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    input_signature CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    seller_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    register_id BIGINT UNSIGNED NULL,
    register_archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    archive_member SMALLINT UNSIGNED NULL,
    evidence JSON NOT NULL,
    checked_at DATETIME(6) NOT NULL,
    CONSTRAINT diadoc_separate_register_invoice FOREIGN KEY (invoice_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE,
    CONSTRAINT diadoc_separate_register_source FOREIGN KEY (register_id) REFERENCES diadoc_documents(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @diadoc_register_lookup_ddl=IF(
    EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='diadoc_documents' AND INDEX_NAME='diadoc_document_box_number'),
    'DO 0',
    'ALTER TABLE diadoc_documents ADD INDEX diadoc_document_box_number (box_id,document_number,id)'
);
PREPARE diadoc_register_lookup_stmt FROM @diadoc_register_lookup_ddl;
EXECUTE diadoc_register_lookup_stmt;
DEALLOCATE PREPARE diadoc_register_lookup_stmt;
