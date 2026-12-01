-- JAYALAKSHMI CBS V7 QR SERVICE - additive migration only.
-- QR profiles point to existing CBS ledgers. They do not create a bank account by themselves.

CREATE TABLE IF NOT EXISTS qr_service_config (
  id TINYINT NOT NULL PRIMARY KEY,
  service_enabled TINYINT NOT NULL DEFAULT 0,
  default_bank_code VARCHAR(48) NOT NULL DEFAULT 'BANK_QR',
  auto_savings TINYINT NOT NULL DEFAULT 1,
  auto_loans TINYINT NOT NULL DEFAULT 1,
  auto_product_deposits TINYINT NOT NULL DEFAULT 1,
  auto_groups TINYINT NOT NULL DEFAULT 1,
  customer_print_enabled TINYINT NOT NULL DEFAULT 1,
  branch_provision_enabled TINYINT NOT NULL DEFAULT 1,
  auto_bank_request TINYINT NOT NULL DEFAULT 0,
  updated_by INT NULL,
  updated_at DATETIME NULL,
  CONSTRAINT fk_qr_cfg_user FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO qr_service_config(id) VALUES(1);

CREATE TABLE IF NOT EXISTS qr_profiles (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  qr_ref VARCHAR(64) NOT NULL UNIQUE,
  target_type VARCHAR(24) NOT NULL,
  target_id BIGINT NOT NULL,
  customer_id INT NULL,
  branch_id INT NOT NULL,
  account_id INT NULL,
  loan_id INT NULL,
  group_id INT NULL,
  product_subaccount_id BIGINT NULL,
  bank_code VARCHAR(48) NOT NULL,
  bank_virtual_account_number VARCHAR(96) NULL,
  provider_reference VARCHAR(160) NULL,
  qr_payload TEXT NULL,
  display_name VARCHAR(160) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PENDING_BANK',
  allow_variable_amount TINYINT NOT NULL DEFAULT 1,
  merchant_print_enabled TINYINT NOT NULL DEFAULT 0,
  bank_evidence_ref VARCHAR(160) NULL,
  created_by INT NULL,
  confirmed_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_qr_target(target_type,target_id),
  KEY ix_qr_customer(customer_id,status),
  KEY ix_qr_branch(branch_id,status),
  KEY ix_qr_provider_ref(provider_reference),
  KEY ix_qr_bank_va(bank_virtual_account_number),
  CONSTRAINT fk_qr_customer FOREIGN KEY(customer_id) REFERENCES customers(id),
  CONSTRAINT fk_qr_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_qr_account FOREIGN KEY(account_id) REFERENCES accounts(id),
  CONSTRAINT fk_qr_loan FOREIGN KEY(loan_id) REFERENCES loans(id),
  CONSTRAINT fk_qr_group FOREIGN KEY(group_id) REFERENCES loan_groups(id),
  CONSTRAINT fk_qr_created_by FOREIGN KEY(created_by) REFERENCES users(id),
  CONSTRAINT fk_qr_confirmed_by FOREIGN KEY(confirmed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qr_credit_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(48) NOT NULL,
  event_id VARCHAR(160) NOT NULL,
  qr_profile_id BIGINT NULL,
  utr_rrn VARCHAR(160) NULL,
  amount_paise BIGINT NOT NULL DEFAULT 0,
  external_status VARCHAR(32) NULL,
  posting_status VARCHAR(32) NOT NULL DEFAULT 'RECEIVED',
  posting_reference VARCHAR(96) NULL,
  exception_reason VARCHAR(255) NULL,
  payload_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  posted_at DATETIME NULL,
  UNIQUE KEY uq_qr_provider_event(provider,event_id),
  KEY ix_qr_credit_profile(qr_profile_id,id),
  KEY ix_qr_credit_utr(utr_rrn),
  CONSTRAINT fk_qr_credit_profile FOREIGN KEY(qr_profile_id) REFERENCES qr_profiles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_qr_ledger (
  group_id INT NOT NULL PRIMARY KEY,
  branch_id INT NOT NULL,
  balance_paise BIGINT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_group_qr_group FOREIGN KEY(group_id) REFERENCES loan_groups(id),
  CONSTRAINT fk_group_qr_branch FOREIGN KEY(branch_id) REFERENCES branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS group_qr_allocations (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  allocation_ref VARCHAR(64) NOT NULL UNIQUE,
  request_key VARCHAR(100) NOT NULL UNIQUE,
  group_id INT NOT NULL,
  loan_id INT NOT NULL,
  amount_paise BIGINT NOT NULL,
  posting_reference VARCHAR(96) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_group_qr_loan_ref(group_id,loan_id,allocation_ref),
  CONSTRAINT fk_group_alloc_group FOREIGN KEY(group_id) REFERENCES loan_groups(id),
  CONSTRAINT fk_group_alloc_loan FOREIGN KEY(loan_id) REFERENCES loans(id),
  CONSTRAINT fk_group_alloc_user FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO gl_accounts(code,name,category) VALUES
 ('GL2060','Group QR collections pending loan allocation','LIABILITY'),
 ('GL2200','Suspense / unidentified credits','LIABILITY');
