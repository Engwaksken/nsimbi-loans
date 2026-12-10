-- Field outreach: weekly outreach plans and travel logs for loan officers.
--
-- The app creates these tables itself on first use (includes/outreach.php,
-- outreach_ensure_schema), so running this file is optional. It is here so the
-- change can be reviewed, applied ahead of release, and rolled back.
-- Nothing existing is altered. Amounts are whole UGX; times are Uganda time.

-- ---------------------------------------------------------------- apply ----

CREATE TABLE IF NOT EXISTS outreach_plans (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    officer_id INT NOT NULL,                 -- user.id of the loan officer (role 2)
    week_start DATE NOT NULL,                -- always a Monday
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_outreach_plans_officer_week (officer_id, week_start),  -- one plan per officer per week
    KEY idx_outreach_plans_week (week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS outreach_plan_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id INT UNSIGNED NOT NULL,
    planned_date DATE NOT NULL,              -- inside the plan's week
    location VARCHAR(150) NOT NULL,
    activity VARCHAR(30) NOT NULL,           -- code from OUTREACH_ACTIVITIES
    subject_type VARCHAR(10) NULL DEFAULT NULL,  -- 'client' (customers.user_id) or 'startup' (startups.id)
    subject_id INT NULL DEFAULT NULL,
    target VARCHAR(255) NULL DEFAULT NULL,
    notes TEXT NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_outreach_items_plan (plan_id, planned_date),
    CONSTRAINT fk_outreach_items_plan FOREIGN KEY (plan_id)
        REFERENCES outreach_plans (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS travel_logs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    officer_id INT NOT NULL,                 -- user.id of the loan officer, from the token
    client_key CHAR(36) NOT NULL,            -- UUID made by the app; retries reuse it
    trip_at DATETIME NOT NULL,
    amount INT UNSIGNED NOT NULL,            -- UGX
    transport VARCHAR(20) NOT NULL,          -- code from TRAVEL_TRANSPORT
    destination VARCHAR(150) NOT NULL,
    purpose VARCHAR(255) NULL DEFAULT NULL,
    plan_item_id INT UNSIGNED NULL DEFAULT NULL,
    subject_type VARCHAR(10) NULL DEFAULT NULL,
    subject_id INT NULL DEFAULT NULL,
    outcome VARCHAR(30) NULL DEFAULT NULL,   -- code from TRAVEL_OUTCOMES
    outcome_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_travel_logs_officer_key (officer_id, client_key),  -- no duplicate trips on retry
    KEY idx_travel_logs_officer_trip (officer_id, trip_at),
    KEY idx_travel_logs_trip (trip_at),
    CONSTRAINT fk_travel_logs_plan_item FOREIGN KEY (plan_item_id)
        REFERENCES outreach_plan_items (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------- rollback ----
-- Removes the feature's data. Export the tables first if it must be kept.
--
-- DROP TABLE IF EXISTS travel_logs;
-- DROP TABLE IF EXISTS outreach_plan_items;
-- DROP TABLE IF EXISTS outreach_plans;
