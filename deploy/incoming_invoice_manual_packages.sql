CREATE TABLE IF NOT EXISTS incoming_invoice_manual_packages (
    document_id BIGINT UNSIGNED PRIMARY KEY,
    invoice_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    buyer_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    uploaded_by BIGINT UNSIGNED NOT NULL,
    invoice_facts JSON NOT NULL,
    closing_documents JSON NOT NULL,
    uploaded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY incoming_invoice_manual_identity (invoice_key,buyer_inn),
    CONSTRAINT incoming_invoice_manual_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
