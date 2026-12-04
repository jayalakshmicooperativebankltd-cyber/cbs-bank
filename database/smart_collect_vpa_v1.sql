-- JAYALAKSHMI CBS: Smart Collect 2.0 ADDITIVE columns (nullable VPA address per VA). Staging first, backup first.
-- Applied idempotently by bin/migrate_smart_collect_vpa.php (MySQL has no ADD COLUMN IF NOT EXISTS).
ALTER TABLE razorpay_virtual_accounts ADD COLUMN vpa_address VARCHAR(100) NULL, ADD KEY idx_rzpva_vpa (vpa_address);
ALTER TABLE razorpay_product_virtual_accounts ADD COLUMN vpa_address VARCHAR(100) NULL, ADD KEY idx_rzppva_vpa (vpa_address);
ALTER TABLE qr_credit_events ADD COLUMN method VARCHAR(20) NULL, ADD COLUMN payer_vpa VARCHAR(100) NULL;
