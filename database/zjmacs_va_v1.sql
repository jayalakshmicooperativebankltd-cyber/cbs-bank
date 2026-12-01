-- ZJMACS CBS V7 additive migration. MySQL 8 / MariaDB 10.4+.
-- IMPORTANT: Do NOT import the legacy database.sql or modify existing customer ledgers.
-- Run only once on a STAGING COPY after backup and review.
CREATE TABLE IF NOT EXISTS zjmacs_virtual_accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  va_number CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  va_suffix CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cbs_account_id VARCHAR(64) NOT NULL,
  branch_id VARCHAR(64) NOT NULL,
  state ENUM('RESERVED','PENDING_BANK','ACTIVE','REJECTED','RETIRED') NOT NULL DEFAULT 'RESERVED',
  bank_provider VARCHAR(80) NULL,
  bank_reference VARCHAR(150) NULL,
  bank_requested_by VARCHAR(100) NULL,
  requested_by VARCHAR(100) NOT NULL,
  confirmed_by VARCHAR(100) NULL,
  confirmed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT chk_zjmacs_va_format CHECK (va_number = CONCAT('ZJMACS',va_suffix)),
  CONSTRAINT chk_zjmacs_suffix_len CHECK (va_suffix REGEXP '^[0-9]{10}$'),
  CONSTRAINT chk_zjmacs_customer_len CHECK (customer_id REGEXP '^[0-9]{9,16}$'),
  UNIQUE KEY uq_zjmacs_va_number (va_number),
  UNIQUE KEY uq_zjmacs_va_suffix (va_suffix),
  UNIQUE KEY uq_zjmacs_cbs_account (cbs_account_id),
  KEY idx_zjmacs_va_customer (customer_id),
  KEY idx_zjmacs_va_branch (branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zjmacs_cyber_holds (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  va_id BIGINT UNSIGNED NOT NULL,
  case_reference VARCHAR(160) NOT NULL,
  issuing_authority VARCHAR(255) NOT NULL,
  document_reference VARCHAR(255) NOT NULL,
  direction_date DATE NOT NULL,
  hold_kind ENUM('AMOUNT','FULL_DEBIT') NOT NULL,
  amount DECIMAL(18,2) NULL,
  status ENUM('ACTIVE','RELEASE_PENDING','RELEASED') NOT NULL DEFAULT 'ACTIVE',
  bank_sync ENUM('LOCAL_ONLY','BANK_REQUESTED','BANK_CONFIRMED','BANK_REJECTED') NOT NULL DEFAULT 'LOCAL_ONLY',
  created_by VARCHAR(100) NOT NULL,
  release_requested_by VARCHAR(100) NULL,
  released_by VARCHAR(100) NULL,
  release_document_reference VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  released_at DATETIME NULL,
  CONSTRAINT fk_zjmacs_hold_va FOREIGN KEY (va_id) REFERENCES zjmacs_virtual_accounts(id),
  KEY idx_zjmacs_hold_status (va_id,status),
  KEY idx_zjmacs_hold_case (case_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zjmacs_legal_disclosures (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  va_id BIGINT UNSIGNED NOT NULL,
  case_reference VARCHAR(160) NOT NULL,
  request_reference VARCHAR(160) NOT NULL,
  issuing_authority VARCHAR(255) NOT NULL,
  legal_basis VARCHAR(255) NOT NULL,
  range_from DATE NOT NULL,
  range_to DATE NOT NULL,
  status ENUM('DRAFT','AUTHORIZED','REVOKED') NOT NULL DEFAULT 'DRAFT',
  requested_by VARCHAR(100) NOT NULL,
  approved_by VARCHAR(100) NULL,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_at DATETIME NULL,
  CONSTRAINT fk_zjmacs_disclosure_va FOREIGN KEY (va_id) REFERENCES zjmacs_virtual_accounts(id),
  KEY idx_zjmacs_disclosure_case (case_reference),
  UNIQUE KEY uq_zjmacs_request_ref (request_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zjmacs_audit_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_type VARCHAR(64) NOT NULL,
  account_ref VARCHAR(64) NULL,
  actor_id VARCHAR(100) NOT NULL,
  actor_role VARCHAR(50) NOT NULL,
  event_data_json JSON NOT NULL,
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_zjmacs_audit_account (account_ref,occurred_at),
  KEY idx_zjmacs_audit_type (event_type,occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
