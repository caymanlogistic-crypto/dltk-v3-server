CREATE TABLE IF NOT EXISTS diadoc_invoice_recognition (
    document_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    recognition_version SMALLINT UNSIGNED NOT NULL,
    is_invoice BOOLEAN NOT NULL,
    seller_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    seller_conflict BOOLEAN NOT NULL DEFAULT FALSE,
    invoice_title VARCHAR(255) NULL,
    recognized_at DATETIME(6) NOT NULL,
    retry_at DATETIME(6) NULL,
    CONSTRAINT diadoc_invoice_recognition_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
