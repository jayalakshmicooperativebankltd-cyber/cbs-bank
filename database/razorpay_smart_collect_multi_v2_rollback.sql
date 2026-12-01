-- ROLLBACK for razorpay_smart_collect_multi_v2.sql
-- Drops ONLY the three tables that migration created. It touches no pre-existing CBS table.
-- WARNING: this removes the product VA mappings. Payments already credited to CBS ledgers stay credited.
-- Before running: disable Smart Collect in Super Admin and stop the reconcile/provision crons.
DROP TABLE IF EXISTS razorpay_va_exceptions;
DROP TABLE IF EXISTS razorpay_va_provision_queue;
DROP TABLE IF EXISTS razorpay_product_virtual_accounts;
