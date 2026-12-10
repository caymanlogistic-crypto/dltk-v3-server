CREATE TABLE IF NOT EXISTS onec_receivable_reports (
    report_key VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    balance_at DATETIME NULL,
    updated_at DATETIME(6) NULL,
    last_run_id BIGINT UNSIGNED NULL,
    requested_at DATETIME(6) NULL,
    requested_by BIGINT UNSIGNED NULL,
    requested_name VARCHAR(255) NULL,
    KEY onec_receivable_request (requested_at,report_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS onec_receivable_rows (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    report_key VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_key BINARY(32) NOT NULL,
    run_id BIGINT UNSIGNED NOT NULL,
    organization_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    counterparty_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    contract_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    account_code VARCHAR(24) NOT NULL,
    debit_minor BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY onec_receivable_source (report_key,source_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO crone_job_schedules (job_key,enabled,interval_minutes,next_run_at)
VALUES ('onec-receivables',1,60,UTC_TIMESTAMP(6));
