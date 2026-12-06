-- Source provenance and structured data for an authorized local Excel import.
-- The loader selects and verifies the target schema before running these statements.
CREATE TABLE IF NOT EXISTS international_import_batches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    file_name VARCHAR(255) NOT NULL,
    sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    imported_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY (sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_import_sheets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    batch_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    sheet_kind VARCHAR(24) NOT NULL,
    visibility VARCHAR(16) NOT NULL,
    headings JSON NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY (batch_id, name),
    FOREIGN KEY (batch_id) REFERENCES international_import_batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_source_rows (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sheet_id BIGINT UNSIGNED NOT NULL,
    source_row INT UNSIGNED NOT NULL,
    row_kind VARCHAR(24) NOT NULL,
    cells JSON NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY (sheet_id, source_row),
    KEY (row_kind),
    FOREIGN KEY (sheet_id) REFERENCES international_import_sheets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_parties (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    party_role VARCHAR(24) NOT NULL,
    name VARCHAR(255) NOT NULL,
    normalized VARBINARY(1020) NOT NULL,
    catalog_entry_id BIGINT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY (party_role, normalized),
    FOREIGN KEY (catalog_entry_id) REFERENCES catalog_entries(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_party_facts (
    party_id BIGINT UNSIGNED NOT NULL,
    source_row_id BIGINT UNSIGNED NOT NULL,
    source_field VARCHAR(8) NOT NULL,
    fact_kind VARCHAR(24) NOT NULL,
    value TEXT NOT NULL,
    emails JSON NULL,
    PRIMARY KEY (party_id, source_row_id, source_field, fact_kind),
    FOREIGN KEY (party_id) REFERENCES international_parties(id),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_positions (
    source_row_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT NULL,
    client_id BIGINT UNSIGNED NULL,
    agent_id BIGINT UNSIGNED NULL,
    carrier_id BIGINT UNSIGNED NULL,
    is_archive BOOLEAN NOT NULL,
    source_order_number VARCHAR(255) NULL,
    order_date DATE NULL,
    transport_kind VARCHAR(100) NULL,
    container_number VARCHAR(24) NULL,
    container_type VARCHAR(100) NULL,
    route TEXT NULL,
    details JSON NOT NULL,
    PRIMARY KEY (source_row_id),
    KEY (record_id),
    KEY (client_id, order_date),
    KEY (container_number),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id),
    FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE SET NULL,
    FOREIGN KEY (client_id) REFERENCES international_parties(id),
    FOREIGN KEY (agent_id) REFERENCES international_parties(id),
    FOREIGN KEY (carrier_id) REFERENCES international_parties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_quotes (
    source_row_id BIGINT UNSIGNED NOT NULL,
    client_id BIGINT UNSIGNED NULL,
    quote_number VARCHAR(255) NULL,
    transport_profile VARCHAR(160) NULL,
    responsible_manager VARCHAR(160) NULL,
    responsible_logistician VARCHAR(160) NULL,
    details JSON NOT NULL,
    PRIMARY KEY (source_row_id),
    KEY (quote_number),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id),
    FOREIGN KEY (client_id) REFERENCES international_parties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_account_entries (
    source_row_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT NULL,
    quote_source_row_id BIGINT UNSIGNED NULL,
    client_id BIGINT UNSIGNED NULL,
    quote_number VARCHAR(255) NULL,
    client_order_number VARCHAR(255) NULL,
    transport_kind VARCHAR(100) NULL,
    details JSON NOT NULL,
    PRIMARY KEY (source_row_id),
    KEY (record_id),
    KEY (quote_source_row_id),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id),
    FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE SET NULL,
    FOREIGN KEY (quote_source_row_id) REFERENCES international_quotes(source_row_id),
    FOREIGN KEY (client_id) REFERENCES international_parties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_milestones (
    source_row_id BIGINT UNSIGNED NOT NULL,
    source_field VARCHAR(8) NOT NULL,
    event_kind VARCHAR(48) NOT NULL,
    event_at DATETIME NULL,
    date_only BOOLEAN NULL,
    raw_value TEXT NOT NULL,
    PRIMARY KEY (source_row_id, source_field),
    KEY (event_kind, event_at),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_amounts (
    source_row_id BIGINT UNSIGNED NOT NULL,
    source_field VARCHAR(8) NOT NULL,
    amount_kind VARCHAR(48) NOT NULL,
    amount DECIMAL(24,6) NULL,
    currency CHAR(3) CHARACTER SET ascii NULL,
    raw_value TEXT NOT NULL,
    PRIMARY KEY (source_row_id, source_field),
    KEY (amount_kind, currency),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS international_import_issues (
    source_row_id BIGINT UNSIGNED NOT NULL,
    source_field VARCHAR(8) NOT NULL,
    issue_kind VARCHAR(48) NOT NULL,
    PRIMARY KEY (source_row_id, source_field, issue_kind),
    KEY (issue_kind),
    FOREIGN KEY (source_row_id) REFERENCES international_source_rows(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
