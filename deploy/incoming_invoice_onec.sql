CREATE TABLE IF NOT EXISTS incoming_invoice_onec_exports (
    source ENUM('diadoc','manual') NOT NULL,
    source_id VARBINARY(80) NOT NULL,
    invoice_key BINARY(32) NULL,
    snapshot JSON NOT NULL,
    documents JSON NOT NULL,
    remote_refs JSON NOT NULL,
    state ENUM('queued','retry','exported','review','cancelled') NOT NULL DEFAULT 'queued',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    generation INT UNSIGNED NOT NULL DEFAULT 1,
    external_attempted BOOLEAN NOT NULL DEFAULT FALSE,
    diagnostic VARCHAR(64) NULL,
    next_attempt DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (source,source_id),
    UNIQUE KEY incoming_invoice_onec_invoice (invoice_key),
    KEY incoming_invoice_onec_queue (state,next_attempt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS incoming_invoice_onec_payments (
    source ENUM('diadoc','manual') NOT NULL,
    source_id VARBINARY(80) NOT NULL,
    payment_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount_minor BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (source,source_id,payment_ref),
    CONSTRAINT incoming_invoice_onec_payment_export FOREIGN KEY (source,source_id)
        REFERENCES incoming_invoice_onec_exports (source,source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

