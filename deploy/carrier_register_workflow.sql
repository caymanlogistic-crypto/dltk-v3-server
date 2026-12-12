CREATE TABLE IF NOT EXISTS carrier_trip_registers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    carrier_id BIGINT UNSIGNED NOT NULL,
    carrier_name VARCHAR(180) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    date_from DATE NOT NULL,
    date_to DATE NOT NULL,
    status ENUM('prepared','sent','received','mismatch','matched','posted','cancelled') NOT NULL,
    snapshot JSON NOT NULL,
    review JSON NULL,
    invoice_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    sent_at DATETIME(6) NULL,
    received_at DATETIME(6) NULL,
    posted_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY carrier_trip_register_invoice (invoice_key),
    KEY carrier_trip_register_owner (created_by,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_trip_register_trips (
    record_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    register_id BIGINT UNSIGNED NOT NULL,
    KEY carrier_trip_register_membership (register_id),
    CONSTRAINT carrier_trip_register_trip_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_trip_register_files (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    register_id BIGINT UNSIGNED NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    filename VARCHAR(180) NOT NULL,
    mime VARCHAR(100) CHARACTER SET ascii NOT NULL,
    content MEDIUMBLOB NOT NULL,
    source_key VARCHAR(110) CHARACTER SET ascii COLLATE ascii_bin NULL,
    signature VARCHAR(24) CHARACTER SET ascii NOT NULL DEFAULT 'unknown',
    extracted JSON NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY carrier_trip_register_file_once (register_id,fingerprint),
    KEY carrier_trip_register_file_source (source_key),
    CONSTRAINT carrier_trip_register_file_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
