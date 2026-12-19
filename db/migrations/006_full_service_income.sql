-- Preserve historical earnings for closed appointments.
UPDATE records SET total_master_income = total_price
WHERE status IN ('active', 'clarification') AND total_master_income <> total_price;
