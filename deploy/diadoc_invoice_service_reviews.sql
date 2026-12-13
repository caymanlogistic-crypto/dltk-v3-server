CREATE TABLE IF NOT EXISTS diadoc_invoice_service_reviews (
    invoice_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    invoice_archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    register_source VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NULL,
    evidence JSON NOT NULL,
    input_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reviewed_at DATETIME(6) NOT NULL,
    CONSTRAINT diadoc_invoice_service_review_document FOREIGN KEY (invoice_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
