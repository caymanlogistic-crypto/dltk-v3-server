CREATE TABLE IF NOT EXISTS diadoc_invoice_approvals (
    document_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    bucket ENUM('carriers','terminals') NOT NULL,
    seller_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    approved_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT diadoc_invoice_approval_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
