CREATE TABLE IF NOT EXISTS trip_etrn_previous_documents (
    record_id BIGINT UNSIGNED NOT NULL,
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transportation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    stage JSON NOT NULL,
    saved_document JSON NULL,
    replaced_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (box_id,transportation_id),
    KEY trip_etrn_previous_record (record_id,box_id,replaced_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
