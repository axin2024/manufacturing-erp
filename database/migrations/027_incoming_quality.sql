CREATE TABLE IF NOT EXISTS incoming_quality_plans (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    org_id BIGINT UNSIGNED NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    supplier_id BIGINT UNSIGNED NOT NULL,
    revision VARCHAR(40) NOT NULL,
    effective_on DATE NOT NULL,
    checks_json JSON NOT NULL,
    published_by BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY (org_id,id),
    UNIQUE KEY (org_id,item_id,supplier_id,revision),
    KEY (org_id,item_id,supplier_id,effective_on,id),
    FOREIGN KEY (org_id,item_id) REFERENCES org_items(org_id,item_id),
    FOREIGN KEY (org_id,supplier_id) REFERENCES parties(org_id,id),
    FOREIGN KEY (published_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incoming_case_plans (
    org_id BIGINT UNSIGNED NOT NULL,
    case_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (org_id,case_id),
    FOREIGN KEY (org_id,case_id) REFERENCES inspection_cases(org_id,id),
    FOREIGN KEY (org_id,plan_id) REFERENCES incoming_quality_plans(org_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS incoming_measurements (
    org_id BIGINT UNSIGNED NOT NULL,
    case_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    values_json JSON NOT NULL,
    PRIMARY KEY (org_id,case_id,version),
    FOREIGN KEY (org_id,case_id,version) REFERENCES inspection_decisions(org_id,case_id,version),
    FOREIGN KEY (org_id,case_id) REFERENCES incoming_case_plans(org_id,case_id)
) ENGINE=InnoDB;
