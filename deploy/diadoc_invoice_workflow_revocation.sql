ALTER TABLE diadoc_invoice_workflow
    MODIFY COLUMN state ENUM('senior_review','prepare_pending','reject_pending','approved','accepted','rejected','operation_failed','revoke_pending','revoked') NOT NULL,
    MODIFY COLUMN last_action ENUM('escalate','prepare','approve','reject','revoke') NULL;

ALTER TABLE diadoc_invoice_workflow_operations
    MODIFY COLUMN operation ENUM('prepare','reject','revoke') NOT NULL;
