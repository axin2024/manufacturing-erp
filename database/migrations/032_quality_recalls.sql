CREATE TABLE IF NOT EXISTS delivery_signatures (
    org_id BIGINT UNSIGNED NOT NULL, line_id BIGINT UNSIGNED NOT NULL,
    signed_on DATE NOT NULL, proof VARCHAR(200) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (org_id,line_id),
    FOREIGN KEY (org_id,line_id) REFERENCES shipment_lines(org_id,id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS quality_recalls (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, org_id BIGINT UNSIGNED NOT NULL,
    root_lot BIGINT UNSIGNED NOT NULL, opened_on DATE NOT NULL, reason VARCHAR(255) NOT NULL,
    opened_by BIGINT UNSIGNED NOT NULL, closed_by BIGINT UNSIGNED NULL, closed_at DATETIME NULL,
    UNIQUE KEY (org_id,id), FOREIGN KEY (org_id,root_lot) REFERENCES stock_lots(org_id,id),
    FOREIGN KEY (opened_by) REFERENCES users(id), FOREIGN KEY (closed_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recalled_lots (
    org_id BIGINT UNSIGNED NOT NULL, lot_id BIGINT UNSIGNED NOT NULL, recall_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (org_id,lot_id),
    FOREIGN KEY (org_id,recall_id) REFERENCES quality_recalls(org_id,id),
    FOREIGN KEY (org_id,lot_id) REFERENCES stock_lots(org_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recall_tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, org_id BIGINT UNSIGNED NOT NULL, recall_id BIGINT UNSIGNED NOT NULL,
    lot_id BIGINT UNSIGNED NOT NULL, location_id BIGINT UNSIGNED NULL, line_id BIGINT UNSIGNED NULL,
    kind ENUM('stock','transit','delivered') NOT NULL, qty_milli BIGINT UNSIGNED NOT NULL,
    proof VARCHAR(200) NULL, ack_by BIGINT UNSIGNED NULL, ack_at DATETIME NULL,
    freeze_movement BIGINT UNSIGNED NULL, owner_id BIGINT UNSIGNED NULL, due_on DATE NULL,
    UNIQUE KEY (org_id,recall_id,line_id), UNIQUE KEY (org_id,recall_id,lot_id,location_id),
    FOREIGN KEY (org_id,recall_id) REFERENCES quality_recalls(org_id,id),
    FOREIGN KEY (org_id,lot_id) REFERENCES stock_lots(org_id,id),
    FOREIGN KEY (org_id,location_id) REFERENCES locations(org_id,id),
    FOREIGN KEY (org_id,line_id) REFERENCES shipment_lines(org_id,id),
    FOREIGN KEY (freeze_movement) REFERENCES stock_movements(id),
    FOREIGN KEY (ack_by) REFERENCES users(id), FOREIGN KEY (owner_id) REFERENCES users(id),
    CHECK (qty_milli>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recall_costs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, org_id BIGINT UNSIGNED NOT NULL, recall_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('rework','scrap','freight','recovery') NOT NULL, currency CHAR(3) NOT NULL,
    amount_minor BIGINT UNSIGNED NOT NULL, reference VARCHAR(120) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY (org_id,recall_id,kind,reference),
    FOREIGN KEY (org_id,recall_id) REFERENCES quality_recalls(org_id,id), FOREIGN KEY (actor_id) REFERENCES users(id),
    CHECK (amount_minor>0)
) ENGINE=InnoDB;
