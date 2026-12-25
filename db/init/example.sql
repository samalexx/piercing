-- ============================================================
-- Пример инициализации БД
-- Скопируйте этот файл в db/init.sql и отредактируйте под себя
-- ============================================================

CREATE DATABASE IF NOT EXISTS piercing_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE piercing_db;

-- 1. Admins
CREATE TABLE IF NOT EXISTS admins (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Piercing types
CREATE TABLE IF NOT EXISTS piercing_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    description TEXT NULL,
    default_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Platforms
CREATE TABLE IF NOT EXISTS platforms (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Pricing periods
CREATE TABLE IF NOT EXISTS pricing_periods (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Pricing period items
CREATE TABLE IF NOT EXISTS pricing_period_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pricing_period_id INT NOT NULL,
    piercing_type_id INT NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pricing_period_id) REFERENCES pricing_periods(id) ON DELETE CASCADE,
    FOREIGN KEY (piercing_type_id) REFERENCES piercing_types(id) ON DELETE CASCADE,
    UNIQUE KEY uq_period_type (pricing_period_id, piercing_type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Records
CREATE TABLE IF NOT EXISTS records (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_name VARCHAR(255) NOT NULL,
    description TEXT NULL COMMENT 'Описание записи',
    record_date DATE NULL,
    record_time TIME NULL,
    platform_id INT NULL,
    platform_user VARCHAR(255) NULL,
    parent_consent ENUM('not_required','written','in_person') NULL,
    prepayment_status ENUM('refundable','non_refundable','refunded') NULL,
    prepayment DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    prepayment_method ENUM('cash','transfer') NULL,
    payment_method ENUM('cash','transfer') NULL,
    second_payment_method ENUM('cash','transfer') NULL,
    second_payment_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_master_income DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    pricing_period_id INT NULL,
    status ENUM('active', 'clarification', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (platform_id) REFERENCES platforms(id) ON DELETE SET NULL,
    FOREIGN KEY (pricing_period_id) REFERENCES pricing_periods(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Record items
CREATE TABLE IF NOT EXISTS record_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    record_id INT NOT NULL,
    piercing_type_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    price_snapshot DECIMAL(10,2) NOT NULL,
    master_percentage_snapshot DECIMAL(5,2) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE CASCADE,
    FOREIGN KEY (piercing_type_id) REFERENCES piercing_types(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Master expenses
CREATE TABLE IF NOT EXISTS master_expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(255) NOT NULL COMMENT 'Название купленной вещи',
    amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'Сумма расхода',
    expense_date DATE NOT NULL COMMENT 'Дата расхода',
    comment TEXT NULL COMMENT 'Комментарий',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Indexes
CREATE INDEX idx_records_date ON records(record_date);
CREATE INDEX idx_records_period ON records(pricing_period_id);
CREATE INDEX idx_records_platform ON records(platform_id);
CREATE INDEX idx_pricing_periods_dates ON pricing_periods(start_date, end_date);
CREATE INDEX idx_record_items_record ON record_items(record_id);
CREATE INDEX idx_expenses_date ON master_expenses(expense_date);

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
