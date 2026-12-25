-- Gift certificates: durable server-issued bearer codes and one-time redemption.
CREATE TABLE IF NOT EXISTS gift_certificates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_code CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    auth_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    recipient VARCHAR(100) NULL,
    comment VARCHAR(500) NULL,
    status ENUM('issued', 'redeemed') NOT NULL DEFAULT 'issued',
    issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    issued_by INT NOT NULL,
    redeemed_at DATETIME NULL,
    redeemed_by INT NULL,
    UNIQUE KEY uq_gift_certificates_code (public_code),
    KEY idx_gift_certificates_status_issued (status, issued_at),
    CONSTRAINT chk_gift_certificates_amount CHECK (amount > 0),
    CONSTRAINT chk_gift_certificates_redemption CHECK (
        (status = 'issued' AND redeemed_at IS NULL AND redeemed_by IS NULL)
        OR (status = 'redeemed' AND redeemed_at IS NOT NULL AND redeemed_by IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
