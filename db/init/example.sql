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

-- 6. Master settings (singleton — always 1 row)
CREATE TABLE IF NOT EXISTS master_settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mode ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
    percentage_value DECIMAL(5,2) NULL DEFAULT NULL,
    fixed_amount DECIMAL(10,2) NULL DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO master_settings (id, mode, percentage_value, fixed_amount)
VALUES (1, 'percentage', 50.00, NULL)
ON DUPLICATE KEY UPDATE id=id;

-- 7. Records
CREATE TABLE IF NOT EXISTS records (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_name VARCHAR(255) NOT NULL,
    description TEXT NULL COMMENT 'Описание записи',
    record_date DATE NULL,
    record_time TIME NULL,
    platform_id INT NULL,
    platform_user VARCHAR(255) NULL,
    total_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_master_income DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    pricing_period_id INT NULL,
    status ENUM('active', 'clarification', 'completed') NOT NULL DEFAULT 'active',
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