<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
$db->execute("CREATE TABLE IF NOT EXISTS cbs_loan_penalty_state (
 loan_id INT NOT NULL, mode VARCHAR(8) NOT NULL, accrued_through DATE NOT NULL, grace_days INT NOT NULL,
 PRIMARY KEY(loan_id,mode)
) ENGINE=InnoDB");
$db->execute("CREATE TABLE IF NOT EXISTS cbs_loan_penalty_accruals (
 id INT AUTO_INCREMENT PRIMARY KEY, loan_id INT NOT NULL, mode VARCHAR(8) NOT NULL,
 period_from DATE NOT NULL, period_to DATE NOT NULL, rate_bps INT NOT NULL,
 grace_days INT NOT NULL, penalty_paise BIGINT NOT NULL, details TEXT NULL,
 paid_at DATETIME NULL, created_at DATETIME NOT NULL,
 UNIQUE KEY uq_loan_mode_period (loan_id,mode,period_to), INDEX(loan_id,paid_at)
) ENGINE=InnoDB");
echo "Loan penalty accrual schema installed. Legacy cbs_loan_penalties untouched.\n";
