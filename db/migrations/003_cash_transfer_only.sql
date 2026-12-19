ALTER TABLE records
    MODIFY COLUMN prepayment_method ENUM('cash','transfer') NULL,
    MODIFY COLUMN payment_method ENUM('cash','transfer') NULL,
    MODIFY COLUMN second_payment_method ENUM('cash','transfer') NULL;
