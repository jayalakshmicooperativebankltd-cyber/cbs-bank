-- V7 additive migration. INTERNAL virtual ledgers ONLY: never issue an apparent bank account / IFSC.
CREATE TABLE IF NOT EXISTS product_subaccounts (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 subaccount_no VARCHAR(64) NOT NULL UNIQUE,
 product_kind VARCHAR(16) NOT NULL,
 entity_id BIGINT NOT NULL,
 customer_id INT NOT NULL,
 branch_id INT NOT NULL,
 plan_code VARCHAR(48) NOT NULL,
 annual_rate_bps INT NOT NULL,
 principal_paise BIGINT NOT NULL DEFAULT 0,
 accrued_interest_paise BIGINT NOT NULL DEFAULT 0,
 interest_carry BIGINT NOT NULL DEFAULT 0,
 accrual_date DATE NULL,
 opened_at DATETIME NOT NULL,
 activated_at DATETIME NULL,
 maturity_date DATE NULL,
 closed_at DATETIME NULL,
 status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
 bank_virtual_account_number VARCHAR(96) NULL,
 bank_allocation_reference VARCHAR(150) NULL,
 UNIQUE KEY uq_product_entity (product_kind,entity_id),
 KEY ix_product_member (customer_id,branch_id),
 KEY ix_product_accrual (status,accrual_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_subaccount_events (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 subaccount_id BIGINT NOT NULL,
 event_key VARCHAR(120) NOT NULL UNIQUE,
 event_type VARCHAR(32) NOT NULL,
 principal_delta_paise BIGINT NOT NULL DEFAULT 0,
 interest_delta_paise BIGINT NOT NULL DEFAULT 0,
 paid_paise BIGINT NOT NULL DEFAULT 0,
 journal_reference VARCHAR(64) NULL,
 memo VARCHAR(255) NOT NULL DEFAULT '',
 created_by INT NULL,
 posted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_subaccount_event (subaccount_id,id),
 CONSTRAINT fk_subaccount_events FOREIGN KEY (subaccount_id) REFERENCES product_subaccounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_deposit_plans (
 code VARCHAR(48) PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 kind VARCHAR(4) NOT NULL,
 annual_rate_bps INT NOT NULL,
 tenure_days INT NOT NULL,
 minimum_contribution_paise BIGINT NOT NULL,
 enabled TINYINT NOT NULL DEFAULT 0,
 updated_by INT NULL,
 updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS product_deposits (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 customer_id INT NOT NULL,
 branch_id INT NOT NULL,
 plan_code VARCHAR(48) NOT NULL,
 source_account_id INT NOT NULL,
 status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 closed_at DATETIME NULL,
 KEY ix_deposit_member (customer_id,branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO gl_accounts(code,name,category) VALUES
 ('GL1210','Loan interest receivable','ASSET'),
 ('GL2050','FD RD product deposit liability','LIABILITY'),
 ('GL2150','FD RD interest accrued payable','LIABILITY');
INSERT IGNORE INTO product_deposit_plans(code,name,kind,annual_rate_bps,tenure_days,minimum_contribution_paise,enabled)
VALUES ('RD_STD','Recurring deposit','RD',0,365,10000,0),('FD_STD','Fixed deposit','FD',0,365,10000,0);
-- Gold collateral evidence is staff-attested, not a machine valuation.
CREATE TABLE IF NOT EXISTS product_gold_verifications (
 loan_id INT PRIMARY KEY,
 packet_no VARCHAR(48) NOT NULL UNIQUE,
 gross_grams DECIMAL(12,3) NOT NULL,
 net_grams DECIMAL(12,3) NOT NULL,
 purity_bps INT NOT NULL,
 appraised_value_paise BIGINT NOT NULL,
 appraisal_reference VARCHAR(150) NOT NULL,
 vault_reference VARCHAR(120) NOT NULL,
 verified_by INT NOT NULL,
 verified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (loan_id) REFERENCES loans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
