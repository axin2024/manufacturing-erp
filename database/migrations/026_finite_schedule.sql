CREATE TABLE IF NOT EXISTS finite_calendars (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    org_id BIGINT UNSIGNED NOT NULL,
    site_id BIGINT UNSIGNED NOT NULL,
    effective_on DATE NOT NULL,
    time_zone VARCHAR(64) NOT NULL,
    resources JSON NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    published_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY (org_id,site_id,id),
    KEY (site_id,effective_on,id),
    FOREIGN KEY (org_id,site_id) REFERENCES network_sites(org_id,id),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS finite_demand_promises (
    org_id BIGINT UNSIGNED NOT NULL,
    work_id BIGINT UNSIGNED NOT NULL,
    due_at DATETIME NOT NULL,
    priority SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (org_id,work_id),
    FOREIGN KEY (org_id,work_id) REFERENCES work_orders(org_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS finite_plans (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    org_id BIGINT UNSIGNED NOT NULL,
    site_id BIGINT UNSIGNED NOT NULL,
    calendar_id BIGINT UNSIGNED NOT NULL,
    base_id BIGINT UNSIGNED NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    state ENUM('candidate','approved','published','superseded','withdrawn') NOT NULL DEFAULT 'candidate',
    reason VARCHAR(255) NOT NULL,
    horizon_start DATETIME NOT NULL,
    horizon_end DATETIME NOT NULL,
    freeze_until DATETIME NOT NULL,
    snapshot JSON NOT NULL,
    manual_moves JSON NOT NULL,
    result JSON NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME(6) NULL,
    published_by BIGINT UNSIGNED NULL,
    published_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY (org_id,site_id,id),
    KEY (site_id,state,id),
    FOREIGN KEY (org_id,site_id,calendar_id) REFERENCES finite_calendars(org_id,site_id,id),
    FOREIGN KEY (org_id,site_id,base_id) REFERENCES finite_plans(org_id,site_id,id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    FOREIGN KEY (published_by) REFERENCES users(id),
    CHECK (horizon_start<horizon_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS finite_dispatch (
    org_id BIGINT UNSIGNED NOT NULL,
    site_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    operation_id BIGINT UNSIGNED NOT NULL,
    slot_id BIGINT UNSIGNED NOT NULL,
    state ENUM('ready','running','paused','completed') NOT NULL DEFAULT 'ready',
    started_at DATETIME NULL,
    state_at DATETIME NULL,
    good_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
    scrap_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
    active_seconds BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (plan_id,operation_id),
    KEY (org_id,operation_id,plan_id),
    KEY (org_id,slot_id),
    FOREIGN KEY (org_id,site_id,plan_id) REFERENCES finite_plans(org_id,site_id,id),
    FOREIGN KEY (org_id,operation_id) REFERENCES work_operations(org_id,id),
    FOREIGN KEY (org_id,slot_id) REFERENCES operation_slots(org_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
