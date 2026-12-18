CREATE TABLE IF NOT EXISTS signup_rate (
    source_hash BINARY(32) PRIMARY KEY,
    window_start BIGINT UNSIGNED NOT NULL,
    used INT UNSIGNED NOT NULL,
    INDEX (window_start)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS signup_receipts (
    identity_hash BINARY(32) PRIMARY KEY,
    request_id BIGINT UNSIGNED NULL,
    form_hash BINARY(32) NULL,
    FOREIGN KEY (request_id) REFERENCES service_requests(id)
) ENGINE=InnoDB;
