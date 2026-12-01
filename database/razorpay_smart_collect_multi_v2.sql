-- Razorpay Smart Collect V2 (multi-product). ADDITIVE ONLY: creates three NEW tables.
-- No existing table is altered, truncated or dropped. Take a verified backup first.
-- Rollback: database/razorpay_smart_collect_multi_v2_rollback.sql

-- Virtual Accounts for Individual Loans (incl. Daily Finance loans), Group collection pools and RD/FD ledgers.
-- Savings / Current stay in the existing razorpay_virtual_accounts table.
CREATE TABLE IF NOT EXISTS razorpay_product_virtual_accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  target_type VARCHAR(20) NOT NULL,            -- LOAN | GROUP | PRODUCT_DEPOSIT
  target_id BIGINT NOT NULL,                   -- loans.id | loan_groups.id | product_subaccounts.id
  customer_id INT NULL,                        -- NULL for GROUP
  branch_id INT NOT NULL,
  target_ref VARCHAR(64) NOT NULL,             -- loan_account_no | group_code | subaccount_no
  product_kind VARCHAR(20) NULL,               -- LOAN | DAILY | GOLD_LOAN | GROUP | RD | FD
  rzp_va_id VARCHAR(96) NULL,
  va_account_number VARCHAR(40) NULL,
  ifsc VARCHAR(20) NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'CREATING',   -- CREATING | ACTIVE | FAILED | CLOSED
  error_code VARCHAR(200) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rzppva_target (target_type, target_id),
  UNIQUE KEY uq_rzppva_provider (rzp_va_id),
  KEY idx_rzppva_branch (branch_id, status),
  KEY idx_rzppva_number (va_account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Retry queue so a provider outage never blocks CBS account opening and never creates a duplicate VA.
CREATE TABLE IF NOT EXISTS razorpay_va_provision_queue (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  target_type VARCHAR(20) NOT NULL,            -- ACCOUNT | LOAN | GROUP | PRODUCT_DEPOSIT
  target_id BIGINT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'PENDING',    -- PENDING | FAILED | DONE | SKIPPED
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_error VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rzpq_target (target_type, target_id),
  KEY idx_rzpq_due (status, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Refund / review exceptions with maker-checker (proposed by one user, closed by a different user).
-- Nothing here ever changes a balance or ledger; it is an operator review queue only.
CREATE TABLE IF NOT EXISTS razorpay_va_exceptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind VARCHAR(24) NOT NULL,                   -- REFUND | REQUIRES_REVIEW
  external_ref VARCHAR(80) NOT NULL,           -- refund id or payment id (idempotency key)
  provider_payment_id VARCHAR(80) NULL,
  rzp_va_id VARCHAR(96) NULL,
  amount_paise BIGINT NULL,
  detail VARCHAR(500) NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'OPEN',      -- OPEN | PROPOSED | CLOSED
  proposed_by INT NULL,
  proposal_note VARCHAR(500) NULL,
  proposed_at DATETIME NULL,
  approved_by INT NULL,
  approved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rzpex_ref (kind, external_ref),
  KEY idx_rzpex_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
