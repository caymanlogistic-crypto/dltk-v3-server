CREATE TABLE IF NOT EXISTS transport_status_cursors (
    provider VARCHAR(16) CHARACTER SET ascii NOT NULL,
    box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    start_day DATE NOT NULL,
    event_cursor TEXT NULL,
    synced_through DATETIME(6) NULL,
    PRIMARY KEY (provider, box_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS transport_ezz_documents (
    box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    container_number CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL,
    document_day DATE NULL,
    document_number VARCHAR(255) NOT NULL,
    state VARCHAR(20) CHARACTER SET ascii NOT NULL,
    reply_confirmed BOOLEAN NOT NULL DEFAULT FALSE,
    event_ticks BIGINT UNSIGNED NOT NULL,
    observed_at DATETIME(6) NOT NULL,
    PRIMARY KEY (box_id,message_id,entity_id),
    KEY transport_ezz_container (box_id,container_number,document_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS trip_ezz_synced_status (
    record_id BIGINT NOT NULL PRIMARY KEY,
    evidence JSON NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO crone_job_schedules (job_key,enabled,interval_minutes,next_run_at)
VALUES ('transport-document-status',1,1,UTC_TIMESTAMP(6));

INSERT IGNORE INTO catalog_entries (catalog_id,name,normalized,color)
SELECT c.id, status.name, status.code, status.color FROM catalogs c CROSS JOIN (
    SELECT 'Аннулирована' AS name, 'annulled' AS code, '#F4D9DA' AS color
    UNION ALL SELECT 'Подписана с разногласиями','accepted_partial','#F7E1CB'
    UNION ALL SELECT 'Ошибка подписи','signature_error','#F4D9DA'
    UNION ALL SELECT 'На аннулировании','revocation_pending','#F7E1CB'
    UNION ALL SELECT 'Нужна сверка','needs_review','#F7E1CB'
    UNION ALL SELECT 'Статус уточняется','observed','#E7E7E7'
) status WHERE c.kind='ezz-statuses';
