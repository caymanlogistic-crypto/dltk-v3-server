CREATE TABLE IF NOT EXISTS diadoc_invoice_workflow (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    document_id BIGINT UNSIGNED NOT NULL,
    approval_at DATETIME(6) NOT NULL,
    bucket ENUM('carriers','terminals') NOT NULL,
    source_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    comparison_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    state ENUM('senior_review','prepare_pending','reject_pending','approved','accepted','rejected','operation_failed','revoke_pending','revoked') NOT NULL,
    has_difference BOOLEAN NOT NULL DEFAULT FALSE,
    comparison JSON NULL,
    assigned_role VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    submitted_by BIGINT UNSIGNED NULL,
    submitted_at DATETIME(6) NULL,
    decided_by BIGINT UNSIGNED NULL,
    decided_at DATETIME(6) NULL,
    last_action ENUM('escalate','prepare','approve','reject','revoke') NULL,
    request_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    comment VARCHAR(1000) NULL,
    approved_at DATETIME(6) NULL,
    accepted_at DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY diadoc_workflow_approval (document_id,approval_at),
    KEY diadoc_workflow_queue (assigned_role,state,submitted_at),
    KEY diadoc_workflow_report (has_difference,approved_at,document_id),
    CONSTRAINT diadoc_workflow_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS diadoc_invoice_workflow_operations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id BIGINT UNSIGNED NOT NULL,
    operation ENUM('prepare','reject','revoke') NOT NULL,
    state ENUM('queued','processing','awaiting_diadoc','failed','confirmed','cancelled') NOT NULL DEFAULT 'queued',
    idempotency_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    payload JSON NOT NULL,
    result JSON NULL,
    last_error VARCHAR(1000) NULL,
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    lease_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    lease_until DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    finished_at DATETIME(6) NULL,
    UNIQUE KEY diadoc_workflow_operation_once (workflow_id,operation),
    UNIQUE KEY diadoc_workflow_operation_key (idempotency_key),
    KEY diadoc_workflow_operations_queue (state,available_at,id),
    CONSTRAINT diadoc_workflow_operation FOREIGN KEY (workflow_id) REFERENCES diadoc_invoice_workflow(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS diadoc_invoice_workflow_notice_dismissals (
    user_id BIGINT UNSIGNED NOT NULL,
    workflow_id BIGINT UNSIGNED NOT NULL,
    submitted_at DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id,workflow_id,submitted_at),
    KEY diadoc_workflow_notice_workflow (workflow_id),
    CONSTRAINT diadoc_workflow_notice FOREIGN KEY (workflow_id) REFERENCES diadoc_invoice_workflow(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
