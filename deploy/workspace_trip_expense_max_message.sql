-- Apply after workspace_trip_expense_max_outbox.sql. Legacy notifications keep their original fallback text.
SET @workspace_expense_max_ddl = (
    SELECT IF(COUNT(*)=0,
        'ALTER TABLE workspace_trip_expense_max_outbox ADD COLUMN message_text TEXT NULL AFTER actor_name',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_trip_expense_max_outbox' AND COLUMN_NAME='message_text'
);
PREPARE workspace_expense_max_stmt FROM @workspace_expense_max_ddl;
EXECUTE workspace_expense_max_stmt;
DEALLOCATE PREPARE workspace_expense_max_stmt;
