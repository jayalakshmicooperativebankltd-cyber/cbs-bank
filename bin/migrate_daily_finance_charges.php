<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
// New Daily Finance loans only: INR 800 advance interest (GL4010) + INR 200 documentation (GL4000) = INR 1,000.
// Existing loans keep their saved cbs_loan_fee_snapshots.
$db->execute("UPDATE loan_products SET processing_fee_paise=20000,upfront_finance_charge_paise=80000 WHERE code='DAILY_10000_100D'");
echo "Daily Finance charges set: INR 200 documentation + INR 800 advance interest. Existing loan snapshots unchanged.\n";
