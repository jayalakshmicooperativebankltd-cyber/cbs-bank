<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/migrate_cbs_finance_charges.php';
$db->execute("CREATE TABLE IF NOT EXISTS cbs_loan_recovery_policy (
 product_id INT PRIMARY KEY, penalty_paise BIGINT NOT NULL, grace_days INT NOT NULL, enabled TINYINT NOT NULL
) ENGINE=InnoDB");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_loan_mandates (
 loan_id INT PRIMARY KEY, account_id INT NOT NULL, consent_ref VARCHAR(160) NOT NULL, enabled TINYINT NOT NULL
) ENGINE=InnoDB");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_loan_penalties (
 loan_id INT PRIMARY KEY, amount_paise BIGINT NOT NULL, assessed_at DATETIME NOT NULL, paid_at DATETIME NULL
) ENGINE=InnoDB");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_loan_waivers (
 id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT NOT NULL, amount_paise BIGINT NOT NULL, reason VARCHAR(500) NOT NULL,
 maker INT NOT NULL, checker INT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, INDEX(loan_id)
) ENGINE=InnoDB");
echo "Loan servicing schema installed.\n";
