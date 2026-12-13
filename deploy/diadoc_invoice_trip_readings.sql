CREATE TABLE IF NOT EXISTS diadoc_invoice_trip_readings (
    invoice_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    invoice_archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_key VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    parser_version SMALLINT UNSIGNED NOT NULL,
    reading JSON NOT NULL,
    checked_at DATETIME(6) NOT NULL,
    CONSTRAINT diadoc_trip_reading_invoice FOREIGN KEY (invoice_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
