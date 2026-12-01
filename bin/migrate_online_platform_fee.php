<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
// Rules are seeded DISABLED: ordinary online services stay at INR 0 until a service is explicitly enabled.
$db->execute("CREATE TABLE IF NOT EXISTS cbs_online_platform_rules (
 service_code VARCHAR(32) NOT NULL PRIMARY KEY, enabled TINYINT NOT NULL DEFAULT 0, markup_bps INT NOT NULL DEFAULT 1000,
 approval_ref VARCHAR(160) NULL
) ENGINE=InnoDB");
$db->execute("INSERT IGNORE INTO cbs_online_platform_rules(service_code,enabled,markup_bps) VALUES ('RAZORPAY_LINK',0,1000),('RAZORPAY_ORDER',0,1000)");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_online_platform_fees (
 id INT AUTO_INCREMENT PRIMARY KEY, service_code VARCHAR(32) NOT NULL, provider_payment_id VARCHAR(64) NOT NULL,
 account_id INT NOT NULL, customer_id INT NOT NULL, branch_id INT NOT NULL, payment_paise BIGINT NOT NULL,
 provider_fee_paise BIGINT NULL, charge_paise BIGINT NULL, status VARCHAR(12) NOT NULL, reason VARCHAR(40) NULL,
 ledger_reference VARCHAR(40) NULL, reversal_reference VARCHAR(40) NULL, attempts INT NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
 UNIQUE KEY uq_payment (provider_payment_id), INDEX(status), INDEX(account_id)
) ENGINE=InnoDB");
echo "Online platform fee schema installed (rules disabled; ONLINE_PLATFORM_FEE_MODE decides behaviour).\n";
