-- JAYALAKSHMI CBS: ADDITIVE Phase 4 shop-alert staff tables. No existing table is changed.
-- Max 5 ACTIVE staff per account is enforced in code (MerchantAlertStaff).

CREATE TABLE IF NOT EXISTS merchant_alert_profiles (
  account_id INT NOT NULL PRIMARY KEY,
  owner_away TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_maprof_acc FOREIGN KEY(account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS merchant_alert_staff (
  id INT AUTO_INCREMENT PRIMARY KEY,
  account_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  mobile VARCHAR(16) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'PENDING',
  otp_hash VARCHAR(255) NULL,
  otp_expires_at DATETIME NULL,
  otp_attempts INT NOT NULL DEFAULT 0,
  verified_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_mastaff_acc(account_id,status),
  CONSTRAINT fk_mastaff_acc FOREIGN KEY(account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
