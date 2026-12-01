-- Run once after taking a verified database backup. MySQL 8 / MariaDB InnoDB.
-- One Razorpay Smart Collect virtual account per CBS account (Savings or Current).
-- Credits arriving on rzp_va_id are posted to account_id by QrService (never by SMS).
CREATE TABLE IF NOT EXISTS razorpay_virtual_accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id INT NOT NULL,
  customer_id INT NOT NULL,
  branch_id INT NOT NULL,
  account_no VARCHAR(40) NOT NULL,
  account_type VARCHAR(12) NOT NULL,
  rzp_va_id VARCHAR(96) NULL,
  va_account_number VARCHAR(40) NULL,
  ifsc VARCHAR(20) NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'CREATING',
  error_code VARCHAR(200) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rzpva_account (account_id),
  UNIQUE KEY uq_rzpva_provider (rzp_va_id),
  KEY idx_rzpva_branch (branch_id, status),
  KEY idx_rzpva_number (va_account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
