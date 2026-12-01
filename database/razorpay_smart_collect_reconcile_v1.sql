-- Additive only. Backup the live database before migration.
-- All money posting continues through the existing qr_credit_events/journal_entries tables.
-- All epochs are UTC Unix seconds (avoids MySQL timezone ambiguity).
CREATE TABLE IF NOT EXISTS razorpay_sc_reconcile_state (
  rzp_va_id VARCHAR(96) NOT NULL,
  last_success_epoch BIGINT UNSIGNED NULL,
  last_run_epoch BIGINT UNSIGNED NULL,
  last_status VARCHAR(16) NOT NULL DEFAULT 'NEW',
  last_error VARCHAR(240) NULL,
  payments_seen INT UNSIGNED NOT NULL DEFAULT 0,
  payments_posted INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (rzp_va_id),
  KEY idx_rzp_sc_last_run(last_run_epoch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
