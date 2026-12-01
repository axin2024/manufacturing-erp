ALTER TABLE inspection_decisions
    DROP CHECK inspection_decisions_chk_1,
    ADD COLUMN quarantine_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
    ADD CONSTRAINT inspection_decision_total CHECK (accepted_milli+rejected_milli+rework_milli+quarantine_milli>0);
