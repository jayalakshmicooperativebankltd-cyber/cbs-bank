-- Run once after taking a verified database backup. MySQL 8 / MariaDB InnoDB.
-- Super Admin Razorpay settings. Secret values are AES-256-GCM encrypted (key derived from APP_SECRET).
-- A row here overrides the matching .env value; no row means the .env value is used.
CREATE TABLE IF NOT EXISTS razorpay_settings (
  setting_key VARCHAR(48) NOT NULL,
  setting_value TEXT NULL,
  is_secret TINYINT(1) NOT NULL DEFAULT 0,
  updated_by INT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
