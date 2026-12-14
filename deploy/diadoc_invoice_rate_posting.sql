CREATE TABLE IF NOT EXISTS diadoc_invoice_rate_postings (
    document_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    snapshot JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS diadoc_invoice_rate_claims (
    record_id BIGINT UNSIGNED NOT NULL,
    service_key VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    amount_minor BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (record_id,service_key),
    KEY (document_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS diadoc_invoice_rate_max_texts (
    notification_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    message_text TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
