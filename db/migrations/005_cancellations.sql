ALTER TABLE records
    MODIFY COLUMN status ENUM('active', 'clarification', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
    ADD COLUMN prepayment_status ENUM('refundable','non_refundable','refunded') NULL;
