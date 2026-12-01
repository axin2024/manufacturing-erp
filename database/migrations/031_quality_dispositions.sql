CREATE TABLE IF NOT EXISTS quality_site_officers (
    org_id BIGINT UNSIGNED NOT NULL,
    site_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (org_id,site_id,user_id),
    FOREIGN KEY (org_id,site_id) REFERENCES network_sites(org_id,id),
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS quality_dispositions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    org_id BIGINT UNSIGNED NOT NULL,
    case_id BIGINT UNSIGNED NOT NULL,
    action ENUM('rework','scrap','conditional','reinspect') NOT NULL,
    qty_milli BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    posted_on DATE NOT NULL,
    reason VARCHAR(255) NOT NULL,
    samples_json JSON NOT NULL,
    KEY (org_id,case_id,id),
    FOREIGN KEY (org_id,case_id) REFERENCES inspection_cases(org_id,id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    CHECK (qty_milli>0)
) ENGINE=InnoDB;
