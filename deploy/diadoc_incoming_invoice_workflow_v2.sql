ALTER TABLE diadoc_invoice_workflow
    MODIFY COLUMN state ENUM('senior_review','prepare_pending','reject_pending','approved','accepted','rejected',
        'operation_failed','revoke_pending','revoked','waiting_support','recheck_required') NOT NULL,
    ADD COLUMN decision_package JSON NULL,
    ADD COLUMN ready_at DATETIME(6) NULL,
    ADD COLUMN next_package_check DATETIME(6) NULL,
    ADD INDEX diadoc_incoming_invoice_check (next_package_check,id);
