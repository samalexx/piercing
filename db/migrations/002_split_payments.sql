ALTER TABLE records
    ADD COLUMN second_payment_method ENUM('cash','card','transfer') NULL,
    ADD COLUMN second_payment_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00;
