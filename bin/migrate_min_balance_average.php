<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
$db->execute("CREATE TABLE IF NOT EXISTS cbs_daily_balance_snapshots (
 account_id INT NOT NULL, snap_date DATE NOT NULL, closing_paise BIGINT NOT NULL, captured_at DATETIME NOT NULL,
 PRIMARY KEY(account_id,snap_date)
) ENGINE=InnoDB");
// Rules start DISABLED with the policy's proposed values; caps are left empty until separately approved.
$db->execute("CREATE TABLE IF NOT EXISTS cbs_min_balance_rules (
 account_type VARCHAR(24) NOT NULL PRIMARY KEY, required_paise BIGINT NOT NULL, rate_bps INT NOT NULL DEFAULT 660,
 cap_paise BIGINT NULL, grace_days INT NOT NULL DEFAULT 30, effective_date DATE NOT NULL, enabled TINYINT NOT NULL DEFAULT 0,
 approval_ref VARCHAR(160) NULL
) ENGINE=InnoDB");
$db->execute("INSERT IGNORE INTO cbs_min_balance_rules(account_type,required_paise,rate_bps,cap_paise,grace_days,effective_date,enabled) VALUES
 ('SAVINGS',50000,660,NULL,30,'2099-01-01',0),('CURRENT',1000000,660,NULL,30,'2099-01-01',0)");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_min_balance_notices (
 id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, period_key CHAR(7) NOT NULL, notice_date DATE NOT NULL,
 grace_ends DATE NOT NULL, status VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL,
 UNIQUE KEY uq_acc_period (account_id,period_key), INDEX(account_id,id)
) ENGINE=InnoDB");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_min_balance_runs (
 id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, period_key CHAR(7) NOT NULL, mode VARCHAR(8) NOT NULL,
 outcome VARCHAR(24) NOT NULL, day_count INT NOT NULL, avg_paise BIGINT NOT NULL, required_paise BIGINT NOT NULL,
 fee_paise BIGINT NOT NULL, created_at DATETIME NOT NULL,
 UNIQUE KEY uq_run (account_id,period_key,mode)
) ENGINE=InnoDB");
echo "Minimum-balance (monthly average) schema installed. Rules are DISABLED; existing fee history untouched.\n";
