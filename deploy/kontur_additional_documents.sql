CREATE TABLE IF NOT EXISTS kontur_logistics_additional_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_modified DATETIME(6) NOT NULL,
    payload JSON NOT NULL,
    archive_present DATETIME(6) NULL,
    archive_retry_at DATETIME(6) NULL,
    UNIQUE KEY kontur_additional_source (box_id,kind,source_id),
    KEY kontur_additional_order (box_id,kind,source_modified,id),
    KEY kontur_additional_archive_queue (box_id,kind,archive_retry_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kontur_logistics_additional_cursors (
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    event_cursor VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (box_id,kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
