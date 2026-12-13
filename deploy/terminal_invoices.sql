CREATE TABLE IF NOT EXISTS terminal_invoice_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    document_id BIGINT UNSIGNED NOT NULL,
    identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    terminal_id BIGINT UNSIGNED NOT NULL,
    seller_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    buyer_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    invoice_number VARCHAR(160) NOT NULL,
    invoice_date DATE NOT NULL,
    total_minor BIGINT UNSIGNED NOT NULL,
    source_files JSON NOT NULL,
    source_lines JSON NOT NULL,
    linked_trips JSON NOT NULL,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    approval JSON NULL,
    UNIQUE KEY terminal_invoice_identity (identity_hash),
    UNIQUE KEY terminal_invoice_source (document_id),
    KEY terminal_invoice_list (invoice_date,id),
    KEY terminal_invoice_party (terminal_id,invoice_date),
    CONSTRAINT terminal_invoice_source_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS terminal_invoice_claims (
    record_id BIGINT UNSIGNED NOT NULL,
    service_key VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    invoice_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (record_id,service_key),
    KEY terminal_invoice_claim_invoice (invoice_id),
    CONSTRAINT terminal_invoice_claim_document FOREIGN KEY (invoice_id) REFERENCES terminal_invoice_documents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS terminal_invoice_originals (
    sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    content MEDIUMBLOB NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
