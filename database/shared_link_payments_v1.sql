-- Shared Link Payment Statement v1 (additive, safe to re-run).
-- Records every payment attempt (SUCCESS / FAILED) made by a third-party payer on a link
-- a customer shared (/pay checkout link, /collect page, Razorpay payment link), so the
-- customer sees who paid, how much, and whether it succeeded.

-- Checkout orders behind /pay/?o=... and /collect/?c=... (already present on production; created here only if missing).
CREATE TABLE IF NOT EXISTS razorpay_orders (
  id BIGINT NOT NULL AUTO_INCREMENT,
  provider_order_id VARCHAR(80) NOT NULL,
  receipt VARCHAR(40) NOT NULL,
  client_reference VARCHAR(64) NULL DEFAULT NULL,
  account_id INTEGER NOT NULL,
  customer_id INTEGER NOT NULL,
  branch_id INTEGER NOT NULL,
  amount_paise BIGINT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'CREATED',
  api_client_id INTEGER NULL,
  provider_payment_id VARCHAR(80) NULL,
  ledger_reference VARCHAR(64) NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rzp_orders_provider (provider_order_id),
  KEY ix_rzp_orders_receipt_client (receipt, api_client_id),
  KEY ix_rzp_orders_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shared_link_payments (
  id BIGINT NOT NULL AUTO_INCREMENT,
  customer_id INTEGER NOT NULL,
  branch_id INTEGER NULL,
  target_type VARCHAR(16) NOT NULL,
  target_id INTEGER NOT NULL,
  link_kind VARCHAR(20) NOT NULL,
  link_ref VARCHAR(80) NOT NULL,
  provider_payment_id VARCHAR(80) NOT NULL,
  payer_name VARCHAR(120) NULL,
  payer_contact VARCHAR(20) NULL,
  payer_email VARCHAR(120) NULL,
  payer_vpa VARCHAR(120) NULL,
  method VARCHAR(30) NULL,
  amount_paise BIGINT NOT NULL,
  status VARCHAR(12) NOT NULL,
  failure_reason VARCHAR(255) NULL,
  ledger_reference VARCHAR(64) NULL,
  attempted_at DATETIME NOT NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_slp_payment (provider_payment_id),
  KEY ix_slp_customer_time (customer_id, attempted_at),
  KEY ix_slp_link (link_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
