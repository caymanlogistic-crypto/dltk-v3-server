CREATE TABLE IF NOT EXISTS carrier_inbox_document_analysis (
    document_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    analysis_version SMALLINT UNSIGNED NOT NULL,
    seller_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    facts JSON NOT NULL,
    KEY carrier_inbox_seller (seller_inn),
    CONSTRAINT carrier_inbox_analysis_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
