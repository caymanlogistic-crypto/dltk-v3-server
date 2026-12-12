CREATE TABLE IF NOT EXISTS trip_client_billing_fixture_results (
    draft_id BIGINT UNSIGNED NOT NULL,
    provider ENUM('onec','diadoc') NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    result JSON NOT NULL,
    PRIMARY KEY (draft_id,provider),
    CONSTRAINT trip_client_billing_fixture_draft FOREIGN KEY (draft_id) REFERENCES trip_client_billing (draft_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
