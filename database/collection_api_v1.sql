-- Collection API clients: scoped developer/merchant credentials that let an external
-- client create Razorpay payment links which settle into ONE current-account customer's
-- CBS account. The Society's Razorpay secret never leaves the server; clients only ever
-- hold their own CBS key_id/secret (hashed here) and a webhook signing secret.
CREATE TABLE IF NOT EXISTS collection_api_clients (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  account_id INT NOT NULL,
  branch_id INT NOT NULL,
  key_id VARCHAR(48) NOT NULL,
  secret_hash VARCHAR(255) NOT NULL,
  webhook_url VARCHAR(512) NULL,
  webhook_secret VARCHAR(80) NOT NULL,
  label VARCHAR(120) NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
  last_used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cac_key (key_id),
  KEY idx_cac_customer (customer_id),
  KEY idx_cac_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
