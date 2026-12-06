-- A queryable schema for the captured Excel fields in the isolated International QA database.
CREATE TABLE IF NOT EXISTS international_workbook_fields (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sheet_id BIGINT UNSIGNED NOT NULL,
    source_column VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    heading TEXT NULL,
    semantic_key VARCHAR(64) CHARACTER SET ascii NULL,
    PRIMARY KEY (id),
    UNIQUE KEY (sheet_id, source_column),
    KEY (semantic_key),
    FOREIGN KEY (sheet_id) REFERENCES international_import_sheets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_workbook_values (
    source_row_id BIGINT UNSIGNED NOT NULL,
    field_id BIGINT UNSIGNED NOT NULL,
    value_type VARCHAR(16) CHARACTER SET ascii NOT NULL,
    text_value LONGTEXT NULL,
    numeric_value DOUBLE NULL,
    temporal_value DATETIME(6) NULL,
    clock_value TIME(6) NULL,
    duration_seconds DOUBLE NULL,
    bool_value BOOLEAN NULL,
    error_code VARCHAR(32) NULL,
    formula TEXT NULL,
    number_format TEXT NULL,
    PRIMARY KEY (source_row_id, field_id),
    KEY (field_id, temporal_value),
    KEY (field_id, numeric_value),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id),
    FOREIGN KEY (field_id) REFERENCES international_workbook_fields(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
