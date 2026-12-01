ALTER TABLE inspection_cases
    ADD COLUMN quarantine_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
    ADD CONSTRAINT inspection_case_total CHECK (accepted_milli+rejected_milli+rework_milli+quarantine_milli<=qty_milli);
