CREATE TABLE IF NOT EXISTS trip_client_billing (
    draft_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    actor_id BIGINT UNSIGNED NOT NULL,
    onec_status ENUM('ready','pending','rejected','saved') NOT NULL DEFAULT 'ready',
    diadoc_status ENUM('ready','pending','rejected','saved') NOT NULL DEFAULT 'ready',
    onec_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    onec_number VARCHAR(128) NULL,
    diadoc_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    lease_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    lease_until DATETIME(6) NULL,
    CONSTRAINT trip_client_billing_draft FOREIGN KEY (draft_id) REFERENCES client_invoice_drafts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS trip_client_billing_sources (
    draft_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT UNSIGNED NOT NULL,
    service_key VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (draft_id,record_id,service_key),
    KEY billing_sources_by_record (record_id,service_key,draft_id),
    CONSTRAINT trip_client_billing_source_draft FOREIGN KEY (draft_id) REFERENCES trip_client_billing (draft_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS trip_client_billing_claims (
    record_id BIGINT UNSIGNED NOT NULL,
    service_key VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    draft_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (record_id,service_key),
    CONSTRAINT trip_client_billing_claim_source FOREIGN KEY (draft_id,record_id,service_key)
        REFERENCES trip_client_billing_sources (draft_id,record_id,service_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
