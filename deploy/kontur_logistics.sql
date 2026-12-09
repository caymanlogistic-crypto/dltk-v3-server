CREATE TABLE IF NOT EXISTS kontur_logistics_organizations (
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    payload JSON NOT NULL,
    synced_through DATETIME(6) NULL,
    event_cursor TEXT NULL,
    KEY kontur_org_last_sync (synced_through)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kontur_logistics_transportations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transportation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_modified DATETIME(6) NOT NULL,
    summary JSON NOT NULL,
    detail JSON NULL,
    archive_present DATETIME(6) NULL,
    archive_retry_at DATETIME(6) NULL,
    UNIQUE KEY kontur_transportation_source (box_id, transportation_id),
    KEY kontur_transportation_order (box_id, source_modified DESC, id DESC),
    KEY kontur_archive_queue (box_id, archive_retry_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kontur_logistics_events (
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    event_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transportation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    happened_at VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload JSON NOT NULL,
    PRIMARY KEY (box_id, event_key),
    KEY kontur_events_transportation (box_id, transportation_id, happened_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO crone_job_schedules (job_key, enabled, interval_minutes, next_run_at)
VALUES ('kontur-logistics-sync', 0, 5, UTC_TIMESTAMP(6));
