CREATE TABLE IF NOT EXISTS carrier_invoice_profiles (
    carrier_id BIGINT UNSIGNED PRIMARY KEY,
    uses_register BOOLEAN NOT NULL DEFAULT FALSE,
    organization_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    currency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_register_invoices (
    register_id BIGINT UNSIGNED PRIMARY KEY,
    identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    organization_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    currency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    invoice_number VARCHAR(160) NOT NULL,
    invoice_date DATE NOT NULL,
    total_minor BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY carrier_register_invoice_identity (identity_hash),
    KEY carrier_register_invoice_owner (owner_id,register_id),
    CONSTRAINT carrier_register_invoice_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_intake (
    register_id BIGINT UNSIGNED PRIMARY KEY,
    channel VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    CONSTRAINT carrier_invoice_intake_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_diadoc_boxes (
    box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    partner_box_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    carrier_id BIGINT UNSIGNED NOT NULL,
    organization_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (box_id,partner_box_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_diadoc_intake (
    document_id BIGINT UNSIGNED PRIMARY KEY,
    register_id BIGINT UNSIGNED NOT NULL,
    CONSTRAINT carrier_invoice_diadoc_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_aliases (
    source_id BIGINT UNSIGNED PRIMARY KEY,
    register_id BIGINT UNSIGNED NOT NULL,
    CONSTRAINT carrier_invoice_alias_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_adjustments (
    register_id BIGINT UNSIGNED PRIMARY KEY,
    invoice_number VARCHAR(160) NOT NULL,
    carrier_name VARCHAR(180) NOT NULL,
    invoice_total BIGINT UNSIGNED NOT NULL,
    previous_total BIGINT UNSIGNED NOT NULL,
    accepted_total BIGINT UNSIGNED NOT NULL,
    accepted_by BIGINT UNSIGNED NOT NULL,
    accepted_by_name VARCHAR(255) NOT NULL,
    accepted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    reason VARCHAR(1000) NOT NULL,
    trips JSON NOT NULL,
    CONSTRAINT carrier_invoice_adjustment_parent FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_allocations (
    payment_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    register_id BIGINT UNSIGNED NOT NULL,
    amount_minor BIGINT UNSIGNED NOT NULL,
    payment_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    allocated_by BIGINT UNSIGNED NOT NULL,
    allocated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (payment_key,register_id),
    KEY carrier_invoice_allocations_invoice (register_id),
    CONSTRAINT carrier_invoice_allocation_parent FOREIGN KEY (register_id) REFERENCES carrier_register_invoices(register_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS carrier_invoice_undo_retired (
    batch_id BIGINT UNSIGNED PRIMARY KEY,
    register_id BIGINT UNSIGNED NOT NULL,
    CONSTRAINT carrier_invoice_undo_batch FOREIGN KEY (batch_id) REFERENCES workspace_undo_batches(id) ON DELETE CASCADE,
    CONSTRAINT carrier_invoice_undo_register FOREIGN KEY (register_id) REFERENCES carrier_trip_registers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO workspace_meta (`key`,value) VALUES ('carrier_invoice_undo_v1','true');
