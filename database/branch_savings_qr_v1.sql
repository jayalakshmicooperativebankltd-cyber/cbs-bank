-- JAYALAKSHMI CBS: ADDITIVE Branch Savings UPI QR migration.
-- Run only after database backup, V7/V8 base migrations and a staging test.
-- No existing QR, current-account, VA, or ledger rows are changed.

CREATE TABLE IF NOT EXISTS branch_savings_qr (
  branch_id INT NOT NULL PRIMARY KEY,
  bank_code VARCHAR(48) NOT NULL,
  bank_vpa VARCHAR(128) NOT NULL,
  payee_name VARCHAR(120) NOT NULL,
  official_upi_payload TEXT NOT NULL,
  evidence_ref VARCHAR(160) NOT NULL,
  sms_sender VARCHAR(48) NOT NULL DEFAULT '',
  qr_original_image_path VARCHAR(255) NULL,
  reference_echo_verified TINYINT NOT NULL DEFAULT 0,
  reference_echo_evidence VARCHAR(160) NOT NULL DEFAULT '',
  status VARCHAR(16) NOT NULL DEFAULT 'SUSPENDED',
  updated_by INT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bsq_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_bsq_admin FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS branch_savings_qr_accounts (
  account_id INT NOT NULL PRIMARY KEY,
  branch_id INT NOT NULL,
  customer_id INT NOT NULL,
  customer_reference VARCHAR(32) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bsq_account_branch(branch_id,customer_id),
  CONSTRAINT fk_bsq_acc FOREIGN KEY(account_id) REFERENCES accounts(id),
  CONSTRAINT fk_bsq_acc_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_bsq_acc_customer FOREIGN KEY(customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS branch_savings_qr_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  provider VARCHAR(48) NOT NULL,
  event_id VARCHAR(160) NOT NULL,
  branch_id INT NULL,
  account_id INT NULL,
  customer_reference VARCHAR(32) NULL,
  bank_vpa VARCHAR(128) NOT NULL DEFAULT '',
  utr VARCHAR(96) NOT NULL DEFAULT '',
  amount_paise BIGINT NOT NULL DEFAULT 0,
  status VARCHAR(32) NOT NULL DEFAULT 'PENDING_VERIFICATION',
  reason VARCHAR(128) NOT NULL DEFAULT '',
  ledger_reference VARCHAR(96) NULL,
  payload_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  PRIMARY KEY(id),
  UNIQUE KEY uq_bsq_event(provider,event_id),
  UNIQUE KEY uq_bsq_utr(provider,utr),
  KEY idx_bsq_bank_status(branch_id,status),
  KEY idx_bsq_account_status(account_id,status),
  CONSTRAINT fk_bsq_ev_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_bsq_ev_account FOREIGN KEY(account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS branch_savings_relay_devices (
  device_code CHAR(32) NOT NULL PRIMARY KEY,
  branch_id INT NOT NULL,
  label VARCHAR(100) NOT NULL,
  enabled TINYINT NOT NULL DEFAULT 1,
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bsq_dev_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_bsq_dev_admin FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS branch_savings_relay_nonces (
  device_code CHAR(32) NOT NULL,
  nonce VARCHAR(80) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (device_code,nonce),
  CONSTRAINT fk_bsq_nonce_device FOREIGN KEY(device_code) REFERENCES branch_savings_relay_devices(device_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS branch_savings_relay_sms (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  device_code CHAR(32) NOT NULL,
  branch_id INT NOT NULL,
  sms_hash CHAR(64) NOT NULL,
  sender VARCHAR(48) NOT NULL,
  amount_paise BIGINT NULL,
  utr VARCHAR(96) NULL,
  customer_reference VARCHAR(32) NULL,
  matched_account_id INT NULL,
  status VARCHAR(28) NOT NULL DEFAULT 'UNMATCHED',
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bsq_sms_device_hash(device_code,sms_hash),
  KEY idx_bsq_sms_utr(branch_id,utr),
  KEY idx_bsq_sms_status(branch_id,status),
  CONSTRAINT fk_bsq_sms_device FOREIGN KEY(device_code) REFERENCES branch_savings_relay_devices(device_code),
  CONSTRAINT fk_bsq_sms_branch FOREIGN KEY(branch_id) REFERENCES branches(id),
  CONSTRAINT fk_bsq_sms_acc FOREIGN KEY(matched_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
