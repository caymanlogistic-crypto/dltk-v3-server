CREATE TABLE IF NOT EXISTS incoming_invoice_onec_trip_payments (
    source ENUM('diadoc','manual') NOT NULL,
    source_id VARBINARY(80) NOT NULL,
    trip_id BIGINT UNSIGNED NOT NULL,
    amount_minor BIGINT UNSIGNED NOT NULL,
    paid_minor BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (source,source_id,trip_id),
    KEY incoming_invoice_onec_trip_payment_trip (trip_id),
    CONSTRAINT incoming_invoice_onec_trip_payment_export FOREIGN KEY (source,source_id)
        REFERENCES incoming_invoice_onec_exports (source,source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
