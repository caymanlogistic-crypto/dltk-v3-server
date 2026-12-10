CREATE TABLE IF NOT EXISTS diadoc_sync_state (
    box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    document_start DATE NOT NULL,
    initial_event_ticks BIGINT NOT NULL,
    event_cursor VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS diadoc_messages (
    box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    pending TINYINT(1) NOT NULL DEFAULT 1,
    retry_at DATETIME(6) NULL,
    PRIMARY KEY (box_id,message_id),
    KEY diadoc_archive_queue (pending,retry_at,box_id,message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS diadoc_documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    document_type VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    type_label VARCHAR(200) NOT NULL,
    document_date DATE NOT NULL,
    document_number VARCHAR(255) NOT NULL,
    document_direction VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload JSON NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    UNIQUE KEY diadoc_document_source (box_id,message_id,entity_id),
    KEY diadoc_document_type_date (document_type,document_date,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO crone_job_schedules (job_key,enabled,interval_minutes,next_run_at)
VALUES ('diadoc-sync',0,5,UTC_TIMESTAMP(6));
