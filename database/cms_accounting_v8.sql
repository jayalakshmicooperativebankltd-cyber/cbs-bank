-- ADDITIVE migration: execute once on a backed-up V7 database. Existing data is not deleted.
CREATE TABLE IF NOT EXISTS cms_accounting_config (
 id TINYINT UNSIGNED NOT NULL PRIMARY KEY, enabled TINYINT(1) NOT NULL DEFAULT 0,
 min_out_paise BIGINT UNSIGNED NOT NULL DEFAULT 0, max_out_paise BIGINT UNSIGNED NOT NULL DEFAULT 0,
 daily_out_paise BIGINT UNSIGNED NOT NULL DEFAULT 0, auto_recovery TINYINT(1) NOT NULL DEFAULT 0,
 updated_by INT NULL, updated_at DATETIME NULL
) ENGINE=InnoDB;
INSERT INTO cms_accounting_config(id,enabled,min_out_paise,max_out_paise,daily_out_paise,auto_recovery)
 VALUES(1,0,0,0,0,0) ON DUPLICATE KEY UPDATE id=id;
CREATE TABLE IF NOT EXISTS cms_fee_policies (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 code VARCHAR(32) NOT NULL, account_type VARCHAR(24) NOT NULL,
 amount_paise BIGINT UNSIGNED NOT NULL DEFAULT 0, gst_bps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 threshold_paise BIGINT UNSIGNED NOT NULL DEFAULT 0, frequency VARCHAR(16) NOT NULL DEFAULT 'MANUAL',
 effective_date DATE NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 0,
 updated_by INT NULL, updated_at DATETIME NULL,
 UNIQUE KEY uq_cms_fee_type(code,account_type)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS cms_fee_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 event_key VARCHAR(128) NOT NULL, account_id INT NOT NULL, policy_id BIGINT UNSIGNED NOT NULL,
 period_key VARCHAR(16) NOT NULL, amount_paise BIGINT UNSIGNED NOT NULL,
 gst_paise BIGINT UNSIGNED NOT NULL, total_paise BIGINT UNSIGNED NOT NULL,
 recovered_paise BIGINT UNSIGNED NOT NULL DEFAULT 0, status VARCHAR(16) NOT NULL,
 evidence_ref VARCHAR(160) NULL, billed_reference VARCHAR(64) NOT NULL,
 recovery_reference VARCHAR(64) NULL, created_by INT NULL, created_at DATETIME NOT NULL,
 recovered_at DATETIME NULL,
 UNIQUE KEY uq_cms_fee_event(event_key), KEY ix_cms_fee_acc(account_id,status,id),
 FOREIGN KEY(account_id) REFERENCES accounts(id), FOREIGN KEY(policy_id) REFERENCES cms_fee_policies(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS cms_fee_requests (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 request_key VARCHAR(96) NOT NULL, account_id INT NOT NULL, code VARCHAR(32) NOT NULL,
 evidence_ref VARCHAR(160) NOT NULL, maker_id INT NOT NULL, checker_id INT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'PENDING', event_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL, decided_at DATETIME NULL,
 UNIQUE KEY uq_cms_request(request_key), KEY ix_cms_request_status(status),
 FOREIGN KEY(account_id) REFERENCES accounts(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS cms_account_holds (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL,
 kind VARCHAR(16) NOT NULL, amount_paise BIGINT UNSIGNED NOT NULL DEFAULT 0,
 complaint_ref VARCHAR(160) NOT NULL, reason VARCHAR(500) NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE', placed_by INT NOT NULL, placed_at DATETIME NOT NULL,
 released_by INT NULL, released_at DATETIME NULL, release_reason VARCHAR(500) NULL,
 KEY ix_cms_holds_acc(account_id,status), FOREIGN KEY(account_id) REFERENCES accounts(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cms_account_fee_eligibility (
 account_id INT NOT NULL, code VARCHAR(32) NOT NULL,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 authorization_ref VARCHAR(160) NOT NULL, approved_by INT NOT NULL, updated_at DATETIME NOT NULL,
 PRIMARY KEY(account_id,code), FOREIGN KEY(account_id) REFERENCES accounts(id)
) ENGINE=InnoDB;
