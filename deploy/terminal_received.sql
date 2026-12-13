CREATE TABLE IF NOT EXISTS terminal_received_partners (
    partner_box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (partner_box_id,inn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS terminal_received_evidence (
    document_id BIGINT UNSIGNED PRIMARY KEY,
    archive_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evidence JSON NULL,
    retry_at DATETIME NULL,
    CONSTRAINT terminal_received_evidence_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS terminal_received_trips (
    document_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT UNSIGNED NOT NULL,
    linked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (document_id,record_id),
    CONSTRAINT terminal_received_trip_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
