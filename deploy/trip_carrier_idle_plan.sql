CREATE TABLE IF NOT EXISTS trip_carrier_idle_plan (
    record_id BIGINT PRIMARY KEY,
    amount_minor BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE CASCADE
);
