-- Partial-use certificate ledger. Existing issued/redeemed certificates remain unchanged.
CREATE TABLE IF NOT EXISTS gift_certificate_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gift_certificate_id INT UNSIGNED NOT NULL,
    record_id INT NULL,
    record_ref INT NULL,
    source ENUM('visit', 'manual') NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    amount DECIMAL(10,2) NOT NULL,
    state ENUM('reserved', 'spent', 'released') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by INT NOT NULL,
    spent_at DATETIME NULL,
    spent_by INT NULL,
    released_at DATETIME NULL,
    released_by INT NULL,
    UNIQUE KEY uq_gift_allocation_record (record_id),
    UNIQUE KEY uq_gift_manual_request (request_key),
    KEY idx_gift_allocation_state (gift_certificate_id, state),
    CONSTRAINT fk_gift_allocation_certificate FOREIGN KEY (gift_certificate_id) REFERENCES gift_certificates(id) ON DELETE RESTRICT,
    CONSTRAINT fk_gift_allocation_record FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE SET NULL,
    CONSTRAINT chk_gift_allocation_amount CHECK (amount > 0),
    CONSTRAINT chk_gift_allocation_source CHECK (
        (source = 'manual' AND record_ref IS NULL AND state = 'spent')
        OR (source = 'visit' AND record_ref IS NOT NULL)
    ),
    CONSTRAINT chk_gift_allocation_state CHECK (
        (state = 'reserved' AND spent_at IS NULL AND spent_by IS NULL AND released_at IS NULL AND released_by IS NULL)
        OR (state = 'spent' AND spent_at IS NOT NULL AND spent_by IS NOT NULL AND released_at IS NULL AND released_by IS NULL)
        OR (state = 'released' AND released_at IS NOT NULL AND released_by IS NOT NULL AND spent_at IS NULL AND spent_by IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
