-- IEC ERP interoperability. No bank credentials and no fabricated virtual accounts.
CREATE TABLE IF NOT EXISTS iec_bank_profiles (
 bank_code VARCHAR(48) NOT NULL PRIMARY KEY,
 bank_prefix VARCHAR(24) NOT NULL,
 ifsc VARCHAR(11) NOT NULL,
 master_account_last4 CHAR(4) NOT NULL,
 iec_customer_code VARCHAR(96) NOT NULL,
 bank_onboarding_reference VARCHAR(150) NOT NULL,
 updated_by INTEGER NOT NULL,
 updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- On EXISTING databases, apply these via bin/migrate_indusind_iec.php, which checks duplicates.
