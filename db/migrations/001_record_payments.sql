ALTER TABLE records
    ADD COLUMN prepayment DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN prepayment_method ENUM('cash','card','transfer') NULL,
    ADD COLUMN payment_method ENUM('cash','card','transfer') NULL;
