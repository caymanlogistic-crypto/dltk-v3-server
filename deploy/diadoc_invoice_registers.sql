CREATE TABLE IF NOT EXISTS diadoc_invoice_registers (
    document_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    partner_box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    invoice_number VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
    invoice_date DATE NOT NULL,
    seller_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    total_minor BIGINT UNSIGNED NULL,
    archive_member SMALLINT UNSIGNED NOT NULL,
    KEY diadoc_invoice_register_lookup (box_id,partner_box_id,invoice_number,invoice_date),
    CONSTRAINT diadoc_invoice_register_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
