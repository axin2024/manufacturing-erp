ALTER TABLE stock_balances MODIFY quality ENUM('available','pending','rejected','rework','quarantine','recall') NOT NULL;
ALTER TABLE stock_movements MODIFY quality ENUM('available','pending','rejected','rework','quarantine','recall') NOT NULL;
